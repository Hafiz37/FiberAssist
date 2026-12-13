-- Migration: Ticket Status History & WhatsApp Notification Queue
-- Date: 2026-12-13

ALTER TABLE tiket_gangguan
    ADD COLUMN catatan_customer TEXT NULL AFTER detail_diagnosa,
    ADD COLUMN catatan_internal TEXT NULL AFTER catatan_customer,
    ADD COLUMN wa_consent TINYINT(1) NOT NULL DEFAULT 1 AFTER status_tiket,
    ADD COLUMN last_customer_msg_at TIMESTAMP NULL AFTER wa_consent,
    ADD COLUMN updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER created_at;

CREATE TABLE IF NOT EXISTS tiket_status_history (
    id INT AUTO_INCREMENT PRIMARY KEY,
    id_tiket INT NOT NULL,
    no_tiket VARCHAR(30) NOT NULL,
    status_sebelum ENUM('OPEN', 'IN_PROGRESS', 'RESOLVED') NULL,
    status_baru ENUM('OPEN', 'IN_PROGRESS', 'RESOLVED') NOT NULL,
    changed_by_user_id INT NULL,
    changed_by_username VARCHAR(100) NULL,
    catatan_internal TEXT NULL,
    catatan_customer TEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_history_tiket (no_tiket, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS notifikasi_antrean (
    id INT AUTO_INCREMENT PRIMARY KEY,
    id_tiket INT NOT NULL,
    no_tiket VARCHAR(30) NOT NULL,
    status_tiket ENUM('OPEN', 'IN_PROGRESS', 'RESOLVED') NOT NULL,
    no_wa VARCHAR(20) NOT NULL,
    pesan TEXT NOT NULL,
    template_name VARCHAR(100) NULL,
    template_params JSON NULL,
    idempotency_key VARCHAR(64) NOT NULL UNIQUE,
    delivery_status ENUM('PENDING', 'SENT', 'DELIVERED', 'READ', 'FAILED', 'CANCELLED') NOT NULL DEFAULT 'PENDING',
    wa_message_id VARCHAR(255) NULL,
    error_reason TEXT NULL,
    retry_count INT NOT NULL DEFAULT 0,
    max_retries INT NOT NULL DEFAULT 3,
    next_retry_at TIMESTAMP NULL,
    sent_at TIMESTAMP NULL,
    delivered_at TIMESTAMP NULL,
    read_at TIMESTAMP NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_notif_tiket_status (no_tiket, delivery_status),
    INDEX idx_notif_wa_msg_id (wa_message_id),
    INDEX idx_notif_pending (delivery_status, next_retry_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
