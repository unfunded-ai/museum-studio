<?php
declare(strict_types=1);
defined('STUDIO_OPS') || exit;

/** Publish only the owner-approved Alex Rowan demo samples, once, after site schema exists. */
function publish_approved_showcase_demo_artworks(PDO $pdo): void
{
    $migrationId='20260922_publish_alex_rowan_showcase_artworks';
    if(migration_is_applied($pdo,$migrationId))return;
    $sites=[18=>'alexrowanone',19=>'alexrowantwo',20=>'alexrowanthree'];
    foreach(array_keys($sites) as $studioId){
        if(!showcase_sample_publication_allowed($studioId))return;
    }
    try{
        $pdo->beginTransaction();
        // The ledger row is also a concurrency lock: only one request may claim it.
        record_migration($pdo,$migrationId);
        $q=$pdo->query("SELECT m.studio_id,m.slug FROM microsite_sites m JOIN studios s ON s.id=m.studio_id WHERE m.studio_id IN (18,19,20) AND m.is_online=1 AND s.status='active' AND s.account_kind='artist'");
        $found=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $site)$found[(int)$site['studio_id']]=(string)$site['slug'];
        if($found!=$sites)throw new RuntimeException('Protected showcase site identity did not match the approved demo list.');

        $read=$pdo->prepare('SELECT * FROM artworks WHERE studio_id=? AND is_sample=1 AND deleted_at IS NULL ORDER BY id');
        $image=$pdo->prepare('SELECT 1 FROM artwork_images WHERE artwork_id=? AND is_public=1 LIMIT 1');
        $publish=$pdo->prepare("UPDATE artworks SET record_status='published',public_site_visible=1,published_at=?,updated_at=? WHERE id=? AND studio_id=? AND is_sample=1 AND record_status='draft' AND deleted_at IS NULL");
        $history=$pdo->prepare("INSERT INTO artwork_history (studio_id,artwork_id,user_id,event_type,note,created_at) VALUES (?,?,NULL,'published',?,?)");
        $now=gmdate('Y-m-d H:i:s');
        foreach($sites as $studioId=>$slug){
            $read->execute([$studioId]);
            $artworks=$read->fetchAll(PDO::FETCH_ASSOC);
            if(count($artworks)!==20)throw new RuntimeException('Protected showcase sample count did not match the approved demo.');
            foreach($artworks as $artwork){
                $image->execute([(int)$artwork['id']]);
                $artwork['images']=$image->fetchColumn()?[1]:[];
                if(record_publish_missing($artwork)!==[] || (string)$artwork['catalogue_status']!=='active'){
                    throw new RuntimeException('A protected showcase sample is not ready to publish.');
                }
                if((string)$artwork['record_status']==='published' && (int)$artwork['public_site_visible']===1)continue;
                if((string)$artwork['record_status']!=='draft')throw new RuntimeException('Unexpected protected showcase publication state.');
                $publish->execute([$now,$now,(int)$artwork['id'],$studioId]);
                if($publish->rowCount()!==1)throw new RuntimeException('Protected showcase publication changed concurrently.');
                $history->execute([$studioId,(int)$artwork['id'],'Published for the owner-approved Alex Rowan showcase website.',$now]);
            }
        }
        $pdo->commit();
    }catch(Throwable $exception){
        if($pdo->inTransaction())$pdo->rollBack();
        if(migration_is_applied($pdo,$migrationId))return;
        error_log('Showcase demo publication was not applied: '.$exception->getMessage());
    }
}
