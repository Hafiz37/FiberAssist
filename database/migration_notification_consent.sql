-- Run once after migration_ticket_notifications.sql.
-- Existing default=1 values are retained as historical data, but are not verified consent.
ALTER TABLE tiket_gangguan
    ALTER COLUMN wa_consent SET DEFAULT 0,
    ADD COLUMN wa_consent_recorded_at DATETIME NULL,
    ADD COLUMN wa_consent_source VARCHAR(255) NULL,
    ADD COLUMN wa_consent_recorded_by INT NULL;

CREATE TABLE IF NOT EXISTS tiket_consent_history (
    id INT AUTO_INCREMENT PRIMARY KEY,
    id_tiket INT NOT NULL,
    no_tiket VARCHAR(30) NOT NULL,
    consent TINYINT(1) NOT NULL,
    source VARCHAR(255) NOT NULL,
    changed_by_user_id INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_consent_ticket (id_tiket, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
