<?php
require __DIR__.'/lib.php';
require_once __DIR__.'/payment.php';

final class PayPalWebhookMismatchException extends RuntimeException{}

header('Content-Type: application/json; charset=utf-8');
if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST'){
    http_response_code(405);
    header('Allow: POST');
    echo json_encode(['error'=>'Method not allowed.']);
    exit;
}
$contentLength=(int)($_SERVER['CONTENT_LENGTH']??0);
if($contentLength<1||$contentLength>1048576){
    http_response_code(413);
    echo json_encode(['error'=>'Webhook payload is invalid.']);
    exit;
}
$rawEvent=file_get_contents('php://input');
try{
    $event=is_string($rawEvent)?json_decode($rawEvent,true,64,JSON_THROW_ON_ERROR):null;
}catch(JsonException $error){
    $event=null;
}
if(!is_array($event)||!is_string($event['id']??null)||$event['id']===''||
   strlen($event['id'])>190||!is_string($event['event_type']??null)||strlen($event['event_type'])>100){
    http_response_code(400);
    echo json_encode(['error'=>'Webhook payload is invalid.']);
    exit;
}
$headers=[
    'auth_algo'=>$_SERVER['HTTP_PAYPAL_AUTH_ALGO']??'',
    'cert_url'=>$_SERVER['HTTP_PAYPAL_CERT_URL']??'',
    'transmission_id'=>$_SERVER['HTTP_PAYPAL_TRANSMISSION_ID']??'',
    'transmission_sig'=>$_SERVER['HTTP_PAYPAL_TRANSMISSION_SIG']??'',
    'transmission_time'=>$_SERVER['HTTP_PAYPAL_TRANSMISSION_TIME']??''
];
$cert=parse_url((string)$headers['cert_url']);
$paypalMode=$GLOBALS['CFG']['paypal']['mode']??'';
$allowedCertHosts=$paypalMode==='live'?['api.paypal.com']:['api.sandbox.paypal.com'];
if(!is_array($cert)||($cert['scheme']??'')!=='https'||
   !in_array(strtolower((string)($cert['host']??'')),$allowedCertHosts,true)||
   !str_starts_with((string)($cert['path']??''),'/v1/notifications/certs/')||
   (isset($cert['port'])&&(int)$cert['port']!==443)||
   isset($cert['user'])||isset($cert['pass'])||isset($cert['query'])||
   isset($cert['fragment'])||
!is_string($headers['auth_algo'])||trim($headers['auth_algo'])===''||strlen($headers['auth_algo'])>100||
!is_string($headers['transmission_id'])||trim($headers['transmission_id'])===''||strlen($headers['transmission_id'])>190||
!is_string($headers['transmission_sig'])||trim($headers['transmission_sig'])===''||strlen($headers['transmission_sig'])>2048||
!is_string($headers['transmission_time'])||trim($headers['transmission_time'])===''||strlen($headers['transmission_time'])>64){
    http_response_code(400);
    echo json_encode(['error'=>'Webhook signature headers are invalid.']);
    exit;
}
try{
    $verification=paypal_api_request('POST','/v1/notifications/verify-webhook-signature',[
        'auth_algo'=>$headers['auth_algo'],
        'cert_url'=>$headers['cert_url'],
        'transmission_id'=>$headers['transmission_id'],
        'transmission_sig'=>$headers['transmission_sig'],
        'transmission_time'=>$headers['transmission_time'],
        'webhook_id'=>(string)($GLOBALS['CFG']['paypal']['webhook_id']??''),
        'webhook_event'=>$event
    ]);
}catch(RuntimeException $error){
    error_log('RENDERX PayPal webhook verification service error: '.$error->getMessage());
    http_response_code(503);
    echo json_encode(['error'=>'Webhook verification is temporarily unavailable.']);
    exit;
}
if(($verification['verification_status']??null)!=='SUCCESS'){
    error_log('RENDERX rejected an unverified PayPal webhook.');
    http_response_code(400);
    echo json_encode(['error'=>'Webhook signature verification failed.']);
    exit;
}

