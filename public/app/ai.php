<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;

const AI_COMPLETION_CONTRACT_VERSION = 'studio-ops-artwork-v1';

require_once __DIR__ . '/artwork_ai.php';

function build_ai_completion_payload(array $artwork): array
{
    $images=(array)($artwork['images']??[]);
    if($images===[]||empty($images[0]['storage_path']))throw new InvalidArgumentException('A primary artwork image is required before AI completion.');
    return [
        'contract_version'=>AI_COMPLETION_CONTRACT_VERSION,
        'primary_image_path'=>(string)$images[0]['storage_path'],
        'artist_notes'=>['concept_note'=>(string)($artwork['concept_note']??''),'ai_guidance'=>(string)($artwork['ai_guidance']??'')],
        'factual_context'=>artwork_public_specifications($artwork)+['title'=>(string)($artwork['title']??''),'inventory_id'=>(string)($artwork['inventory_id']??''),'price_minor'=>(int)($artwork['price_minor']??0),'shipping_cost_minor'=>(int)($artwork['shipping_cost_minor']??0),'availability_status'=>(string)($artwork['availability_status']??'not_set')],
        'allowed_output_fields'=>['catalog_caption','public_description','keywords','slug','seo_title','seo_description','visual_interpretation','readiness_checks','warnings'],
    ];
}

function validate_ai_completion_output(array $output): array
{
    $rules = [
        'catalog_caption' => ['string', 1, 250],
        'public_description' => ['string', 1, 1000],
        'keywords' => ['list', 1, 30],
        'slug' => ['slug', 1, 180],
        'seo_title' => ['string', 10, 180],
        'seo_description' => ['string', 40, 500],
        'visual_interpretation' => ['string', 100, 10000],
        'readiness_checks' => ['list', 0, 30],
        'warnings' => ['list', 0, 30],
    ];

    $unknown = array_diff(array_keys($output), array_keys($rules));
    $missing = array_diff(array_keys($rules), array_keys($output));
    if ($unknown !== []) {
        throw new InvalidArgumentException('AI output contained fields outside the approved contract: ' . implode(', ', $unknown));
    }
    if ($missing !== []) {
        throw new InvalidArgumentException('AI output omitted required fields: ' . implode(', ', $missing));
    }

    $validated = [];
    foreach ($rules as $field => [$type, $minimum, $maximum]) {
        $value = $output[$field];
        if ($type === 'string') {
            if (!is_string($value)) {
                throw new InvalidArgumentException("AI field {$field} must be text.");
            }
            $value = trim($value);
            if (preg_match('/[\x{2013}\x{2014}\x{2015}]/u', $value)) {
                throw new InvalidArgumentException("AI field {$field} must use commas or full stops instead of em dashes.");
            }
            $length = mb_strlen($value);
            if ($length < $minimum || $length > $maximum) {
                throw new InvalidArgumentException("AI field {$field} did not meet the approved length range.");
            }
            $validated[$field] = $value;
            continue;
        }

        if ($type === 'slug') {
            if (!is_string($value) || !preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $value) || strlen($value) > $maximum) {
                throw new InvalidArgumentException('AI field slug must be a lowercase URL slug.');
            }
            $validated[$field] = $value;
            continue;
        }

        if (!is_array($value) || !array_is_list($value) || count($value) < $minimum || count($value) > $maximum) {
            throw new InvalidArgumentException("AI field {$field} must be an approved list.");
        }
        $items = [];
        foreach ($value as $item) {
            if (!is_string($item) || trim($item) === '' || mb_strlen(trim($item)) > 300) {
                throw new InvalidArgumentException("AI field {$field} contained an invalid list item.");
            }
            if (preg_match('/[\x{2013}\x{2014}\x{2015}]/u', $item)) {
                throw new InvalidArgumentException("AI field {$field} must not contain em dashes.");
            }
            $items[] = trim($item);
        }
        $validated[$field] = array_values(array_unique($items));
    }

    return $validated;
}

