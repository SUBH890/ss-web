<?php
if(!defined('RENDERX_ADMIN_LAYOUT_ACCESS')){
    http_response_code(404);
    exit;
}

function admin_layout_start(string $title,string $active,string $adminEmail):void{
    $navigation=[
        'Overview'=>['dashboard.php','overview'],
        'Products'=>['products.php','products'],
        'Categories'=>['categories.php','categories'],
        'Orders'=>['orders.php','orders'],
        'Downloads'=>['downloads.php','downloads']
    ];
    ?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width">
  <title><?=admin_escape($title)?> — RENDERX Admin</title>
  <meta name="theme-color" content="#08060D">
  <link rel="icon" type="image/svg+xml" href="../assets/favicon.svg">
  <link rel="stylesheet" href="../assets/style.css">
</head>
<body class="admin-page">
  <header class="top admin-top">
    <a class="brand" href="../index.html">RENDER<span>X</span></a>
    <button class="sidebar-toggle" id="sidebarToggle" type="button" aria-controls="adminSidebar" aria-expanded="false">Menu</button>
    <span class="admin-page-title"><?=admin_escape($title)?></span>
    <span class="admin-account"><?=admin_escape($adminEmail?:'Admin account')?></span>
    <form method="post" action="logout.php" class="logout-form">
      <input type="hidden" name="csrf_token" value="<?=admin_escape(admin_csrf_token())?>">
      <button class="admin" type="submit">Log out</button>
    </form>
  </header>
  <div class="admin-layout">
    <aside class="admin-sidebar" id="adminSidebar" aria-label="Dashboard navigation">
      <span class="sidebar-label">WORKSPACE</span>
      <?php foreach($navigation as $label=>$item):?>
        <a class="sidebar-link <?=$active===$item[1]?'active':''?>" href="<?=$item[0]?>" <?=$active===$item[1]?'aria-current="page"':''?>><?=admin_escape($label)?></a>
      <?php endforeach?>
      <span class="sidebar-link disabled" aria-disabled="true">Customers <small>Coming soon</small></span>
      <span class="sidebar-link disabled" aria-disabled="true">Settings <small>Coming soon</small></span>
      <span class="sidebar-label">STORE</span>
      <a class="sidebar-link" href="../index.html">View marketplace ↗</a>
    </aside>
    <main class="admin-main">
<?php
}

function admin_layout_end():void{
    ?>
    </main>
  </div>
  <script src="../assets/admin.js"></script>
</body>
</html>
<?php
}
