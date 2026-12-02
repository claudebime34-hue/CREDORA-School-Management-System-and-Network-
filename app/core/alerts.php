<?php
/**
 * Alert delivery: SMS, WhatsApp and push notifications.
 * notify() queues messages in notification_outbox; they are delivered in the background
 * (alerts_dispatch_async() at the end of the request, plus cron.php as a safety net),
 * so pages never wait for a gateway. Drivers are configured in config.php (sms / whatsapp / push).
 */

// ---------------------------------------------------------------------
// Queue
// ---------------------------------------------------------------------

/** Queue one outgoing alert. $recipient: phone number (sms/whatsapp) or "kind:userId" (push). */
function alert_queue(string $channel, string $recipient, string $title, string $body, ?string $link = null, ?string $userKind = null, ?int $userId = null, ?int $schoolId = null): bool
{
    try {
        insert('notification_outbox', ['channel' => $channel, 'recipient' => mb_substr($recipient, 0, 160), 'subject' => mb_substr($title, 0, 200), 'body' => $body, 'link' => $link ? mb_substr($link, 0, 255) : null,
            'user_kind' => $userKind, 'user_id' => $userId, 'status' => 'queued', 'school_id' => $schoolId ?? ($_SESSION['sms_school'] ?? null)]);
        $GLOBALS['EDV_ALERTS_QUEUED'] = true;
        return true;
    } catch (Throwable $e) {
        log_line('error.log', 'alert_queue: ' . $e->getMessage());
        return false;
    }
}

/** Ask the server (in a separate request) to deliver queued alerts; called once at the end of a request. */
function alerts_dispatch_async(): void
{
    if (empty($GLOBALS['EDV_ALERTS_QUEUED']) || PHP_SAPI === 'cli') return;
    $GLOBALS['EDV_ALERTS_QUEUED'] = false;
    $u = parse_url(base_url(url('api/dispatch', ['k' => alerts_key()])));
    if (empty($u['host'])) return;
    $ssl = ($u['scheme'] ?? 'http') === 'https';
    $fp = @fsockopen(($ssl ? 'ssl://' : '') . $u['host'], (int)($u['port'] ?? ($ssl ? 443 : 80)), $errno, $errstr, 2);
    if (!$fp) return;
    fwrite($fp, 'GET ' . ($u['path'] ?? '/') . '?' . ($u['query'] ?? '') . " HTTP/1.1\r\nHost: " . $u['host'] . "\r\nConnection: Close\r\n\r\n");
    fclose($fp);
}

function alerts_key(): string
{
    return substr(hash_hmac('sha256', 'alerts|' . date('YmdH'), (string) config('app_key')), 0, 24);
}

/** Deliver queued alerts (oldest first). Returns [sent, failed]. */
function alerts_dispatch(int $limit = 200): array
{
    $sent = $failed = 0;
    // Claim rows so two dispatchers never send the same message twice
    $token = bin2hex(random_bytes(6));
    q("UPDATE notification_outbox SET status='queued' WHERE status='sending' AND sent_at < NOW() - INTERVAL 15 MINUTE"); // crashed dispatcher
    q("UPDATE notification_outbox SET status='sending', sent_at=NOW(), provider_ref=?, attempts=attempts+1 WHERE status='queued' AND attempts<3 ORDER BY id LIMIT " . (int)$limit, ['claim:' . $token]);
    foreach (all('SELECT * FROM notification_outbox WHERE provider_ref=?', ['claim:' . $token]) as $m) {
        [$ok, $ref, $err] = match ($m['channel']) {
            'sms' => sms_deliver($m['recipient'], alert_text($m)),
            'whatsapp' => whatsapp_deliver($m['recipient'], alert_text($m)),
            'push' => push_deliver((string)$m['user_kind'], (int)$m['user_id'], (string)$m['subject'], (string)$m['body'], (string)$m['link']),
            default => [false, null, 'unknown channel'],
        };
        $retry = !$ok && $m['attempts'] < 3 && $err !== 'no devices';
        update('notification_outbox', ['status' => $ok ? ($ref === 'log' ? 'logged' : 'sent') : ($retry ? 'queued' : 'failed'), 'provider_ref' => $ref, 'error' => $err ? mb_substr($err, 0, 255) : null, 'sent_at' => $ok ? date('Y-m-d H:i:s') : null], 'id=?', [$m['id']]);
        $ok ? $sent++ : $failed++;
    }
    return [$sent, $failed];
}

/** SMS/WhatsApp text: "Title: body" (+ short link), within one or two SMS segments. */
function alert_text(array $m): string
{
    $t = trim((string)$m['subject']);
    $b = trim((string)$m['body']);
    $txt = $t !== '' && $b !== '' && !str_starts_with($b, $t) ? "$t: $b" : ($b ?: $t);
    return mb_strimwidth('CREDORA — ' . $txt, 0, 300, '…');
}