function apply_ai_completion_output(array $user, int $artworkId, array $output, array $usage): void
{
    $artwork = get_artwork((int) $user['studio_id'], $artworkId);
    if ($artwork === null) {
        throw new InvalidArgumentException('That artwork record was not found.');
    }
    $validated = validate_ai_completion_output($output);

    // Anything the artist has already written stays theirs. The writing fills
    // the gaps, it does not take the pen off them.
    $artistSlug = trim((string) ($artwork['slug'] ?? ''));
    $artistSeoTitle = trim((string) ($artwork['seo_title'] ?? ''));
    $artistSeoDescription = trim((string) ($artwork['seo_description'] ?? ''));
    $artistKeywords = record_token_values(record_json_text($artwork['keywords'] ?? null, ', '));

    $pdo = db();
    $pdo->beginTransaction();

    try {
        $statement = $pdo->prepare(
            'UPDATE artworks SET
                catalog_caption = :catalog_caption,
                public_description = :public_description,
                public_specifications = :public_specifications,
                keywords = :keywords,
                slug = :slug,
                seo_title = :seo_title,
                seo_description = :seo_description,
                visual_interpretation = :visual_interpretation,
                readiness_checks = :readiness_checks,
                warnings = :warnings,
                ai_status = :ai_status,
                ai_provider = :ai_provider,
                ai_model = :ai_model,
                ai_completed_at = :ai_completed_at,
                updated_at = :updated_at
             WHERE id = :id AND studio_id = :studio_id'
        );
        $now = gmdate('Y-m-d H:i:s');
        $statement->execute([
            'catalog_caption' => $validated['catalog_caption'],
            'public_description' => $validated['public_description'],
            'public_specifications' => json_encode(artwork_public_specifications($artwork), JSON_THROW_ON_ERROR),
            // Fill in what is empty, never overwrite what the artist typed.
            // These are the artist's own words about how the work is found, and
            // running the writing again should not quietly replace them.
            'keywords' => $artistKeywords !== [] ? json_encode($artistKeywords, JSON_THROW_ON_ERROR) : json_encode($validated['keywords'], JSON_THROW_ON_ERROR),
            // The slug became a real public address earlier today, so it has to
            // be clean and unique within the studio. The AI has no idea what
            // other works are called, and two similar titles would otherwise
            // collide and leave one of them unreachable.
            // The slug is a public address. Once the artist has one, it may
            // already have been shared, and changing it breaks that link.
            'slug' => $artistSlug !== '' ? $artistSlug : record_clean_slug($user, $artworkId, (string) $validated['slug'], (string) ($artwork['title'] ?? '')),
            'seo_title' => $artistSeoTitle !== '' ? $artistSeoTitle : $validated['seo_title'],
            'seo_description' => $artistSeoDescription !== '' ? $artistSeoDescription : $validated['seo_description'],
            'visual_interpretation' => $validated['visual_interpretation'],
            'readiness_checks' => json_encode($validated['readiness_checks'], JSON_THROW_ON_ERROR),
            'warnings' => json_encode($validated['warnings'], JSON_THROW_ON_ERROR),
            'ai_status' => 'completed_review_required',
            'ai_provider' => nullable_text($usage['provider'] ?? null),
            'ai_model' => nullable_text($usage['model'] ?? null),
            'ai_completed_at' => $now,
            'updated_at' => $now,
            'id' => $artworkId,
            'studio_id' => (int) $user['studio_id'],
        ]);

        $attempt = $pdo->prepare(
            'INSERT INTO ai_completion_attempts (
                studio_id, artwork_id, requested_by_user_id, contract_version, provider, model,
                status, retry_number, input_tokens, output_tokens, reasoning_tokens,
                cost_amount, cost_currency, created_at, completed_at
             ) VALUES (
                :studio_id, :artwork_id, :requested_by_user_id, :contract_version, :provider, :model,
                :status, :retry_number, :input_tokens, :output_tokens, :reasoning_tokens,
                :cost_amount, :cost_currency, :created_at, :completed_at
             )'
        );
        $attempt->execute([
            'studio_id' => (int) $user['studio_id'],
            'artwork_id' => $artworkId,
            'requested_by_user_id' => (int) $user['id'],
            'contract_version' => AI_COMPLETION_CONTRACT_VERSION,
            'provider' => (string) ($usage['provider'] ?? 'unknown'),
            'model' => (string) ($usage['model'] ?? 'unknown'),
            'status' => 'completed',
            'retry_number' => max(0, (int) ($usage['retry_number'] ?? 0)),
            'input_tokens' => max(0, (int) ($usage['input_tokens'] ?? 0)),
            'output_tokens' => max(0, (int) ($usage['output_tokens'] ?? 0)),
            'reasoning_tokens' => max(0, (int) ($usage['reasoning_tokens'] ?? 0)),
            'cost_amount' => isset($usage['cost_amount']) ? (string) $usage['cost_amount'] : null,
            'cost_currency' => (string) ($usage['cost_currency'] ?? 'USD'),
            'created_at' => $now,
            'completed_at' => $now,
        ]);

        $pdo->commit();
        audit_event('artwork.ai_completion_applied', (int) $user['id'], (int) $user['studio_id'], [
            'artwork_id' => $artworkId,
            'contract_version' => AI_COMPLETION_CONTRACT_VERSION,
        ]);
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function artwork_public_specifications(array $artwork): array
{
    return [
        'category' => (string) $artwork['category'],
        'year' => (int) $artwork['year_created'],
        'dimensions' => [
            'height' => $artwork['height'],
            'width' => $artwork['width'],
            'depth' => $artwork['depth'],
            'unit' => (string) $artwork['dimension_unit'],
        ],
        'medium_materials' => (string) $artwork['medium_materials'],
        'support_materials' => $artwork['support_materials'],
        'edition' => $artwork['edition_text'],
        'weight' => $artwork['weight'] === null ? null : [
            'value' => $artwork['weight'],
            'unit' => $artwork['weight_unit'],
        ],
    ];
}
