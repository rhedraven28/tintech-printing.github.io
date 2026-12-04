<?php
require __DIR__.'/config.php';
require_login();
if (($_SESSION['role'] ?? '') !== 'admin') { http_response_code(403); exit('Administrator access required.'); }
$pdo = db();

// Safe, idempotent schema upgrades. Existing prospect records are not changed.
$pdo->exec("CREATE TABLE IF NOT EXISTS ai_agent_settings (
 id INT PRIMARY KEY DEFAULT 1,
 provider VARCHAR(20) NOT NULL DEFAULT 'gemini',
 api_key TEXT NULL,
 model VARCHAR(120) NOT NULL DEFAULT 'gemini-3.5-flash-lite',
 image_api_key TEXT NULL,
 image_model VARCHAR(120) NOT NULL DEFAULT 'gemini-2.5-flash-image',
 updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
)");
foreach ([
 "ALTER TABLE ai_agent_settings ADD COLUMN provider VARCHAR(20) NOT NULL DEFAULT 'gemini'",
 "ALTER TABLE ai_agent_settings ADD COLUMN image_api_key TEXT NULL",
 "ALTER TABLE ai_agent_settings ADD COLUMN image_model VARCHAR(120) NOT NULL DEFAULT 'gemini-2.5-flash-image'"
] as $sql) { try { $pdo->exec($sql); } catch (Throwable $ignored) {} }
$pdo->exec("CREATE TABLE IF NOT EXISTS ai_prospects (
 id INT AUTO_INCREMENT PRIMARY KEY, business_name VARCHAR(180) NOT NULL, contact_person VARCHAR(150) NULL,
 phone VARCHAR(80) NULL, email VARCHAR(150) NULL, address VARCHAR(255) NULL, industry VARCHAR(100) NULL,
 printing_need VARCHAR(255) NULL, source VARCHAR(100) NULL,
 status ENUM('New Lead','Contacted','Quoted','Won','Lost') NOT NULL DEFAULT 'New Lead',
 next_followup DATE NULL, notes TEXT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, INDEX(status), INDEX(next_followup)
)");
$pdo->exec("INSERT IGNORE INTO ai_agent_settings(id,provider,model,image_model) VALUES(1,'gemini','gemini-3.5-flash-lite','gemini-2.5-flash-image')");
$pdo->exec("UPDATE ai_agent_settings SET model='gemini-3.5-flash-lite' WHERE provider='gemini' AND model IN ('gemini-2.5-flash-lite','gpt-4.1-mini')");

