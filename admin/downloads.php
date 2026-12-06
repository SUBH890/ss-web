<?php
require dirname(__DIR__).'/lib.php';
admin_required();
$pdo=db();
$adminEmail='';
$search=trim(is_string($_GET['q']??null)?$_GET['q']:'');
if(preg_match('//u',$search)!==1)$search='';
if(preg_match_all('/./us',$search,$searchCharacters)===false)$search='';
else $search=implode('',array_slice($searchCharacters[0],0,120));
$email=trim(is_string($_GET['email']??null)?$_GET['email']:'');
if(preg_match('//u',$email)!==1)$email='';
if(preg_match_all('/./us',$email,$emailCharacters)===false)$email='';
else $email=implode('',array_slice($emailCharacters[0],0,190));
$productId=filter_var($_GET['product_id']??null,FILTER_VALIDATE_INT);
if(!$productId||$productId<1)$productId=0;
$orderId=filter_var($_GET['order_id']??null,FILTER_VALIDATE_INT);
if(!$orderId||$orderId<1)$orderId=0;
$status=is_string($_GET['status']??null)?$_GET['status']:'';
if(!in_array($status,['success','failure'],true))$status='';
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
$pageSize=50;
$events=[];
$total=0;
$successCount=0;
$failureCount=0;
try{
    $accountQuery=$pdo->prepare('SELECT email FROM admins WHERE id=?');
    $accountQuery->execute([(int)$_SESSION['admin_id']]);
    $adminEmail=(string)$accountQuery->fetchColumn();
    $products=$pdo->query('SELECT id,name FROM products ORDER BY name')->fetchAll();
    $conditions=[];
    $parameters=[];
    if($search!==''){
        $conditions[]='(CAST(e.order_id AS CHAR) LIKE ? OR o.order_ref LIKE ?)';
        $parameters[]='%'.$search.'%';
        $parameters[]='%'.$search.'%';
    }
    if($email!==''){
        $conditions[]='e.customer_email LIKE ?';
        $parameters[]='%'.$email.'%';
    }
    if($productId>0){
        $conditions[]='e.product_id=?';
        $parameters[]=$productId;
    }
    if($orderId>0){
        $conditions[]='e.order_id=?';
        $parameters[]=$orderId;
    }
    if($status!==''){
        $conditions[]='e.status=?';
        $parameters[]=$status;
    }
    if($from!==''){
        $conditions[]='e.created_at>=?';
        $parameters[]=$from.' 00:00:00';
    }
    if($to!==''){
        $conditions[]='e.created_at<=?';
        $parameters[]=$to.' 23:59:59';
    }
    $where=$conditions?' WHERE '.implode(' AND ',$conditions):'';
    $stats=$pdo->prepare(
        "SELECT COUNT(*) attempts,COALESCE(SUM(e.status='success'),0) successes,COALESCE(SUM(e.status='failure'),0) failures
         FROM download_events e LEFT JOIN orders o ON o.id=e.order_id LEFT JOIN products p ON p.id=e.product_id".$where
    );
    $stats->execute($parameters);
    $summary=$stats->fetch();
    $total=(int)$summary['attempts'];
    $successCount=(int)$summary['successes'];
    $failureCount=(int)$summary['failures'];
    $pages=max(1,(int)ceil($total/$pageSize));
    $page=min($page,$pages);
    $offset=($page-1)*$pageSize;
    $query=$pdo->prepare(
        'SELECT e.id,e.order_id,o.order_ref,e.product_id,p.name product_name,e.customer_email,
                e.status,e.failure_reason,e.created_at
         FROM download_events e LEFT JOIN orders o ON o.id=e.order_id LEFT JOIN products p ON p.id=e.product_id'.$where.'
         ORDER BY e.id DESC LIMIT '.$pageSize.' OFFSET '.$offset
    );
    $query->execute($parameters);
    $events=$query->fetchAll();
}catch(PDOException $error){
    error_log('RENDERX admin download analytics database error: '.$error->getMessage());
    http_response_code(503);
    exit('Download analytics are temporarily unavailable. Apply the Phase 3 database migration and try again.');
}

