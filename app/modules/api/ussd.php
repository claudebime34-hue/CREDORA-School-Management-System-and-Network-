<?php
/**
 * USSD access for parents without a smartphone (Africa's Talking USSD callback).
 * The phone number comes from the mobile network, so it identifies the parent; a 4-digit PIN protects
 * a shared or borrowed phone. First use: prove you are the parent with a child's date of birth, then choose a PIN.
 * Africa's Talking posts sessionId, serviceCode, phoneNumber and text (all inputs so far, joined by "*").
 * Replies start with "CON " (menu continues) or "END " (session ends).
 */
header('Content-Type: text/plain; charset=utf-8');
if (!config('ussd.enabled')) { echo 'END Service unavailable.'; exit; }
$key = (string) config('ussd.key', '');
if ($key !== '' && !hash_equals($key, (string) get('key', ''))) { http_response_code(403); echo 'END Not allowed.'; exit; }

/** USSD screens only show the basic GSM alphabet: strip accents and typographic characters, cut to 182. */
function ussd_out(string $kind, string $text): never
{
    $text = strtr($text, ['é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'à' => 'a', 'â' => 'a', 'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'ù' => 'u', 'û' => 'u', 'ç' => 'c', 'É' => 'E', 'È' => 'E', 'À' => 'A', 'Ç' => 'C', '’' => "'", '‘' => "'", '“' => '"', '”' => '"', '–' => '-', '—' => '-', '·' => '-', '…' => '...', "\u{00A0}" => ' ', "\u{202F}" => ' ']);
    $text = preg_replace('/[^\x0A\x20-\x7E]/', '', $text);
    echo $kind . ' ' . mb_substr($text, 0, 182);
    exit;
}

$phone = phone_e164((string) post('phoneNumber'));
$in = (string) post('text') === '' ? [] : explode('*', (string) post('text'));
if (!$phone) ussd_out('END', 'Invalid number.');

// Find the parent account by phone number (stored numbers may be written in different ways)
$parent = null;
$tail = substr(preg_replace('/\D/', '', $phone), -8);
foreach (all("SELECT u.* FROM users u JOIN user_roles r ON r.user_id=u.id AND r.role='parent' WHERE u.status='active' AND u.phone LIKE ?", ['%' . $tail]) as $u) {
    if (phone_e164((string)$u['phone']) === $phone) { $parent = $u; break; }
}
if (!$parent) ussd_out('END', 'CREDORA: this number is not registered. Ask the school to add your phone number to your parent account.');
set_lang($parent['language'] === 'fr' ? 'fr' : 'en');
if ($parent['ussd_locked_until'] && $parent['ussd_locked_until'] > date('Y-m-d H:i:s')) ussd_out('END', t('Too many wrong attempts. Try again after :t.', ['t' => date('H:i', strtotime($parent['ussd_locked_until']))]));

$fail = function (string $msg) use ($parent): never {
    $n = (int)$parent['ussd_fails'] + 1;
    update('users', ['ussd_fails' => $n >= 3 ? 0 : $n, 'ussd_locked_until' => $n >= 3 ? date('Y-m-d H:i:s', time() + 1800) : null], 'id=?', [$parent['id']]);
    audit('ussd.failed', 'user', $parent['id'], 'denied', ['attempt' => $n]);
    ussd_out('END', $n >= 3 ? t('Too many wrong attempts. Try again in 30 minutes.') : $msg);
};

$kids = all("SELECT s.*, c.name cname FROM student_guardians g JOIN students s ON s.id=g.student_id LEFT JOIN classes c ON c.id=s.class_id WHERE g.user_id=? AND g.verified=1 AND s.status='active' ORDER BY s.first_name", [$parent['id']]);
if (!$kids) ussd_out('END', t('CREDORA: no child is linked to your account yet. Please contact the school.'));

// ---- First use: create a PIN
if (!$parent['ussd_pin']) {
    if (count($in) === 0) ussd_out('CON', t('Welcome to CREDORA. To create your PIN, enter the date of birth of one of your children (DDMMYYYY):'));
    $dob = preg_match('/^(\d{2})(\d{2})(\d{4})$/', $in[0], $m) ? "$m[3]-$m[2]-$m[1]" : '';
    if (!$dob || !in_array($dob, array_column($kids, 'dob'), true)) $fail(t('This date of birth does not match your children. Please try again.'));
    if (count($in) === 1) ussd_out('CON', t('Choose a 4-digit PIN:'));
    if (!preg_match('/^\d{4}$/', $in[1])) ussd_out('END', t('The PIN must be 4 digits. Please dial again.'));
    if (count($in) === 2) ussd_out('CON', t('Enter the PIN again:'));
    if ($in[2] !== $in[1]) ussd_out('END', t('The two PINs are different. Please dial again.'));
    update('users', ['ussd_pin' => password_hash($in[1], PASSWORD_DEFAULT), 'ussd_fails' => 0, 'ussd_locked_until' => null], 'id=?', [$parent['id']]);
    audit('ussd.pin_created', 'user', $parent['id']);
    ussd_out('END', t('Your PIN is ready. Dial again to see your children’s information.'));
}

