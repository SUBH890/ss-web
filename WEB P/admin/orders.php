<?php
require dirname(__DIR__).'/lib.php';
admin_required();
$pdo=db();
$adminEmail='';
$id=filter_var($_GET['id']??null,FILTER_VALIDATE_INT);
if($id===false)$id=0;
$search=trim(is_string($_GET['q']??null)?$_GET['q']:'');
if(preg_match('//u',$search)!==1)$search='';
if(preg_match_all('/./us',$search,$searchCharacters)===false)$search='';
else $search=implode('',array_slice($searchCharacters[0],0,120));
$status=is_string($_GET['status']??null)?$_GET['status']:'';
$allowedStatuses=['pending','paid','failed','cancelled','refunded','partially_refunded'];
if(!in_array($status,$allowedStatuses,true))$status='';
$from=is_string($_GET['from']??null)?$_GET['from']:'';
$to=is_string($_GET['to']??null)?$_GET['to']:'';
foreach(['from','to'] as $dateKey){
    $dateFilter=$$dateKey;
    if($dateFilter!==''&&preg_match('/^\d{4}-\d{2}-\d{2}$/',$dateFilter)){
        $parsedDate=DateTime::createFromFormat('!Y-m-d',$dateFilter);
        if($parsedDate===false||$parsedDate->format('Y-m-d')!==$dateFilter)$$dateKey='';
    }elseif($dateFilter!==''){
        $$dateKey='';
    }
}
$page=filter_var($_GET['page']??1,FILTER_VALIDATE_INT);
$page=max(1,(int)($page?:1));
$pageSize=25;
$order=null;
$orders=[];
$total=0;
try{
    $accountQuery=$pdo->prepare('SELECT email FROM admins WHERE id=?');
    $accountQuery->execute([(int)$_SESSION['admin_id']]);
    $adminEmail=(string)$accountQuery->fetchColumn();
    if($id>0){
        $query=$pdo->prepare(
            'SELECT o.*,p.name product_name FROM orders o JOIN products p ON p.id=o.product_id WHERE o.id=?'
        );
        $query->execute([$id]);
        $order=$query->fetch();
        if(!$order){http_response_code(404);exit('Order not found.');}
        $eventStats=$pdo->prepare(
            "SELECT SUM(status='success') successful,SUM(status='failure') failed,COUNT(*) attempts
             FROM download_events WHERE order_id=?"
        );
        $eventStats->execute([$id]);
        $downloadStats=$eventStats->fetch();
        $webhookQuery=$pdo->prepare(
            'SELECT event_type,provider_order_id,provider_capture_id,processing_status,received_at
             FROM payment_webhook_events WHERE order_id=? ORDER BY received_at DESC LIMIT 10'
        );
        $webhookQuery->execute([$id]);
        $webhookEvents=$webhookQuery->fetchAll();
    }else{
        $conditions=[];
        $parameters=[];
        if($search!==''){
            $conditions[]='(o.order_ref LIKE ? OR o.email LIKE ? OR p.name LIKE ? OR o.provider_order_id LIKE ? OR o.provider_capture_id LIKE ? OR CAST(o.id AS CHAR) LIKE ?)';
            for($i=0;$i<6;$i++)$parameters[]='%'.$search.'%';
        }
        if($status!==''){
            $conditions[]='o.payment_status=?';
            $parameters[]=$status;
        }
        if($from!==''){
            $conditions[]='o.created_at>=?';
            $parameters[]=$from.' 00:00:00';
        }
        if($to!==''){
            $conditions[]='o.created_at<=?';
            $parameters[]=$to.' 23:59:59';
        }
        $where=$conditions?' WHERE '.implode(' AND ',$conditions):'';
        $count=$pdo->prepare('SELECT COUNT(*) FROM orders o JOIN products p ON p.id=o.product_id'.$where);
        $count->execute($parameters);
        $total=(int)$count->fetchColumn();
        $pages=max(1,(int)ceil($total/$pageSize));
        $page=min($page,$pages);
        $offset=($page-1)*$pageSize;
        $list=$pdo->prepare(
            'SELECT o.id,o.order_ref,o.email,o.amount,o.currency,o.payment_provider,o.provider_order_id,o.provider_capture_id,
                    o.payment_status,o.created_at,o.download_count,o.download_limit,o.download_expires_at,p.name product_name
             FROM orders o JOIN products p ON p.id=o.product_id'.$where.'
             ORDER BY o.id DESC LIMIT '.$pageSize.' OFFSET '.$offset
        );
        $list->execute($parameters);
        $orders=$list->fetchAll();
        $pages=max(1,(int)ceil($total/$pageSize));
    }
}catch(PDOException $error){
    error_log('RENDERX admin orders database error: '.$error->getMessage());
    http_response_code(503);
    exit('Orders are temporarily unavailable. Apply the Phase 3 database migration and try again.');
}

