<?php
/** Read-only by default; --submit-templates creates only missing ticket templates. */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit(); }
$config = require __DIR__ . '/../src/config/whatsapp.php';
$submit = in_array('--submit-templates', $argv, true);
function metaTemplateRequest(array $config, string $query = '', ?array $payload = null): array {
    $url = 'https://graph.facebook.com/' . $config['api_version'] . '/' . $config['waba_id'] . '/message_templates' . $query;
    $ch = curl_init($url);
    $options = [CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $config['access_token'], 'Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 20];
    if ($payload !== null) {
        $options[CURLOPT_POST] = true;
        $options[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
    curl_setopt_array($ch, $options);
    $raw = curl_exec($ch);
    $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $data = is_string($raw) ? json_decode($raw, true) : null;
    if ($http < 200 || $http >= 300 || !is_array($data) || isset($data['error'])) {
        throw new RuntimeException('Meta template request failed: HTTP ' . $http . ', code ' . ($data['error']['code'] ?? 'unknown'));
    }
    return $data;
}
$templates = [
    'tiket_diproses' => 'Halo, komplain Anda dengan nomor tiket {{1}} sedang DIPROSES oleh tim kami. Kami akan mengabarkan kembali setelah penanganan selesai. Terima kasih.',
    'tiket_selesai' => 'Halo, penanganan komplain Anda dengan nomor tiket {{1}} telah SELESAI. Silakan periksa kembali koneksi internet Anda. Jika masih mengalami kendala, hubungi customer service dengan menyertakan nomor tiket tersebut.'
];
$ready = true;
try {
    foreach ($templates as $name => $body) {
        $result = metaTemplateRequest($config, '?' . http_build_query(['name'=>$name,'fields'=>'name,status,language,components','limit'=>100]));
        $matching = array_values(array_filter($result['data'] ?? [], function ($t) use ($name) {
            return $t['name'] === $name && $t['language'] === 'id';
        }));
        if (!$matching && $submit) {
            $result = metaTemplateRequest($config, '', ['name'=>$name,'language'=>'id','category'=>'UTILITY',
                'components'=>[['type'=>'BODY','text'=>$body,'example'=>['body_text'=>[['TKT-20261213-0001']]]]]]);
            echo $name . ': submitted (' . ($result['status'] ?? 'PENDING') . ")\n";
            $ready = false;
        } elseif (!$matching) {
            echo $name . ": MISSING\n";
            $ready = false;
        } else {
            $template = $matching[0];
            $components = $template['components'] ?? [];
            $bodies = array_values(array_filter($components, fn($c) => $c['type'] === 'BODY'));
            $bodyText = $bodies[0]['text'] ?? '';
            preg_match_all('/\{\{([^}]+)\}\}/', $bodyText, $params);
            $compatible = array_values(array_unique($params[1])) === ['1'] && count($components) === 1;
            echo $name . ': ' . $template['status'] . ($compatible ? ', parameter OK' : ', incompatible components') . "\n";
            $ready = $ready && $template['status'] === 'APPROVED' && $compatible;
        }
    }
    echo 'WA_APP_SECRET: ' . (env('WA_APP_SECRET', '') !== '' ? 'configured' : 'missing') . "\n";
    echo "No WhatsApp messages sent.\n";
    exit($ready ? 0 : 2);
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
