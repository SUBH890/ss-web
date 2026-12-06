<?php
require dirname(__DIR__).'/lib.php';
admin_required();
$pdo=db();
try{
    $accountQuery=$pdo->prepare('SELECT email FROM admins WHERE id=?');
    $accountQuery->execute([(int)$_SESSION['admin_id']]);
    $adminEmail=(string)$accountQuery->fetchColumn();
    $productStats=$pdo->query("SELECT COUNT(*) total,COALESCE(SUM(status='published'),0) published,COALESCE(SUM(status='draft'),0) drafts FROM products")->fetch();
    $orderStats=$pdo->query("SELECT COUNT(*) total,COALESCE(SUM(payment_status='paid'),0) paid,COALESCE(SUM(payment_status='pending'),0) pending FROM orders")->fetch();
    $customerCount=(int)$pdo->query("SELECT COUNT(DISTINCT email) FROM orders WHERE email<>''")->fetchColumn();
    $downloadCount=(int)$pdo->query('SELECT COUNT(*) FROM downloads')->fetchColumn();
    $revenueRows=$pdo->query("SELECT currency,SUM(amount) total FROM orders WHERE payment_status='paid' GROUP BY currency ORDER BY currency")->fetchAll();
    $recentOrders=$pdo->query("SELECT o.id,o.order_ref,o.email,o.amount,o.currency,o.payment_status,o.created_at,p.name product FROM orders o JOIN products p ON p.id=o.product_id ORDER BY o.id DESC LIMIT 8")->fetchAll();
    $recentDownloads=$pdo->query("SELECT d.email,d.downloaded_at,p.name product FROM downloads d JOIN products p ON p.id=d.product_id ORDER BY d.id DESC LIMIT 8")->fetchAll();
    $bestSellers=$pdo->query("SELECT p.name,o.currency,COUNT(*) paid_orders,SUM(o.amount) revenue FROM orders o JOIN products p ON p.id=o.product_id WHERE o.payment_status='paid' GROUP BY p.id,p.name,o.currency ORDER BY paid_orders DESC,p.name ASC LIMIT 5")->fetchAll();
}catch(PDOException $error){
    error_log('RENDERX admin dashboard database error: '.$error->getMessage());
    http_response_code(503);
    exit('The dashboard is temporarily unavailable. Apply the Phase 2 database migration and try again.');
}

define('RENDERX_ADMIN_LAYOUT_ACCESS',true);
require __DIR__.'/layout.php';
admin_layout_start('Overview','overview',$adminEmail);
?>
      <div class="page-head">
        <div><small>RENDERX / ADMIN</small><h1>Overview</h1><p>Live totals from your existing store records.</p></div>
        <div class="dashboard-actions"><a class="btn" href="products.php">Manage products</a><a class="table-action" href="orders.php">View orders</a><a class="table-action" href="downloads.php">Download analytics</a></div>
      </div>
      <section class="admin-stats" aria-label="Store statistics">
        <article class="stat-card"><span>TOTAL PRODUCTS</span><strong><?=(int)$productStats['total']?></strong></article>
        <article class="stat-card"><span>PUBLISHED PRODUCTS</span><strong><?=(int)$productStats['published']?></strong></article>
        <article class="stat-card"><span>DRAFT PRODUCTS</span><strong><?=(int)$productStats['drafts']?></strong></article>
        <article class="stat-card"><span>TOTAL ORDERS</span><strong><?=(int)$orderStats['total']?></strong></article>
        <article class="stat-card"><span>SUCCESSFUL PAYMENTS</span><strong><?=(int)$orderStats['paid']?></strong></article>
        <article class="stat-card"><span>PENDING PAYMENTS</span><strong><?=(int)$orderStats['pending']?></strong></article>
        <article class="stat-card revenue-card">
          <span>TOTAL REVENUE FROM PAID ORDERS</span>
          <?php if($revenueRows):foreach($revenueRows as $revenue):?><strong><?=admin_escape($revenue['currency']?:'Unknown')?> <?=number_format((float)$revenue['total'],2)?></strong><?php endforeach?>
            <small>Totals remain separated by currency; no conversion is assumed.</small>
          <?php else:?><strong>0.00</strong><small>No successful payments recorded.</small><?php endif?>
        </article>
        <article class="stat-card"><span>TOTAL CUSTOMERS</span><strong><?=$customerCount?></strong><small>Distinct email addresses on orders.</small></article>
        <article class="stat-card"><span>TOTAL DOWNLOADS</span><strong><?=$downloadCount?></strong></article>
      </section>
      <div class="dashboard-columns">
        <section class="panel">
          <div class="section-heading"><h2>Recent orders</h2><a href="orders.php">View all</a></div>
          <div class="scroll"><table class="data-table">
            <thead><tr><th>Order</th><th>Product</th><th>Customer</th><th>Amount</th><th>Status</th></tr></thead>
            <tbody>
              <?php if(!$recentOrders):?><tr><td colspan="5" class="table-empty">No orders recorded yet.</td></tr><?php endif?>
              <?php foreach($recentOrders as $order):?><tr>
                <td><a href="orders.php?id=<?=(int)$order['id']?>"><?=admin_escape($order['order_ref'])?></a></td>
                <td><?=admin_escape($order['product'])?></td>
                <td><?=admin_escape($order['email'])?></td>
                <td><?=admin_escape($order['currency'])?> <?=number_format((float)$order['amount'],2)?></td>
                <td><?=admin_escape($order['payment_status'])?></td>
              </tr><?php endforeach?>
            </tbody>
          </table></div>
        </section>
        <section class="panel">
          <div class="section-heading"><h2>Recent downloads</h2><a href="downloads.php">View analytics</a></div>
          <div class="scroll"><table class="data-table">
            <thead><tr><th>Customer</th><th>Product</th><th>Downloaded</th></tr></thead>
            <tbody>
              <?php if(!$recentDownloads):?><tr><td colspan="3" class="table-empty">No downloads recorded yet.</td></tr><?php endif?>
              <?php foreach($recentDownloads as $download):?><tr>
                <td><?=admin_escape($download['email'])?></td>
                <td><?=admin_escape($download['product'])?></td>
                <td><?=admin_escape($download['downloaded_at'])?></td>
              </tr><?php endforeach?>
            </tbody>
          </table></div>
        </section>
      </div>
      <section class="panel">
        <div class="section-heading"><h2>Best-selling products</h2><span>Based on successful paid orders</span></div>
        <div class="scroll"><table class="data-table">
          <thead><tr><th>Product</th><th>Paid orders</th><th>Revenue</th><th>Currency</th></tr></thead>
          <tbody>
            <?php if(!$bestSellers):?><tr><td colspan="4" class="table-empty">Best sellers will appear after verified paid orders are recorded.</td></tr><?php endif?>
            <?php foreach($bestSellers as $seller):?><tr>
              <td><?=admin_escape($seller['name'])?></td>
              <td><?=(int)$seller['paid_orders']?></td>
              <td><?=number_format((float)$seller['revenue'],2)?></td>
              <td><?=admin_escape($seller['currency']?:'Unknown')?></td>
            </tr><?php endforeach?>
          </tbody>
        </table></div>
      </section>
<?php admin_layout_end(); ?>
