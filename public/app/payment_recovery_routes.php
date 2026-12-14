<?php

declare(strict_types=1);
defined('STUDIO_OPS')||exit;

function handle_payment_refresh_connection_route(array $user):never
{
    payment_require_connection_owner($user);
    try{
        if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST')throw new InvalidArgumentException('Check the connection from Payments.');
        verify_csrf();
        $result=payment_paypal_recheck(db(),new CurlPaymentHttpTransport(),$user,new DateTimeImmutable('now',new DateTimeZone('UTC')));
        if($result['code']==='checked')audit_event('payment_connection.checked',(int)$user['id'],(int)$user['studio_id'],['provider'=>'PayPal']);
        flash($result['ok']?'success':($result['code']==='unreachable'?'notice':'error'),$result['message']);
    }catch(Throwable $fault){
        error_log('PayPal check failed for studio '.(int)($user['studio_id']??0).': '.get_class($fault));
        flash('notice',$fault instanceof InvalidArgumentException?$fault->getMessage():payment_paypal_message('unreachable'));
    }
    redirect(url('getting-paid'));
}

function handle_payment_disconnect_route(array $user):never
{
    payment_require_connection_owner($user);
    try{
        if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST')throw new InvalidArgumentException('Disconnect PayPal from Payments.');
        verify_csrf();
        $result=payment_paypal_disconnect(db(),$user,new DateTimeImmutable('now',new DateTimeZone('UTC')));
        audit_event('payment_connection.disconnected',(int)$user['id'],(int)$user['studio_id'],['provider'=>'PayPal']);
        flash('success',$result['message']);
    }catch(Throwable $fault){
        error_log('PayPal disconnect failed for studio '.(int)($user['studio_id']??0).': '.get_class($fault));
        flash('error',$fault instanceof InvalidArgumentException?$fault->getMessage():'PayPal could not be disconnected. Try again.');
    }
    redirect(url('getting-paid'));
}
