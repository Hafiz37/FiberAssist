<?php
require_once __DIR__ . '/whatsapp_helper.php';
require_once __DIR__ . '/ForwardChaining.php';

function processWhatsAppWebhook(PDO $pdo, array $data, ?callable $replySender = null) {
    $replySender = $replySender ?? 'sendWhatsAppTextMessage';
    try {
        foreach ($data['entry'] ?? [] as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                $value = $change['value'] ?? [];
                foreach ($value['statuses'] ?? [] as $status) {
                    recordWhatsAppStatus($pdo, $status);
                }
                foreach ($value['messages'] ?? [] as $message) {
                    $noWa = normalizeWhatsAppNumber($message['from'] ?? '');
                    $messageId = $message['id'] ?? null;
                    if (!$noWa || !$messageId) continue;
                    $type = $message['type'] ?? '';
                    $input = null;
                    if ($type === 'text') $input = trim($message['text']['body'] ?? '');
                    if ($type === 'interactive') $input = $message['interactive']['button_reply']['id'] ?? $message['interactive']['list_reply']['id'] ?? null;
                    if ($type === 'button') $input = $message['button']['payload'] ?? $message['button']['text'] ?? null;
                    $pdo->beginTransaction();
                    // Meta retries webhooks. Persist deduplication with diagnosis changes.
                    $stmt = $pdo->prepare("INSERT IGNORE INTO message_logs
                        (wa_id, message_id, direction, message_type, message_content, status)
                        VALUES (?, ?, 'INBOUND', ?, ?, 'received')");
                    $stmt->execute([$noWa, $messageId, $type, $input]);
                    if ($stmt->rowCount() === 0) {
                        $pdo->rollBack();
                        continue;
                    }
                    $reply = null;
                    if ($input !== null && $input !== '') {
                        $engine = new ForwardChainingEngine($pdo);
                        $result = $engine->processInput($noWa, $input);
                        $reply = $result['message'] ?? 'Maaf, sistem sedang mengalami kendala.';
                    }
                    // Run AFTER diagnosis so the ticket created by this message is included.
                    // Use event time, not retry receipt time; media messages also open the window.
                    $timestamp = min(time(), (int)($message['timestamp'] ?? 0));
                    if ($timestamp > 0) {
                        $localWa = str_starts_with($noWa, '62') ? '0' . substr($noWa, 2) : $noWa;
                        $pdo->prepare("UPDATE tiket_gangguan SET last_customer_msg_at =
                            GREATEST(COALESCE(last_customer_msg_at, FROM_UNIXTIME(?)), FROM_UNIXTIME(?))
                            WHERE no_wa IN (?, ?, ?)")
                            ->execute([$timestamp, $timestamp, $noWa, $localWa, '+' . $noWa]);
                    }
                    $pdo->commit();
                    if ($reply !== null) $replySender($noWa, $reply);
                }
            }
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}