// ---------------------------------------------------------------------
// HTTP + phone helpers
// ---------------------------------------------------------------------

/** POST helper: returns [status, body]. $body array => form-encoded, string => raw. */
function http_post(string $url, $body, array $headers = [], ?string $basicAuth = null): array
{
    $ch = curl_init($url);
    // Some providers' firewalls (e.g. the Africa's Talking sandbox) reject requests without a User-Agent
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 6, CURLOPT_HTTPHEADER => $headers,
        CURLOPT_USERAGENT => 'CREDORA/' . EDV_VERSION, CURLOPT_POSTFIELDS => is_array($body) ? http_build_query($body) : $body]);
    if ($basicAuth) curl_setopt($ch, CURLOPT_USERPWD, $basicAuth);
    $out = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($code === 0) $out = curl_error($ch);
    return [$code, $out];
}

/** Normalise a phone number to E.164 (+2376…). Local Cameroon numbers get the country code. */
function phone_e164(string $p): ?string
{
    $d = preg_replace('/[^\d+]/', '', $p);
    if ($d === '') return null;
    if (str_starts_with($d, '00')) $d = '+' . substr($d, 2);
    if (!str_starts_with($d, '+')) $d = '+' . config('sms.country_code', '237') . ltrim($d, '0');
    return preg_match('/^\+\d{8,15}$/', $d) ? $d : null;
}

// ---------------------------------------------------------------------
// SMS and WhatsApp drivers. Each returns [ok, providerRef, error].
// ---------------------------------------------------------------------

function sms_deliver(string $to, string $text): array
{
    $to = phone_e164($to);
    if (!$to) return [false, null, 'invalid phone number'];
    switch (config('sms.driver', 'log')) {
        case 'twilio':
            $c = config('sms.twilio');
            [$code, $out] = http_post('https://api.twilio.com/2010-04-01/Accounts/' . rawurlencode($c['sid']) . '/Messages.json', ['To' => $to, 'From' => $c['from'], 'Body' => $text], [], $c['sid'] . ':' . $c['token']);
            $j = json_decode($out, true);
            return $code < 300 ? [true, $j['sid'] ?? null, null] : [false, null, $j['message'] ?? "HTTP $code"];
        case 'africastalking':
            $c = config('sms.africastalking');
            $host = $c['username'] === 'sandbox' ? 'api.sandbox.africastalking.com' : 'api.africastalking.com';
            [$code, $out] = http_post("https://$host/version1/messaging", array_filter(['username' => $c['username'], 'to' => $to, 'message' => $text, 'from' => $c['from'] ?: null]), ['apiKey: ' . $c['api_key'], 'Accept: application/json']);
            $r = json_decode($out, true)['SMSMessageData']['Recipients'][0] ?? null;
            return $code < 300 && $r && ($r['statusCode'] ?? 0) < 200 ? [true, $r['messageId'] ?? null, null] : [false, null, $r['status'] ?? "HTTP $code"];
        case 'httpsms':
            // httpSMS: an Android phone with a local SIM sends the message (https://httpsms.com)
            $c = config('sms.httpsms');
            [$code, $out] = http_post('https://api.httpsms.com/v1/messages/send', json_encode(['from' => phone_e164((string)$c['from']), 'to' => $to, 'content' => $text]), ['x-api-key: ' . $c['api_key'], 'Content-Type: application/json', 'Accept: application/json']);
            $j = json_decode($out, true);
            return $code < 300 ? [true, $j['data']['id'] ?? null, null] : [false, null, $j['message'] ?? "HTTP $code"];
        default:
            log_line('sms.log', "TO: $to | $text");
            return [true, 'log', null];
    }
}

function whatsapp_deliver(string $to, string $text): array
{
    $to = phone_e164($to);
    if (!$to) return [false, null, 'invalid phone number'];
    switch (config('whatsapp.driver', 'log')) {
        case 'twilio':
            $c = config('sms.twilio');
            [$code, $out] = http_post('https://api.twilio.com/2010-04-01/Accounts/' . rawurlencode($c['sid']) . '/Messages.json', ['To' => 'whatsapp:' . $to, 'From' => config('whatsapp.twilio.from'), 'Body' => $text], [], $c['sid'] . ':' . $c['token']);
            $j = json_decode($out, true);
            return $code < 300 ? [true, $j['sid'] ?? null, null] : [false, null, $j['message'] ?? "HTTP $code"];
        case 'meta':
            $c = config('whatsapp.meta');
            $payload = ['messaging_product' => 'whatsapp', 'to' => ltrim($to, '+'), 'type' => 'template', 'template' => ['name' => $c['template'], 'language' => ['code' => $c['language'] ?? 'en'], 'components' => [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => $text]]]]]];
            [$code, $out] = http_post('https://graph.facebook.com/v21.0/' . $c['phone_id'] . '/messages', json_encode($payload), ['Authorization: Bearer ' . $c['token'], 'Content-Type: application/json']);
            $j = json_decode($out, true);
            return $code < 300 ? [true, $j['messages'][0]['id'] ?? null, null] : [false, null, $j['error']['message'] ?? "HTTP $code"];
        default:
            log_line('whatsapp.log', "TO: $to | $text");
            return [true, 'log', null];
    }
}