define('RENDERX_ADMIN_LAYOUT_ACCESS',true);
require __DIR__.'/layout.php';
admin_layout_start('Download analytics','downloads',$adminEmail);
?>
<div class="page-head">
  <div><small>RENDERX / ADMIN</small><h1>Download analytics</h1><p>Server-recorded download attempts and successful delivery requests.</p></div>
</div>
<p class="form-message notice">IP addresses are not displayed. Only a one-way IP hash is retained for abuse prevention; update the privacy policy and retention schedule to match your local legal requirements.</p>
<section class="admin-stats analytics-stats" aria-label="Download analytics totals">
  <article class="stat-card"><span>DOWNLOAD ATTEMPTS</span><strong><?=$total?></strong></article>
  <article class="stat-card"><span>SUCCESSFUL REQUESTS</span><strong><?=$successCount?></strong></article>
  <article class="stat-card"><span>FAILED REQUESTS</span><strong><?=$failureCount?></strong></article>
</section>
<section class="panel">
  <form class="filter-bar download-filter-bar" method="get">
    <label>Order ID or reference<input type="search" name="q" maxlength="120" value="<?=admin_escape($search)?>"></label>
    <label>Customer email<input type="search" name="email" maxlength="190" value="<?=admin_escape($email)?>"></label>
    <label>Product<select name="product_id"><option value="">All products</option><?php foreach($products as $product):?><option value="<?=(int)$product['id']?>" <?=$productId===(int)$product['id']?'selected':''?>><?=admin_escape($product['name'])?></option><?php endforeach?></select></label>
    <label>Internal order ID<input type="number" min="1" name="order_id" value="<?=$orderId?:''?>"></label>
    <label>Status<select name="status"><option value="">All statuses</option><option value="success" <?=$status==='success'?'selected':''?>>Success</option><option value="failure" <?=$status==='failure'?'selected':''?>>Failure</option></select></label>
    <label>From<input type="date" name="from" value="<?=admin_escape($from)?>"></label>
    <label>To<input type="date" name="to" value="<?=admin_escape($to)?>"></label>
    <button class="btn" type="submit">Filter</button>
    <a class="table-action" href="downloads.php">Clear</a>
  </form>
  <div class="section-heading"><h2>Download events</h2><span><?=$total?> attempts</span></div>
  <div class="scroll"><table class="data-table">
    <thead><tr><th>Customer</th><th>Order</th><th>Product</th><th>Date / time</th><th>Result</th><th>Failure reason</th></tr></thead>
    <tbody>
      <?php if(!$events):?><tr><td colspan="6" class="table-empty">No download events match these filters.</td></tr><?php endif?>
      <?php foreach($events as $event):?>
        <tr>
          <td><?=admin_escape($event['customer_email']?:'Unavailable')?></td>
          <td><?php if($event['order_id']):?><a href="orders.php?id=<?=(int)$event['order_id']?>"><?=admin_escape($event['order_ref']?:'Order '.(int)$event['order_id'])?></a><small class="slug-cell">ID <?=(int)$event['order_id']?></small><?php else:?>Unavailable<?php endif?></td>
          <td><?=admin_escape($event['product_name']?:'Unavailable')?></td>
          <td><?=admin_escape($event['created_at'])?></td>
          <td><span class="status-pill <?=$event['status']==='success'?'published':'hidden-status'?>"><?=admin_escape(ucfirst($event['status']))?></span></td>
          <td><?=admin_escape($event['failure_reason']?:'—')?></td>
        </tr>
      <?php endforeach?>
    </tbody>
  </table></div>
  <?php if($pages>1):?><nav class="pagination" aria-label="Download event pages">
    <?php for($number=1;$number<=$pages;$number++):$queryParams=$_GET;$queryParams['page']=$number;?>
      <a class="<?=$number===$page?'active':''?>" href="?<?=admin_escape(http_build_query($queryParams))?>"><?=$number?></a>
    <?php endfor?>
  </nav><?php endif?>
</section>
<?php admin_layout_end(); ?>
