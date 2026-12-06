<?php
require dirname(__DIR__).'/lib.php';
admin_required();
if($_SERVER['REQUEST_METHOD']!=='POST'){
    http_response_code(405);
    header('Allow: POST');
    exit('Method not allowed.');
}
admin_csrf_verify($_POST['csrf_token']??null);

$readText=static function(string $key,int $maxBytes):string{
    $value=$_POST[$key]??'';
    if(!is_string($value)||strlen($value)>$maxBytes||preg_match('//u',$value)!==1){
        throw new InvalidArgumentException('One or more text fields are invalid or too long.');
    }
    return trim($value);
};
$readVarchar=static function(string $key,int $maxCharacters,int $maxBytes)use($readText):string{
    $value=$readText($key,$maxBytes);
    if(preg_match_all('/./us',$value,$matches)===false||count($matches[0])>$maxCharacters){
        throw new InvalidArgumentException('One or more text fields exceed their allowed length.');
    }
    return $value;
};
$id=filter_var($_POST['id']??0,FILTER_VALIDATE_INT);
if($id===false||$id<0){http_response_code(400);exit('Invalid product ID.');}
$id=(int)$id;
$newAssets=[];

try{
    $pdo=db();
    $existing=null;
    if($id>0){
        $existingQuery=$pdo->prepare('SELECT * FROM products WHERE id=?');
        $existingQuery->execute([$id]);
        $existing=$existingQuery->fetch();
        if(!$existing){http_response_code(404);exit('Product not found.');}
    }

    $name=$readVarchar('name',190,760);
    $slugInput=$readVarchar('slug',210,840);
    $slug=$slugInput===''?slugify($name):strtolower($slugInput);
    $categoryId=filter_var($_POST['category_id']??null,FILTER_VALIDATE_INT);
    $priceInput=$_POST['price']??null;
    $salePriceInput=$_POST['sale_price']??'';
    $status=is_string($_POST['status']??null)?$_POST['status']:'';
    $availability=is_string($_POST['availability']??null)?$_POST['availability']:'';
    if($name===''||!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/',$slug)||strlen($slug)>210||
       !$categoryId||$categoryId<1||
       !is_string($priceInput)||!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/',$priceInput)||
       !in_array($status,['draft','published'],true)||
       !in_array($availability,['available','out_of_stock','coming_soon'],true)){
        throw new InvalidArgumentException('Enter a valid product name, slug, category, price, status and availability.');
    }
    $price=(float)$priceInput;
    if(!is_finite($price)||$price>99999999.99)throw new InvalidArgumentException('Product price is outside the allowed range.');
    $salePrice=null;
    if(!is_string($salePriceInput))throw new InvalidArgumentException('Invalid offer price.');
    if($salePriceInput!==''){
        if(!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/',$salePriceInput))throw new InvalidArgumentException('Enter a valid offer price.');
        $salePrice=(float)$salePriceInput;
        if(!is_finite($salePrice)||$salePrice<0||$salePrice>$price)throw new InvalidArgumentException('Offer price must be between zero and the regular price.');
    }

    $categoryQuery=$pdo->prepare('SELECT is_active FROM categories WHERE id=?');
    $categoryQuery->execute([$categoryId]);
    $categoryActive=$categoryQuery->fetchColumn();
    if($categoryActive===false)throw new InvalidArgumentException('Select a valid category.');
    if(!(int)$categoryActive&&(!$existing||(int)$existing['category_id']!==$categoryId)){
        throw new InvalidArgumentException('Select an active category for this product.');
    }

    $shortDescription=$readText('short_description',12000);
    $description=$readText('description',1000000);
    $badge=$readVarchar('badge',60,240);
    $license=$readText('license',12000);
    $compatibility=$readVarchar('compatibility',255,1020);
    $warranty=$readText('warranty',12000);
    $requirements=$readText('requirements',12000);
    $seoTitle=$readVarchar('seo_title',190,760);
    $metaDescription=$readVarchar('meta_description',320,1280);
    $seoKeywords=$readText('seo_keywords',60000);
    $imageAlt=$readVarchar('image_alt',255,1020);
    $featured=isset($_POST['is_featured']);
    if($featured&&$_POST['is_featured']!=='1')throw new InvalidArgumentException('Invalid featured setting.');
    $removeImage=$_POST['remove_image']??'0';
    if(!is_string($removeImage)||!in_array($removeImage,['0','1'],true)){
        throw new InvalidArgumentException('Invalid preview image setting.');
    }
    if($seoTitle==='')$seoTitle=$name;
    if($imageAlt==='')$imageAlt=$name;

    $oldGallery=json_decode((string)($existing['gallery_images']??''),true);
    if(!is_array($oldGallery))$oldGallery=[];
    $keepInput=$_POST['keep_gallery']??[];
    if(!is_array($keepInput))throw new InvalidArgumentException('Invalid gallery selection.');
    $gallery=[];
    foreach($keepInput as $filename){
        if(!is_string($filename)||!in_array($filename,$oldGallery,true))throw new InvalidArgumentException('Invalid gallery selection.');
        if(!in_array($filename,$gallery,true))$gallery[]=$filename;
    }

    $imagePath=is_string($existing['image_path']??null)?$existing['image_path']:null;
    $filePath=is_string($existing['download_path']??null)?$existing['download_path']:null;
    $fileName=is_string($existing['file_name']??null)?$existing['file_name']:null;
    $fileSize=(int)($existing['file_size']??0);
    if($existing&&!empty($_FILES['digital_file']['name'])){
        $orderCount=$pdo->prepare('SELECT COUNT(*) FROM orders WHERE product_id=?');
        $orderCount->execute([$id]);
        if((int)$orderCount->fetchColumn()>0){
            throw new InvalidArgumentException('This product has order history. Its download file cannot be replaced; create a new product to protect existing customer downloads.');
        }
    }
    if($removeImage==='1')$imagePath=null;
    if(!empty($_FILES['image']['name'])){
        $image=store_uploaded_asset($_FILES['image'],'image');
        $newAssets[]=$image['path'];
        $imagePath=$image['path'];
    }
    if(!empty($_FILES['digital_file']['name'])){
        $upload=store_uploaded_asset($_FILES['digital_file'],'digital');
        $newAssets[]=$upload['path'];
        $filePath=$upload['path'];
        $fileName=$upload['name'];
        $fileSize=$upload['size'];
    }
    if(isset($_FILES['gallery'])){
        $galleryFiles=$_FILES['gallery'];
        if(!is_array($galleryFiles['name']??null)||!is_array($galleryFiles['tmp_name']??null)||
           !is_array($galleryFiles['error']??null)||!is_array($galleryFiles['size']??null)){
            throw new InvalidArgumentException('Invalid gallery upload.');
        }
        $uploadCount=count($galleryFiles['name']);
        if($uploadCount>20)throw new InvalidArgumentException('Upload no more than 20 gallery images at a time.');
        for($index=0;$index<$uploadCount;$index++){
            if(($galleryFiles['error'][$index]??UPLOAD_ERR_NO_FILE)===UPLOAD_ERR_NO_FILE)continue;
            $single=[];
            foreach(['name','type','tmp_name','error','size'] as $key){
                $single[$key]=$galleryFiles[$key][$index]??null;
            }
            $galleryUpload=store_uploaded_asset($single,'image');
            $newAssets[]=$galleryUpload['path'];
            $gallery[]=$galleryUpload['path'];
        }
    }
    if(count($gallery)>20)throw new InvalidArgumentException('A product may have no more than 20 gallery images.');

    $existingWasAvailable=$existing&&$existing['status']==='published'&&$existing['availability']==='available';
    if($status==='published'&&$availability==='available'&&!$existingWasAvailable){
        if(!$filePath||!private_storage_file($filePath)){
            throw new InvalidArgumentException('Upload the real product file before publishing it as available.');
        }
        if(!payment_checkout_available()){
            throw new InvalidArgumentException('PayPal checkout is not fully configured. Keep this product as a draft or mark it coming soon/out of stock.');
        }
    }

    $currency=$existing?(string)$existing['currency']:store_currency();
    $galleryJson=$gallery?json_encode(array_values($gallery),JSON_THROW_ON_ERROR):null;
    $isActive=$status==='published'?1:0;
    if($existing){
        $query=$pdo->prepare('UPDATE products SET name=?,slug=?,category_id=?,short_description=?,description=?,price=?,sale_price=?,currency=?,badge=?,image_path=?,gallery_images=?,download_path=?,file_name=?,file_size=?,license=?,compatibility=?,warranty=?,requirements=?,seo_title=?,meta_description=?,seo_keywords=?,image_alt=?,is_featured=?,status=?,availability=?,is_active=? WHERE id=?');
        $query->execute([$name,$slug,$categoryId,$shortDescription,$description,$price,$salePrice,$currency,$badge,$imagePath,$galleryJson,$filePath,$fileName,$fileSize,$license,$compatibility,$warranty,$requirements,$seoTitle,$metaDescription,$seoKeywords,$imageAlt,$featured?1:0,$status,$availability,$isActive,$id]);
    }else{
        $query=$pdo->prepare('INSERT INTO products(name,slug,category_id,short_description,description,price,sale_price,currency,badge,image_path,gallery_images,download_path,file_name,file_size,license,compatibility,warranty,requirements,seo_title,meta_description,seo_keywords,image_alt,is_featured,status,availability,is_sample,is_active) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,0,?)');
        $query->execute([$name,$slug,$categoryId,$shortDescription,$description,$price,$salePrice,$currency,$badge,$imagePath,$galleryJson,$filePath,$fileName,$fileSize,$license,$compatibility,$warranty,$requirements,$seoTitle,$metaDescription,$seoKeywords,$imageAlt,$featured?1:0,$status,$availability,$isActive]);
    }
}catch(InvalidArgumentException $error){
    foreach($newAssets as $asset){$path=private_storage_file($asset);if($path)@unlink($path);}
    http_response_code(400);
    exit(admin_escape($error->getMessage()));
}catch(PDOException $error){
    foreach($newAssets as $asset){$path=private_storage_file($asset);if($path)@unlink($path);}
    error_log('RENDERX product save database error: '.$error->getMessage());
    if($error->getCode()==='23000'){
        http_response_code(409);
        exit('That product slug is already in use.');
    }
    http_response_code(503);
    exit('Unable to save the product. Please try again later.');
}catch(RuntimeException $error){
    foreach($newAssets as $asset){$path=private_storage_file($asset);if($path)@unlink($path);}
    error_log('RENDERX product upload error: '.$error->getMessage());
    http_response_code(500);
    exit('Unable to process the product files. Please try again later.');
}

header('Location: products.php?notice=saved',true,303);
exit;
