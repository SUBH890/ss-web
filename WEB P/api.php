<?php
if(!is_file(__DIR__.'/config.php')){
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error'=>'Backend setup is incomplete. Create config.php and connect the database.']);
    exit;
}
require __DIR__.'/lib.php';
require_once __DIR__.'/payment.php';
$action=is_string($_GET['action']??null)?$_GET['action']:'';

if($action==='categories'){
    try{
        $categories=db()->query('SELECT id,name,slug,description FROM categories WHERE is_active=1 ORDER BY display_order,name')->fetchAll();
    }catch(PDOException $error){
        error_log('RENDERX category API database error: '.$error->getMessage());
        json_out(['error'=>'Categories are temporarily unavailable.'],503);
    }
    json_out(['categories'=>$categories]);
}

if($action==='products'){
    try{
        $query=db()->query("SELECT p.id,p.name,p.slug,p.short_description,p.description,p.price,p.sale_price,p.currency,p.badge,p.image_path,p.image_alt,p.gallery_images,p.is_featured,p.license,p.compatibility,p.warranty,p.requirements,p.availability,p.download_path,c.name category FROM products p JOIN categories c ON c.id=p.category_id WHERE p.status='published' AND p.is_active=1 AND c.is_active=1 ORDER BY p.is_featured DESC,p.id DESC");
        $rows=$query->fetchAll();
    }catch(PDOException $error){
        error_log('RENDERX product API database error: '.$error->getMessage());
        json_out(['error'=>'Products are temporarily unavailable.'],503);
    }
    try{
        foreach($rows as &$product){
            $product['has_preview_image']=is_string($product['image_path'])&&private_storage_file($product['image_path'])!==null;
            $gallery=json_decode((string)($product['gallery_images']??''),true);
            $product['gallery_images']=[];
            if(is_array($gallery)){
                foreach(array_values($gallery) as $index=>$filename){
                    if(is_string($filename)&&private_storage_file($filename)!==null){
                        $product['gallery_images'][]='product-image.php?id='.(int)$product['id'].'&kind=gallery&index='.$index;
                    }
                }
            }
            $regularAmount=paypal_amount_minor_units((string)$product['price']);
            $saleAmount=isset($product['sale_price'])?paypal_amount_minor_units((string)$product['sale_price']):null;
            $payableAmount=$saleAmount!==null&&$regularAmount!==null&&$saleAmount<$regularAmount?$saleAmount:$regularAmount;
            $product['purchasable']=payment_checkout_available()&&$product['availability']==='available'&&
                $payableAmount!==null&&$payableAmount>0&&preg_match('/^[A-Z]{3}$/i',(string)$product['currency'])===1&&
                is_string($product['download_path'])&&private_storage_file($product['download_path'])!==null;
            unset($product['image_path'],$product['download_path']);
        }
        unset($product);
    }catch(RuntimeException $error){
        error_log('RENDERX product API storage error: '.$error->getMessage());
        json_out(['error'=>'Product previews are temporarily unavailable.'],503);
    }
    json_out(['products'=>$rows]);
}

if($action==='checkout_token'&&($_SERVER['REQUEST_METHOD']??'GET')==='GET'){
    if(!payment_checkout_available())json_out(['error'=>'PayPal checkout is not configured.'],503);
    try{
        json_out(['csrf_token'=>customer_checkout_csrf()]);
    }catch(RuntimeException $error){
        error_log('RENDERX checkout session error: '.$error->getMessage());
        json_out(['error'=>'Checkout is temporarily unavailable.'],503);
    }
}

