<?php
declare(strict_types=1);
defined('STUDIO_OPS') || exit;

final class AccountCustomerDetailsException extends InvalidArgumentException
{
    public function __construct(public readonly string $reason,string $message)
    {
        parent::__construct($message);
    }
}

function account_customer_error(string $reason,string $message):never
{
    throw new AccountCustomerDetailsException($reason,$message);
}

function account_customer_validate_operator(string $operatorId):void
{
    if($operatorId===''||strlen($operatorId)>120||preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._:@-]*$/D',$operatorId)!==1){
        account_customer_error('invalid_operator','The account operator is invalid.');
    }
}

function account_customer_scoped_artist_name(PDO $pdo,int $studioId,string $fallback):string
{
    if(function_exists('studio_scoped_display_name'))return studio_scoped_display_name($studioId,$fallback);
    $q=$pdo->prepare("SELECT setting_value FROM studio_settings WHERE studio_id=? AND setting_key='public_artist_name' LIMIT 1");$q->execute([$studioId]);$stored=$q->fetchColumn();
    if($stored===false)return $fallback;$decoded=json_decode((string)$stored,true);$name=trim((string)(json_last_error()===JSON_ERROR_NONE?$decoded:$stored));return $name!==''?$name:$fallback;
}

function account_customer_row(PDO $pdo,string $accountId):array
{
    if(preg_match('/^[a-f0-9]{32}$/D',$accountId)!==1)account_customer_error('invalid_account_id','Choose an account.');
    $q=$pdo->prepare("SELECT l.account_id,l.studio_id,s.owner_user_id user_id,s.name studio_name,s.updated_at studio_updated_at,u.display_name artist_name,u.email,u.updated_at user_updated_at
        FROM account_lifecycle l
        JOIN studios s ON s.id=l.studio_id AND s.account_kind='artist' AND s.status='active'
        JOIN users u ON u.id=s.owner_user_id AND u.status='active'
        WHERE l.account_id=? AND l.state='active'");
    $q->execute([$accountId]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!is_array($row))account_customer_error('account_unavailable','This customer account is unavailable.');
    $row['artist_name']=account_customer_scoped_artist_name($pdo,(int)$row['studio_id'],(string)$row['artist_name']);
    return $row;
}

function account_customer_details_revision(array $row):string
{
    return hash('sha256',implode('|',[
        (string)$row['account_id'],(string)$row['studio_id'],(string)$row['user_id'],
        (string)$row['artist_name'],(string)$row['studio_name'],
        (string)$row['user_updated_at'],(string)$row['studio_updated_at'],
    ]));
}

function account_customer_pending_email(PDO $pdo,int $userId):?array
{
    $q=$pdo->prepare('SELECT new_email,expires_at FROM account_email_changes WHERE user_id=? AND used_at IS NULL AND expires_at>=? ORDER BY id DESC LIMIT 1');
    $q->execute([$userId,gmdate('Y-m-d H:i:s')]);$row=$q->fetch(PDO::FETCH_ASSOC);
    return is_array($row)?['email'=>(string)$row['new_email'],'expires_at'=>(string)$row['expires_at']]:null;
}

function account_customer_details_state(PDO $pdo,string $accountId):array
{
    $row=account_customer_row($pdo,$accountId);
    return [
        'artist_name'=>(string)$row['artist_name'],
        'studio_name'=>(string)$row['studio_name'],
        'email'=>(string)$row['email'],
        'details_revision'=>account_customer_details_revision($row),
        'pending_email'=>account_customer_pending_email($pdo,(int)$row['user_id']),
    ];
}

function account_customer_name(string $value,string $reason,string $message):string
{
    $value=trim($value);
    if($value===''||strlen($value)>320||preg_match('//u',$value)!==1)account_customer_error($reason,$message);
    return $value;
}

function account_customer_update_names(PDO $pdo,string $accountId,string $operatorId,string $artistName,string $studioName,string $expectedRevision):array
{
    account_customer_validate_operator($operatorId);
    $artistName=account_customer_name($artistName,'invalid_artist_name','Enter the artist name.');
    $studioName=account_customer_name($studioName,'invalid_studio_name','Enter the studio name.');
    if(preg_match('/^[a-f0-9]{64}$/D',$expectedRevision)!==1)account_customer_error('customer_details_stale','Reload the account before saving.');
    $row=account_customer_row($pdo,$accountId);
    if(!hash_equals(account_customer_details_revision($row),$expectedRevision))account_customer_error('customer_details_stale','These details changed. Reload the account before saving.');
    $now=gmdate('Y-m-d H:i:s');$owns=!$pdo->inTransaction();
    try{
        if($owns)$pdo->beginTransaction();
        $current=account_customer_row($pdo,$accountId);
        if(!hash_equals(account_customer_details_revision($current),$expectedRevision))account_customer_error('customer_details_stale','These details changed. Reload the account before saving.');
        if(hash_equals((string)$current['artist_name'],$artistName)&&hash_equals((string)$current['studio_name'],$studioName)){
            if($owns)$pdo->commit();
            return account_customer_details_state($pdo,$accountId);
        }
        $membershipCount=$pdo->prepare("SELECT COUNT(*) FROM studio_memberships WHERE user_id=? AND status='active'");$membershipCount->execute([(int)$current['user_id']]);$sharedIdentity=(int)$membershipCount->fetchColumn()>1;
        $userUpdated=true;
        if(!$sharedIdentity){$userUpdate=$pdo->prepare('UPDATE users SET display_name=?,updated_at=? WHERE id=? AND updated_at=?');$userUpdate->execute([$artistName,$now,(int)$current['user_id'],(string)$current['user_updated_at']]);$userUpdated=$userUpdate->rowCount()===1;}
        $studioUpdate=$pdo->prepare('UPDATE studios SET name=?,updated_at=? WHERE id=? AND updated_at=?');$studioUpdate->execute([$studioName,$now,(int)$current['studio_id'],(string)$current['studio_updated_at']]);
        if(!$userUpdated||$studioUpdate->rowCount()!==1)account_customer_error('customer_details_stale','These details changed. Reload the account before saving.');
        save_studio_setting($pdo,(int)$current['studio_id'],'public_artist_name',$artistName);
        save_studio_setting($pdo,(int)$current['studio_id'],'profile_display_name',$artistName);
        audit_event_required($pdo,'account.customer_names_changed',(int)$current['user_id'],(int)$current['studio_id'],['mm_operator_id'=>$operatorId,'fields'=>['artist_name','studio_name']]);
        if($owns)$pdo->commit();
    }catch(Throwable $error){
        if($owns&&$pdo->inTransaction())$pdo->rollBack();
        throw $error;
    }
    return account_customer_details_state($pdo,$accountId);
}

function account_customer_create_email_change(PDO $pdo,int $userId,int $studioId,string $currentEmail,string $displayName,string $newEmail,?string $operatorId=null):array
{
    $newEmail=strtolower(trim($newEmail));
    if(!filter_var($newEmail,FILTER_VALIDATE_EMAIL))account_customer_error('invalid_email','Enter a valid new sign-in email.');
    if(hash_equals(strtolower($currentEmail),$newEmail))account_customer_error('email_unchanged','Enter a different sign-in email.');
    $q=$pdo->prepare('SELECT id FROM users WHERE email=? AND id<>? LIMIT 1');$q->execute([$newEmail,$userId]);
    if($q->fetchColumn())account_customer_error('email_already_in_use','That email address is already in use.');
    $token=bin2hex(random_bytes(32));$now=gmdate('Y-m-d H:i:s');$expires=gmdate('Y-m-d H:i:s',time()+3600);
    $owns=!$pdo->inTransaction();
    try{
        if($owns)$pdo->beginTransaction();
        $pdo->prepare('UPDATE account_email_changes SET used_at=? WHERE user_id=? AND used_at IS NULL')->execute([$now,$userId]);
        $pdo->prepare('INSERT INTO account_email_changes(user_id,new_email,token_hash,expires_at,created_at) VALUES(?,?,?,?,?)')->execute([$userId,$newEmail,hash('sha256',$token),$expires,$now]);
        audit_event_required($pdo,'account.email_change_requested',$userId,$studioId,['source'=>$operatorId===null?'studio':'master_manager']+($operatorId===null?[]:['mm_operator_id'=>$operatorId]));
        if($owns)$pdo->commit();
    }catch(Throwable $error){
        if($owns&&$pdo->inTransaction())$pdo->rollBack();
        throw $error;
    }
    $link=canonical_studio_url(url('confirm-email-change',['token'=>$token]));
    $delivery=send_email($studioId,$newEmail,$displayName,'Confirm your new Museum.Studio email',"Use this link within one hour to confirm your new sign-in email:\n\n{$link}\n\nIf you did not request this, do not use the link.",'account-email-change:'.$userId);
    if($delivery!=='sent'){
        $pdo->prepare('UPDATE account_email_changes SET used_at=? WHERE user_id=? AND token_hash=? AND used_at IS NULL')->execute([gmdate('Y-m-d H:i:s'),$userId,hash('sha256',$token)]);
        account_customer_error('email_confirmation_not_sent','The confirmation email could not be sent. The current email was not changed.');
    }
    send_email($studioId,$currentEmail,$displayName,'A change to your Museum.Studio email was requested',"Someone requested a new sign-in email for your Museum.Studio account. Your current email still works until the new address is confirmed.\n\nIf this was not you, reset your password now.",'account-email-change-alert:'.$userId);
    return ['pending_email'=>$newEmail,'expires_at'=>$expires];
}

function account_customer_request_email_change(PDO $pdo,string $accountId,string $operatorId,string $newEmail):array
{
    account_customer_validate_operator($operatorId);$row=account_customer_row($pdo,$accountId);
    return account_customer_create_email_change($pdo,(int)$row['user_id'],(int)$row['studio_id'],(string)$row['email'],(string)$row['artist_name'],$newEmail,$operatorId);
}
