<?php
declare(strict_types=1);
defined('STUDIO_OPS') || exit;

require_once __DIR__ . '/artwork_ai_provider.php';
require_once __DIR__ . '/artwork_ai_slots.php';

const ARTWORK_AI_FIELDS = [
    'catalog_caption'=>'Catalog caption', 'public_description'=>'Description',
    'keywords'=>'Search keywords', 'seo_title'=>'Search title', 'seo_description'=>'Search description',
    'visual_interpretation'=>'Private image observations', 'readiness_checks'=>'Private readiness checks', 'warnings'=>'Private uncertainties',
];

function artwork_ai_assert_artist(array $user):void
{
    require_capability($user,'artworks.manage');
    if(($user['account_kind']??'artist')!=='artist')throw new InvalidArgumentException('Artwork completion is available in an artist studio.');
}

/** Excludes bookkeeping only; every saved fact, editorial field and image identity participates. */
function artwork_ai_fingerprint(array $artwork):string
{
    unset($artwork['updated_at'],$artwork['created_at'],$artwork['row_version'],$artwork['ai_status'],$artwork['ai_provider'],$artwork['ai_model'],$artwork['ai_completed_at']);
    ksort($artwork);
    return hash('sha256',json_encode($artwork,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
}

function artwork_ai_draft(array $user,int $artworkId,?int $draftId=null):?array
{
    $sql='SELECT * FROM artwork_ai_drafts WHERE studio_id=? AND artwork_id=?';
    $params=[(int)$user['studio_id'],$artworkId];
    if($draftId!==null){$sql.=' AND id=?';$params[]=$draftId;}else{$sql.=" AND status='ready'";}
    $stmt=db()->prepare($sql.' ORDER BY id DESC LIMIT 1');$stmt->execute($params);
    return $stmt->fetch()?:null;
}

function artwork_ai_request(array $user,int $artworkId,string $requestKey,bool $consented,?callable $provider=null):int
{
    artwork_ai_assert_artist($user);
    if(!$consented)throw new InvalidArgumentException('Confirm that you want Museum.Studio AI to use the main image, artwork facts and your private note for this draft.');
    if(!preg_match('/^[a-f0-9]{32}$/D',$requestKey))throw new InvalidArgumentException('Reload this artwork before asking for a draft.');
    $studioId=(int)$user['studio_id'];$pdo=db();$slot=null;
    $existing=$pdo->prepare('SELECT id,artwork_id,status FROM artwork_ai_drafts WHERE studio_id=? AND request_key=?');
    $existing->execute([$studioId,$requestKey]);
    if($prior=$existing->fetch()){
        if((int)$prior['artwork_id']!==$artworkId)throw new InvalidArgumentException('That request belongs to a different artwork.');
        if(in_array($prior['status'],['ready','applied','discarded'],true))return (int)$prior['id'];
        throw new InvalidArgumentException('This request was already sent. Reopen the Words tab to see its result. No second request was made.');
    }
    $artwork=get_artwork($studioId,$artworkId);
    if(!$artwork)throw new InvalidArgumentException('That artwork was not found.');
    $baseHash=artwork_ai_fingerprint($artwork);
    $image=artwork_ai_primary_image($artwork);
    $payload=artwork_ai_request_payload($artwork,$image);
    $inputHash=hash('sha256',$baseHash.$image['sha256'].json_encode($payload,JSON_THROW_ON_ERROR));
    $lock=$pdo->query("SELECT GET_LOCK('studio_artwork_ai_budget_v1',5)")->fetchColumn();
    if((int)$lock!==1)throw new InvalidArgumentException('Another artwork request is starting. Please try again in a moment.');
    try{
        // Recheck inside the common lock. No concurrent worker can reserve beyond the cap.
        $existing->execute([$studioId,$requestKey]);
        if($prior=$existing->fetch()){
            if((int)$prior['artwork_id']!==$artworkId||!in_array($prior['status'],['ready','applied','discarded'],true))
                throw new InvalidArgumentException('This request was already sent. Reopen the Words tab for its result.');
            return (int)$prior['id'];
        }
        $cache=$pdo->prepare("SELECT id FROM artwork_ai_drafts WHERE studio_id=? AND artwork_id=? AND input_hash=? AND status='ready' ORDER BY id DESC LIMIT 1");
        $cache->execute([$studioId,$artworkId,$inputHash]);
        if($cached=$cache->fetchColumn())return (int)$cached;
        if(!artwork_ai_available($user))throw new InvalidArgumentException('Museum.Studio AI is not enabled for this studio yet. You can save and write the artwork yourself.');
        $settings=artwork_ai_settings();$month=gmdate('Y-m-01 00:00:00');
        $allowance=artwork_ai_allowance($studioId);
        // A draft that failed on the writing service's side (timeout, busy, unusable answer), or whose request died, is not the artist's draft: it does not use the allowance.
        // The money reservation below still counts every row, so the spending cap is unchanged.
        $count=$pdo->prepare("SELECT COUNT(*) FROM artwork_ai_drafts WHERE studio_id=? AND created_at>=?
            AND NOT (status='failed' AND error_code IS NOT NULL AND error_code<>?)
            AND NOT (status='running' AND created_at<DATE_SUB(UTC_TIMESTAMP(),INTERVAL ".ARTWORK_AI_STALE_RUNNING_MINUTES." MINUTE))");
        $count->execute([$studioId,$allowance['since'],ARTWORK_AI_UNKNOWN_FAILURE]);
        if((int)$count->fetchColumn()>=min($settings['monthly_limit'],$allowance['limit']))throw new InvalidArgumentException('You have used this month’s AI drafts. More arrive on the 1st. Your saved drafts and manual editing are still available.');
        $spent=$pdo->prepare('SELECT COALESCE(SUM(reserved_microusd),0) FROM artwork_ai_drafts WHERE created_at>=?');$spent->execute([$month]);
        if((int)$spent->fetchColumn()+ARTWORK_AI_RESERVE_MICROUSD>$settings['budget_microusd'])
            throw new InvalidArgumentException('Artwork writing has reached its current allowance. Your saved work remains available to edit.');
        if((int)$pdo->query('SELECT COALESCE(SUM(reserved_microusd),0) FROM artwork_ai_drafts')->fetchColumn()+ARTWORK_AI_RESERVE_MICROUSD>$settings['total_budget_microusd'])
            throw new InvalidArgumentException('Artwork writing has reached its current allowance. Your saved work remains available to edit.');
        $pdo->beginTransaction();
        $row=$pdo->prepare('SELECT id FROM artworks WHERE id=? AND studio_id=? AND deleted_at IS NULL FOR UPDATE');$row->execute([$artworkId,$studioId]);
        $fresh=get_artwork($studioId,$artworkId);
        if(!$fresh||!hash_equals($baseHash,artwork_ai_fingerprint($fresh)))throw new InvalidArgumentException('This artwork changed. Reopen it before asking for a draft.');
        // Only a few drafts may wait on the writing service at once. When full, nothing is recorded, so nothing is used from the allowance.
        $slot=artwork_ai_slot_acquire($pdo);
        $pdo->prepare("INSERT INTO artwork_ai_drafts (studio_id,artwork_id,requested_by_user_id,request_key,input_hash,source_hash,primary_image_hash,model,status,reserved_microusd,consent_version,created_at) VALUES (?,?,?,?,?,?,?,?,'running',?,?,UTC_TIMESTAMP())")
            ->execute([$studioId,$artworkId,(int)$user['id'],$requestKey,$inputHash,$baseHash,$image['sha256'],ARTWORK_AI_MODEL,ARTWORK_AI_RESERVE_MICROUSD,ARTWORK_AI_CONSENT]);
        $draftId=(int)$pdo->lastInsertId();$pdo->commit();
    }catch(Throwable $e){
        if($pdo->inTransaction())$pdo->rollBack();
        if($e instanceof ArtworkAiBusyException)artwork_ai_note_busy($pdo,$studioId);
        throw $e;
    }
    finally{$pdo->query("SELECT RELEASE_LOCK('studio_artwork_ai_budget_v1')");}
    // Reservation is durable BEFORE contacting the provider. Failures keep the reservation:
    // a timeout cannot prove that the provider did not bill. Never automatically retry.
    // While the writing service works, the artist's session is unlocked (their other pages keep loading)
    // and the running slot is held; both are given back however this ends.
    $sessionId=artwork_ai_session_release();
    try{
        $receipt=($provider??'artwork_ai_openai')($payload,$settings['api_key']);
        $pdo->prepare("UPDATE artwork_ai_drafts SET status='ready',output_json=?,response_id=?,input_tokens=?,output_tokens=?,reasoning_tokens=?,reserved_microusd=?,completed_at=UTC_TIMESTAMP() WHERE id=? AND status='running'")
            ->execute([json_encode($receipt['output'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$receipt['response_id'],$receipt['input_tokens'],$receipt['output_tokens'],$receipt['reasoning_tokens'],$receipt['cost_microusd'],$draftId]);
        return $draftId;
    }catch(Throwable $e){
        $code=$e instanceof ArtworkAiProviderFailure?$e->failureCode:ARTWORK_AI_UNKNOWN_FAILURE;
        $pdo->prepare("UPDATE artwork_ai_drafts SET status='failed',error_code=?,completed_at=UTC_TIMESTAMP() WHERE id=? AND status='running'")->execute([$code,$draftId]);
        // Provider payloads, prompts and credentials never enter application logs.
        throw new InvalidArgumentException(t('ai.failed','The writing service did not finish this draft. Your artwork is saved, no automatic retry was made, and this did not use one of your drafts. You can write it yourself or try again later.'));
    }finally{
        artwork_ai_slot_release($pdo,$slot);
        artwork_ai_session_reopen($sessionId);
    }
}

/** Artist-edited text need not meet model prose minimums, but can only target editorial columns. */
function artwork_ai_review_values(array $posted):array
{
    $selected=$posted['use_fields']??[];
    if(!is_array($selected)||array_diff($selected,array_keys(ARTWORK_AI_FIELDS))!==[])
        throw new InvalidArgumentException('Choose only the writing fields shown in this review.');
    $limits=['catalog_caption'=>250,'public_description'=>1000,'seo_title'=>180,'seo_description'=>500,'visual_interpretation'=>10000];
    $values=[];
    foreach(array_unique($selected) as $field){
        $value=$posted['draft_'.$field]??'';
        if(!is_string($value))throw new InvalidArgumentException('Review the writing fields and try again.');
        $value=trim(str_replace(["\r\n","\r"],"\n",$value));
        if(isset($limits[$field])){
            if(mb_strlen($value)>$limits[$field])throw new InvalidArgumentException(ARTWORK_AI_FIELDS[$field].' is too long.');
            $values[$field]=$value===''?null:$value;
        }else{
            $items=$field==='keywords'?record_csv($value):record_lines($value);
            if(count($items)>30)throw new InvalidArgumentException('Keep each list to 30 entries or fewer.');
            foreach($items as $item)if(mb_strlen($item)>300)throw new InvalidArgumentException('Keep each list entry to 300 characters or fewer.');
            $values[$field]=json_encode($items,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        }
    }
    if(!$values)throw new InvalidArgumentException('Select at least one field to use, or discard this draft.');
    return $values;
}

function artwork_ai_apply(array $user,int $artworkId,int $draftId,array $posted):void
{
    artwork_ai_assert_artist($user);
    if(($posted['reviewed']??'')!=='1')throw new InvalidArgumentException('Read the selected text and confirm your review before using it.');
    $values=artwork_ai_review_values($posted);$pdo=db();$pdo->beginTransaction();
    try{
        $lock=$pdo->prepare('SELECT id FROM artworks WHERE id=? AND studio_id=? AND deleted_at IS NULL FOR UPDATE');$lock->execute([$artworkId,(int)$user['studio_id']]);
        $artwork=get_artwork((int)$user['studio_id'],$artworkId);
        $row=$pdo->prepare('SELECT * FROM artwork_ai_drafts WHERE id=? AND artwork_id=? AND studio_id=? FOR UPDATE');$row->execute([$draftId,$artworkId,(int)$user['studio_id']]);
        $draft=$row->fetch();
        if(!$artwork||!$draft)throw new InvalidArgumentException('That artwork draft was not found.');
        if($draft['status']==='applied'){$pdo->commit();return;}
        if($draft['status']!=='ready')throw new InvalidArgumentException('This draft is no longer waiting for review.');
        if(!hash_equals($draft['source_hash'],artwork_ai_fingerprint($artwork)))
            throw new InvalidArgumentException('The artwork changed after this draft was written. Your current work is protected. Copy any useful text into The words on this work below and click Save words, then discard this draft.');
        record_save_revision($user,$artwork,'Before using reviewed AI writing');
        $sets=[];$params=[];
        foreach($values as $field=>$value){$sets[]=$field.'=?';$params[]=$value;}
        $sets[]="ai_status='reviewed'";$sets[]="ai_provider='openai'";$sets[]='ai_model=?';$params[]=$draft['model'];
        $sets[]='ai_completed_at=?';$params[]=$draft['completed_at'];$sets[]='updated_at=UTC_TIMESTAMP()';
        $params[]=$artworkId;$params[]=(int)$user['studio_id'];
        $pdo->prepare('UPDATE artworks SET '.implode(',',$sets).' WHERE id=? AND studio_id=?')->execute($params);
        $pdo->prepare("UPDATE artwork_ai_drafts SET status='applied',reviewed_by_user_id=?,reviewed_at=UTC_TIMESTAMP() WHERE id=?")->execute([(int)$user['id'],$draftId]);
        record_history_add($user,$artworkId,'ai_reviewed','You reviewed and used AI writing: '.implode(', ',array_map(static fn($field)=>ARTWORK_AI_FIELDS[$field],array_keys($values))).'. The previous version is saved.');
        $pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}

function artwork_ai_discard(array $user,int $artworkId,int $draftId):void
{
    artwork_ai_assert_artist($user);
    db()->prepare("UPDATE artwork_ai_drafts SET status='discarded',reviewed_by_user_id=?,reviewed_at=UTC_TIMESTAMP() WHERE id=? AND artwork_id=? AND studio_id=? AND status='ready'")
        ->execute([(int)$user['id'],$draftId,$artworkId,(int)$user['studio_id']]);
}

/** A second submission of an intake form opens its saved artwork instead of duplicating it. */
function artwork_ai_intake_key():string
{
    $key=bin2hex(random_bytes(16));$_SESSION['artwork_intakes'][$key]=0;
    $_SESSION['artwork_intakes']=array_slice((array)$_SESSION['artwork_intakes'],-30,null,true);
    return $key;
}

function artwork_ai_last_status(array $user,int $artworkId):string
{
    $stmt=db()->prepare('SELECT status FROM artwork_ai_drafts WHERE studio_id=? AND artwork_id=? ORDER BY id DESC LIMIT 1');
    $stmt->execute([(int)$user['studio_id'],$artworkId]);
    return (string)($stmt->fetchColumn()?:'');
}

function render_artwork_ai_panel(array $user,array $artwork):void
{
    if(($user['account_kind']??'artist')!=='artist')return;
    $id=(int)$artwork['id'];$draft=artwork_ai_draft($user,$id);$action=url('artwork',['id'=>$id,'tab'=>'words']);
    if($draft){
        $output=json_decode($draft['output_json'],true,32,JSON_THROW_ON_ERROR);
        $stale=!hash_equals($draft['source_hash'],artwork_ai_fingerprint($artwork));
        $published=$artwork['record_status']==='published';
        ?>
        <section class="record-panel artwork-ai-review" aria-labelledby="ai-review-title">
          <h2 id="ai-review-title"><?=h(t('ai.review.title','Your writing is ready to review'))?></h2>
          <?php // Two plain choices first, so that anyone understands them. ?>
          <p class="artwork-ai-choices"><?=h(t('ai.review.choices','You have two choices. Use it: read and edit the writing below, then click Use selected text. Or discard it and write your own words instead.'))?></p>
          <p><?= $published?h(t('ai.review.published','Your published writing stays as it is until you use the selected text.')):h(t('ai.review.private','Nothing is saved to your work until you click Use selected text. The work stays private until you publish it.')) ?></p>
          <?php if($stale): ?><p role="alert" class="record-warning"><?=h(t('ai.review.stale','This work changed after the draft was written, so it can no longer be used as it is. Copy any useful text into The words on this work below and click Save words, then discard this draft.'))?></p><?php endif ?>
          <form class="record-tab-form" method="post" action="<?=h($action)?>">
            <?=csrf_field()?><input type="hidden" name="record_section" value="ai_apply"><input type="hidden" name="return_tab" value="words"><input type="hidden" name="draft_id" value="<?=(int)$draft['id']?>">
            <?php foreach(ARTWORK_AI_FIELDS as $field=>$label):
              $value=$output[$field];$value=is_array($value)?implode($field==='keywords'?', ':"\n",$value):$value;
              // A section the draft left empty has nothing to review, so it is not shown.
              if(trim((string)$value)==='')continue;
              $current=in_array($field,['keywords','readiness_checks','warnings'],true)?record_json_text($artwork[$field]??null):(string)($artwork[$field]??'');
              $rows=match($field){'public_description'=>7,'visual_interpretation'=>4,default=>3};
              $max=match($field){'catalog_caption'=>250,'public_description'=>1000,'visual_interpretation'=>10000,'seo_title'=>180,'seo_description'=>500,default=>9300};
              ?>
              <div class="artwork-ai-field">
                <label class="record-checkbox"><input type="checkbox" name="use_fields[]" value="<?=h($field)?>"<?=trim($current)===''?' checked':''?><?= $stale?' disabled':''?>>Use <?=h(strtolower($label))?></label>
                <label><span class="sr-only"><?=h($label)?> draft</span><?php if(in_array($field,['catalog_caption','public_description'],true)): ?><small><span data-character-count="draft_<?=h($field)?>"><?=record_text_length($value)?></span> / <?=number_format($max)?></small><?php endif ?><textarea name="draft_<?=h($field)?>" rows="<?=$rows?>" maxlength="<?=$max?>" data-counted-field><?=h($value)?></textarea></label>
                <?php if(trim($current)!==''): ?><details><summary>Compare with saved <?=h(strtolower($label))?></summary><p class="artwork-ai-current"><?=h($current)?></p></details><?php endif ?>
              </div>
            <?php endforeach ?>
            <p class="artwork-ai-keep-note"><?=h(t('ai.review.unticked','Ticked sections are saved. A section that already has your own writing starts unticked. Artwork facts and the page address never change.'))?></p>
            <div class="artwork-ai-decide">
              <label class="record-checkbox"><input type="checkbox" name="reviewed" value="1" required<?= $stale?' disabled':''?>><?=h(t('ai.review.confirm','I have read the selected text and checked that it accurately describes my work.'))?></label>
              <div class="artwork-ai-actions">
                <button class="button button--primary" type="submit"<?= $stale?' disabled':''?>><?=$published?h(t('ai.review.use_published','Update published text')):h(t('ai.review.use','Use selected text'))?></button>
                <button class="button button--secondary" type="submit" form="artwork-ai-discard-<?=(int)$draft['id']?>"><?=h(t('ai.review.discard','Discard this draft'))?></button>
              </div>
              <p class="artwork-ai-actions-note"><?=h(t('ai.review.actions_note','Use selected text saves the ticked writing to this work. Discard this draft throws it away, and empty fields open so you can write your own.'))?></p>
            </div>
          </form>
          <form method="post" action="<?=h($action)?>" class="artwork-ai-discard" id="artwork-ai-discard-<?=(int)$draft['id']?>" data-delete-label="the AI draft for <?=h($artwork['title'])?>"><?=csrf_field()?><input type="hidden" name="record_section" value="ai_discard"><input type="hidden" name="return_tab" value="words"><input type="hidden" name="draft_id" value="<?=(int)$draft['id']?>"></form>
        </section>
        <?php
    }else{
        $enabled=artwork_ai_available($user);
        // AI writing is not offered in this release: with no draft waiting and no availability, nothing is shown.
        if(!$enabled)return;
        // Once a draft was used or discarded, a new draft is offered as one quiet line, never a second big panel (owner, 24 October 2026).
        $lastStatus=$enabled?artwork_ai_last_status($user,$id):'';
        $discarded=in_array($lastStatus,['discarded','applied'],true);
        ?>
        <section class="record-panel artwork-ai-start">
          <?php if($discarded): ?><details class="artwork-ai-redraft"><summary><?=$lastStatus==='discarded'?h(t('ai.redraft.link','Changed your mind? Let Museum.Studio write a new draft')):h(t('ai.redraft.again','Want a fresh draft? Let Museum.Studio write a new one'))?></summary><?php endif ?>
          <h2>Let <span class="artwork-ai-wordmark"><em>MUSEUM</em>.STUDIO</span> finish your entry</h2>
          <p class="artwork-ai-edit-note">You can edit this at any time.</p>
          <?php if($enabled): ?>
          <form class="record-tab-form" method="post" action="<?=h($action)?>" data-artwork-ai-form>
            <?=csrf_field()?><input type="hidden" name="record_section" value="ai_generate"><input type="hidden" name="return_tab" value="words"><input type="hidden" name="ai_request_key" value="<?=bin2hex(random_bytes(16))?>">
            <label>Your note about this work <span class="optional">Needed for Museum.Studio to finish your entry</span><textarea name="concept_note" rows="4" maxlength="1200" placeholder="In only a few words, describe what inspired the work, what it shows or means, the mood you intended, and any material, process, or detail the image cannot explain."><?=h($artwork['concept_note']??'')?></textarea><span class="client-error" data-artwork-note-error aria-live="polite"></span><small>Meaning, context, or details the photograph cannot explain. Leave out private information about other people.</small></label>
            <input type="hidden" name="ai_consent" value="1">
            <button class="record-save" type="submit">Yes, finish my entry</button><p data-artwork-ai-progress role="status" hidden>Museum.Studio AI is finishing your entry. This may take a minute. Your saved artwork is safe.</p>
          </form>
          <?php else: ?><p>Artwork writing is not enabled for this studio yet. You can complete every field below yourself.</p><?php endif ?>
          <?php if($discarded): ?></details><?php endif ?>
        </section>
        <?php
    }
}
