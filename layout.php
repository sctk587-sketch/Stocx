<?php
function head($title = 'Stock AdminLTE') {
  // active helper (ประกาศครั้งเดียว)
  $cur = basename(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
  $navActive = function(array $pages) use ($cur){
    return in_array($cur, $pages, true) ? ' active' : '';
  };
  // เปิดเมนู "การตั้งค่า" อัตโนมัติเมื่ออยู่ในหน้าตั้งค่า
  $isSettingsActive = in_array($cur, [
    'settings_items.php',
    'settings_colors.php',
  ], true);
?>
<!DOCTYPE html>
<html lang="th">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= htmlspecialchars($title) ?></title>

  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/admin-lte@3.2/dist/css/adminlte.min.css">
  <link rel="stylesheet" href="assets/custom.css">

  <style>
    body { font-family: 'Prompt', system-ui, -apple-system, 'Segoe UI', sans-serif; }
    /* จุดสีเล็กๆ (fallback) */
    .color-dot{display:inline-block;width:10px;height:10px;border-radius:50%;margin-right:6px;vertical-align:middle}
    .dot-blue{background:#007bff}.dot-orange{background:#fd7e14}.dot-green{background:#28a745}.dot-purple{background:#6f42c1}.dot-pink{background:#e83e8c}
    /* ไฮไลต์เฉพาะที่ NAVBAR เท่านั้น */
    .navbar .nav-link.active{ background:rgba(79,70,229,.12); border-radius:10px; }
  </style>
</head>
<body class="hold-transition sidebar-mini layout-fixed">
<div class="wrapper">

  <!-- NAVBAR -->
  <nav class="main-header navbar navbar-expand navbar-white navbar-light">
    <ul class="navbar-nav">
      <li class="nav-item">
        <a class="nav-link" data-widget="pushmenu" href="#"><i class="fas fa-bars"></i></a>
      </li>

      <li class="nav-item d-none d-sm-inline-block">
        <a href="index.php"
           class="nav-link<?= $navActive(['index.php']) ?>"
           aria-current="<?= $navActive(['index.php']) ? 'page' : '' ?>">Dashboard</a>
      </li>

      <li class="nav-item d-none d-sm-inline-block">
        <a href="stock_adjust.php"
           class="nav-link<?= $navActive(['stock_adjust.php']) ?>"
           aria-current="<?= $navActive(['stock_adjust.php']) ? 'page' : '' ?>">ปรับสต๊อก</a>
      </li>

      <li class="nav-item d-none d-sm-inline-block">
        <a href="transactions.php"
           class="nav-link<?= $navActive(['transactions.php','export_excel.php']) ?>"
           aria-current="<?= $navActive(['transactions.php','export_excel.php']) ? 'page' : '' ?>">ประวัติ</a>
      </li>

      <?php if (function_exists('is_admin') && is_admin()): ?>
        <!-- ตั้งค่าเป็นดรอปดาวน์ -->
        <li class="nav-item dropdown d-none d-sm-inline-block">
          <a class="nav-link dropdown-toggle<?= $navActive(['settings_items.php','settings_colors.php']) ?>"
             data-toggle="dropdown" href="#" role="button" aria-expanded="false">
            <i class="fas fa-cog mr-1"></i> ตั้งค่า
          </a>
          <div class="dropdown-menu">
            <a class="dropdown-item<?= $navActive(['settings_items.php']) ?>" href="settings_items.php">
              <i class="fa fa-box mr-1"></i> รายการอุปกรณ์
            </a>
            <a class="dropdown-item<?= $navActive(['settings_colors.php']) ?>" href="settings_colors.php">
              <i class="fa fa-palette mr-1"></i> สี (Colors)
            </a>
          </div>
        </li>

        <li class="nav-item d-none d-sm-inline-block">
          <a href="users.php"
             class="nav-link<?= $navActive(['users.php','user_form.php']) ?>"
             aria-current="<?= $navActive(['users.php','user_form.php']) ? 'page' : '' ?>">ผู้ใช้</a>
        </li>
      <?php endif; ?>
    </ul>

    <!-- ขวาบน: แสดงชื่อผู้ใช้ + บทบาท และปุ่มออกจากระบบ -->
    <ul class="navbar-nav ml-auto">
      <?php
        $cu    = function_exists('current_user') ? current_user() : null;
        $uname = trim($cu['display_name'] ?? $cu['username'] ?? '');
        $urole = trim($cu['role'] ?? '');
      ?>
      <?php if ($uname !== ''): ?>
        <li class="nav-item d-none d-md-flex align-items-center mr-2">
          <span class="nav-link p-0">
            <i class="fa fa-user-circle mr-1"></i>
            <?= htmlspecialchars($uname) ?>
            <?php if ($urole !== ''): ?>
              <span class="badge badge-light text-muted ml-1"><?= htmlspecialchars($urole) ?></span>
            <?php endif; ?>
          </span>
        </li>
      <?php endif; ?>

      <li class="nav-item">
        <a class="btn btn-outline-secondary btn-sm" href="logout.php">
          <i class="fa fa-right-from-bracket mr-1"></i> ออกจากระบบ
        </a>
      </li>
    </ul>
  </nav>

  <!-- SIDEBAR -->
  <aside class="main-sidebar sidebar-dark-primary elevation-4">
    <a href="index.php" class="brand-link">
      <i class="fa-solid fa-box-open ml-2 mr-2"></i>
      <span class="brand-text">Stock</span>
    </a>

    <div class="sidebar">
      <nav class="mt-2">
        <ul class="nav nav-pills nav-sidebar flex-column" data-widget="treeview" role="menu">

          <li class="nav-item">
            <a href="index.php" class="nav-link<?= $navActive(['index.php']) ?>">
              <i class="nav-icon fas fa-gauge"></i><p>Dashboard</p>
            </a>
          </li>

          <li class="nav-item">
            <a href="stock_adjust.php" class="nav-link<?= $navActive(['stock_adjust.php']) ?>">
              <i class="nav-icon fas fa-right-left"></i><p>ปรับสต๊อก (IN/OUT)</p>
            </a>
          </li>

          <li class="nav-item">
            <a href="transactions.php" class="nav-link<?= $navActive(['transactions.php','export_excel.php']) ?>">
              <i class="nav-icon fas fa-list"></i><p>ประวัติการเคลื่อนไหว</p>
            </a>
          </li>

          <?php if (function_exists('is_admin') && is_admin()): ?>
            <li class="nav-item">
              <a href="users.php" class="nav-link<?= $navActive(['users.php','user_form.php']) ?>">
                <i class="nav-icon fas fa-users-cog"></i><p>ผู้ใช้ (แอดมิน)</p>
              </a>
            </li>

            <!-- เมนูตั้งค่าเป็น treeview -->
            <li class="nav-item has-treeview<?= $isSettingsActive ? ' menu-open' : '' ?>">
              <a href="#" class="nav-link<?= $isSettingsActive ? ' active' : '' ?>">
                <i class="nav-icon fas fa-cog"></i>
                <p>การตั้งค่า<i class="right fas fa-angle-left"></i></p>
              </a>
              <ul class="nav nav-treeview">
                <li class="nav-item">
                  <a href="settings_items.php" class="nav-link<?= $navActive(['settings_items.php']) ?>">
                    <i class="fa-solid fa-user-plus"></i><p> จัดการรายการอุปกรณ์</p>
                  </a>
                </li>
                <li class="nav-item">
                  <a href="settings_colors.php" class="nav-link<?= $navActive(['settings_colors.php']) ?>">
                    <i class="fa-solid fa-palette"></i><p> จัดการรายการสี</p>
                  </a>
                </li>
              </ul>
            </li>
          <?php endif; ?>

        </ul>
      </nav>
    </div>
  </aside>

  <!-- เนื้อหา -->
  <div class="content-wrapper">

    <!-- Quick Request Modal -->
    <div class="modal fade" id="quickReqModal" tabindex="-1" aria-hidden="true">
      <div class="modal-dialog modal-sm">
        <form class="modal-content" method="post" action="quick_request.php">
          <div class="modal-header py-2">
            <h5 class="modal-title">กดเบิกด่วน</h5>
            <button type="button" class="close" data-dismiss="modal" aria-label="Close">
              <span aria-hidden="true">&times;</span>
            </button>
          </div>
          <div class="modal-body">
            <div class="form-group mb-2">
              <label class="mb-0">สินค้า</label>
              <select class="form-control form-control-sm" name="product_code" required>
                <option value="หนีบ">ตัวหนีบ</option>
                <option value="สาย">สายคล้องบัตร</option>
              </select>
            </div>
            <div class="form-group mb-2">
              <label class="mb-0">สี</label>
              <!-- ถ้าต้องการ dynamic จากตาราง colors ให้ย้ายไป generate จากหน้าแบบฟอร์มที่เชื่อม DB -->
              <select class="form-control form-control-sm" name="color" required>
                <option value="blue">น้ำเงิน</option>
                <option value="orange">ส้ม</option>
                <option value="green">เขียว</option>
                <option value="purple">ม่วง</option>
                <option value="pink">ชมพู</option>
              </select>
            </div>
            <div class="form-group mb-2">
              <label class="mb-0">จำนวน</label>
              <select class="form-control form-control-sm" name="quantity" required>
                <?php foreach ([1,2,3,4,5,6,7,8,9,10,15,20,25,50] as $q): ?>
                  <option value="<?= $q ?>"><?= $q ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="form-group mb-2">
              <label class="mb-0">ชื่อผู้เบิก</label>
              <?php $cu = function_exists('current_user') ? current_user() : null; ?>
              <input type="text" name="user" class="form-control form-control-sm"
                     value="<?= htmlspecialchars(($cu['display_name'] ?? $cu['username'] ?? '')) ?>"
                     placeholder="เช่น สมชาย แผนกบุคคล" required>
            </div>
            <div class="form-group mb-0">
              <label class="mb-0">วันที่-เวลา เบิก</label>
              <input type="datetime-local" name="dt" class="form-control form-control-sm" value="<?= date('Y-m-d\TH:i') ?>" required>
            </div>
          </div>
          <div class="modal-footer py-2">
            <button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">ยกเลิก</button>
            <button class="btn btn-primary btn-sm"><i class="fa fa-minus"></i> บันทึกเบิก</button>
          </div>
        </form>
      </div>
    </div>
<?php } // end head ?>

<?php
function foot() { ?>
  </div> <!-- /.content-wrapper -->

  <footer class="main-footer text-sm">
    <div class="float-right d-none d-sm-inline"></div>
    <strong>&copy; <?= date('Y') ?> Stock System.</strong> All rights reserved.
  </footer>
</div> <!-- /.wrapper -->

<script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@4.6.2/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/admin-lte@3.2/dist/js/adminlte.min.js"></script>
</body>
</html>
<?php } ?>
