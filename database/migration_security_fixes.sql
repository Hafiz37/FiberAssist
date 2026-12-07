-- =========================================================
-- MIGRATION SCRIPT: Security Fixes & Schema Updates
-- FiberAssist - Applied: 2026-12-07
-- =========================================================

USE db_sistem_pakar;

-- 1. Tambah kolom hasil_diagnosa ke sesi_diagnosa (jika belum ada)
ALTER TABLE sesi_diagnosa 
ADD COLUMN IF NOT EXISTS hasil_diagnosa TEXT AFTER fakta_terkumpul;

-- 2. Update struktur message_logs (jika tabel lama ada)
-- Drop tabel lama jika ada
DROP TABLE IF EXISTS message_logs_old;

-- Rename tabel lama jika ada
RENAME TABLE message_logs TO message_logs_old;

-- 3. Buat tabel message_logs baru dengan struktur yang benar
CREATE TABLE IF NOT EXISTS message_logs (
    id_log INT AUTO_INCREMENT PRIMARY KEY,
    message_id VARCHAR(255) UNIQUE,
    wa_id VARCHAR(20) NOT NULL,
    direction ENUM('INBOUND', 'OUTBOUND') NOT NULL,
    message_type VARCHAR(50) DEFAULT 'text',
    message_content TEXT,
    status VARCHAR(50) DEFAULT 'pending',
    error_code VARCHAR(50),
    error_title VARCHAR(255),
    error_message TEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_wa_id (wa_id),
    INDEX idx_message_id (message_id),
    INDEX idx_created_at (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 4. Migrate data dari tabel lama (jika ada)
INSERT IGNORE INTO message_logs (message_id, wa_id, direction, message_type, message_content, status, error_code, error_title, error_message, created_at, updated_at)
SELECT 
    message_id,
    wa_id,
    'OUTBOUND' as direction,
    'text' as message_type,
    message_body as message_content,
    status,
    error_code,
    error_title,
    error_message,
    created_at,
    updated_at
FROM message_logs_old
WHERE EXISTS (SELECT 1 FROM message_logs_old LIMIT 1);

-- 5. Drop tabel lama setelah migrasi sukses
-- DROP TABLE IF EXISTS message_logs_old;

-- =========================================================
-- CATATAN PENTING:
-- =========================================================
-- 1. File .env sudah dibuat di root project
-- 2. Update credentials di .env sesuai environment Anda
-- 3. Set permission: chmod 600 .env
-- 4. Restart web server setelah migrasi
-- =========================================================

SELECT 'Migration completed successfully!' as status;
