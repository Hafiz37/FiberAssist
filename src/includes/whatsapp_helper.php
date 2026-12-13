<?php

function normalizeWhatsAppNumber($to) {
    $digits = preg_replace('/[^0-9]/', '', (string)$to);
    if (substr($digits, 0, 1) === '0') {
        $digits = '62' . substr($digits, 1);
    }
    return $digits;
}

function isValidWhatsAppNumber($to) {
    $digits = normalizeWhatsAppNumber($to);
    return preg_match('/^[1-9][0-9]{8,14}$/', $digits) === 1;
}

function isWithin24HourWindow($lastCustomerMsgAt) {
    if (empty($lastCustomerMsgAt)) {
        return false;
    }
    $ts = strtotime($lastCustomerMsgAt);
    if ($ts === false) {
        return false;
    }
    return $ts <= time() && (time() - $ts) < 86400;
}

function buildTicketNotificationMessage($noTiket, $statusTiket, $catatanCustomer = null) {
    switch ($statusTiket) {
        case 'IN_PROGRESS':
            $msg = "Halo, komplain Anda dengan nomor tiket {$noTiket} sedang DIPROSES oleh tim kami. Kami akan mengabarkan kembali setelah penanganan selesai. Terima kasih.";
            if (!empty(trim((string)$catatanCustomer))) {
                $msg .= "\n\nCatatan penanganan: " . trim((string)$catatanCustomer);
            }
            return $msg;
        case 'RESOLVED':
            $msg = "Halo, penanganan komplain Anda dengan nomor tiket {$noTiket} telah SELESAI. Silakan periksa kembali koneksi internet Anda. Jika masih mengalami kendala, balas pesan ini dengan menyertakan nomor tiket tersebut.";
            if (!empty(trim((string)$catatanCustomer))) {
                $msg .= "\n\nCatatan penanganan: " . trim((string)$catatanCustomer);
            }
            return $msg;
        case 'OPEN':
            return "Halo, komplain Anda dengan nomor tiket {$noTiket} telah kami TERIMA dan sedang menunggu antrean penanganan tim kami. Terima kasih.";
        default:
            return "Halo, status komplain Anda dengan nomor tiket {$noTiket} telah diperbarui menjadi {$statusTiket}.";
    }
}

function sendWhatsAppTextMessage($to, $textMessage) {
    return sendWhatsAppPayload($to, [
        'type' => 'text',
        'text' => ['preview_url' => false, 'body' => (string)$textMessage]
    ], (string)$textMessage);
}

function sendWhatsAppTemplateMessage($to, $templateName, $languageCode = 'id', $bodyParams = []) {
    $template = ['name' => $templateName, 'language' => ['code' => $languageCode]];
    if ($bodyParams) {
        $template['components'] = [[
            'type' => 'body',
            'parameters' => array_map(function ($value) {
                return ['type' => 'text', 'text' => (string)$value];
            }, $bodyParams)
        ]];
    }
    return sendWhatsAppPayload($to, ['type' => 'template', 'template' => $template],
        "[TEMPLATE:{$templateName}] " . json_encode($bodyParams, JSON_UNESCAPED_UNICODE));
}

function sendWhatsAppPayload($to, array $payload, $logText) {
    $config = require __DIR__ . '/../config/whatsapp.php';
    $to = normalizeWhatsAppNumber($to);
    $payload += ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => $to];
    $ch = curl_init($config['api_url']);
    curl_setopt_array($ch, [
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $config['access_token'], 'Content-Type: application/json'],
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2
    ]);
    $response = curl_exec($ch);
    $curlErr = curl_error($ch);
    $curlErrno = curl_errno($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $responseData = is_string($response) ? json_decode($response, true) : null;
    $responseData = is_array($responseData) ? $responseData : [];
    $messageId = $responseData['messages'][0]['id'] ?? null;
    // A 2xx without a message ID is not evidence of delivery/acceptance.
    $success = $httpCode >= 200 && $httpCode < 300 && is_string($messageId) && $messageId !== '';
    $unknown = (!$success && ($httpCode === 0 || ($httpCode >= 200 && $httpCode < 300)))
        && !in_array($curlErrno, [CURLE_COULDNT_RESOLVE_HOST, CURLE_COULDNT_CONNECT], true);
    logMessageToDatabase($to, $logText, $httpCode, $responseData, $messageId, $payload['type']);
    return [
        'success' => $success, 'unknown' => $unknown,
        'retryable' => !$unknown && ($httpCode === 429 || $httpCode >= 500 || $httpCode === 0),
        'http_code' => $httpCode, 'response' => $responseData,
        'curl_error' => $curlErr, 'message_id' => $messageId
    ];
}