$resource=is_array($event['resource']??null)?$event['resource']:[];
$eventType=$event['event_type'];
$providerOrderId=null;
$providerCaptureId=null;
$order=null;
$targetStatus=null;
try{
    $pdo=db();
    $related=$resource['supplementary_data']['related_ids']??[];
    if(!is_array($related))$related=[];
    if($eventType==='PAYMENT.CAPTURE.COMPLETED'){
        $providerOrderId=is_string($related['order_id']??null)?$related['order_id']:'';
        $providerCaptureId=is_string($resource['id']??null)?$resource['id']:'';
        if(!preg_match('/^[A-Z0-9-]{8,64}$/i',$providerOrderId)||
           !preg_match('/^[A-Z0-9-]{1,64}$/i',$providerCaptureId)){
            throw new PayPalWebhookMismatchException('PayPal capture identifiers are invalid.');
        }
        $query=$pdo->prepare("SELECT * FROM orders WHERE payment_provider='paypal' AND provider_order_id=? LIMIT 1");
        $query->execute([$providerOrderId]);
        $order=$query->fetch();
        $providerDetails=paypal_order_details($providerOrderId);
        if(!$order){
            $units=$providerDetails['purchase_units']??[];
            $referenceId=is_array($units)&&is_array($units[0]??null)?($units[0]['reference_id']??null):null;
            $customId=is_array($units)&&is_array($units[0]??null)?($units[0]['custom_id']??null):null;
            if(is_string($referenceId)&&$referenceId!==''&&$referenceId===$customId){
                $query=$pdo->prepare("SELECT * FROM orders WHERE payment_provider='paypal' AND order_ref=? LIMIT 1");
                $query->execute([$referenceId]);
                $order=$query->fetch();
            }
        }
        $verificationOrder=$order?:[];
        if($order&&($order['provider_order_id']===null||
           (is_string($order['provider_order_id'])&&hash_equals($order['provider_order_id'],$providerOrderId)))){
            $verificationOrder['provider_order_id']=$providerOrderId;
        }
        if(!$order||($resource['status']??null)!=='COMPLETED'||
           !is_string($verificationOrder['provider_order_id']??null)||
           !paypal_amount_matches($resource['amount']??null,(string)$order['amount'],(string)$order['currency'])){
            throw new PayPalWebhookMismatchException('Verified capture does not match an internal order.');
        }
        $verifiedCapture=paypal_verified_capture($providerDetails,$verificationOrder,$providerCaptureId);
        if($verifiedCapture===null)throw new PayPalWebhookMismatchException('PayPal order verification did not match the capture.');
        $order['provider_order_id']=$providerOrderId;
        $targetStatus='paid';
    }elseif($eventType==='CHECKOUT.ORDER.VOIDED'){
        $providerOrderId=is_string($resource['id']??null)?$resource['id']:'';
        $query=$pdo->prepare("SELECT * FROM orders WHERE payment_provider='paypal' AND provider_order_id=? LIMIT 1");
        $query->execute([$providerOrderId]);
        $order=$query->fetch();
        $providerDetails=$providerOrderId!==''?paypal_order_details($providerOrderId):[];
        if(!$order||($providerDetails['status']??null)!=='VOIDED'||
           !paypal_order_identity_matches($providerDetails,$order)){
            throw new PayPalWebhookMismatchException('Voided PayPal order verification did not match.');
        }
        $targetStatus='cancelled';
    }elseif($eventType==='PAYMENT.CAPTURE.DENIED'){
        $providerOrderId=is_string($related['order_id']??null)?$related['order_id']:'';
        $providerCaptureId=is_string($resource['id']??null)?$resource['id']:'';
        $query=$pdo->prepare("SELECT * FROM orders WHERE payment_provider='paypal' AND provider_order_id=? LIMIT 1");
        $query->execute([$providerOrderId]);
        $order=$query->fetch();
        $providerDetails=$providerOrderId!==''?paypal_order_details($providerOrderId):[];
        if(!$order||($resource['status']??null)!=='DENIED'||
           !paypal_order_identity_matches($providerDetails,$order)||
           paypal_verified_capture($providerDetails,$order)!==null){
            throw new PayPalWebhookMismatchException('Denied PayPal capture verification did not match.');
        }
        $targetStatus='failed';
    }elseif($eventType==='PAYMENT.CAPTURE.REFUNDED'){
        $providerCaptureId=is_string($related['capture_id']??null)
            ?$related['capture_id']
            :(is_string($resource['id']??null)?$resource['id']:'');
        $query=$pdo->prepare("SELECT * FROM orders WHERE payment_provider='paypal' AND provider_capture_id=? LIMIT 1");
        $query->execute([$providerCaptureId]);
        $order=$query->fetch();
        if(!$order||!preg_match('/^[A-Z0-9-]{1,64}$/i',$providerCaptureId)){
            throw new PayPalWebhookMismatchException('Refund does not match a known capture.');
        }
        $providerOrderId=(string)$order['provider_order_id'];
        $capture=paypal_api_request('GET','/v2/payments/captures/'.rawurlencode($providerCaptureId));
        $providerDetails=paypal_order_details((string)$order['provider_order_id']);
        if(($capture['id']??null)!==$providerCaptureId||
           !in_array($capture['status']??null,['REFUNDED','PARTIALLY_REFUNDED'],true)||
           !paypal_amount_matches($capture['amount']??null,(string)$order['amount'],(string)$order['currency'])||
           !paypal_order_identity_matches($providerDetails,$order)){
            throw new PayPalWebhookMismatchException('Refund verification did not match the original payment.');
        }
        $targetStatus=($capture['status']==='REFUNDED')?'refunded':'partially_refunded';
    }

    $pdo->beginTransaction();
    try{
        $insert=$pdo->prepare(
            'INSERT INTO payment_webhook_events(provider_event_id,event_type,provider_order_id,provider_capture_id,order_id,processing_status)
             VALUES(?,?,?,?,?,?)'
        );
        $insert->execute([
            $event['id'],
            $eventType,
            $providerOrderId!==''?$providerOrderId:null,
            $providerCaptureId!==''?$providerCaptureId:null,
            $order?(int)$order['id']:null,
            $targetStatus===null?'ignored':'processed'
        ]);
        if($order&&$targetStatus!==null){
            $locked=$pdo->prepare('SELECT payment_status,provider_order_id,provider_capture_id FROM orders WHERE id=? FOR UPDATE');
            $locked->execute([(int)$order['id']]);
            $current=$locked->fetch();
            if($current){
                if($current['provider_order_id']===null&&in_array($current['payment_status'],['pending','failed'],true)){
                    $associate=$pdo->prepare(
                        'UPDATE orders SET provider_order_id=? WHERE id=? AND provider_order_id IS NULL'
                    );
                    $associate->execute([$providerOrderId,(int)$order['id']]);
                    if($associate->rowCount()!==1)throw new PayPalWebhookMismatchException('PayPal order association changed during processing.');
                    $current['provider_order_id']=$providerOrderId;
                }elseif(!is_string($current['provider_order_id'])||
                        !hash_equals($current['provider_order_id'],(string)$providerOrderId)){
                    throw new PayPalWebhookMismatchException('PayPal order association does not match.');
                }
                if($targetStatus==='paid'){
                    if(in_array($current['payment_status'],['pending','failed'],true)){
                        $update=$pdo->prepare(
                            "UPDATE orders SET payment_status='paid',provider_capture_id=?,paid_at=NOW()
                             WHERE id=? AND payment_status IN ('pending','failed') AND provider_order_id=?"
                        );
                        $update->execute([$providerCaptureId,(int)$order['id'],$providerOrderId]);
                    }elseif($current['payment_status']==='paid'&&
                            is_string($current['provider_capture_id'])&&
                            hash_equals($current['provider_capture_id'],(string)$providerCaptureId)){
                        // A distinct verified event may report the same completed capture.
                    }elseif(in_array($current['payment_status'],['refunded','partially_refunded'],true)&&
                            is_string($current['provider_capture_id'])&&
                            hash_equals($current['provider_capture_id'],(string)$providerCaptureId)){
                        // A delayed capture event must not restore access after a verified refund.
                    }else{
                        throw new PayPalWebhookMismatchException('Conflicting PayPal payment event.');
                    }
                }elseif(in_array($targetStatus,['refunded','partially_refunded'],true)){
                    if(!in_array($current['payment_status'],['paid','refunded','partially_refunded'],true)){
                        throw new PayPalWebhookMismatchException('Refund event does not match a paid order.');
                    }
                    if(!($current['payment_status']==='refunded'&&$targetStatus==='partially_refunded')){
                        $update=$pdo->prepare('UPDATE orders SET payment_status=? WHERE id=? AND provider_order_id=?');
                        $update->execute([$targetStatus,(int)$order['id'],$providerOrderId]);
                    }
                }elseif($current['payment_status']==='pending'){
                    $update=$pdo->prepare('UPDATE orders SET payment_status=? WHERE id=? AND provider_order_id=? AND payment_status=\'pending\'');
                    $update->execute([$targetStatus,(int)$order['id'],$providerOrderId]);
                }
            }
        }
        $pdo->commit();
    }catch(PDOException $error){
        if($pdo->inTransaction())$pdo->rollBack();
        if($error->getCode()==='23000'&&(int)($error->errorInfo[1]??0)===1062){
            http_response_code(200);
            echo json_encode(['received'=>true,'duplicate'=>true]);
            exit;
        }
        throw $error;
    }catch(Throwable $error){
        if($pdo->inTransaction())$pdo->rollBack();
        throw $error;
    }
    http_response_code(200);
    echo json_encode(['received'=>true]);
}catch(PDOException $error){
    error_log('RENDERX PayPal webhook database error: '.$error->getMessage());
    http_response_code(503);
    echo json_encode(['error'=>'Webhook processing is temporarily unavailable.']);
}catch(PayPalWebhookMismatchException $error){
    error_log('RENDERX PayPal webhook verification mismatch: '.$error->getMessage());
    http_response_code(400);
    echo json_encode(['error'=>'Webhook event did not match a valid store payment.']);
}catch(RuntimeException $error){
    error_log('RENDERX PayPal webhook provider service error: '.$error->getMessage());
    http_response_code(503);
    echo json_encode(['error'=>'Webhook processing is temporarily unavailable.']);
}