function ai_csrf_check(): void { if (!hash_equals(csrf(), (string)($_POST['csrf'] ?? ''))) { http_response_code(419); exit('Security token expired. Refresh and try again.'); } }
function ai_redirect(string $tab='assistant'): never { header('Location: ai_agent.php?tab='.urlencode($tab)); exit; }
function ai_http_json(string $url, array $headers, array $payload, int $timeout=120): array {
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    if ($json === false) throw new Exception('Could not encode the AI request.');
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_POST=>true, CURLOPT_RETURNTRANSFER=>true, CURLOPT_HTTPHEADER=>$headers,
        CURLOPT_POSTFIELDS=>$json, CURLOPT_TIMEOUT=>$timeout, CURLOPT_CONNECTTIMEOUT=>20]);
    $raw = curl_exec($ch); $err = curl_error($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    if ($raw === false) throw new Exception('AI connection failed: '.$err);
    $data = json_decode($raw, true);
    if ($code < 200 || $code >= 300) {
        $message = $data['error']['message'] ?? $data['message'] ?? ('AI API returned HTTP '.$code);
        throw new Exception((string)$message);
    }
    if (!is_array($data)) throw new Exception('The AI provider returned an unreadable response.');
    return $data;
}
function ai_text_response(array $data, string $provider): string {
    if ($provider === 'openai') return trim((string)($data['choices'][0]['message']['content'] ?? ''));
    $out = [];
    if (isset($data['output_text']) && is_string($data['output_text'])) $out[] = $data['output_text'];
    foreach (($data['steps'] ?? []) as $step) {
        if (($step['type'] ?? '') !== 'model_output') continue;
        foreach (($step['content'] ?? []) as $part) if (($part['type'] ?? '') === 'text' && isset($part['text'])) $out[] = $part['text'];
    }
    foreach (($data['outputs'] ?? []) as $item) {
        if (isset($item['text'])) $out[] = $item['text'];
        if (isset($item['content']) && is_string($item['content'])) $out[] = $item['content'];
        foreach (($item['content']['parts'] ?? []) as $part) if (isset($part['text'])) $out[] = $part['text'];
    }
    if (!$out) foreach (($data['candidates'][0]['content']['parts'] ?? []) as $part) if (isset($part['text'])) $out[] = $part['text'];
    return trim(implode("\n", $out));
}
function ai_settings(PDO $pdo): array { return $pdo->query('SELECT * FROM ai_agent_settings WHERE id=1')->fetch() ?: []; }
function ai_business_context(PDO $pdo): array {
    $ctx = ['today'=>date('Y-m-d')];
    $ctx['orders'] = $pdo->query("SELECT status,COUNT(*) count,SUM(balance) balances FROM job_orders WHERE voided_at IS NULL GROUP BY status")->fetchAll(PDO::FETCH_ASSOC);
    $ctx['orders_due_7_days'] = $pdo->query("SELECT job_no,title,quantity,total,balance,status,due_date FROM job_orders WHERE voided_at IS NULL AND due_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(),INTERVAL 7 DAY) ORDER BY due_date LIMIT 25")->fetchAll(PDO::FETCH_ASSOC);
    $ctx['sales_today'] = $pdo->query("SELECT COALESCE(SUM(total),0) total,COUNT(*) count FROM sales WHERE status='Completed' AND DATE(created_at)=CURDATE()")->fetch(PDO::FETCH_ASSOC);
    $ctx['sales_month'] = $pdo->query("SELECT COALESCE(SUM(total),0) total,COUNT(*) count FROM sales WHERE status='Completed' AND YEAR(created_at)=YEAR(CURDATE()) AND MONTH(created_at)=MONTH(CURDATE())")->fetch(PDO::FETCH_ASSOC);
    $ctx['unpaid_jobs'] = $pdo->query("SELECT job_no,title,balance,due_date,status FROM job_orders WHERE voided_at IS NULL AND balance>0 ORDER BY due_date LIMIT 30")->fetchAll(PDO::FETCH_ASSOC);
    $ctx['prospects'] = $pdo->query("SELECT status,COUNT(*) count FROM ai_prospects GROUP BY status")->fetchAll(PDO::FETCH_ASSOC);
    $ctx['top_products'] = $pdo->query("SELECT item_name,SUM(qty) quantity,SUM(line_total) sales FROM sale_items si JOIN sales s ON s.id=si.sale_id WHERE s.status='Completed' AND s.created_at>=DATE_SUB(CURDATE(),INTERVAL 30 DAY) GROUP BY item_name ORDER BY sales DESC LIMIT 10")->fetchAll(PDO::FETCH_ASSOC);
    return $ctx;
}
function ai_ask_text(array $cfg, string $prompt, string $system): string {
    $provider = $cfg['provider'] ?? 'gemini'; $key = trim((string)($cfg['api_key'] ?? ''));
    if ($key === '') throw new Exception('AI API key is not configured. Open AI Settings and add your provider key.');
    if ($provider === 'gemini') {
        $model = trim((string)($cfg['model'] ?? '')) ?: 'gemini-3.5-flash-lite';
        $data = ai_http_json('https://generativelanguage.googleapis.com/v1beta/interactions',
            ['Content-Type: application/json','x-goog-api-key: '.$key],
            ['model'=>$model,'input'=>$prompt,'system_instruction'=>$system,'store'=>false,'generation_config'=>['temperature'=>0.4]], 120);
    } else {
        $model = trim((string)($cfg['model'] ?? '')) ?: 'gpt-4.1-mini';
        $data = ai_http_json('https://api.openai.com/v1/chat/completions',
            ['Content-Type: application/json','Authorization: Bearer '.$key],
            ['model'=>$model,'messages'=>[['role'=>'system','content'=>$system],['role'=>'user','content'=>$prompt]],'temperature'=>0.4], 120);
    }
    $answer = ai_text_response($data, $provider);
    if ($answer === '') throw new Exception('The AI returned no text. Check the selected model and API access.');
    return $answer;
}
function ai_save_generated_image(string $base64, string $mime): string {
    $allowed = ['image/png'=>'png','image/jpeg'=>'jpg','image/webp'=>'webp'];
    if (!isset($allowed[$mime])) throw new Exception('The AI returned an unsupported image format.');
    $bytes = base64_decode($base64, true);
    if ($bytes === false || strlen($bytes) < 100 || strlen($bytes) > 20*1024*1024) throw new Exception('The generated image data is invalid or too large.');
    $dir = __DIR__.'/uploads/ai_creations';
    if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) throw new Exception('Could not create the image output folder.');
    file_put_contents($dir.'/.htaccess', "Options -Indexes\n<FilesMatch \"\\.(php|phtml|phar|php[0-9]?)$\">\nRequire all denied\n</FilesMatch>\n");
    $name = 'tintech-ai-'.date('Ymd-His').'-'.bin2hex(random_bytes(5)).'.'.$allowed[$mime];
    if (file_put_contents($dir.'/'.$name, $bytes, LOCK_EX) === false) throw new Exception('Could not save the generated image.');
    return 'uploads/ai_creations/'.$name;
}
function ai_image_request(array $cfg, string $prompt, ?array $upload): array {
    $key = trim((string)($cfg['image_api_key'] ?? ''));
    if ($key === '' && ($cfg['provider'] ?? 'gemini') === 'gemini') $key = trim((string)($cfg['api_key'] ?? ''));
    if ($key === '') throw new Exception('Add a Gemini API key in AI Settings (Image API Key).');
    $model = trim((string)($cfg['image_model'] ?? '')) ?: 'gemini-2.5-flash-image';
    $parts = [['text'=>$prompt]];
    if ($upload) $parts[] = ['inlineData'=>['mimeType'=>$upload['mime'],'data'=>base64_encode(file_get_contents($upload['tmp']))]];
    $data = ai_http_json('https://generativelanguage.googleapis.com/v1beta/models/'.rawurlencode($model).':generateContent',
        ['Content-Type: application/json','x-goog-api-key: '.$key],
        ['contents'=>[['role'=>'user','parts'=>$parts]],'generationConfig'=>['responseModalities'=>['TEXT','IMAGE'],'temperature'=>0.7]], 180);
    $text = ''; $saved = '';
    foreach (($data['candidates'][0]['content']['parts'] ?? []) as $part) {
        if (isset($part['text'])) $text .= $part['text'];
        $inline = $part['inlineData'] ?? $part['inline_data'] ?? null;
        if (is_array($inline) && !empty($inline['data'])) {
            $mime = $inline['mimeType'] ?? $inline['mime_type'] ?? 'image/png';
            $saved = ai_save_generated_image((string)$inline['data'], (string)$mime);
        }
    }
    if ($saved === '') throw new Exception('No image was returned. The model may have refused the request or image generation may not be enabled for this API key.');
    return ['path'=>$saved,'text'=>trim($text)];
}

