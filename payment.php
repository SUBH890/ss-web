<?php
declare(strict_types=1);

final class PayPalApiException extends RuntimeException{}

function paypal_settings():array{
    global $CFG;
    if(!payment_checkout_available()){
        throw new RuntimeException('PayPal checkout is not configured.');
    }
    return $CFG['paypal'];
}

function paypal_api_base():string{
    $settings=paypal_settings();
    return $settings['mode']==='live'
        ?'https://api-m.paypal.com'
        :'https://api-m.sandbox.paypal.com';
}

function paypal_http_request(string $method,string $url,array $headers,string $body='',?string $username=null,?string $password=null):array{
    if(!function_exists('curl_init'))throw new RuntimeException('The PHP cURL extension is required for PayPal.');
    $handle=curl_init($url);
    if($handle===false)throw new RuntimeException('Could not initialize the PayPal connection.');
    $options=[
        CURLOPT_CUSTOMREQUEST=>$method,
        CURLOPT_HTTPHEADER=>$headers,
        CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_CONNECTTIMEOUT=>10,
        CURLOPT_TIMEOUT=>25,
        CURLOPT_SSL_VERIFYPEER=>true,
        CURLOPT_SSL_VERIFYHOST=>2,
        CURLOPT_FOLLOWLOCATION=>false
    ];
    if($body!=='')$options[CURLOPT_POSTFIELDS]=$body;
    if($username!==null){
        $options[CURLOPT_USERPWD]=$username.':'.(string)$password;
        $options[CURLOPT_HTTPAUTH]=CURLAUTH_BASIC;
    }
    if(!curl_setopt_array($handle,$options)){
        curl_close($handle);
        throw new RuntimeException('Could not configure the PayPal connection.');
    }
    $response=curl_exec($handle);
    $status=(int)curl_getinfo($handle,CURLINFO_RESPONSE_CODE);
    $transportError=$response===false?curl_error($handle):'';
    curl_close($handle);
    if($response===false){
        error_log('RENDERX PayPal transport error: '.$transportError);
        throw new RuntimeException('PayPal is temporarily unavailable.');
    }
    try{
        $decoded=json_decode($response,true,64,JSON_THROW_ON_ERROR);
    }catch(JsonException $error){
        error_log('RENDERX PayPal returned an invalid response (HTTP '.$status.').');
        throw new RuntimeException('PayPal returned an invalid response.',0,$error);
    }
    if(!is_array($decoded)){
        error_log('RENDERX PayPal returned an unexpected response (HTTP '.$status.').');
        throw new RuntimeException('PayPal returned an unexpected response.');
    }
    if($status<200||$status>=300){
        error_log('RENDERX PayPal API request rejected (HTTP '.$status.').');
        throw new PayPalApiException('PayPal rejected the request.',$status);
    }
    return $decoded;
}

function paypal_access_token():string{
    static $accessToken=null;
    static $expiresAt=0;
    if(is_string($accessToken)&&$expiresAt>time()+30)return $accessToken;
    $settings=paypal_settings();
    $response=paypal_http_request(
        'POST',
        paypal_api_base().'/v1/oauth2/token',
        ['Accept: application/json','Accept-Language: en_US','Content-Type: application/x-www-form-urlencoded'],
        'grant_type=client_credentials',
        $settings['client_id'],
        $settings['secret']
    );
    if(!is_string($response['access_token']??null)||$response['access_token']===''){
        throw new RuntimeException('PayPal did not provide an access token.');
    }
    $accessToken=$response['access_token'];
    $expiresAt=time()+max(60,(int)($response['expires_in']??300));
    return $accessToken;
}

