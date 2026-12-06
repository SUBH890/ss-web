<?php
require dirname(__DIR__).'/lib.php';
admin_required();
$pdo=db();
$adminEmail='';
$search=trim(is_string($_GET['q']??null)?$_GET['q']:'');
if(preg_match('//u',$search)!==1)$search='';
if(preg_match_all('/./us',$search,$searchCharacters)===false)$search='';
else $search=implode('',array_slice($searchCharacters[0],0,120));
$status=is_string($_GET['status']??null)?$_GET['status']:'';
$availability=is_string($_GET['availability']??null)?$_GET['availability']:'';
$categoryId=filter_var($_GET['category']??null,FILTER_VALIDATE_INT);
$page=filter_var($_GET['page']??1,FILTER_VALIDATE_INT);
$page=max(1,(int)($page?:1));
$notice=is_string($_GET['notice']??null)?$_GET['notice']:'';
$pageSize=20;
$conditions=[];
$parameters=[];
if($search!==''){
    $conditions[]='(p.name LIKE ? OR p.slug LIKE ?)';
    $parameters[]='%'.$search.'%';
    $parameters[]='%'.$search.'%';
}
if($status==='draft'||$status==='published'){
    $conditions[]='p.status=?';
    $parameters[]=$status;
}else{
    $status='';
}
if($availability==='available'||$availability==='out_of_stock'||$availability==='coming_soon'){
    $conditions[]='p.availability=?';
    $parameters[]=$availability;
}else{
    $availability='';
}
if($categoryId&&$categoryId>0){
    $conditions[]='p.category_id=?';
    $parameters[]=$categoryId;
}else{
    $categoryId=0;
}
$where=$conditions?' WHERE '.implode(' AND ',$conditions):'';
try{
    $accountQuery=$pdo->prepare('SELECT email FROM admins WHERE id=?');
    $accountQuery->execute([(int)$_SESSION['admin_id']]);
    $adminEmail=(string)$accountQuery->fetchColumn();
    $categories=$pdo->query('SELECT id,name FROM categories ORDER BY display_order,name')->fetchAll();
    $countQuery=$pdo->prepare('SELECT COUNT(*) FROM products p'.$where);
    $countQuery->execute($parameters);
    $total=(int)$countQuery->fetchColumn();
    $pages=max(1,(int)ceil($total/$pageSize));
    $page=min($page,$pages);
    $offset=($page-1)*$pageSize;
    $listQuery=$pdo->prepare('SELECT p.id,p.name,p.slug,p.price,p.currency,p.status,p.availability,p.is_sample,p.is_active,c.name category FROM products p JOIN categories c ON c.id=p.category_id'.$where.' ORDER BY p.id DESC LIMIT '.$pageSize.' OFFSET '.$offset);
    $listQuery->execute($parameters);
    $products=$listQuery->fetchAll();
}catch(PDOException $error){
    error_log('RENDERX admin product list database error: '.$error->getMessage());
    http_response_code(503);
    exit('Product management is temporarily unavailable. Apply the Phase 2 database migration and try again.');
}

define('RENDERX_ADMIN_LAYOUT_ACCESS',true);
require __DIR__.'/layout.php';
admin_layout_start('Products','products',$adminEmail);
?>
      <div class="page-head">
        <div><small>RENDERX / ADMIN</small><h1>Products</h1><p>Search, filter, edit and manage store products.</p></div>
        <a class="btn" href="product-form.php">Add product</a>
      </div>
      <?php if($notice==='retained'):?><p class="form-message notice" role="status">This product has order history, so it was hidden and its files were retained for existing customers.</p><?php elseif($notice==='deleted'):?><p class="form-message success" role="status">Product deleted. Unreferenced files were removed.</p><?php elseif($notice==='cleanup'):?><p class="form-message error" role="alert">Product record was deleted, but some private files could not be cleaned up. Check the server log and remove only confirmed orphan files.</p><?php elseif($notice==='saved'):?><p class="form-message success" role="status">Product saved.</p><?php endif?>
      <section class="panel">
        <form class="filter-bar" method="get">
          <label>Search name or slug<input type="search" name="q" value="<?=admin_escape($search)?>" maxlength="120"></label>
          <label>Category<select name="category"><option value="">All categories</option><?php foreach($categories as $category):?><option value="<?=(int)$category['id']?>" <?=$categoryId===(int)$category['id']?'selected':''?>><?=admin_escape($category['name'])?></option><?php endforeach?></select></label>
          <label>Status<select name="status"><option value="">All statuses</option><option value="draft" <?=$status==='draft'?'selected':''?>>Draft</option><option value="published" <?=$status==='published'?'selected':''?>>Published</option></select></label>
          <label>Availability<select name="availability"><option value="">All availability</option><option value="available" <?=$availability==='available'?'selected':''?>>Available</option><option value="out_of_stock" <?=$availability==='out_of_stock'?'selected':''?>>Out of stock</option><option value="coming_soon" <?=$availability==='coming_soon'?'selected':''?>>Coming soon</option></select></label>
          <button class="btn" type="submit">Filter</button>
          <a class="table-action" href="products.php">Clear</a>
        </form>
        <div class="section-heading"><h2>Product catalog</h2><span><?=$total?> products</span></div>
        <div class="scroll">
          <table class="data-table">
            <thead><tr><th>Product</th><th>Category</th><th>Price</th><th>Status</th><th>Availability</th><th>Action</th></tr></thead>
            <tbody>
              <?php if(!$products):?><tr><td colspan="6" class="table-empty">No products match these filters.</td></tr><?php endif?>
              <?php foreach($products as $product):?>
                <tr>
                  <td><a href="product-form.php?id=<?=(int)$product['id']?>"><?=admin_escape($product['name'])?></a><?php if($product['is_sample']):?> <span class="sample-label">SAMPLE</span><?php endif?><small class="slug-cell"><?=admin_escape($product['slug'])?></small></td>
                  <td><?=admin_escape($product['category'])?></td>
                  <td><?=admin_escape($product['currency'])?> <?=number_format((float)$product['price'],2)?></td>
                  <td><span class="status-pill <?=$product['status']==='published'?'published':'hidden-status'?>"><?=admin_escape(ucfirst($product['status']))?></span></td>
                  <td><?=admin_escape(str_replace('_',' ',ucfirst($product['availability'])))?></td>
                  <td class="action-cell">
                    <a class="table-action" href="product-form.php?id=<?=(int)$product['id']?>">Edit</a>
                    <form method="post" action="delete-product.php" class="inline-form" onsubmit="return confirm('Delete this product? Products with orders will be hidden and their files retained.')">
                      <input type="hidden" name="csrf_token" value="<?=admin_escape(admin_csrf_token())?>">
                      <input type="hidden" name="id" value="<?=(int)$product['id']?>">
                      <button class="table-action danger-action" type="submit">Delete</button>
                    </form>
                  </td>
                </tr>
              <?php endforeach?>
            </tbody>
          </table>
        </div>
        <?php if($pages>1):?><nav class="pagination" aria-label="Product pages">
          <?php for($number=1;$number<=$pages;$number++):$query=$_GET;$query['page']=$number;?>
            <a class="<?=$number===$page?'active':''?>" href="?<?=admin_escape(http_build_query($query))?>"><?=$number?></a>
          <?php endfor?>
        </nav><?php endif?>
      </section>
<?php admin_layout_end(); ?>
