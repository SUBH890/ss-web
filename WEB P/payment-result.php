<?php
require __DIR__.'/lib.php';
require_once __DIR__.'/payment.php';
header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');

$pageError='';
try{
    start_customer_session();
}catch(RuntimeException $error){
    error_log('RENDERX payment result session error: '.$error->getMessage());
    http_response_code(503);
    $pageError='Checkout status is temporarily unavailable. Please try again later.';
}
$reference=is_string($_GET['ref']??null)?$_GET['ref']:'';
$providerOrderId=is_string($_GET['token']??null)?$_GET['token']:'';
$cancelled=is_string($_GET['state']??null)&&$_GET['state']==='cancelled';
$order=null;
$downloadToken=null;
$productName='';
if($pageError===''){
    if(!preg_match('/^[a-f0-9]{32}$/',$reference)){
        $pageError='This checkout session could not be verified. Return to the marketplace or contact support.';
    }else{
        try{
            $query=db()->prepare(
                'SELECT o.*,p.name product_name FROM orders o JOIN products p ON p.id=o.product_id WHERE o.order_ref=? LIMIT 1'
            );
            $query->execute([$reference]);
            $order=$query->fetch();
            if(!$order||!is_string($order['download_token_hash'])||
               !customer_download_token_matches($reference,$order['download_token_hash'])){
                $order=null;
                $pageError='This checkout session could not be verified in this browser. Return to the marketplace or contact support.';
            }else{
                $productName=(string)$order['product_name'];
            }
        }catch(PDOException $error){
            error_log('RENDERX payment result database error: '.$error->getMessage());
            http_response_code(503);
            $pageError='Checkout status is temporarily unavailable. Please try again later.';
        }
    }
}

if($order&&$order['payment_status']==='pending'&&!$cancelled&&
   payment_checkout_available()&&preg_match('/^[A-Z0-9-]{8,64}$/i',$providerOrderId)===1&&
   ($order['provider_order_id']===null||
    (is_string($order['provider_order_id'])&&hash_equals($order['provider_order_id'],$providerOrderId)))){
    try{
        $verificationOrder=$order;
        $verificationOrder['provider_order_id']=$providerOrderId;
        $providerDetails=paypal_order_details($providerOrderId);
        if(!paypal_order_identity_matches($providerDetails,$verificationOrder)){
            throw new RuntimeException('PayPal order does not match the internal checkout.');
        }
        $providerDetails=paypal_capture_order($providerOrderId,$reference);
        $captureId=paypal_verified_capture($providerDetails,$verificationOrder);
        if($captureId!==null){
            if(!paypal_apply_verified_payment((int)$order['id'],$providerOrderId,$captureId)){
                error_log('RENDERX verified PayPal capture could not be applied to its order.');
            }
        }elseif(($providerDetails['status']??null)==='VOIDED'&&paypal_order_identity_matches($providerDetails,$verificationOrder)){
            if(!paypal_apply_verified_status((int)$order['id'],$providerOrderId,'cancelled')){
                error_log('RENDERX verified PayPal cancellation could not be applied to its order.');
            }
        }
    }catch(PDOException $error){
        error_log('RENDERX PayPal return database update failed: '.$error->getMessage());
        http_response_code(503);
        $pageError='Checkout status is temporarily unavailable. Please try again later.';
    }catch(RuntimeException $error){
        error_log('RENDERX PayPal return verification is pending: '.$error->getMessage());
    }
    try{
        $query=db()->prepare(
            'SELECT o.*,p.name product_name FROM orders o JOIN products p ON p.id=o.product_id WHERE o.id=?'
        );
        $query->execute([(int)$order['id']]);
        $order=$query->fetch();
        $productName=(string)($order['product_name']??'');
    }catch(PDOException $error){
        error_log('RENDERX payment result refresh database error: '.$error->getMessage());
        http_response_code(503);
        $pageError='Checkout status is temporarily unavailable. Please try again later.';
        $order=null;
    }
}