function paypal_api_request(string $method,string $path,?array $payload=null,?string $requestId=null):array{
    if(!preg_match('#^/[A-Za-z0-9/_-]+$#',$path))throw new InvalidArgumentException('Invalid PayPal API path.');
    $headers=['Accept: application/json','Authorization: Bearer '.paypal_access_token()];
    $body='';
    if($payload!==null){
        $headers[]='Content-Type: application/json';
        try{
            $body=json_encode($payload,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
        }catch(JsonException $error){
            throw new RuntimeException('Could not prepare the PayPal request.',0,$error);
        }
    }
    if($requestId!==null)$headers[]='PayPal-Request-Id: '.$requestId;
    return paypal_http_request($method,paypal_api_base().$path,$headers,$body);
}

function paypal_approval_url_is_valid(string $url):bool{
    $settings=paypal_settings();
    $parts=parse_url($url);
    $allowedHosts=$settings['mode']==='live'?['www.paypal.com']:['www.sandbox.paypal.com'];
    return is_array($parts)&&($parts['scheme']??'')==='https'&&
        in_array(strtolower((string)($parts['host']??'')),$allowedHosts,true)&&
        (!isset($parts['port'])||(int)$parts['port']===443)&&
        !isset($parts['user'])&&!isset($parts['pass'])&&!isset($parts['fragment']);
}

function paypal_create_order(array $order,string $productName):array{
    $siteUrl=rtrim((string)($GLOBALS['CFG']['site_url']??''),'/');
    $reference=rawurlencode((string)$order['order_ref']);
    $safeName=trim(preg_replace('/[\x00-\x1F\x7F]/',' ',strip_tags($productName)));
    $payload=[
        'intent'=>'CAPTURE',
        'purchase_units'=>[[
            'reference_id'=>(string)$order['order_ref'],
            'custom_id'=>(string)$order['order_ref'],
            'invoice_id'=>(string)$order['order_ref'],
            'description'=>substr($safeName,0,127),
            'amount'=>[
                'currency_code'=>(string)$order['currency'],
                'value'=>(string)$order['amount']
            ]
        ]],
        'payment_source'=>[
            'paypal'=>[
                'experience_context'=>[
                    'brand_name'=>'RENDERX',
                    'landing_page'=>'NO_PREFERENCE',
                    'payment_method_preference'=>'IMMEDIATE_PAYMENT_REQUIRED',
                    'shipping_preference'=>'NO_SHIPPING',
                    'user_action'=>'PAY_NOW',
                    'return_url'=>$siteUrl.'/payment-result.php?ref='.$reference,
                    'cancel_url'=>$siteUrl.'/payment-result.php?ref='.$reference.'&state=cancelled'
                ]
            ]
        ]
    ];
    $response=paypal_api_request('POST','/v2/checkout/orders',$payload,(string)$order['order_ref']);
    $providerOrderId=$response['id']??null;
    $approvalUrl=null;
    foreach(($response['links']??[]) as $link){
        if(!is_array($link)||!in_array($link['rel']??'',['approve','payer-action'],true)||!is_string($link['href']??null))continue;
        if(paypal_approval_url_is_valid($link['href'])){
            $approvalUrl=$link['href'];
            break;
        }
    }
    if(!is_string($providerOrderId)||!preg_match('/^[A-Z0-9-]{8,64}$/i',$providerOrderId)||!$approvalUrl){
        throw new RuntimeException('PayPal returned an incomplete checkout response.');
    }
    return ['id'=>$providerOrderId,'approval_url'=>$approvalUrl];
}

function paypal_order_details(string $providerOrderId):array{
    if(!preg_match('/^[A-Z0-9-]{8,64}$/i',$providerOrderId))throw new InvalidArgumentException('Invalid PayPal order reference.');
    return paypal_api_request('GET','/v2/checkout/orders/'.rawurlencode($providerOrderId));
}

function paypal_capture_order(string $providerOrderId,string $internalReference):array{
    if(!preg_match('/^[A-Z0-9-]{8,64}$/i',$providerOrderId))throw new InvalidArgumentException('Invalid PayPal order reference.');
    try{
        paypal_api_request(
            'POST',
            '/v2/checkout/orders/'.rawurlencode($providerOrderId).'/capture',
            null,
            'cap-'.substr(hash('sha256',$internalReference),0,32)
        );
    }catch(PayPalApiException $error){
        if($error->getCode()!==422)throw $error;
    }
    return paypal_order_details($providerOrderId);
}

function paypal_amount_matches($providerAmount,string $expectedAmount,string $expectedCurrency):bool{
    if(!is_array($providerAmount)||!is_string($providerAmount['currency_code']??null)||
       !is_string($providerAmount['value']??null))return false;
    $actualCurrency=strtoupper($providerAmount['currency_code']);
    if($actualCurrency!==strtoupper($expectedCurrency))return false;
    $actual=paypal_amount_minor_units($providerAmount['value']);
    $expected=paypal_amount_minor_units($expectedAmount);
    return $actual!==null&&$actual===$expected;
}

function paypal_amount_minor_units($value):?int{
    if(!is_string($value)||!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/',trim($value)))return null;
    $parts=explode('.',trim($value),2);
    return ((int)$parts[0]*100)+(int)str_pad($parts[1]??'',2,'0');
}

function paypal_format_minor_units(int $minorUnits):string{
    return intdiv($minorUnits,100).'.'.str_pad((string)($minorUnits%100),2,'0',STR_PAD_LEFT);
}

function checkout_request_origin_allowed():bool{
    $origin=$_SERVER['HTTP_ORIGIN']??'';
    if($origin==='')return true;
    $site=parse_url((string)($GLOBALS['CFG']['site_url']??''));
    if(!is_array($site)||empty($site['scheme'])||empty($site['host']))return false;
    $expected=strtolower($site['scheme'].'://'.$site['host']);
    if(isset($site['port']))$expected.=':'.(int)$site['port'];
    return hash_equals($expected,strtolower(rtrim((string)$origin,'/')));
}

function paypal_verified_capture(array $providerOrder,array $internalOrder,?string $requiredCaptureId=null):?string{
    if(($providerOrder['id']??null)!==$internalOrder['provider_order_id']||
       ($providerOrder['status']??null)!=='COMPLETED')return null;
    $units=$providerOrder['purchase_units']??null;
    if(!is_array($units)||count($units)!==1||!is_array($units[0]))return null;
    $unit=$units[0];
    if(($unit['reference_id']??null)!==$internalOrder['order_ref']||
       ($unit['custom_id']??null)!==$internalOrder['order_ref']||
       !paypal_amount_matches($unit['amount']??null,(string)$internalOrder['amount'],(string)$internalOrder['currency']))return null;
    $captures=$unit['payments']['captures']??null;
    if(!is_array($captures)||count($captures)!==1||!is_array($captures[0]??null))return null;
    $capture=$captures[0];
    if(($capture['status']??null)!=='COMPLETED'||
       !is_string($capture['id']??null)||!preg_match('/^[A-Z0-9-]{1,64}$/i',$capture['id'])||
       !paypal_amount_matches($capture['amount']??null,(string)$internalOrder['amount'],(string)$internalOrder['currency'])||
       ($requiredCaptureId!==null&&!hash_equals($requiredCaptureId,$capture['id'])))return null;
    return $capture['id'];
}

function paypal_order_identity_matches(array $providerOrder,array $internalOrder):bool{
    if(($providerOrder['id']??null)!==$internalOrder['provider_order_id'])return false;
    $units=$providerOrder['purchase_units']??null;
    if(!is_array($units)||count($units)!==1||!is_array($units[0]))return false;
    $unit=$units[0];
    return ($unit['reference_id']??null)===$internalOrder['order_ref']&&
        ($unit['custom_id']??null)===$internalOrder['order_ref']&&
        paypal_amount_matches($unit['amount']??null,(string)$internalOrder['amount'],(string)$internalOrder['currency']);
}

function paypal_apply_verified_payment(int $internalOrderId,string $providerOrderId,string $captureId):bool{
    if(!preg_match('/^[A-Z0-9-]{8,64}$/i',$providerOrderId)||
       !preg_match('/^[A-Z0-9-]{1,64}$/i',$captureId))return false;
    $pdo=db();
    $pdo->beginTransaction();
    try{
        $query=$pdo->prepare('SELECT provider_order_id,provider_capture_id,payment_status FROM orders WHERE id=? FOR UPDATE');
        $query->execute([$internalOrderId]);
        $order=$query->fetch();
        if(!$order||($order['provider_order_id']!==null&&
           (!is_string($order['provider_order_id'])||!hash_equals($order['provider_order_id'],$providerOrderId)))){
            $pdo->rollBack();
            return false;
        }
        if($order['payment_status']==='paid'){
            $sameCapture=is_string($order['provider_order_id'])&&hash_equals($order['provider_order_id'],$providerOrderId)&&
                is_string($order['provider_capture_id'])&&hash_equals($order['provider_capture_id'],$captureId);
            $pdo->commit();
            return $sameCapture;
        }
        if(!in_array($order['payment_status'],['pending','failed'],true)){
            $pdo->commit();
            return false;
        }
        $update=$pdo->prepare(
            "UPDATE orders SET provider_order_id=?,payment_status='paid',provider_capture_id=?,paid_at=NOW()
             WHERE id=? AND payment_status IN ('pending','failed')
             AND (provider_order_id IS NULL OR provider_order_id=?)"
        );
        $update->execute([$providerOrderId,$captureId,$internalOrderId,$providerOrderId]);
        $updated=$update->rowCount()===1;
        $pdo->commit();
        return $updated;
    }catch(Throwable $error){
        if($pdo->inTransaction())$pdo->rollBack();
        throw $error;
    }
}

function paypal_apply_verified_status(int $internalOrderId,string $providerOrderId,string $status):bool{
    if(!in_array($status,['failed','cancelled','refunded','partially_refunded'],true)){
        throw new InvalidArgumentException('Invalid payment status transition.');
    }
    if(!preg_match('/^[A-Z0-9-]{8,64}$/i',$providerOrderId))return false;
    $pdo=db();
    $query=$pdo->prepare(
        'UPDATE orders SET provider_order_id=?,payment_status=?
         WHERE id=? AND (provider_order_id IS NULL OR provider_order_id=?) AND payment_status=\'pending\''
    );
    $query->execute([$providerOrderId,$status,$internalOrderId,$providerOrderId]);
    return $query->rowCount()===1;
}

function start_customer_session():void{
    if(session_status()===PHP_SESSION_ACTIVE){
        if(session_name()==='RENDERXCUSTOMER')return;
        throw new RuntimeException('A different PHP session is already active.');
    }
    foreach([
        'display_errors'=>'0',
        'log_errors'=>'1',
        'session.use_strict_mode'=>'1',
        'session.use_only_cookies'=>'1',
        'session.use_trans_sid'=>'0'
    ] as $setting=>$value){
        ini_set($setting,$value);
        if(ini_get($setting)!==$value)throw new RuntimeException('Secure checkout sessions are unavailable.');
    }
    $secure=(isset($_SERVER['HTTPS'])&&strtolower((string)$_SERVER['HTTPS'])!=='off'&&$_SERVER['HTTPS']!=='')
        ||(int)($_SERVER['SERVER_PORT']??0)===443;
    session_name('RENDERXCUSTOMER');
    session_set_cookie_params([
        'lifetime'=>0,
        'path'=>'/',
        'secure'=>$secure,
        'httponly'=>true,
        'samesite'=>'Lax'
    ]);
    if(!session_start())throw new RuntimeException('Could not start the checkout session.');
    if(empty($_SESSION['customer_initialized'])){
        if(!session_regenerate_id(true))throw new RuntimeException('Could not secure the checkout session.');
        $_SESSION['customer_initialized']=true;
    }
    if(!is_string($_SESSION['checkout_csrf']??null)||strlen($_SESSION['checkout_csrf'])!==64){
        $_SESSION['checkout_csrf']=bin2hex(random_bytes(32));
    }
}

function customer_checkout_csrf():string{
    start_customer_session();
    return (string)$_SESSION['checkout_csrf'];
}

function customer_verify_checkout_csrf($token):void{
    start_customer_session();
    $expected=is_string($_SESSION['checkout_csrf']??null)?$_SESSION['checkout_csrf']:'';
    if(!is_string($token)||$expected===''||!hash_equals($expected,$token)){
        json_out(['error'=>'Checkout session expired. Reload the page and try again.'],403);
    }
}

function customer_store_download_token(string $orderReference,string $token):void{
    start_customer_session();
    $_SESSION['download_tokens'][$orderReference]=$token;
    if(count($_SESSION['download_tokens'])>20){
        $_SESSION['download_tokens']=array_slice($_SESSION['download_tokens'],-20,null,true);
    }
}

function customer_checkout_idempotency_key(int $productId,string $email,bool $rotate=false):string{
    start_customer_session();
    $sessionKey=$productId.':'.hash('sha256',strtolower(trim($email)));
    if($rotate)unset($_SESSION['checkout_idempotency'][$sessionKey]);
    $key=$_SESSION['checkout_idempotency'][$sessionKey]??null;
    if(!is_string($key)||!preg_match('/^[a-f0-9]{64}$/',$key)){
        $key=bin2hex(random_bytes(32));
        $_SESSION['checkout_idempotency'][$sessionKey]=$key;
    }
    return $key;
}

function customer_clear_checkout_idempotency_key(int $productId,string $email):void{
    start_customer_session();
    $sessionKey=$productId.':'.hash('sha256',strtolower(trim($email)));
    unset($_SESSION['checkout_idempotency'][$sessionKey]);
}

function customer_download_token_matches(string $orderReference,string $tokenHash):bool{
    start_customer_session();
    $token=$_SESSION['download_tokens'][$orderReference]??null;
    return is_string($token)&&hash_equals($tokenHash,hash('sha256',$token));
}

function customer_download_token(string $orderReference,string $tokenHash):?string{
    start_customer_session();
    $token=$_SESSION['download_tokens'][$orderReference]??null;
    if(!is_string($token)||!hash_equals($tokenHash,hash('sha256',$token)))return null;
    return $token;
}

function checkout_rate_limit_allows(PDO $pdo,string $ipHash,int $maximum):bool{
    $pdo->exec('DELETE FROM checkout_rate_limits WHERE window_started_at<DATE_SUB(NOW(),INTERVAL 2 DAY) LIMIT 500');
    $query=$pdo->prepare(
        'INSERT INTO checkout_rate_limits(ip_hash,window_started_at,request_count) VALUES(?,NOW(),1)
         ON DUPLICATE KEY UPDATE
         request_count=IF(window_started_at<DATE_SUB(NOW(),INTERVAL 1 HOUR),1,request_count+1),
         window_started_at=IF(window_started_at<DATE_SUB(NOW(),INTERVAL 1 HOUR),NOW(),window_started_at)'
    );
    $query->execute([$ipHash]);
    $query=$pdo->prepare('SELECT request_count FROM checkout_rate_limits WHERE ip_hash=?');
    $query->execute([$ipHash]);
    return (int)$query->fetchColumn()<=$maximum;
}
