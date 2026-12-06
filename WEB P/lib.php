<?php
declare(strict_types=1);

ini_set('display_errors','0');
ini_set('log_errors','1');
if(ini_get('display_errors')!=='0'||ini_get('log_errors')!=='1'){
    error_log('RENDERX PHP error-display hardening could not be enabled.');
    http_response_code(500);
    exit('The service is temporarily unavailable.');
}

$configFile=__DIR__.'/config.php';
if(!file_exists($configFile)){
    http_response_code(503);
    exit('Setup required: copy config.example.php to config.php and enter database settings.');
}
$CFG=require $configFile;

function db():PDO{
    static $pdo=null;
    global $CFG;
    if(!$pdo){
        $d=$CFG['db'];
        $pdo=new PDO("mysql:host={$d['host']};dbname={$d['name']};charset=utf8mb4",$d['user'],$d['pass'],[
            PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC
        ]);
    }
    return $pdo;
}

function json_out(array $data,int $code=200):never{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data);
    exit;
}

function input_json():array{
    $value=json_decode(file_get_contents('php://input'),true);
    return is_array($value)?$value:[];
}

function admin_setting(string $key,int $default,int $minimum,int $maximum):int{
    global $CFG;
    if(!array_key_exists($key,$CFG))return $default;
    $value=filter_var($CFG[$key],FILTER_VALIDATE_INT);
    if($value===false||$value<$minimum||$value>$maximum){
        error_log('RENDERX configuration error: invalid '.$key);
        http_response_code(500);
        exit('Admin security configuration is invalid.');
    }
    return $value;
}

function admin_session_timeout():int{
    return admin_setting('admin_session_timeout_seconds',1800,300,86400);
}

function admin_login_max_attempts():int{
    return 5;
}

function admin_login_lockout_seconds():int{
    return 86400;
}

function start_admin_session():void{
    static $initialized=false;
    if(session_status()===PHP_SESSION_ACTIVE){
        if($initialized)return;
        ini_set('display_errors','0');
        ini_set('log_errors','1');
        error_log('RENDERX admin session initialization error: session was started before security settings.');
        http_response_code(500);
        exit('Secure admin session settings are unavailable.');
    }

    $requiredIni=[
        'display_errors'=>'0',
        'log_errors'=>'1',
        'session.use_strict_mode'=>'1',
        'session.use_only_cookies'=>'1',
        'session.use_trans_sid'=>'0'
    ];
    foreach($requiredIni as $setting=>$value){
        ini_set($setting,$value);
        if(ini_get($setting)!==$value){
            error_log('RENDERX admin session initialization error: cannot set '.$setting);
            http_response_code(500);
            exit('Secure admin session settings are unavailable.');
        }
    }

    $secure=(isset($_SERVER['HTTPS'])&&strtolower((string)$_SERVER['HTTPS'])!=='off'&&$_SERVER['HTTPS']!=='')
        ||(int)($_SERVER['SERVER_PORT']??0)===443;
    session_name('RENDERXADMIN');
    session_set_cookie_params([
        'lifetime'=>0,
        'path'=>'/',
        'secure'=>$secure,
        'httponly'=>true,
        'samesite'=>'Lax'
    ]);
    if(!session_start())throw new RuntimeException('Could not start admin session.');
    $initialized=true;

    $now=time();
    if(!empty($_SESSION['admin_id'])){
        $lastActivity=(int)($_SESSION['last_activity']??0);
        if($lastActivity<1||$now-$lastActivity>=admin_session_timeout()){
            $_SESSION=[];
            if(!session_regenerate_id(true))throw new RuntimeException('Could not rotate expired admin session.');
            $_SESSION['admin_notice']='Your session expired due to inactivity. Please sign in again.';
        }else{
            $_SESSION['last_activity']=$now;
        }
    }
    if(!is_string($_SESSION['admin_csrf_token']??null)||strlen($_SESSION['admin_csrf_token'])!==64){
        $_SESSION['admin_csrf_token']=bin2hex(random_bytes(32));
    }
}

function admin_required():void{
    start_admin_session();
    if(!empty($_SESSION['admin_id']))return;
    if(in_array($_SERVER['REQUEST_METHOD']??'GET',['GET','HEAD'],true)){
        header('Location: login.php');
        exit;
    }
    http_response_code(401);
    exit('Authentication required.');
}

function admin_csrf_token():string{
    start_admin_session();
    return (string)$_SESSION['admin_csrf_token'];
}

function admin_csrf_verify($token):void{
    start_admin_session();
    $expected=is_string($_SESSION['admin_csrf_token']??null)?$_SESSION['admin_csrf_token']:'';
    if(!is_string($token)||$expected===''||!hash_equals($expected,$token)){
        http_response_code(403);
        exit('Invalid or expired request token. Reload the page and try again.');
    }
}

function admin_escape($value):string{
    return htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
}

function store_currency():string{
    global $CFG;
    $currency=strtoupper((string)($CFG['currency']??'USD'));
    if(!preg_match('/^[A-Z]{3}$/',$currency)){
        error_log('RENDERX configuration error: invalid currency.');
        http_response_code(500);
        exit('Store currency configuration is invalid.');
    }
    return $currency;
}

