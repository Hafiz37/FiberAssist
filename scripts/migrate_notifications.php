<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit(); }
require_once __DIR__ . '/../src/config/database.php';
require_once __DIR__ . '/../src/includes/message_log_schema.php';
function hasNotificationColumn(PDO $pdo, string $table, string $column): bool {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?');
    $stmt->execute([$table, $column]);
    return (bool)$stmt->fetchColumn();
}
try {
    ensureMessageLogSchema($pdo);
    if (!hasNotificationColumn($pdo, 'tiket_gangguan', 'wa_consent')) {
        $pdo->exec(file_get_contents(__DIR__ . '/../database/migration_ticket_notifications.sql'));
    }
    $pdo->exec(file_get_contents(__DIR__ . '/../database/migration_notification_reliability.sql'));
    if (!hasNotificationColumn($pdo, 'tiket_gangguan', 'wa_consent_recorded_at')) {
        $pdo->exec(file_get_contents(__DIR__ . '/../database/migration_notification_consent.sql'));
    } else {
        // Recover safely if the column ALTER committed but table creation was interrupted.
        $sql = file_get_contents(__DIR__ . '/../database/migration_notification_consent.sql');
        $pdo->exec(substr($sql, strpos($sql, 'CREATE TABLE')));
    }
    echo "Notification migrations ready. Existing tickets and history preserved.\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Notification migration failed: " . $e->getMessage() . "\n");
    exit(1);
}
