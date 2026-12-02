<?php
/** httpSMS inbound commands for verified school parents. */

if (!is_post()) json_out(['ok' => false, 'error' => 'POST required'], 405);
if (config('sms.driver') !== 'httpsms') json_out(['ok' => false, 'error' => 'SMS gateway is not enabled'], 503);

$secret = trim((string)config('sms.httpsms.webhook_secret', ''));
$gatewayPhone = parent_sms_normalize_phone((string)config('sms.httpsms.from', ''));
if (strlen($secret) < 32 || !$gatewayPhone) json_out(['ok' => false, 'error' => 'Webhook is not configured'], 503);

$authorization = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
if (!preg_match('/^Bearer\s+(.+)$/i', $authorization, $match)) json_out(['ok' => false, 'error' => 'Unauthorized'], 401);
try {
    jwt_decode(trim($match[1]), $secret);
} catch (Throwable $e) {
    json_out(['ok' => false, 'error' => 'Unauthorized'], 401);
}

$raw = (string)file_get_contents('php://input', false, null, 0, 16384);
$event = json_decode($raw, true);
if (!is_array($event)) json_out(['ok' => false, 'error' => 'Invalid JSON'], 400);
$eventType = (string)($_SERVER['HTTP_X_EVENT_TYPE'] ?? '');
if ($eventType !== 'message.phone.received' || ($event['type'] ?? '') !== $eventType) {
    json_out(['ok' => true, 'ignored' => true]);
}

$data = is_array($event['data'] ?? null) ? $event['data'] : [];
$contactValue = $data['contact'] ?? '';
$ownerValue = $data['owner'] ?? '';
$sender = parent_sms_normalize_phone(is_scalar($contactValue) ? (string)$contactValue : '');
$owner = parent_sms_normalize_phone(is_scalar($ownerValue) ? (string)$ownerValue : '');
if (!$sender || !$owner || !hash_equals($gatewayPhone, $owner)) json_out(['ok' => false, 'error' => 'Invalid sender or gateway'], 400);

$contentValue = $data['content'] ?? '';
$content = mb_substr(trim(is_scalar($contentValue) ? (string)$contentValue : ''), 0, 240);
[$command, $schoolCode, $commandLanguage] = parent_sms_parse_command($content);
$digits = preg_replace('/\D+/', '', $sender);
$nationalNumber = substr($digits, -9);
$senderHash = hash_hmac('sha256', $sender, (string)config('app_key'));
$providerIdValue = $data['message_id'] ?? $event['id'] ?? hash('sha256', $raw);
$providerId = is_scalar($providerIdValue) ? (string)$providerIdValue : hash('sha256', $raw);
$eventKey = hash('sha256', 'httpsms|' . $providerId);

