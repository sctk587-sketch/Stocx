<?php
// user_api.php — resilient + clean buffer (no "Unexpected output")

require_once __DIR__.'/auth.php';
require_login();
require_admin();
require_once __DIR__.'/db.php';

if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }

// --- Always JSON + robust error handling ---
header('Content-Type: application/json; charset=utf-8');
ini_set('display_errors','0');

// unified JSON finisher (clears all buffers, sets flag)
function finish_json(array $payload, int $status=200){
  while (ob_get_level() > 0) { ob_end_clean(); }
  http_response_code($status);
  header('Content-Type: application/json; charset=utf-8');
  echo json_encode($payload);
  define('API_DONE', true);
  exit;
}
set_error_handler(function($n,$s,$f,$l){
  finish_json(['ok'=>false,'error'=>"PHP Error: $s @ $f:$l"], 500);
});
set_exception_handler(function($e){
  finish_json(['ok'=>false,'error'=>$e->getMessage()], 500);
});
ob_start();
register_shutdown_function(function(){
  if (defined('API_DONE')) return;           // already responded
  $out = ob_get_clean();
  if ($out !== '') {
    finish_json(['ok'=>false,'error'=>'Unexpected output: '.substr($out,0,500)], 500);
  }
});

$csrf = $_SESSION['csrf'] ?? '';
function ok($arr=[]){ finish_json(['ok'=>true] + $arr, 200); }
function err($m,$c=400){ finish_json(['ok'=>false,'error'=>$m], $c); }

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = $_GET['action'] ?? $_POST['action'] ?? '';

/* ===== Utilities: schema-agnostic (password_hash/password) ===== */
function select_user(PDO $db, int $id): array {
  $sqls = [
    "SELECT id, username, COALESCE(NULLIF(display_name,''),'') AS display_name, role, created_at FROM users WHERE id=?",
    "SELECT id, username, COALESCE(NULLIF(display_name,''),'') AS display_name, role FROM users WHERE id=?",
    "SELECT id, username, COALESCE(NULLIF(display_name,''),'') AS display_name FROM users WHERE id=?",
    "SELECT id, username FROM users WHERE id=?",
  ];
  foreach ($sqls as $sql) {
    try { $st=$db->prepare($sql); $st->execute([$id]); $u=$st->fetch(PDO::FETCH_ASSOC);
      if ($u){ $u += ['display_name'=>'','role'=>'user','created_at'=>'']; return $u; }
    } catch(Throwable $e) { /* try next shape */ }
  }
  return [];
}
function username_exists(PDO $db, string $username, int $exclude_id=0): bool {
  $sql = $exclude_id>0 ? "SELECT id FROM users WHERE username=? AND id<>?" : "SELECT id FROM users WHERE username=?";
  $st=$db->prepare($sql); $st->execute($exclude_id>0?[$username,$exclude_id]:[$username]); return (bool)$st->fetch();
}
function try_insert_user(PDO $db, array $v): int {
  $trials = [
    ["INSERT INTO users(username, display_name, role, password_hash, created_at) VALUES(?,?,?, ?, NOW())", ['u','d','r','h']],
    ["INSERT INTO users(username, display_name, role, password_hash) VALUES(?,?,?, ?)", ['u','d','r','h']],
    ["INSERT INTO users(username, display_name, role, password, created_at) VALUES(?,?,?, ?, NOW())", ['u','d','r','h']], // hash -> password
    ["INSERT INTO users(username, display_name, role, password) VALUES(?,?,?, ?)", ['u','d','r','h']],
    ["INSERT INTO users(username, password_hash, created_at) VALUES(?, ?, NOW())", ['u','h']],
    ["INSERT INTO users(username, password_hash) VALUES(?, ?)", ['u','h']],
    ["INSERT INTO users(username, password, created_at) VALUES(?, ?, NOW())", ['u','h']],
    ["INSERT INTO users(username, password) VALUES(?, ?)", ['u','h']],
  ];
  foreach ($trials as [$sql,$keys]) {
    try {
      $bind=[]; foreach($keys as $k){ $bind[]=$v[$k]; }
      $st=$db->prepare($sql); $st->execute($bind);
      return (int)$db->lastInsertId();
    } catch(Throwable $e){
      $msg=$e->getMessage();
      if (stripos($msg,'Unknown column')===false && stripos($msg,'no such column')===false) throw $e;
    }
  }
  throw new RuntimeException('ไม่พบคอลัมน์สำหรับบันทึกรหัสผ่าน (password_hash/password)');
}
function try_update_user(PDO $db, array $v): void {
  $with = [
    "UPDATE users SET username=?, display_name=?, role=?, password_hash=? WHERE id=?",
    "UPDATE users SET username=?, display_name=?, role=?, password=? WHERE id=?",
    "UPDATE users SET username=?, display_name=?, password_hash=? WHERE id=?",
    "UPDATE users SET username=?, display_name=?, password=? WHERE id=?",
    "UPDATE users SET username=?, role=?, password_hash=? WHERE id=?",
    "UPDATE users SET username=?, role=?, password=? WHERE id=?",
    "UPDATE users SET username=?, password_hash=? WHERE id=?",
    "UPDATE users SET username=?, password=? WHERE id=?",
  ];
  $without = [
    "UPDATE users SET username=?, display_name=?, role=? WHERE id=?",
    "UPDATE users SET username=?, display_name=? WHERE id=?",
    "UPDATE users SET username=?, role=? WHERE id=?",
    "UPDATE users SET username=? WHERE id=?",
  ];
  if ($v['h']!==null){
    foreach($with as $sql){
      try{
        $st=$db->prepare($sql); $qs=substr_count($sql,'?');
        if($qs===5)$st->execute([$v['u'],$v['d'],$v['r'],$v['h'],$v['id']]);
        elseif($qs===4)$st->execute([$v['u'],$v['d'],$v['h'],$v['id']]);
        elseif($qs===3 && strpos($sql,' role=')!==false)$st->execute([$v['u'],$v['r'],$v['h'],$v['id']]);
        else $st->execute([$v['u'],$v['h'],$v['id']]);
        return;
      }catch(Throwable $e){
        $msg=$e->getMessage();
        if (stripos($msg,'Unknown column')===false && stripos($msg,'no such column')===false) throw $e;
      }
    }
    throw new RuntimeException('อัปเดตรหัสผ่านไม่ได้: ไม่พบคอลัมน์ที่เหมาะสม');
  } else {
    foreach($without as $sql){
      try{
        $st=$db->prepare($sql); $qs=substr_count($sql,'?');
        if($qs===4)$st->execute([$v['u'],$v['d'],$v['r'],$v['id']]);
        elseif($qs===3)$st->execute([$v['u'],$v['d'],$v['id']]);
        elseif($qs===3 && strpos($sql,' role=')!==false)$st->execute([$v['u'],$v['r'],$v['id']]);
        else $st->execute([$v['u'],$v['id']]);
        return;
      }catch(Throwable $e){
        $msg=$e->getMessage();
        if (stripos($msg,'Unknown column')===false && stripos($msg,'no such column')===false) throw $e;
      }
    }
    throw new RuntimeException('อัปเดตข้อมูลไม่ได้: ไม่พบคอลัมน์ display_name/role ตามสคีม่า');
  }
}

