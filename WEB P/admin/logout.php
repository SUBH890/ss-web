<?php
require dirname(__DIR__).'/lib.php';
admin_required();
if($_SERVER['REQUEST_METHOD']!=='POST'){
    http_response_code(405);
    header('Allow: POST');
    exit('Method not allowed.');
}
admin_csrf_verify($_POST['csrf_token']??null);

$cookie=session_get_cookie_params();
$_SESSION=[];
setcookie(session_name(),'',[
    'expires'=>time()-42000,
    'path'=>$cookie['path']?:'/',
    'domain'=>$cookie['domain'],
    'secure'=>$cookie['secure'],
    'httponly'=>$cookie['httponly'],
    'samesite'=>$cookie['samesite']?:'Lax'
]);
if(!session_destroy()){
    error_log('RENDERX admin logout: session destruction failed.');
    http_response_code(500);
    exit('Unable to complete sign out. Please close your browser and retry.');
}
header('Location: login.php');
exit;
