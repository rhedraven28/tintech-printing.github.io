<?php
require __DIR__.'/config.php';
$pdo=db();$id=(int)($_GET['id']??0);$st=$pdo->prepare('SELECT customer_id,payment_proof FROM online_orders WHERE id=?');$st->execute([$id]);$row=$st->fetch();
if(!$row||empty($row['payment_proof'])){http_response_code(404);exit('Payment proof not found.');}
$isAdmin=(!empty($_SESSION['user_id'])&&($_SESSION['role']??'')==='admin');$isOwner=(!empty($_SESSION['customer_id'])&&(int)$_SESSION['customer_id']===(int)$row['customer_id']);
if(!$isAdmin&&!$isOwner){http_response_code(403);exit('Access denied.');}
$base=realpath(__DIR__.'/uploads/payment_proofs');$file=realpath(__DIR__.'/'.$row['payment_proof']);if(!$base||!$file||strpos($file,$base.DIRECTORY_SEPARATOR)!==0||!is_file($file)){http_response_code(404);exit('Payment proof file unavailable.');}
$mime=(new finfo(FILEINFO_MIME_TYPE))->file($file);if(!in_array($mime,['image/jpeg','image/png','image/webp'],true)){http_response_code(415);exit('Unsupported image.');}
header('Content-Type: '.$mime);header('Content-Length: '.filesize($file));header('X-Content-Type-Options: nosniff');header('Cache-Control: private, no-store');readfile($file);
