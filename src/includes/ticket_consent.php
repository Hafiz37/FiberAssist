<?php
function hasRecordedWhatsAppConsent(array $ticket): bool {
    return (int)($ticket['wa_consent'] ?? 0) === 1
        && !empty($ticket['wa_consent_recorded_at'])
        && trim((string)($ticket['wa_consent_source'] ?? '')) !== '';
}

function recordTicketWhatsAppConsent(PDO $pdo, string $ticketNumber, bool $consent, string $source, int $userId): bool {
    $source = trim($source);
    if ($source === '' || mb_strlen($source) > 255) {
        throw new InvalidArgumentException('Sumber/bukti persetujuan wajib diisi, maksimal 255 karakter.');
    }
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT id_tiket FROM tiket_gangguan WHERE no_tiket = ? FOR UPDATE');
        $stmt->execute([$ticketNumber]);
        $id = $stmt->fetchColumn();
        if (!$id) {
            $pdo->rollBack();
            return false;
        }
        $pdo->prepare('UPDATE tiket_gangguan SET wa_consent = ?, wa_consent_recorded_at = NOW(),
            wa_consent_source = ?, wa_consent_recorded_by = ? WHERE id_tiket = ?')
            ->execute([(int)$consent, $source, $userId, $id]);
        $pdo->prepare('INSERT INTO tiket_consent_history (id_tiket, no_tiket, consent, source, changed_by_user_id)
            VALUES (?, ?, ?, ?, ?)')->execute([$id, $ticketNumber, (int)$consent, $source, $userId]);
        if (!$consent) {
            $pdo->prepare("UPDATE notifikasi_antrean SET delivery_status = 'CANCELLED',
                error_reason = 'Persetujuan WhatsApp customer dicabut.' WHERE id_tiket = ? AND delivery_status = 'PENDING'")
                ->execute([$id]);
        }
        $pdo->commit();
        return true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}
