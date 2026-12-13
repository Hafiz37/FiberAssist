<?php
/**
 * Security Helper Functions
 * CSRF Protection, Session Security, Input Validation
 */

// ==========================================
// SESSION SECURITY
// ==========================================

function initSecureSession() {
    if (session_status() === PHP_SESSION_NONE) {
        // Set secure session parameters
        ini_set('session.cookie_httponly', 1);
        // Local PHP server uses HTTP on loopback; Apache keeps secure cookies.
        $localHttp = PHP_SAPI === 'cli-server'
            && in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)
            && empty($_SERVER['HTTPS']);
        ini_set('session.cookie_secure', $localHttp ? 0 : 1);
        ini_set('session.use_strict_mode', 1);
        ini_set('session.cookie_samesite', 'Strict');
        
        $sessionLifetime = (int)env('SESSION_LIFETIME', 3600);
        ini_set('session.gc_maxlifetime', $sessionLifetime);
        
        session_start();
        
        // Session timeout check
        if (isset($_SESSION['LAST_ACTIVITY']) && (time() - $_SESSION['LAST_ACTIVITY'] > $sessionLifetime)) {
            session_unset();
            session_destroy();
            session_start();
        }
        $_SESSION['LAST_ACTIVITY'] = time();
        
        // Regenerate session ID periodically (every 30 minutes)
        if (!isset($_SESSION['CREATED'])) {
            $_SESSION['CREATED'] = time();
        } else if (time() - $_SESSION['CREATED'] > 1800) {
            session_regenerate_id(true);
            $_SESSION['CREATED'] = time();
        }
    }
}

function regenerateSessionOnLogin() {
    session_regenerate_id(true);
    $_SESSION['CREATED'] = time();
    $_SESSION['LAST_ACTIVITY'] = time();
}

// ==========================================
// CSRF PROTECTION
// ==========================================

function generateCSRFToken() {
    if (!isset($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function validateCSRFToken($token) {
    if (!isset($_SESSION['csrf_token'])) {
        return false;
    }
    return is_string($token) && hash_equals($_SESSION['csrf_token'], $token);
}

function requireCSRFToken() {
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_POST['csrf_token'] ?? null;
    
    if (!$token || !validateCSRFToken($token)) {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode([
            'status' => 'ERROR',
            'message' => 'Invalid CSRF token'
        ]);
        exit();
    }
}

// ==========================================
// AUTHENTICATION CHECK
// ==========================================

function requireAuth($allowedRoles = ['ADMIN', 'CS']) {
    initSecureSession();
    if (!isset($_SESSION['user_id'])) {
        http_response_code(401);
        header('Content-Type: application/json');
        echo json_encode([
            'status' => 'ERROR',
            'message' => 'Unauthorized. Please login.'
        ]);
        exit();
    }
    
    if (!in_array($_SESSION['role'] ?? null, $allowedRoles, true)) {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode([
            'status' => 'ERROR',
            'message' => 'Forbidden. Insufficient permissions.'
        ]);
        exit();
    }
    return [
        'user_id' => $_SESSION['user_id'],
        'username' => $_SESSION['username'] ?? '',
        'role' => $_SESSION['role']
    ];
}

// ==========================================
// INPUT VALIDATION & SANITIZATION
// ==========================================

function sanitizeInput($input, $type = 'string') {
    if (is_array($input)) {
        return array_map(function($item) use ($type) {
            return sanitizeInput($item, $type);
        }, $input);
    }
    
    switch ($type) {
        case 'email':
            return filter_var($input, FILTER_SANITIZE_EMAIL);
        case 'int':
            return filter_var($input, FILTER_SANITIZE_NUMBER_INT);
        case 'float':
            return filter_var($input, FILTER_SANITIZE_NUMBER_FLOAT, FILTER_FLAG_ALLOW_FRACTION);
        case 'url':
            return filter_var($input, FILTER_SANITIZE_URL);
        case 'string':
        default:
            return htmlspecialchars(trim($input), ENT_QUOTES, 'UTF-8');
    }
}

function validatePhone($phone) {
    $phone = preg_replace('/[^0-9]/', '', $phone);
    return (strlen($phone) >= 10 && strlen($phone) <= 15) ? $phone : false;
}

function validatePassword($password) {
    // Minimum 8 characters, at least one letter and one number
    return strlen($password) >= 8 && preg_match('/[A-Za-z]/', $password) && preg_match('/[0-9]/', $password);
}

function validateUsername($username) {
    // 3-50 characters, alphanumeric and underscore only
    return strlen($username) >= 3 && strlen($username) <= 50 && preg_match('/^[a-zA-Z0-9_]+$/', $username);
}

// ==========================================
// RATE LIMITING
// ==========================================

function checkRateLimit($identifier, $maxAttempts = 5, $timeWindow = 300) {
    if (!isset($_SESSION['rate_limit'])) {
        $_SESSION['rate_limit'] = [];
    }
    
    $now = time();
    $key = md5($identifier);
    
    // Clean old entries
    if (isset($_SESSION['rate_limit'][$key])) {
        $_SESSION['rate_limit'][$key] = array_filter(
            $_SESSION['rate_limit'][$key],
            function($timestamp) use ($now, $timeWindow) {
                return ($now - $timestamp) < $timeWindow;
            }
        );
    } else {
        $_SESSION['rate_limit'][$key] = [];
    }
    
    // Check if rate limit exceeded
    if (count($_SESSION['rate_limit'][$key]) >= $maxAttempts) {
        http_response_code(429);
        header('Content-Type: application/json');
        echo json_encode([
            'status' => 'ERROR',
            'message' => 'Too many requests. Please try again later.'
        ]);
        exit();
    }
    
    // Add current attempt
    $_SESSION['rate_limit'][$key][] = $now;
}

// ==========================================
// SECURE HEADERS
// ==========================================

function setSecurityHeaders($allowedOrigin = null) {
    // CORS - restrictive by default
    if ($allowedOrigin) {
        header("Access-Control-Allow-Origin: {$allowedOrigin}");
    } else {
        // Allow from same origin only
        $protocol = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http';
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        header("Access-Control-Allow-Origin: {$protocol}://{$host}");
    }
    
    header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization, X-CSRF-Token');
    header('Access-Control-Allow-Credentials: true');
    
    // Security headers
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('X-XSS-Protection: 1; mode=block');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    
    // Handle preflight
    if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        http_response_code(200);
        exit();
    }
}

// ==========================================
// ERROR RESPONSE (WITHOUT SENSITIVE INFO)
// ==========================================

function sendErrorResponse($message, $statusCode = 400, $logError = null) {
    http_response_code($statusCode);
    header('Content-Type: application/json');
    
    // Log detailed error but don't expose it
    if ($logError && env('APP_DEBUG', 'false') === 'true') {
        error_log($logError);
    }
    
    echo json_encode([
        'status' => 'ERROR',
        'message' => $message
    ], JSON_UNESCAPED_UNICODE);
    exit();
}

function sendSuccessResponse($data = [], $message = null) {
    http_response_code(200);
    header('Content-Type: application/json');
    
    $response = ['status' => 'SUCCESS'];
    if ($message) {
        $response['message'] = $message;
    }
    if (!empty($data)) {
        $response = array_merge($response, $data);
    }
    
    echo json_encode($response, JSON_UNESCAPED_UNICODE);
    exit();
}