if($order&&$order['payment_status']==='paid'&&is_string($order['download_token_hash'])){
    $downloadToken=customer_download_token($reference,$order['download_token_hash']);
}
if($order&&$pageError===''&&in_array($order['payment_status'],['paid','failed','cancelled','refunded','partially_refunded'],true)){
    customer_clear_checkout_idempotency_key((int)$order['product_id'],(string)$order['email']);
}

$stateTitle='Payment verification pending';
$stateMessage='PayPal has not confirmed this payment yet. Downloads remain locked while verification is in progress.';
if($pageError!==''){
    $stateTitle='Checkout status unavailable';
    $stateMessage=$pageError;
}elseif($order&&$order['payment_status']==='paid'&&$downloadToken!==null){
    $stateTitle='Payment verified';
    $stateMessage='Your payment is confirmed. Your secure download is ready below.';
}elseif($order&&$order['payment_status']==='failed'){
    $stateTitle='Payment failed';
    $stateMessage='PayPal did not complete this payment. No download has been unlocked. You can return to the marketplace or contact support.';
}elseif($order&&in_array($order['payment_status'],['refunded','partially_refunded'],true)){
    $stateTitle='Payment refunded';
    $stateMessage='This order has a verified refund and its download access is disabled. Contact support if you need help.';
}elseif($order&&$order['payment_status']==='cancelled'){
    $stateTitle='Checkout cancelled';
    $stateMessage='The payment provider confirmed that this checkout was cancelled. No download has been unlocked.';
}elseif($order&&$cancelled){
    $stateTitle='Checkout not completed';
    $stateMessage='Checkout was cancelled or left incomplete. No download is unlocked. If you approved payment, return to this page shortly while PayPal verification completes.';
}elseif($order&&$order['payment_status']==='paid'){
    $stateTitle='Payment verified';
    $stateMessage='Your payment is confirmed, but this browser no longer has the secure checkout access token. Contact support with your order reference.';
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title><?=admin_escape($stateTitle)?> — RENDERX</title>
  <meta name="theme-color" content="#08060D">
  <link rel="icon" type="image/svg+xml" href="assets/favicon.svg">
  <link rel="stylesheet" href="assets/style.css">
</head>
<body>
  <header class="top"><a class="brand" href="index.html">RENDER<span>X</span></a><a class="admin" href="index.html#catalog">Marketplace</a></header>
  <main class="payment-result">
    <small>RENDERX / SECURE CHECKOUT</small>
    <h1><?=admin_escape($stateTitle)?></h1>
    <p><?=admin_escape($stateMessage)?></p>
    <?php if($order&&$pageError===''&&$downloadToken!==null):?>
      <section class="panel">
        <h2><?=admin_escape($productName)?></h2>
        <p>Order reference: <strong><?=admin_escape($order['order_ref'])?></strong></p>
        <p><?=admin_escape($order['currency'])?> <?=number_format((float)$order['amount'],2)?></p>
        <form method="post" action="download.php">
          <input type="hidden" name="ref" value="<?=admin_escape($reference)?>">
          <input type="hidden" name="token" value="<?=admin_escape($downloadToken)?>">
          <button class="btn light" type="submit">Download your product</button>
        </form>
        <p class="hint">This secure download expires after <?=download_expiry_hours()?> hours and allows up to <?=max_downloads_per_order()?> successful requests.</p>
        <p class="hint">Email delivery is not enabled. Keep this browser session open until your download completes.</p>
      </section>
    <?php elseif($order&&$pageError===''&&$order['payment_status']==='pending'):?>
      <p class="form-message notice">Order reference: <?=admin_escape($order['order_ref'])?>. No file access is available until PayPal confirms payment.</p>
    <?php endif?>
    <a class="btn outline" href="index.html#catalog">Return to marketplace</a>
  </main>
</body>
</html>
