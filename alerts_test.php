<?php
// Sends one test SMS, WhatsApp message or email with the provider set in config/config.php.
// Usage (from C:\Xaamp\htdocs\eduvora):
//   C:\Xaamp\php\php.exe alerts_test.php sms 677123456
//   C:\Xaamp\php\php.exe alerts_test.php whatsapp 677123456
//   C:\Xaamp\php\php.exe alerts_test.php email you@example.com
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/app/bootstrap.php';

[$channel, $to] = [$argv[1] ?? '', $argv[2] ?? ''];
if (!in_array($channel, ['sms', 'whatsapp', 'email'], true) || $to === '') {
    echo "Usage: php alerts_test.php sms|whatsapp|email <phone number or email>\n";
    exit(1);
}
$driver = config(($channel === 'email' ? 'mail' : $channel) . '.driver', 'log');
echo "Channel: $channel   Provider: $driver   To: " . ($channel === 'email' ? $to : (phone_e164($to) ?: 'invalid number')) . "\n";
if ($driver === 'log') echo "Provider is 'log': the message is only written to storage/logs/" . ($channel === 'email' ? 'mail' : $channel) . ".log, nothing is sent.\n";

$text = 'CREDORA test message ' . date('H:i') . '. If you received this, alerts are working.';
if ($channel === 'email') {
    $ok = send_email($to, 'CREDORA test email', $text);
    echo $ok ? "Sent.\n" : "FAILED: see storage/logs/mail.log for the reason.\n";
    exit($ok ? 0 : 1);
}
[$ok, $ref, $err] = $channel === 'sms' ? sms_deliver($to, $text) : whatsapp_deliver($to, $text);
echo $ok ? "Sent. Provider reference: $ref\n" : "FAILED: $err\n";
exit($ok ? 0 : 1);
