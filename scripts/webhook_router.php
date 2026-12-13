<?php
// Dedicated local tunnel target: expose only the signed Meta webhook, not the dashboard/API.
if (PHP_SAPI !== 'cli-server') { http_response_code(403); exit(); }
$path = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? '');
if ($path !== '/FiberAssist/api/webhook_wa.php') { http_response_code(403); exit(); }
require dirname(__DIR__) . '/src/api/webhook_wa.php';
