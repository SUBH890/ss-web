<?php
require dirname(__DIR__).'/lib.php';
admin_required();
$pdo=db();
$adminEmail='';
$message='';
$messageType='notice';
if(($_GET['notice']??'')==='saved'){$message='Category saved.';$messageType='success';}
if(($_GET['notice']??'')==='deleted'){$message='Category deleted.';$messageType='success';}
if($_SERVER['REQUEST_METHOD']==='POST'){
    admin_csrf_verify($_POST['csrf_token']??null);
    $action=is_string($_POST['action']??null)?$_POST['action']:'';
    $id=filter_var($_POST['id']??0,FILTER_VALIDATE_INT);
    try{
        if($id===false||$id<0)throw new InvalidArgumentException('Choose a valid category.');
        if($action==='delete'){
            if(!$id||$id<1)throw new InvalidArgumentException('Choose a valid category.');
            $count=$pdo->prepare('SELECT COUNT(*) FROM products WHERE category_id=?');
            $count->execute([$id]);
            if((int)$count->fetchColumn()>0)throw new InvalidArgumentException('This category still has products. Reassign or delete them before deleting the category.');
            $delete=$pdo->prepare('DELETE FROM categories WHERE id=?');
            $delete->execute([$id]);
            $message='Category deleted.';
            $messageType='success';
        }elseif($action==='save'){
            if(!is_string($_POST['name']??null)||!is_string($_POST['slug']??'')||
               !is_string($_POST['description']??'')){
                throw new InvalidArgumentException('Category fields must be text.');
            }
            $name=trim($_POST['name']);
            $slugInput=trim($_POST['slug']??'');
            $description=trim($_POST['description']??'');
            $order=filter_var($_POST['display_order']??0,FILTER_VALIDATE_INT);
            $activeInput=$_POST['is_active']??'0';
            if(!is_string($activeInput)||!in_array($activeInput,['0','1'],true)){
                throw new InvalidArgumentException('Invalid category active setting.');
            }
            $active=$activeInput==='1'?1:0;
            if($name===''||strlen($name)>360||preg_match('//u',$name)!==1||
               strlen($description)>12000||preg_match('//u',$description)!==1||
               $order===false||$order<0||$order>100000){
                throw new InvalidArgumentException('Enter a valid category name, description and display order.');
            }
            $slug=$slugInput===''?slugify($name):strtolower($slugInput);
            if(strlen($slug)>140||!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/',$slug)){
                throw new InvalidArgumentException('Slug must use lowercase letters, numbers and hyphens.');
            }
            if($id&&$id>0){
                $save=$pdo->prepare('UPDATE categories SET name=?,slug=?,description=?,display_order=?,is_active=? WHERE id=?');
                $save->execute([$name,$slug,$description,$order,$active,$id]);
            }else{
                $save=$pdo->prepare('INSERT INTO categories(name,slug,description,display_order,is_active) VALUES(?,?,?,?,?)');
                $save->execute([$name,$slug,$description,$order,$active]);
            }
            $message='Category saved.';
            $messageType='success';
        }else{
            throw new InvalidArgumentException('Unsupported category action.');
        }
    }catch(InvalidArgumentException $error){
        $message=$error->getMessage();
        $messageType='error';
    }catch(PDOException $error){
        error_log('RENDERX category management database error: '.$error->getMessage());
        $message=$error->getCode()==='23000'
            ?'That category name or slug is already in use.'
            :'Unable to save the category. Please try again later.';
        $messageType='error';
    }
    if($messageType==='success'){
        header('Location: categories.php?notice='.($action==='delete'?'deleted':'saved'),true,303);
        exit;
    }
}
try{
    $accountQuery=$pdo->prepare('SELECT email FROM admins WHERE id=?');
    $accountQuery->execute([(int)$_SESSION['admin_id']]);
    $adminEmail=(string)$accountQuery->fetchColumn();
    $categories=$pdo->query('SELECT c.id,c.name,c.slug,c.description,c.display_order,c.is_active,COUNT(p.id) product_count FROM categories c LEFT JOIN products p ON p.category_id=c.id GROUP BY c.id,c.name,c.slug,c.description,c.display_order,c.is_active ORDER BY c.display_order,c.name')->fetchAll();
    $editId=filter_var($_GET['edit']??null,FILTER_VALIDATE_INT);
    $editing=null;
    if($editId&&$editId>0){
        $editQuery=$pdo->prepare('SELECT id,name,slug,description,display_order,is_active FROM categories WHERE id=?');
        $editQuery->execute([$editId]);
        $editing=$editQuery->fetch();
        if(!$editing){http_response_code(404);exit('Category not found.');}
    }
}catch(PDOException $error){
    error_log('RENDERX category list database error: '.$error->getMessage());
    http_response_code(503);
    exit('Category management is temporarily unavailable. Apply the Phase 2 database migration and try again.');
}
$formCategory=$editing;
if($_SERVER['REQUEST_METHOD']==='POST'&&$messageType==='error'&&($_POST['action']??'')==='save'){
    $formCategory=[
        'id'=>filter_var($_POST['id']??0,FILTER_VALIDATE_INT)?:0,
        'name'=>is_string($_POST['name']??null)?$_POST['name']:'',
        'slug'=>is_string($_POST['slug']??null)?$_POST['slug']:'',
        'description'=>is_string($_POST['description']??null)?$_POST['description']:'',
        'display_order'=>filter_var($_POST['display_order']??0,FILTER_VALIDATE_INT)?:0,
        'is_active'=>($_POST['is_active']??'')==='1'?1:0
    ];
}

