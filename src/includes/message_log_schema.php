<?php
/** Upgrade either historical message_logs layout in place; keep IDs and original bodies. */
function ensureMessageLogSchema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS message_logs (
        id_log INT AUTO_INCREMENT PRIMARY KEY, wa_id VARCHAR(20) NOT NULL,
        message_id VARCHAR(255) NULL UNIQUE, direction ENUM('INBOUND','OUTBOUND') NOT NULL DEFAULT 'OUTBOUND',
        message_type VARCHAR(50) DEFAULT 'text', message_content TEXT NULL,
        status VARCHAR(50) DEFAULT 'pending', error_code VARCHAR(50) NULL,
        error_title VARCHAR(255) NULL, error_message TEXT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $columns = [];
    foreach ($pdo->query('SHOW COLUMNS FROM message_logs') as $row) $columns[$row['Field']] = $row;
    foreach ([
        'direction' => "ENUM('INBOUND','OUTBOUND') NOT NULL DEFAULT 'OUTBOUND'",
        'message_type' => "VARCHAR(50) DEFAULT 'text'",
        'message_content' => 'TEXT NULL'
    ] as $name => $definition) {
        if (!isset($columns[$name])) $pdo->exec("ALTER TABLE message_logs ADD COLUMN {$name} {$definition}");
    }
    if (strtolower($columns['status']['Type']) !== 'varchar(50)') {
        $pdo->exec("ALTER TABLE message_logs MODIFY COLUMN status VARCHAR(50) DEFAULT 'pending'");
    }
    if (isset($columns['message_body'])) {
        if ($columns['message_body']['Null'] === 'NO') {
            $pdo->exec('ALTER TABLE message_logs MODIFY COLUMN message_body TEXT NULL');
        }
        $pdo->exec('UPDATE message_logs SET message_content = message_body WHERE message_content IS NULL AND message_body IS NOT NULL');
    }
    $unique = [];
    foreach ($pdo->query('SHOW INDEX FROM message_logs') as $index) {
        if ((int)$index['Non_unique'] === 0) $unique[$index['Key_name']][] = $index['Column_name'];
    }
    if (!in_array(['message_id'], $unique, true)) {
        $duplicates = $pdo->query("SELECT COUNT(*) FROM (SELECT message_id FROM message_logs
            WHERE message_id IS NOT NULL GROUP BY message_id HAVING COUNT(*) > 1) duplicates")->fetchColumn();
        if ($duplicates) throw new RuntimeException('Duplicate message IDs must be reconciled before enabling webhook deduplication; original logs preserved.');
        $pdo->exec('ALTER TABLE message_logs ADD UNIQUE INDEX uq_message_logs_message_id (message_id)');
    }
}
