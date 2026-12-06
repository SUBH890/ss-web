<?php
declare(strict_types=1);
require __DIR__.'/lib.php';

$id=filter_input(INPUT_GET,'id',FILTER_VALIDATE_INT);
if(!$id||$id<1){http_response_code(404);exit;}

$q=db()->prepare("SELECT image_path,gallery_images FROM products WHERE id=? AND is_active=1 AND status='published'");
$q->execute([$id]);
$product=$q->fetch();
if(!$product){http_response_code(404);exit;}
$kind=is_string($_GET['kind']??null)?$_GET['kind']:'image';
if($kind==='image'){
    $imagePath=$product['image_path'];
}elseif($kind==='gallery'){
    $index=filter_input(INPUT_GET,'index',FILTER_VALIDATE_INT);
    $gallery=json_decode((string)($product['gallery_images']??''),true);
    $imagePath=is_array($gallery)&&$index!==false&&$index!==null&&$index>=0&&isset($gallery[$index])
        ?$gallery[$index]:null;
}else{
    http_response_code(404);
    exit;
}
if(!is_string($imagePath)||$imagePath===''){http_response_code(404);exit;}

$filename=basename((string)$imagePath);
$extension=strtolower(pathinfo($filename,PATHINFO_EXTENSION));
$types=['jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png','webp'=>'image/webp'];
if(!isset($types[$extension])){http_response_code(404);exit;}
try{
    $path=private_storage_file($filename);
}catch(RuntimeException $error){
    error_log('RENDERX public product image storage error: '.$error->getMessage());
    http_response_code(503);
    exit;
}
if(!$path){
    http_response_code(404);
    exit;
}

$finfo=finfo_open(FILEINFO_MIME_TYPE);
$mime=$finfo?finfo_file($finfo,$path):false;
if($finfo)finfo_close($finfo);
if($mime!==$types[$extension]){http_response_code(404);exit;}

header('Content-Type: '.$mime);
header('Content-Length: '.filesize($path));
header('Cache-Control: public, max-age=3600');
header('X-Content-Type-Options: nosniff');
readfile($path);
