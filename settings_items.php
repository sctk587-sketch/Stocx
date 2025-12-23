<?php
require_once 'auth.php'; require_login(); require_admin();
require_once 'db.php'; require_once 'layout.php';

/* ===== โค้ดอัตโนมัติ: YYYYMMDD-XXX (ลำดับรีเซ็ตทุกวัน) ===== */
function generate_next_code(PDO $db): string {
  $prefix = date('Ymd'); // เช่น 20251014
  $st = $db->prepare("
    SELECT MAX(CAST(SUBSTRING_INDEX(code,'-',-1) AS UNSIGNED)) AS max_seq
    FROM products
    WHERE code LIKE CONCAT(?, '-%')
  ");
  $st->execute([$prefix]);
  $seq = ((int)($st->fetch()['max_seq'] ?? 0)) + 1;
  return sprintf('%s-%03d', $prefix, $seq);
}

if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
$csrf = $_SESSION['csrf'];

$err = $msg = '';

/* ===== POST ===== */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  if (!hash_equals($csrf, $_POST['csrf'] ?? '')) { http_response_code(400); exit('Bad CSRF'); }
  $action = $_POST['action'] ?? '';

  if ($action === 'save') {
    $id        = (int)($_POST['id'] ?? 0);
    $name      = trim($_POST['name'] ?? '');
    $unit      = trim($_POST['unit'] ?? '');
    $min_qty   = max(0, (int)($_POST['min_qty'] ?? 0));
    $restock   = max(0, (int)($_POST['restock_target'] ?? 0));

    if ($name === '' || $unit === '') {
      $err = 'กรุณากรอกชื่อและหน่วย';
    } else {
      try {
        if ($id > 0) {
          // อัปเดต: ไม่ให้แก้โค้ด
          $st = $db->prepare("
            UPDATE products
            SET name=?, unit=?, min_qty=?, restock_target=?
            WHERE id=?
          ");
          $st->execute([$name, $unit, $min_qty, $restock, $id]);
          $msg = 'บันทึกการแก้ไขแล้ว';
        } else {
          // เพิ่มใหม่: สร้างโค้ดอัตโนมัติ
          $code = generate_next_code($db);
          $st = $db->prepare("
            INSERT INTO products(code,name,unit,qty,min_qty,restock_target)
            VALUES(?,?,?,?,?,?)
          ");
          $st->execute([$code, $name, $unit, 0, $min_qty, $restock]);
          $msg = 'เพิ่มอุปกรณ์แล้ว (โค้ด: '.$code.')';
        }
      } catch (Throwable $e) {
        $err = $e->getMessage();
      }
    }
  }
  elseif ($action === 'delete') {
    $id = (int)($_POST['id'] ?? 0);
    try {
      $st = $db->prepare("SELECT qty FROM products WHERE id=?");
      $st->execute([$id]);
      $row = $st->fetch();
      if (!$row)            $err = 'ไม่พบรายการ';
      else if ((int)$row['qty'] > 0) $err = 'ไม่สามารถลบได้: ยังมีสต็อกคงเหลือ';
      else {
        $db->prepare("DELETE FROM products WHERE id=?")->execute([$id]);
        $msg = 'ลบรายการแล้ว';
      }
    } catch (Throwable $e) { $err = $e->getMessage(); }
  }
}

/* ===== Load ===== */
$rows = $db->query("
  SELECT id, code, name, unit, qty, min_qty, COALESCE(restock_target,0) restock_target, created_at
  FROM products
  ORDER BY name ASC
")->fetchAll();

head('Settings — รายการอุปกรณ์');
?>
<section class="content-header">
  <div class="container-fluid d-flex justify-content-between align-items-center">
    <h1>จัดการรายการอุปกรณ์</h1>
    <a href="users.php" class="btn btn-soft btn-sm">
      <i class="fa fa-users mr-1"></i> ไปที่ผู้ใช้
    </a>
  </div>
</section>

<section class="content">
  <div class="container-fluid">
    <?php if ($msg): ?><div class="alert alert-success"><?= htmlspecialchars($msg) ?></div><?php endif; ?>
    <?php if ($err): ?><div class="alert alert-warning"><?= htmlspecialchars($err) ?></div><?php endif; ?>

    <div class="card">
      <div class="card-header d-flex justify-content-between align-items-center">
        <h3 class="card-title"><i class="fa fa-box mr-1"></i> รายการทั้งหมด</h3>
        <button class="btn btn-primary btn-sm" data-toggle="modal" data-target="#itemModal"
          onclick="fillForm(0,'','','',0,0)">
          <i class="fa fa-plus"></i> เพิ่มอุปกรณ์
        </button>
      </div>
      <div class="card-body p-0">
        <div class="table-responsive">
          <table class="table table-striped table-hover mb-0">
            <thead class="thead-light">
              <tr>
                <th style="width:80px">#</th>
                <th>รหัส/โค้ด</th>
                <th>ชื่ออุปกรณ์</th>
                <th style="width:90px" class="text-right">คงเหลือ</th>
                <th style="width:100px">หน่วย</th>
                <th style="width:120px">เกณฑ์ต่ำ</th>
                <th style="width:120px">เป้าหมาย</th>
                <th style="width:140px"></th>
              </tr>
            </thead>
            <tbody>
              <?php if (!$rows): ?>
                <tr><td colspan="8" class="text-center p-4 text-muted">ยังไม่มีรายการ</td></tr>
              <?php endif; foreach ($rows as $r): ?>
                <tr>
                  <td><?= (int)$r['id'] ?></td>
                  <td><?= htmlspecialchars($r['code'] ?: '-') ?></td>
                  <td><?= htmlspecialchars($r['name']) ?></td>
                  <td class="text-right"><?= (int)$r['qty'] ?></td>
                  <td><?= htmlspecialchars($r['unit']) ?></td>
                  <td><?= (int)$r['min_qty'] ?></td>
                  <td><?= (int)$r['restock_target'] ?></td>
                  <td class="text-right">
                    <button class="btn btn-outline-primary btn-sm"
                      data-toggle="modal" data-target="#itemModal"
                      onclick="fillForm(
                        <?= (int)$r['id'] ?>,
                        '<?= htmlspecialchars($r['code'] ?: '-', ENT_QUOTES) ?>',
                        '<?= htmlspecialchars($r['name'], ENT_QUOTES) ?>',
                        '<?= htmlspecialchars($r['unit'], ENT_QUOTES) ?>',
                        <?= (int)$r['min_qty'] ?>,
                        <?= (int)$r['restock_target'] ?>
                      )">
                      <i class="fa fa-edit"></i>
                    </button>
                    <form method="post" class="d-inline" onsubmit="return confirm('ลบอุปกรณ์นี้? จะลบได้เมื่อคงเหลือ = 0 เท่านั้น');">
                      <input type="hidden" name="csrf" value="<?= $csrf ?>">
                      <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                      <input type="hidden" name="action" value="delete">
                      <button class="btn btn-outline-danger btn-sm"><i class="fa fa-trash"></i></button>
                    </form>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </div>
</section>

<!-- Modal: Add/Edit Item -->
<div class="modal fade" id="itemModal" tabindex="-1" role="dialog" aria-hidden="true">
  <div class="modal-dialog modal-lg">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title">อุปกรณ์</h5>
        <button type="button" class="close" data-dismiss="modal"><span>&times;</span></button>
      </div>
      <form method="post">
        <input type="hidden" name="csrf" value="<?= $csrf ?>">
        <input type="hidden" name="id" id="f-id" value="0">
        <input type="hidden" name="action" value="save">
        <div class="modal-body">
          <div class="form-row">
            <div class="form-group col-md-3">
              <label>โค้ด</label>
              <!-- แสดงอย่างเดียว ห้ามแก้/ส่งค่า -->
              <input type="text" id="f-code" class="form-control" value="(ระบบจะสร้างอัตโนมัติ)" readonly>
              <small class="form-text text-muted">รูปแบบ: YYYYMMDD-XXX</small>
            </div>
            <div class="form-group col-md-5">
              <label>ชื่ออุปกรณ์ *</label>
              <input type="text" name="name" id="f-name" class="form-control" required>
            </div>
            <div class="form-group col-md-4">
              <label>หน่วยนับ *</label>
              <input type="text" name="unit" id="f-unit" class="form-control" required>
            </div>
          </div>
          <div class="form-row">
            <div class="form-group col-md-6">
              <label>เกณฑ์แจ้งเตือนสต็อกต่ำ</label>
              <input type="number" name="min_qty" id="f-min" class="form-control" min="0" value="0">
            </div>
            <div class="form-group col-md-6">
              <label>เป้าหมายสต็อก (สั่งซื้อ)</label>
              <input type="number" name="restock_target" id="f-restock" class="form-control" min="0" value="0">
            </div>
          </div>
        </div>
        <div class="modal-footer">
          <button class="btn btn-primary"><i class="fa fa-save mr-1"></i> บันทึก</button>
          <button type="button" class="btn btn-light" data-dismiss="modal">ปิด</button>
        </div>
      </form>
    </div>
  </div>
</div>

<script>
function fillForm(id, code, name, unit, min_qty, restock_target){
  $('#f-id').val(id||0);
  // แสดงโค้ดเพื่ออ้างอิง แต่ไม่ส่งค่าไปเซิร์ฟเวอร์
  $('#f-code').val(id ? (code||'-') : '(ระบบจะสร้างอัตโนมัติ)');
  $('#f-name').val(name||'');
  $('#f-unit').val(unit||'');
  $('#f-min').val(min_qty||0);
  $('#f-restock').val(restock_target||0);
}
</script>

<?php foot(); ?>