if($action==='create_order'&&($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
    if(!checkout_request_origin_allowed())json_out(['error'=>'Checkout request origin is not allowed.'],403);
    customer_verify_checkout_csrf($_SERVER['HTTP_X_CHECKOUT_CSRF']??null);
    $input=input_json();
    $email=is_string($input['email']??null)?trim($input['email']):'';
    $email=filter_var($email,FILTER_VALIDATE_EMAIL);
    $productId=filter_var($input['product_id']??null,FILTER_VALIDATE_INT);
    if(!$email||!$productId||$productId<1)json_out(['error'=>'Valid email and product are required.'],400);
    if(strlen($email)>190)json_out(['error'=>'Email address is too long.'],400);
    if(!payment_checkout_available()){
        json_out(['error'=>'PayPal checkout is not configured. No order has been created.'],503);
    }
    try{
        $pdo=db();
        $ipHash=hash('sha256',(string)($_SERVER['REMOTE_ADDR']??''));
        if(!checkout_rate_limit_allows($pdo,$ipHash,checkout_attempts_per_hour())){
            json_out(['error'=>'Too many checkout attempts. Please try again later.'],429);
        }
        $query=$pdo->prepare("SELECT p.id,p.name,p.availability,p.price,p.sale_price,p.currency,p.download_path FROM products p JOIN categories c ON c.id=p.category_id WHERE p.id=? AND p.status='published' AND p.is_active=1 AND c.is_active=1");
        $query->execute([$productId]);
        $product=$query->fetch();
    }catch(PDOException $error){
        error_log('RENDERX checkout validation database error: '.$error->getMessage());
        json_out(['error'=>'Checkout is temporarily unavailable.'],503);
    }
    if(!$product)json_out(['error'=>'Product unavailable.'],404);
    try{
        $fileAvailable=is_string($product['download_path'])&&private_storage_file($product['download_path'])!==null;
    }catch(RuntimeException $error){
        error_log('RENDERX checkout storage error: '.$error->getMessage());
        json_out(['error'=>'Checkout is temporarily unavailable.'],503);
    }
    if($product['availability']!=='available'||!$fileAvailable){
        json_out(['error'=>'This product is not currently available for purchase.'],409);
    }
    $regularAmount=paypal_amount_minor_units((string)$product['price']);
    $saleAmount=isset($product['sale_price'])?paypal_amount_minor_units((string)$product['sale_price']):null;
    $amount=$saleAmount!==null&&$regularAmount!==null&&$saleAmount<$regularAmount
        ?paypal_format_minor_units($saleAmount)
        :($regularAmount===null?'':paypal_format_minor_units($regularAmount));
    $currency=strtoupper((string)$product['currency']);
    if($amount===''||paypal_amount_minor_units($amount)===null||paypal_amount_minor_units($amount)<1||
       !preg_match('/^[A-Z]{3}$/',$currency)){
        error_log('RENDERX checkout rejected invalid stored product price or currency.');
        json_out(['error'=>'This product is not configured for checkout.'],409);
    }
    $checkoutKey=customer_checkout_idempotency_key((int)$product['id'],(string)$email);
    try{
        $existingQuery=$pdo->prepare('SELECT * FROM orders WHERE checkout_key=? LIMIT 1');
        $existingQuery->execute([hash('sha256',$checkoutKey)]);
        $existingOrder=$existingQuery->fetch();
    }catch(PDOException $error){
        error_log('RENDERX checkout idempotency lookup failed: '.$error->getMessage());
        json_out(['error'=>'Checkout is temporarily unavailable.'],503);
    }
    if($existingOrder){
        $emailMatches=hash_equals(
            hash('sha256',strtolower((string)$existingOrder['email'])),
            hash('sha256',strtolower((string)$email))
        );
        if((int)$existingOrder['product_id']!==(int)$product['id']||!$emailMatches){
            json_out(['error'=>'This checkout session is already bound to another order. Reload before starting a new checkout.'],409);
        }
        if($existingOrder['payment_status']==='pending'&&
           (!paypal_amount_matches(
               ['currency_code'=>(string)$existingOrder['currency'],'value'=>(string)$existingOrder['amount']],
               $amount,
               $currency
           ))){
            json_out([
                'error'=>'The product price or currency changed after this order was created. Contact support before proceeding.',
                'order_reference'=>$existingOrder['order_ref'],
                'retryable'=>false
            ],409);
        }
        if($existingOrder['payment_status']==='paid'){
            if(customer_download_token_matches((string)$existingOrder['order_ref'],(string)$existingOrder['download_token_hash'])){
                customer_clear_checkout_idempotency_key((int)$product['id'],(string)$email);
                json_out(['error'=>'This order is already paid. Open your secure order result.','result_url'=>'payment-result.php?ref='.rawurlencode((string)$existingOrder['order_ref'])],409);
            }
            json_out(['error'=>'This order is already paid. Contact support using its order reference.','order_reference'=>$existingOrder['order_ref']],409);
        }
        if(in_array($existingOrder['payment_status'],['failed','cancelled','refunded','partially_refunded'],true)){
            $checkoutKey=customer_checkout_idempotency_key((int)$product['id'],(string)$email,true);
        }else{
            if(!is_string($existingOrder['download_token_hash'])||
               !customer_download_token_matches((string)$existingOrder['order_ref'],$existingOrder['download_token_hash'])){
                json_out(['error'=>'This checkout must be resumed in its original browser session. Contact support if it is unavailable.','order_reference'=>$existingOrder['order_ref']],409);
            }
            if(is_string($existingOrder['approval_url'])&&$existingOrder['approval_url']!==''&&
               paypal_approval_url_is_valid($existingOrder['approval_url'])&&
               is_string($existingOrder['provider_order_id'])){
                try{
                    $providerDetails=paypal_order_details($existingOrder['provider_order_id']);
                    $verifiedCapture=paypal_verified_capture($providerDetails,$existingOrder);
                    if($verifiedCapture!==null){
                        if(paypal_apply_verified_payment((int)$existingOrder['id'],$existingOrder['provider_order_id'],$verifiedCapture)){
                            customer_clear_checkout_idempotency_key((int)$product['id'],(string)$email);
                            json_out([
                                'error'=>'This order is already paid. Open your secure order result.',
                                'result_url'=>'payment-result.php?ref='.rawurlencode((string)$existingOrder['order_ref'])
                            ],409);
                        }
                        json_out([
                            'error'=>'PayPal confirmed payment, but the order status could not be refreshed. Contact support.',
                            'order_reference'=>$existingOrder['order_ref'],
                            'retryable'=>false
                        ],503);
                    }
                    if(($providerDetails['status']??null)==='VOIDED'&&paypal_order_identity_matches($providerDetails,$existingOrder)){
                        if(paypal_apply_verified_status((int)$existingOrder['id'],$existingOrder['provider_order_id'],'cancelled')){
                            $checkoutKey=customer_checkout_idempotency_key((int)$product['id'],(string)$email,true);
                            $existingOrder['payment_status']='cancelled';
                        }else{
                            json_out([
                                'error'=>'This order is being updated. Contact support before retrying.',
                                'order_reference'=>$existingOrder['order_ref'],
                                'retryable'=>false
                            ],503);
                        }
                    }elseif(in_array($providerDetails['status']??null,['CREATED','APPROVED','PAYER_ACTION_REQUIRED'],true)){
                        json_out(['approval_url'=>$existingOrder['approval_url']]);
                    }else{
                        json_out([
                            'error'=>'This payment is still being verified. Contact support before retrying.',
                            'order_reference'=>$existingOrder['order_ref'],
                            'retryable'=>false
                        ],503);
                    }
                }catch(PDOException $error){
                    error_log('RENDERX pending PayPal order refresh failed: '.$error->getMessage());
                    json_out([
                        'error'=>'This payment is still being verified. Contact support before retrying.',
                        'order_reference'=>$existingOrder['order_ref'],
                        'retryable'=>false
                    ],503);
                }catch(RuntimeException $error){
                    error_log('RENDERX pending PayPal order verification failed: '.$error->getMessage());
                    json_out([
                        'error'=>'This payment is still being verified. Contact support before retrying.',
                        'order_reference'=>$existingOrder['order_ref'],
                        'retryable'=>false
                    ],503);
                }
            }
            if($existingOrder['payment_status']==='pending'){
                json_out([
                    'error'=>'A payment attempt is already being resolved. Contact support before retrying.',
                    'order_reference'=>$existingOrder['order_ref'],
                    'retryable'=>false
                ],503);
            }
        }
    }
    $orderReference=bin2hex(random_bytes(16));
    $downloadToken=bin2hex(random_bytes(32));
    $expiresAt=date('Y-m-d H:i:s',time()+download_expiry_hours()*3600);
    try{
        customer_store_download_token($orderReference,$downloadToken);
    }catch(RuntimeException $error){
        error_log('RENDERX checkout access-token session error: '.$error->getMessage());
        json_out(['error'=>'Checkout session is unavailable. No order has been created.'],503);
    }
    try{
        $pdo->beginTransaction();
        $insert=$pdo->prepare(
            "INSERT INTO orders(order_ref,checkout_key,product_id,email,amount,currency,payment_provider,payment_status,download_token_hash,download_expires_at,download_limit,download_count)
             VALUES(?,?,?,?,?,?,'paypal','pending',?,?,?,0)"
        );
        $insert->execute([
            $orderReference,
            hash('sha256',$checkoutKey),
            (int)$product['id'],
            $email,
            $amount,
            $currency,
            hash('sha256',$downloadToken),
            $expiresAt,
            max_downloads_per_order()
        ]);
        $internalOrderId=(int)$pdo->lastInsertId();
        $pdo->commit();
        if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    }catch(RuntimeException $error){
        if($pdo->inTransaction())$pdo->rollBack();
        error_log('RENDERX checkout order creation failed: '.$error->getMessage());
        json_out(['error'=>'Checkout is temporarily unavailable. No payment was started.'],503);
    }
    try{
        $providerOrder=paypal_create_order([
            'order_ref'=>$orderReference,
            'amount'=>$amount,
            'currency'=>$currency
        ],(string)$product['name']);
        $update=$pdo->prepare('UPDATE orders SET provider_order_id=?,approval_url=? WHERE id=? AND payment_status=\'pending\'');
        $update->execute([$providerOrder['id'],$providerOrder['approval_url'],$internalOrderId]);
        if($update->rowCount()!==1)throw new RuntimeException('Could not link the PayPal order to its internal order.');
        json_out(['approval_url'=>$providerOrder['approval_url']]);
    }catch(PayPalApiException $error){
        if($error->getCode()>=400&&$error->getCode()<500){
            $failed=$pdo->prepare("UPDATE orders SET payment_status='failed' WHERE id=? AND payment_status='pending' AND provider_order_id IS NULL");
            $failed->execute([$internalOrderId]);
        }
        error_log('RENDERX PayPal order creation failed (HTTP '.$error->getCode().').');
        json_out([
            'error'=>'PayPal could not start checkout. If you already approved a payment, contact support with this reference.',
            'order_reference'=>$orderReference,
            'retryable'=>true
        ],503);
    }catch(PDOException $error){
        error_log('RENDERX PayPal order association failed: '.$error->getMessage());
        json_out([
            'error'=>'Checkout is temporarily unavailable. Contact support before retrying.',
            'order_reference'=>$orderReference,
            'retryable'=>false
        ],503);
    }catch(RuntimeException $error){
        error_log('RENDERX PayPal order setup failed: '.$error->getMessage());
        json_out([
            'error'=>'Checkout is temporarily unavailable. If payment may have started, contact support before retrying.',
            'order_reference'=>$orderReference,
            'retryable'=>false
        ],503);
    }
}

json_out(['error'=>'Unknown action.'],404);
