<?php
require __DIR__.'/config.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
function out_json(array $data,int $code=200): never { http_response_code($code); echo json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); exit; }
if($_SERVER['REQUEST_METHOD']!=='POST') out_json(['error'=>'Method not allowed.'],405);
$body=json_decode(file_get_contents('php://input'),true)?:[];
if(!hash_equals(csrf(),(string)($body['csrf']??''))) out_json(['error'=>'Session expired. Refresh the page and try again.'],419);
$message=trim((string)($body['message']??''));
if($message===''||strlen($message)>4000) out_json(['error'=>'Please enter a message up to 1,000 characters.'],400);
$pdo=db();
$customerContext='Customer is not signed in. Do not reveal or guess any order information.';
if(!empty($_SESSION['customer_id'])){
  $st=$pdo->prepare('SELECT tracking_code,service_type,order_details,status,approved_amount,payment_status,payment_reference,created_at FROM online_orders WHERE customer_id=? ORDER BY id DESC LIMIT 8');
  $st->execute([(int)$_SESSION['customer_id']]);
  $rows=$st->fetchAll();
  $customerContext='Signed-in customer: '.(string)($_SESSION['customer_name']??'Customer').'. Their recent orders only: '.json_encode($rows,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}
$system='You are TINTECH Printing Services customer support assistant in the Philippines. Reply warmly and concisely in the language used by the customer (Filipino/Taglish or English). Help with paper/document printing, photo printing, tarpaulin, stickers, ordering, order tracking, GCash instructions and customer service. Never invent prices, turnaround times, GCash numbers, account names, QR codes, policies or payment confirmation. Say the admin will confirm quotations and payment. Never claim a payment is verified. Production can start only after admin verifies the GCash receipt. For human assistance, tell them to contact TINTECH through the business contact details on the portal or wait for an admin reply. Customer context: '.$customerContext;
try{
  $cfg=$pdo->query('SELECT provider,api_key,model FROM ai_agent_settings WHERE id=1')->fetch()?:[];
  $provider=$cfg['provider']??'gemini';$key=trim((string)($cfg['api_key']??''));
  if($key===''){
    $m=function_exists('mb_strtolower')?mb_strtolower($message):strtolower($message);
    if(str_contains($m,'payment')||str_contains($m,'gcash')||str_contains($m,'bayad')) $reply='Kapag na-approve na ng admin ang inyong printing request at amount, makikita ninyo ang GCash number/QR sa order tracking page. Magbayad ng eksaktong amount, ilagay ang reference number at i-upload ang screenshot. Iva-validate muna ito ng admin bago simulan ang production.';
    elseif(str_contains($m,'track')||str_contains($m,'status')||str_contains($m,'order')) $reply='Para makita ang status ng inyong request, mag-sign in sa Customer Portal at buksan ang My Orders. Piliin ang order para makita ang tracking at payment status.';
    else $reply='Salamat sa pag-message sa TINTECH Printing Services! Maaari kaming tumulong sa documents, photo printing, tarpaulin at stickers. Gumawa ng account at isumite ang inyong request; iko-confirm ng admin ang presyo at schedule. Para sa live AI answers, kailangang mag-configure ang admin ng API key sa TINTECH AI Agent > AI Settings.';
    out_json(['reply'=>$reply,'mode'=>'basic']);
  }
  $payload=null;$headers=['Content-Type: application/json'];$url='';
  if($provider==='openai'){
    $url='https://api.openai.com/v1/chat/completions';$headers[]='Authorization: Bearer '.$key;
    $payload=['model'=>trim((string)($cfg['model']??''))?:'gpt-4.1-mini','messages'=>[['role'=>'system','content'=>$system],['role'=>'user','content'=>$message]],'temperature'=>0.35,'max_tokens'=>500];
  }else{
    $url='https://generativelanguage.googleapis.com/v1beta/interactions';$headers[]='x-goog-api-key: '.$key;
    $payload=['model'=>trim((string)($cfg['model']??''))?:'gemini-3.5-flash-lite','input'=>$message,'system_instruction'=>$system,'store'=>false,'generation_config'=>['temperature'=>0.35,'max_output_tokens'=>500]];
  }
  $ch=curl_init($url);curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPHEADER=>$headers,CURLOPT_POSTFIELDS=>json_encode($payload),CURLOPT_TIMEOUT=>35,CURLOPT_CONNECTTIMEOUT=>10]);$raw=curl_exec($ch);$err=curl_error($ch);$http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
  if($raw===false||$http<200||$http>=300) throw new Exception('AI service temporarily unavailable.');
  $data=json_decode($raw,true)?:[];$reply='';
  if($provider==='openai') $reply=trim((string)($data['choices'][0]['message']['content']??''));
  else { $reply=trim((string)($data['output_text']??''));if($reply===''){foreach(($data['steps']??[]) as $step){foreach(($step['content']??[]) as $part){if(($part['type']??'')==='text')$reply.=(string)($part['text']??'');}}}if($reply===''){foreach(($data['outputs']??[]) as $o){$reply.=(string)($o['text']??'');foreach(($o['content']['parts']??[]) as $part)$reply.=(string)($part['text']??'');}} }
  if($reply==='') throw new Exception('AI returned an empty response.');
  out_json(['reply'=>$reply,'mode'=>'ai']);
}catch(Throwable $e){out_json(['reply'=>'Pasensya na, hindi muna available ang AI assistant. Maaari mong iwan ang tanong at makipag-ugnayan sa TINTECH admin para matulungan ka.','mode'=>'fallback']);}
