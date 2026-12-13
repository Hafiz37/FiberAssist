<?php
/** Loopback-only PHP development server routing; never exposes project source files. */
if (PHP_SAPI !== 'cli-server') { http_response_code(403); exit(); }
$path = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? '/');
if (in_array($path, ['/', '/FiberAssist', '/FiberAssist/', '/FiberAssist/dashboard', '/FiberAssist/chat'], true)) {
    $destination = $path === '/FiberAssist/chat' ? 'chat' : 'dashboard';
    header('Location: /FiberAssist/' . $destination . '/', true, 302);
    exit();
}
if (!str_starts_with($path, '/FiberAssist/')) { http_response_code(404); exit(); }
$path = substr($path, strlen('/FiberAssist/'));
if (str_contains($path, "\0") || preg_match('#(^|/)\.|^(src|scripts|database|tests|logs)/#', $path)) {
    http_response_code(403); exit();
}
$root = dirname(__DIR__);
if (preg_match('#^api/([a-z_]+)(?:\.php)?$#', $path, $match)) {
    $file = $root . '/src/api/' . $match[1] . '.php';
    if (!is_file($file)) { http_response_code(404); exit(); }
    require $file;
    exit();
}
if (in_array($path, ['dashboard/', 'chat/'], true)) $path .= 'index.html';
if (!preg_match('#^(dashboard|chat|assets|logo)/#', $path)) { http_response_code(404); exit(); }
$file = realpath($root . '/public/' . $path);
$types = ['html'=>'text/html; charset=utf-8','css'=>'text/css','js'=>'application/javascript',
    'png'=>'image/png','jpg'=>'image/jpeg','jpeg'=>'image/jpeg','svg'=>'image/svg+xml','webp'=>'image/webp',
    'ico'=>'image/x-icon','gif'=>'image/gif','woff'=>'font/woff','woff2'=>'font/woff2','ttf'=>'font/ttf'];
$extension = $file ? strtolower(pathinfo($file, PATHINFO_EXTENSION)) : '';
if (!$file || !str_starts_with($file, $root . '/public/') || !is_file($file) || !isset($types[$extension])) {
    http_response_code(404); exit();
}
header('Content-Type: ' . $types[$extension]);
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-cache');
readfile($file);
