<?php
/** Run every minute using cron; API autostart only accelerates the first attempt. */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}
require_once __DIR__ . '/../src/config/database.php';
require_once __DIR__ . '/../src/includes/notification_worker.php';
$options = getopt('', ['id:', 'check', 'quiet']);
try {
    if (isset($options['check'])) {
        $schema = $pdo->query("SHOW COLUMNS FROM notifikasi_antrean LIKE 'delivery_status'")->fetch();
        if (!$schema || !str_contains($schema['Type'], "'PROCESSING'") || !str_contains($schema['Type'], "'UNKNOWN'")) {
            throw new RuntimeException('Apply database/migration_notification_reliability.sql first.');
        }
        $columns = $pdo->query('SHOW COLUMNS FROM message_logs')->fetchAll(PDO::FETCH_COLUMN);
        foreach (['direction','message_type','message_content'] as $column) {
            if (!in_array($column, $columns, true)) throw new RuntimeException('Run scripts/migrate_notifications.php: legacy message_logs schema detected.');
        }
        $pending = $pdo->query("SELECT COUNT(*) FROM notifikasi_antrean WHERE delivery_status = 'PENDING'")->fetchColumn();
        echo "Queue schema ready. Pending: {$pending}. No messages sent.\n";
        exit(0);
    }
    $processed = processTicketNotifications($pdo, isset($options['id']) ? (int)$options['id'] : null);
    if ($processed > 0 || !isset($options['quiet'])) echo "Processed: {$processed}\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Notification worker failed; see PHP error log.\n");
    exit(1);
}
