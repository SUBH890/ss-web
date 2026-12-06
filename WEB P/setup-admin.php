<?php
require __DIR__.'/lib.php';
start_admin_session();

try{
    $adminCount=(int)db()->query('SELECT COUNT(*) FROM admins')->fetchColumn();
}catch(PDOException $error){
    error_log('RENDERX first-admin setup database error: '.$error->getMessage());
    http_response_code(503);
    exit('Admin setup is temporarily unavailable. Please try again later.');
}
if($adminCount>0){
    http_response_code(410);
    exit('Initial admin setup is already complete. Delete setup-admin.php from the server.');
}

$errorMessage='';
$success=false;
if($_SERVER['REQUEST_METHOD']==='POST'){
    admin_csrf_verify($_POST['csrf_token']??null);
    $email=is_string($_POST['email']??null)?trim($_POST['email']):'';
    $password=is_string($_POST['password']??null)?$_POST['password']:'';
    if(!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($email)>190||strlen($password)<12||strlen($password)>4096){
        $errorMessage='Enter a valid email and a password between 12 and 4096 characters.';
    }else{
        try{
            $query=db()->prepare('INSERT INTO admins(email,password_hash) VALUES(?,?)');
            $query->execute([$email,password_hash($password,PASSWORD_DEFAULT)]);
            $success=true;
        }catch(PDOException $error){
            error_log('RENDERX first-admin creation database error: '.$error->getMessage());
            http_response_code(503);
            $errorMessage='Unable to create the admin account. Please verify setup and try again.';
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width">
  <title>Create RENDERX Admin</title>
  <link rel="icon" type="image/svg+xml" href="assets/favicon.svg">
  <link rel="stylesheet" href="assets/style.css">
</head>
<body>
  <main class="login-wrap">
    <small>ONE-TIME STORE SETUP</small>
    <h1>Create admin</h1>
    <?php if($success):?>
      <section class="panel setup-notice">
        <p>Admin account created. Sign in at <a href="admin/login.php">Admin login</a>, then delete <code>setup-admin.php</code> from the server.</p>
      </section>
    <?php else:?>
      <form method="post" class="panel login-panel">
        <input type="hidden" name="csrf_token" value="<?=admin_escape(admin_csrf_token())?>">
        <label for="email">Admin email</label>
        <input id="email" name="email" type="email" autocomplete="username" maxlength="190" required>
        <label for="password">Password (12+ characters)</label>
        <input id="password" name="password" type="password" autocomplete="new-password" minlength="12" maxlength="4096" required>
        <?php if($errorMessage):?><p class="login-error" role="alert"><?=admin_escape($errorMessage)?></p><?php endif?>
        <button class="btn" type="submit">Create admin</button>
      </form>
    <?php endif?>
  </main>
</body>
</html>
