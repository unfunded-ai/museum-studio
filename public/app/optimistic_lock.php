<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;

final class OptimisticLockException extends RuntimeException {}

function optimistic_request_lock(PDO $pdo, string $name): void
{
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') return;
    $name = substr($name, 0, 64);
    $key = spl_object_id($pdo) . ':' . $name;
    if (!empty($GLOBALS['studio_optimistic_request_locks'][$key])) return;
    $statement = $pdo->prepare('SELECT GET_LOCK(?,0)');
    $statement->execute([$name]);
    if ((int) $statement->fetchColumn() !== 1) throw new OptimisticLockException('Another save is already finishing. Wait a moment, then reload before trying again.');
    $GLOBALS['studio_optimistic_request_locks'][$key] = true;
    register_shutdown_function(static function () use ($pdo, $name, $key): void {
        if (empty($GLOBALS['studio_optimistic_request_locks'][$key])) return;
        try {
            $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute([$name]);
        } catch (Throwable) {
        }
        unset($GLOBALS['studio_optimistic_request_locks'][$key]);
    });
}

function optimistic_expected_version(array $input, string $field): int
{
    $raw=$input[$field]??null;
    if(!is_string($raw)&&!is_int($raw))throw new OptimisticLockException('This page is out of date. Reload it before saving.');
    $value=filter_var($raw,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
    if($value===false)throw new OptimisticLockException('This page is out of date. Reload it before saving.');
    return (int)$value;
}

function optimistic_claim_artwork(PDO $pdo,int $studioId,int $artworkId,int $expected):void
{
    optimistic_request_lock($pdo, 'studio-artwork-' . $studioId . '-' . $artworkId);
    $statement=$pdo->prepare('UPDATE artworks SET row_version=row_version+1 WHERE id=? AND studio_id=? AND row_version=? AND deleted_at IS NULL');
    $statement->execute([$artworkId,$studioId,$expected]);
    if($statement->rowCount()!==1)throw new OptimisticLockException('Another tab changed this work. Reload it to see the newest version; your stale save was not applied.');
}

function optimistic_claim_settings(PDO $pdo,int $studioId,int $expected):int
{
    optimistic_request_lock($pdo, 'studio-settings-' . $studioId);
    $ownsTransaction=!$pdo->inTransaction();if($ownsTransaction)$pdo->beginTransaction();
    try{
        $query=$pdo->prepare("SELECT setting_value FROM studio_settings WHERE studio_id=? AND setting_key='__settings_revision' FOR UPDATE");$query->execute([$studioId]);$raw=$query->fetchColumn();
        $decoded=$raw===false?1:json_decode((string)$raw,true);$current=$raw===false?1:(int)($decoded??$raw);
        if($current!==$expected)throw new OptimisticLockException('Another tab changed Settings. Reload Settings to see the newest version; your stale save was not applied.');
        $next=$current+1;$write=$pdo->prepare("INSERT INTO studio_settings(studio_id,setting_key,setting_value,updated_at)VALUES(?,'__settings_revision',?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value),updated_at=VALUES(updated_at)");$write->execute([$studioId,json_encode($next,JSON_THROW_ON_ERROR)]);
        if($ownsTransaction)$pdo->commit();return $next;
    }catch(Throwable $exception){if($ownsTransaction&&$pdo->inTransaction())$pdo->rollBack();throw $exception;}
}
