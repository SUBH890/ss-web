<?php
require dirname(__DIR__).'/lib.php';
admin_required();
$pdo=db();
$adminEmail='';
$id=filter_var($_GET['id']??null,FILTER_VALIDATE_INT);
if($id===false)$id=0;
try{
    $accountQuery=$pdo->prepare('SELECT email FROM admins WHERE id=?');
    $accountQuery->execute([(int)$_SESSION['admin_id']]);
    $adminEmail=(string)$accountQuery->fetchColumn();
    $categories=$pdo->query('SELECT id,name,is_active FROM categories ORDER BY display_order,name')->fetchAll();
    $product=null;
    $orderCount=0;
    if($id>0){
        $query=$pdo->prepare('SELECT * FROM products WHERE id=?');
        $query->execute([$id]);
        $product=$query->fetch();
        if(!$product){http_response_code(404);exit('Product not found.');}
        $orders=$pdo->prepare('SELECT COUNT(*) FROM orders WHERE product_id=?');
        $orders->execute([$id]);
        $orderCount=(int)$orders->fetchColumn();
    }
}catch(PDOException $error){
    error_log('RENDERX product editor database error: '.$error->getMessage());
    http_response_code(503);
    exit('Product editor is temporarily unavailable. Apply the Phase 2 database migration and try again.');
}
$gallery=json_decode((string)($product['gallery_images']??''),true);
if(!is_array($gallery))$gallery=[];
$currency=store_currency();
define('RENDERX_ADMIN_LAYOUT_ACCESS',true);
require __DIR__.'/layout.php';
admin_layout_start($product?'Edit product':'Add product','products',$adminEmail);
?>
      <div class="page-head">
        <div><small>RENDERX / ADMIN / PRODUCTS</small><h1><?=$product?'Edit product':'Add product'?></h1><p>Private files remain in protected storage and are not directly linked.</p></div>
        <a class="table-action" href="products.php">Back to products</a>
      </div>
      <?php if(!empty($product['is_sample'])):?><p class="form-message notice">SAMPLE RECORD - replace all placeholder content, sample price, and sample terms before publishing. No deliverable or image is bundled.</p><?php endif?>
      <?php if(!payment_checkout_available()):?><p class="form-message notice">PayPal checkout is disabled until sandbox/live credentials, HTTPS site URL, cURL support and a PayPal webhook ID are configured.</p><?php else:?><p class="form-message notice">PayPal configuration is present. Verify sandbox checkout and webhook delivery end-to-end before switching to live payments.</p><?php endif?>
      <section class="panel">
        <form action="save-product.php" method="post" enctype="multipart/form-data" class="product-form">
          <input type="hidden" name="csrf_token" value="<?=admin_escape(admin_csrf_token())?>">
          <input type="hidden" name="id" value="<?=(int)($product['id']??0)?>">
          <div class="grid2">
            <label>Product name<input name="name" maxlength="190" required value="<?=admin_escape($product['name']??'')?>"></label>
            <label>URL slug<input name="slug" maxlength="210" value="<?=admin_escape($product['slug']??'')?>" placeholder="Generated from name if blank"></label>
            <label>Category<select name="category_id" required><option value="">Select category</option><?php foreach($categories as $category):?><option value="<?=(int)$category['id']?>" <?=((int)($product['category_id']??0)===(int)$category['id'])?'selected':''?>><?=admin_escape($category['name'])?><?=$category['is_active']?'':' (inactive)'?></option><?php endforeach?></select></label>
            <label>Store currency<input value="<?=admin_escape($product['currency']??$currency)?>" readonly><small>Uses the store currency from config; existing records keep their currency.</small></label>
            <label>Regular price<input name="price" type="number" min="0" max="99999999.99" step=".01" required value="<?=admin_escape($product['price']??'')?>"></label>
            <label>Offer / discount price<input name="sale_price" type="number" min="0" max="99999999.99" step=".01" value="<?=admin_escape($product['sale_price']??'')?>"></label>
            <label>Product badge<input name="badge" maxlength="60" value="<?=admin_escape($product['badge']??'')?>"></label>
            <label>Status<select name="status"><option value="draft" <?=($product['status']??'draft')==='draft'?'selected':''?>>Draft</option><option value="published" <?=($product['status']??'')==='published'?'selected':''?>>Published</option></select></label>
            <label>Availability<select name="availability"><option value="available" <?=($product['availability']??'available')==='available'?'selected':''?>>Available</option><option value="out_of_stock" <?=($product['availability']??'')==='out_of_stock'?'selected':''?>>Out of stock</option><option value="coming_soon" <?=($product['availability']??'')==='coming_soon'?'selected':''?>>Coming soon</option></select></label>
          </div>
          <label class="checkbox-label"><input type="checkbox" name="is_featured" value="1" <?=!empty($product['is_featured'])?'checked':''?>> Feature on homepage</label>
          <label>Short description<textarea name="short_description" maxlength="12000"><?=admin_escape($product['short_description']??'')?></textarea></label>
          <label>Full description<textarea name="description" rows="7" maxlength="1000000"><?=admin_escape($product['description']??'')?></textarea></label>
          <div class="grid2">
            <label>Warranty information<textarea name="warranty" maxlength="12000"><?=admin_escape($product['warranty']??'')?></textarea></label>
            <label>Requirements / instructions<textarea name="requirements" maxlength="12000"><?=admin_escape($product['requirements']??'')?></textarea></label>
            <label>License / usage rights<textarea name="license" maxlength="12000"><?=admin_escape($product['license']??'')?></textarea></label>
            <label>Compatibility<input name="compatibility" maxlength="255" value="<?=admin_escape($product['compatibility']??'')?>"></label>
          </div>
          <div class="grid2">
            <label>SEO title<input name="seo_title" maxlength="190" value="<?=admin_escape($product['seo_title']??'')?>"></label>
            <label>SEO meta description<textarea name="meta_description" maxlength="320"><?=admin_escape($product['meta_description']??'')?></textarea></label>
            <label>SEO keywords<input name="seo_keywords" maxlength="60000" value="<?=admin_escape($product['seo_keywords']??'')?>"></label>
            <label>SEO image alt text<input name="image_alt" maxlength="255" value="<?=admin_escape($product['image_alt']??'')?>"></label>
          </div>
          <div class="grid2">
            <div>
              <label>Preview image (JPG, PNG, WebP; up to 12 MB)<input type="file" name="image" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp"></label>
              <?php if(!empty($product['image_path'])):?><div class="asset-preview"><img src="product-image.php?id=<?=(int)$product['id']?>&amp;kind=image" alt="Current product preview"><label class="checkbox-label"><input type="checkbox" name="remove_image" value="1"> Remove current preview</label></div><?php endif?>
              <label>Additional gallery images (up to 12 MB each)<input type="file" name="gallery[]" multiple accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp"></label>
              <?php foreach($gallery as $index=>$imagePath):if(!is_string($imagePath))continue;?>
                <div class="gallery-preview">
                  <img src="product-image.php?id=<?=(int)$product['id']?>&amp;kind=gallery&amp;index=<?=(int)$index?>" alt="Gallery image <?=((int)$index)+1?>">
                  <label class="checkbox-label"><input type="checkbox" name="keep_gallery[]" value="<?=admin_escape($imagePath)?>" checked> Keep gallery image <?=((int)$index)+1?></label>
                </div>
              <?php endforeach?>
            </div>
            <div>
              <label>Downloadable product file (up to 500 MB)<input type="file" name="digital_file" accept=".blend,.zip,.fbx,.obj,.glb,.gltf,.png,.jpg,.jpeg,.webp,.pdf,.txt" <?=$orderCount>0?'disabled':''?>></label>
              <?php if(!empty($product['file_name'])):?><p class="hint">Current file: <?=admin_escape($product['file_name'])?> (<?=number_format(((int)$product['file_size'])/1048576,2)?> MB). <?=$orderCount>0?'Replacement is blocked because this product has order history.':'You may replace this file while no orders reference the product.'?></p><?php else:?><p class="hint">No real download file uploaded. Drafts may be saved without one; purchasable products require an actual file.</p><?php endif?>
            </div>
          </div>
          <button class="btn" type="submit">Save product</button>
        </form>
      </section>
<?php admin_layout_end(); ?>
