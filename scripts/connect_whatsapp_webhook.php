<?php
/** Explicit deployment action. Uses the configured WABA only; does not send messages. */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit(); }
$config = require __DIR__ . '/../src/config/whatsapp.php';
$options = getopt('', ['callback:']);
$callback = $options['callback'] ?? '';
$parts = parse_url($callback);
if (($parts['scheme'] ?? '') !== 'https' || !preg_match('/^[a-z0-9-]+\.(?:loca\.lt|trycloudflare\.com)$/D', $parts['host'] ?? '')
    || ($parts['path'] ?? '') !== '/FiberAssist/api/webhook_wa.php' || isset($parts['query']) || isset($parts['user']) || isset($parts['port']) || isset($parts['fragment'])) {
    fwrite(STDERR, "Supply the active HTTPS Localtunnel or Cloudflare webhook URL with --callback.\n"); exit(1);
}
if (!env('WA_WEBHOOK_VERIFY_TOKEN')) { fwrite(STDERR,"Webhook Verify Token is missing.\n"); exit(1); }
function subscriptionRequest(array $config, ?array $payload = null): array {
    $ch = curl_init('https://graph.facebook.com/'.$config['api_version'].'/'.$config['waba_id'].'/subscribed_apps');
    $args = [CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$config['access_token'],'Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>30];
    if ($payload !== null) { $args[CURLOPT_POST]=true; $args[CURLOPT_POSTFIELDS]=json_encode($payload,JSON_THROW_ON_ERROR); }
    curl_setopt_array($ch,$args);$raw=curl_exec($ch);$code=curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
    $data=is_string($raw)?json_decode($raw,true):null;
    if ($code<200 || $code>=300 || !is_array($data) || isset($data['error'])) {
        throw new RuntimeException('Meta callback request failed: HTTP '.$code.', code '.($data['error']['code']??'unknown'));
    }
    return $data;
}
try {
    $before=subscriptionRequest($config);
    $backup=__DIR__.'/../.runtime/waba-subscriptions-before.json';
    if(!file_exists($backup)) { file_put_contents($backup,json_encode($before)); chmod($backup,0600); }
    $result=subscriptionRequest($config,['override_callback_uri'=>$callback,'verify_token'=>env('WA_WEBHOOK_VERIFY_TOKEN')]);
    if(empty($result['success']))throw new RuntimeException('Meta did not confirm callback registration.');
    $after=subscriptionRequest($config);
    // Different Graph versions put the override inside whatsapp_business_api_data.
    $found=false;
    $scan=function($item)use(&$scan,&$found,$callback){
        if(!is_array($item))return;
        foreach($item as $key=>$value){
            if($key==='override_callback_uri' && $value===$callback)$found=true;
            if(is_array($value))$scan($value);
        }
    };$scan($after);
    file_put_contents(__DIR__.'/../.runtime/waba-subscriptions-current.json',json_encode($after));
    echo 'Meta callback registration: success'.PHP_EOL;
    echo 'Read-back verification: '.($found?'matched':'not exposed in this API response').PHP_EOL;
    echo 'Callback: '.$callback.PHP_EOL;
    echo "No WhatsApp messages sent.\n";
} catch(Throwable $e) { fwrite(STDERR,$e->getMessage()."\n"); exit(1); }