function config_integer(string $key,int $default,int $minimum,int $maximum):int{
    global $CFG;
    if(!array_key_exists($key,$CFG))return $default;
    $value=filter_var($CFG[$key],FILTER_VALIDATE_INT);
    if($value===false||$value<$minimum||$value>$maximum){
        error_log('RENDERX configuration error: invalid '.$key);
        http_response_code(500);
        exit('Store configuration is invalid.');
    }
    return $value;
}

function download_expiry_hours():int{
    return config_integer('download_expiry_hours',72,1,720);
}

function max_downloads_per_order():int{
    return config_integer('max_downloads_per_order',5,1,1000);
}

function checkout_attempts_per_hour():int{
    return config_integer('checkout_attempts_per_hour',10,1,100);
}

function payment_checkout_available():bool{
    global $CFG;
    $paypal=$CFG['paypal']??null;
    $siteUrl=parse_url((string)($CFG['site_url']??''));
    return is_array($paypal)&&
        is_string($paypal['client_id']??null)&&trim($paypal['client_id'])!==''&&
        is_string($paypal['secret']??null)&&trim($paypal['secret'])!==''&&
        is_string($paypal['webhook_id']??null)&&trim($paypal['webhook_id'])!==''&&
        in_array($paypal['mode']??null,['sandbox','live'],true)&&
        is_array($siteUrl)&&($siteUrl['scheme']??'')==='https'&&
        !empty($siteUrl['host'])&&!isset($siteUrl['user'])&&!isset($siteUrl['pass'])&&
        !isset($siteUrl['query'])&&!isset($siteUrl['fragment'])&&
        function_exists('curl_init');
}

function private_storage_directory():string{
    $directory=__DIR__.'/storage/private';
    if(!is_dir($directory)&&!mkdir($directory,0750,true)&&!is_dir($directory)){
        throw new RuntimeException('Could not prepare private file storage.');
    }
    $resolved=realpath($directory);
    if($resolved===false)throw new RuntimeException('Could not resolve private file storage.');
    return $resolved;
}

function private_storage_file(string $filename):?string{
    if($filename===''||strpbrk($filename,'/\\')!==false||basename($filename)!==$filename)return null;
    $directory=private_storage_directory();
    $path=realpath($directory.DIRECTORY_SEPARATOR.$filename);
    if($path===false||strtolower(dirname($path))!==strtolower($directory)||!is_file($path))return null;
    return $path;
}