// ---------------------------------------------------------------------
// Push: Web Push (browsers, installed PWA) and Firebase Cloud Messaging (Android apps)
// ---------------------------------------------------------------------

/** VAPID key pair, generated once and kept in storage/keys (outside the web root rules). */
function vapid_keys(): array
{
    $dir = EDV_ROOT . '/storage/keys';
    $file = "$dir/vapid.pem";
    if (!is_file($file)) {
        if (!is_dir($dir)) @mkdir($dir, 0700, true);
        $opts = ['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC];
        $k = @openssl_pkey_new($opts);
        if (!$k) {
            // Windows/XAMPP: OpenSSL needs a config file to create keys; a minimal one is enough
            $cnf = "$dir/openssl.cnf";
            file_put_contents($cnf, "[req]\ndefault_bits = 2048\ndistinguished_name = dn\n[dn]\n");
            $opts['config'] = $cnf;
            $opts['private_key_bits'] = 2048; // ignored for EC keys, but PHP validates it when a config file is given
            $k = openssl_pkey_new($opts);
        }
        if (!$k) return [];
        openssl_pkey_export($k, $pem, null, $opts);
        file_put_contents($file, $pem);
        @chmod($file, 0600);
    }
    $key = openssl_pkey_get_private((string) file_get_contents($file));
    if (!$key) return [];
    $d = openssl_pkey_get_details($key)['ec'];
    $pad = fn($x) => str_pad($x, 32, "\0", STR_PAD_LEFT);
    return ['key' => $key, 'public' => b64url("\x04" . $pad($d['x']) . $pad($d['y']))];
}

/** ES256 JWT signature: convert OpenSSL's DER signature to the raw r||s form JWT expects. */
function es256_sign(string $data, $key): ?string
{
    if (!openssl_sign($data, $der, $key, OPENSSL_ALGO_SHA256)) return null;
    $off = 2;
    if (ord($der[1]) & 0x80) $off += ord($der[1]) & 0x7f;
    $rLen = ord($der[$off + 1]); $r = substr($der, $off + 2, $rLen); $off += 2 + $rLen;
    $sLen = ord($der[$off + 1]); $s = substr($der, $off + 2, $sLen);
    $fix = fn($x) => str_pad(ltrim($x, "\0"), 32, "\0", STR_PAD_LEFT);
    return $fix($r) . $fix($s);
}

/**
 * Web Push without payload: the browser wakes our service worker, which fetches the newest
 * notification for the signed-in user and shows it (no payload encryption needed).
 */
function webpush_send(array $sub): array
{
    $v = vapid_keys();
    if (!$v) return [false, 'no VAPID key'];
    $p = parse_url($sub['endpoint']);
    $aud = $p['scheme'] . '://' . $p['host'];
    $jwtData = b64url(json_encode(['typ' => 'JWT', 'alg' => 'ES256'])) . '.' . b64url(json_encode(['aud' => $aud, 'exp' => time() + 12 * 3600, 'sub' => config('push.subject', 'mailto:support@credora.cm')]));
    $sig = es256_sign($jwtData, $v['key']);
    if (!$sig) return [false, 'signing failed'];
    [$code] = http_post($sub['endpoint'], '', ['TTL: 86400', 'Urgency: high', 'Content-Length: 0', 'Authorization: vapid t=' . $jwtData . '.' . b64url($sig) . ', k=' . $v['public']]);
    return [$code >= 200 && $code < 300, $code === 404 || $code === 410 ? 'gone' : ($code >= 300 ? "HTTP $code" : null)];
}

/** OAuth access token for FCM HTTP v1, from the Firebase service account (cached ~50 min). */
function fcm_access_token(array $sa): ?string
{
    $cache = EDV_ROOT . '/storage/keys/fcm_token.json';
    $c = is_file($cache) ? json_decode((string) file_get_contents($cache), true) : null;
    if ($c && $c['exp'] > time() + 60) return $c['token'];
    $now = time();
    $data = b64url(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])) . '.' . b64url(json_encode(['iss' => $sa['client_email'], 'scope' => 'https://www.googleapis.com/auth/firebase.messaging', 'aud' => $sa['token_uri'], 'iat' => $now, 'exp' => $now + 3600]));
    if (!openssl_sign($data, $sig, $sa['private_key'], OPENSSL_ALGO_SHA256)) return null;
    [$code, $out] = http_post($sa['token_uri'], ['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $data . '.' . b64url($sig)]);
    $j = json_decode($out, true);
    if ($code >= 300 || empty($j['access_token'])) return null;
    @file_put_contents($cache, json_encode(['token' => $j['access_token'], 'exp' => $now + (int)($j['expires_in'] ?? 3600) - 600]));
    return $j['access_token'];
}

function fcm_service_account(): ?array
{
    $f = (string) config('push.fcm_service_account', '');
    if ($f === '') return null;
    if (!preg_match('#^([A-Za-z]:)?[/\\\\]#', $f)) $f = EDV_ROOT . '/' . $f;
    $sa = is_file($f) ? json_decode((string) file_get_contents($f), true) : null;
    return $sa && !empty($sa['private_key']) ? $sa : null;
}

function fcm_send(string $token, string $title, string $body, string $link): array
{
    $sa = fcm_service_account();
    if (!$sa) return [false, 'FCM not configured'];
    $at = fcm_access_token($sa);
    if (!$at) return [false, 'FCM auth failed'];
    $msg = ['message' => ['token' => $token, 'notification' => ['title' => $title, 'body' => mb_strimwidth($body, 0, 240, '…')], 'data' => ['link' => $link],
        'android' => ['priority' => 'high', 'notification' => ['channel_id' => 'credora_alerts', 'color' => '#1F47C9']]]];
    [$code, $out] = http_post('https://fcm.googleapis.com/v1/projects/' . $sa['project_id'] . '/messages:send', json_encode($msg), ['Authorization: Bearer ' . $at, 'Content-Type: application/json']);
    $gone = $code === 404 || str_contains($out, 'UNREGISTERED');
    return [$code < 300, $gone ? 'gone' : ($code >= 300 ? "HTTP $code" : null)];
}

/** Push to every registered device of one user. */
function push_deliver(string $kind, int $userId, string $title, string $body, string $link): array
{
    $subs = all('SELECT * FROM push_subscriptions WHERE user_kind=? AND user_id=?', [$kind, $userId]);
    if (!$subs) return [false, null, 'no devices'];
    $okAny = false; $errs = [];
    foreach ($subs as $s) {
        [$ok, $err] = $s['kind'] === 'fcm' ? fcm_send($s['endpoint'], $title, $body, $link) : webpush_send($s);
        if ($ok) { $okAny = true; update('push_subscriptions', ['last_used_at' => date('Y-m-d H:i:s')], 'id=?', [$s['id']]); }
        elseif ($err === 'gone') q('DELETE FROM push_subscriptions WHERE id=?', [$s['id']]); // uninstalled / unsubscribed
        else $errs[] = $err;
    }
    return [$okAny, $okAny ? count($subs) . ' device(s)' : null, $okAny ? null : (implode('; ', array_filter($errs)) ?: 'no reachable device')];
}

/** Register (or move) a device subscription to the signed-in user. */
function push_register(string $kind, string $endpoint, ?string $p256dh = null, ?string $auth = null, ?string $app = null): void
{
    [$uk, $uid] = sms_user() ? ['sms', uid()] : (pu() ? ['platform', puid()] : [null, null]);
    $h = hash('sha256', $endpoint);
    $row = ['user_kind' => $uk, 'user_id' => $uid, 'kind' => $kind, 'endpoint' => $endpoint, 'p256dh' => $p256dh, 'auth' => $auth, 'app' => $app, 'user_agent' => mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255)];
    if (val('SELECT 1 FROM push_subscriptions WHERE endpoint_hash=?', [$h])) update('push_subscriptions', $row, 'endpoint_hash=?', [$h]);
    else insert('push_subscriptions', $row + ['endpoint_hash' => $h]);
}

/** Phones of the Android apps report their FCM token once; link it to whoever signs in on that phone. */
function push_link_device(): void
{
    if (!empty($_GET['push_device']) && is_string($_GET['push_device']) && strlen($_GET['push_device']) < 400) $_SESSION['push_device'] = $_GET['push_device'];
    if (empty($_SESSION['push_device'])) return;
    [$uk, $uid] = sms_user() ? ['sms', uid()] : (pu() ? ['platform', puid()] : [null, null]);
    if (!$uid) return;
    $key = $uk . ':' . $uid;
    if (($_SESSION['push_device_linked'] ?? '') === $key) return;
    push_register('fcm', (string)$_SESSION['push_device'], null, null, app_client()['app'] ?? null);
    $_SESSION['push_device_linked'] = $key;
}
