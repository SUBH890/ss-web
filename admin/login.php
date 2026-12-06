<?php
require dirname(__DIR__).'/lib.php';
start_admin_session();

if(!empty($_SESSION['admin_id'])){
    header('Location: dashboard.php');
    exit;
}

$err='';
$genericLoginError='Invalid email or password, or this account is temporarily locked. Please try again later.';
$notice=(string)($_SESSION['admin_notice']??'');
unset($_SESSION['admin_notice']);

if($_SERVER['REQUEST_METHOD']==='POST'){
    admin_csrf_verify($_POST['csrf_token']??null);
    $email=is_string($_POST['email']??null)?trim($_POST['email']):'';
    $password=is_string($_POST['password']??null)?$_POST['password']:'';
    if(strlen($email)>190||strlen($password)>4096){
        $err=$genericLoginError;
    }elseif(filter_var($email,FILTER_VALIDATE_EMAIL)){
        try{
            $query=db()->prepare('SELECT id,password_hash FROM admins WHERE email=?');
            $query->execute([$email]);
            $admin=$query->fetch();
            if($admin){
                $adminId=(int)$admin['id'];
                if(admin_login_lock_remaining($adminId)>0){
                    $err=$genericLoginError;
                }elseif(password_verify($password,$admin['password_hash'])){
                    if(!admin_clear_failed_logins($adminId)){
                        $err=$genericLoginError;
                    }elseif(!session_regenerate_id(true)){
                        error_log('RENDERX admin login: session ID rotation failed.');
                        http_response_code(503);
                        $err='Secure sign-in is temporarily unavailable. Please try again later.';
                    }else{
                        $_SESSION=[
                            'admin_id'=>$adminId,
                            'last_activity'=>time(),
                            'admin_csrf_token'=>bin2hex(random_bytes(32))
                        ];
                        header('Location: dashboard.php');
                        exit;
                    }
                }else{
                    admin_record_failed_login($adminId);
                    $err=$genericLoginError;
                }
            }else{
                $err=$genericLoginError;
            }
        }catch(PDOException $error){
            error_log('RENDERX admin login database error: '.$error->getMessage());
            http_response_code(503);
            $err='Admin sign-in is temporarily unavailable. Please try again later.';
        }catch(RuntimeException $error){
            error_log('RENDERX admin login service error: '.$error->getMessage());
            http_response_code(503);
            $err='Admin sign-in is temporarily unavailable. Please try again later.';
        }
    }else{
        $err=$genericLoginError;
    }
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width">
  <title>RENDERX Admin Login</title>
  <meta name="theme-color" content="#08060D">
  <link rel="icon" type="image/svg+xml" href="../assets/favicon.svg">
  <link rel="stylesheet" href="../assets/style.css">
</head>
<body>
  <header class="top">
    <a class="brand" href="../index.html">RENDER<span>X</span></a>
    <a class="admin" href="../index.html">Back to marketplace</a>
  </header>
  <main class="login-wrap">
    <small>RENDERX / MANAGEMENT</small>
    <h1>Admin login</h1>
    <form method="post" class="panel login-panel" autocomplete="on">
      <input type="hidden" name="csrf_token" value="<?=admin_escape(admin_csrf_token())?>">
      <label for="email">Email</label>
      <input id="email" name="email" type="email" autocomplete="username" maxlength="190" required>
      <label for="password">Password</label>
      <input id="password" name="password" type="password" autocomplete="current-password" maxlength="4096" required>
      <?php if($notice):?><p class="login-notice" role="status"><?=admin_escape($notice)?></p><?php endif?>
      <?php if($err):?><p class="login-error" role="alert"><?=admin_escape($err)?></p><?php endif?>
      <button class="btn" type="submit">Sign in</button>
    </form>
  </main>
</body>
</html>
