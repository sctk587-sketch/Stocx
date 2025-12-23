<?php
// แข็งแรงขึ้น + fallback อัตโนมัติ
require_once __DIR__ . '/auth.php';
require_login();

require_once __DIR__ . '/db.php';

// เรียก bootstrap เฉพาะถ้ามีฟังก์ชันจริง
if (function_exists('ensure_core_products_with_colors')) {
  ensure_core_products_with_colors($db);
}

/* ===== รับพารามิเตอร์ ===== */
$type  = ($_GET['type']  ?? 'OUT') === 'IN' ? 'IN' : 'OUT';
$start = trim((string)($_GET['start'] ?? ''));
$end   = trim((string)($_GET['end']   ?? ''));

// WHERE + args
$where = "t.type = ?";
$args  = [$type];
if ($start !== '') { $where .= " AND t.created_at >= ?"; $args[] = $start; }
if ($end   !== '') { $where .= " AND t.created_at <= ?"; $args[] = $end; }

/* ===== ดึงข้อมูล ===== */
$sql = "
  SELECT t.*, p.code AS pcode, p.unit
  FROM transactions t
  JOIN products p ON p.id = t.product_id
  WHERE $where
  ORDER BY t.created_at ASC, t.id ASC
";
$st   = $db->prepare($sql);
$st->execute($args);
$rows = $st->fetchAll(PDO::FETCH_ASSOC);

// map ชื่อสี (ถ้าต้องการดึงจากตาราง colors ก็ทำเพิ่มได้)
$color_th = [
  'blue'   => 'น้ำเงิน',
  'orange' => 'ส้ม',
  'green'  => 'เขียว',
  'purple' => 'ม่วง',
  'pink'   => 'ชมพู',
  'default'=> 'ไม่ระบุสี',
];
$headers = ['วันที่','ผู้เบิก','สินค้า','สี','จำนวน','หน่วย','หมายเหตุ'];

/* ===== helper export CSV ===== */
function export_csv(array $headers, array $rows, array $color_th, string $type): void {
  $filename = 'transactions_' . strtolower($type) . '_' . date('Ymd_His') . '.csv';

  // เคลียร์บัฟเฟอร์ก่อน
  if (function_exists('ob_get_level')) {
    while (ob_get_level() > 0) { ob_end_clean(); }
  }

  header('Content-Type: text/csv; charset=UTF-8');
  header('Content-Disposition: attachment; filename="' . $filename . '"');

  // BOM ให้ Excel อ่านไทยถูก
  echo "\xEF\xBB\xBF";

  $out = fopen('php://output', 'w');
  fputcsv($out, $headers);

  foreach ($rows as $r) {
    // ถ้า note เก็บผู้เบิกแบบ "ผู้เบิก: xxx" ให้ดึงออกมา; ถ้าในฐานมีคอลัมน์ requested_by/filled_by ก็เปลี่ยนมาใช้ได้เลย
    $user = trim(preg_replace('/^ผู้เบิก:\s*/u', '', $r['note'] ?? ''));
    fputcsv($out, [
      $r['created_at'],
      $user,
      $r['pcode'],
      $color_th[$r['color'] ?? ''] ?? ($r['color'] ?? ''),
      (int)$r['quantity'],
      $r['unit'] ?? '',
      $r['note'] ?? '',
    ]);
  }
  fclose($out);
  exit;
}

/* ===== ถ้าไม่มี ZipArchive → CSV ทันที ===== */
$zipReady = class_exists('ZipArchive') && extension_loaded('zip');
if (!$zipReady) {
  export_csv($headers, $rows, $color_th, $type);
}

/* ===== มี ZipArchive → ทำ XLSX แบบ minimal ===== */
function xval($s){ return htmlspecialchars((string)$s, ENT_XML1|ENT_COMPAT, 'UTF-8'); }

// build rows xml
$sheet_rows = [];
$ridx = 1;
$mkrow = function(array $vals) use (&$ridx){
  $cells = [];
  $c = 0;
  foreach ($vals as $v) {
    $c++;
    $cells[] = '<c r="'.chr(64 + $c).$ridx.'" t="inlineStr"><is><t>'.xval($v).'</t></is></c>';
  }
  $row = '<row r="'.$ridx.'">'.implode('', $cells).'</row>';
  $ridx++;
  return $row;
};
$sheet_rows[] = $mkrow($headers);
foreach ($rows as $r) {
  $user = trim(preg_replace('/^ผู้เบิก:\s*/u', '', $r['note'] ?? ''));
  $sheet_rows[] = $mkrow([
    $r['created_at'],
    $user,
    $r['pcode'],
    $color_th[$r['color'] ?? ''] ?? ($r['color'] ?? ''),
    (int)$r['quantity'],
    $r['unit'] ?? '',
    $r['note'] ?? '',
  ]);
}

