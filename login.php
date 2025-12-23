<?php
require_once __DIR__ . '/auth.php';

// ถ้าล็อกอินอยู่แล้ว → กลับไปหน้าแรก (หรือ next ที่ได้มา)
if (is_logged_in()) {
  $next = $_GET['next'] ?? '/index.php';
  // ป้องกัน open redirect: รับเฉพาะ path ภายใน (ต้องขึ้นต้นด้วย '/')
  if (!is_string($next) || $next === '' || $next[0] !== '/') $next = '/index.php';
  header('Location: ' . $next);
  exit;
}

$err = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $u = trim($_POST['username'] ?? '');
  $p = (string)($_POST['password'] ?? '');
  $next = $_POST['next'] ?? ($_GET['next'] ?? '/index.php');

  // ป้องกัน open redirect: ต้องเป็น path ภายในเท่านั้น
  if (!is_string($next) || $next === '' || $next[0] !== '/') $next = '/index.php';

  if ($u !== '' && $p !== '') {
    if (login($u, $p)) {
      header('Location: ' . $next);
      exit;
    } else {
      $err = 'ชื่อผู้ใช้หรือรหัสผ่านไม่ถูกต้อง';
    }
  } else {
    $err = 'กรอกให้ครบ';
  }
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>เข้าสู่ระบบ</title>

  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/admin-lte@3.2/dist/css/adminlte.min.css">
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
  <link rel="stylesheet" href="assets/custom.css">
</head>
<body class="hold-transition login-page" style="min-height:100vh;">

  <div class="login-box">
    <div class="card card-outline card-primary">
      <div class="card-header text-center">
        <b>Stock</b> Login
      </div>

      <div class="card-body">
        <?php if ($err): ?>
          <div class="alert alert-warning"><?= htmlspecialchars($err) ?></div>
        <?php endif; ?>

        <form method="post" autocomplete="off">
          <input type="hidden" name="next" value="<?= htmlspecialchars($_GET['next'] ?? '/index.php') ?>">
          <div class="input-group mb-3">
            <input type="text" name="username" class="form-control" placeholder="Username" required>
            <div class="input-group-append"><div class="input-group-text"><span class="fas fa-user"></span></div></div>
          </div>

          <div class="input-group mb-3">
            <input type="password" name="password" class="form-control" placeholder="Password" required>
            <div class="input-group-append"><div class="input-group-text"><span class="fas fa-lock"></span></div></div>
          </div>

          <button class="btn btn-primary btn-block">เข้าสู่ระบบ</button>
        </form>
      </div>
    </div>
  </div>

  <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
  <script src="https://cdn.jsdelivr.net/npm/bootstrap@4.6.2/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
