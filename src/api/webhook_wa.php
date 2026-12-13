<?php
/**
 * Webhook Receiver Meta WhatsApp Cloud API (Official)
 * Endpoint: GET/POST /api/webhook_wa.php
 */

require_once __DIR__ . '/../config/env.php';
require_once __DIR__ . '/../includes/whatsapp_webhook.php';
require_once __DIR__ . '/../includes/webhook_signature.php';

// No CORS needed for webhook - Meta will call this directly
header('Content-Type: application/json');

$verifyToken = env('WA_WEBHOOK_VERIFY_TOKEN', '');

// ==========================================
// 1. VERIFIKASI WEBHOOK META (HTTP GET)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $mode = $_GET['hub_mode'] ?? $_GET['hub.mode'] ?? null;
    $token = $_GET['hub_verify_token'] ?? $_GET['hub.verify_token'] ?? null;
    $challenge = $_GET['hub_challenge'] ?? $_GET['hub.challenge'] ?? null;

    if ($verifyToken !== '' && $mode === 'subscribe' && is_string($token) && hash_equals($verifyToken, $token)) {
        http_response_code(200);
        echo $challenge;
        exit();
    } else {
        http_response_code(403);
        echo "Forbidden: Invalid Verify Token";
        exit();
    }
}

// ==========================================
// 2. TERIMA PESAN MASUK & STATUS WHATSAPP (HTTP POST)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $rawInput = file_get_contents('php://input');
    $appSecret = (string)env('WA_APP_SECRET', '');
    if ($appSecret === '') {
        error_log('WhatsApp webhook disabled: WA_APP_SECRET is not configured.');
        http_response_code(503);
        echo json_encode(['status' => 'ERROR', 'message' => 'Webhook configuration incomplete.']);
        exit();
    }
    if (!isValidWhatsAppWebhookSignature($rawInput, $_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? null, $appSecret)) {
        http_response_code(403);
        echo json_encode(['status' => 'ERROR', 'message' => 'Invalid webhook signature.']);
        exit();
    }
    $data = json_decode($rawInput, true);

    if (!is_array($data)) {
        http_response_code(400);
        echo json_encode(['status' => 'ERROR', 'message' => 'Invalid JSON']);
        exit();
    }
    require_once __DIR__ . '/../config/database.php';
    try {
        processWhatsAppWebhook($pdo, $data);
        echo json_encode(['status' => 'SUCCESS']);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('WhatsApp webhook: ' . $e->getMessage());
        http_response_code(500); // Let Meta retry instead of acknowledging lost updates.
        echo json_encode(['status' => 'ERROR']);
    }
    exit();
}
http_response_code(405);
