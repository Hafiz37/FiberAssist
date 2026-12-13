-- Apply after migration_ticket_notifications.sql. Safe to run again.
-- PROCESSING is a durable claim; UNKNOWN requires checking Meta before any resend.
ALTER TABLE notifikasi_antrean
    MODIFY COLUMN delivery_status ENUM('PENDING', 'PROCESSING', 'SENT', 'DELIVERED', 'READ', 'FAILED', 'CANCELLED', 'UNKNOWN') NOT NULL DEFAULT 'PENDING';
