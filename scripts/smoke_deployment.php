<?php
/** Local HTTP smoke test; temporary operator/ticket are removed in finally. No real sends. */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit(); }
require_once __DIR__ . '/../src/config/database.php';
$base = rtrim($argv[1] ?? 'http://localhost/FiberAssist', '/');
$localMode = in_array('--local', $argv, true);
$url = parse_url($base);
if (!in_array($url['host'] ?? '', ['localhost', '127.0.0.1'], true)) {
    fwrite(STDERR, "Smoke test is restricted to the local server.\n"); exit(1);
}
$cookieFile = tempnam(sys_get_temp_dir(), 'fiberassist-smoke-');
chmod($cookieFile, 0600);
$userName = 'smoke_' . bin2hex(random_bytes(6));
$password = bin2hex(random_bytes(24));
$ticketNumber = 'SMOKE-' . bin2hex(random_bytes(6));
$userId = null;
$ticketId = null;
$checks = 0;
function smokeRequest(string $path, string $method = 'GET', ?array $data = null, array $headers = []): array {
    global $base, $cookieFile;
    $ch = curl_init($base . $path);
    $options = [CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>15,CURLOPT_COOKIEJAR=>$cookieFile,CURLOPT_COOKIEFILE=>$cookieFile,
        CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_HTTPHEADER=>array_merge(['Content-Type: application/json'], $headers)];
    if ($data !== null) $options[CURLOPT_POSTFIELDS] = json_encode($data, JSON_UNESCAPED_UNICODE);
    curl_setopt_array($ch,$options);
    $raw = curl_exec($ch); $status = curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
    return [$status,is_string($raw) ? json_decode($raw,true) : null,$raw];
}
function smokeAssert(bool $condition, string $label): void {
    global $checks;
    if (!$condition) throw new RuntimeException($label);
    $checks++; echo "PASS {$label}\n";
}
try {
    [$status,,$html] = smokeRequest('/dashboard/');
    smokeAssert($status===200 && str_contains($html,'modalConsentRow'), 'deployed dashboard includes consent controls');
    [$status,,$js] = smokeRequest('/dashboard/js/app.js');
    smokeAssert($status===200 && str_contains($js,'updateTicketConsent'), 'deployed JavaScript is current');
    foreach (['/.env','/src/config/whatsapp.php','/database/migration_notification_consent.sql','/scripts/process_notifications.php'] as $path) {
        smokeAssert(smokeRequest($path)[0]===403, 'private path blocked: ' . $path);
    }
    smokeAssert(smokeRequest('/api/tiket.php')[0]===401, 'anonymous ticket access denied');
    $pdo->prepare('INSERT INTO users (username,password,nama_lengkap,role) VALUES (?,?,?,?)')
        ->execute([$userName,password_hash($password,PASSWORD_BCRYPT),'Temporary deployment smoke test','CS']);
    $userId = $pdo->lastInsertId();
    [$status,$body] = smokeRequest('/api/auth.php?action=login','POST',['username'=>$userName,'password'=>$password]);
    smokeAssert($status===200 && ($body['status']??'')==='SUCCESS', 'login succeeds');
    $csrf = $body['csrf_token'];
    [$status,$body] = smokeRequest('/api/auth.php?action=check');
    smokeAssert($status===200 && !empty($body['authenticated']), 'login session persists across HTTP requests');
    smokeAssert(smokeRequest('/api/tiket.php')[0]===200, 'authenticated dashboard can read tickets');
    smokeAssert(smokeRequest('/api/tiket.php','POST',['no_tiket'=>$ticketNumber,'status_tiket'=>'IN_PROGRESS'])[0]===403, 'ticket mutations require CSRF');
    $damage = $pdo->query('SELECT kode_kerusakan FROM kerusakan LIMIT 1')->fetchColumn();
    $pdo->prepare('INSERT INTO tiket_gangguan (no_tiket,no_wa,kode_kerusakan,detail_diagnosa,wa_consent) VALUES (?,?,?,?,0)')
        ->execute([$ticketNumber,'0000000000',$damage,'Temporary deployment smoke test']);
    $ticketId = $pdo->lastInsertId();
    foreach (['IN_PROGRESS','RESOLVED'] as $state) {
        [$status,$body] = smokeRequest('/api/tiket.php','POST',['no_tiket'=>$ticketNumber,'status_tiket'=>$state,'catatan_customer'=>'Pengujian deployment'], ['X-CSRF-Token: '.$csrf]);
        smokeAssert($status===200 && ($body['status']??'')==='SUCCESS' && !empty($body['notif_skipped_reason']) && empty($body['notif_id']), 'status '.$state.' saved without sending to unconsented test number');
    }
    [$status,$body] = smokeRequest('/api/tiket.php','POST',['action'=>'set_consent','no_tiket'=>$ticketNumber,'wa_consent'=>true,'source'=>'Simulated permission for invalid smoke-test number only'], ['X-CSRF-Token: '.$csrf]);
    smokeAssert($status===200 && ($body['status']??'')==='SUCCESS', 'consent can be recorded through dashboard API');
    [$status,$body] = smokeRequest('/api/tiket.php','POST',['action'=>'set_consent','no_tiket'=>$ticketNumber,'wa_consent'=>false,'source'=>'Smoke test complete'], ['X-CSRF-Token: '.$csrf]);
    smokeAssert($status===200 && ($body['status']??'')==='SUCCESS', 'consent can be revoked through dashboard API');
    $appSecret = (string)env('WA_APP_SECRET','');
    if ($localMode && $appSecret === '') {
        smokeAssert(smokeRequest('/api/webhook_wa.php','POST',['entry'=>[]])[0]===503, 'local dashboard works while unconfigured Meta webhook stays disabled');
    } else {
        smokeAssert($appSecret !== '', 'webhook app secret configured');
        smokeAssert(smokeRequest('/api/webhook_wa.php','POST',['entry'=>[]])[0]===403, 'unsigned webhook rejected');
        $payload = ['entry'=>[]];
        $signature = 'sha256='.hash_hmac('sha256',json_encode($payload),$appSecret);
        smokeAssert(smokeRequest('/api/webhook_wa.php','POST',$payload,['X-Hub-Signature-256: '.$signature])[0]===200, 'signed empty webhook accepted');
    }
    [$status,,$challenge] = smokeRequest('/api/webhook_wa.php?' . http_build_query(['hub.mode'=>'subscribe','hub.verify_token'=>env('WA_WEBHOOK_VERIFY_TOKEN'),'hub.challenge'=>'fiberassist-smoke']));
    smokeAssert($status===200 && $challenge==='fiberassist-smoke', 'Meta webhook verification remains functional');
    echo "{$checks} local HTTP checks passed; no WhatsApp messages sent.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Deployment smoke test failed: '.$e->getMessage()."\n");
    $failed = true;
} finally {
    if ($ticketId) {
        foreach (['notifikasi_antrean','tiket_status_history','tiket_consent_history'] as $table) {
            $pdo->prepare("DELETE FROM {$table} WHERE id_tiket = ?")->execute([$ticketId]);
        }
        $pdo->prepare('DELETE FROM tiket_gangguan WHERE id_tiket = ? AND no_tiket = ?')->execute([$ticketId,$ticketNumber]);
    }
    if ($userId) $pdo->prepare('DELETE FROM users WHERE id_user = ? AND username = ?')->execute([$userId,$userName]);
    smokeRequest('/api/auth.php?action=logout','POST');
    @unlink($cookieFile);
}
exit(!empty($failed) ? 1 : 0);
