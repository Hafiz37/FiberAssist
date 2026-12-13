<?php
/**
 * Konfigurasi Koneksi Database MariaDB / MySQL (PDO)
 * Sistem Pakar Diagnosa Gangguan Internet via WhatsApp
 */

require_once __DIR__ . '/env.php';

// Load from .env or fallback to default for backward compatibility
$host = env('DB_HOST', 'localhost');
$dbname = env('DB_NAME', 'db_sistem_pakar');
$username = env('DB_USER', 'root');
$password = env('DB_PASS', '');
$charset = env('DB_CHARSET', 'utf8mb4');

$dsn = "mysql:host={$host};dbname={$dbname};charset={$charset}";

$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
];

try {
    $pdo = new PDO($dsn, $username, $password, $options);
} catch (PDOException $e) {
    header('Content-Type: application/json');
    http_response_code(500);
    
    // Don't expose detailed error in production
    $errorMessage = env('APP_DEBUG', 'false') === 'true' 
        ? 'Koneksi database gagal: ' . $e->getMessage()
        : 'Koneksi database gagal. Silakan hubungi administrator.';
    
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, $errorMessage . PHP_EOL);
        exit(1);
    }

    echo json_encode([
        'status' => 'ERROR',
        'message' => $errorMessage
    ]);
    exit();
}
