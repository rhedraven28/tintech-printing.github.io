<?php
require __DIR__.'/config.php';
ini_set('log_errors', '1');
ini_set('display_errors', '0');
try {
$p=db();
tintech_smtp_install($p);
// Customer portal tables are additive; existing POS, customers, and job-order data remain intact.
$p->exec("CREATE TABLE IF NOT EXISTS customer_accounts (id INT AUTO_INCREMENT PRIMARY KEY, customer_id INT NOT NULL UNIQUE, email VARCHAR(190) NOT NULL UNIQUE, password_hash VARCHAR(255) NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, last_login DATETIME NULL, FOREIGN KEY(customer_id) REFERENCES customers(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$p->exec("CREATE TABLE IF NOT EXISTS online_order_events (id BIGINT AUTO_INCREMENT PRIMARY KEY, online_order_id INT NOT NULL, status VARCHAR(40) NOT NULL, note VARCHAR(255) NULL, created_at DATETIME NOT NULL, INDEX(online_order_id,created_at), FOREIGN KEY(online_order_id) REFERENCES online_orders(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$p->exec("CREATE TABLE IF NOT EXISTS portal_payment_settings (id INT PRIMARY KEY DEFAULT 1, gcash_name VARCHAR(160) NULL, gcash_number VARCHAR(40) NULL, gcash_qr_path VARCHAR(255) NULL, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$p->exec("INSERT IGNORE INTO portal_payment_settings(id) VALUES(1)");
$portalResetTableReady = false;
$phoneIndexMigrationWarning = null;
try {
    // Reset tokens are linked by account ID in application code; no FK is needed here.
    $p->exec("CREATE TABLE IF NOT EXISTS customer_password_resets (id BIGINT AUTO_INCREMENT PRIMARY KEY, customer_account_id INT NOT NULL, token_hash CHAR(64) NOT NULL UNIQUE, expires_at DATETIME NOT NULL, used_at DATETIME NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, INDEX idx_customer_reset_account (customer_account_id,created_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $portalResetTableReady = true;
} catch (Throwable $resetTableError) {
    error_log('TINTECH portal password-reset table: '.$resetTableError->getMessage());
}

// CREATE TABLE IF NOT EXISTS does not update old tables. Repair missing columns safely.
function cp_ensure_column(PDO $pdo, string $table, string $column, string $definition): void {
    $check = $pdo->prepare("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?");
    $check->execute([$table, $column]);
    if (!(int)$check->fetchColumn()) $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$column` $definition");
}
cp_ensure_column($p, 'online_orders', 'customer_id', 'INT NULL');
cp_ensure_column($p, 'customer_accounts', 'customer_id', 'INT NULL');
cp_ensure_column($p, 'customer_accounts', 'email', 'VARCHAR(190) NULL');
cp_ensure_column($p, 'customer_accounts', 'password_hash', 'VARCHAR(255) NULL');
cp_ensure_column($p, 'customer_accounts', 'created_at', 'DATETIME NULL');
cp_ensure_column($p, 'customer_accounts', 'last_login', 'DATETIME NULL');
cp_ensure_column($p, 'online_orders', 'approved_amount', 'DECIMAL(12,2) NULL');
cp_ensure_column($p, 'online_orders', 'payment_status', "VARCHAR(30) NOT NULL DEFAULT 'Not Required'");
cp_ensure_column($p, 'online_orders', 'payment_reference', 'VARCHAR(120) NULL');
cp_ensure_column($p, 'online_orders', 'payment_proof', 'VARCHAR(255) NULL');
cp_ensure_column($p, 'online_orders', 'payment_submitted_at', 'DATETIME NULL');
cp_ensure_column($p, 'online_orders', 'payment_verified_at', 'DATETIME NULL');
cp_ensure_column($p, 'online_orders', 'payment_rejection_note', 'VARCHAR(255) NULL');
try {
    cp_ensure_column($p, 'settings', 'logo_data', 'LONGBLOB NULL');
    cp_ensure_column($p, 'settings', 'logo_mime', 'VARCHAR(50) NULL');
    cp_ensure_column($p, 'settings', 'logo_updated_at', 'DATETIME NULL');
} catch (Throwable $logoMigrationError) {
    error_log('TINTECH portal logo migration: '.$logoMigrationError->getMessage());
}

// Phone numbers are contact details, not account identifiers. SHOW INDEX is used
// instead of INFORMATION_SCHEMA aggregation because some shared hosts restrict metadata queries.
function cp_customer_phone_unique_indexes(PDO $pdo): array {
    $rows = $pdo->query('SHOW INDEX FROM `customers`')->fetchAll(PDO::FETCH_ASSOC);
    $groups = [];
    foreach ($rows as $row) {
        $key = (string)($row['Key_name'] ?? $row['key_name'] ?? '');
        $column = strtolower((string)($row['Column_name'] ?? $row['column_name'] ?? ''));
        $nonUnique = (int)($row['Non_unique'] ?? $row['non_unique'] ?? 1);
        if ($key === '' || $key === 'PRIMARY' || $nonUnique !== 0) continue;
        $groups[$key]['columns'][] = $column;
        $groups[$key]['unique'] = true;
    }
    $result = [];
    foreach ($groups as $key => $data) {
        if (!empty($data['unique']) && in_array('phone', $data['columns'] ?? [], true)) $result[] = $key;
    }
    return $result;
}
function cp_migrate_customer_phone_indexes(PDO $pdo): array {
    $removed = [];
    foreach (cp_customer_phone_unique_indexes($pdo) as $indexName) {
        $safeIndex = str_replace('`', '``', $indexName);
        $pdo->exec("ALTER TABLE `customers` DROP INDEX `{$safeIndex}`");
        $removed[] = $indexName;
    }
    $remaining = cp_customer_phone_unique_indexes($pdo);
    if ($remaining) throw new RuntimeException('Unique customer phone index remains: '.implode(', ', $remaining));
    return $removed;
}
try {
    cp_migrate_customer_phone_indexes($p);
} catch (Throwable $migrationError) {
    $phoneIndexMigrationWarning = $migrationError->getMessage();
    error_log('TINTECH portal phone-index migration: '.$migrationError->getMessage());
}

$p->exec("UPDATE customer_accounts a INNER JOIN customers c ON c.id=a.customer_id SET a.email=LOWER(TRIM(c.email)) WHERE (a.email IS NULL OR a.email='') AND c.email IS NOT NULL AND c.email<>''");
$p->exec("UPDATE customer_accounts SET created_at=COALESCE(created_at,NOW())");

$indexCheck = $p->prepare("SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='online_orders' AND INDEX_NAME='idx_online_customer'");
$indexCheck->execute();
if (!(int)$indexCheck->fetchColumn()) $p->exec("CREATE INDEX idx_online_customer ON online_orders(customer_id)");
} catch (Throwable $bootstrapError) {
    error_log('TINTECH portal bootstrap error: '.$bootstrapError->getMessage());
    http_response_code(503);
    echo '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>TINTECH Customer Portal</title><body style="font:16px Arial;background:#071326;color:#eaf1ff;padding:32px"><main style="max-width:680px;margin:8vh auto;background:#10203b;padding:28px;border-radius:16px"><h2>Customer Portal temporarily unavailable</h2><p>Hindi makakonekta o hindi makumpleto ang portal database update. Pakisuri ang database credentials at PHP Error Log sa InfinityFree Control Panel.</p><p>Hindi binubura ng update na ito ang customer accounts o orders.</p><p><a style="color:#9cc5ff" href="setup.php">Run system setup/update</a></p></main></body></html>';
    exit;
}
$view=$_GET['view']??'home'; $flash=take_flash();
function cp_redirect($v='home',$extra=''){header('Location: portal.php?view='.rawurlencode($v).$extra);exit;}
function cp_auth(){if(empty($_SESSION['customer_account_id']))cp_redirect('login');}
function cp_reset_url(string $token): string {
    $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    if (!preg_match('/^[A-Za-z0-9.\-]+(?::[0-9]{1,5})?$/', $host)) $host = 'localhost';
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $dir = str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/portal.php')));
    $dir = ($dir === '/' || $dir === '.') ? '' : rtrim($dir, '/');
    return $scheme.'://'.$host.$dir.'/portal.php?view=reset&token='.rawurlencode($token);
}
function cp_find_reset(PDO $pdo, string $token, bool $lock = false): ?array {
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) return null;
    $sql = 'SELECT r.id AS reset_id,r.customer_account_id,r.expires_at,r.used_at,a.email FROM customer_password_resets r INNER JOIN customer_accounts a ON a.id=r.customer_account_id WHERE r.token_hash=? AND r.used_at IS NULL AND r.expires_at>NOW() LIMIT 1'.($lock?' FOR UPDATE':'');
    $st=$pdo->prepare($sql); $st->execute([hash('sha256',$token)]); $row=$st->fetch();
    return $row ?: null;
}
function cp_event(PDO $p,int $id,string $status,string $note=''):void{$s=$p->prepare('INSERT INTO online_order_events(online_order_id,status,note,created_at) VALUES(?,?,?,?)');$s->execute([$id,$status,$note,date('Y-m-d H:i:s')]);}
function cp_upload_payment_proof(): string {
    $f=$_FILES['payment_proof']??null; if(!$f||$f['error']!==UPLOAD_ERR_OK||!is_uploaded_file($f['tmp_name'])) throw new Exception('Please upload your GCash payment screenshot.');
    if($f['size']>6*1024*1024) throw new Exception('Screenshot must be 6 MB or smaller.');
    $mime=(new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']); $ext=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'][$mime]??null; if(!$ext) throw new Exception('Only JPG, PNG, or WEBP screenshots are accepted.');
    $dir=__DIR__.'/uploads/payment_proofs'; if(!is_dir($dir)&&!mkdir($dir,0750,true)) throw new Exception('Could not create payment upload folder.');
    if(!file_exists($dir.'/.htaccess')) file_put_contents($dir.'/.htaccess',"Require all denied\nDeny from all\n");
    $name='payment-'.bin2hex(random_bytes(16)).'.'.$ext; if(!move_uploaded_file($f['tmp_name'],$dir.'/'.$name)) throw new Exception('Could not save payment screenshot.'); return 'uploads/payment_proofs/'.$name;
}

if(isset($_GET['logout'])){unset($_SESSION['customer_account_id'],$_SESSION['customer_id'],$_SESSION['customer_name'],$_SESSION['customer_email']);cp_redirect('home');}
if($_SERVER['REQUEST_METHOD']==='POST'){
 try{
  verify_csrf(); $action=$_POST['action']??'';
  if($action==='register'){
   $name=trim($_POST['name']??'');$phone=trim($_POST['phone']??'');$email=strtolower(trim($_POST['email']??''));$address=trim($_POST['address']??'');$pw=$_POST['password']??'';
   if($name===''||$phone===''||!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($pw)<8)throw new Exception('Complete all required fields. Use a valid mobile number, email, and password with at least 8 characters.');
   // Retry schema repair immediately before registration. If hosting denies ALTER,
   // show the exact manual action rather than exposing a duplicate-key SQL error.
   try { cp_migrate_customer_phone_indexes($p); }
   catch (Throwable $phoneMigrationError) {
       $remaining = [];
       try { $remaining = cp_customer_phone_unique_indexes($p); } catch (Throwable $ignored) {}
       if ($remaining) {
           $commands = [];
           foreach ($remaining as $indexName) { $safe = str_replace('`', '``', $indexName); $commands[] = "ALTER TABLE `customers` DROP INDEX `{$safe}`;"; }
           throw new Exception('Hindi pa pinapayagan ng database ang duplicate mobile numbers dahil may UNIQUE index pa sa customers.phone. Buksan ang phpMyAdmin → SQL at patakbuhin: '.implode(' ', $commands));
       }
       error_log('TINTECH phone index check failed during registration: '.$phoneMigrationError->getMessage());
       throw new Exception('Hindi ma-verify ang customer phone-number index. Pakisubukan muli o tingnan ang hosting PHP Error Log.');
   }
   $emailCheck=$p->prepare('SELECT id FROM customer_accounts WHERE LOWER(TRIM(email))=? LIMIT 1');$emailCheck->execute([$email]);
   if($emailCheck->fetch())throw new Exception('Registered na ang email na ito. Mag-sign in o gamitin ang Forgot Password.');
   $p->beginTransaction();
   // Every email account receives its own customer row. A phone number is never used to merge customers.
   $s=$p->prepare('INSERT INTO customers(name,phone,email,address) VALUES(?,?,?,?)');
   try { $s->execute([$name,$phone,$email,$address]); }
   catch (PDOException $insertError) {
       if ($insertError->getCode()==='23000' && stripos($insertError->getMessage(), 'phone')!==false) {
           throw new Exception('May natitira pang UNIQUE index sa customers.phone. Patakbuhin ang phone-index SQL migration sa phpMyAdmin bago mag-register.');
       }
       throw $insertError;
   }
   $cid=(int)$p->lastInsertId();
   $s=$p->prepare('INSERT INTO customer_accounts(customer_id,email,password_hash) VALUES(?,?,?)');$s->execute([$cid,$email,password_hash($pw,PASSWORD_DEFAULT)]);$accountId=(int)$p->lastInsertId();$p->commit();session_regenerate_id(true);$_SESSION['customer_account_id']=$accountId;$_SESSION['customer_id']=$cid;$_SESSION['customer_name']=$name;$_SESSION['customer_email']=$email;cp_redirect('dashboard');
  }
  if($action==='login'){$email=strtolower(trim($_POST['email']??''));if(!filter_var($email,FILTER_VALIDATE_EMAIL))throw new Exception('Enter a valid email address.');$s=$p->prepare('SELECT a.*,c.name FROM customer_accounts a JOIN customers c ON c.id=a.customer_id WHERE LOWER(TRIM(a.email))=? LIMIT 1');$s->execute([$email]);$a=$s->fetch();if(!$a||empty($a['password_hash'])||!password_verify($_POST['password']??'',$a['password_hash']))throw new Exception('Incorrect email or password.');session_regenerate_id(true);$_SESSION['customer_account_id']=(int)$a['id'];$_SESSION['customer_id']=(int)$a['customer_id'];$_SESSION['customer_name']=$a['name'];$_SESSION['customer_email']=$a['email'];$p->prepare('UPDATE customer_accounts SET last_login=NOW() WHERE id=?')->execute([$a['id']]);cp_redirect('dashboard');}
  if($action==='forgot_password'){
   if(!$portalResetTableReady) throw new Exception('Password recovery is temporarily unavailable. Please contact TINTECH.');
   $email=strtolower(trim($_POST['email']??''));
   if(!filter_var($email,FILTER_VALIDATE_EMAIL))throw new Exception('Enter a valid email address.');
   $s=$p->prepare('SELECT id,email FROM customer_accounts WHERE LOWER(TRIM(email))=? LIMIT 1');$s->execute([$email]);$account=$s->fetch();
   if($account){
    $accountId=(int)$account['id'];
    $recent=$p->prepare('SELECT created_at FROM customer_password_resets WHERE customer_account_id=? ORDER BY id DESC LIMIT 1');$recent->execute([$accountId]);$last=$recent->fetchColumn();
    if(!$last || strtotime((string)$last)<time()-60){
     $token=bin2hex(random_bytes(32));$tokenHash=hash('sha256',$token);
     $p->prepare('UPDATE customer_password_resets SET used_at=COALESCE(used_at,NOW()) WHERE customer_account_id=? AND used_at IS NULL')->execute([$accountId]);
     $p->prepare('INSERT INTO customer_password_resets(customer_account_id,token_hash,expires_at,created_at) VALUES(?,?,DATE_ADD(NOW(),INTERVAL 30 MINUTE),NOW())')->execute([$accountId,$tokenHash]);
     $mailSettings=$p->query('SELECT business_name FROM settings WHERE id=1')->fetch()?:[];
     $brand=trim(preg_replace('/[\r\n]+/',' ',(string)($mailSettings['business_name']??APP_NAME)));
     $subject='TINTECH Customer Portal - Password Reset';
     $link=cp_reset_url($token);
     $body="Hello,\n\nWe received a request to reset the password for your TINTECH customer account.\n\nOpen this secure link to choose a new password (valid for 30 minutes and can only be used once):\n{$link}\n\nIf you did not request this, you can ignore this email. Your current password will remain unchanged.\n\n{$brand} Customer Portal";
     try {
      tintech_smtp_send($p,$email,$subject,$body);
     } catch (Throwable $mailError) {
      // Invalidate links that could not be delivered. Do not disclose whether an email exists.
      $p->prepare('UPDATE customer_password_resets SET used_at=NOW() WHERE token_hash=? AND used_at IS NULL')->execute([$tokenHash]);
      error_log('TINTECH Gmail SMTP password reset failed for customer account '.$accountId.': '.$mailError->getMessage());
     }
    }
   }
   flash('If an account with that email exists, a password reset link has been sent. Check your inbox and spam folder. The link expires after 30 minutes. If no email arrives, contact TINTECH so the hosting email service can be checked.');cp_redirect('forgot');
  }
  if($action==='reset_password'){
   if(!$portalResetTableReady) throw new Exception('Password recovery is temporarily unavailable. Please contact TINTECH.');
   $token=(string)($_POST['token']??'');$pw=(string)($_POST['password']??'');$confirm=(string)($_POST['confirm_password']??'');
   if(strlen($pw)<8)throw new Exception('Your new password must contain at least 8 characters.');
   if(!hash_equals($pw,$confirm))throw new Exception('The passwords do not match.');
   $p->beginTransaction();$reset=cp_find_reset($p,$token,true);if(!$reset)throw new Exception('This password reset link is invalid, expired, or has already been used. Request a new link.');
   $p->prepare('UPDATE customer_accounts SET password_hash=? WHERE id=?')->execute([password_hash($pw,PASSWORD_DEFAULT),(int)$reset['customer_account_id']]);
   $p->prepare('UPDATE customer_password_resets SET used_at=NOW() WHERE customer_account_id=? AND used_at IS NULL')->execute([(int)$reset['customer_account_id']]);
   $p->commit();flash('Your password has been changed. You can now sign in with your new password.');cp_redirect('login');
  }
  if($action==='place_order'){cp_auth();$service=trim($_POST['service_type']??'Other');$details=trim($_POST['order_details']??'');$qty=max(.01,(float)($_POST['quantity']??1));if($details==='')throw new Exception('Please describe your printing order.');$allowed=['PAPER','PICTURE','TARPAULIN','STICKER','OTHER'];if(!in_array(strtoupper($service),$allowed,true))$service='OTHER';$code='TN-'.date('ymd').'-'.strtoupper(bin2hex(random_bytes(3)));$s=$p->prepare("INSERT INTO online_orders(customer_id,tracking_code,customer_name,phone,address,service_type,order_details,quantity,status,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,'Received',NOW(),NOW())");$s->execute([$_SESSION['customer_id'],$code,$_SESSION['customer_name'],trim($_POST['phone']??''),trim($_POST['address']??''),strtoupper($service),$details,$qty]);$id=(int)$p->lastInsertId();cp_event($p,$id,'Received','Order submitted successfully. Waiting for TINTECH confirmation.');cp_redirect('track','&code='.urlencode($code));}
  if($action==='submit_payment'){cp_auth();$id=(int)($_POST['order_id']??0);$st=$p->prepare('SELECT * FROM online_orders WHERE id=? AND customer_id=? FOR UPDATE');$st->execute([$id,$_SESSION['customer_id']]);$o=$st->fetch();if(!$o||($o['payment_status']??'')!=='Payment Due'||(float)$o['approved_amount']<=0)throw new Exception('This order is not ready for payment yet.');$proof=cp_upload_payment_proof();$ref=trim($_POST['payment_reference']??'');if($ref==='')throw new Exception('Enter the GCash reference number.');$p->prepare("UPDATE online_orders SET payment_status='For Verification',payment_reference=?,payment_proof=?,payment_submitted_at=NOW(),payment_rejection_note=NULL,updated_at=NOW() WHERE id=?")->execute([$ref,$proof,$id]);cp_event($p,$id,'Payment Submitted','GCash payment proof uploaded. Waiting for admin verification.');cp_redirect('track','&code='.urlencode($o['tracking_code']));}
 }catch(Throwable $e){if($p->inTransaction())$p->rollBack();flash($e->getMessage(),'error');cp_redirect($view);}
}
$settings=$p->query('SELECT business_name,phone,address,email,logo_path FROM settings WHERE id=1')->fetch()?:[];$biz=$settings['business_name']??APP_NAME;$paymentSettings=$p->query('SELECT * FROM portal_payment_settings WHERE id=1')->fetch()?:[];
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"><meta name="theme-color" content="#081225"><meta name="description" content="Order quality printing services from TINTECH PRINTING SERVICES."><link rel="manifest" href="manifest.webmanifest"><link rel="icon" href="assets/tintech-icon.svg"><link rel="stylesheet" href="assets/portal.css?v=2.17.1"><title><?=e($biz)?> | Online Printing</title></head><body><header class="top"><a class="logo" href="portal.php"><?php if(!empty($settings['logo_path'])){?><img class="portal-business-logo" src="logo.php" alt="Business logo"><?php }else{?><span class="mark">T</span><?php }?><span><?=e($biz)?><small>PRINTING MADE EASY</small></span></a><nav><a href="portal.php">Home</a><a href="portal.php?view=track">Track Order</a><?php if(!empty($_SESSION['customer_account_id'])){?><a href="portal.php?view=dashboard">My Orders</a><a class="navbtn" href="portal.php?logout=1">Sign out</a><?php }else{?><a href="portal.php?view=login">Sign in</a><a class="navbtn" href="portal.php?view=register">Create Account</a><?php }?></nav></header>
<main><?php if($flash){?><div class="notice <?=e($flash['type'])?>"><?=e($flash['msg'])?></div><?php }
if($view==='home'){?><section class="hero"><div class="hero-copy"><span class="kicker">YOUR CREATIVE PRINTING PARTNER</span><h1>Ideas that deserve<br><em>to be printed.</em></h1><p>From everyday documents to eye-catching tarpaulins and stickers, bring your ideas to life with TINTECH PRINTING SERVICES.</p><div class="actions"><a class="btn light" href="portal.php?view=register">Order Now <b>→</b></a><a class="btn outline" href="portal.php?view=track">Track an Order</a></div><div class="trust"><span>✓ Easy online ordering</span><span>✓ Track every update</span><span>✓ Local printing support</span></div></div><div class="hero-art"><div class="art-card art-main"><div class="paper"><span>TINTECH</span><b>MAKE IT<br>STAND OUT.</b><i>PRINT • CREATE • INSPIRE</i></div></div><div class="float f1">✦ Quality Prints</div><div class="float f2">↗ Order Tracking</div></div></section><section class="services"><div class="section-head"><span class="kicker">WHAT WE PRINT</span><h2>Print services for every idea</h2><p>Choose a service and tell us what you need. We’ll confirm the details and quotation.</p></div><div class="service-grid"><article><b>01</b><div class="svc-icon">▤</div><h3>Documents & Paper</h3><p>Documents, forms, flyers and other paper printing.</p></article><article><b>02</b><div class="svc-icon">▧</div><h3>Photo Printing</h3><p>Photo prints for keepsakes, IDs and everyday needs.</p></article><article><b>03</b><div class="svc-icon">▱</div><h3>Tarpaulin</h3><p>Promotional banners, event signage and displays.</p></article><article><b>04</b><div class="svc-icon">✳</div><h3>Stickers</h3><p>Custom sticker printing for labels and branding.</p></article></div></section><section class="steps"><div><span class="kicker">SIMPLE PROCESS</span><h2>From order to pickup,<br>stay in the loop.</h2></div><div class="step-list"><p><b>1</b><span><strong>Create your account</strong><small>Save your contact details for faster orders.</small></span></p><p><b>2</b><span><strong>Send your print request</strong><small>Describe your project and quantity.</small></span></p><p><b>3</b><span><strong>Follow every update</strong><small>See each status change in your order timeline.</small></span></p></div></section><?php }
elseif($view==='register'){?><section class="auth-wrap"><div class="auth-aside"><span class="kicker">WELCOME TO TINTECH</span><h1>Your prints,<br>one tap away.</h1><p>Create an account to order faster and keep all your printing requests in one place.</p></div><form class="form-card" method="post"><h2>Create customer account</h2><p>Register once. Use your profile for every order. A mobile number may be shared by multiple customers.</p><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="register"><label>Full name<input name="name" required autocomplete="name"></label><label>Mobile number<input name="phone" required autocomplete="tel"></label><label>Email address<input type="email" name="email" required autocomplete="email"></label><label>Complete address<textarea name="address" rows="2" autocomplete="street-address"></textarea></label><label>Password <small>(minimum 8 characters)</small><input type="password" name="password" minlength="8" required autocomplete="new-password"></label><button class="btn primary full">Create Account →</button><p class="form-foot">Already registered? <a href="portal.php?view=login">Sign in</a></p></form></section><?php }
elseif($view==='login'){?><section class="auth-wrap"><div class="auth-aside"><span class="kicker">CUSTOMER PORTAL</span><h1>Welcome<br>back.</h1><p>Sign in to place a new order or follow your existing print jobs.</p></div><form class="form-card" method="post"><h2>Customer sign in</h2><p>Access your TINTECH account.</p><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="login"><label>Email address<input type="email" name="email" required autocomplete="email"></label><label>Password<input type="password" name="password" required autocomplete="current-password"></label><div class="form-inline-help"><a href="portal.php?view=forgot">Forgot password?</a></div><button class="btn primary full">Sign In →</button><p class="form-foot">New to TINTECH? <a href="portal.php?view=register">Create an account</a></p></form></section><?php }
elseif($view==='forgot'){?><section class="auth-wrap single-auth"><div class="auth-aside"><span class="kicker">ACCOUNT RECOVERY</span><h1>Let's get you<br>back in.</h1><p>We’ll send a secure password reset link to the email address registered to your customer account.</p></div><form class="form-card" method="post"><h2>Forgot password</h2><p>Enter the email address used when creating your account.</p><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="forgot_password"><label>Email address<input type="email" name="email" required autocomplete="email"></label><button class="btn primary full">Send Reset Link →</button><p class="form-foot"><a href="portal.php?view=login">Back to sign in</a></p></form></section><?php }
    elseif($view==='reset'){$resetToken=(string)($_GET['token']??'');$validReset=$portalResetTableReady?cp_find_reset($p,$resetToken):null;?><section class="auth-wrap single-auth"><div class="auth-aside"><span class="kicker">SECURE PASSWORD RESET</span><h1>Choose a<br>new password.</h1><p>Your reset link is single-use and expires 30 minutes after it was requested.</p></div><?php if($validReset){?><form class="form-card" method="post"><h2>Create a new password</h2><p>Use at least 8 characters.</p><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="reset_password"><input type="hidden" name="token" value="<?=e($resetToken)?>"><label>New password<input type="password" name="password" minlength="8" required autocomplete="new-password"></label><label>Confirm new password<input type="password" name="confirm_password" minlength="8" required autocomplete="new-password"></label><button class="btn primary full">Save New Password →</button></form><?php }else{?><div class="form-card"><h2>Reset link unavailable</h2><p>This link is invalid, expired, or has already been used. Request a new password reset link.</p><a class="btn primary full" href="portal.php?view=forgot">Request New Link</a></div><?php }?></section><?php }
    elseif($view==='dashboard'){cp_auth();$s=$p->prepare('SELECT * FROM online_orders WHERE customer_id=? ORDER BY id DESC');$s->execute([$_SESSION['customer_id']]);$orders=$s->fetchAll();?><section class="dash-head"><div><span class="kicker">CUSTOMER SPACE</span><h1>Hello, <?=e($_SESSION['customer_name'])?> 👋</h1><p>Manage your printing requests and follow their progress.</p></div><a class="btn primary" href="portal.php?view=new-order">＋ New Order</a></section><div class="order-list"><?php if(!$orders){?><div class="empty-card"><div>▤</div><h2>No orders yet</h2><p>Your submitted orders will appear here.</p><a class="btn primary" href="portal.php?view=new-order">Place your first order</a></div><?php }foreach($orders as $o){?><a class="order-card" href="portal.php?view=track&code=<?=e(urlencode($o['tracking_code']))?>"><div><small><?=e($o['tracking_code'])?> · <?=e(date('M d, Y',strtotime($o['created_at'])))?></small><h3><?=e($o['service_type'])?></h3><p><?=e($o['order_details'])?></p></div><span class="status"><?=e($o['status'])?></span><b>View tracking →</b></a><?php }?></div><?php }
elseif($view==='new-order'){cp_auth();?><section class="page-head"><span class="kicker">START A PRINT JOB</span><h1>Place a new order</h1><p>Send your requirements. TINTECH will review and confirm your quotation.</p></section><form class="form-card order-form" method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="place_order"><div class="two"><label>Customer name<input value="<?=e($_SESSION['customer_name'])?>" disabled></label><label>Mobile number<input name="phone" required value="<?=e(($p->query('SELECT phone FROM customers WHERE id='.(int)$_SESSION['customer_id'])->fetchColumn())?:'')?>"></label></div><label>Pickup / delivery address<input name="address" value="<?=e(($p->query('SELECT address FROM customers WHERE id='.(int)$_SESSION['customer_id'])->fetchColumn())?:'')?>"></label><div class="two"><label>Printing service<select name="service_type"><option>PAPER</option><option>PICTURE</option><option>TARPAULIN</option><option>STICKER</option><option>OTHER</option></select></label><label>Quantity<input type="number" name="quantity" min="0.01" step="0.01" value="1" required></label></div><label>Order details, size & instructions<textarea name="order_details" rows="5" placeholder="Example: 3ft x 5ft tarpaulin, full color, event title..." required></textarea></label><button class="btn primary">Submit Printing Request →</button><small class="muted">Your order is a request. Final price and schedule will be confirmed by TINTECH.</small></form><?php }
elseif($view==='track'){cp_auth();$code=trim($_GET['code']??'');$o=null;if($code!==''){$s=$p->prepare('SELECT * FROM online_orders WHERE tracking_code=? AND customer_id=?');$s->execute([$code,$_SESSION['customer_id']]);$o=$s->fetch();}if($o){$s=$p->prepare('SELECT * FROM online_order_events WHERE online_order_id=? ORDER BY created_at,id');$s->execute([$o['id']]);$events=$s->fetchAll();if(!$events){$events=[['status'=>$o['status'],'note'=>'Current order status','created_at'=>$o['updated_at']]];}}?><section class="page-head"><span class="kicker">LIVE ORDER UPDATES</span><h1>Order tracking</h1><p>Every important step, recorded in your order timeline.</p></section><?php if(!$o){?><div class="empty-card"><h2><?=e($code!==''?'Order not found':'Select an order to track')?></h2><p>Open an order from your account dashboard to view its timeline.</p><a class="btn primary" href="portal.php?view=dashboard">My Orders</a></div><?php }else{?><div class="track-card"><div class="track-top"><div><small>TRACKING NUMBER</small><h2><?=e($o['tracking_code'])?></h2><p><?=e($o['service_type'])?> · Qty <?=e($o['quantity'])?></p></div><span class="status big"><?=e($o['status'])?></span></div><div class="timeline"><?php foreach($events as $i=>$ev){?><div class="event"><span class="dot"></span><div><strong><?=e($ev['status'])?></strong><p><?=e($ev['note']?:'Order status updated.')?></p><small><?=e(date('M d, Y · h:i A',strtotime($ev['created_at'])))?> (Philippine Time)</small></div></div><?php }?></div><?php if(in_array(($o['payment_status']??''),['Payment Due','Rejected'],true) && (float)($o['approved_amount']??0)>0){?><section class="payment-panel"><h3>GCash Payment Required</h3><p>Approved amount: <strong><?=money($o['approved_amount'])?></strong></p><?php if(!empty($paymentSettings['gcash_qr_path'])){?><img class="gcash-qr" src="<?=e($paymentSettings['gcash_qr_path'])?>" alt="GCash QR Code"><?php }?><p><b>Account name:</b> <?=e($paymentSettings['gcash_name']??'')?> <br><b>GCash number:</b> <?=e($paymentSettings['gcash_number']??'')?> </p><?php if(!empty($o['payment_rejection_note'])){?><p class="notice error">Previous submission: <?=e($o['payment_rejection_note'])?></p><?php }?><p class="muted">Pay the exact amount, then upload your GCash receipt screenshot and reference number. Production will not start until TINTECH verifies your payment.</p><form method="post" enctype="multipart/form-data" class="payment-form"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="submit_payment"><input type="hidden" name="order_id" value="<?=(int)$o['id']?>"><label>GCash Reference Number<input name="payment_reference" required maxlength="120"></label><label>Payment screenshot<input type="file" name="payment_proof" accept="image/png,image/jpeg,image/webp" required></label><button class="btn primary">Submit Payment Proof</button></form></section><?php }elseif(($o['payment_status']??'')==='For Verification'){?><div class="payment-panel"><h3>Payment submitted · For Verification</h3><p>Reference: <?=e($o['payment_reference']??'')?>. Please wait while TINTECH checks your receipt.</p><?php if(!empty($o['payment_proof'])){?><a target="_blank" href="payment_proof.php?id=<?=(int)$o['id']?>">View submitted screenshot</a><?php }?></div><?php }elseif(($o['payment_status']??'')==='Rejected'){?><div class="payment-panel rejected"><h3>Payment proof needs correction</h3><p><?=e($o['payment_rejection_note']??'Please contact customer service.')?></p></div><?php }elseif(($o['payment_status']??'')==='Paid'){?><div class="payment-panel paid"><h3>✓ Payment verified</h3><p>Your payment is confirmed. Your request can now proceed to production scheduling.</p></div><?php }?><?php if($o['job_order_id']){$s=$p->prepare('SELECT job_no,status,due_date FROM job_orders WHERE id=?');$s->execute([$o['job_order_id']]);$j=$s->fetch();if($j){?><div class="job-info"><b>Production job: <?=e($j['job_no'])?></b><span><?=e($j['status'])?><?= $j['due_date']?' · Target '.e(date('M d, Y',strtotime($j['due_date']))):''?></span><a href="index.php?page=job_print&id=<?= (int)$o['job_order_id']?>"> </a></div><?php } }?></div><?php }}
else{http_response_code(404);?><div class="empty-card"><h2>Page not found</h2><a href="portal.php">Return home</a></div><?php }?></main><div id="tintech-chat" class="chat-widget"><button id="chat-toggle" class="chat-fab" aria-label="Open AI customer service">✦</button><section id="chat-panel" class="chat-panel" hidden><header><div><b>TINTECH Customer Service</b><small>AI Assistant · Ask us anything</small></div><button type="button" id="chat-close">×</button></header><div id="chat-messages" class="chat-messages"><div class="chat-bubble bot">Hello! Welcome to TINTECH. How can I help with your printing request today?</div></div><form id="chat-form"><input id="chat-input" maxlength="1000" placeholder="Type your message..." required><button>Send</button></form></section></div><footer><b><?=e($biz)?></b><span><?=e($settings['address']??'')?> <?=e($settings['phone']??'')?></span><small>© <?=date('Y')?> TINTECH PRINTING SERVICES · Customer Portal</small></footer><script>if('serviceWorker'in navigator){window.addEventListener('load',()=>navigator.serviceWorker.register('sw.js').catch(()=>{}));}</script><script>const chatToggle=document.getElementById('chat-toggle'),chatPanel=document.getElementById('chat-panel'),chatClose=document.getElementById('chat-close'),chatForm=document.getElementById('chat-form'),chatInput=document.getElementById('chat-input'),chatMessages=document.getElementById('chat-messages');chatToggle.onclick=()=>{chatPanel.hidden=!chatPanel.hidden;chatInput.focus()};chatClose.onclick=()=>chatPanel.hidden=true;function chatBubble(text,who){const d=document.createElement('div');d.className='chat-bubble '+who;d.textContent=text;chatMessages.appendChild(d);chatMessages.scrollTop=chatMessages.scrollHeight;return d}chatForm.onsubmit=async ev=>{ev.preventDefault();const msg=chatInput.value.trim();if(!msg)return;chatBubble(msg,'user');chatInput.value='';const wait=chatBubble('Thinking...','bot');try{const r=await fetch('customer_ai.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({message:msg,csrf:<?=json_encode(csrf())?>})});const j=await r.json();wait.textContent=j.reply||j.error||'Sorry, I could not answer right now.'}catch(e){wait.textContent='Sorry, connection problem. Please contact TINTECH staff.'}};</script></body></html>