// ---- Sign in with the PIN
if (count($in) === 0) ussd_out('CON', t('CREDORA') . "\n" . t('Enter your 4-digit PIN:'));
if (!password_verify($in[0], (string)$parent['ussd_pin'])) $fail(t('Wrong PIN.'));
if ((int)$parent['ussd_fails']) update('users', ['ussd_fails' => 0], 'id=?', [$parent['id']]);

// ---- Choose a child (skipped when there is only one)
$pos = 1;
if (count($kids) > 1) {
    if (count($in) === 1) {
        $menu = t('Choose a child:');
        foreach ($kids as $i => $k) $menu .= "\n" . ($i + 1) . '. ' . $k['first_name'];
        ussd_out('CON', $menu);
    }
    $kid = $kids[(int)$in[1] - 1] ?? null;
    if (!$kid) ussd_out('END', t('Invalid choice.'));
    $pos = 2;
} else $kid = $kids[0];

if (count($in) === $pos) ussd_out('CON', $kid['first_name'] . ' (' . ($kid['cname'] ?: '-') . ")\n1. " . t('Fees balance') . "\n2. " . t('Latest results') . "\n3. " . t('Attendance (30 days)') . "\n4. " . t('Latest notice'));

$sid = (int)$kid['school_id'];
audit('ussd.view', 'student', $kid['id'], 'success', ['item' => $in[$pos]]);
switch ($in[$pos]) {
    case '1':
        $bal = (int) val("SELECT COALESCE(SUM(total-paid),0) FROM invoices WHERE student_id=? AND status IN ('unpaid','partial')", [$kid['id']]);
        if ($bal <= 0) ussd_out('END', t(':n: no balance. Thank you!', ['n' => $kid['first_name']]));
        $msg = t(':n: balance :b.', ['n' => $kid['first_name'], 'b' => money($bal)]);
        $plan = one("SELECT * FROM fee_plans WHERE student_id=? AND status='active' ORDER BY id DESC LIMIT 1", [$kid['id']]);
        if ($plan && ($g = feeplan_progress($plan)) && $g['next']) $msg .= ' ' . t('Payment plan: next :a by :d.', ['a' => money($g['next']['remaining']), 'd' => fdate($g['next']['due_date'])]);
        ussd_out('END', $msg . ' ' . t('Pay at the bursary or by Mobile Money.'));
    case '2':
        $rc = one("SELECT rc.average, rc.rank_pos, rc.class_size, t.name tname FROM report_cards rc JOIN terms t ON t.id=rc.term_id WHERE rc.student_id=? AND rc.status='published' ORDER BY rc.generated_at DESC LIMIT 1", [$kid['id']]);
        if (!$rc) ussd_out('END', t('No published results yet for :n.', ['n' => $kid['first_name']]));
        ussd_out('END', t(':n, :t: average :a/20', ['n' => $kid['first_name'], 't' => $rc['tname'], 'a' => fmark($rc['average'])]) . ($rc['rank_pos'] ? ', ' . t('rank :r/:s', ['r' => $rc['rank_pos'], 's' => $rc['class_size']]) : '') . '.');
    case '3':
        $c = pairs("SELECT ar.status, COUNT(*) FROM attendance_records ar JOIN attendance_sessions s ON s.id=ar.session_id WHERE ar.student_id=? AND s.period_id IS NULL AND s.date >= CURDATE() - INTERVAL 30 DAY GROUP BY ar.status", [$kid['id']]);
        if (!$c) ussd_out('END', t('No attendance recorded in the last 30 days.'));
        ussd_out('END', t(':n, last 30 days: present :p, absent :a, late :l.', ['n' => $kid['first_name'], 'p' => (int)($c['present'] ?? 0), 'a' => (int)($c['absent'] ?? 0), 'l' => (int)($c['late'] ?? 0)]));
    case '4':
        $n = one("SELECT title, body, created_at FROM announcements WHERE school_id=? AND (audience IN ('all','parents') OR (audience='class' AND class_id=?)) ORDER BY created_at DESC LIMIT 1", [$sid, $kid['class_id']]);
        if (!$n) ussd_out('END', t('No notices.'));
        ussd_out('END', fdate($n['created_at']) . ': ' . $n['title'] . '. ' . trim(preg_replace('/\s+/', ' ', strip_tags($n['body']))));
}
ussd_out('END', t('Invalid choice.'));
