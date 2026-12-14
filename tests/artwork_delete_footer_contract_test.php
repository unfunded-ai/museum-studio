<?php

declare(strict_types=1);

define('STUDIO_OPS', true);

function h(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function url(string $page, array $params = []): string
{
    return '/' . $page . ($params === [] ? '' : '?' . http_build_query($params));
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="test">';
}

require dirname(__DIR__) . '/public/app/record.php';

function footer_contract_check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

footer_contract_check(function_exists('render_artwork_delete_footer'), 'The artwork record has no dedicated bottom-of-page deletion control.');

ob_start();
render_artwork_delete_footer(['title' => 'A Letter Left Open'], 42, 'facts');
$html = (string) ob_get_clean();

footer_contract_check(substr_count($html, 'Delete artwork entry') === 1, 'The dedicated delete button must use the owner-approved label exactly once.');
footer_contract_check(str_contains($html, 'class="record-delete-zone"'), 'The delete form must live in its own bottom-of-page zone.');
footer_contract_check(str_contains($html, 'name="record_section" value="delete"'), 'The bottom delete control must submit the existing protected delete action.');
footer_contract_check(str_contains($html, 'name="return_tab" value="facts"'), 'The delete action must preserve the active artwork tab when validation refuses the request.');
footer_contract_check(str_contains($html, 'data-delete-label="A Letter Left Open from your catalog"'), 'The delete warning must identify the artwork being deleted.');
footer_contract_check(!str_contains($html, 'Remove this work'), 'The obsolete hidden delete label must not remain in the dedicated footer control.');

echo "PASS artwork deletion has one named bottom-of-page control wired to the protected recovery action\n";