$now = gmdate('Y-m-d\TH:i:s\Z');
$files = [
  '[Content_Types].xml' =>
    '<?xml version="1.0" encoding="UTF-8"?>'.
    '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'.
      '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'.
      '<Default Extension="xml"  ContentType="application/xml"/>'.
      '<Override PartName="/xl/workbook.xml"           ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'.
      '<Override PartName="/xl/worksheets/sheet1.xml"  ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'.
      '<Override PartName="/xl/styles.xml"             ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'.
      '<Override PartName="/docProps/core.xml"         ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>'.
      '<Override PartName="/docProps/app.xml"          ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/>'.
    '</Types>',
  '_rels/.rels' =>
    '<?xml version="1.0" encoding="UTF-8"?>'.
    '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.
      '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'.
      '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>'.
      '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/>'.
    '</Relationships>',
  'docProps/core.xml' =>
    '<?xml version="1.0" encoding="UTF-8"?>'.
    '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" '.
      'xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" '.
      'xmlns:dcmitype="http://purl.org/dc/dcmitype/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'.
      '<dc:title>Transactions Export</dc:title>'.
      '<dc:creator>Stock System</dc:creator>'.
      '<cp:lastModifiedBy>Stock System</cp:lastModifiedBy>'.
      '<dcterms:created  xsi:type="dcterms:W3CDTF">'.$now.'</dcterms:created>'.
      '<dcterms:modified xsi:type="dcterms:W3CDTF">'.$now.'</dcterms:modified>'.
    '</cp:coreProperties>',
  'docProps/app.xml' =>
    '<?xml version="1.0" encoding="UTF-8"?>'.
    '<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties" '.
      'xmlns:vt="http://schemas.openxmlformats.org/officeDocument/2006/docPropsVTypes">'.
      '<Application>Stock System</Application>'.
    '</Properties>',
  'xl/workbook.xml' =>
    '<?xml version="1.0" encoding="UTF-8"?>'.
    '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '.
              'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'.
      '<sheets><sheet name="Transactions" sheetId="1" r:id="rId1"/></sheets>'.
    '</workbook>',
  'xl/_rels/workbook.xml.rels' =>
    '<?xml version="1.0" encoding="UTF-8"?>'.
    '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.
      '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'.
      '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles"    Target="styles.xml"/>'.
    '</Relationships>',
  'xl/styles.xml' =>
    '<?xml version="1.0" encoding="UTF-8"?>'.
    '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'.
      '<fonts count="1"><font><sz val="11"/><name val="Calibri"/></font></fonts>'.
      '<fills  count="1"><fill><patternFill patternType="none"/></fill></fills>'.
      '<borders count="1"><border/></borders>'.
      '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'.
      '<cellXfs      count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/></cellXfs>'.
    '</styleSheet>',
  'xl/worksheets/sheet1.xml' =>
    '<?xml version="1.0" encoding="UTF-8"?>'.
    '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'.
      '<sheetData>'.implode('', $sheet_rows).'</sheetData>'.
    '</worksheet>',
];

/* ===== สร้าง ZIP แล้วส่งดาวน์โหลด ===== */
$tmp = tempnam(sys_get_temp_dir(), 'xlsx_');
$zip = new ZipArchive();
$ok  = $zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE);

// ถ้าสร้าง zip ไม่ได้ ให้ fallback CSV ทันที
if ($ok !== true) {
  export_csv($headers, $rows, $color_th, $type);
}

foreach ($files as $name => $content) {
  $zip->addFromString($name, $content);
}
$zip->close();

$filename = 'transactions_' . strtolower($type) . '_' . date('Ymd_His') . '.xlsx';

// เคลียร์บัฟเฟอร์ก่อนส่งไฟล์
if (function_exists('ob_get_level')) {
  while (ob_get_level() > 0) { ob_end_clean(); }
}

header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment; filename="'.$filename.'"');
header('Content-Length: ' . filesize($tmp));

$fp = fopen($tmp, 'rb');
fpassthru($fp);
fclose($fp);
unlink($tmp);
exit;
