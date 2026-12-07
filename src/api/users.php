<?php
/**
 * API Manajemen User (Khusus Administrator)
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/security.php';

initSecureSession();
setSecurityHeaders();
requireAuth(['ADMIN']);

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    try {
        $stmt = $pdo->query("SELECT id_user, username, nama_lengkap, role, created_at FROM users ORDER BY id_user DESC");
        $users = $stmt->fetchAll();

        sendSuccessResponse(['data' => $users]);
    } catch (Exception $e) {
        sendErrorResponse('Gagal mengambil data user.', 500, $e->getMessage());
    }
}

if ($method === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);

    $username = trim($input['username'] ?? '');
    $password = trim($input['password'] ?? '');
    $nama_lengkap = trim($input['nama_lengkap'] ?? '');
    $role = strtoupper(trim($input['role'] ?? 'CS'));

    // Validation
    if (empty($username) || empty($password) || empty($nama_lengkap)) {
        sendErrorResponse('Username, password, dan nama lengkap wajib diisi.', 400);
    }

    if (!validateUsername($username)) {
        sendErrorResponse('Username tidak valid. Gunakan 3-50 karakter alfanumerik.', 400);
    }

    if (!validatePassword($password)) {
        sendErrorResponse('Password minimal 8 karakter dengan huruf dan angka.', 400);
    }

    if (!in_array($role, ['ADMIN', 'CS'])) {
        $role = 'CS';
    }

    try {
        // Cek duplikasi username
        $stmtCheck = $pdo->prepare("SELECT COUNT(*) FROM users WHERE username = :username");
        $stmtCheck->execute([':username' => $username]);
        if ($stmtCheck->fetchColumn() > 0) {
            sendErrorResponse('Username sudah digunakan.', 409);
        }

        $hashPassword = password_hash($password, PASSWORD_BCRYPT);
        $stmtIns = $pdo->prepare("INSERT INTO users (username, password, nama_lengkap, role) VALUES (:username, :password, :nama_lengkap, :role)");
        $stmtIns->execute([
            ':username' => $username,
            ':password' => $hashPassword,
            ':nama_lengkap' => sanitizeInput($nama_lengkap),
            ':role' => $role
        ]);

        sendSuccessResponse([], 'User berhasil ditambahkan.');
    } catch (Exception $e) {
        sendErrorResponse('Gagal menambahkan user.', 500, $e->getMessage());
    }
}

if ($method === 'DELETE') {
    $input = json_decode(file_get_contents('php://input'), true);
    $id_user = intval($input['id_user'] ?? 0);

    if ($id_user <= 0) {
        sendErrorResponse('ID User tidak valid.', 400);
    }

    if ($id_user === intval($_SESSION['user_id'])) {
        sendErrorResponse('Anda tidak bisa menghapus akun Anda sendiri saat sedang aktif login.', 400);
    }

    try {
        $stmtDel = $pdo->prepare("DELETE FROM users WHERE id_user = :id");
        $stmtDel->execute([':id' => $id_user]);

        sendSuccessResponse([], 'User berhasil dihapus.');
    } catch (Exception $e) {
        sendErrorResponse('Gagal menghapus user.', 500, $e->getMessage());
    }
}

sendErrorResponse('Method tidak didukung.', 405);
