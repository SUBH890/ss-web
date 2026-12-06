<?php
require dirname(__DIR__).'/lib.php';
admin_required();
if($_SERVER['REQUEST_METHOD']!=='POST'){
    http_response_code(405);
    header('Allow: POST');
    exit('Method not allowed.');
}
admin_csrf_verify($_POST['csrf_token']??null);
$id=filter_var($_POST['id']??null,FILTER_VALIDATE_INT);
if(!$id||$id<1){http_response_code(400);exit('Invalid product.');}

try{
    $pdo=db();
    $pdo->beginTransaction();
    $query=$pdo->prepare('SELECT id,image_path,gallery_images,download_path FROM products WHERE id=? FOR UPDATE');
    $query->execute([$id]);
    $product=$query->fetch();
    if(!$product){$pdo->rollBack();http_response_code(404);exit('Product not found.');}
    $orders=$pdo->prepare('SELECT COUNT(*) FROM orders WHERE product_id=?');
    $orders->execute([$id]);
    if((int)$orders->fetchColumn()>0){
        $hide=$pdo->prepare("UPDATE products SET status='draft',is_active=0 WHERE id=?");
        $hide->execute([$id]);
        $pdo->commit();
        header('Location: products.php?notice=retained',true,303);
        exit;
    }

    $pdo->prepare('DELETE FROM products WHERE id=?')->execute([$id]);
    $pdo->commit();
    $files=[];
    if(is_string($product['image_path']??null))$files[]=$product['image_path'];
    if(is_string($product['download_path']??null))$files[]=$product['download_path'];
    $gallery=json_decode((string)($product['gallery_images']??''),true);
    if(is_array($gallery)){
        foreach($gallery as $filename)if(is_string($filename))$files[]=$filename;
    }
    $cleanupFailed=false;
    foreach(array_unique($files) as $filename){
        if(strpbrk($filename,'/\\')!==false||basename($filename)!==$filename){
            $cleanupFailed=true;
            error_log('RENDERX product deletion: rejected an unsafe stored filename during cleanup.');
            continue;
        }
        try{
            $references=$pdo->prepare('SELECT COUNT(*) FROM products WHERE image_path=? OR download_path=? OR gallery_images LIKE ?');
            $references->execute([$filename,$filename,'%'.$filename.'%']);
            if((int)$references->fetchColumn()===0){
                $path=private_storage_file($filename);
                if($path&&!unlink($path))$cleanupFailed=true;
            }
        }catch(PDOException|RuntimeException $error){
            $cleanupFailed=true;
            error_log('RENDERX product deletion file cleanup error: '.$error->getMessage());
        }
    }
    header('Location: products.php?notice='.($cleanupFailed?'cleanup':'deleted'),true,303);
    exit;
}catch(PDOException $error){
    if(isset($pdo)&&$pdo->inTransaction())$pdo->rollBack();
    error_log('RENDERX product deletion database error: '.$error->getMessage());
    http_response_code(503);
    exit('Unable to delete the product. Please try again later.');
}
