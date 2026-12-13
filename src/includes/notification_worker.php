<?php
require_once __DIR__ . '/whatsapp_helper.php';
require_once __DIR__ . '/ticket_consent.php';

/** Send due jobs. The optional sender is used by isolated tests, never by HTTP input. */
function processTicketNotifications(PDO $pdo, $targetId = null, ?callable $sender = null) {
    $sender = $sender ?? function ($job, $withinWindow) {
        if ($withinWindow) return sendWhatsAppTextMessage($job['no_wa'], $job['pesan']);
        return sendWhatsAppTemplateMessage($job['no_wa'], $job['template_name'], 'id',
            json_decode($job['template_params'] ?? '[]', true, 512, JSON_THROW_ON_ERROR));
    };
    // A crashed sender may already have reached Meta. Never blindly resend it.
    $pdo->exec("UPDATE notifikasi_antrean SET delivery_status = 'UNKNOWN',
        error_reason = 'Worker terhenti saat pengiriman. Periksa status di Meta sebelum mengirim ulang.'
        WHERE delivery_status = 'PROCESSING' AND updated_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE)");
    $sql = "SELECT id, id_tiket FROM notifikasi_antrean WHERE delivery_status = 'PENDING'
        AND (next_retry_at IS NULL OR next_retry_at <= NOW())";
    $stmt = $pdo->prepare($sql . ($targetId ? ' AND id = ?' : '') . ' ORDER BY id LIMIT 20');
    $stmt->execute($targetId ? [$targetId] : []);
    $jobs = $stmt->fetchAll();
    $processed = 0;
    $database = $pdo->query('SELECT DATABASE()')->fetchColumn();
    foreach ($jobs as $candidate) {
        // Serialize sends for one ticket across cron and automatically started workers.
        $lock = 'fa-notif-' . hash('sha256', $database . ':' . $candidate['id_tiket']);
        $lock = substr($lock, 0, 64);
        $stmt = $pdo->prepare('SELECT GET_LOCK(?, 0)');
        $stmt->execute([$lock]);
        if ((int)$stmt->fetchColumn() !== 1) continue;
        try {
            $pdo->beginTransaction();
            // Same locking order as status changes: ticket, then queue.
            $stmt = $pdo->prepare('SELECT * FROM tiket_gangguan WHERE id_tiket = ? FOR UPDATE');
            $stmt->execute([$candidate['id_tiket']]);
            $ticket = $stmt->fetch();
            $stmt = $pdo->prepare("SELECT *, (next_retry_at IS NULL OR next_retry_at <= NOW()) AS due
                FROM notifikasi_antrean WHERE id = ? FOR UPDATE");
            $stmt->execute([$candidate['id']]);
            $job = $stmt->fetch();
            if (!$job || $job['delivery_status'] !== 'PENDING' || !$job['due']) {
                $pdo->rollBack();
                continue;
            }
            $stmt = $pdo->prepare('SELECT MAX(id) FROM notifikasi_antrean WHERE id_tiket = ?');
            $stmt->execute([$candidate['id_tiket']]);
            $latestId = $stmt->fetchColumn();
            $cancelReason = null;
            if (!$ticket || $ticket['status_tiket'] !== $job['status_tiket'] || $latestId != $job['id']) {
                $cancelReason = 'Tiket dihapus atau notifikasi sudah tertinggal.';
            } elseif (!hasRecordedWhatsAppConsent($ticket)) {
                $cancelReason = 'Persetujuan WhatsApp customer tidak aktif.';
            } elseif (normalizeWhatsAppNumber($ticket['no_wa']) !== $job['no_wa'] || !isValidWhatsAppNumber($job['no_wa'])) {
                $cancelReason = 'Nomor penerima berubah atau tidak valid.';
            }
            if ($cancelReason) {
                $pdo->prepare("UPDATE notifikasi_antrean SET delivery_status = 'CANCELLED', error_reason = ? WHERE id = ?")
                    ->execute([$cancelReason, $job['id']]);
                $pdo->commit();
                continue;
            }
            // Compare TIMESTAMP in database time, independent of PHP/server timezone.
            $stmt = $pdo->prepare('SELECT last_customer_msg_at <= NOW() AND last_customer_msg_at > DATE_SUB(NOW(), INTERVAL 24 HOUR) FROM tiket_gangguan WHERE id_tiket = ?');
            $stmt->execute([$ticket['id_tiket']]);
            $withinWindow = (bool)$stmt->fetchColumn();
            $pdo->prepare("UPDATE notifikasi_antrean SET delivery_status = 'PROCESSING', updated_at = NOW() WHERE id = ?")
                ->execute([$job['id']]);
            $pdo->commit();
            if (!$withinWindow && empty($job['template_name'])) {
                $result = ['success' => false, 'retryable' => false, 'curl_error' => 'Template WhatsApp belum dikonfigurasi untuk pengiriman di luar jendela layanan.'];
            } else {
                $result = $sender($job, $withinWindow);
            }
            $processed++;
            if (!empty($result['success']) && !empty($result['message_id'])) {
                $pdo->prepare("UPDATE notifikasi_antrean SET delivery_status = 'SENT', wa_message_id = ?,
                    sent_at = NOW(), error_reason = NULL, next_retry_at = NULL
                    WHERE id = ? AND delivery_status = 'PROCESSING'")
                    ->execute([$result['message_id'], $job['id']]);
                syncNotificationDelivery($pdo, $result['message_id']);
            } else {
                $attempt = (int)$job['retry_count'] + 1;
                $unknown = !empty($result['unknown']) || !empty($result['success']);
                $retry = !$unknown && !empty($result['retryable']) && $attempt < (int)$job['max_retries'];
                $state = $unknown ? 'UNKNOWN' : ($retry ? 'PENDING' : 'FAILED');
                $error = ($result['curl_error'] ?? '') ?: ($result['response']['error']['message'] ?? 'WhatsApp tidak mengonfirmasi penerimaan pesan.');
                $delay = min(60, 2 ** min($attempt, 6));
                $pdo->prepare("UPDATE notifikasi_antrean SET delivery_status = ?, retry_count = ?, error_reason = ?,
                    next_retry_at = IF(?, DATE_ADD(NOW(), INTERVAL ? MINUTE), NULL), updated_at = NOW()
                    WHERE id = ? AND delivery_status = 'PROCESSING'")
                    ->execute([$state, $attempt, $error, (int)$retry, $delay, $job['id']]);
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            // Leave a committed PROCESSING claim for recovery as UNKNOWN, not duplicate delivery.
            error_log('Notification worker: ' . $e->getMessage());
            throw $e;
        } finally {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
        }
    }
    return $processed;
}
