<?php
/**
 * REST API Endpoint: Manajemen Tiket Gangguan Customer Service
 * Endpoint: GET / POST / DELETE /api/tiket.php
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-CSRF-Token');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/security.php';
require_once __DIR__ . '/../includes/whatsapp_helper.php';
require_once __DIR__ . '/../includes/ticket_consent.php';

$method = $_SERVER['REQUEST_METHOD'];
$user = requireAuth(['ADMIN', 'CS']);
if (in_array($method, ['POST', 'DELETE'], true)) {
    requireCSRFToken();
}
session_write_close();

/**
 * Trigger background notification worker without blocking HTTP response
 */
function triggerNotificationWorker($notifId = null) {
    $workerPath = realpath(__DIR__ . '/../../scripts/process_notifications.php');
    if (!$workerPath || !file_exists($workerPath) || !is_callable('exec') || env('NOTIFICATION_AUTOSTART', 'true') !== 'true') {
        return;
    }
    $arg = $notifId ? ' --id=' . (int)$notifId : '';
    $cmd = 'php ' . escapeshellarg($workerPath) . $arg . ' > /dev/null 2>&1 &';
    try {
        @exec($cmd);
    } catch (Throwable $e) {
        error_log('Notification worker launch failed; cron will retry.');
    }
}

