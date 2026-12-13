<?php
// Only invoked by notification_regression.php with an isolated database.
if (PHP_SAPI !== 'cli' || !str_starts_with((string)getenv('DB_NAME'), 'fiberassist_test_')) exit(1);
$request = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
ini_set('session.save_path', sys_get_temp_dir());
session_id('fa-test-' . bin2hex(random_bytes(8)));
session_start();
$_SESSION = ['csrf_token' => 'test-csrf'];
if ($request['authenticated'] ?? true) {
    $_SESSION += ['user_id' => 1, 'username' => 'regression', 'role' => 'CS'];
}
// Simulate a new request: requireAuth must restore the saved session itself.
session_write_close();
unset($_SESSION);
$_SERVER['REQUEST_METHOD'] = $request['method'] ?? 'POST';
$_SERVER['HTTP_X_CSRF_TOKEN'] = $request['csrf'] ?? 'test-csrf';
$_POST = $request['body'] ?? [];
$_GET = $request['query'] ?? [];
ob_start();
register_shutdown_function(function () {
    $body = ob_get_clean();
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();
    session_destroy();
    echo json_encode(['code' => http_response_code() ?: 200, 'body' => json_decode($body, true), 'raw' => json_decode($body, true) ? null : $body]);
});
require __DIR__ . '/../src/api/tiket.php';
