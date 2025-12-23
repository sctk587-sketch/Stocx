<?php
require_once 'auth.php'; require_login(); require_admin();
require_once 'db.php'; require_once 'layout.php';
$id = (int)($_GET['id'] ?? 0);
$data = ['username'=>'','display_name'=>'','role'=>'user'];
if ($id) { $st=$db->prepare("SELECT * FROM users WHERE id=?"); $st->execute([$id]); $u=$st->fetch(); if(!$u){ header('Location: users.php'); exit; } $data=$u; }
if ($_SERVER['REQUEST_METHOD']==='POST') {
  $username = trim($_POST['username'] ?? '');
  $display  = trim($_POST['display_name'] ?? '');
  $role     = ($_POST['role'] ?? 'user') === 'admin' ? 'admin' : 'user';
  $pass     = (string)($_POST['password'] ?? '');
  if ($username === '') { $err='ใส่ Username'; }
  if (empty($err)) {
    try {
      if ($id) {
        if ($pass !== '') {
          $hash = password_hash($pass, PASSWORD_DEFAULT);
          $db->prepare("UPDATE users SET username=?, display_name=?, role=?, pass_hash=? WHERE id=?")->execute([$username,$display,$role,$hash,$id]);
        } else {
          $db->prepare("UPDATE users SET username=?, display_name=?, role=? WHERE id=?")->execute([$username,$display,$role,$id]);
        }
      } else {
        if ($pass === '') { $err='กำหนดรหัสผ่าน'; throw new Exception($err); }
        $hash = password_hash($pass, PASSWORD_DEFAULT);
        $db->prepare("INSERT INTO users(username,pass_hash,display_name,role) VALUES(?,?,?,?)")->execute([$username,$hash,$display,$role]);
      }
      header('Location: users.php?msg=ok'); exit;
    } catch (Throwable $e) {
      $err = $e->getMessage(); if (strpos($err,'Duplicate')!==false) $err='Username ซ้ำ';
    }
  }
  $data['username']=$username; $data['display_name']=$display; $data['role']=$role;
}
head($id?'แก้ไขผู้ใช้':'เพิ่มผู้ใช้'); ?>
<section class="content-header"><div class="container-fluid d-flex justify-content-between align-items-center"><h1><?= $id?'แก้ไขผู้ใช้':'เพิ่มผู้ใช้' ?></h1><a href="users.php" class="btn btn-soft btn-sm"><i class="fa fa-arrow-left mr-1"></i> กลับ</a></div></section>
<section class="content"><div class="container-fluid"><?php if(!empty($err)): ?><div class="alert alert-warning"><?= htmlspecialchars($err) ?></div><?php endif; ?><div class="card"><div class="card-body"><form method="post" autocomplete="off"><div class="form-group"><label>Username</label><input name="username" class="form-control" required value="<?= htmlspecialchars($data['username']) ?>"></div><div class="form-group"><label>ชื่อแสดง</label><input name="display_name" class="form-control" value="<?= htmlspecialchars($data['display_name']) ?>"></div><div class="form-group"><label>บทบาท</label><select name="role" class="form-control"><option value="user" <?= $data['role']==='user'?'selected':'' ?>>user</option><option value="admin" <?= $data['role']==='admin'?'selected':'' ?>>admin</option></select></div><div class="form-group"><label>รหัสผ่าน <?= $id?'<small class="text-muted">(เว้นว่าง = ไม่เปลี่ยน)</small>':'' ?></label><input type="password" name="password" class="form-control" <?= $id?'':'required' ?>></div><div class="text-center"><button class="btn btn-primary"><i class="fa fa-save mr-1"></i> บันทึก</button></div></form></div></div></div></section><?php foot(); ?>