define('RENDERX_ADMIN_LAYOUT_ACCESS',true);
require __DIR__.'/layout.php';
admin_layout_start($order?'Order details':'Orders',$order?'orders':'orders',$adminEmail);
?>
<?php if($order):?>
  <?php
  $expires=strtotime((string)($order['download_expires_at']??''));
  if($order['payment_status']!=='paid')$entitlement='Locked — payment not verified';
  elseif($expires===false||$expires<time())$entitlement='Expired';
  elseif((int)$order['download_count']>=(int)$order['download_limit'])$entitlement='Limit reached';
  else $entitlement='Available';
  ?>
  <div class="page-head">
    <div><small>RENDERX / ADMIN / ORDERS</small><h1>Order details</h1><p>Order state is updated only by verified PayPal responses.</p></div>
    <a class="table-action" href="orders.php">Back to orders</a>
  </div>
  <section class="panel order-detail">
    <h2><?=admin_escape($order['product_name'])?></h2>
    <div class="order-detail-grid">
      <p><strong>Internal ID</strong><span><?=(int)$order['id']?></span></p>
      <p><strong>Order reference</strong><span><?=admin_escape($order['order_ref'])?></span></p>
      <p><strong>Customer</strong><span><?=admin_escape($order['email'])?></span></p>
      <p><strong>Amount</strong><span><?=admin_escape($order['currency'])?> <?=number_format((float)$order['amount'],2)?></span></p>
      <p><strong>Provider</strong><span><?=admin_escape($order['payment_provider']?:'Not recorded')?></span></p>
      <p><strong>Provider order reference</strong><span><?=admin_escape($order['provider_order_id']?:'Not recorded')?></span></p>
      <p><strong>Transaction reference</strong><span><?=admin_escape($order['provider_capture_id']?:'Not recorded')?></span></p>
      <p><strong>Payment status</strong><span class="status-pill <?=in_array($order['payment_status'],['paid'],true)?'published':'hidden-status'?>"><?=admin_escape(ucwords(str_replace('_',' ',$order['payment_status'])))?></span></p>
      <p><strong>Order date</strong><span><?=admin_escape($order['created_at'])?></span></p>
      <p><strong>Paid date</strong><span><?=admin_escape($order['paid_at']?:'Not paid')?></span></p>
      <p><strong>Download entitlement</strong><span><?=admin_escape($entitlement)?></span></p>
      <p><strong>Successful requests</strong><span><?=(int)$order['download_count']?> / <?=(int)$order['download_limit']?></span></p>
      <p><strong>Download attempts</strong><span><?=(int)($downloadStats['attempts']??0)?></span></p>
      <p><strong>Successful download events</strong><span><?=(int)($downloadStats['successful']??0)?></span></p>
      <p><strong>Failed download events</strong><span><?=(int)($downloadStats['failed']??0)?></span></p>
      <p><strong>Download expiry</strong><span><?=admin_escape($order['download_expires_at']?:'Not set')?></span></p>
    </div>
    <p class="form-message notice">Refunds are processed in the PayPal dashboard. Verified PayPal refund webhooks update this order and revoke downloads. This page has no manual “mark paid” action.</p>
    <a class="table-action" href="downloads.php?order_id=<?=(int)$order['id']?>">View download events</a>
  </section>
  <section class="panel">
    <div class="section-heading"><h2>Verified provider events</h2><span>Latest 10 records</span></div>
    <div class="scroll"><table class="data-table">
      <thead><tr><th>Event</th><th>Provider order</th><th>Capture</th><th>Result</th><th>Received</th></tr></thead>
      <tbody>
        <?php if(!$webhookEvents):?><tr><td colspan="5" class="table-empty">No verified webhook events recorded for this order.</td></tr><?php endif?>
        <?php foreach($webhookEvents as $event):?><tr>
          <td><?=admin_escape($event['event_type'])?></td>
          <td><?=admin_escape($event['provider_order_id']?:'—')?></td>
          <td><?=admin_escape($event['provider_capture_id']?:'—')?></td>
          <td><?=admin_escape($event['processing_status'])?></td>
          <td><?=admin_escape($event['received_at'])?></td>
        </tr><?php endforeach?>
      </tbody>
    </table></div>
  </section>
