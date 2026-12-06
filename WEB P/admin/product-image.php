<?php
require dirname(__DIR__).'/lib.php';
admin_required();
$id=filter_input(INPUT_GET,'id',FILTER_VALIDATE_INT);
$kind=is_string($_GET['kind']??null)?$_GET['kind']:'image';
if(!$id||$id<1){http_response_code(404);exit;}
try{
    $query=db()->prepare('SELECT image_path,gallery_images FROM products WHERE id=?');
    $query->execute([$id]);
    $product=$query->fetch();
}catch(PDOException $error){
    error_log('RENDERX admin product image database error: '.$error->getMessage());
    http_response_code(503);
    exit;
}
if(!$product){http_response_code(404);exit;}
$filename=null;
if($kind==='image'){
    $filename=$product['image_path'];
}elseif($kind==='gallery'){
    $index=filter_input(INPUT_GET,'index',FILTER_VALIDATE_INT);
    $gallery=json_decode((string)($product['gallery_images']??''),true);
    if(is_array($gallery)&&$index!==false&&$index!==null&&$index>=0&&isset($gallery[$index])&&is_string($gallery[$index])){
        $filename=$gallery[$index];
    }
}
try{
    $path=is_string($filename)?private_storage_file($filename):null;
}catch(RuntimeException $error){
    error_log('RENDERX admin product image storage error: '.$error->getMessage());
    http_response_code(503);
    exit;
}
if(!$path){http_response_code(404);exit;}
$finfo=finfo_open(FILEINFO_MIME_TYPE);
if($finfo===false){http_response_code(500);exit;}
$mime=finfo_file($finfo,$path);
finfo_close($finfo);
if(!in_array($mime,['image/jpeg','image/png','image/webp'],true)){http_response_code(404);exit;}
header('Content-Type: '.$mime);
header('Content-Length: '.filesize($path));
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
readfile($path);
