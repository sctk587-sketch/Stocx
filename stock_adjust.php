<?php

require_once __DIR__ . '/auth.php';  require_login();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/layout.php';

/* ---------- Current user & role (เพิ่มใหม่) ---------- */
$cu = function_exists('current_user') ? current_user() : null;
$current_user_name = trim((string)($cu['display_name'] ?? $cu['username'] ?? ''));
$role = strtolower(trim((string)($cu['role'] ?? '')));
$is_admin = ($role === 'admin'); // ปรับชื่อ role ถ้าระบบใช้คำอื่น เช่น 'administrator'

if (!function_exists('ensure_core_products_with_colors')) {
  function ensure_core_products_with_colors(PDO $db): void {
    try {
      // colors
      $db->exec("
        CREATE TABLE IF NOT EXISTS colors (
          code  VARCHAR(50) PRIMARY KEY,
          label VARCHAR(100) NOT NULL,
          sort  INT NOT NULL DEFAULT 0,
          hex   CHAR(7) DEFAULT '#6b7280'
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
      ");

      // product_colors
      $db->exec("
        CREATE TABLE IF NOT EXISTS product_colors (
          id INT AUTO_INCREMENT PRIMARY KEY,
          product_id INT NOT NULL,
          color VARCHAR(50) NOT NULL,
          qty INT NOT NULL DEFAULT 0,
          UNIQUE KEY uq_prod_color (product_id, color),
          INDEX idx_pc_product (product_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
      ");

      // transactions
      $db->exec("
        CREATE TABLE IF NOT EXISTS transactions (
          id BIGINT AUTO_INCREMENT PRIMARY KEY,
          product_id INT NOT NULL,
          type ENUM('IN','OUT') NOT NULL,
          quantity INT NOT NULL,
          note TEXT NULL,
          color VARCHAR(50) NOT NULL,
          requested_by VARCHAR(255) NULL,
          filled_by VARCHAR(255) NULL,
          created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
          INDEX idx_tx_created (created_at),
          INDEX idx_tx_product (product_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
      ");

      // เติมสี default 
      $stmt = $db->prepare("INSERT IGNORE INTO colors(code,label,sort,hex) VALUES(?,?,?,?)");
      $stmt->execute(['default','ไม่ระบุสี',999,'#6b7280']);
    } catch (Throwable $e) {
      error_log('ensure_core_products_with_colors error: '.$e->getMessage());
    }
  }
}
ensure_core_products_with_colors($db);

/* ---------- Reference: Products ---------- */
$products = $db->query("
  SELECT id, code, name, unit, min_qty
  FROM products
  ORDER BY name ASC
")->fetchAll();

/* ---------- Reference: Recorders (users) ---------- */
$recorders = $db->query("
  SELECT id, COALESCE(NULLIF(display_name,''), username) AS label, role
  FROM users
  ORDER BY label ASC
")->fetchAll(PDO::FETCH_ASSOC);

/* ---------- Reference: Colors (dynamic from DB) ---------- */
$color_options = $db->query("
  SELECT code, label
  FROM colors
  ORDER BY sort ASC, label ASC
")->fetchAll(PDO::FETCH_KEY_PAIR);

$color_options = array_filter(
  $color_options,
  fn($label, $code) => trim((string)$code) !== '',
  ARRAY_FILTER_USE_BOTH
);

if (!isset($color_options['default'])) {
  $color_options = ['default' => 'ไม่ระบุสี'] + $color_options;
} else {
  $labelDefault = $color_options['default'];
  unset($color_options['default']);
  $color_options = ['default' => $labelDefault] + $color_options;
}

$color_labels = $color_options;

$flash = ['type'=>null,'msg'=>''];

/* helper: เช็คว่าตารางมีคอลัมน์หรือไม่ */
if (!function_exists('column_exists')) {
  function column_exists(PDO $db, string $table, string $col): bool {
    $q = $db->prepare("SHOW COLUMNS FROM `$table` LIKE ?");
    $q->execute([$col]);
    return (bool)$q->fetch();
  }
}

/* ---------- Submit ---------- */
if ($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['action']??'')==='adjust_multi') {
  $items = $_POST['items'] ?? [];
  if (!is_array($items)) $items = [];

  // ผู้เบิก (เลือกจาก select ก่อน ค่อย fallback ช่องพิมพ์) — ใช้เฉพาะ OUT
  $requested_by_sel = trim((string)($_POST['requested_by_select'] ?? ''));
  $requested_by_inp = trim((string)($_POST['requested_by'] ?? ''));
  $requested_by     = $requested_by_sel !== '' ? $requested_by_sel : $requested_by_inp;

  // ผู้กรอก (เลือกจาก select ก่อน ค่อย fallback ช่องพิมพ์)
  $filled_by_sel  = trim((string)($_POST['filled_by_select'] ?? ''));
  $filled_by_inp  = trim((string)($_POST['filled_by'] ?? ''));
  $filled_by      = $filled_by_sel !== '' ? $filled_by_sel : $filled_by_inp;

  // 🚧 บังคับตามสิทธิ์: ถ้าไม่ใช่แอดมิน ให้ใช้ชื่อผู้ใช้ตนเองเสมอ
  if (!$is_admin) {
    $filled_by = $current_user_name;
  }

  $clean = [];
  $hasOUT = false;

  foreach ($items as $row) {
    $pid  = (int)($row['product_id'] ?? 0);
    $typ  = strtoupper(trim((string)($row['type'] ?? 'IN'))); // มากับ hidden จาก JS
    $clr  = trim((string)($row['color'] ?? ''));
    $qty  = (int)($row['quantity'] ?? 0);
    $note = trim((string)($row['note'] ?? ''));

    // บังคับสีว่างให้เป็น 'default'
    if ($clr === '') $clr = 'default';

    if (!$pid && !$qty) continue;
    if (!$pid)                        { $flash=['type'=>'danger','msg'=>'กรุณาเลือกสินค้าให้ครบทุกแถว']; break; }
    if (!isset($color_options[$clr])) { $flash=['type'=>'danger','msg'=>'สีสินค้าไม่ถูกต้องในบางแถว']; break; }
    if ($qty<=0)                      { $flash=['type'=>'danger','msg'=>'จำนวนต้องมากกว่า 0 ในทุกแถว']; break; }
    if ($typ!=='IN' && $typ!=='OUT')  { $flash=['type'=>'danger','msg'=>'ประเภทต้องเป็น IN หรือ OUT']; break; }

    if ($typ==='OUT') $hasOUT = true;
    $clean[] = ['product_id'=>$pid,'type'=>$typ,'color'=>$clr,'quantity'=>$qty,'note'=>$note];
  }

  if (!$flash['type']) {
    if ($hasOUT) {
      if ($requested_by==='')  { $flash=['type'=>'danger','msg'=>'กรุณาระบุผู้เบิก (สำหรับรายการ OUT)']; }
      elseif ($filled_by==='') { $flash=['type'=>'danger','msg'=>'กรุณาเลือก/ระบุผู้กรอก (สำหรับรายการ OUT)']; }
    } else {
      if ($filled_by==='') $filled_by = $current_user_name;
    }
  }

  if (!$flash['type']) {
    try {
      if (empty($clean)) throw new Exception('ยังไม่มีรายการที่จะบันทึก');

      $db->beginTransaction();
      $touched = [];

      $has_pc_min = column_exists($db, 'product_colors', 'min_qty');

      foreach ($clean as $r) {
        $pid=$r['product_id']; $typ=$r['type']; $clr=$r['color']; $qty=$r['quantity'];
        $note = $r['note']!=='' ? $r['note'] : null;

        // guard อีกชั้น
        if ($clr === '' || $clr === null) $clr = 'default';

        // lock แถวสีไว้คำนวณ
        $st = $db->prepare("SELECT id, qty".($has_pc_min?", min_qty":"")." FROM product_colors WHERE product_id=? AND color=? FOR UPDATE");
        $st->execute([$pid,$clr]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        $cur = $row ? (int)$row['qty'] : 0;

        $new = ($typ==='IN') ? $cur+$qty : $cur-$qty;
        if ($new < 0) throw new Exception("สต๊อกสี {$clr} ไม่พอ (เหลือ {$cur})");

        if ($row) {
          $db->prepare("UPDATE product_colors SET qty=? WHERE id=?")->execute([$new,(int)$row['id']]);
        } else {
          if ($typ==='OUT') throw new Exception("ยังไม่มีสต๊อกสี {$clr} ของสินค้านี้");
          $db->prepare("INSERT INTO product_colors(product_id,color,qty) VALUES(?,?,?)")->execute([$pid,$clr,$new]);
        }

        // ★ ลบแถวสีเมื่อจำนวนเป็น 0 และไม่มี min ต่อสี (หรือ min=0) — เพื่อไม่ให้สีที่ไม่มีสต๊อกโผล่บนแดชบอร์ด
        if ($new === 0) {
          if (!$has_pc_min) {
            $db->prepare("DELETE FROM product_colors WHERE product_id=? AND color=?")->execute([$pid,$clr]);
          } else {
            $minv = (int)($row['min_qty'] ?? 0);
            if ($minv === 0) {
              $db->prepare("DELETE FROM product_colors WHERE product_id=? AND color=?")->execute([$pid,$clr]);
            }
          }
        }

        // log transaction
        $db->prepare("
          INSERT INTO transactions(product_id,type,quantity,note,color,requested_by,filled_by,created_at)
          VALUES (?,?,?,?,?,?,?,NOW())
        ")->execute([
          $pid,$typ,$qty,$note,$clr,
          $typ==='OUT' ? $requested_by : null,
          $filled_by!=='' ? $filled_by : null
        ]);

        $touched[$pid]=true;
      }

      // อัปเดตรวม qty -> products
      if (!function_exists('recalc_product_qty')) {
        function recalc_product_qty(PDO $db, int $product_id): void {
          $st = $db->prepare("SELECT IFNULL(SUM(qty),0) s FROM product_colors WHERE product_id=?");
          $st->execute([$product_id]);
          $sum = (int)$st->fetchColumn();
          $db->prepare("UPDATE products SET qty=? WHERE id=?")->execute([$sum, $product_id]);
        }
      }
      foreach (array_keys($touched) as $pid) recalc_product_qty($db,(int)$pid);

      $db->commit();
      $flash=['type'=>'success','msg'=>'บันทึกเรียบร้อย'];
    } catch(Throwable $e) {
      if ($db->inTransaction()) $db->rollBack();
      $flash=['type'=>'danger','msg'=>'ผิดพลาด: '.$e->getMessage()];
    }
  }
}

/* ---------- recent (รวม IN/OUT, ใต้ฟอร์ม) ---------- */
$recent = $db->query("
  SELECT t.*, p.name AS product_name, p.code AS product_code, p.unit
  FROM transactions t
  JOIN products p ON p.id=t.product_id
  ORDER BY t.id DESC
  LIMIT 50
")->fetchAll(PDO::FETCH_ASSOC);

head('ปรับสต๊อก (สลับโหมด IN/OUT)');
?>
<section class="content-header">
  <div class="container-fluid">
    <div class="row mb-2">
      <div class="col-sm-6"><h1>ปรับสต๊อก</h1></div>
      <div class="col-sm-6">
        <ol class="breadcrumb float-sm-right">
          <li class="breadcrumb-item"><a href="index.php">Dashboard</a></li>
          <li class="breadcrumb-item active">ปรับสต๊อก</li>
        </ol>
      </div>
    </div>
  </div>
</section>

<section class="content">
  <div class="container-fluid">

    <?php if ($flash['type']): ?>
      <div class="alert alert-<?= htmlspecialchars($flash['type']) ?> elevate-on-hover">
        <?= htmlspecialchars($flash['msg']) ?>
      </div>
    <?php endif; ?>

    <!-- ฟอร์ม: เต็มความกว้าง -->
    <div class="row">
      <div class="col-12">
        <div class="card elevate-on-hover">
          <div class="card-header d-flex justify-content-between align-items-center">
            <h3 class="card-title mb-0">
              <i class="fa fa-right-left mr-1"></i> บันทึกหลายรายการ
            </h3>

            <div class="d-flex align-items-center">
              <div class="btn-group mr-2" role="group" aria-label="โหมด">
                <button type="button" class="btn btn-primary btn-sm" id="btnModeIn">
                  <i class="fa fa-plus mr-1"></i> เพิ่มสต๊อก
                </button>
                <button type="button" class="btn btn-outline-danger btn-sm" id="btnModeOut">
                  <i class="fa fa-minus mr-1"></i> เบิกวัสดุ
                </button>
              </div>
              <button type="button" class="btn btn-soft btn-sm mr-1" id="btnAddRow">
                <i class="fa fa-plus mr-1"></i> เพิ่มหลายรายการ
              </button>
              <button type="button" class="btn btn-soft btn-sm" id="btnClearRows">
                <i class="fa fa-eraser mr-1"></i> ล้างทั้งหมด
              </button>
            </div>
          </div>

          <form method="post" id="multiForm">
            <input type="hidden" name="action" value="adjust_multi">
            <input type="hidden" name="bulk_mode" id="bulk_mode" value="IN">

            <div class="table-responsive">
              <table class="table table-sm table-hover mb-0">
                <thead>
                  <tr>
                    <th style="width:40%">สินค้า</th>
                    <th style="width:18%">สี</th>
                    <th style="width:14%">จำนวน</th>
                    <th>หมายเหตุ</th>
                    <th style="width:46px"></th>
                  </tr>
                </thead>
                <tbody id="rowsBody"></tbody>
              </table>
            </div>

            <!-- ผู้กรอก: แสดงตลอด (IN/OUT) -->
            <div id="recorderBlock" class="p-3">
              <div class="row">
                <div class="form-group col-md-12">
                  <label>ผู้กรอก/ผู้บันทึก <?= !empty($recorders) ? '*' : '' ?></label>

                  <?php if ($is_admin): ?>
                    <!-- แอดมิน: เลือกได้จากดรอปดาวน์ (ใครก็ได้) -->
                    <?php if (!empty($recorders)): ?>
                      <select name="filled_by_select" id="filled_by_select" class="form-control">
                        <option value="">— เลือกจากผู้ใช้ —</option>
                        <?php foreach ($recorders as $u): ?>
                          <?php $lbl = $u['label']; ?>
                          <option value="<?= htmlspecialchars($lbl) ?>">
                            <?= htmlspecialchars($lbl) ?><?= $u['role'] ? ' ('.htmlspecialchars($u['role']).')' : '' ?>
                          </option>
                        <?php endforeach; ?>
                      </select>
                    <?php else: ?>
                      <input type="text" name="filled_by" id="filled_by" class="form-control" placeholder="เช่น เจ้าหน้าที่คลัง">
                    <?php endif; ?>

                    <small class="form-text text-muted">
                      สำหรับผู้ดูแลระบบ สามารถเลือกชื่อผู้กรอกแทนบุคคลอื่นได้
                    </small>

                  <?php else: ?>
                    <!-- ผู้ใช้ทั่วไป: ชื่อตนเองเท่านั้น (readonly + hidden ส่งค่า) -->
                    <input type="text" class="form-control" value="<?= htmlspecialchars($current_user_name ?: 'ผู้ใช้ปัจจุบัน') ?>" readonly>
                    <input type="hidden" name="filled_by" value="<?= htmlspecialchars($current_user_name) ?>">
                    <small class="form-text text-muted">
                      บัญชีผู้ใช้ทั่วไปจะใช้ชื่อของตนเองเป็นผู้บันทึกโดยอัตโนมัติ
                    </small>
                  <?php endif; ?>
                </div>
              </div>
            </div>

            <!-- ผู้เบิก: แสดงเฉพาะ OUT -->
            <div id="requesterBlock" class="p-3" style="display:none;">
              <div class="row">
                <div class="form-group col-md-12">
                  <label>ผู้เบิก (OUT) *</label>
                  <?php if (!empty($recorders)): ?>
                    <input type="text" name="requested_by" id="requested_by" class="form-control mt-2" placeholder="หรือพิมพ์ชื่อผู้เบิกเอง">
                  <?php else: ?>
                    <input type="text" name="requested_by" id="requested_by" class="form-control" placeholder="ระบุชื่อผู้เบิก">
                  <?php endif; ?>
                </div>
              </div>
            </div>

            <div class="text-right p-3">
              <button class="btn btn-primary" id="submitAll">
                <i class="fa fa-save mr-1"></i> บันทึกข้อมูล
              </button>
            </div>
          </form>
        </div>
      </div>
    </div>

    <!-- ประวัติล่าสุด (รวม IN/OUT) ใต้ฟอร์ม -->
    <div class="row">
      <div class="col-12">
        <div class="card elevate-on-hover">
          <div class="card-header d-flex justify-content-between align-items-center">
            <h3 class="card-title mb-0">
              <i class="fa fa-clock-rotate-left mr-1"></i> ประวัติปรับสต๊อกล่าสุด (IN/OUT)
            </h3>
            <a class="btn btn-soft btn-sm" href="transactions.php">
              <i class="fa fa-list mr-1"></i> ดูทั้งหมด
            </a>
          </div>
          <div class="card-body p-0">
            <div class="table-responsive">
              <table class="table table-hover mb-0">
                <thead>
                  <tr>
                    <th style="width:110px">เวลา</th>
                    <th>รายการ</th>
                    <th style="width:90px">จำนวน</th>
                    <th style="width:80px">ประเภท</th>
                    <th>ผู้เกี่ยวข้อง</th>
                  </tr>
                </thead>
                <tbody>
                <?php if ($recent): foreach ($recent as $r): ?>
                  <?php
                    $color_label = $color_labels[$r['color']] ?? $r['color'];
                    $isOut = (strtoupper($r['type']) === 'OUT');
                    $sign  = $isOut ? '-' : '+';
                    $badge = $isOut ? '<span class="badge badge-danger">OUT</span>'
                                    : '<span class="badge badge-success">IN</span>';
                    $relTxt = $isOut
                      ? 'ผู้เบิก: '.htmlspecialchars($r['requested_by'] ?? '-') . ' • ผู้กรอก: ' . htmlspecialchars($r['filled_by'] ?? '-')
                      : 'ผู้กรอก: ' . htmlspecialchars($r['filled_by'] ?? '-');
                  ?>
                  <tr>
                    <td><?= htmlspecialchars(date('d/m H:i', strtotime($r['created_at']))) ?></td>
                    <td>
                      <div class="font-weight-bold">[<?= htmlspecialchars($r['product_code'] ?? '') ?>] <?= htmlspecialchars($r['product_name']) ?></div>
                      <small class="text-muted">สี: <?= htmlspecialchars($color_label) ?><?= $r['note'] ? ' • หมายเหตุ: '.htmlspecialchars($r['note']) : '' ?></small>
                    </td>
                    <td class="font-weight-bold"><?= $sign.number_format($r['quantity']) ?> <small class="text-muted"><?= htmlspecialchars($r['unit']) ?></small></td>
                    <td><?= $badge ?></td>
                    <td><small class="text-muted"><?= $relTxt ?></small></td>
                  </tr>
                <?php endforeach; else: ?>
                  <tr><td colspan="5" class="text-center text-muted py-4">ยังไม่มีประวัติการปรับสต๊อก</td></tr>
                <?php endif; ?>
                </tbody>
              </table>
            </div>
          </div>
        </div>
      </div>
    </div>

  </div>
</section>

<script>
/* ---------- options html ---------- */
const productOptionsHTML = `<?php
  $opt = '<option value="">— เลือกสินค้า —</option>';
  foreach ($products as $p) {
    $t = '['.htmlspecialchars($p['code']??'').'] '.htmlspecialchars($p['name']);
    $opt .= '<option value="'.(int)$p['id'].'">'.$t.'</option>';
  }
  echo $opt;
?>`;

// ✨ ไม่มี option ค่าว่าง และเลือก default ให้ทันที
const colorOptionsHTML = `<?php
  $opt = '';
  foreach ($color_options as $k => $v) {
    $sel = ($k === 'default') ? ' selected' : '';
    $opt .= '<option value="' . htmlspecialchars($k, ENT_QUOTES) . '"' . $sel . '>'
          . htmlspecialchars($v, ENT_QUOTES)
          . '</option>';
  }
  echo $opt;
?>`;

/* ---------- DOM ---------- */
const tbody   = document.getElementById('rowsBody');
const btnAdd  = document.getElementById('btnAddRow');
const btnClr  = document.getElementById('btnClearRows');
const btnIn   = document.getElementById('btnModeIn');
const btnOut  = document.getElementById('btnModeOut');
const bulkInp = document.getElementById('bulk_mode');
const submitAll = document.getElementById('submitAll');

// บล็อกผู้เบิก (OUT เท่านั้น)
const requesterBlk = document.getElementById('requesterBlock');

let idx = 0;
let currentMode = 'IN';

/* แถวฟอร์ม */
function rowHTML(i){
  return `
  <tr data-idx="${i}">
    <td>
      <select name="items[${i}][product_id]" class="form-control" required>
        ${productOptionsHTML}
      </select>
    </td>
    <td>
      <select name="items[${i}][color]" class="form-control" required>
        ${colorOptionsHTML}
      </select>
    </td>
    <td>
      <input type="number" min="1" name="items[${i}][quantity]" class="form-control" required>
      <input type="hidden" name="items[${i}][type]" class="typeHidden" value="${currentMode}">
    </td>
    <td><input type="text" name="items[${i}][note]" class="form-control" placeholder="หมายเหตุ (ถ้ามี)"></td>
    <td class="text-right"><button type="button" class="btn btn-soft btn-sm" onclick="removeRow(${i})"><i class="fa fa-trash"></i></button></td>
  </tr>`;
}

function addRow(){
  tbody.insertAdjacentHTML('beforeend', rowHTML(idx));
  const sel = tbody.querySelector(`tr[data-idx="${idx}"] select[name="items[${idx}][color]"]`);
  if (sel) sel.value = 'default';
  idx++;
  syncOutBlock();
}
function removeRow(i){
  const tr = tbody.querySelector(`tr[data-idx="${i}"]`);
  if(tr) tr.remove();
  syncOutBlock();
}
function clearRows(){
  tbody.innerHTML=''; idx=0; addRow();
}

/* ตั้งโหมด = กำหนด type ทุกแถว + ปุ่ม + บล็อกผู้เบิก */
function setMode(mode){
  currentMode = mode;
  bulkInp.value = mode;

  btnIn.classList.toggle('btn-primary', mode==='IN');
  btnIn.classList.toggle('btn-outline-primary', mode!=='IN');
  btnOut.classList.toggle('btn-danger', mode==='OUT');
  btnOut.classList.toggle('btn-outline-danger', mode!=='OUT');

  tbody.querySelectorAll('.typeHidden').forEach(h => { h.value = mode; });

  syncOutBlock();

  submitAll.innerHTML = (mode==='IN'
    ? '<i class="fa fa-save mr-1"></i> บันทึกข้อมูล'
    : '<i class="fa fa-save mr-1"></i> เบิกวัสดุ'
  );
}

/* แสดงบล็อกผู้เบิกเฉพาะเมื่อโหมด OUT เท่านั้น */
function syncOutBlock(){
  requesterBlk.style.display = (currentMode==='OUT') ? '' : 'none';
}

/* events */
btnAdd.addEventListener('click', addRow);
btnClr.addEventListener('click', clearRows);
btnIn.addEventListener('click', ()=> setMode('IN'));
btnOut.addEventListener('click', ()=> setMode('OUT'));

/* init */
addRow();
setMode('IN');
</script>

<?php foot(); ?>