define('RENDERX_ADMIN_LAYOUT_ACCESS',true);
require __DIR__.'/layout.php';
admin_layout_start('Categories','categories',$adminEmail);
?>
      <div class="page-head">
        <div><small>RENDERX / ADMIN</small><h1>Categories</h1><p>Organize products without changing their existing assignments.</p></div>
      </div>
      <?php if($message):?><p class="form-message <?=admin_escape($messageType)?>" role="status"><?=admin_escape($message)?></p><?php endif?>
      <section class="panel">
        <h2><?=$formCategory?'Edit category':'Add category'?></h2>
        <form method="post" class="category-form">
          <input type="hidden" name="csrf_token" value="<?=admin_escape(admin_csrf_token())?>">
          <input type="hidden" name="action" value="save">
          <input type="hidden" name="id" value="<?=(int)($formCategory['id']??0)?>">
          <div class="grid2">
            <label>Category name<input name="name" maxlength="120" required value="<?=admin_escape($formCategory['name']??'')?>"></label>
            <label>URL slug<input name="slug" maxlength="140" value="<?=admin_escape($formCategory['slug']??'')?>" placeholder="Generated from name if blank"></label>
          </div>
          <label>Description<textarea name="description" maxlength="4000"><?=admin_escape($formCategory['description']??'')?></textarea></label>
          <div class="grid2">
            <label>Display order<input name="display_order" type="number" min="0" max="100000" value="<?=(int)($formCategory['display_order']??0)?>"></label>
            <label class="checkbox-label"><input type="checkbox" name="is_active" value="1" <?=!isset($formCategory['is_active'])||$formCategory['is_active']?'checked':''?>> Active on storefront</label>
          </div>
          <button class="btn" type="submit"><?=$formCategory?'Save category':'Add category'?></button>
          <?php if($formCategory):?><a class="table-action" href="categories.php">Cancel edit</a><?php endif?>
        </form>
      </section>
      <section class="panel">
        <div class="section-heading"><h2>Categories</h2><span><?=count($categories)?> total</span></div>
        <div class="scroll">
          <table class="data-table">
            <thead><tr><th>Name</th><th>Slug</th><th>Products</th><th>Order</th><th>Status</th><th>Actions</th></tr></thead>
            <tbody>
              <?php if(!$categories):?><tr><td colspan="6" class="table-empty">No categories are configured.</td></tr><?php endif?>
              <?php foreach($categories as $category):?>
                <tr>
                  <td><?=admin_escape($category['name'])?></td>
                  <td><?=admin_escape($category['slug'])?></td>
                  <td><?=(int)$category['product_count']?></td>
                  <td><?=(int)$category['display_order']?></td>
                  <td><span class="status-pill <?=$category['is_active']?'published':'hidden-status'?>"><?=$category['is_active']?'Active':'Inactive'?></span></td>
                  <td class="action-cell">
                    <a class="table-action" href="categories.php?edit=<?=(int)$category['id']?>">Edit</a>
                    <form method="post" class="inline-form" onsubmit="return confirm('Delete this category? It must not contain products.')">
                      <input type="hidden" name="csrf_token" value="<?=admin_escape(admin_csrf_token())?>">
                      <input type="hidden" name="action" value="delete">
                      <input type="hidden" name="id" value="<?=(int)$category['id']?>">
                      <button class="table-action danger-action" type="submit">Delete</button>
                    </form>
                  </td>
                </tr>
              <?php endforeach?>
            </tbody>
          </table>
        </div>
      </section>
<?php admin_layout_end(); ?>
