<?php
$DB_HOST = 'localhost';              // หรือค่าที่ hPanel โชว์
$DB_NAME = 'mystocxc_stock';          // ตรงตาม hPanel
$DB_USER = 'mystocxc_stock';           // ตรงตาม hPanel
$DB_PASS = 'XWPk3DBEtbYjn6wgsGkk';

$dsn = "mysql:host={$DB_HOST};port=3306;dbname={$DB_NAME};charset=utf8mb4";
try {
  $db = new PDO($dsn, $DB_USER, $DB_PASS, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::MYSQL_ATTR_INIT_COMMAND => 'SET NAMES utf8mb4',
  ]);
} catch (Throwable $e) {
  error_log('DB connect fail: '.$e->getMessage());
  http_response_code(500);
  exit('Database unavailable');
}