function store_uploaded_asset(array $file,string $kind):array{
    $rules=[
        'image'=>[
            'max'=>12*1024*1024,
            'types'=>[
                'jpg'=>['image/jpeg'],
                'jpeg'=>['image/jpeg'],
                'png'=>['image/png'],
                'webp'=>['image/webp']
            ]
        ],
        'digital'=>[
            'max'=>500*1024*1024,
            'types'=>[
                'blend'=>['application/octet-stream','application/x-blender'],
                'zip'=>['application/zip','application/x-zip-compressed','application/octet-stream'],
                'fbx'=>['application/octet-stream','application/x-autodesk-fbx','text/plain'],
                'obj'=>['text/plain','application/octet-stream','application/x-tgif'],
                'glb'=>['model/gltf-binary','application/octet-stream'],
                'gltf'=>['model/gltf+json','application/json','text/plain'],
                'png'=>['image/png'],
                'jpg'=>['image/jpeg'],
                'jpeg'=>['image/jpeg'],
                'webp'=>['image/webp'],
                'pdf'=>['application/pdf'],
                'txt'=>['text/plain']
            ]
        ]
    ];
    if(!isset($rules[$kind]))throw new InvalidArgumentException('Unsupported upload type.');
    if(($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK)throw new InvalidArgumentException('Upload failed.');
    $temporaryPath=$file['tmp_name']??'';
    $rawName=is_string($file['name']??null)?$file['name']:'';
    $originalName=basename(str_replace('\\','/',$rawName));
    $originalName=preg_replace('/[\x00-\x1F\x7F"\\\\]/','_',$originalName);
    $size=(int)($file['size']??0);
    $extension=strtolower(pathinfo($originalName,PATHINFO_EXTENSION));
    if(!is_string($temporaryPath)||!is_string($originalName)||$originalName===''||
       $size<1||$size>$rules[$kind]['max']||!is_uploaded_file($temporaryPath)){
        throw new InvalidArgumentException('Upload is invalid or exceeds the file size limit.');
    }
    if(!isset($rules[$kind]['types'][$extension])){
        throw new InvalidArgumentException('File extension is not allowed.');
    }
    if(!function_exists('finfo_open')||($kind==='image'&&!function_exists('getimagesize'))){
        throw new RuntimeException('File inspection support is unavailable.');
    }
    $finfo=finfo_open(FILEINFO_MIME_TYPE);
    if($finfo===false)throw new RuntimeException('Could not inspect uploaded file type.');
    $mime=finfo_file($finfo,$temporaryPath);
    finfo_close($finfo);
    $blockedMime=['application/x-dosexec','application/x-msdownload','application/vnd.microsoft.portable-executable',
        'application/x-executable','application/x-sharedlib',
        'application/x-httpd-php','text/x-php','application/javascript','text/javascript'];
    if(!is_string($mime)||in_array($mime,$blockedMime,true)||
       !in_array($mime,$rules[$kind]['types'][$extension],true)){
        throw new InvalidArgumentException('File content does not match an allowed type.');
    }
    if($kind==='image'){
        $imageInfo=@getimagesize($temporaryPath);
        if(!is_array($imageInfo)||($imageInfo['mime']??'')!==$mime){
            throw new InvalidArgumentException('Preview image is invalid.');
        }
    }
    $directory=private_storage_directory();
    $storedName=bin2hex(random_bytes(16)).'.'.$extension;
    if(!move_uploaded_file($temporaryPath,$directory.DIRECTORY_SEPARATOR.$storedName)){
        throw new RuntimeException('Could not store uploaded file.');
    }
    return ['path'=>$storedName,'name'=>$originalName,'size'=>$size];
}

function with_admin_login_attempts(callable $operation){
    $directory=__DIR__.'/storage/private';
    if(!is_dir($directory)&&!mkdir($directory,0700,true)&&!is_dir($directory)){
        throw new RuntimeException('Could not create private login-tracking storage.');
    }
    $path=$directory.'/admin-login-attempts.json';
    $handle=fopen($path,'c+');
    if($handle===false)throw new RuntimeException('Could not open private login-tracking storage.');
    if(!flock($handle,LOCK_EX)){
        fclose($handle);
        throw new RuntimeException('Could not lock private login-tracking storage.');
    }

    try{
        if(!chmod($path,0600))throw new RuntimeException('Could not secure login-tracking storage permissions.');
        rewind($handle);
        $contents=stream_get_contents($handle);
        if($contents===false)throw new RuntimeException('Could not read login-tracking storage.');
        $records=[];
        if(trim($contents)!==''){
            try{
                $decoded=json_decode($contents,true,512,JSON_THROW_ON_ERROR);
            }catch(JsonException $error){
                throw new RuntimeException('Login-tracking storage is invalid.',0,$error);
            }
            if(!is_array($decoded))throw new RuntimeException('Login-tracking storage is invalid.');
            $records=$decoded;
        }

        $result=$operation($records);
        $encoded=json_encode($records,JSON_THROW_ON_ERROR);
        rewind($handle);
        if(!ftruncate($handle,0))throw new RuntimeException('Could not update login-tracking storage.');
        $length=strlen($encoded);
        $written=0;
        while($written<$length){
            $chunk=fwrite($handle,substr($encoded,$written));
            if($chunk===false||$chunk===0)throw new RuntimeException('Could not update login-tracking storage.');
            $written+=$chunk;
        }
        if(!fflush($handle))throw new RuntimeException('Could not flush login-tracking storage.');
        return $result;
    }finally{
        flock($handle,LOCK_UN);
        fclose($handle);
    }
}

function admin_login_attempt_key(int $adminId):string{
    return hash('sha256','renderx-admin:'.$adminId);
}

function admin_login_lock_remaining(int $adminId):int{
    $key=admin_login_attempt_key($adminId);
    return with_admin_login_attempts(static function(array &$records)use($key):int{
        $entry=$records[$key]??null;
        if(!is_array($entry))return 0;
        $lockUntil=(int)($entry['locked_until']??0);
        if($lockUntil>time())return $lockUntil-time();
        if($lockUntil>0)unset($records[$key]);
        return 0;
    });
}

function admin_record_failed_login(int $adminId):array{
    $key=admin_login_attempt_key($adminId);
    $maxAttempts=admin_login_max_attempts();
    $lockoutSeconds=admin_login_lockout_seconds();
    return with_admin_login_attempts(static function(array &$records)use($key,$maxAttempts,$lockoutSeconds):array{
        $now=time();
        $entry=$records[$key]??['failed_attempts'=>0,'locked_until'=>0];
        if(!is_array($entry))throw new RuntimeException('Login-tracking record is invalid.');
        $lockUntil=(int)($entry['locked_until']??0);
        if($lockUntil>$now)return ['locked'=>true,'remaining'=>0];
        $failures=(int)($entry['failed_attempts']??0)+1;
        $locked=$failures>=$maxAttempts;
        $records[$key]=[
            'failed_attempts'=>$failures,
            'locked_until'=>$locked?$now+$lockoutSeconds:0
        ];
        return ['locked'=>$locked,'remaining'=>$locked?0:$maxAttempts-$failures];
    });
}

function admin_clear_failed_logins(int $adminId):bool{
    $key=admin_login_attempt_key($adminId);
    return with_admin_login_attempts(static function(array &$records)use($key):bool{
        $entry=$records[$key]??null;
        if(is_array($entry)&&(int)($entry['locked_until']??0)>time())return false;
        unset($records[$key]);
        return true;
    });
}

function slugify(string $s):string{
    $s=strtolower(trim($s));
    $s=preg_replace('/[^a-z0-9]+/','-',$s);
    return trim($s,'-')?:bin2hex(random_bytes(4));
}

