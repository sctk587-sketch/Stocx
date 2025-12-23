<?php
require_once 'auth.php'; require_login(); require_admin();
require_once 'db.php'; require_once 'layout.php';

if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
$csrf = $_SESSION['csrf'];

$err = $msg = '';

/** Helpers */
function normalize_code(string $s): string {
  $s = strtolower(trim($s));
  return preg_replace('/[^a-z0-9_-]/', '', $s);
}
function normalize_hex(?string $hex): ?string {
  $hex = trim((string)$hex);
  if ($hex === '') return null;
  if (!preg_match('/^#[0-9a-fA-F]{6}$/', $hex)) return null;
  return strtoupper($hex);
}

/**
 * ยอดคงเหลือรวม (SUM(qty)) ของสีนั้นใน product_colors
 * ใช้คอลลิชันเดียวกันเพื่อเทียบเคส-อินเซนซิทีฟ
 */
function color_stock_sum(PDO $db, string $code): int {
  $st = $db->prepare('
    SELECT COALESCE(SUM(qty),0)
    FROM product_colors
    WHERE color COLLATE utf8mb4_unicode_ci = ? COLLATE utf8mb4_unicode_ci
  ');
  $st->execute([$code]);
  return (int)$st->fetchColumn();
}

if ($_SERVER['REQUEST_METHOD']==='POST') {
  if (!hash_equals($csrf, $_POST['csrf'] ?? '')) { http_response_code(400); exit('Bad CSRF'); }
  $action = $_POST['action'] ?? '';

  if ($action==='save') {
    $code  = normalize_code($_POST['code'] ?? '');
    $label = trim($_POST['label'] ?? '');
    $hex   = normalize_hex($_POST['hex'] ?? '');
    $sort  = (int)($_POST['sort'] ?? 0);
    $old   = normalize_code($_POST['old_code'] ?? '');

    if ($code==='' || $label==='') {
      $err = 'กรุณากรอก code และ label ให้ถูกต้อง';
    } else {
      try {
        if ($old==='') {
          // create
          $chk = $db->prepare('SELECT 1 FROM colors WHERE code COLLATE utf8mb4_unicode_ci = ? COLLATE utf8mb4_unicode_ci');
          $chk->execute([$code]);
          if ($chk->fetch()) throw new Exception('รหัส (code) นี้มีอยู่แล้ว');

          $st = $db->prepare('INSERT INTO colors(code,label,hex,sort) VALUES(?,?,?,?)');
          $st->execute([$code,$label,$hex,$sort]);
          $msg = 'เพิ่มสีแล้ว';
        } else {
          // update (รองรับการ rename)
          $db->beginTransaction();

          if ($old !== $code) {
            $chk = $db->prepare('SELECT 1 FROM colors WHERE code COLLATE utf8mb4_unicode_ci = ? COLLATE utf8mb4_unicode_ci');
            $chk->execute([$code]);
            if ($chk->fetch()) throw new Exception('ไม่สามารถเปลี่ยนรหัส: มีรหัสนี้อยู่แล้ว');

            // อัปเดตการอ้างอิงใน product_colors
            $upd = $db->prepare('UPDATE product_colors SET color=? WHERE color COLLATE utf8mb4_unicode_ci = ? COLLATE utf8mb4_unicode_ci');
            $upd->execute([$code,$old]);
          }

          $st = $db->prepare('UPDATE colors SET code=?, label=?, hex=?, sort=? WHERE code COLLATE utf8mb4_unicode_ci = ? COLLATE utf8mb4_unicode_ci');
          $st->execute([$code,$label,$hex,$sort,$old]);

          $db->commit();
          $msg = 'แก้ไขสีแล้ว';
        }
      } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        $err = $e->getMessage();
      }
    }
  }
  elseif ($action==='delete') {
    $code = normalize_code($_POST['code'] ?? '');
    try {
      if ($code==='')        throw new Exception('code ไม่ถูกต้อง');
      if ($code==='default') throw new Exception('ไม่อนุญาตให้ลบสี default');

      $db->beginTransaction();

      // ลบแถว product_colors ที่ไม่เหลือของแล้ว (qty <= 0) ก่อน
      $db->prepare('
        DELETE FROM product_colors
        WHERE color COLLATE utf8mb4_unicode_ci = ? COLLATE utf8mb4_unicode_ci
          AND qty <= 0
      ')->execute([$code]);

      // ตรวจยอดคงเหลือรวมอีกครั้ง
      $left = color_stock_sum($db, $code); // SUM(qty)
      if ($left > 0) {
        $db->rollBack();
        $err = 'ลบไม่ได้: ยังมีสต็อกคงเหลือของสีนี้อยู่ '.$left.' หน่วย';
      } else {
        $db->prepare('
          DELETE FROM colors
          WHERE code COLLATE utf8mb4_unicode_ci = ? COLLATE utf8mb4_unicode_ci
        ')->execute([$code]);
        $db->commit();
        $msg = 'ลบสีแล้ว';
      }
    } catch (Throwable $e) {
      if ($db->inTransaction()) $db->rollBack();
      $err = $e->getMessage();
    }
  }
}

/* โหลดสี + แสดงยอดคงเหลือรวมต่อสี (usage_qty) */
$rows = $db->query("
  SELECT 
    c.code,
    c.label,
    COALESCE(c.hex,'#999999') AS hex,
    c.sort,
    (
      SELECT COALESCE(SUM(pc.qty),0)
      FROM product_colors pc 
      WHERE pc.color COLLATE utf8mb4_unicode_ci = c.code COLLATE utf8mb4_unicode_ci
    ) AS usage_qty
  FROM colors c
  ORDER BY c.sort ASC, c.label ASC
")->fetchAll(PDO::FETCH_ASSOC);

head('Settings — Colors');
?>
<section class="content-header">
  <div class="container-fluid d-flex justify-content-between align-items-center">
    <h1>จัดการสี (Colors)</h1>
    <a href="settings_items.php" class="btn btn-soft btn-sm">
      <i class="fa fa-box mr-1"></i> รายการอุปกรณ์
    </a>
  </div>
</section>

<section class="content">
  <div class="container-fluid">
    <?php if ($msg): ?><div class="alert alert-success"><?= htmlspecialchars($msg) ?></div><?php endif; ?>
    <?php if ($err): ?><div class="alert alert-warning"><?= htmlspecialchars($err) ?></div><?php endif; ?>

    <div class="card elevate-on-hover">
      <div class="card-header d-flex justify-content-between align-items-center">
        <h3 class="card-title"><i class="fa fa-palette mr-1"></i> สีทั้งหมด</h3>
        <button class="btn btn-primary btn-sm" data-toggle="modal" data-target="#colorModal"
          onclick="fillColor('', '', '#0D6EFD', 0)">
          <i class="fa fa-plus"></i> เพิ่มสี
        </button>
      </div>
      <div class="card-body p-0">
        <div class="table-responsive">
          <table class="table table-striped table-hover mb-0">
            <thead class="thead-light">
              <tr>
                <th style="width:140px">รหัส (code)</th>
                <th>ชื่อแสดง (label)</th>
                <th style="width:140px">สี (hex)</th>
                <th style="width:100px">ตัวอย่าง</th>
                <th style="width:90px">ลำดับ</th>
                <th style="width:120px">คงเหลือรวม</th>
                <th style="width:160px"></th>
              </tr>
            </thead>
            <tbody>
              <?php if (!$rows): ?>
                <tr><td colspan="7" class="text-center p-4 text-muted">ยังไม่มีสี</td></tr>
              <?php endif; foreach ($rows as $r): ?>
                <tr>
                  <td><code><?= htmlspecialchars($r['code']) ?></code></td>
                  <td><?= htmlspecialchars($r['label']) ?></td>
                  <td><?= htmlspecialchars($r['hex']) ?></td>
                  <td><span class="color-dot" style="display:inline-block;width:16px;height:16px;border-radius:50%;background:<?= htmlspecialchars($r['hex']) ?>;"></span></td>
                  <td><?= (int)$r['sort'] ?></td>
                  <td><?= (int)$r['usage_qty'] ?></td>
                  <td class="text-right">
                    <button class="btn btn-outline-primary btn-sm"
                      data-toggle="modal" data-target="#colorModal"
                      onclick="fillColor('<?= htmlspecialchars($r['code'],ENT_QUOTES) ?>','<?= htmlspecialchars($r['label'],ENT_QUOTES) ?>','<?= htmlspecialchars($r['hex'],ENT_QUOTES) ?>',<?= (int)$r['sort'] ?>)">
                      <i class="fa fa-edit"></i>
                    </button>

                    <form method="post" class="d-inline" onsubmit="return confirm('ลบสีนี้? (ถ้ามีสต๊อกคงเหลือจะลบไม่ได้)');">
                      <input type="hidden" name="csrf" value="<?= $csrf ?>">
                      <input type="hidden" name="action" value="delete">
                      <input type="hidden" name="code" value="<?= htmlspecialchars($r['code']) ?>">
                      <button class="btn btn-outline-danger btn-sm" <?= ((int)$r['usage_qty']>0 || $r['code']==='default')?'disabled':'' ?>>
                        <i class="fa fa-trash"></i>
                      </button>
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

<!-- Modal -->
<div class="modal fade" id="colorModal" tabindex="-1" role="dialog" aria-hidden="true">
  <div class="modal-dialog">
    <div class="modal-content">
      <div class="modal-header"><h5 class="modal-title">สี</h5><button type="button" class="close" data-dismiss="modal"><span>&times;</span></button></div>
      <form method="post">
        <input type="hidden" name="csrf" value="<?= $csrf ?>">
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="old_code" id="old_code" value="">
        <div class="modal-body">
          <div class="form-group">
            <label>รหัส (code) * <small class="text-muted">(ตัวพิมพ์เล็ก, a–z 0–9 _ -)</small></label>
            <input type="text" name="code" id="code" class="form-control" required placeholder="เช่น blue, red-01" pattern="[a-z0-9_-]+">
          </div>
          <div class="form-group">
            <label>ชื่อแสดง (label) *</label>
            <input type="text" name="label" id="label" class="form-control" required>
          </div>
          <div class="form-group">
            <label>สี (HEX)</label>
            <div class="input-group">
              <input type="color" id="hexPicker" class="form-control" style="max-width:80px;padding:0;" value="#0D6EFD" oninput="syncHex(this.value)">
              <input type="text" name="hex" id="hex" class="form-control" value="#0D6EFD" placeholder="#RRGGBB" pattern="^#[0-9A-Fa-f]{6}$">
            </div>
          </div>
          <div class="form-group">
            <label>ลำดับ (sort)</label>
            <input type="number" name="sort" id="sort" class="form-control" value="0">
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
function fillColor(code,label,hex,sort){
  document.getElementById('old_code').value = (code||'').toLowerCase();
  document.getElementById('code').value     = (code||'').toLowerCase().replace(/[^a-z0-9_-]/g,'');
  document.getElementById('label').value    = label || '';
  document.getElementById('hex').value      = hex   || '#0D6EFD';
  document.getElementById('hexPicker').value= (hex||'#0D6EFD');
  document.getElementById('sort').value     = sort  || 0;
}
function syncHex(v){ document.getElementById('hex').value = (v||'').toUpperCase(); }
document.getElementById('code').addEventListener('input', function(){
  this.value = this.value.toLowerCase().replace(/[^a-z0-9_-]/g,'');
});
</script>

<?php foot(); ?>