$matches = all("SELECT DISTINCT u.id user_id, u.school_id, u.phone, u.language user_language,
        sc.code school_code, sc.language school_language, sc.alert_sms,
        st.id student_id, st.first_name
    FROM users u
    JOIN user_roles ur ON ur.user_id=u.id AND ur.role='parent'
    JOIN student_guardians sg ON sg.user_id=u.id AND sg.school_id=u.school_id AND sg.verified=1
    JOIN students st ON st.id=sg.student_id AND st.school_id=u.school_id AND st.status='active'
    JOIN schools sc ON sc.id=u.school_id
    WHERE u.status='active' AND sc.status IN ('active','trial')
      AND RIGHT(REGEXP_REPLACE(u.phone, '[^0-9]', ''), 9)=?", [$nationalNumber]);
$matches = array_values(array_filter($matches, fn($row) => parent_sms_normalize_phone((string)$row['phone']) === $sender));

$result = tx(function () use ($eventKey, $senderHash, $command, $matches, $schoolCode, $commandLanguage, $sender) {
    $inserted = q("INSERT IGNORE INTO parent_sms_inbox (event_key, sender_hash, command, status) VALUES (?, ?, ?, 'ignored')", [
        $eventKey, $senderHash, $command ?: 'unknown',
    ]);
    if ($inserted->rowCount() === 0) return 'duplicate';

    $recentCount = (int)val('SELECT COUNT(*) FROM parent_sms_inbox WHERE sender_hash=? AND created_at >= NOW() - INTERVAL 1 HOUR', [$senderHash]);
    $rateLimited = $recentCount > 20;
    if ($rateLimited && $command !== 'stop') {
        update('parent_sms_inbox', ['status' => 'throttled'], 'event_key=?', [$eventKey]);
        return 'throttled';
    }

    if (!$matches) return 'unmatched';
    if (in_array($command, ['stop', 'start'], true)) {
        $userIds = array_values(array_unique(array_map(fn($row) => (int)$row['user_id'], $matches)));
        $smsPreference = $command === 'start' ? 1 : 0;
        foreach ($userIds as $userId) q("INSERT INTO notification_preferences (user_kind, user_id, sms) VALUES ('sms', ?, ?) ON DUPLICATE KEY UPDATE sms=VALUES(sms)", [$userId, $smsPreference]);

        $schoolIds = array_values(array_unique(array_map(fn($row) => (int)$row['school_id'], $matches)));
        $schoolId = count($schoolIds) === 1 ? $schoolIds[0] : null;
        $language = $commandLanguage;
        if ($language === null && $schoolId !== null) $language = (string)($matches[0]['user_language'] ?: $matches[0]['school_language']);
        if (!$rateLimited && !alert_queue('sms', $sender, '', parent_sms_subscription_message($command, $language), null, null, null, $schoolId)) {
            throw new RuntimeException('Could not queue parent SMS preference confirmation');
        }
        update('parent_sms_inbox', ['school_id' => $schoolId, 'status' => $rateLimited ? 'throttled' : 'processed'], 'event_key=?', [$eventKey]);
        return $command === 'stop' ? 'opted_out' : 'opted_in';
    }

    $matches = array_values(array_filter($matches, fn($row) => !empty($row['alert_sms'])));
    if (!$matches) return 'school_sms_disabled';
    $schools = [];
    foreach ($matches as $row) $schools[(int)$row['school_id']][] = $row;

    if ($schoolCode !== null) {
        $schools = array_filter($schools, fn($rows) => strcasecmp((string)$rows[0]['school_code'], $schoolCode) === 0);
        if (!$schools) return 'unmatched_school';
    } elseif (count($schools) > 1) {
        $text = parent_sms_multi_school_message($commandLanguage);
        if (!alert_queue('sms', $sender, '', $text)) throw new RuntimeException('Could not queue parent SMS reply');
        update('parent_sms_inbox', ['status' => 'processed'], 'event_key=?', [$eventKey]);
        return 'school_code_required';
    }

    $schoolId = (int)array_key_first($schools);
    $schoolRows = $schools[$schoolId];
    $students = [];
    foreach ($schoolRows as $row) $students[(int)$row['student_id']] = $row;
    $language = $commandLanguage ?? (string)($schoolRows[0]['user_language'] ?: $schoolRows[0]['school_language']);
    $text = parent_sms_reply_text($command, array_values($students), $schoolId, $language);

    if (!alert_queue('sms', $sender, '', $text, null, null, null, $schoolId)) throw new RuntimeException('Could not queue parent SMS reply');
    update('parent_sms_inbox', ['school_id' => $schoolId, 'status' => 'processed'], 'event_key=?', [$eventKey]);
    return 'processed';
});

json_out(['ok' => true, 'result' => $result]);

function parent_sms_normalize_phone(string $phone): ?string
{
    $digits = preg_replace('/\D+/', '', trim($phone));
    if ($digits === '') return null;
    if (str_starts_with($digits, '00')) $digits = substr($digits, 2);
    $countryCode = preg_replace('/\D+/', '', (string)config('sms.country_code', '237'));
    if ($countryCode !== '' && str_starts_with($digits, $countryCode) && strlen($digits) >= strlen($countryCode) + 8) return '+' . $digits;
    if (str_starts_with($digits, '0')) $digits = substr($digits, 1);
    if ($countryCode !== '' && strlen($digits) === 9) return '+' . $countryCode . $digits;
    return phone_e164($phone);
}

function parent_sms_parse_command(string $content): array
{
    $aliases = [
        'AIDE' => ['help', 'fr'], 'HELP' => ['help', 'en'],
        'FRAIS' => ['fees', 'fr'], 'FEES' => ['fees', 'en'],
        'ABSENCE' => ['attendance', 'fr'], 'ATTENDANCE' => ['attendance', 'en'],
        'NOTES' => ['results', 'fr'], 'NOTE' => ['results', 'fr'], 'MOYENNE' => ['results', 'fr'], 'RESULTAT' => ['results', 'fr'], 'RESULTATS' => ['results', 'fr'], 'BULLETIN' => ['results', 'fr'],
        'GRADES' => ['results', 'en'], 'GRADE' => ['results', 'en'], 'RESULTS' => ['results', 'en'], 'RESULT' => ['results', 'en'],
        'PAIEMENT' => ['payment', 'fr'], 'PAIEMENTS' => ['payment', 'fr'],
        'PAYMENT' => ['payment', 'en'], 'PAYMENTS' => ['payment', 'en'], 'MOMO' => ['payment', null],
        'STOP' => ['stop', null], 'ARRET' => ['stop', 'fr'], 'ARRÊT' => ['stop', 'fr'],
        'START' => ['start', null], 'REPRENDRE' => ['start', 'fr'], 'REACTIVER' => ['start', 'fr'],
    ];
    $tokens = preg_split('/\s+/', mb_strtoupper(trim($content))) ?: [];
    $first = $tokens[0] ?? '';
    if (isset($aliases[$first])) return [$aliases[$first][0], null, $aliases[$first][1]];
    $second = $tokens[1] ?? '';
    if (isset($aliases[$second]) && preg_match('/^[A-Z0-9_-]{1,30}$/', $first)) return [$aliases[$second][0], $first, $aliases[$second][1]];
    return [null, null, null];
}

function parent_sms_multi_school_message(?string $language): string
{
    if ($language === 'fr') return 'Plusieurs ecoles sont liees a ce numero. Envoyez CODE FRAIS, NOTES ou PAIEMENT. CODE = code de votre ecole.';
    if ($language === 'en') return 'More than one school is linked to this number. Send CODE FEES, GRADES or PAYMENT. CODE is your school code.';
    return 'Plusieurs ecoles sont liees. Envoyez CODE FRAIS ou PAIEMENT. / Multiple schools linked. Send CODE FEES or PAYMENT.';
}

function parent_sms_subscription_message(string $command, ?string $language): string
{
    if ($command === 'stop') {
        if ($language === 'fr') return 'Alertes SMS automatiques desactivees. Envoyez REPRENDRE pour reactiver. Vos commandes FRAIS et NOTES restent disponibles.';
        if ($language === 'en') return 'Automatic SMS alerts stopped. Send START to resume. FEES and GRADES requests still work.';
        return 'Alertes SMS desactivees. Envoyez REPRENDRE. / SMS alerts stopped. Send START. FRAIS/NOTES still work.';
    }
    if ($language === 'fr') return 'Alertes SMS reactives si votre ecole les active. Envoyez ARRET pour desactiver.';
    if ($language === 'en') return 'SMS alerts re-enabled if your school has them on. Send STOP to disable.';
    return 'Alertes SMS reactives si ecole active. / SMS alerts re-enabled if school allows. Send STOP to disable.';
}

function parent_sms_reply_text(?string $command, array $students, int $schoolId, string $language): string
{
    $fr = $language === 'fr';
    if ($command === 'fees') {
        $balance = 0;
        foreach ($students as $student) $balance += student_balance((int)$student['student_id']);
        if ($balance <= 0) return $fr ? 'Aucun solde de frais impaye pour les enfants lies.' : 'No school fee balance is due for your linked children.';
        return ($fr ? 'Solde total des frais: ' : 'Total school fees due: ') . number_format($balance, 0, ',', ' ') . ' FCFA.';
    }

    if ($command === 'attendance') {
        $recent = [];
        foreach ($students as $student) {
            $record = one("SELECT s.date, ar.status FROM attendance_records ar JOIN attendance_sessions s ON s.id=ar.session_id
                WHERE ar.student_id=? AND s.school_id=? AND s.date >= CURDATE() - INTERVAL 30 DAY AND ar.status IN ('absent','late')
                ORDER BY s.date DESC, s.id DESC LIMIT 1", [(int)$student['student_id'], $schoolId]);
            if ($record) $recent[] = $student['first_name'] . ' ' . ($fr ? ($record['status'] === 'late' ? 'retard' : 'absent') : $record['status']) . ' ' . date('d/m', strtotime($record['date']));
            if (count($recent) >= 4) break;
        }
        if (!$recent) return $fr ? 'Aucune absence ni retard enregistre sur les 30 derniers jours.' : 'No absence or late arrival recorded in the last 30 days.';
        return ($fr ? '30 derniers jours: ' : 'Last 30 days: ') . implode('; ', $recent) . '.';
    }

    if ($command === 'results') {
        $scale = (float)val('SELECT mark_max FROM schools WHERE id=?', [$schoolId]);
        if ($scale <= 0) $scale = 20;
        $scaleDecimals = abs($scale - round($scale)) < 0.001 ? 0 : 1;
        $latest = [];
        $resultStudents = $students;
        usort($resultStudents, fn($a, $b) => strnatcasecmp((string)$a['first_name'], (string)$b['first_name']));
        foreach ($resultStudents as $student) {
            $card = one("SELECT t.name term_name, rc.average, rc.rank_pos, rc.class_size
                FROM report_cards rc JOIN terms t ON t.id=rc.term_id
                WHERE rc.school_id=? AND rc.student_id=? AND rc.status='published'
                ORDER BY t.start_date DESC, rc.generated_at DESC, rc.id DESC LIMIT 1", [$schoolId, (int)$student['student_id']]);
            if (!$card) continue;
            $term = mb_strimwidth((string)$card['term_name'], 0, 8, '');
            $average = $card['average'] === null ? '—' : number_format((float)$card['average'], 1, $fr ? ',' : '.', ' ');
            $markScale = number_format($scale, $scaleDecimals, $fr ? ',' : '.', ' ');
            $rank = $card['rank_pos'] && $card['class_size'] ? ' (' . (int)$card['rank_pos'] . '/' . (int)$card['class_size'] . ')' : '';
            $name = mb_strimwidth((string)$student['first_name'], 0, 12, '');
            $latest[] = $name . ' ' . $term . ' ' . $average . '/' . $markScale . $rank;
            if (count($latest) >= 4) break;
        }
        if (!$latest) return $fr ? 'Aucun bulletin publie pour vos enfants.' : 'No report card has been published for your children.';
        return ($fr ? 'Derniers bulletins: ' : 'Latest report cards: ') . implode('; ', $latest) . '.';
    }

    if ($command === 'payment') {
        $studentIds = array_map(fn($student) => (int)$student['student_id'], $students);
        if (!$studentIds) return $fr ? 'Aucun paiement enregistre pour vos enfants.' : 'No payment recorded for your children.';
        $payment = one('SELECT p.amount, p.method, p.status, p.receipt_no, p.paid_at, st.first_name
            FROM payments p JOIN students st ON st.id=p.student_id AND st.school_id=p.school_id
            WHERE p.school_id=? AND p.student_id IN (' . in_list($studentIds) . ')
            ORDER BY p.paid_at DESC, p.id DESC LIMIT 1', array_merge([$schoolId], $studentIds));
        if (!$payment) return $fr ? 'Aucun paiement enregistre pour vos enfants.' : 'No payment recorded for your children.';
        $amount = number_format(abs((int)$payment['amount']), 0, $fr ? ',' : '.', ' ') . ($fr ? ' FCFA' : ' XAF');
        $method = match ($payment['method']) {
            'mtn_momo' => 'MTN', 'orange_money' => 'Orange', 'cash' => $fr ? 'Caisse' : 'Cash',
            'bank' => $fr ? 'Banque' : 'Bank', 'cheque' => 'Cheque', 'online' => 'Campay',
            default => mb_strimwidth((string)$payment['method'], 0, 8, ''),
        };
        $date = date('d/m', strtotime($payment['paid_at']));
        if ($payment['status'] === 'pending') {
            $detail = $fr ? 'en attente ' . $amount . ' ' . $method . ' ' . $date . ', ne repayez pas encore' : 'pending ' . $amount . ' ' . $method . ' ' . $date . ', do not repay yet';
        } elseif ($payment['status'] === 'verified') {
            $detail = ($fr ? 'recu ' : 'paid ') . $amount . ' ' . $method . ' ' . $date . (!empty($payment['receipt_no']) ? ' #' . $payment['receipt_no'] : '');
        } elseif ($payment['status'] === 'failed') {
            $detail = $fr ? 'non confirme ' . $amount . ' ' . $method . ' ' . $date . '. Si debite, contactez l\'ecole.' : 'not confirmed ' . $amount . ' ' . $method . ' ' . $date . '. If debited, contact school.';
        } else {
            $detail = ($fr ? 'reverse ' : 'reversed ') . $amount . ' ' . $method . ' ' . $date;
        }
        $name = mb_strimwidth((string)$payment['first_name'], 0, 12, '');
        return ($fr ? 'Dernier paiement ' : 'Latest payment ') . $name . ': ' . $detail . '.';
    }

    if ($fr) return 'Commandes: FRAIS, PAIEMENT, ABSENCE, NOTES (bulletin publie), AIDE, ARRET/REPRENDRE.';
    return 'Commands: FEES, PAYMENT, ATTENDANCE, GRADES (published report card), HELP, STOP/START.';
}