// GET: Ambil daftar tiket gangguan beserta status notifikasi terakhir
if ($method === 'GET') {
    $status = $_GET['status'] ?? null;
    $no_tiket = $_GET['no_tiket'] ?? null;
    $includeHistory = isset($_GET['history']) && $_GET['history'] == '1';

    if ($includeHistory && $no_tiket) {
        $stmtHist = $pdo->prepare("SELECT * FROM tiket_status_history WHERE no_tiket = ? ORDER BY created_at DESC");
        $stmtHist->execute([$no_tiket]);
        $history = $stmtHist->fetchAll();

        $stmtNotif = $pdo->prepare("SELECT * FROM notifikasi_antrean WHERE no_tiket = ? ORDER BY created_at DESC");
        $stmtNotif->execute([$no_tiket]);
        $notifications = $stmtNotif->fetchAll();

        echo json_encode([
            'status' => 'SUCCESS',
            'no_tiket' => $no_tiket,
            'history' => $history,
            'notifications' => $notifications
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        exit();
    }

    $baseSelect = "
        SELECT t.*, k.nama_kerusakan, k.solusi, k.butuh_teknisi,
               n.id AS notif_id,
               n.delivery_status AS notif_status,
               n.error_reason AS notif_error_reason,
               n.retry_count AS notif_retry_count,
               n.sent_at AS notif_sent_at,
               n.delivered_at AS notif_delivered_at,
               n.read_at AS notif_read_at
        FROM tiket_gangguan t
        JOIN kerusakan k ON t.kode_kerusakan = k.kode_kerusakan
        LEFT JOIN notifikasi_antrean n ON n.id = (
            SELECT n2.id
            FROM notifikasi_antrean n2
            WHERE n2.id_tiket = t.id_tiket
            ORDER BY n2.id DESC
            LIMIT 1
        )
    ";

    if ($status) {
        $stmt = $pdo->prepare($baseSelect . " WHERE t.status_tiket = ? ORDER BY t.created_at DESC");
        $stmt->execute([$status]);
    } else {
        $stmt = $pdo->prepare($baseSelect . " ORDER BY t.created_at DESC");
        $stmt->execute();
    }

    $tickets = $stmt->fetchAll();

    echo json_encode([
        'status' => 'SUCCESS',
        'total' => count($tickets),
        'data' => $tickets
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    exit();
}

// POST: Ubah status tiket atau kirim ulang notifikasi (Hanya Admin/CS)
if ($method === 'POST') {
    $inputJSON = json_decode(file_get_contents('php://input'), true) ?? [];
    if (!is_array($inputJSON)) {
        http_response_code(400);
        echo json_encode(['status' => 'ERROR', 'message' => 'Payload JSON tidak valid.']);
        exit();
    }
    $action = $inputJSON['action'] ?? $_POST['action'] ?? 'update_status';

    if ($action === 'set_consent') {
        $ticketNumber = $inputJSON['no_tiket'] ?? $_POST['no_tiket'] ?? null;
        $consent = $inputJSON['wa_consent'] ?? $_POST['wa_consent'] ?? null;
        $source = $inputJSON['source'] ?? $_POST['source'] ?? null;
        $confirmed = $inputJSON['confirmed'] ?? $_POST['confirmed'] ?? false;
        if ($source === null && $consent && $confirmed === true) {
            $source = 'Konfirmasi petugas melalui dashboard';
        } elseif ($source === null && in_array($consent, [false, 0, '0'], true)) {
            $source = 'Dicabut oleh petugas melalui dashboard';
        }
        if (!is_string($ticketNumber) || $ticketNumber === '' || !is_string($source)
            || !in_array($consent, [true, false, 0, 1, '0', '1'], true)) {
            http_response_code(400);
            echo json_encode(['status' => 'ERROR', 'message' => 'Nomor tiket, persetujuan, dan sumber/bukti harus valid.']);
            exit();
        }
        try {
            if (!recordTicketWhatsAppConsent($pdo, $ticketNumber, (bool)$consent, $source, (int)$user['user_id'])) {
                http_response_code(404);
                echo json_encode(['status' => 'ERROR', 'message' => 'Tiket tidak ditemukan.']);
            } else {
                echo json_encode(['status' => 'SUCCESS', 'message' => $consent
                    ? 'Persetujuan tercatat. Notifikasi berlaku untuk perubahan status berikutnya.'
                    : 'Persetujuan dicabut dan notifikasi yang masih mengantre dibatalkan.']);
            }
        } catch (InvalidArgumentException $e) {
            http_response_code(400);
            echo json_encode(['status' => 'ERROR', 'message' => $e->getMessage()]);
        } catch (Throwable $e) {
            error_log('Consent update: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['status' => 'ERROR', 'message' => 'Gagal menyimpan persetujuan.']);
        }
        exit();
    }

    if ($action === 'send_current_status') {
        $ticketNumber = $inputJSON['no_tiket'] ?? $_POST['no_tiket'] ?? null;
        $customerNote = $inputJSON['catatan_customer'] ?? $_POST['catatan_customer'] ?? null;
        if (!is_string($ticketNumber) || $ticketNumber === '') {
            http_response_code(400);
            echo json_encode(['status' => 'ERROR', 'message' => 'Nomor tiket wajib diisi.']);
            exit();
        }
        if ($customerNote !== null && (!is_string($customerNote) || mb_strlen($customerNote) > 2000)) {
            http_response_code(400);
            echo json_encode(['status' => 'ERROR', 'message' => 'Catatan harus berupa teks maksimal 2000 karakter.']);
            exit();
        }
        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare('SELECT * FROM tiket_gangguan WHERE no_tiket = ? FOR UPDATE');
            $stmt->execute([$ticketNumber]);
            $ticket = $stmt->fetch();
            if (!$ticket || !hasRecordedWhatsAppConsent($ticket)
                || !in_array($ticket['status_tiket'], ['IN_PROGRESS', 'RESOLVED'], true)
                || !isValidWhatsAppNumber($ticket['no_wa'])) {
                $pdo->rollBack();
                http_response_code(409);
                echo json_encode(['status' => 'ERROR', 'message' => 'Tiket harus berstatus Diproses/Selesai, memiliki nomor WA valid, dan persetujuan customer yang tercatat.']);
                exit();
            }
            $stmt = $pdo->prepare('SELECT id, delivery_status FROM notifikasi_antrean WHERE id_tiket = ? AND status_tiket = ? ORDER BY id DESC LIMIT 1');
            $stmt->execute([$ticket['id_tiket'], $ticket['status_tiket']]);
            $latest = $stmt->fetch();
            if ($latest && in_array($latest['delivery_status'], ['PENDING', 'PROCESSING', 'SENT', 'DELIVERED', 'READ', 'UNKNOWN'], true)) {
                $pdo->rollBack();
                http_response_code(409);
                echo json_encode(['status' => 'ERROR', 'message' => 'Tiket sudah memiliki notifikasi aktif atau terkirim. Periksa status WA pada tabel sebelum mengirim lagi.']);
                exit();
            }
            $templateName = $ticket['status_tiket'] === 'RESOLVED' ? 'tiket_selesai' : 'tiket_diproses';
            $stmt = $pdo->prepare("INSERT INTO notifikasi_antrean
                (id_tiket, no_tiket, status_tiket, no_wa, pesan, template_name, template_params, idempotency_key, delivery_status, next_retry_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'PENDING', NOW())");
            $stmt->execute([$ticket['id_tiket'], $ticketNumber, $ticket['status_tiket'],
                normalizeWhatsAppNumber($ticket['no_wa']),
                buildTicketNotificationMessage($ticketNumber, $ticket['status_tiket'], $customerNote ?? $ticket['catatan_customer']),
                $templateName, json_encode([$ticketNumber], JSON_UNESCAPED_UNICODE),
                hash('sha256', 'manual-current:' . $ticket['id_tiket'] . ':' . bin2hex(random_bytes(16)))]);
            $notifId = (int)$pdo->lastInsertId();
            $pdo->commit();
            if (env('NOTIFICATION_IMMEDIATE_SEND', 'false') === 'true') {
                require_once __DIR__ . '/../includes/notification_worker.php';
                processTicketNotifications($pdo, $notifId);
            } else {
                triggerNotificationWorker($notifId);
            }
            $stmt = $pdo->prepare('SELECT delivery_status, error_reason FROM notifikasi_antrean WHERE id = ?');
            $stmt->execute([$notifId]);
            $notification = $stmt->fetch();
            echo json_encode(['status' => 'SUCCESS', 'notif_id' => $notifId,
                'notif_status' => $notification['delivery_status'] ?? 'PENDING',
                'notif_error_reason' => $notification['error_reason'] ?? null]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('Current status notification: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['status' => 'ERROR', 'message' => 'Gagal menyiapkan notifikasi. Periksa status WA sebelum mencoba lagi.']);
        }
        exit();
    }

    // Action: Kirim ulang notifikasi yang gagal
    if ($action === 'resend') {
        $notifId = $inputJSON['notif_id'] ?? $_POST['notif_id'] ?? null;
        $noTiket = $inputJSON['no_tiket'] ?? $_POST['no_tiket'] ?? null;

        if (!$notifId && !$noTiket) {
            http_response_code(400);
            echo json_encode(['status' => 'ERROR', 'message' => 'Parameter notif_id atau no_tiket wajib diisi.']);
            exit();
        }

        // A single conditional update prevents concurrent resend requests and
        // forbids resending old statuses or messages already accepted by Meta.
        $selector = $notifId ? 'n.id = ?' : 'n.no_tiket = ?';
        $stmt = $pdo->prepare("SELECT n.* FROM notifikasi_antrean n WHERE {$selector} ORDER BY n.id DESC LIMIT 1");
        $stmt->execute([$notifId ?: $noTiket]);
        $notif = $stmt->fetch();
        if (!$notif || ($noTiket && $notif['no_tiket'] !== $noTiket)) {
            http_response_code(404);
            echo json_encode(['status' => 'ERROR', 'message' => 'Data notifikasi tidak ditemukan.']);
            exit();
        }
        $stmt = $pdo->prepare("
            UPDATE notifikasi_antrean n
            JOIN tiket_gangguan t ON t.id_tiket = n.id_tiket
            LEFT JOIN notifikasi_antrean newer ON newer.id_tiket = n.id_tiket AND newer.id > n.id
            SET n.delivery_status = 'PENDING', n.retry_count = 0,
                n.error_reason = NULL, n.next_retry_at = NOW(),
                n.wa_message_id = NULL, n.sent_at = NULL,
                n.delivered_at = NULL, n.read_at = NULL, n.updated_at = NOW()
            WHERE n.id = ? AND n.delivery_status = 'FAILED'
              AND BINARY t.status_tiket = BINARY n.status_tiket AND t.wa_consent = 1
              AND t.wa_consent_recorded_at IS NOT NULL AND TRIM(COALESCE(t.wa_consent_source, '')) <> ''
              AND newer.id IS NULL
        ");
        $stmt->execute([$notif['id']]);
        if ($stmt->rowCount() !== 1) {
            http_response_code(409);
            echo json_encode(['status' => 'ERROR', 'message' => 'Hanya notifikasi gagal untuk status tiket terbaru dengan persetujuan customer yang dapat dikirim ulang.']);
            exit();
        }

        triggerNotificationWorker($notif['id']);

        echo json_encode([
            'status' => 'SUCCESS',
            'message' => "Notifikasi #{$notif['id']} untuk tiket #{$notif['no_tiket']} telah diantrekan untuk dikirim ulang.",
            'notif_id' => $notif['id']
        ]);
        exit();
    }

    if ($action !== 'update_status') {
        http_response_code(400);
        echo json_encode(['status' => 'ERROR', 'message' => 'Action tidak valid.']);
        exit();
    }

    // Default Action: Ubah status tiket (OPEN -> IN_PROGRESS -> RESOLVED)
    $no_tiket = $inputJSON['no_tiket'] ?? $_POST['no_tiket'] ?? null;
    $status_tiket = $inputJSON['status_tiket'] ?? $_POST['status_tiket'] ?? null;
    $catatan_customer = $inputJSON['catatan_customer'] ?? $_POST['catatan_customer'] ?? null;
    $catatan_internal = $inputJSON['catatan_internal'] ?? $_POST['catatan_internal'] ?? null;
    $kirim_notifikasi = $inputJSON['kirim_notifikasi'] ?? $_POST['kirim_notifikasi'] ?? null;

    if (!is_string($no_tiket) || !is_string($status_tiket) || !$no_tiket || !$status_tiket) {
        http_response_code(400);
        echo json_encode([
            'status' => 'ERROR',
            'message' => 'Parameter no_tiket dan status_tiket wajib diisi.'
        ]);
        exit();
    }

    $allowedStatus = ['OPEN', 'IN_PROGRESS', 'RESOLVED'];
    if (!in_array($status_tiket, $allowedStatus)) {
        http_response_code(400);
        echo json_encode([
            'status' => 'ERROR',
            'message' => 'Status tiket harus salah satu dari: OPEN, IN_PROGRESS, RESOLVED'
        ]);
        exit();
    }

    foreach ([$catatan_customer, $catatan_internal] as $note) {
        if ($note !== null && (!is_string($note) || mb_strlen($note) > 2000)) {
            http_response_code(400);
            echo json_encode(['status' => 'ERROR', 'message' => 'Catatan harus berupa teks maksimal 2000 karakter.']);
            exit();
        }
    }

    $notifIdQueued = null;
    $notifSkippedReason = null;

    try {
        $pdo->beginTransaction();

        $stmtCheck = $pdo->prepare("SELECT * FROM tiket_gangguan WHERE no_tiket = ? FOR UPDATE");
        $stmtCheck->execute([$no_tiket]);
        $ticket = $stmtCheck->fetch();

        if (!$ticket) {
            $pdo->rollBack();
            http_response_code(404);
            echo json_encode([
                'status' => 'ERROR',
                'message' => "Tiket #{$no_tiket} tidak ditemukan."
            ]);
            exit();
        }

        $statusSebelum = $ticket['status_tiket'];
        if ($statusSebelum === $status_tiket) {
            $pdo->rollBack();
            echo json_encode([
                'status' => 'SUCCESS',
                'message' => "Status tiket #{$no_tiket} sudah {$status_tiket} (tidak ada perubahan)."
            ]);
            exit();
        }

        // Wajibkan catatan singkat hasil penanganan sebelum petugas memilih Selesai
        if ($status_tiket === 'RESOLVED' && empty(trim((string)$catatan_customer))) {
            $pdo->rollBack();
            http_response_code(400);
            echo json_encode([
                'status' => 'ERROR',
                'message' => 'Catatan singkat hasil penanganan untuk customer wajib diisi sebelum mengubah status menjadi Selesai (RESOLVED).'
            ]);
            exit();
        }

        // 1. Update status tiket & catatan
        $stmtUpdate = $pdo->prepare("
            UPDATE tiket_gangguan
            SET status_tiket = ?,
                catatan_customer = COALESCE(?, catatan_customer),
                catatan_internal = COALESCE(?, catatan_internal),
                updated_at = NOW()
            WHERE no_tiket = ?
        ");
        $stmtUpdate->execute([
            $status_tiket,
            $catatan_customer !== null ? trim($catatan_customer) : null,
            $catatan_internal !== null ? trim($catatan_internal) : null,
            $no_tiket
        ]);

        // 2. Catat riwayat perubahan status
        $stmtHistory = $pdo->prepare("
            INSERT INTO tiket_status_history
                (id_tiket, no_tiket, status_sebelum, status_baru, changed_by_user_id, changed_by_username, catatan_internal, catatan_customer)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmtHistory->execute([
            $ticket['id_tiket'],
            $no_tiket,
            $statusSebelum,
            $status_tiket,
            $user['user_id'] ?? null,
            $user['username'] ?? 'system',
            $catatan_internal !== null ? trim($catatan_internal) : null,
            $catatan_customer !== null ? trim($catatan_customer) : null
        ]);

        $historyId = $pdo->lastInsertId();

        // 3. Batalkan antrean notifikasi PENDING sebelumnya yang sudah tertinggal
        $stmtCancel = $pdo->prepare("
            UPDATE notifikasi_antrean
            SET delivery_status = 'CANCELLED',
                error_reason = ?,
                updated_at = NOW()
            WHERE no_tiket = ?
              AND delivery_status = 'PENDING'
        ");
        $stmtCancel->execute([
            "Dibatalkan otomatis karena status tiket berubah ke {$status_tiket}",
            $no_tiket
        ]);

        // 4. Antrekan notifikasi WhatsApp jika relevan
        $shouldNotify = ($kirim_notifikasi !== null)
            ? filter_var($kirim_notifikasi, FILTER_VALIDATE_BOOLEAN)
            : in_array($status_tiket, ['IN_PROGRESS', 'RESOLVED']);

        if ($shouldNotify) {
            if (!hasRecordedWhatsAppConsent($ticket)) {
                $notifSkippedReason = 'Persetujuan WhatsApp customer belum tercatat atau sudah dicabut. Catat persetujuan melalui Detail Tiket.';
            } elseif (!isValidWhatsAppNumber($ticket['no_wa'])) {
                $notifSkippedReason = 'Nomor WhatsApp pada tiket tidak valid.';
            } else {
                $pesan = buildTicketNotificationMessage($no_tiket, $status_tiket, $catatan_customer);
                $templateMap = [
                    'IN_PROGRESS' => 'tiket_diproses',
                    'RESOLVED'    => 'tiket_selesai',
                    'OPEN'        => 'tiket_diterima'
                ];
                $templateName = $templateMap[$status_tiket] ?? null;
                $templateParams = json_encode([$no_tiket], JSON_UNESCAPED_UNICODE);

                // Every committed status transition has its own durable identity.
                $idempotencyKey = hash('sha256', 'ticket-history:' . $historyId);

                $stmtQueue = $pdo->prepare("
                    INSERT INTO notifikasi_antrean
                        (id_tiket, no_tiket, status_tiket, no_wa, pesan, template_name, template_params, idempotency_key, delivery_status, next_retry_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'PENDING', NOW())
                ");
                $stmtQueue->execute([
                    $ticket['id_tiket'],
                    $no_tiket,
                    $status_tiket,
                    normalizeWhatsAppNumber($ticket['no_wa']),
                    $pesan,
                    $templateName,
                    $templateParams,
                    $idempotencyKey
                ]);
                $notifIdQueued = $pdo->lastInsertId() ?: null;
            }
        }

        $pdo->commit();

        $notifStatus = null;
        $notifErrorReason = null;
        if ($notifIdQueued) {
            if (env('NOTIFICATION_IMMEDIATE_SEND', 'false') === 'true') {
                try {
                    require_once __DIR__ . '/../includes/notification_worker.php';
                    processTicketNotifications($pdo, (int)$notifIdQueued);
                    $stmtNotif = $pdo->prepare('SELECT delivery_status, error_reason FROM notifikasi_antrean WHERE id = ?');
                    $stmtNotif->execute([$notifIdQueued]);
                    $sentResult = $stmtNotif->fetch();
                    $notifStatus = $sentResult['delivery_status'] ?? null;
                    $notifErrorReason = $sentResult['error_reason'] ?? null;
                } catch (Throwable $sendError) {
                    error_log('Immediate notification: ' . $sendError->getMessage());
                    $notifStatus = 'UNKNOWN';
                    $notifErrorReason = 'Hasil pengiriman belum dapat dipastikan. Periksa status notifikasi sebelum mengirim ulang.';
                }
            } else {
                triggerNotificationWorker($notifIdQueued);
            }
        }

        echo json_encode([
            'status' => 'SUCCESS',
            'message' => "Status tiket #{$no_tiket} berhasil diubah menjadi {$status_tiket}.",
            'notif_id' => $notifIdQueued,
            'notif_skipped_reason' => $notifSkippedReason,
            'notif_status' => $notifStatus,
            'notif_error_reason' => $notifErrorReason
        ]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Ticket API: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode([
            'status' => 'ERROR',
            'message' => 'Gagal memperbarui status tiket. Silakan coba kembali.'
        ]);
    }
    exit();
}

// DELETE: Hapus tiket gangguan (Hanya Admin/CS)
if ($method === 'DELETE') {
    $inputJSON = json_decode(file_get_contents('php://input'), true);
    $no_tiket = $inputJSON['no_tiket'] ?? $_GET['no_tiket'] ?? null;

    if (!$no_tiket) {
        http_response_code(400);
        echo json_encode([
            'status' => 'ERROR',
            'message' => 'Parameter no_tiket wajib diisi.'
        ]);
        exit();
    }

    try {
        $stmt = $pdo->prepare("DELETE FROM tiket_gangguan WHERE no_tiket = ?");
        $stmt->execute([$no_tiket]);

        if ($stmt->rowCount() > 0) {
            echo json_encode([
                'status' => 'SUCCESS',
                'message' => "Tiket #{$no_tiket} berhasil dihapus."
            ]);
        } else {
            http_response_code(404);
            echo json_encode([
                'status' => 'ERROR',
                'message' => "Tiket #{$no_tiket} tidak ditemukan."
            ]);
        }
    } catch (Throwable $e) {
        error_log('Ticket API: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode([
            'status' => 'ERROR',
            'message' => 'Gagal menghapus tiket. Silakan coba kembali.'
        ]);
    }
    exit();
}

http_response_code(405);
echo json_encode(['status' => 'ERROR', 'message' => 'Method tidak didukung.']);
