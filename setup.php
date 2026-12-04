<?php
require __DIR__.'/config.php';
ini_set('log_errors', '1');
ini_set('display_errors', '0');
try {
// InfinityFree requires databases to be created in its control panel. Connect only to the existing database.
$pdo = db();
$phoneUniqueRemaining = [];
$phoneMigrationWarning = '';
tintech_smtp_install($pdo); // Creates only the SMTP configuration table; existing business data is untouched.

$tables = [
"CREATE TABLE IF NOT EXISTS users(id INT AUTO_INCREMENT PRIMARY KEY, username VARCHAR(60) UNIQUE NOT NULL, password VARCHAR(255) NOT NULL, full_name VARCHAR(120) NOT NULL, role ENUM('admin','cashier') DEFAULT 'cashier', hourly_rate DECIMAL(12,2) NOT NULL DEFAULT 0, overtime_rate DECIMAL(12,2) NOT NULL DEFAULT 0, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)",
"CREATE TABLE IF NOT EXISTS settings(id INT PRIMARY KEY DEFAULT 1,business_name VARCHAR(150) NOT NULL DEFAULT 'TINTECH PRINTING SERVICES',address VARCHAR(255) DEFAULT '',phone VARCHAR(80) DEFAULT '',email VARCHAR(120) DEFAULT '',currency VARCHAR(10) DEFAULT 'PHP',low_stock INT DEFAULT 5,theme VARCHAR(30) NOT NULL DEFAULT 'light',receipt_format VARCHAR(10) NOT NULL DEFAULT '80mm',logo_path VARCHAR(255) NULL,standard_work_hours DECIMAL(4,2) NOT NULL DEFAULT 8,quotation_show_logo TINYINT(1) NOT NULL DEFAULT 1,quotation_header_note VARCHAR(255) NULL,billing_show_logo TINYINT(1) NOT NULL DEFAULT 1,quotation_approved_by VARCHAR(180) NULL,quotation_approver_position VARCHAR(180) NULL,quotation_approver_company VARCHAR(180) NULL,logo_data LONGBLOB NULL,logo_mime VARCHAR(50) NULL,logo_updated_at DATETIME NULL)",
"CREATE TABLE IF NOT EXISTS customers(id INT AUTO_INCREMENT PRIMARY KEY,name VARCHAR(150) NOT NULL,phone VARCHAR(80),email VARCHAR(120),address TEXT,created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)",
"CREATE TABLE IF NOT EXISTS products(id INT AUTO_INCREMENT PRIMARY KEY,category VARCHAR(80) NOT NULL,name VARCHAR(150) NOT NULL,unit VARCHAR(30) DEFAULT 'pcs',price DECIMAL(12,2) NOT NULL DEFAULT 0,cost DECIMAL(12,2) NOT NULL DEFAULT 0,stock DECIMAL(12,2) NOT NULL DEFAULT 0,low_stock INT DEFAULT 5,pricing_mode ENUM('fixed','sqft') NOT NULL DEFAULT 'fixed',active TINYINT DEFAULT 1,created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)",
"CREATE TABLE IF NOT EXISTS product_categories(id INT AUTO_INCREMENT PRIMARY KEY,name VARCHAR(80) NOT NULL,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,UNIQUE KEY uq_product_categories_name(name)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
"CREATE TABLE IF NOT EXISTS sales(id INT AUTO_INCREMENT PRIMARY KEY,receipt_no VARCHAR(40) UNIQUE NOT NULL,customer_id INT NULL,customer_type VARCHAR(20) NOT NULL DEFAULT 'Walk-in',user_id INT NOT NULL,subtotal DECIMAL(12,2) NOT NULL,discount DECIMAL(12,2) DEFAULT 0,total DECIMAL(12,2) NOT NULL,paid DECIMAL(12,2) NOT NULL,change_amount DECIMAL(12,2) DEFAULT 0,payment_method VARCHAR(30) DEFAULT 'Cash',status ENUM('Completed','Voided') NOT NULL DEFAULT 'Completed',void_reason VARCHAR(255) NULL,voided_at DATETIME NULL,created_at DATETIME NOT NULL,FOREIGN KEY(customer_id) REFERENCES customers(id) ON DELETE SET NULL,FOREIGN KEY(user_id) REFERENCES users(id))",
"CREATE TABLE IF NOT EXISTS sale_items(id INT AUTO_INCREMENT PRIMARY KEY,sale_id INT NOT NULL,product_id INT NULL,item_name VARCHAR(150) NOT NULL,description VARCHAR(255) NULL,qty DECIMAL(12,2) NOT NULL,price DECIMAL(12,2) NOT NULL,line_total DECIMAL(12,2) NOT NULL,FOREIGN KEY(sale_id) REFERENCES sales(id) ON DELETE CASCADE,FOREIGN KEY(product_id) REFERENCES products(id) ON DELETE SET NULL)",
"CREATE TABLE IF NOT EXISTS expenses(id INT AUTO_INCREMENT PRIMARY KEY,category VARCHAR(100) NOT NULL,description VARCHAR(255),amount DECIMAL(12,2) NOT NULL,expense_date DATE NOT NULL,source_of_funds VARCHAR(30) NOT NULL DEFAULT 'Cash on Hand',staff_id INT NULL,created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)",
"CREATE TABLE IF NOT EXISTS job_orders(id INT AUTO_INCREMENT PRIMARY KEY,job_no VARCHAR(40) UNIQUE NOT NULL,tracking_token VARCHAR(64) NULL UNIQUE,customer_id INT NULL,title VARCHAR(180) NOT NULL,description TEXT,quantity DECIMAL(12,2) DEFAULT 1,subtotal DECIMAL(12,2) NOT NULL DEFAULT 0,discount DECIMAL(12,2) NOT NULL DEFAULT 0,total DECIMAL(12,2) NOT NULL,down_payment DECIMAL(12,2) DEFAULT 0,down_payment_date DATE NULL,payment_method VARCHAR(30) NULL,notes TEXT NULL,paid_total DECIMAL(12,2) DEFAULT 0,balance DECIMAL(12,2) NOT NULL,status ENUM('Pending','In Progress','For Pickup','Completed','Cancelled') DEFAULT 'Pending',voided_at DATETIME NULL,due_date DATE NULL,created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,FOREIGN KEY(customer_id) REFERENCES customers(id) ON DELETE SET NULL)",
"CREATE TABLE IF NOT EXISTS job_order_items(id INT AUTO_INCREMENT PRIMARY KEY,job_order_id INT NOT NULL,product_id INT NULL,item_name VARCHAR(180) NOT NULL,description VARCHAR(255) NULL,qty DECIMAL(12,2) NOT NULL DEFAULT 1,unit_price DECIMAL(12,2) NOT NULL DEFAULT 0,line_total DECIMAL(12,2) NOT NULL DEFAULT 0,FOREIGN KEY(job_order_id) REFERENCES job_orders(id) ON DELETE CASCADE,FOREIGN KEY(product_id) REFERENCES products(id) ON DELETE SET NULL)",
"CREATE TABLE IF NOT EXISTS attendance(id INT AUTO_INCREMENT PRIMARY KEY,user_id INT NULL,staff_name VARCHAR(120) NOT NULL,work_date DATE NOT NULL,time_in TIME NULL,time_out TIME NULL,morning_in TIME NULL,morning_out TIME NULL,afternoon_in TIME NULL,afternoon_out TIME NULL,overtime_in TIME NULL,overtime_out TIME NULL,hourly_rate DECIMAL(12,2) NOT NULL DEFAULT 0,overtime_rate DECIMAL(12,2) NOT NULL DEFAULT 0,hours_worked DECIMAL(8,2) NOT NULL DEFAULT 0,salary_amount DECIMAL(12,2) NOT NULL DEFAULT 0,status ENUM('Present','Late','Absent','Half Day','Leave') DEFAULT 'Present',notes VARCHAR(255),UNIQUE KEY staff_day(staff_name,work_date))",
"CREATE TABLE IF NOT EXISTS marketing(id INT AUTO_INCREMENT PRIMARY KEY,title VARCHAR(180) NOT NULL,channel VARCHAR(80) DEFAULT 'Facebook',campaign_date DATE NULL,budget DECIMAL(12,2) DEFAULT 0,status VARCHAR(40) DEFAULT 'Draft',notes TEXT,created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)",
"CREATE TABLE IF NOT EXISTS quotations(id INT AUTO_INCREMENT PRIMARY KEY,quote_no VARCHAR(40) NOT NULL UNIQUE,client_name VARCHAR(180) NOT NULL,address TEXT,purchase_order_number VARCHAR(100),project_type VARCHAR(150) NOT NULL,subtotal DECIMAL(12,2) NOT NULL DEFAULT 0,discount DECIMAL(12,2) NOT NULL DEFAULT 0,discount_mode VARCHAR(10) NOT NULL DEFAULT 'amount',discount_value DECIMAL(12,2) NOT NULL DEFAULT 0,amount DECIMAL(12,2) NOT NULL DEFAULT 0,approval_status VARCHAR(20) NOT NULL DEFAULT 'Pending',bank_type VARCHAR(100),bank_name VARCHAR(180),bank_account VARCHAR(100),validity VARCHAR(120),custom_message TEXT,created_by INT NULL,created_at DATETIME NOT NULL,FOREIGN KEY(created_by) REFERENCES users(id) ON DELETE SET NULL)",
"CREATE TABLE IF NOT EXISTS quotation_items(id INT AUTO_INCREMENT PRIMARY KEY,quotation_id INT NOT NULL,product_id INT NULL,item_name VARCHAR(180) NOT NULL,description VARCHAR(255) NULL,qty DECIMAL(12,2) NOT NULL DEFAULT 1,price DECIMAL(12,2) NOT NULL DEFAULT 0,width_ft DECIMAL(10,2) NULL,height_ft DECIMAL(10,2) NULL,line_total DECIMAL(12,2) NOT NULL DEFAULT 0,FOREIGN KEY(quotation_id) REFERENCES quotations(id) ON DELETE CASCADE,FOREIGN KEY(product_id) REFERENCES products(id) ON DELETE SET NULL)",
"CREATE TABLE IF NOT EXISTS online_orders(id INT AUTO_INCREMENT PRIMARY KEY,tracking_code VARCHAR(40) NOT NULL UNIQUE,customer_name VARCHAR(180) NOT NULL,phone VARCHAR(80) NOT NULL,address TEXT,service_type VARCHAR(80) NOT NULL,order_details TEXT NOT NULL,quantity DECIMAL(12,2) NOT NULL DEFAULT 1,status VARCHAR(30) NOT NULL DEFAULT 'Received',job_order_id INT NULL,created_at DATETIME NOT NULL,updated_at DATETIME NOT NULL,INDEX(status),INDEX(job_order_id))",
"CREATE TABLE IF NOT EXISTS staff_shift_presets(id INT AUTO_INCREMENT PRIMARY KEY,user_id INT NOT NULL,shift_name ENUM('morning','afternoon','overtime') NOT NULL,time_in TIME NULL,time_out TIME NULL,updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,UNIQUE KEY staff_shift(user_id,shift_name),FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE)",
"CREATE TABLE IF NOT EXISTS billing_statements (id INT AUTO_INCREMENT PRIMARY KEY,statement_no VARCHAR(40) NOT NULL UNIQUE,customer_name VARCHAR(180) NOT NULL,phone VARCHAR(80) NULL,address TEXT NULL,statement_date DATE NOT NULL,subtotal DECIMAL(12,2) NOT NULL DEFAULT 0,discount DECIMAL(12,2) NOT NULL DEFAULT 0,total DECIMAL(12,2) NOT NULL DEFAULT 0,down_payment DECIMAL(12,2) NOT NULL DEFAULT 0,down_payment_date DATE NULL,down_payment_method VARCHAR(30) NULL,balance DECIMAL(12,2) NOT NULL DEFAULT 0,notes TEXT NULL,created_by INT NULL,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,INDEX(statement_date),INDEX(customer_name)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
"CREATE TABLE IF NOT EXISTS billing_statement_items (id INT AUTO_INCREMENT PRIMARY KEY,billing_statement_id INT NOT NULL,item_name VARCHAR(180) NOT NULL,description VARCHAR(255) NULL,qty DECIMAL(12,2) NOT NULL DEFAULT 1,unit_price DECIMAL(12,2) NOT NULL DEFAULT 0,line_total DECIMAL(12,2) NOT NULL DEFAULT 0,INDEX(billing_statement_id),CONSTRAINT fk_billing_statement_items_header FOREIGN KEY (billing_statement_id) REFERENCES billing_statements(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
];
foreach ($tables as $sql) $pdo->exec($sql);
$pdo->exec("INSERT IGNORE INTO product_categories(name) SELECT DISTINCT TRIM(category) FROM products WHERE TRIM(COALESCE(category,''))<>''");
// Customer portal: additive schema upgrades; existing records are preserved.
$pdo->exec("CREATE TABLE IF NOT EXISTS customer_accounts (id INT AUTO_INCREMENT PRIMARY KEY, customer_id INT NOT NULL UNIQUE, email VARCHAR(190) NOT NULL UNIQUE, password_hash VARCHAR(255) NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, last_login DATETIME NULL, FOREIGN KEY(customer_id) REFERENCES customers(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$pdo->exec("CREATE TABLE IF NOT EXISTS online_order_events (id BIGINT AUTO_INCREMENT PRIMARY KEY, online_order_id INT NOT NULL, status VARCHAR(40) NOT NULL, note VARCHAR(255) NULL, created_at DATETIME NOT NULL, INDEX(online_order_id,created_at), FOREIGN KEY(online_order_id) REFERENCES online_orders(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$pdo->exec("CREATE TABLE IF NOT EXISTS portal_payment_settings(id INT PRIMARY KEY DEFAULT 1,gcash_name VARCHAR(160) NULL,gcash_number VARCHAR(40) NULL,gcash_qr_path VARCHAR(255) NULL,updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$pdo->exec("INSERT IGNORE INTO portal_payment_settings(id) VALUES(1)");
$pdo->exec("CREATE TABLE IF NOT EXISTS customer_password_resets (id BIGINT AUTO_INCREMENT PRIMARY KEY, customer_account_id INT NOT NULL, token_hash CHAR(64) NOT NULL UNIQUE, expires_at DATETIME NOT NULL, used_at DATETIME NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, INDEX idx_customer_reset_account (customer_account_id,created_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
foreach ([['online_orders','approved_amount',"DECIMAL(12,2) NULL"],['online_orders','payment_status',"VARCHAR(30) NOT NULL DEFAULT 'Not Required'"],['online_orders','payment_reference',"VARCHAR(120) NULL"],['online_orders','payment_proof',"VARCHAR(255) NULL"],['online_orders','payment_submitted_at',"DATETIME NULL"],['online_orders','payment_verified_at',"DATETIME NULL"],['online_orders','payment_rejection_note',"VARCHAR(255) NULL"]] as [$t,$c,$d]) addColumnIfMissing($pdo,$t,$c,$d);

$pdo->exec("CREATE TABLE IF NOT EXISTS gcash_settings(id INT PRIMARY KEY DEFAULT 1,opening_balance DECIMAL(12,2) NOT NULL DEFAULT 0,updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP)");
$pdo->exec("CREATE TABLE IF NOT EXISTS gcash_transactions(id INT AUTO_INCREMENT PRIMARY KEY,transaction_type ENUM('Cash In','Cash Out','Adjustment') NOT NULL,amount DECIMAL(12,2) NOT NULL,reference_no VARCHAR(120) NULL,note VARCHAR(255) NULL,expense_id INT NULL,created_by INT NULL,transaction_date DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,FOREIGN KEY(created_by) REFERENCES users(id) ON DELETE SET NULL,UNIQUE KEY uq_expense_id(expense_id),INDEX(transaction_date))");
$pdo->exec("CREATE TABLE IF NOT EXISTS payroll_payments(id INT AUTO_INCREMENT PRIMARY KEY,user_id INT NOT NULL,staff_name VARCHAR(120) NOT NULL,period_start DATE NOT NULL,period_end DATE NOT NULL,amount DECIMAL(12,2) NOT NULL,source_of_funds VARCHAR(30) NOT NULL,payment_date DATE NOT NULL,expense_id INT NULL,created_by INT NULL,created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,UNIQUE KEY payroll_period_unique(user_id,period_start,period_end),INDEX(payment_date)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$pdo->exec("INSERT IGNORE INTO gcash_settings(id,opening_balance) VALUES(1,0)");
$pdo->exec("CREATE TABLE IF NOT EXISTS bank_settings(id INT PRIMARY KEY DEFAULT 1,opening_balance DECIMAL(12,2) NOT NULL DEFAULT 0,updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP)");
$pdo->exec("CREATE TABLE IF NOT EXISTS bank_transactions(id INT AUTO_INCREMENT PRIMARY KEY,transaction_type ENUM('Cash In','Cash Out','Adjustment') NOT NULL,amount DECIMAL(12,2) NOT NULL,reference_no VARCHAR(120) NULL,note VARCHAR(255) NULL,expense_id INT NULL,created_by INT NULL,transaction_date DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,FOREIGN KEY(created_by) REFERENCES users(id) ON DELETE SET NULL,UNIQUE KEY uq_expense_id(expense_id),INDEX(transaction_date))");
$pdo->exec("INSERT IGNORE INTO bank_settings(id,opening_balance) VALUES(1,0)");

$pdo->exec("CREATE TABLE IF NOT EXISTS ai_agent_settings (id INT PRIMARY KEY DEFAULT 1, provider VARCHAR(20) NOT NULL DEFAULT 'gemini', api_key TEXT NULL, model VARCHAR(120) NOT NULL DEFAULT 'gemini-3.5-flash-lite', updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP)");
$pdo->exec("INSERT IGNORE INTO ai_agent_settings(id,provider,model) VALUES(1,'gemini','gemini-3.5-flash-lite')");
$pdo->exec("CREATE TABLE IF NOT EXISTS ai_prospects (id INT AUTO_INCREMENT PRIMARY KEY, business_name VARCHAR(180) NOT NULL, contact_person VARCHAR(150) NULL, phone VARCHAR(80) NULL, email VARCHAR(150) NULL, address VARCHAR(255) NULL, industry VARCHAR(100) NULL, printing_need VARCHAR(255) NULL, source VARCHAR(100) NULL, status ENUM('New Lead','Contacted','Quoted','Won','Lost') NOT NULL DEFAULT 'New Lead', next_followup DATE NULL, notes TEXT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, INDEX(status), INDEX(next_followup))");

function addColumnIfMissing(PDO $pdo, string $table, string $column, string $definition): void {
    $st = $pdo->prepare("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?");
    $st->execute([$table,$column]);
    if (!(int)$st->fetchColumn()) $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$column` $definition");
}
$migrations = [
    ['settings','theme',"VARCHAR(30) NOT NULL DEFAULT 'light'"], ['settings','receipt_format',"VARCHAR(10) NOT NULL DEFAULT '80mm'"], ['settings','logo_path',"VARCHAR(255) NULL"], ['settings','standard_work_hours',"DECIMAL(4,2) NOT NULL DEFAULT 8"], ['settings','quotation_show_logo',"TINYINT(1) NOT NULL DEFAULT 0"], ['settings','quotation_header_note',"VARCHAR(255) NULL"], ['settings','billing_show_logo',"TINYINT(1) NOT NULL DEFAULT 1"], ['settings','quotation_approved_by',"VARCHAR(180) NULL"], ['settings','quotation_approver_position',"VARCHAR(180) NULL"], ['settings','quotation_approver_company',"VARCHAR(180) NULL"], ['settings','logo_data',"LONGBLOB NULL"], ['settings','logo_mime',"VARCHAR(50) NULL"], ['settings','logo_updated_at',"DATETIME NULL"],
    ['users','hourly_rate',"DECIMAL(12,2) NOT NULL DEFAULT 0"], ['users','overtime_rate',"DECIMAL(12,2) NOT NULL DEFAULT 0"],
    ['products','pricing_mode',"ENUM('fixed','sqft') NOT NULL DEFAULT 'fixed'"],
    ['sales','customer_type',"VARCHAR(20) NOT NULL DEFAULT 'Walk-in'"], ['sales','status',"ENUM('Completed','Voided') NOT NULL DEFAULT 'Completed'"],
    ['sales','void_reason',"VARCHAR(255) NULL"], ['sales','voided_at',"DATETIME NULL"],
    ['sale_items','description',"VARCHAR(255) NULL"],
    ['job_orders','paid_total',"DECIMAL(12,2) NOT NULL DEFAULT 0"], ['job_orders','subtotal',"DECIMAL(12,2) NOT NULL DEFAULT 0"], ['job_orders','discount',"DECIMAL(12,2) NOT NULL DEFAULT 0"], ['job_orders','down_payment_date',"DATE NULL"], ['job_orders','payment_method',"VARCHAR(30) NULL"], ['job_orders','notes',"TEXT NULL"],
    ['job_orders','voided_at',"DATETIME NULL"],
    ['attendance','user_id',"INT NULL"], ['attendance','morning_in',"TIME NULL"], ['attendance','morning_out',"TIME NULL"], ['attendance','afternoon_in',"TIME NULL"], ['attendance','afternoon_out',"TIME NULL"], ['attendance','overtime_in',"TIME NULL"], ['attendance','overtime_out',"TIME NULL"], ['attendance','overtime_rate',"DECIMAL(12,2) NOT NULL DEFAULT 0"], ['attendance','hourly_rate',"DECIMAL(12,2) NOT NULL DEFAULT 0"],
    ['attendance','hours_worked',"DECIMAL(8,2) NOT NULL DEFAULT 0"], ['attendance','salary_amount',"DECIMAL(12,2) NOT NULL DEFAULT 0"], ['attendance','voided_at',"DATETIME NULL"], ['attendance','deduction',"DECIMAL(12,2) NOT NULL DEFAULT 0"], ['attendance','void_reason',"VARCHAR(255) NULL"], ['expenses','staff_id',"INT NULL"], ['expenses','source_of_funds',"VARCHAR(30) NOT NULL DEFAULT 'Cash on Hand'"], ['gcash_transactions','expense_id',"INT NULL"], ['bank_transactions','expense_id',"INT NULL"], ['quotations','subtotal',"DECIMAL(12,2) NOT NULL DEFAULT 0"], ['quotations','discount',"DECIMAL(12,2) NOT NULL DEFAULT 0"], ['quotations','discount_mode',"VARCHAR(10) NOT NULL DEFAULT 'amount'"], ['quotations','discount_value',"DECIMAL(12,2) NOT NULL DEFAULT 0"], ['quotations','approval_status',"VARCHAR(20) NOT NULL DEFAULT 'Pending'"], ['quotations','voided_at',"DATETIME NULL"], ['quotations','void_reason',"VARCHAR(255) NULL"], ['quotations','prepared_by',"VARCHAR(180) NULL"], ['quotation_items','width_ft',"DECIMAL(10,2) NULL"], ['quotation_items','height_ft',"DECIMAL(10,2) NULL"],
    ['online_orders','customer_id',"INT NULL"], ['customer_accounts','customer_id',"INT NULL"]
];
foreach ($migrations as [$t,$c,$d]) addColumnIfMissing($pdo,$t,$c,$d);
// Phone numbers are contact details, not unique customer identifiers.
// Use SHOW INDEX (supported on shared hosts) and remove every non-primary UNIQUE index containing phone.
try {
    $indexRows=$pdo->query('SHOW INDEX FROM `customers`')->fetchAll(PDO::FETCH_ASSOC);
    $grouped=[];
    foreach($indexRows as $row){
        $key=(string)($row['Key_name']??$row['key_name']??'');
        $col=strtolower((string)($row['Column_name']??$row['column_name']??''));
        $nonUnique=(int)($row['Non_unique']??$row['non_unique']??1);
        if($key===''||$key==='PRIMARY'||$nonUnique!==0)continue;
        $grouped[$key]['columns'][]=$col;
    }
    foreach($grouped as $key=>$meta){
        if(in_array('phone',$meta['columns']??[],true)){
            $safeIndex=str_replace('`','``',$key);
            try{$pdo->exec("ALTER TABLE `customers` DROP INDEX `{$safeIndex}`");}
            catch(Throwable $dropError){$phoneMigrationWarning=$dropError->getMessage();error_log('TINTECH setup could not drop customer phone index '.$key.': '.$dropError->getMessage());}
        }
    }
    $checkRows=$pdo->query('SHOW INDEX FROM `customers`')->fetchAll(PDO::FETCH_ASSOC);
    foreach($checkRows as $row){
        $key=(string)($row['Key_name']??$row['key_name']??'');$col=strtolower((string)($row['Column_name']??$row['column_name']??''));$nonUnique=(int)($row['Non_unique']??$row['non_unique']??1);
        if($key!==''&&$key!=='PRIMARY'&&$nonUnique===0&&$col==='phone'&&!in_array($key,$phoneUniqueRemaining,true))$phoneUniqueRemaining[]=$key;
    }
} catch(Throwable $phoneCheckError) {
    $phoneMigrationWarning=$phoneCheckError->getMessage();
    error_log('TINTECH setup phone-index migration check: '.$phoneCheckError->getMessage());
}
// Repair legacy customer_accounts tables created before email/password fields were introduced.
addColumnIfMissing($pdo,'customer_accounts','email','VARCHAR(190) NULL');
addColumnIfMissing($pdo,'customer_accounts','password_hash','VARCHAR(255) NULL');
addColumnIfMissing($pdo,'customer_accounts','created_at','DATETIME NULL');
addColumnIfMissing($pdo,'customer_accounts','last_login','DATETIME NULL');
$pdo->exec("UPDATE customer_accounts a INNER JOIN customers c ON c.id=a.customer_id SET a.email=LOWER(TRIM(c.email)) WHERE (a.email IS NULL OR a.email='') AND c.email IS NOT NULL AND c.email<>''");
$pdo->exec("UPDATE customer_accounts SET created_at=COALESCE(created_at,NOW())");
$idx = $pdo->prepare("SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='online_orders' AND INDEX_NAME='idx_online_customer'");
$idx->execute();
if (!(int)$idx->fetchColumn()) $pdo->exec("CREATE INDEX idx_online_customer ON online_orders(customer_id)");
$accountCols = $pdo->query("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='customer_accounts'")->fetchAll(PDO::FETCH_COLUMN);
if (in_array('email', $accountCols, true)) {
    $pdo->exec("UPDATE customer_accounts a INNER JOIN customers c ON (CONVERT(c.email USING utf8mb4) COLLATE utf8mb4_unicode_ci) = (CONVERT(a.email USING utf8mb4) COLLATE utf8mb4_unicode_ci) SET a.customer_id=c.id WHERE a.customer_id IS NULL");
}

$pdo->exec("INSERT INTO job_order_items(job_order_id,item_name,description,qty,unit_price,line_total) SELECT j.id,j.title,j.description,j.quantity,(j.total/NULLIF(j.quantity,0)),j.total FROM job_orders j WHERE NOT EXISTS (SELECT 1 FROM job_order_items ji WHERE ji.job_order_id=j.id)");
$pdo->exec('UPDATE quotations SET subtotal=amount WHERE subtotal=0 AND amount>0');
$pdo->exec("ALTER TABLE settings MODIFY theme VARCHAR(30) NOT NULL DEFAULT 'light'");
$pdo->exec("ALTER TABLE users MODIFY role ENUM('admin','cashier','staff') NOT NULL DEFAULT 'cashier'");
$pdo->exec("ALTER TABLE attendance MODIFY status ENUM('Present','Late','Absent','Half Day','Leave','Voided') NOT NULL DEFAULT 'Present'");

$pdo->exec("UPDATE job_orders SET paid_total=down_payment WHERE paid_total=0 AND down_payment>0");
$pdo->exec("INSERT IGNORE INTO settings(id,business_name) VALUES(1,'TINTECH PRINTING SERVICES')");
$count = (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
if (!$count) {
    $st=$pdo->prepare("INSERT INTO users(username,password,full_name,role) VALUES(?,?,?,'admin')");
    $st->execute(['admin',password_hash('admin123',PASSWORD_DEFAULT),'Administrator']);
} else {
    $pdo->exec("UPDATE users SET role='admin' WHERE username='admin' AND role='staff'");
}
} catch (Throwable $e) {
    error_log('TINTECH setup error: '.$e->getMessage());
    http_response_code(500);
    echo '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>TINTECH Setup</title><body style="font:16px Arial;background:#f4f6fb;padding:32px;color:#18243a"><main style="max-width:680px;margin:8vh auto;background:#fff;padding:28px;border-radius:14px;box-shadow:0 12px 40px #18243a18"><h2>TINTECH setup could not finish</h2><p>Hindi nakumpleto ang database update. Siguraduhing nagawa na ang database sa InfinityFree Control Panel → MySQL Databases at tama ang DB_HOST, DB_NAME, DB_USER at DB_PASS sa config.php.</p><p>Walang database na buburahin ng update na ito. Tingnan ang PHP Error Log sa hosting panel para sa eksaktong sanhi.</p><p><a href="portal.php">Open Customer Portal</a> · <a href="index.php">Open Business System</a></p></main></body></html>';
    exit;
}
?>
<!doctype html><html><head><meta charset="utf-8"><title>TINTECH Setup</title><style>body{font:16px Arial;background:#f4f5f8;padding:40px;color:#222}.box{max-width:680px;margin:auto;background:#fff;padding:28px;border-radius:14px}a{color:#d12e7b}.warning{margin:18px 0;padding:14px;background:#fff4e5;border:1px solid #f1cc8b;border-radius:8px;color:#7a4b00}code{display:block;white-space:pre-wrap;background:#fff;padding:10px;border-radius:6px;margin-top:8px}</style></head><body><div class="box"><h2>Installation / Update Complete</h2><p>Database tables and update migrations are ready.</p><?php if($phoneUniqueRemaining){?><div class="warning"><b>Action required: customer phone number is still UNIQUE.</b><p>Sa phpMyAdmin → SQL, patakbuhin ang command na ito para payagan ang duplicate phone numbers:</p><?php foreach($phoneUniqueRemaining as $indexName){$safe= str_replace('`','``',$indexName);?><code>ALTER TABLE `customers` DROP INDEX `<?=htmlspecialchars($safe,ENT_QUOTES,'UTF-8')?>`;</code><?php }?></div><?php }elseif($phoneMigrationWarning!==''){?><div class="warning"><b>Hindi ma-verify ang phone index.</b><p>Tingnan ang PHP Error Log. Hindi binura ang existing customer records.</p></div><?php }else{?><p>Customer phone numbers are now non-unique.</p><?php }?><p>Default administrator: <b>admin</b> / <b>admin123</b></p><p><a href="index.php">Open TINTECH Business Manager</a> · <a href="portal.php">Open Customer Portal</a></p><b>Security:</b> Change the default password, then delete or rename setup.php.</div></body></html>
