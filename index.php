<?php
require_once __DIR__ . '/auth.php';
require_login();

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/layout.php';

/* ----------------------------------------------------------------------------
   ensure_core_products_with_colors()
-----------------------------------------------------------------------------*/
if (!function_exists('ensure_core_products_with_colors')) {
  function ensure_core_products_with_colors(PDO $db): void {
    try {
      $db->exec("
        CREATE TABLE IF NOT EXISTS colors (
          code  VARCHAR(50) PRIMARY KEY,
          label VARCHAR(100) NOT NULL,
          sort  INT NOT NULL DEFAULT 0,
          hex   CHAR(7) DEFAULT '#999999'
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
      ");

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

      // การันตี default color
      $haveDefault = (int)$db->query("SELECT COUNT(*) FROM colors WHERE code='default'")->fetchColumn();
      if ($haveDefault === 0) {
        $db->prepare("INSERT INTO colors(code,label,sort,hex) VALUES (?,?,?,?)")
           ->execute(['default','ไม่ระบุสี',0,'#6b7280']);
      }

      // เคลียร์ข้อมูลสีว่าง
      $db->exec("UPDATE product_colors SET color='default' WHERE color IS NULL OR TRIM(color)=''");
      $db->exec("UPDATE transactions   SET color='default' WHERE color IS NULL OR TRIM(color)=''");

      // กัน NULL ใน products
      try {
        $db->exec("ALTER TABLE products
          MODIFY qty INT NOT NULL DEFAULT 0,
          MODIFY min_qty INT NOT NULL DEFAULT 0
        ");
      } catch (Throwable $e) {}
    } catch (Throwable $e) {
      error_log('ensure_core_products_with_colors error: '.$e->getMessage());
    }
  }
}
ensure_core_products_with_colors($db);

/* ---------- ตรวจว่ามีคอลัมน์ min_qty ใน product_colors หรือไม่ ---------- */
$has_pc_min = false;
try {
  $chk = $db->query("SHOW COLUMNS FROM product_colors LIKE 'min_qty'")->fetch();
  $has_pc_min = !empty($chk);
} catch (Throwable $e) {
  $has_pc_min = false;
}

/* ------------------------------ KPIs ------------------------------ */
/* วันนี้มีรายการเคลื่อนไหวกี่รายการ */
try {
  $today_tx = (int)$db->query(
    "SELECT COUNT(*) FROM transactions WHERE DATE(created_at)=CURDATE()"
  )->fetchColumn();
} catch(Throwable $e){ $today_tx = 0; }

/* ✅ KPI ใหม่: นับ “จำนวนสี” ที่ต่ำกว่าเกณฑ์ */
$k_low_colors = 0;

if ($has_pc_min) {
  // มีเกณฑ์ min ต่อสี → ใช้ตรง ๆ
  $sqlLow = "
    SELECT COUNT(*) FROM (
      SELECT product_id, color, IFNULL(SUM(qty),0) AS q, IFNULL(MIN(min_qty),0) AS m
      FROM product_colors
      GROUP BY product_id, color
      HAVING m > 0 AND q <= m
    ) x
  ";
  try { $k_low_colors = (int)$db->query($sqlLow)->fetchColumn(); }
  catch(Throwable $e){ $k_low_colors = 0; }
} else {
  // ไม่มี min ต่อสี → เฉลี่ยจาก products.min_qty ตามจำนวนสีที่มีสต๊อกจริง
  try {
    $rows = $db->query("
      SELECT pc.product_id, pc.color, IFNULL(SUM(pc.qty),0) AS q, p.min_qty
      FROM product_colors pc
      JOIN products p ON p.id = pc.product_id
      GROUP BY pc.product_id, pc.color
    ")->fetchAll(PDO::FETCH_ASSOC);

    // นับจำนวนสี (ที่ q>0) ต่อสินค้า
    $colorCount = []; // product_id => count(q>0)
    foreach ($rows as $r) {
      if ((int)$r['q'] > 0) {
        $pid = (int)$r['product_id'];
        $colorCount[$pid] = ($colorCount[$pid] ?? 0) + 1;
      }
    }

    // ประเมิน threshold ต่อสี = ceil(min_qty / countColorsWithStock)
    $k = 0;
    foreach ($rows as $r) {
      $pid = (int)$r['product_id'];
      $q   = (int)$r['q'];
      $pmin= (int)$r['min_qty'];
      $cnt = max((int)($colorCount[$pid] ?? 0), 1);
      $thr = ($pmin > 0) ? (int)ceil($pmin / $cnt) : 0;
      if ($thr > 0 && $q <= $thr) $k++;
    }
    $k_low_colors = $k;
  } catch(Throwable $e) { $k_low_colors = 0; }
}

/* --------------------------- อ้างอิงสีทั้งหมด --------------------------- */
$colors = $db->query("
  SELECT code, label, COALESCE(hex,'#999999') AS hex
  FROM colors
  ORDER BY sort ASC, label ASC
")->fetchAll(PDO::FETCH_ASSOC);
if (!$colors) $colors = [['code'=>'default','label'=>'ไม่ระบุสี','hex'=>'#6b7280']];

/* --------------------- ค้นหา/ฟิลเตอร์สินค้า --------------------- */
$where  = [];
$params = [];
if (!empty($_GET['q'])) {
  $where[] = "(code LIKE ? OR name LIKE ?)";
  $kw = '%'.$_GET['q'].'%';
  $params[] = $kw; $params[] = $kw;
}
if (!empty($_GET['stock'])) {
  if ($_GET['stock']==='low')  { $where[] = "COALESCE(qty,0) <= COALESCE(min_qty,0)"; }
  if ($_GET['stock']==='zero') { $where[] = "COALESCE(qty,0) = 0"; }
  if ($_GET['stock']==='ok')   { $where[] = "COALESCE(qty,0) > COALESCE(min_qty,0)"; }
}
$sql = "SELECT id, code, name, unit, COALESCE(qty,0) AS qty, COALESCE(min_qty,0) AS min_qty FROM products";
if ($where) $sql .= " WHERE ".implode(" AND ", $where);
$sql .= " ORDER BY name ASC, id ASC";
$st = $db->prepare($sql); $st->execute($params);
$items = $st->fetchAll(PDO::FETCH_ASSOC);

/* --------------------------- Helpers --------------------------- */
function total_pill_class(int $v): string {
  if ($v <= 0)  return 'danger';
  if ($v <= 10) return 'warn';
  return 'safe';
}

/**
 * คืนค่าแผนที่ต่อสี: [color_code => ['qty'=>int, 'min'=>int]]
 * - ถ้ามี product_colors.min_qty จะใช้เป็นเกณฑ์
 * - ถ้าไม่มี: แบ่ง products.min_qty เท่าๆ กันตามจำนวนสีของสินค้านั้น (อย่างน้อย 1)
 */
function color_qty_min_map(PDO $db, int $product_id, array $colors, bool $has_pc_min, int $prod_min): array {
  $map = [];
  foreach ($colors as $c) $map[$c['code']] = ['qty'=>0, 'min'=>0];

  if ($has_pc_min) {
    $st = $db->prepare("
      SELECT color, IFNULL(SUM(qty),0) AS q, IFNULL(MIN(min_qty),0) AS m
      FROM product_colors
      WHERE product_id=?
      GROUP BY color
    ");
  } else {
    $st = $db->prepare("
      SELECT color, IFNULL(SUM(qty),0) AS q
      FROM product_colors
      WHERE product_id=?
      GROUP BY color
    ");
  }
  $st->execute([$product_id]);
  $rows = $st->fetchAll(PDO::FETCH_ASSOC);

  $color_count = max(count($rows), 1);
  $fallback_min = $prod_min > 0 ? (int)ceil($prod_min / $color_count) : 0;

  foreach ($rows as $r) {
    $code = trim((string)$r['color']);
    if ($code==='') $code = 'default';
    if (!array_key_exists($code, $map)) $map[$code] = ['qty'=>0,'min'=>0];

    $q = (int)$r['q'];
    $m = $has_pc_min ? (int)$r['m'] : $fallback_min;

    $map[$code]['qty'] = $q;
    $map[$code]['min'] = $m;
  }

  return $map;
}

/* --- แสดงเฉพาะสีที่มีอยู่จริง (หรือมี min ต่อสี > 0) ของสินค้านั้น --- */
function color_rows_for_product(PDO $db, int $product_id, bool $has_pc_min): array {
  if ($has_pc_min) {
    $sql = "
      SELECT color, IFNULL(SUM(qty),0) AS q, IFNULL(MIN(min_qty),0) AS m
      FROM product_colors
      WHERE product_id=?
      GROUP BY color
      HAVING (q > 0) OR (m > 0)
      ORDER BY color ASC
    ";
  } else {
    $sql = "
      SELECT color, IFNULL(SUM(qty),0) AS q, 0 AS m
      FROM product_colors
      WHERE product_id=?
      GROUP BY color
      HAVING q > 0
      ORDER BY color ASC
    ";
  }
  $st = $db->prepare($sql);
  $st->execute([$product_id]);
  return $st->fetchAll(PDO::FETCH_ASSOC);
}

/* dict สีสำหรับ lookup เร็ว */
$COLOR_DICT = [];
foreach ($colors as $c) { $COLOR_DICT[$c['code']] = $c; }

/* ---------- รวบรวม “สีที่ใกล้หมด/ต่ำกว่าเกณฑ์” เพื่อแสดงเตือนด้านบน ---------- */
$low_color_alerts = []; // [[product_code,name,color_label,qty,min,hex], ...]
foreach ($items as $it) {
  $per = color_qty_min_map($db, (int)$it['id'], $colors, $has_pc_min, (int)$it['min_qty']);
  foreach ($colors as $c) {
    $code = $c['code'];
    $qty  = $per[$code]['qty'] ?? 0;
    $min  = $per[$code]['min'] ?? 0;
    if ($min > 0 && $qty <= $min) {
      $low_color_alerts[] = [
        'pcode' => $it['code'],
        'pname' => $it['name'],
        'clabel'=> $c['label'],
        'qty'   => $qty,
        'min'   => $min,
        'hex'   => $c['hex'],
      ];
    }
  }
}

head('Dashboard - Stock');
?>
<style>
  .total-pill{display:inline-block;min-width:72px;padding:6px 12px;border-radius:999px;text-align:center;font-weight:700;background:#e9ecef;color:#212529}
  .total-pill.safe{background:#d4edda}.total-pill.warn{background:#fff3cd}.total-pill.danger{background:#f8d7da}
  .stat-row{display:flex;flex-wrap:wrap;gap:.5rem 1rem}
  .mini-qty-tile{display:flex;flex-direction:column;gap:.15rem;padding:.45rem .65rem;border-radius:12px;background:#f8fafc;border:1px solid #e9ecef;min-width:120px}
  .mini-qty-tile.low{border-color:#f8d7da;background:#fff5f5}
  .mini-qty-title.low{color:#dc3545}
  .mini-qty-number{font-weight:700;min-width:2.5rem;text-align:left}
  .mini-qty-number.low{color:#dc3545}
  /* ไอคอนเตือนแบบวงกลมเล็กสำหรับต่ำกว่าเกณฑ์ */
  .mini-qty-ico{
    display:inline-flex;align-items:center;justify-content:center;
    width:18px;height:18px;border-radius:50%;
    background:#fdecea;color:#c0392b;border:1px solid #f5c2c7;margin-top:2px;
  }
  .mini-qty-ico .fa{font-size:11px;line-height:1;}
  .color-dot{display:inline-block;width:10px;height:10px;border-radius:50%;margin-right:6px;vertical-align:middle;box-shadow:0 0 0 2px #fff}
</style>

<section class="content-header"></section>

<section class="content">
  <div class="container-fluid">
    <!-- KPI Cards -->
    <div class="row mb-3">
      <div class="col-sm-6 col-lg-3 mb-2">
        <div class="card shadow-sm <?= ($k_low_colors>0 ? 'border-danger' : '') ?>">
          <div class="card-body d-flex justify-content-between align-items-center">
            <div>
              <div class="text-muted">สีที่สต๊อกต่ำกว่าเกณฑ์</div>
              <div class="h4 mb-0"><?= number_format($k_low_colors) ?></div>
            </div>
            <i class="fa fa-triangle-exclamation fa-lg text-danger"></i>
          </div>
        </div>
      </div>
      <div class="col-sm-6 col-lg-3 mb-2">
        <div class="card shadow-sm">
          <div class="card-body d-flex justify-content-between align-items-center">
            <div>
              <div class="text-muted">รายการเคลื่อนไหววันนี้</div>
              <div class="h4 mb-0"><?= number_format($today_tx) ?></div>
            </div>
            <i class="fa fa-rotate fa-lg text-info"></i>
          </div>
        </div>
      </div>
    </div>

    <!-- ค้นหา/ฟิลเตอร์ -->
    <form class="mb-3" method="get" id="filterForm">
      <div class="row">
        <div class="col-md-6 mb-2">
          <input type="text" name="q" value="<?= htmlspecialchars($_GET['q'] ?? '') ?>" class="form-control"
                 placeholder="ค้นหา: รหัส / ชื่อสินค้า">
        </div>
        <div class="col-md-4 mb-2">
          <select name="stock" class="form-control">
            <?php $stock = $_GET['stock'] ?? ''; ?>
            <option value="">— สถานะสต๊อกทั้งหมด —</option>
            <option value="low"  <?= $stock==='low'?'selected':'' ?>>ต่ำกว่าจุดสั่งซื้อ</option>
            <option value="zero" <?= $stock==='zero'?'selected':'' ?>>หมดสต๊อก</option>
            <option value="ok"   <?= $stock==='ok'?'selected':'' ?>>เพียงพอ</option>
          </select>
        </div>
        <div class="col-md-2 mb-2 text-right">
          <button class="btn btn-primary btn-block"><i class="fa fa-search mr-1"></i> ค้นหา</button>
        </div>
      </div>
    </form>

    <!-- รายการอุปกรณ์ (แต่ละแถวแสดงสีทั้งหมด) -->
    <div class="row">
    <?php if ($items): ?>
      <?php foreach ($items as $it):
        // สำหรับการ์ดนี้ — ใช้เฉพาะสีที่มีอยู่จริง/มี min ต่อสี
        $rowsColors = color_rows_for_product($db, (int)$it['id'], $has_pc_min);

        // รวมจำนวนทั้งหมดจากสีที่แสดง
        $total = 0; foreach ($rowsColors as $rc) { $total += (int)$rc['q']; }

        $is_low = ((int)$it['qty'] <= (int)$it['min_qty']);
      ?>
      <div class="col-12 mb-3">
        <div class="card product-wide elevate-on-hover <?= $is_low ? 'border-left border-danger' : '' ?>">
          <div class="card-header d-flex align-items-center justify-content-between">
            <div>
              <p class="mb-0 font-weight-bold">
                <i class="fa fa-box mr-1"></i>
                [<?= htmlspecialchars($it['code'] ?? $it['id']) ?>] <?= htmlspecialchars($it['name']) ?>
              </p>
              <small class="text-muted">
                หน่วย: <?= htmlspecialchars($it['unit']) ?>
                • จุดสั่งซื้อรวม: ≤ <?= (int)$it['min_qty'] ?>
                <?= $has_pc_min ? ' • มีเกณฑ์ต่อสี' : '' ?>
              </small>
            </div>
            <div>
              <span class="mr-2 text-muted">รวมทั้งหมด</span>
              <span class="total-pill <?= total_pill_class((int)$total) ?>"><?= (int)$total ?></span>
            </div>
          </div>

          <div class="card-body">
            <?php
              // คำนวณ fallback min ต่อสี (กรณีไม่มี product_colors.min_qty)
              $color_count_for_fallback = max(count($rowsColors), 1);
              $fallback_min_per_color = ($has_pc_min ? 0 : ( (int)$it['min_qty'] > 0 ? (int)ceil($it['min_qty'] / $color_count_for_fallback) : 0 ));
            ?>
            <div class="stat-row">
              <?php foreach ($rowsColors as $rowC):
                $code = trim((string)$rowC['color']); if ($code==='') $code='default';
                $qty  = (int)$rowC['q'];
                // ใช้ min ต่อสีจาก DB ถ้ามี; ถ้าไม่มี ใช้ fallback จาก min_qty ของสินค้า
                $min  = $has_pc_min ? (int)$rowC['m'] : $fallback_min_per_color;

                $c    = $COLOR_DICT[$code] ?? ['label'=>$code,'hex'=>'#999999'];
                $isLowColor = ($min > 0 && $qty <= $min);
              ?>
                <div class="mini-qty-tile <?= $isLowColor ? 'low' : '' ?>">
                  <div class="mini-qty-title <?= $isLowColor ? 'low' : '' ?>">
                    <span class="color-dot" style="background: <?= htmlspecialchars($c['hex']) ?>;"></span>
                    <?= htmlspecialchars($c['label']) ?>
                  </div>
                  <div class="mini-qty-number <?= $isLowColor ? 'low' : '' ?>">
                    <?= $qty ?>
                  </div>
                  <?php if ($isLowColor): ?>
                    <!-- ไอคอนเตือน (tooltip โชว์เกณฑ์) -->
                    <span class="mini-qty-ico" title="ต่ำกว่าเกณฑ์ ≤ <?= (int)$min ?>">
                      <i class="fa fa-triangle-exclamation" aria-hidden="true"></i>
                    </span>
                  <?php endif; ?>
                </div>
              <?php endforeach; ?>
            </div>

            <div class="d-flex justify-content-end mt-3">
              <a class="btn btn-soft btn-sm mr-2" href="stock_adjust.php?product=<?= (int)$it['id'] ?>&mode=IN">
                <i class="fa fa-plus mr-1"></i> เติมสต๊อก
              </a>             
              <a class="btn btn-primary btn-sm" href="transactions.php?product=<?= (int)$it['id'] ?>">
                <i class="fa fa-clock-rotate-left mr-1"></i> ดูประวัติ
              </a>
            </div>
          </div>

        </div>
      </div>
      <?php endforeach; ?>
    <?php else: ?>
      <div class="col-12"><div class="alert alert-info">ยังไม่มีรายการอุปกรณ์</div></div>
    <?php endif; ?>
    </div>

    <!-- ประวัติล่าสุด (รวม IN/OUT) -->
    <?php
    $recent_tx = $db->query("
      SELECT t.*, p.name AS product_name, p.code AS product_code, p.unit
      FROM transactions t
      JOIN products p ON p.id=t.product_id
      ORDER BY t.id DESC
      LIMIT 15
    ")->fetchAll(PDO::FETCH_ASSOC);
    ?>
    <div class="row">
      <div class="col-12">
        <div class="card elevate-on-hover">
          <div class="card-header d-flex justify-content-between align-items-center">
            <h3 class="card-title mb-0"><i class="fa fa-clock-rotate-left mr-1"></i> ประวัติล่าสุด (IN/OUT)</h3>
            <a class="btn btn-soft btn-sm" href="transactions.php"><i class="fa fa-list mr-1"></i> ดูทั้งหมด</a>
          </div>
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
              <?php if ($recent_tx): foreach ($recent_tx as $r): ?>
                <?php
                  $isOut = strtoupper($r['type'])==='OUT';
                  $badge = $isOut ? '<span class="badge badge-danger">OUT</span>' : '<span class="badge badge-success">IN</span>';
                  $sign  = $isOut ? '-' : '+';
                  $rel   = $isOut
                      ? 'ผู้เบิก: '.htmlspecialchars($r['requested_by'] ?? '-') . ' • ผู้กรอก: ' . htmlspecialchars($r['filled_by'] ?? '-')
                      : 'ผู้กรอก: ' . htmlspecialchars($r['filled_by'] ?? '-');
                ?>
                <tr>
                  <td><?= htmlspecialchars(date('d/m H:i', strtotime($r['created_at']))) ?></td>
                  <td>
                    <div class="font-weight-bold">[<?= htmlspecialchars($r['product_code'] ?? '') ?>] <?= htmlspecialchars($r['product_name']) ?></div>
                    <small class="text-muted">สี: <?= htmlspecialchars($r['color']) ?><?= $r['note'] ? ' • หมายเหตุ: '.htmlspecialchars($r['note']) : '' ?></small>
                  </td>
                  <td class="font-weight-bold"><?= $sign.number_format($r['quantity']) ?> <small class="text-muted"><?= htmlspecialchars($r['unit']) ?></small></td>
                  <td><?= $badge ?></td>
                  <td><small class="text-muted"><?= $rel ?></small></td>
                </tr>
              <?php endforeach; else: ?>
                <tr><td colspan="5" class="text-center text-muted py-4">ยังไม่มีประวัติล่าสุด</td></tr>
              <?php endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>
    </div>

  </div>
</section>

<?php foot(); ?>
