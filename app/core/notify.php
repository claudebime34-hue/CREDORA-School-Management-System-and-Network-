<?php
/** Notifications: in-app + email + push + SMS/WhatsApp (SMS-FR-095, SMS-FR-102). Delivery: app/core/alerts.php. */

/** Default channel preferences: parents get text alerts unless they opt out (many have no smartphone). */
function notification_prefs(string $kind, int $userId): array
{
    $p = one('SELECT * FROM notification_preferences WHERE user_kind=? AND user_id=?', [$kind, $userId]);
    if ($p) return $p;
    $isParent = $kind === 'sms' && val("SELECT 1 FROM user_roles WHERE user_id=? AND role='parent'", [$userId]);
    return ['email' => 1, 'sms' => $isParent ? 1 : 0, 'whatsapp' => 0, 'push' => 1];
}

/**
 * Notify one person. Every notification is stored in-app and pushed to their phones/browsers.
 * $channels adds 'email' and/or 'sms' (= a text message: WhatsApp or SMS, whichever the person prefers,
 * only when the school has switched that channel on).
 */
function notify(string $kind, int $userId, string $title, string $body = '', string $link = '', array $channels = []): void
{
    $schoolId = $kind === 'sms' ? (int)(val('SELECT school_id FROM users WHERE id=?', [$userId]) ?? 0) : null;
    insert('notifications', [
        'user_kind' => $kind, 'user_id' => $userId, 'school_id' => $schoolId,
        'title' => mb_substr($title, 0, 200), 'body' => mb_substr($body, 0, 500), 'link' => $link ?: null,
    ]);
    $pref = notification_prefs($kind, $userId);
    if ($pref['push'] && val('SELECT 1 FROM push_subscriptions WHERE user_kind=? AND user_id=? LIMIT 1', [$kind, $userId])) {
        alert_queue('push', "$kind:$userId", $title, $body, $link, $kind, $userId);
    }
    if (!$channels) return;
    $u = $kind === 'sms' ? one('SELECT email, phone FROM users WHERE id=?', [$userId]) : one('SELECT email, phone FROM platform_users WHERE id=?', [$userId]);
    if (in_array('email', $channels, true) && $pref['email'] && !empty($u['email'])) send_email($u['email'], $title, $body);
    if (in_array('sms', $channels, true) && !empty($u['phone']) && $schoolId) {
        $school = one('SELECT alert_sms, alert_whatsapp FROM schools WHERE id=?', [$schoolId]);
        if (!empty($pref['whatsapp']) && !empty($school['alert_whatsapp'])) alert_queue('whatsapp', $u['phone'], $title, $body, $link, $kind, $userId);
        elseif ($pref['sms'] && !empty($school['alert_sms'])) alert_queue('sms', $u['phone'], $title, $body, $link, $kind, $userId);
    }
}

function notify_many(string $kind, array $userIds, string $title, string $body = '', string $link = '', array $channels = []): void
{
    foreach (array_unique(array_map('intval', $userIds)) as $id) notify($kind, $id, $title, $body, $link, $channels);
}

function send_email(string $to, string $subject, string $body): bool
{
    $driver = config('mail.driver', 'log');
    $ok = false;
    if ($driver === 'smtp') {
        try { $ok = smtp_send($to, $subject, $body); }
        catch (Throwable $e) { log_line('mail.log', 'SMTP error for ' . $to . ': ' . $e->getMessage()); }
    } elseif ($driver === 'mail') {
        $headers = 'From: ' . config('mail.from') . "\r\nContent-Type: text/plain; charset=UTF-8";
        $ok = @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, $headers);
    } else {
        log_line('mail.log', "TO: $to | SUBJECT: $subject\n$body\n---");
        $ok = true;
    }
    try {
        insert('notification_outbox', ['channel' => 'email', 'recipient' => $to, 'subject' => mb_substr($subject, 0, 200), 'body' => $body, 'status' => $driver === 'log' ? 'logged' : ($ok ? 'sent' : 'failed'), 'school_id' => $_SESSION['sms_school'] ?? null]);
    } catch (Throwable $e) {}
    return $ok;
}