<?php else:?>
  <div class="page-head">
    <div><small>RENDERX / ADMIN</small><h1>Orders</h1><p>Real order records and provider-verified payment states.</p></div>
  </div>
  <p class="form-message notice">No manual payment approval is available. Refunds must be performed in PayPal; verified refund webhooks update access status.</p>
  <section class="panel">
    <form class="filter-bar order-filter-bar" method="get">
      <label>Search order, email, product or provider reference<input type="search" name="q" maxlength="120" value="<?=admin_escape($search)?>"></label>
      <label>Status<select name="status"><option value="">All statuses</option><?php foreach($allowedStatuses as $value):?><option value="<?=admin_escape($value)?>" <?=$status===$value?'selected':''?>><?=admin_escape(ucwords(str_replace('_',' ',$value)))?></option><?php endforeach?></select></label>
      <label>From<input type="date" name="from" value="<?=admin_escape($from)?>"></label>
      <label>To<input type="date" name="to" value="<?=admin_escape($to)?>"></label>
      <button class="btn" type="submit">Filter</button>
      <a class="table-action" href="orders.php">Clear</a>
    </form>
    <div class="section-heading"><h2>Order records</h2><span><?=$total?> orders</span></div>
    <div class="scroll"><table class="data-table">
      <thead><tr><th>Order</th><th>Customer</th><th>Product</th><th>Amount</th><th>Provider</th><th>Transaction</th><th>Status</th><th>Date</th><th>Downloads</th></tr></thead>
      <tbody>
        <?php if(!$orders):?><tr><td colspan="9" class="table-empty">No orders match these filters.</td></tr><?php endif?>
        <?php foreach($orders as $item):?>
          <?php
          $itemExpiry=strtotime((string)($item['download_expires_at']??''));
          $itemEntitlement=$item['payment_status']!=='paid'?'Locked':
              (($itemExpiry===false||$itemExpiry<time())?'Expired':
              (((int)$item['download_count']>=(int)$item['download_limit'])?'Limit reached':'Available'));
          ?>
          <tr>
            <td><a href="orders.php?id=<?=(int)$item['id']?>"><?=admin_escape($item['order_ref'])?></a><small class="slug-cell">ID <?=(int)$item['id']?></small></td>
            <td><?=admin_escape($item['email'])?></td>
            <td><?=admin_escape($item['product_name'])?></td>
            <td><?=admin_escape($item['currency'])?> <?=number_format((float)$item['amount'],2)?></td>
            <td><?=admin_escape($item['payment_provider']?:'—')?></td>
            <td><?=admin_escape($item['provider_capture_id']?:$item['provider_order_id']?:'—')?></td>
            <td><span class="status-pill <?=$item['payment_status']==='paid'?'published':'hidden-status'?>"><?=admin_escape(ucwords(str_replace('_',' ',$item['payment_status'])))?></span></td>
            <td><?=admin_escape($item['created_at'])?></td>
            <td><?=admin_escape($itemEntitlement)?> (<?=(int)$item['download_count']?>/<?=(int)$item['download_limit']?>)</td>
          </tr>
        <?php endforeach?>
      </tbody>
    </table></div>
    <?php if($pages>1):?><nav class="pagination" aria-label="Order pages">
      <?php for($number=1;$number<=$pages;$number++):$queryParams=$_GET;$queryParams['page']=$number;?>
        <a class="<?=$number===$page?'active':''?>" href="?<?=admin_escape(http_build_query($queryParams))?>"><?=$number?></a>
      <?php endfor?>
    </nav><?php endif?>
  </section>
<?php endif?>
<?php admin_layout_end(); ?>