/* ===== Actions ===== */

if ($action === 'show') {
  $id = (int)($_GET['id'] ?? 0);
  if ($id<=0) err('ไม่พบผู้ใช้');
  $u = select_user($db, $id);
  if (!$u) err('ไม่พบผู้ใช้');
  ok(['user'=>$u]);
}

if ($method==='POST' && $action==='save') {
  if (!hash_equals($csrf, $_POST['csrf'] ?? '')) err('Bad CSRF');

  $id       = (int)($_POST['id'] ?? 0);
  $username = trim((string)($_POST['username'] ?? ''));
  $display  = trim((string)($_POST['display_name'] ?? ''));
  $role     = trim((string)($_POST['role'] ?? 'user'));
  $pass     = (string)($_POST['password'] ?? '');

  if ($username==='') err('กรุณากรอก Username');
  if (username_exists($db, $username, $id>0?$id:0)) err('Username นี้ถูกใช้แล้ว');

  $hash = ($pass!=='') ? password_hash($pass, PASSWORD_DEFAULT) : null;

  if ($id>0) {
    try_update_user($db, ['id'=>$id,'u'=>$username,'d'=>$display,'r'=>$role,'h'=>$hash]);
  } else {
    if ($hash===null) err('กรุณากำหนดรหัสผ่านสำหรับผู้ใช้ใหม่');
    $id = try_insert_user($db, ['u'=>$username,'d'=>$display,'r'=>$role,'h'=>$hash]);
  }

  $u = select_user($db, $id);
  ok(['user'=>$u]);
}

if ($method==='POST' && $action==='delete') {
  if (!hash_equals($csrf, $_POST['csrf'] ?? '')) err('Bad CSRF');
  $id = (int)($_POST['id'] ?? 0);
  if ($id<=0) err('ไม่พบผู้ใช้');
  if ($id === (int)($_SESSION['user']['id'] ?? 0)) err('ห้ามลบบัญชีตัวเอง');
  $st=$db->prepare("DELETE FROM users WHERE id=?"); $st->execute([$id]);
  ok();
}

err('Invalid action',404);
