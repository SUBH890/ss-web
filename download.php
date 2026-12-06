<?php
require __DIR__.'/lib.php';
header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');

if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST'){
    http_response_code(405);
    header('Allow: POST');
    exit('Use the secure order result page to request a download.');
}
$reference=is_string($_POST['ref']??null)?$_POST['ref']:'';
$token=is_string($_POST['token']??null)?$_POST['token']:'';
$ipHash=hash('sha256',(string)($_SERVER['REMOTE_ADDR']??''));
$userAgent=substr(is_string($_SERVER['HTTP_USER_AGENT']??null)?$_SERVER['HTTP_USER_AGENT']:'',0,255);

try{
    $pdo=db();
    $pdo->beginTransaction();
    $query=$pdo->prepare(
        'SELECT o.*,p.download_path,p.file_name,p.name product_name
         FROM orders o JOIN products p ON p.id=o.product_id
         WHERE o.order_ref=? FOR UPDATE'
    );
    $query->execute([$reference]);
    $order=$query->fetch();
    $recordEvent=static function(?array $entry,string $status,string $reason,?string $sourceId=null)use($pdo,$ipHash,$userAgent):void{
        $event=$pdo->prepare(
            'INSERT INTO download_events(source_download_id,order_id,product_id,customer_email,status,failure_reason,ip_hash,user_agent)
             VALUES(?,?,?,?,?,?,?,?)'
        );
        $event->execute([
            $sourceId,
            $entry?(int)$entry['id']:null,
            $entry?(int)$entry['product_id']:null,
            $entry?(string)$entry['email']:null,
            $status,
            $status==='failure'?$reason:null,
            $ipHash,
            $userAgent
        ]);
    };
    if(!$order){
        $recordEvent(null,'failure','invalid_reference');
        $pdo->commit();
        http_response_code(403);
        exit('Download unavailable. Check your payment or contact support.');
    }
    if($order['payment_status']!=='paid'){
        $reason=in_array($order['payment_status'],['pending'],true)?'payment_pending':'payment_not_paid';
        $recordEvent($order,'failure',$reason);
        $pdo->commit();
        http_response_code(403);
        exit('Download unavailable. Check your payment or contact support.');
    }
    if(!is_string($order['download_token_hash'])||$token===''||strlen($token)>256||
       !hash_equals($order['download_token_hash'],hash('sha256',$token))){
        $recordEvent($order,'failure','invalid_token');
        $pdo->commit();
        http_response_code(403);
        exit('Download unavailable. Check your payment or contact support.');
    }
    $expiresAt=strtotime((string)($order['download_expires_at']??''));
    if($expiresAt===false||$expiresAt<time()){
        $recordEvent($order,'failure','expired');
        $pdo->commit();
        http_response_code(403);
        exit('Download unavailable. Check your payment or contact support.');
    }
    if((int)$order['download_count']>=(int)$order['download_limit']){
        $recordEvent($order,'failure','limit_reached');
        $pdo->commit();
        http_response_code(429);
        exit('Download limit reached. Contact support if you need help.');
    }
    try{
        $path=is_string($order['download_path'])?private_storage_file($order['download_path']):null;
    }catch(RuntimeException $error){
        error_log('RENDERX download storage error: '.$error->getMessage());
        $recordEvent($order,'failure','storage_unavailable');
        $pdo->commit();
        http_response_code(503);
        exit('Download is temporarily unavailable. Please try again later.');
    }
    if(!$path){
        $recordEvent($order,'failure','file_missing');
        $pdo->commit();
        http_response_code(404);
        exit('File not found. Contact support.');
    }
    $file=fopen($path,'rb');
    if($file===false){
        error_log('RENDERX could not open a private product file for download.');
        $recordEvent($order,'failure','file_unavailable');
        $pdo->commit();
        http_response_code(503);
        exit('Download is temporarily unavailable. Please try again later.');
    }

    $download=$pdo->prepare(
        'INSERT INTO downloads(order_id,product_id,email,ip_hash,user_agent) VALUES(?,?,?,?,?)'
    );
    $download->execute([
        (int)$order['id'],
        (int)$order['product_id'],
        (string)$order['email'],
        $ipHash,
        $userAgent
    ]);
    $downloadId=(string)$pdo->lastInsertId();
    $update=$pdo->prepare('UPDATE orders SET download_count=download_count+1 WHERE id=? AND payment_status=\'paid\'');
    $update->execute([(int)$order['id']]);
    if($update->rowCount()!==1){
        fclose($file);
        $recordEvent($order,'failure','payment_not_paid');
        $pdo->commit();
        http_response_code(403);
        exit('Download unavailable. Check your payment or contact support.');
    }
    $recordEvent($order,'success','',$downloadId);
    $pdo->commit();
}catch(PDOException $error){
    if(isset($pdo)&&$pdo instanceof PDO&&$pdo->inTransaction())$pdo->rollBack();
    error_log('RENDERX download database error: '.$error->getMessage());
    http_response_code(503);
    exit('Download service is temporarily unavailable. Please try again later.');
}

$downloadName=basename(str_replace('\\','/',(string)$order['file_name']));
$downloadName=preg_replace('/[\x00-\x1F\x7F"\\\\]/','_',$downloadName);
$fallbackName=preg_replace('/[^A-Za-z0-9._ -]/','_',$downloadName);
if(!is_string($fallbackName)||$fallbackName==='')$fallbackName='download';
header('Content-Type: application/octet-stream');
header('Content-Disposition: attachment; filename="'.$fallbackName.'"; filename*=UTF-8\'\''.rawurlencode($downloadName));
header('Content-Length: '.filesize($path));
fpassthru($file);
fclose($file);
