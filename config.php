<?php
declare(strict_types=1);
date_default_timezone_set('Asia/Manila');
define('DB_HOST','sql209.infinityfree.com');
define('DB_NAME','if0_43558831_printing_business');
define('DB_USER','if0_43558831');
define('DB_PASS','Aa414102653');
define('APP_NAME','TINTECH PRINTING SERVICES');
define('APP_VERSION','2.35.0');
require_once __DIR__.'/smtp_mailer.php';
if (session_status() === PHP_SESSION_NONE) session_start();
function db(): PDO {
 static $pdo=null;
 if (!$pdo) { $pdo=new PDO('mysql:host='.DB_HOST.';dbname='.DB_NAME.';charset=utf8mb4',DB_USER,DB_PASS,[
  PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC
 ]); try { $pdo->exec("SET time_zone = '+08:00'"); } catch (Throwable $ignored) {} }
 return $pdo;
}
function e($v): string { return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8'); }
function money($v): string { return '₱'.number_format((float)$v,2); }
function quantity_display($v): string { $n=(float)$v; if(abs($n-round($n))<0.0000001) return number_format($n,0,'.',','); return rtrim(rtrim(number_format($n,2,'.',','),'0'),'.'); }
function redirect(string $page='dashboard'): never { header('Location: index.php?page='.urlencode($page)); exit; }
function require_login(): void { if (empty($_SESSION['user_id'])) redirect('login'); }
function csrf(): string { if(empty($_SESSION['csrf'])) $_SESSION['csrf']=bin2hex(random_bytes(32)); return $_SESSION['csrf']; }
function verify_csrf(): void { if(!hash_equals(csrf(),(string)($_POST['csrf']??''))) { http_response_code(419); exit('Invalid security token. Go back and refresh.'); } }
function flash(string $msg,string $type='success'): void { $_SESSION['flash']=['msg'=>$msg,'type'=>$type]; }
function take_flash(): ?array { $f=$_SESSION['flash']??null; unset($_SESSION['flash']); return $f; }
