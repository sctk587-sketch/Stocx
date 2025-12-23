<?php
// auth.php — compatible login (pass_hash / password_hash / password) + safe guards

if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }

/* ---------------- Helpers ---------------- */
if (!function_exists('current_user')) {
  function current_user(): ?array { return $_SESSION['user'] ?? null; }
}
if (!function_exists('is_logged_in')) {
  function is_logged_in(): bool { return !empty($_SESSION['user']); }
}
if (!function_exists('is_admin')) {
  function is_admin(): bool { return !empty($_SESSION['user']) && (($_SESSION['user']['role'] ?? 'user') === 'admin'); }
}

/* ---------------- Guards ---------------- */
if (!function_exists('require_login')) {
  function require_login(): void {
    if (!is_logged_in()) {
      $next = $_SERVER['REQUEST_URI'] ?? '/index.php';
      header('Location: login.php?next='.urlencode($next));
      exit;
    }
  }
}
if (!function_exists('require_admin')) {
  function require_admin(): void {
    require_login();
    if (!is_admin()) {
      http_response_code(403);
      echo 'Forbidden';
      exit;
    }
  }
}

/* ---------------- Internals ---------------- */
if (!function_exists('column_exists')) {
  function column_exists(PDO $db, string $table, string $col): bool {
    $q = $db->prepare("SHOW COLUMNS FROM `$table` LIKE ?");
    $q->execute([$col]);
    return (bool)$q->fetch();
  }
}

/**
 * เลือกคอลัมน์รหัสผ่านที่ใช้จริงในตาราง users (เรียงความสำคัญ)
 * return ['col_list'=>[], 'primary'=>string|null]
 */
if (!function_exists('detect_password_columns')) {
  function detect_password_columns(PDO $db): array {
    $cols = [];
    $primary = null;
    if (column_exists($db, 'users', 'password_hash')) { $cols[]='password_hash'; $primary = 'password_hash'; }
    if (column_exists($db, 'users', 'pass_hash'))     { $cols[]='pass_hash';     if (!$primary) $primary='pass_hash'; }
    if (column_exists($db, 'users', 'password'))      { $cols[]='password';      if (!$primary) $primary='password'; }
    return ['col_list'=>$cols, 'primary'=>$primary];
  }
}

/* ---------------- Auth actions ---------------- */
if (!function_exists('login')) {
  function login(string $username, string $password): bool {
    // ให้แน่ใจว่ามี $db เป็น PDO
    global $db;
    if (!($db ?? null) instanceof PDO) { require_once __DIR__ . '/db.php'; }
    if (!($db ?? null) instanceof PDO) { return false; }

    // เลือกคอลัมน์ที่จะ SELECT ตามสคีม่า
    $has_display = column_exists($db, 'users', 'display_name');
    $has_role    = column_exists($db, 'users', 'role');
    $pw = detect_password_columns($db);           // ['col_list'=>['password_hash','pass_hash','password'], 'primary'=>'password_hash'|...]
    $pw_cols = $pw['col_list'];
    if (empty($pw_cols)) { return false; }        // ไม่มีคอลัมน์รหัสผ่านเลย

    $select = "SELECT id, username"
            . ($has_display ? ", display_name" : ", '' AS display_name")
            . ($has_role ? ", role" : ", 'user' AS role");
    foreach ($pw_cols as $c) { $select .= ", `$c`"; }
    $select .= " FROM users WHERE username=? LIMIT 1";

    $st = $db->prepare($select);
    $st->execute([$username]);
    $u = $st->fetch(PDO::FETCH_ASSOC);
    if (!$u) return false;

    // ลองตรวจหลายคอลัมน์: ถ้าเป็น hash => password_verify, ถ้าเป็น plaintext => เทียบตรง ๆ
    $ok = false; $matched_hash = null; $matched_col = null; $was_plain = false;
    foreach ($pw_cols as $c) {
      if (!array_key_exists($c, $u)) continue;
      $val = (string)$u[$c];
      if ($val === '') continue;
      // ตรวจว่าเป็นแฮชสมัยใหม่หรือไม่
      if (preg_match('~^\$(2y|argon2i|argon2id)\$~', $val)) {
        if (password_verify($password, $val)) { $ok = true; $matched_hash = $val; $matched_col = $c; break; }
      } else {
        // อาจเป็น plaintext (สคีม่าเก่า)
        if (hash_equals($val, $password)) { $ok = true; $matched_hash = null; $matched_col = $c; $was_plain = true; break; }
      }
    }
    if (!$ok) return false;

    // อัปเกรด/ย้ายค่า hash ไปคอลัมน์มาตรฐาน (ถ้าจำเป็น)
    $preferred = $pw['primary']; // ใช้คอลัมน์ที่มีความสำคัญสูงสุดในระบบตอนนี้
    if ($preferred) {
      $need_rehash = $was_plain || ($matched_hash && password_needs_rehash($matched_hash, PASSWORD_DEFAULT));
      if ($need_rehash || $matched_col !== $preferred) {
        $newHash = password_hash($password, PASSWORD_DEFAULT);
        $db->prepare("UPDATE users SET `$preferred`=? WHERE id=?")->execute([$newHash, (int)$u['id']]);
        // ถ้าคอลัมน์อื่นมีค่า plaintext ค้าง ก็เคลียร์ทิ้ง (ไม่บังคับ)
        foreach ($pw_cols as $c) {
          if ($c !== $preferred) {
            // เก็บให้ว่างไว้ลดความสับสน (เลือกทำ/ไม่ทำได้)
            // $db->prepare("UPDATE users SET `$c`=NULL WHERE id=?")->execute([(int)$u['id']]);
          }
        }
      }
    }

    // ตั้ง session
    session_regenerate_id(true);
    $_SESSION['user'] = [
      'id'           => (int)$u['id'],
      'username'     => $u['username'],
      'display_name' => $u['display_name'] ?: $u['username'],
      'role'         => $u['role'] ?: 'user',
    ];
    return true;
  }
}

if (!function_exists('logout_user')) {
  function logout_user(): void {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
      $p = session_get_cookie_params();
      setcookie(session_name(), '', time()-42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
  }
}
