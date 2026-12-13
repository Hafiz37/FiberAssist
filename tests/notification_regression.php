<?php
/** Real MySQL integration tests in a disposable schema; no outbound network calls. */
require_once __DIR__ . '/../src/config/env.php';
require_once __DIR__ . '/../src/includes/notification_worker.php';
require_once __DIR__ . '/../src/includes/whatsapp_webhook.php';
require_once __DIR__ . '/../src/includes/webhook_signature.php';
require_once __DIR__ . '/../src/includes/message_log_schema.php';
$admin = new PDO('mysql:host=' . env('DB_HOST') . ';charset=utf8mb4', env('DB_USER'), env('DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'fiberassist_test_' . bin2hex(random_bytes(6));
$admin->exec("CREATE DATABASE `{$schema}`");
$checks = 0;
function check($condition, $message) {
    global $checks;
    if (!$condition) throw new RuntimeException($message);
    $checks++;
    echo "PASS {$message}\n";
}
function api(array $body, array $options = []) {
    $process = proc_open([PHP_BINARY, __DIR__ . '/ticket_api_fixture.php'], [['pipe','r'], ['pipe','w'], ['pipe','w']], $pipes);
    fwrite($pipes[0], json_encode(['body' => $body] + $options)); fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]); fclose($pipes[1]);
    $err = stream_get_contents($pipes[2]); fclose($pipes[2]);
    $code = proc_close($process);
    if ($code !== 0 || $err) throw new RuntimeException("API runtime error: {$err} {$out}");
    return json_decode($out, true, 512, JSON_THROW_ON_ERROR);
}
function job(PDO $pdo, $id) {
    $stmt = $pdo->prepare('SELECT * FROM notifikasi_antrean WHERE id = ?'); $stmt->execute([$id]); return $stmt->fetch();
}
try {
    putenv('DB_NAME=' . $schema);
    putenv('NOTIFICATION_AUTOSTART=false');
    $dsn = 'mysql:host=' . env('DB_HOST') . ';dbname=' . $schema . ';charset=utf8mb4';
    $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false];
    $pdo = new PDO($dsn, env('DB_USER'), env('DB_PASS'), $options);
    $other = new PDO($dsn, env('DB_USER'), env('DB_PASS'), $options);
    $sql = file_get_contents(__DIR__ . '/../database/dataset_sistem_pakar.sql');
    $sql = preg_replace('/^(CREATE DATABASE|USE) .*;\s*$/m', '', $sql);
    $pdo->exec($sql);
    // Reproduce the actual legacy deployment, not only a clean-install database.
    $pdo->exec('DROP TABLE message_logs');
    $pdo->exec("CREATE TABLE message_logs (
        id INT AUTO_INCREMENT PRIMARY KEY, wa_id VARCHAR(20) NOT NULL, message_id VARCHAR(255),
        message_body TEXT NOT NULL, status ENUM('sent','delivered','read','failed'),
        error_code VARCHAR(50), error_title VARCHAR(255), error_message TEXT, http_code INT,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    )");
    $pdo->exec("INSERT INTO message_logs (wa_id,message_id,message_body,status,http_code)
        VALUES ('628000000000','legacy-message','Existing log to preserve','sent',200)");
    ensureMessageLogSchema($pdo);
    ensureMessageLogSchema($pdo);
    $legacy = $pdo->query("SELECT * FROM message_logs WHERE id=1")->fetch();
    check($legacy['message_body']==='Existing log to preserve' && $legacy['message_content']===$legacy['message_body'] && $legacy['status']==='sent', 'legacy log migration preserves original ID, body and status');

    $pdo->exec(file_get_contents(__DIR__ . '/../database/migration_ticket_notifications.sql'));
    $pdo->exec(file_get_contents(__DIR__ . '/../database/migration_notification_reliability.sql'));
    $pdo->exec(file_get_contents(__DIR__ . '/../database/migration_notification_reliability.sql'));
    check(true, 'reliability migration is repeatable');
    $pdo->exec(file_get_contents(__DIR__ . '/../database/migration_notification_consent.sql'));
    $pdo->exec("INSERT INTO tiket_gangguan (no_tiket,no_wa,kode_kerusakan,detail_diagnosa,last_customer_msg_at) VALUES ('TEST-1','081234567890','K01','test',NOW())");
    $body = ['no_tiket'=>'TEST-1', 'status_tiket'=>'IN_PROGRESS'];
    check(api($body, ['authenticated'=>false])['code'] === 401, 'anonymous status update rejected');
    check(api([], ['authenticated'=>false,'method'=>'GET'])['code'] === 401, 'anonymous ticket/history read rejected');
    check(api($body, ['csrf'=>'wrong'])['code'] === 403, 'CSRF failure rejected');
    $initial = $pdo->query("SELECT * FROM tiket_gangguan WHERE no_tiket='TEST-1'")->fetch();
    check((int)$initial['wa_consent'] === 0 && !hasRecordedWhatsAppConsent($initial), 'new tickets do not assume consent');
    check(!hasRecordedWhatsAppConsent(['wa_consent'=>1]), 'legacy default flag is not verified consent');
    check(api(['action'=>'set_consent','no_tiket'=>'TEST-1','wa_consent'=>true,'source'=>''])['code']===400, 'consent requires evidence/source');
    check(api(['action'=>'set_consent','no_tiket'=>'TEST-1','wa_consent'=>true,'source'=>'Simulated customer permission'])['code']===200, 'operator can record consent with evidence');
    check((int)$pdo->query('SELECT changed_by_user_id FROM tiket_consent_history LIMIT 1')->fetchColumn()===1, 'consent audit records operator');
    check(api(['action'=>'set_consent','no_tiket'=>'TEST-1','wa_consent'=>false])['code']===200, 'operator can revoke without a note');
    check(api(['action'=>'set_consent','no_tiket'=>'TEST-1','wa_consent'=>true,'confirmed'=>true])['code']===200, 'checked consent can be recorded without a note');
    check((int)$pdo->query("SELECT wa_consent FROM tiket_gangguan WHERE no_tiket='TEST-1'")->fetchColumn()===1, 'checked consent is active');
    $result = api($body); $first = $result['body']['notif_id'] ?? null;
    check($result['code'] === 200 && $first, 'authenticated status change queues a message');
    check($pdo->query('SELECT changed_by_username FROM tiket_status_history LIMIT 1')->fetchColumn() === 'regression', 'history records authenticated operator');
    api($body);
    check((int)$pdo->query('SELECT COUNT(*) FROM notifikasi_antrean')->fetchColumn() === 1, 'same status does not duplicate queue');
    check(api(['no_tiket'=>'TEST-1','status_tiket'=>'RESOLVED'])['code'] === 400, 'resolution requires customer note');
    check(api($body + ['catatan_customer'=>[]])['code'] === 400, 'array note rejected without fatal error');
    api(['no_tiket'=>'TEST-1','status_tiket'=>'OPEN']);
    $result = api($body); $second = $result['body']['notif_id'];
    check($second != $first && job($pdo,$first)['delivery_status'] === 'CANCELLED', 'rapid repeated transition gets a distinct event and cancels old queue');
    check(api(['action'=>'resend','notif_id'=>$first])['code'] === 409, 'cancelled stale notification cannot be resent');
    $sends = 0;
    $sender = function ($row,$within) use (&$sends,$pdo,$other) {
        $sends++;
        check($within, 'recent customer message selects text path');
        processTicketNotifications($other, (int)$row['id'], function () { throw new RuntimeException('duplicate worker send'); });
        recordWhatsAppStatus($pdo,['id'=>'wamid.test1','status'=>'read','recipient_id'=>$row['no_wa']]);
        logMessageToDatabase($row['no_wa'], $row['pesan'], 200, [], 'wamid.test1');
        return ['success'=>true,'message_id'=>'wamid.test1'];
    };
    processTicketNotifications($pdo,$second,$sender);
    check($sends === 1 && job($pdo,$second)['delivery_status'] === 'READ', 'overlapping workers send once and early webhook remains READ');
    check(api(['action'=>'resend','notif_id'=>$second])['code'] === 409, 'already delivered notification cannot be resent');
    recordWhatsAppStatus($pdo,['id'=>'wamid.test1','status'=>'sent']);
    recordWhatsAppStatus($pdo,['id'=>'wamid.test1','status'=>'failed','recipient_id'=>'6281234567890']);
    check(job($pdo,$second)['delivery_status'] === 'READ', 'late sent/failed callbacks cannot regress READ');
    recordWhatsAppStatus($pdo,['id'=>'wamid.other','status'=>'failed','recipient_id'=>'6281234567890','errors'=>[['message'=>'other message failed']]]);
    check($pdo->query("SELECT status FROM message_logs WHERE message_id='wamid.test1'")->fetchColumn() === 'read', 'failure matched by message ID, not recipient');
    $r = api(['no_tiket'=>'TEST-1','status_tiket'=>'RESOLVED','catatan_customer'=>'Kabel diperbaiki']); $resolved = $r['body']['notif_id'];
    check(api(['no_tiket'=>'TEST-1','status_tiket'=>'RESOLVED'])['code'] === 200, 'same resolved status is idempotent without another note');
    $pdo->exec("UPDATE tiket_gangguan SET last_customer_msg_at = DATE_SUB(NOW(), INTERVAL 25 HOUR)");
    processTicketNotifications($pdo,$resolved,function ($row,$within) {
        check(!$within && $row['template_name']==='tiket_selesai', 'old customer window selects configured template');
        return ['success'=>false,'retryable'=>true,'curl_error'=>'temporary'];
    });
    check(job($pdo,$resolved)['delivery_status'] === 'PENDING' && job($pdo,$resolved)['retry_count']==1, 'transient error schedules retry');
    processTicketNotifications($pdo,$resolved,function () { throw new RuntimeException('retry ran too soon'); });
    check(true, 'targeted worker respects retry deadline');
    $pdo->exec("UPDATE notifikasi_antrean SET next_retry_at=NOW() WHERE id=".(int)$resolved);
    processTicketNotifications($pdo,$resolved,function () { return ['success'=>false,'unknown'=>true,'curl_error'=>'timeout']; });
    check(job($pdo,$resolved)['delivery_status'] === 'UNKNOWN', 'ambiguous timeout is not automatically resent');
    check(api(['action'=>'resend','notif_id'=>$resolved])['code'] === 409, 'unknown result requires manual investigation');
    // Simulate a definite provider failure to exercise the permitted retry route.
    $pdo->exec("UPDATE notifikasi_antrean SET delivery_status='FAILED',retry_count=3,wa_message_id='old',sent_at=NOW() WHERE id=".(int)$resolved);
    check(api(['action'=>'resend','notif_id'=>$resolved])['code'] === 200, 'latest definite failure can be retried');
    $retry = job($pdo,$resolved);
    check($retry['retry_count']==0 && $retry['wa_message_id']===null && $retry['sent_at']===null, 'manual retry resets attempts and old delivery metadata');
    check(api(['action'=>'resend','notif_id'=>$resolved])['code'] === 409, 'double resend request cannot reset a pending attempt');
    check(api(['action'=>'set_consent','no_tiket'=>'TEST-1','wa_consent'=>false,'source'=>'Customer asked to stop'])['code']===200, 'operator can revoke consent');
    processTicketNotifications($pdo,$resolved,function () { throw new RuntimeException('sent without consent'); });
    check(job($pdo,$resolved)['delivery_status'] === 'CANCELLED', 'withdrawn consent cancels pending send');
    api(['action'=>'set_consent','no_tiket'=>'TEST-1','wa_consent'=>true,'source'=>'Customer reauthorized updates']);
    $r = api($body); $latest=$r['body']['notif_id'];
    $pdo->exec("UPDATE notifikasi_antrean SET template_name=NULL WHERE id=".(int)$latest);
    processTicketNotifications($pdo,$latest,function () { throw new RuntimeException('sent text outside window'); });
    check(job($pdo,$latest)['delivery_status'] === 'FAILED', 'missing template never falls back to expired text window');
    $pdo->exec("UPDATE notifikasi_antrean SET delivery_status='PROCESSING',updated_at=DATE_SUB(NOW(),INTERVAL 6 MINUTE) WHERE id=".(int)$latest);
    processTicketNotifications($pdo,null,function () { throw new RuntimeException('resent crashed job'); });
    check(job($pdo,$latest)['delivery_status'] === 'UNKNOWN', 'crashed worker becomes UNKNOWN without resending');
    check(!isWithin24HourWindow(date('Y-m-d H:i:s',time()+3600)), 'future timestamp is not an open service window');
    $replies = [];
    $replySender = function ($to, $text) use (&$replies) { $replies[] = $text; };
    $now = time();
    $messages = [];
    foreach (['START','1','1'] as $i => $text) {
        $messages[] = ['id'=>'inbound-test-'.$i,'from'=>'628111222333','type'=>'text','timestamp'=>(string)$now,'text'=>['body'=>$text]];
    }
    $payload = ['entry'=>[['changes'=>[['value'=>[
        'statuses'=>[['id'=>'batch-a','status'=>'delivered'],['id'=>'batch-b','status'=>'read']],
        'messages'=>$messages
    ]]]]]];
    processWhatsAppWebhook($pdo,$payload,$replySender);
    $created = $pdo->query("SELECT *, UNIX_TIMESTAMP(last_customer_msg_at) AS msg_ts FROM tiket_gangguan WHERE no_wa='628111222333'")->fetch();
    check($created && (int)$created['msg_ts'] === $now, 'newly created ticket tracks last customer message');
    check($created['status_tiket']==='OPEN' && str_contains(end($replies),'OPEN — MENUNGGU PENANGANAN'), 'initial bot reply matches OPEN table status');
    check(count($replies) === 3 && (int)$pdo->query("SELECT COUNT(*) FROM message_logs WHERE message_id IN ('batch-a','batch-b')")->fetchColumn()===2, 'all messages and statuses in webhook batch processed');
    processWhatsAppWebhook($pdo,$payload,$replySender);
    check(count($replies)===3 && (int)$pdo->query("SELECT COUNT(*) FROM tiket_gangguan WHERE no_wa='628111222333'")->fetchColumn()===1, 'duplicate webhook does not advance diagnosis or create another ticket');
    $payload['entry'][0]['changes'][0]['value'] = ['messages'=>[['id'=>'image-event','from'=>'628111222333','type'=>'image','timestamp'=>(string)($now-3600)]]];
    processWhatsAppWebhook($pdo,$payload,$replySender);
    check((int)$pdo->query("SELECT UNIX_TIMESTAMP(last_customer_msg_at) FROM tiket_gangguan WHERE no_wa='628111222333'")->fetchColumn()===$now, 'delayed media event cannot extend or regress service window');
    $list = api([],['method'=>'GET']);
    check($list['code']===200 && count($list['body']['data'])===2, 'ticket dashboard query supports mixed table collations');
    $raw = '{"entry":[]}';
    $secret = 'test-secret-only';
    $signature = 'sha256=' . hash_hmac('sha256', $raw, $secret);
    check(isValidWhatsAppWebhookSignature($raw,$signature,$secret), 'valid Meta HMAC signature accepted');
    check(!isValidWhatsAppWebhookSignature($raw.' ',$signature,$secret), 'tampered webhook body rejected');
    check(!isValidWhatsAppWebhookSignature($raw,null,$secret), 'missing signature rejected');
    check(!isValidWhatsAppWebhookSignature($raw,$signature,''), 'missing app secret fails closed');
    check(!isValidWhatsAppWebhookSignature($raw,'sha256=invalid',$secret), 'malformed signature rejected');
    echo "{$checks} checks passed; no WhatsApp messages sent.\n";
} finally {
    $pdo = null; $other = null;
    $admin->exec("DROP DATABASE `{$schema}`");
}