/**
 * Minimal SMTP client (AUTH LOGIN; SSL on 465 or STARTTLS on 587) so mail works on any host
 * with a real mailbox (Gmail/Google Workspace, Zoho, Brevo, the hosting company's mail server…).
 */
function smtp_send(string $to, string $subject, string $body): bool
{
    $c = (array) config('mail.smtp', []);
    $host = (string)($c['host'] ?? ''); $port = (int)($c['port'] ?? 587); $enc = strtolower((string)($c['encryption'] ?? 'tls'));
    if ($host === '') throw new RuntimeException('mail.smtp.host is not set');
    $fp = @stream_socket_client(($enc === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port, $errno, $errstr, 10);
    if (!$fp) throw new RuntimeException("cannot connect to $host:$port ($errstr)");
    stream_set_timeout($fp, 15);
    $read = function () use ($fp): string { $out = ''; while (($line = fgets($fp, 515)) !== false) { $out .= $line; if (isset($line[3]) && $line[3] === ' ') break; } return $out; };
    // $label names the step in error messages, so credentials and message bodies never reach the log
    $cmd = function (string $line, array $okCodes, string $label = '') use ($fp, $read): string {
        if ($line !== '') fwrite($fp, $line . "\r\n");
        $res = $read();
        if (!in_array((int)substr($res, 0, 3), $okCodes, true)) throw new RuntimeException('SMTP ' . ($label ?: strtok($line, ' ') ?: 'greeting') . ' → ' . trim($res));
        return $res;
    };
    $cmd('', [220]);
    $me = parse_url((string) config('base_url'), PHP_URL_HOST) ?: 'localhost';
    $cmd('EHLO ' . $me, [250]);
    if ($enc === 'tls') {
        $cmd('STARTTLS', [220]);
        if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) throw new RuntimeException('STARTTLS failed');
        $cmd('EHLO ' . $me, [250]);
    }
    if (!empty($c['user'])) {
        $cmd('AUTH LOGIN', [334]);
        $cmd(base64_encode((string)$c['user']), [334], 'username');
        $cmd(base64_encode((string)($c['pass'] ?? '')), [235], 'password (check the username and password / app password)');
    }
    $from = (string) config('mail.from');
    $name = (string) config('mail.from_name', config('app_name', 'CREDORA'));
    $cmd('MAIL FROM:<' . $from . '>', [250]);
    $cmd('RCPT TO:<' . $to . '>', [250, 251]);
    $cmd('DATA', [354]);
    $headers = 'From: =?UTF-8?B?' . base64_encode($name) . '?= <' . $from . ">\r\nTo: <$to>\r\nSubject: =?UTF-8?B?" . base64_encode($subject) . "?=\r\nDate: " . date('r')
        . "\r\nMessage-ID: <" . bin2hex(random_bytes(12)) . '@' . $me . ">\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64";
    $cmd($headers . "\r\n\r\n" . chunk_split(base64_encode($body)) . '.', [250], 'message');
    try { $cmd('QUIT', [221]); } catch (Throwable $e) {}
    fclose($fp);
    return true;
}

/** Queue a text message to a phone number (delivered in the background by the configured SMS gateway). */
function send_sms(string $to, string $text): bool
{
    alert_queue('sms', $to, '', $text);
    return true;
}

function unread_count(string $kind, int $userId): int
{
    return (int) val('SELECT COUNT(*) FROM notifications WHERE user_kind=? AND user_id=? AND read_at IS NULL', [$kind, $userId]);
}

/** Notify verified guardians of a student. */
function notify_guardians(int $studentId, string $title, string $body, string $link = '', array $channels = ['email']): void
{
    $ids = array_column(all('SELECT user_id FROM student_guardians WHERE student_id=? AND verified=1', [$studentId]), 'user_id');
    notify_many('sms', $ids, $title, $body, $link, $channels);
}
