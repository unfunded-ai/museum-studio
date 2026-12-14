<?php
declare(strict_types=1);
define('STUDIO_OPS', true);
const APP_VERSION = 'mapping-resume-test';
require dirname(__DIR__) . '/public/app/schema.php';
$GLOBALS['mapping_resume_pdo'] = null;
function db(): PDO { return $GLOBALS['mapping_resume_pdo']; }
function config(string $key, mixed $default = null): mixed { return $default; }
function public_path(string $path = ''): string { return sys_get_temp_dir() . '/unused-import-resume/' . $path; }
function audit_event(string $type, ?int $userId = null, ?int $studioId = null, array $data = []): void {}
require dirname(__DIR__) . '/public/app/migrations.php';
require dirname(__DIR__) . '/public/app/platform.php';

function resume_check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
$host=getenv('STUDIO_TEST_DB_HOST')?:'127.0.0.1';
$port=(int)(getenv('STUDIO_TEST_DB_PORT')?:3306);
$username=getenv('STUDIO_TEST_DB_USER')?:'root';
$password=getenv('STUDIO_TEST_DB_PASSWORD')?:'root';
$database='studio_mapping_resume_'.bin2hex(random_bytes(8));
$server=new PDO("mysql:host={$host};port={$port};charset=utf8mb4",$username,$password,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$server->exec("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
try {
    $pdo=new PDO("mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4",$username,$password,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $GLOBALS['mapping_resume_pdo']=$pdo;
    migrate($pdo);
    $now=gmdate('Y-m-d H:i:s');
    $pdo->prepare("INSERT INTO users (email,password_hash,display_name,status,created_at,updated_at) VALUES ('resume@example.test','unused','Resume test','active',?,?)")->execute([$now,$now]);
    $uid=(int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO studios (owner_user_id,name,slug,country_code,currency_code,status,created_at,updated_at) VALUES (?,'Resume test','resume-test','US','USD','active',?,?)")->execute([$uid,$now,$now]);
    $sid=(int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO studio_memberships (studio_id,user_id,role,created_at) VALUES (?,?,'owner',?)")->execute([$sid,$uid,$now]);
    $owner=['id'=>$uid,'studio_id'=>$sid,'currency_code'=>'USD'];
    $pdo->prepare("INSERT INTO migration_batches (studio_id,created_by_user_id,product_scope,batch_token,source_type,matrix_row_id,preview_fingerprint,source_filename,status,headers_json,mapping_json,total_rows,created_at,updated_at) VALUES (?,?,'studio',?,'generic','AA-CSV-2026-09-ARTWORK',?,'resume.csv','uploaded',?,?,1,?,?)")->execute([$sid,$uid,hash('sha256','resume'),hash('sha256','resume-preview'),json_encode(['Title','Collections','Image URL']),json_encode(['title'=>'Title','series_text'=>'','images'=>'Image URL']),$now,$now]);
    $bid=(int)$pdo->lastInsertId();
    $batch=$pdo->query('SELECT * FROM migration_batches WHERE id='.$bid)->fetch();
    $cells=migration_media_enqueue(['Title'=>'Resume work','Collections'=>'Keep this series','Image URL'=>'https://images.example.test/front.jpg'],migration_media_binding($batch,2),str_repeat('k',32),$now);
    $pdo->prepare('INSERT INTO migration_rows (studio_id,batch_id,source_row_number,raw_json,created_at,updated_at) VALUES (?,?,2,?,?,?)')->execute([$sid,$bid,json_encode($cells),$now,$now]);
    $pdo->exec("UPDATE migration_url_queue SET status='leased',lease_expires_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 5 MINUTE) WHERE batch_id=".$bid);
    $mapping=['title'=>'Title','series_text'=>'Collections','images'=>'Image URL'];
    foreach ([1,2] as $attempt) {
        $pending=false;
        try { migration_analyze($owner,$batch,$mapping); }
        catch (InvalidArgumentException $e) { $pending=str_contains($e->getMessage(),'images are being prepared'); }
        resume_check($pending,'The active image lease must return the pending-preview message');
        $batch=$pdo->query('SELECT * FROM migration_batches WHERE id='.$bid)->fetch();
        $mapping=json_decode($batch['mapping_json'],true);
        resume_check(($mapping['series_text']??'')==='Collections','Manual Collections mapping was lost while images were pending');
        resume_check($batch['status']==='uploaded','Pending preview must not claim a reviewed batch');
    }
    $saved=$batch['mapping_json'];
    foreach (['foreign','invalid','revoked','demoted','completed'] as $case) {
        $actor=$owner;$chosen=$mapping;
        if($case==='foreign')$actor['id']=$uid+999;
        if($case==='invalid')$chosen['series_text']='Missing column';
        if($case==='revoked') {
            $pdo->exec("UPDATE studio_memberships SET status='inactive' WHERE studio_id=".$sid);
            $chosen['series_text']='';
        }
        if($case==='demoted') {
            $pdo->exec("UPDATE studio_memberships SET role='viewer' WHERE studio_id=".$sid);
            $chosen['series_text']='';
        }
        if($case==='completed')$pdo->exec("UPDATE migration_batches SET status='completed' WHERE id=".$bid);
        $rejected=false;
        try { migration_analyze($actor,$batch,$chosen); }
        catch (InvalidArgumentException) { $rejected=true; }
        resume_check($rejected,'Unsafe mapping update must be rejected: '.$case);
        resume_check($pdo->query('SELECT mapping_json FROM migration_batches WHERE id='.$bid)->fetchColumn()===$saved,'Rejected mapping request changed the saved choice');
        $pdo->exec("UPDATE studio_memberships SET status='active',role='owner' WHERE studio_id=".$sid);
    }
    resume_check((int)$pdo->query('SELECT COUNT(*) FROM artworks')->fetchColumn()===0,'Pending preview created artwork records');
    echo "PASS: pending image preview preserves manual mapping across retries and rejects stale or unauthorized changes.\n";
} finally {
    $server->exec("DROP DATABASE `{$database}`");
}
