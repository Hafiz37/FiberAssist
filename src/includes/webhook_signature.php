<?php
/** Authenticate the exact raw request body before decoding or processing it. */
function isValidWhatsAppWebhookSignature(string $rawBody, ?string $signature, string $appSecret): bool {
    if ($appSecret === '' || !$signature || !preg_match('/^sha256=[a-f0-9]{64}$/D', $signature)) {
        return false;
    }
    return hash_equals('sha256=' . hash_hmac('sha256', $rawBody, $appSecret), $signature);
}