function logMessageToDatabase($waId, $messageBody, $httpCode, $response, $messageId = null, $type = 'text') {
    global $pdo;
    try {
        if (!($pdo instanceof PDO)) {
            throw new RuntimeException('Database connection unavailable');
        }
        $response = is_array($response) ? $response : [];
        $status = ($httpCode >= 200 && $httpCode < 300 && $messageId) ? 'sent' : 'failed';
        $error = $response['error'] ?? [];
        // A webhook can arrive before the HTTP request returns. Preserve its status.
        $stmt = $pdo->prepare("
            INSERT INTO message_logs (wa_id, message_id, direction, message_type, message_content, status, error_code, error_title, error_message)
            VALUES (?, ?, 'OUTBOUND', ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE message_type = VALUES(message_type), message_content = VALUES(message_content)
        ");
        $stmt->execute([$waId, $messageId, $type, $messageBody, $status,
            $error['code'] ?? null, $error['message'] ?? null,
            $error['error_data']['details'] ?? ($error ? json_encode($error) : null)]);
    } catch (Throwable $e) {
        error_log('Failed to log message: ' . $e->getMessage());
    }
}

/** Save all delivery receipts by exact message ID, including early receipts. */
function recordWhatsAppStatus(PDO $pdo, array $event) {
    $id = $event['id'] ?? null;
    $status = $event['status'] ?? null;
    if (!is_string($id) || $id === '' || !in_array($status, ['sent', 'delivered', 'read', 'failed'], true)) return;
    $error = $event['errors'][0] ?? [];
    $pdo->beginTransaction();
    try {
        $pdo->prepare("INSERT INTO message_logs (wa_id, message_id, direction, message_type, status)
            VALUES (?, ?, 'OUTBOUND', 'status', 'pending')
            ON DUPLICATE KEY UPDATE message_id = VALUES(message_id)")
            ->execute([$event['recipient_id'] ?? '', $id]);
        // No status may regress after delivery/read; a late 'sent' cannot erase failure.
        $allowed = [
            'sent' => ['pending'], 'failed' => ['pending', 'sent'],
            'delivered' => ['pending', 'sent', 'failed'],
            'read' => ['pending', 'sent', 'failed', 'delivered']
        ][$status];
        $marks = implode(',', array_fill(0, count($allowed), '?'));
        $pdo->prepare("UPDATE message_logs SET status = ?, error_code = ?, error_title = ?, error_message = ?, updated_at = NOW()
            WHERE message_id = ? AND status IN ({$marks})")
            ->execute(array_merge([$status, $error['code'] ?? null, $error['title'] ?? null, $error['message'] ?? null, $id], $allowed));
        syncNotificationDelivery($pdo, $id);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function syncNotificationDelivery(PDO $pdo, $messageId) {
    $pdo->prepare("UPDATE notifikasi_antrean n JOIN message_logs l ON BINARY l.message_id = BINARY n.wa_message_id
        SET n.sent_at = IF(l.status IN ('sent','delivered','read'), COALESCE(n.sent_at, NOW()), n.sent_at),
            n.delivered_at = IF(l.status IN ('delivered','read'), COALESCE(n.delivered_at, NOW()), n.delivered_at),
            n.read_at = IF(l.status = 'read', COALESCE(n.read_at, NOW()), n.read_at),
            n.error_reason = IF(l.status = 'failed', COALESCE(l.error_message, l.error_title, 'WhatsApp delivery failed'), NULL),
            n.delivery_status = UPPER(l.status), n.updated_at = NOW()
        WHERE n.wa_message_id = ? AND n.delivery_status IN ('PROCESSING','SENT','DELIVERED','FAILED','UNKNOWN')
          AND (l.status = 'read'
            OR (l.status = 'delivered' AND n.delivery_status <> 'DELIVERED')
            OR (l.status = 'failed' AND n.delivery_status IN ('PROCESSING','SENT','UNKNOWN'))
            OR (l.status = 'sent' AND n.delivery_status IN ('PROCESSING','UNKNOWN')))")
        ->execute([$messageId]);
}

function handleWhatsAppError($errorCode, $waId, $errorDetails) {
    $logDir = __DIR__ . '/../../logs';
    
    // Create logs directory with secure permissions
    if (!file_exists($logDir)) {
        mkdir($logDir, 0755, true);
    }
    
    switch ($errorCode) {
        case 130497:
            $logMessage = "[ERROR 130497] Country restricted: WA {$waId} - {$errorDetails}\n";
            $logMessage .= "ACTION: Add {$waId} to Test Numbers in Meta Dashboard\n";
            break;
        case 131026:
            $logMessage = "[ERROR 131026] Message undeliverable: WA {$waId}\n";
            break;
        case 131047:
            $logMessage = "[ERROR 131047] Re-engagement message: WA {$waId}\n";
            break;
        default:
            $logMessage = "[ERROR {$errorCode}] {$errorDetails} - WA {$waId}\n";
    }
    
    file_put_contents($logDir . '/whatsapp_errors.log', date('[Y-m-d H:i:s] ') . $logMessage, FILE_APPEND);
    
    return $logMessage;
}