$tab = $_GET['tab'] ?? 'assistant';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    ai_csrf_check(); $action = $_POST['action'] ?? '';
    try {
        if ($action === 'save_ai_settings') {
            $provider = $_POST['provider'] ?? 'gemini'; $model = trim($_POST['model'] ?? 'gemini-3.5-flash-lite');
            $imageModel = trim($_POST['image_model'] ?? 'gemini-2.5-flash-image');
            if (!in_array($provider, ['gemini','openai'], true)) throw new Exception('Select a valid AI provider.');
            if ($model === '' || strlen($model)>120 || $imageModel === '' || strlen($imageModel)>120) throw new Exception('Enter valid model names.');
            $key = trim($_POST['api_key'] ?? ''); $imageKey = trim($_POST['image_api_key'] ?? '');
            $sql = 'UPDATE ai_agent_settings SET provider=?,model=?,image_model=?'; $args = [$provider,$model,$imageModel];
            if ($key !== '') { $sql .= ',api_key=?'; $args[]=$key; }
            if ($imageKey !== '') { $sql .= ',image_api_key=?'; $args[]=$imageKey; }
            $sql .= ' WHERE id=1'; $pdo->prepare($sql)->execute($args);
            flash('AI settings saved securely. Keys are used server-side only.'); ai_redirect('settings');
        }
        if ($action === 'ask_ai') {
            $prompt = trim($_POST['prompt'] ?? ''); if ($prompt === '') throw new Exception('Type a message first.');
            $ctx = ai_business_context($pdo);
            $system = "You are TINTECH Ultimate AI Agent, a practical and careful assistant for a printing-services business in the Philippines. Help with operations, production priorities, customer follow-up, pricing strategy, prospecting, marketing, website/UI design and sales analysis. Use Philippine peso amounts when appropriate. Business data is read-only context: never claim to have changed records, sent messages, contacted clients or completed actions. Clearly label estimates and assumptions. Keep advice actionable. Business data JSON: ".json_encode($ctx,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
            $answer = ai_ask_text(ai_settings($pdo), $prompt, $system);
            $_SESSION['tintech_ai_last_prompt']=$prompt; $_SESSION['tintech_ai_last_answer']=$answer; ai_redirect('assistant');
        }
        if ($action === 'generate_image' || $action === 'edit_image') {
            $prompt = trim($_POST['image_prompt'] ?? ''); if ($prompt === '') throw new Exception('Describe the image you want to create or edit.');
            $upload = null;
            if ($action === 'edit_image') {
                if (empty($_FILES['reference_image']) || $_FILES['reference_image']['error'] !== UPLOAD_ERR_OK) throw new Exception('Choose an image to upload first.');
                $f = $_FILES['reference_image']; if ($f['size'] > 8*1024*1024) throw new Exception('Image upload must be 8 MB or smaller.');
                $finfo = new finfo(FILEINFO_MIME_TYPE); $mime = $finfo->file($f['tmp_name']);
                if (!in_array($mime,['image/png','image/jpeg','image/webp'],true)) throw new Exception('Only PNG, JPG/JPEG and WebP images are accepted.');
                $upload = ['tmp'=>$f['tmp_name'],'mime'=>$mime];
                $prompt = "Edit the supplied reference image according to these instructions. Preserve the important subject and requested details. Do not merely describe it; return the edited image. Instructions: ".$prompt;
            } else {
                $prompt = "Create a polished, high-quality image for a professional printing and marketing business. Follow the user's brief carefully. Create the image, not just a description. Brief: ".$prompt;
            }
            $result = ai_image_request(ai_settings($pdo), $prompt, $upload);
            $_SESSION['tintech_ai_last_image']=$result['path']; $_SESSION['tintech_ai_last_image_note']=$result['text'];
            flash('Image created successfully. Review it before using it in a campaign.'); ai_redirect('creative');
        }
        if ($action === 'build_website') {
            $brief = trim($_POST['website_prompt'] ?? ''); if ($brief === '') throw new Exception('Describe the website or UI you want to design.');
            $system = 'You are a senior web designer and front-end developer. Return a complete standalone HTML document only, with embedded CSS and JavaScript, responsive layout, accessible labels, polished premium dark glassmorphism styling, and realistic sample content. Do not include markdown fences or explanations outside the HTML. Use no external dependencies or remote assets. Do not imitate a protected brand. This is a preview artifact only, not production deployment code.';
            $code = ai_ask_text(ai_settings($pdo), 'Create a complete responsive website/UI prototype from this brief: '.$brief, $system);
            $code = preg_replace('/^```(?:html)?\s*/i','',$code); $code = preg_replace('/\s*```$/','',$code);
            if (stripos($code,'<html') === false && stripos($code,'<!doctype') === false) throw new Exception('The AI response was not a complete HTML document. Try a more specific design brief.');
            $_SESSION['tintech_ai_website_code']=$code; $_SESSION['tintech_ai_website_brief']=$brief; flash('Website prototype generated. Preview it, then download the HTML when ready.'); ai_redirect('builder');
        }
        if ($action === 'save_prospect') {
            $id=(int)($_POST['id']??0); $name=trim($_POST['business_name']??''); if($name==='') throw new Exception('Business name is required.');
            $data=[$name,trim($_POST['contact_person']??''),trim($_POST['phone']??''),trim($_POST['email']??''),trim($_POST['address']??''),trim($_POST['industry']??''),trim($_POST['printing_need']??''),trim($_POST['source']??''),$_POST['status']??'New Lead',($_POST['next_followup']??'')?:null,trim($_POST['notes']??'')];
            if(!in_array($data[8],['New Lead','Contacted','Quoted','Won','Lost'],true)) $data[8]='New Lead';
            if($id){$pdo->prepare('UPDATE ai_prospects SET business_name=?,contact_person=?,phone=?,email=?,address=?,industry=?,printing_need=?,source=?,status=?,next_followup=?,notes=? WHERE id=?')->execute([...$data,$id]);flash('Prospect updated.');}
            else{$pdo->prepare('INSERT INTO ai_prospects(business_name,contact_person,phone,email,address,industry,printing_need,source,status,next_followup,notes) VALUES(?,?,?,?,?,?,?,?,?,?,?)')->execute($data);flash('Prospect saved.');}
            ai_redirect('prospects');
        }
        if ($action === 'delete_prospect') { $pdo->prepare('DELETE FROM ai_prospects WHERE id=?')->execute([(int)$_POST['id']]); flash('Prospect deleted.'); ai_redirect('prospects'); }
    } catch (Throwable $e) { flash($e->getMessage(),'error'); ai_redirect($tab); }
}

