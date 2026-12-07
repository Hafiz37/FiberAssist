<?php
/**
 * Konfigurasi Meta WhatsApp Cloud API (Official)
 */

require_once __DIR__ . '/env.php';

// Load from .env or fallback to defaults for backward compatibility
$phoneNumberId = env('WA_PHONE_NUMBER_ID', '1332044093323260');
$wabaId = env('WA_WABA_ID', '28904596195896353');
$phoneNumber = env('WA_PHONE_NUMBER', '+6289681858965');
$accessToken = env('WA_ACCESS_TOKEN', 'EAAPJ0KHeNE4BSuqYsLOVArtgHsa9EVRtfJGXSFOUUfraX6ZByAjS34zdoD2fSdl5EjZAHjAIdKvuLsNbyfRgt43BElRY9RpRQ2IH6bZBzqmfNDOvsZCK7v7ELCD7ewvQqisI6sUkOGeg2dNJbIUrgNkxE4wD0YrGbGPvcujitYxdSoBtxZCOzezvXOZCY3HwZDZD');
$apiVersion = env('WA_API_VERSION', 'v20.0');

return [
    'phone_number_id' => $phoneNumberId,
    'waba_id'         => $wabaId,
    'phone_number'    => $phoneNumber,
    'access_token'    => $accessToken,
    'api_version'     => $apiVersion,
    'api_url'         => "https://graph.facebook.com/{$apiVersion}/{$phoneNumberId}/messages"
];
