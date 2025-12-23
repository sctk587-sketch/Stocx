<?php
require_once __DIR__ . '/auth.php';  require_login();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/layout.php';

/* ----------------------------------------------------------------------------
   ฟังก์ชันสำรอง: สร้างตารางหลักที่จำเป็น และเติมสีตั้งต้น (กัน undefined)
-----------------------------------------------------------------------------*/
if (!function_exists('ensure_core_products_with_colors')) {
  function ensure_core_products_with_colors(PDO $db): void {
    try {
      // colors
      $db->exec("
        CREATE TABLE IF NOT EXISTS colors (
          code VARCHAR(50) PRIMARY KEY,
          label VARCHAR(100) NOT NULL,
          sort INT NOT NULL DEFAULT 0,
          hex CHAR(7) DEFAULT '#999999'
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
      ");

      // transactions (ถ้าโครงสร้างคุณมีอยู่แล้วจะไม่กระทบ)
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
    } catch (Throwable $e) {
      error_log('ensure_core_products_with_colors error: '.$e->getMessage());
    }
  }
}
ensure_core_products_with_colors($db);

/* ---------- helper: แปลง datetime-local -> 'YYYY-MM-DD HH:MM:SS' ---------- */
function normalize_dt(?string $s): string {
  $s = trim((string)$s);
  if ($s === '') return '';
  // ตัด milliseconds ถ้ามี
  $s = preg_replace('/\.\d+$/', '', $s);
  // แปลง T เป็น เว้นวรรค
  $s = str_replace('T', ' ', $s);
  // เติมวินาทีถ้าไม่มี
  if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $s)) {
    $s .= ':00';
  }
  // ถ้าส่งมาแค่วันที่ <input type="date"> ก็รองรับ
  if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) {
    $s .= ' 00:00:00';
  }
  return $s;
}

/* ---------- รับค่าจาก GET ---------- */
$type  = strtoupper(trim($_GET['type']  ?? 'OUT'));  // IN/OUT
$start = normalize_dt($_GET['start'] ?? '');         // datetime-local
$end   = normalize_dt($_GET['end']   ?? '');         // datetime-local

/* ---------- WHERE / PARAMS ---------- */
$where = ["t.type = ?"];
$args  = [$type === 'IN' ? 'IN' : 'OUT'];  // default OUT

if ($start !== '') { $where[] = "t.created_at >= ?"; $args[] = $start; }
if ($end   !== '') { $where[] = "t.created_at <= ?"; $args[] = $end;  }

$sqlWhere = implode(' AND ', $where);

/* ---------- ดึงรายการ ---------- */
$sql = "
  SELECT t.*, p.name, COALESCE(p.code,p.id) AS code, p.unit
  FROM transactions t
  JOIN products p ON p.id = t.product_id
  WHERE $sqlWhere
  ORDER BY t.created_at DESC, t.id DESC
  LIMIT 100
";
$st = $db->prepare($sql);
$st->execute($args);
$rows = $st->fetchAll(PDO::FETCH_ASSOC);

/* ---------- mapping ป้าย ---------- */
$color_th    = ['blue'=>'น้ำเงิน','orange'=>'ส้ม','green'=>'เขียว','purple'=>'ม่วง','pink'=>'ชมพู'];
$badge_map   = ['IN'=>'success','OUT'=>'danger',''=>'secondary'];
$color_badge = ['blue'=>'primary','orange'=>'warning','green'=>'success','purple'=>'secondary','pink'=>'secondary']; // ถ้าไม่มี badge-purple/pink ให้ fallback เป็น secondary

head('ประวัติการเคลื่อนไหว');
?>
<section class="content-header">
  <div class="container-fluid d-flex justify-content-between align-items-center">
    <h1>ประวัติการเคลื่อนไหว</h1>
    <div class="btn-group">
      <a href="export_excel.php?type=OUT&amp;start=<?=urlencode($start)?>&amp;end=<?=urlencode($end)?>" class="btn btn-success btn-sm">
        <i class="fa fa-file-excel"></i> Export OUT
      </a>
      <a href="export_excel.php?type=IN&amp;start=<?=urlencode($start)?>&amp;end=<?=urlencode($end)?>" class="btn btn-outline-success btn-sm">
        <i class="fa fa-file-excel"></i> Export IN
      </a>
    </div>
  </div>
</section>

<section class="content">
  <div class="container-fluid">

    <div class="card">
      <div class="card-body">
        <form class="form-inline" method="get">
          <label class="mr-2">ประเภท</label>
          <select name="type" class="form-control form-control-sm mr-3">
            <option value="OUT" <?=$type==='OUT'?'selected':''?>>OUT</option>
            <option value="IN"  <?=$type==='IN'?'selected':''?>>IN</option>
          </select>

          <label class="mr-2">เริ่ม</label>
          <input type="datetime-local" name="start" class="form-control form-control-sm mr-3"
                 value="<?= htmlspecialchars($_GET['start'] ?? '') ?>">

          <label class="mr-2">ถึง</label>
          <input type="datetime-local" name="end" class="form-control form-control-sm mr-3"
                 value="<?= htmlspecialchars($_GET['end'] ?? '') ?>">

          <button class="btn btn-primary btn-sm">
            <i class="fa fa-search mr-1"></i> ค้นหา
          </button>
        </form>
      </div>
    </div>

    <div class="card">
      <div class="card-body p-0">
        <div class="table-responsive">
          <table class="table table-striped table-hover mb-0">
            <thead class="thead-light">
              <tr>
                <th style="width:70px">#</th>
                <th style="width:90px">ประเภท</th>
                <th>สินค้า</th>
                <th style="width:120px">สี</th>
                <th style="width:110px" class="text-right">จำนวน</th>
                <th style="width:160px">ผู้เบิก</th>
                <th style="width:160px">ผู้กรอก</th>
                <th style="width:220px">หมายเหตุ</th>
                <th style="width:170px">วันที่</th>
              </tr>
            </thead>
            <tbody>
            <?php if(!$rows): ?>
              <tr><td colspan="9" class="text-center p-4 text-muted">ไม่พบข้อมูล</td></tr>
            <?php else: foreach($rows as $r):
              $cb = $color_badge[$r['color'] ?? ''] ?? 'secondary';
              $ct = $color_th[$r['color'] ?? ''] ?? '-';
            ?>
              <tr>
                <td><?= (int)$r['id'] ?></td>
                <td><span class="badge badge-<?= $badge_map[$r['type']] ?? 'secondary' ?>"><?= htmlspecialchars($r['type']) ?></span></td>
                <td>[<?= htmlspecialchars($r['code']) ?>] <?= htmlspecialchars($r['name']) ?></td>
                <td><span class="badge badge-<?= $cb ?>"><?= htmlspecialchars($ct) ?></span></td>
                <td class="text-right"><?= number_format((int)$r['quantity']) . ' ' . htmlspecialchars($r['unit']) ?></td>
                <td><?= $r['requested_by'] ? htmlspecialchars($r['requested_by']) : '<span class="text-muted">-</span>' ?></td>
                <td><?= $r['filled_by'] ? htmlspecialchars($r['filled_by'])   : '<span class="text-muted">-</span>' ?></td>
                <td><?= htmlspecialchars($r['note'] ?? '') ?></td>
                <td><?= htmlspecialchars($r['created_at']) ?></td>
              </tr>
            <?php endforeach; endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>

  </div>
</section>
<?php foot(); ?>