$settings = ai_settings($pdo);
$counts = $pdo->query("SELECT status,COUNT(*) n FROM ai_prospects GROUP BY status")->fetchAll(PDO::FETCH_KEY_PAIR);
$prospects = $pdo->query("SELECT * FROM ai_prospects ORDER BY COALESCE(next_followup,'9999-12-31'),id DESC LIMIT 250")->fetchAll();
$edit=null; if(isset($_GET['edit'])){$st=$pdo->prepare('SELECT * FROM ai_prospects WHERE id=?');$st->execute([(int)$_GET['edit']]);$edit=$st->fetch();}
$flashMsg=take_flash(); $lastPrompt=$_SESSION['tintech_ai_last_prompt']??''; $lastAnswer=$_SESSION['tintech_ai_last_answer']??''; unset($_SESSION['tintech_ai_last_prompt'],$_SESSION['tintech_ai_last_answer']);
$lastImage=$_SESSION['tintech_ai_last_image']??''; $lastImageNote=$_SESSION['tintech_ai_last_image_note']??'';
$websiteCode=$_SESSION['tintech_ai_website_code']??''; $websiteBrief=$_SESSION['tintech_ai_website_brief']??'';
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>TINTECH Ultimate AI Agent</title>
<style>
:root{--bg:#080e14;--panel:rgba(20,31,42,.88);--panel2:#172633;--text:#edf5fa;--muted:#9db0bd;--accent:#57e6a0;--accent2:#72b7ff;--line:rgba(151,181,202,.17);--danger:#ff8585;--shadow:0 18px 55px rgba(0,0,0,.24)}*{box-sizing:border-box}body{margin:0;background:radial-gradient(ellipse at 15% -10%,rgba(41,119,91,.18),transparent 38%),radial-gradient(ellipse at 95% 0%,rgba(59,111,167,.18),transparent 32%),var(--bg);color:var(--text);font:15px Inter,ui-sans-serif,system-ui,Segoe UI,Arial}.wrap{max-width:1420px;margin:auto;padding:28px 24px 60px}.top{display:flex;justify-content:space-between;align-items:center;gap:16px;flex-wrap:wrap}.brand{font-size:25px;font-weight:900;letter-spacing:.3px}.brand small{display:block;color:var(--muted);font-size:11px;letter-spacing:1.8px;margin-top:4px}.brand span{color:var(--accent)}.back,.tab,.btn{display:inline-flex;align-items:center;justify-content:center;gap:8px;border:1px solid var(--line);border-radius:12px;padding:11px 15px;text-decoration:none;color:var(--text);background:rgba(25,40,52,.82);cursor:pointer;font:inherit;transition:.18s}.back:hover,.tab:hover,.btn:hover{border-color:rgba(87,230,160,.55);transform:translateY(-1px)}.tabs{display:flex;gap:9px;flex-wrap:wrap;margin:23px 0}.tab.active,.btn.primary{background:linear-gradient(120deg,#57e6a0,#8af0bd);color:#062318;border-color:transparent;font-weight:800}.btn.secondary{background:rgba(85,153,222,.13);border-color:rgba(114,183,255,.25)}.grid{display:grid;grid-template-columns:repeat(4,minmax(130px,1fr));gap:13px}.card,.panel{background:var(--panel);backdrop-filter:blur(14px);border:1px solid var(--line);border-radius:19px;padding:19px;margin:13px 0;box-shadow:var(--shadow)}.card span{color:var(--muted);font-size:13px}.card b{display:block;font-size:21px;margin-top:8px}.hero{padding:25px;background:linear-gradient(125deg,rgba(37,91,72,.42),rgba(26,44,62,.78));border:1px solid rgba(111,220,170,.2);border-radius:22px;margin:14px 0 18px}.hero h1{font-size:clamp(25px,4vw,38px);margin:0 0 9px}.hero p,.hint{color:var(--muted);line-height:1.6}.cols{display:grid;grid-template-columns:360px 1fr;gap:16px}.studio-grid{display:grid;grid-template-columns:1fr 1fr;gap:15px}.form{display:grid;gap:12px}.form label{display:grid;gap:6px;color:var(--muted);font-size:13px}.form input,.form select,.form textarea{width:100%;background:#0b151e;color:var(--text);border:1px solid var(--line);border-radius:11px;padding:12px;font:inherit;outline:none}.form input:focus,.form select:focus,.form textarea:focus{border-color:var(--accent)}.form textarea{min-height:115px;resize:vertical}.tablewrap{overflow:auto}table{border-collapse:collapse;width:100%;min-width:850px}th,td{text-align:left;padding:11px;border-bottom:1px solid var(--line);vertical-align:top}th{color:var(--muted);font-size:12px}.badge{display:inline-block;border:1px solid var(--line);border-radius:20px;padding:4px 9px;font-size:12px}.msg{padding:13px 15px;border-radius:13px;background:rgba(37,117,75,.2);border:1px solid rgba(87,230,160,.28);margin:12px 0}.msg.error{background:rgba(130,48,55,.22);border-color:rgba(255,133,133,.35)}.answer{white-space:pre-wrap;line-height:1.7;background:#0b151e;border:1px solid var(--line);border-radius:14px;padding:17px}.hint{font-size:13px}.danger{background:#4b2528;border-color:#77383d}.feature{display:flex;gap:12px;align-items:flex-start;padding:12px 0}.feature-icon{width:38px;height:38px;display:grid;place-items:center;border:1px solid var(--line);border-radius:12px;background:rgba(87,230,160,.08);font-size:18px;flex-shrink:0}.preview-img{display:block;max-width:100%;max-height:560px;object-fit:contain;border-radius:15px;border:1px solid var(--line);background:#080e14}.preview-frame{width:100%;height:680px;border:1px solid var(--line);border-radius:15px;background:white}.codearea{font:12px/1.5 ui-monospace,SFMono-Regular,Consolas,monospace;min-height:260px!important}.split-head{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap}.small{font-size:12px;color:var(--muted)}.hidden{display:none!important}@media(max-width:900px){.cols{grid-template-columns:1fr}.grid{grid-template-columns:repeat(2,1fr)}}@media(max-width:700px){.wrap{padding:16px 12px 40px}.studio-grid{grid-template-columns:1fr}.preview-frame{height:520px}}@media(max-width:450px){.grid{grid-template-columns:1fr 1fr}.brand{font-size:20px}.tab{padding:9px 10px;font-size:13px}}
</style></head><body><div class="wrap">
<div class="top"><div class="brand">TINTECH AI AGENT <span>ULTIMATE</span><small>BUSINESS INTELLIGENCE · CREATIVE STUDIO · WEBSITE BUILDER</small></div><a class="back" href="index.php">← Back to TINTECH</a></div>
<nav class="tabs"><a class="tab <?=($tab==='assistant'?'active':'')?>" href="ai_agent.php?tab=assistant">✦ AI Assistant</a><a class="tab <?=($tab==='creative'?'active':'')?>" href="ai_agent.php?tab=creative">▧ Creative Studio</a><a class="tab <?=($tab==='builder'?'active':'')?>" href="ai_agent.php?tab=builder">⌘ Website & UI Builder</a><a class="tab <?=($tab==='prospects'?'active':'')?>" href="ai_agent.php?tab=prospects">◎ Client Finder / CRM</a><a class="tab <?=($tab==='settings'?'active':'')?>" href="ai_agent.php?tab=settings">⚙ AI Settings</a></nav>
<?php if($flashMsg):?><div class="msg <?=e($flashMsg['type'])?>"><?=e($flashMsg['msg'])?></div><?php endif;?>
<?php if($tab==='assistant'):?>
<section class="hero"><h1>Your business co-pilot, upgraded.</h1><p>Ask about production, sales, unpaid orders, customer follow-ups, marketing strategy, website planning and business growth. TINTECH business figures are read from your existing database and supplied as read-only context.</p></section>
<div class="grid"><div class="card"><span>AI Workspace</span><b>Business Assistant</b></div><div class="card"><span>Creative Tools</span><b>Image Generate & Edit</b></div><div class="card"><span>Website Tools</span><b>Live UI Preview</b></div><div class="card"><span>Client CRM</span><b><?=array_sum($counts)?> Prospects</b></div></div>
<div class="panel"><h2>Ask TINTECH AI</h2><p class="hint">Examples: prioritize this week's jobs, analyze monthly sales, create a customer follow-up draft, or plan a promotion for local printing customers.</p><form method="post" class="form"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="ask_ai"><textarea name="prompt" placeholder="What would you like TINTECH AI to help you with today?" required></textarea><button class="btn primary">✦ Ask TINTECH AI</button></form></div>
<?php if($lastPrompt&&$lastAnswer):?><div class="panel"><h3>Your question</h3><p><?=e($lastPrompt)?></p><h3>AI Response</h3><div class="answer"><?=e($lastAnswer)?></div></div><?php endif;?>
<div class="panel"><h3>Quick actions</h3><div style="display:flex;flex-wrap:wrap;gap:8px"><button class="btn" onclick="fillPrompt('Create a practical daily business briefing from my current orders, sales and outstanding balances.')">Daily Business Brief</button><button class="btn" onclick="fillPrompt('Analyze my printing business sales and suggest five realistic ways to increase repeat orders.')">Sales Growth Ideas</button><button class="btn" onclick="fillPrompt('Draft a polite follow-up message for customers with pending quotations. Do not invent customer details.')">Quotation Follow-up</button><button class="btn" onclick="fillPrompt('Create a 7-day Facebook marketing calendar for my printing services in the Philippines.')">7-Day Marketing Plan</button><button class="btn" onclick="location.href='ai_agent.php?tab=creative'">Open Creative Studio</button><button class="btn" onclick="location.href='ai_agent.php?tab=builder'">Design a Website</button></div></div>
<script>function fillPrompt(t){const el=document.querySelector('textarea[name=prompt]');el.value=t;el.focus();}</script>
<?php elseif($tab==='creative'):?>
<section class="hero"><h1>Creative Studio</h1><p>Generate marketing artwork from a written brief, or upload an image and ask Gemini to edit it. Generated artwork is saved in your TINTECH uploads folder.</p></section>
<div class="studio-grid"><div class="panel"><h2>✦ Generate a new image</h2><form method="post" class="form"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="generate_image"><label>Describe the image<textarea name="image_prompt" required placeholder="Example: Create a premium 4:5 Facebook poster advertising custom stickers, business cards and tarpaulin printing. Use a modern emerald and charcoal palette, bold clear typography and professional product mockups."></textarea></label><button class="btn primary">Generate Image</button></form><p class="hint">Uses the Gemini image model configured in AI Settings. Image generation may incur API charges and is subject to provider limits.</p></div>
<div class="panel"><h2>✎ Edit an uploaded image</h2><form method="post" enctype="multipart/form-data" class="form"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="edit_image"><label>Upload reference image (PNG, JPG or WebP; max 8 MB)<input type="file" name="reference_image" accept="image/png,image/jpeg,image/webp" required></label><label>What should the AI change?<textarea name="image_prompt" required placeholder="Example: Remove the busy background, replace it with a clean premium studio background, improve lighting and make the product stand out. Keep the product itself recognizable."></textarea></label><button class="btn secondary">Upload & Edit Image</button></form><p class="hint">The original upload is sent to the image API for this request; the app does not publish it.</p></div></div>
<?php if($lastImage):?><div class="panel"><div class="split-head"><h2>Latest artwork</h2><a class="btn primary" href="<?=e($lastImage)?>" download>Download Image</a></div><img class="preview-img" src="<?=e($lastImage)?>" alt="Generated TINTECH artwork"><p class="hint"><?=e($lastImageNote)?></p></div><?php endif;?>
<?php elseif($tab==='builder'):?>
<section class="hero"><h1>Website & UI Builder</h1><p>Describe a website, landing page, or dashboard redesign. The AI creates a standalone responsive HTML prototype with a live preview. Review it before downloading. It does not overwrite your live TINTECH system.</p></section>
<div class="panel"><form method="post" class="form"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="build_website"><label>Design brief<textarea name="website_prompt" required placeholder="Example: Redesign my printing business dashboard as a premium SaaS interface. Include a compact left sidebar, top search bar, sales KPI cards, order status chart, recent job orders table, quick actions, responsive mobile layout, emerald accents and dark glass panels."></textarea></label><div style="display:flex;gap:8px;flex-wrap:wrap"><button class="btn primary">Generate Website / UI</button><button type="button" class="btn" onclick="document.querySelector('[name=website_prompt]').value='Create a modern premium landing page for a Philippine printing business offering business cards, flyers, stickers, tarpaulin, invitations and large-format printing. Include hero, services, process, testimonials, quote form and contact section.'">Use Printing Website Brief</button></div></form></div>
<?php if($websiteCode):?><div class="panel"><div class="split-head"><div><h2>Live preview</h2><p class="small">Brief: <?=e($websiteBrief)?></p></div><button class="btn primary" type="button" onclick="downloadWebsite()">↓ Download HTML</button></div><iframe id="websitePreview" class="preview-frame" sandbox="allow-scripts" title="Generated website preview"></iframe><details style="margin-top:14px"><summary style="cursor:pointer;color:var(--accent)">View / edit generated HTML code</summary><textarea id="websiteCode" class="form codearea" spellcheck="false"><?=e($websiteCode)?></textarea><div style="display:flex;gap:8px;margin-top:8px;flex-wrap:wrap"><button class="btn" type="button" onclick="refreshPreview()">Refresh Preview</button><button class="btn primary" type="button" onclick="downloadWebsite()">Download Edited HTML</button></div></details></div>
<script>
const initialWebsiteCode=<?=json_encode($websiteCode,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT)?>;
function refreshPreview(){const code=document.getElementById('websiteCode').value;document.getElementById('websitePreview').srcdoc=code;}
function downloadWebsite(){const code=document.getElementById('websiteCode')?.value||initialWebsiteCode;const blob=new Blob([code],{type:'text/html;charset=utf-8'});const a=document.createElement('a');a.href=URL.createObjectURL(blob);a.download='tintech-website-prototype.html';document.body.appendChild(a);a.click();a.remove();setTimeout(()=>URL.revokeObjectURL(a.href),1000);}
refreshPreview();
</script><?php else:?><div class="panel"><h3>What this builder can do</h3><div class="feature"><div class="feature-icon">▣</div><div><b>Landing pages & websites</b><div class="hint">Marketing pages, service catalogs, quote forms and promotional pages.</div></div></div><div class="feature"><div class="feature-icon">▦</div><div><b>Dashboard redesign concepts</b><div class="hint">Modern cards, navigation, tables, responsive layouts and design systems.</div></div></div><div class="feature"><div class="feature-icon">⌘</div><div><b>Editable front-end output</b><div class="hint">Preview and edit HTML/CSS/JS before downloading the prototype.</div></div></div></div><?php endif;?>
<?php elseif($tab==='prospects'):?>
<div class="grid"><?php foreach(['New Lead','Contacted','Quoted','Won','Lost'] as $st):?><div class="card"><span><?=e($st)?></span><b><?= (int)($counts[$st]??0) ?></b></div><?php endforeach;?></div><div class="cols"><div class="panel"><h2><?= $edit?'Edit Prospect':'Add Prospect'?></h2><form class="form" method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="save_prospect"><input type="hidden" name="id" value="<?=e($edit['id']??0)?>"><label>Business Name *<input name="business_name" required value="<?=e($edit['business_name']??'')?>"></label><label>Contact Person<input name="contact_person" value="<?=e($edit['contact_person']??'')?>"></label><label>Phone<input name="phone" value="<?=e($edit['phone']??'')?>"></label><label>Email<input type="email" name="email" value="<?=e($edit['email']??'')?>"></label><label>Address / Location<input name="address" value="<?=e($edit['address']??'')?>"></label><label>Industry<input name="industry" placeholder="Cafe, school, real estate..." value="<?=e($edit['industry']??'')?>"></label><label>Printing Need<input name="printing_need" placeholder="Menu, stickers, flyers, signage..." value="<?=e($edit['printing_need']??'')?>"></label><label>Source<input name="source" placeholder="Facebook, referral, walk-in..." value="<?=e($edit['source']??'')?>"></label><label>Status<select name="status"><?php foreach(['New Lead','Contacted','Quoted','Won','Lost'] as $st):?><option <?=($edit['status']??'New Lead')===$st?'selected':''?>><?=e($st)?></option><?php endforeach;?></select></label><label>Next Follow-up<input type="date" name="next_followup" value="<?=e($edit['next_followup']??'')?>"></label><label>Notes<textarea name="notes"><?=e($edit['notes']??'')?></textarea></label><button class="btn primary">Save Prospect</button><?php if($edit):?><a class="back" href="ai_agent.php?tab=prospects">Cancel Edit</a><?php endif;?></form></div><div class="panel"><h2>Prospect List</h2><p class="hint">Existing manually saved prospects are preserved. Add researched businesses here; no automatic scraping or contacting is performed.</p><div class="tablewrap"><table><thead><tr><th>Business / Contact</th><th>Printing Need</th><th>Status</th><th>Follow-up</th><th>Actions</th></tr></thead><tbody><?php foreach($prospects as $pr):?><tr><td><b><?=e($pr['business_name'])?></b><br><?=e($pr['contact_person'])?><br><?=e($pr['phone'])?><br><small><?=e($pr['address'])?></small></td><td><?=e($pr['industry'])?><br><?=e($pr['printing_need'])?></td><td><span class="badge"><?=e($pr['status'])?></span></td><td><?=e($pr['next_followup'])?></td><td><a class="back" href="ai_agent.php?tab=prospects&edit=<?=(int)$pr['id']?>">Edit</a><form method="post" style="margin-top:5px" onsubmit="return confirm('Delete this prospect?')"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="delete_prospect"><input type="hidden" name="id" value="<?=(int)$pr['id']?>"><button class="btn danger">Delete</button></form></td></tr><?php endforeach;?></tbody></table></div></div></div>
<?php elseif($tab==='settings'):?>
<div class="panel"><h2>AI Provider & Model Settings</h2><p class="hint">Text AI and image AI can use separate model keys. API keys are stored server-side and are never sent to the browser. Gemini image generation uses the Gemini API image model; availability and billing depend on your Google AI account.</p><p>Text API key: <b><?=!empty($settings['api_key'])?'Configured':'Not configured'?></b> · Image API key: <b><?=!empty($settings['image_api_key'])?'Separate key configured':((($settings['provider']??'')==='gemini'&&!empty($settings['api_key']))?'Uses text Gemini key':'Not configured')?></b></p>
<form class="form" method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="save_ai_settings"><label>Text AI Provider<select name="provider" id="provider" onchange="setModelHint()"><option value="gemini" <?=($settings['provider']??'gemini')==='gemini'?'selected':''?>>Google Gemini</option><option value="openai" <?=($settings['provider']??'')==='openai'?'selected':''?>>OpenAI</option></select></label><label>Text AI API Key<input type="password" name="api_key" autocomplete="new-password" placeholder="Paste new key (blank keeps existing key)"></label><label>Text Model<select name="model" id="model"><option value="gemini-3.5-flash-lite">Gemini 3.5 Flash-Lite (Interactions API)</option><option value="gemini-3.7-flash">Gemini 3.7 Flash (Interactions API)</option><option value="gemini-3.8-flash">Gemini 3.8 Flash (Interactions API)</option><option value="gpt-4.1-mini">GPT-4.1 mini</option><option value="gpt-4o-mini">GPT-4o mini</option></select></label><hr style="border:0;border-top:1px solid var(--line);width:100%"><h3>Image Generation & Editing</h3><label>Gemini Image API Key<input type="password" name="image_api_key" autocomplete="new-password" placeholder="Optional separate Gemini key; blank keeps existing key"></label><label>Image Model<select name="image_model"><option value="gemini-2.5-flash-image" <?=($settings['image_model']??'gemini-2.5-flash-image')==='gemini-2.5-flash-image'?'selected':''?>>Gemini 2.5 Flash Image</option><option value="gemini-3.1-flash-image" <?=($settings['image_model']??'')==='gemini-3.1-flash-image'?'selected':''?>>Gemini 3.1 Flash Image</option><option value="gemini-3-pro-image" <?=($settings['image_model']??'')==='gemini-3-pro-image'?'selected':''?>>Gemini 3 Pro Image</option></select></label><button class="btn primary">Save AI Settings</button></form>
<script>document.getElementById('model').value=<?=json_encode($settings['model']??'gemini-3.5-flash-lite')?>;function setModelHint(){const p=document.getElementById('provider').value,m=document.getElementById('model');if(p==='gemini'&&!m.value.startsWith('gemini-'))m.value='gemini-3.5-flash-lite';if(p==='openai'&&!m.value.startsWith('gpt-'))m.value='gpt-4.1-mini';}</script><p class="hint">Gemini text requests use the Interactions API. Image generation/editing uses Gemini's image-capable generateContent model. Requires PHP cURL, fileinfo, HTTPS outbound access, and writable uploads folder.</p><p><a href="https://aistudio.google.com/app/apikey" target="_blank" rel="noopener">Get Gemini API Key</a> · <a href="https://platform.openai.com/api-keys" target="_blank" rel="noopener">Get OpenAI API Key</a></p></div>
<?php else:?><div class="panel">Choose a module above.</div><?php endif;?>
<footer class="small" style="text-align:center;padding:24px 0">TINTECH Ultimate AI Agent · Existing CRM and business data modules retained</footer>
</div></body></html>
