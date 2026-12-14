<?php
declare(strict_types=1);
defined('STUDIO_OPS') || exit;

function artwork_order_version(array $works): string
{
    return hash('sha256',implode(',',array_map('intval',array_column($works,'id'))));
}

/** Validate the complete catalogue, not only rows currently visible in a filter. */
function artwork_order_ids(mixed $raw): array
{
    if (!is_string($raw) || $raw==='' || strlen($raw)>1000000 || !preg_match('/\A[1-9][0-9]*(?:,[1-9][0-9]*)*\z/D',$raw)) {
        throw new InvalidArgumentException('The artwork order is invalid. Reload Your works and try again.');
    }
    $ids=explode(',',$raw);
    foreach ($ids as $id) {
        if (filter_var($id,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])===false) {
            throw new InvalidArgumentException('The artwork order contains an invalid record.');
        }
    }
    if (count(array_unique($ids))!==count($ids)) throw new InvalidArgumentException('A work appeared twice in the order.');
    return array_map('intval',$ids);
}

function save_artwork_order(PDO $pdo,int $studioId,array $ids,string $expected): void
{
    if ($pdo->inTransaction()) throw new RuntimeException('Artwork ordering cannot join another transaction.');
    if ($studioId<1 || !preg_match('/\A[a-f0-9]{64}\z/D',$expected)) {
        throw new InvalidArgumentException('Reload Your works before saving the order.');
    }
    $pdo->beginTransaction();
    try {
        $query=$pdo->prepare('SELECT id FROM artworks WHERE studio_id=:studio_id AND deleted_at IS NULL
            ORDER BY CASE WHEN sort_order=0 THEN 0 ELSE 1 END,sort_order,created_at DESC,id DESC FOR UPDATE');
        $query->execute(['studio_id'=>$studioId]);
        $current=array_map('intval',$query->fetchAll(PDO::FETCH_COLUMN));
        if (!hash_equals(hash('sha256',implode(',',$current)),$expected)) {
            throw new InvalidArgumentException('The catalog changed since you opened it. Reload Your works before arranging it again.');
        }
        if (count($ids)!==count($current) || count(array_unique($ids))!==count($ids) || array_diff($ids,$current)!==[]) {
            throw new InvalidArgumentException('The order must contain every work in this account exactly once.');
        }
        $update=$pdo->prepare('UPDATE artworks SET sort_order=:position WHERE id=:id AND studio_id=:studio_id AND deleted_at IS NULL');
        foreach ($ids as $position=>$id) $update->execute(['position'=>$position+1,'id'=>$id,'studio_id'=>$studioId]);
        if (!$pdo->commit()) throw new RuntimeException('Artwork order commit failed.');
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

function artwork_order_tools(array $works): string
{
    ob_start(); ?>
    <input type="hidden" name="artwork_order_version" value="<?=h(artwork_order_version($works))?>">
    <link rel="stylesheet" href="<?=h(asset_url('assets/catalogue-order.css'))?>">
    <?php /* An unsaved new order is kept in this browser per studio and signed-in person only (catalogue-order.js). */ ?>
    <details class="catalogue-arrange" data-catalogue-arrange data-keep-scope="<?=(int)(function_exists('active_studio_id')?active_studio_id():0)?>-<?=(int)($_SESSION['user_id']??0)?>">
      <summary>Arrange works</summary>
      <div class="catalogue-arrange-body">
        <h3>Choose the works you want to move</h3>
        <p>Tick the box beside each artwork name below. Use <strong>Search your works</strong> above to find a work. You can select several and move them together.</p>
        <div class="catalogue-selection-tools">
          <strong data-order-selection role="status">No works selected yet.</strong>
          <button type="button" class="button button--secondary" data-order-clear hidden>Clear selection</button>
        </div>
        <p class="catalogue-selection-note" data-order-selected-names hidden></p>
        <section class="catalogue-destination" data-order-destination hidden aria-label="Choose where the selected works go">
          <label class="catalogue-field">Where should they go?
            <select data-order-place>
              <option value="">Choose a place…</option>
              <option value="first">At the beginning</option>
              <option value="last">At the end</option>
              <option value="before">Before another work</option>
              <option value="after">After another work</option>
            </select>
          </label>
          <div data-order-anchor-picker hidden>
            <label class="catalogue-field">Find that work
              <input type="search" data-order-anchor-search placeholder="Search by title or reference" autocomplete="off">
            </label>
            <p class="catalogue-selection-note" data-order-anchor-hint>Type a title or reference. The works you selected to move are not listed here.</p>
            <div class="catalogue-anchor-results" data-order-anchor-results role="group" aria-label="Matching destination works"></div>
          </div>
          <p class="catalogue-order-review" data-order-review aria-live="polite" tabindex="-1">Choose where you want the selected works to appear.</p>
          <p>Nothing changes on your website until you save. Works moved together keep their order within the group.</p>
          <div class="catalogue-order-actions">
            <button type="submit" class="button button--primary" data-order-save disabled>Save new order</button>
            <button type="button" class="button button--secondary" data-order-cancel>Cancel</button>
          </div>
        </section>
      </div>
    </details>
    <script defer src="<?=h(asset_url('assets/catalogue-order.js'))?>"></script>
    <?php return (string)ob_get_clean();
}
