<?php
/** Parent portal — linked, verified children only (SMS-FR-043, 066, 081, 090..096; AC-005). */
require_sms(['parent']);
$a = action();
$sid = sid();
$kids = parent_child_ids();

function pick_child(array $kids): ?array
{
    $id = int_in('id') ?: ($kids[0] ?? 0);
    if (!$id) return null;
    return guard_student($id); // denies any student not verified-linked to this parent
}

if (is_post()) {
    csrf_check();
    if ($a === 'justify') {
        $st = pick_child($kids);
        $from = (string)post('date_from');
        $to = (string)post('date_to') ?: $from;
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) || $to < $from || trim((string)post('reason')) === '') { flash('error', t('Enter valid dates and a reason.')); back(); }
        $file = null;
        try { $up = handle_upload('file', 'justifications', ['jpg', 'jpeg', 'png', 'pdf']); $file = $up['path'] ?? null; } catch (RuntimeException $e) { flash('error', $e->getMessage()); back(); }
        $jid = insert('absence_justifications', ['school_id' => $sid, 'student_id' => $st['id'], 'parent_id' => uid(), 'date_from' => $from, 'date_to' => $to, 'reason' => mb_substr((string)post('reason'), 0, 2000), 'file_path' => $file]);
        audit('attendance.justification_submitted', 'absence_justification', $jid);
        $admins = array_column(all("SELECT u.id FROM users u JOIN user_roles r ON r.user_id=u.id AND r.role='admin' WHERE u.school_id=?", [$sid]), 'id');
        notify_many('sms', $admins, t('New absence justification'), $st['first_name'] . ' ' . $st['last_name'], url('sms/attendance', ['a' => 'justifications']));
        flash('success', t('Justification sent. You can follow its status here.'));
        redirect(url('sms/parent', ['a' => 'attendance', 'id' => $st['id']]));
    }
    if ($a === 'pay') {
        $inv = tfind('invoices', int_in('invoice'));
        guard_student((int)$inv['student_id']);
        if (!in_array($inv['status'], ['unpaid', 'partial'], true)) { flash('error', t('This invoice has no balance.')); back(); }
        if (!school_has('mobile_money')) { flash('error', t('Online payment is not enabled for this school. Please pay at the bursary.')); back(); }
        $balance = (int)$inv['total'] - (int)$inv['paid'];
        $amount = min($balance, max(1, (int)post('amount')));
        $key = 'MOMO-' . strtoupper(rand_token(10));
        try {
            $init = momo_initiate((string)post('phone'), $amount, school()['name'] . ' ' . $inv['invoice_no'], $key);
        } catch (Throwable $e) {
            flash('error', $e->getMessage());
            back();
        }
        $pid = insert('payments', ['school_id' => $sid, 'student_id' => $inv['student_id'], 'invoice_id' => $inv['id'], 'amount' => $amount, 'method' => $init['operator'], 'payer_name' => sms_user()['name'], 'payer_phone' => post('phone'), 'paid_at' => date('Y-m-d H:i:s'), 'status' => 'pending', 'provider' => 'campay', 'provider_ref' => $init['reference'], 'idempotency_key' => $key, 'recorded_by' => null]);
        audit('finance.online_payment_initiated', 'payment', $pid, 'success', ['amount' => $amount, 'operator' => $init['operator']]);
        redirect(url('sms/parent', ['a' => 'pay_wait', 'pid' => $pid]));
    }
    if ($a === 'prep_step') {
        $st = pick_child($kids);
        $paperId = int_in('paper');
        $step = (string)post('step');
        $done = (int)post('done') === 1;
        if (!$st || !in_array($step, ['review', 'practice', 'correct'], true)) abort(404);
        $paper = one("SELECT p.id, p.off_exam_id, p.subject_id, oc.subjects
            FROM off_candidates oc
            JOIN students st ON st.id=oc.student_id AND st.school_id=oc.school_id
            JOIN off_exams x ON x.id=oc.off_exam_id AND x.school_id=oc.school_id
            JOIN off_papers p ON p.off_exam_id=x.id AND p.school_id=x.school_id
            WHERE oc.student_id=? AND oc.school_id=? AND p.id=? AND p.date>=CURDATE() AND x.session_year>=YEAR(CURDATE())",
            [$st['id'], $sid, $paperId]);
        $subjects = array_map('intval', json_decode((string)($paper['subjects'] ?? ''), true) ?: []);
        if (!$paper || ($paper['subject_id'] && !in_array((int)$paper['subject_id'], $subjects, true))) abort(404);
        if ($done) {
            q('INSERT INTO exam_prep_progress (school_id, off_exam_id, off_paper_id, student_id, step_key, completed_by) VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE completed_by=VALUES(completed_by), completed_at=CURRENT_TIMESTAMP',
                [$sid, $paper['off_exam_id'], $paperId, $st['id'], $step, uid()]);
        } else {
            q('DELETE FROM exam_prep_progress WHERE school_id=? AND off_paper_id=? AND student_id=? AND step_key=?', [$sid, $paperId, $st['id'], $step]);
        }
        audit('exam.preparation_step_updated', 'off_paper', $paperId, 'success', ['step' => $step, 'completed' => $done]);
        flash('success', t($done ? 'Preparation step saved.' : 'Preparation step unchecked.'));
        redirect(url('sms/parent', ['a' => 'prep', 'id' => $st['id']]));
    }
}

if ($a === 'pay_wait') {
    $p = tfind('payments', int_in('pid'));
    guard_student((int)$p['student_id']);
    sms_layout_start(t('Mobile Money payment'));
    echo '<div class="card shadow-sm mx-auto" style="max-width:520px"><div class="card-body text-center p-4">';
    if ($p['status'] === 'pending') {
        echo '<div data-poll="' . e(url('api/payment_status', ['id' => $p['id']])) . '"></div><div class="spinner-border text-primary mb-3" role="status"></div><h2 class="h5">' . e(t('Confirm on your phone')) . '</h2><p>' . e(t('A payment request of :a was sent to :p. Enter your Mobile Money PIN on your phone to approve it. Never share your PIN with anyone.', ['a' => money($p['amount']), 'p' => $p['payer_phone']])) . '</p><p class="small text-muted">' . e(t('Reference')) . ': ' . e($p['provider_ref']) . '</p>';
        if (config('payments.mode') === 'simulate') {
            echo '<div class="alert alert-warning small text-start">' . e(t('Simulation mode: no real money moves. Use the buttons to simulate the provider callback (including a duplicate callback).')) . '</div><div class="d-flex justify-content-center gap-2">';
            foreach (['SUCCESSFUL' => ['btn-success', t('Simulate success')], 'FAILED' => ['btn-outline-danger', t('Simulate failure')]] as $st => [$cls, $lbl]) echo '<form method="post" action="' . e(url('api/payment_simulator')) . '">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$p['id'] . '"><input type="hidden" name="status" value="' . $st . '"><button class="btn btn-sm ' . $cls . '">' . e($lbl) . '</button></form>';
            echo '</div>';
        }
    } elseif ($p['status'] === 'verified') {
        echo '<i class="bi bi-check-circle-fill text-success display-4"></i><h2 class="h5 mt-2">' . e(t('Payment received')) . '</h2><a class="btn btn-primary" href="' . e(url('sms/finance', ['a' => 'receipt', 'id' => $p['id']])) . '">' . e(t('View receipt')) . ' ' . e($p['receipt_no']) . '</a>';
        if (config('payments.mode') === 'simulate') echo '<form method="post" action="' . e(url('api/payment_simulator')) . '" class="mt-3">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$p['id'] . '"><input type="hidden" name="status" value="SUCCESSFUL"><button class="btn btn-sm btn-light">' . e(t('Test: resend the same callback (duplicate)')) . '</button></form>';
    } else {
        echo '<i class="bi bi-x-circle-fill text-danger display-4"></i><h2 class="h5 mt-2">' . e(t('Payment not completed')) . '</h2><a class="btn btn-primary" href="' . e(url('sms/parent', ['a' => 'fees', 'id' => $p['student_id']])) . '">' . e(t('Try again')) . '</a>';
    }
    echo '</div></div>';
    sms_layout_end();
    exit;
}

$st = pick_child($kids);
$titles = ['index' => 'My Children', 'child' => 'Profile', 'attendance' => 'Attendance', 'timetable' => 'Timetable', 'transport' => 'Transport', 'canteen' => 'Canteen', 'results' => 'Results', 'assignments' => 'Assignments', 'prep' => 'Exam preparation', 'fees' => 'Fees', 'payments' => 'Payments'];
if (!isset($titles[$a])) abort(404);
if ($a === 'index') redirect(url('sms/dashboard'));
if ($a === 'prep') redirect(url('sms/exam_prep', ['student' => $st['id'] ?? 0]));
sms_layout_start(t($titles[$a]), $st ? $st['first_name'] . ' ' . $st['last_name'] : '');
if (!$st) { echo empty_state(t('No verified children are linked to your account yet. Please contact the school.'), 'people'); sms_layout_end(); exit; }

if (count($kids) > 1) {
    echo '<div class="btn-group btn-group-sm mb-3" role="group" aria-label="' . e(t('Choose child')) . '">';
    foreach ($kids as $k) { $n = one('SELECT first_name FROM students WHERE id=?', [$k]); echo '<a class="btn ' . ((int)$st['id'] === $k ? 'btn-primary' : 'btn-light') . '" href="' . e(url('sms/parent', ['a' => $a, 'id' => $k])) . '">' . e($n['first_name']) . '</a>'; }
    echo '</div>';
}

if ($a === 'child') {
    $cls = one('SELECT c.*, u.name master FROM classes c LEFT JOIN users u ON u.id=c.class_master_id WHERE c.id=?', [$st['class_id']]);
    echo '<div class="card shadow-sm"><div class="card-body d-flex gap-3 align-items-center">' . avatar($st['photo'], $st['first_name'] . ' ' . $st['last_name'], 72) . '<div><h2 class="h5 mb-1">' . e($st['last_name'] . ' ' . $st['first_name']) . '</h2><div class="small">' . e($st['admission_no']) . ' · ' . e($cls['name'] ?? '') . ' · ' . e(t('Class master')) . ': ' . e($cls['master'] ?? '—') . '</div><div class="small text-muted">' . e(t('Date of birth')) . ': ' . e(fdate($st['dob'])) . '</div></div></div></div>';
    $teachers = all('SELECT DISTINCT u.id, u.name, s.name sname FROM teacher_assignments ta JOIN users u ON u.id=ta.teacher_id JOIN subjects s ON s.id=ta.subject_id WHERE ta.class_id=? AND (ta.end_date IS NULL OR ta.end_date>=CURDATE()) ORDER BY s.name', [$st['class_id']]);
    echo '<div class="card shadow-sm mt-3"><div class="card-body"><h2 class="h6">' . e(t('Teachers')) . '</h2>';
    foreach ($teachers as $tch) echo '<div class="d-flex justify-content-between border-bottom py-1"><span>' . e($tch['sname']) . ' — ' . e($tch['name']) . '</span><a class="btn btn-sm btn-light" href="' . e(url('sms/messages', ['a' => 'new', 'to' => $tch['id'], 'student' => $st['id']])) . '"><i class="bi bi-chat-dots"></i> ' . e(t('Message')) . '</a></div>';
    echo '</div></div>';
}

if ($a === 'attendance') {
    $rows = all('SELECT s.date, s.period_id, p.name pname, ar.status, ar.note FROM attendance_records ar JOIN attendance_sessions s ON s.id=ar.session_id LEFT JOIN periods p ON p.id=s.period_id WHERE ar.student_id=? ORDER BY s.date DESC, p.sort LIMIT 120', [$st['id']]);
    $sum = array_count_values(array_column($rows, 'status'));
    echo '<div class="row g-3 mb-3">' . stat_tile(t('Present'), $sum['present'] ?? 0, 'check-circle', 'success') . stat_tile(t('Absent'), $sum['absent'] ?? 0, 'x-circle', 'danger') . stat_tile(t('Late'), $sum['late'] ?? 0, 'clock', 'warning') . stat_tile(t('Excused'), $sum['excused'] ?? 0, 'envelope-check', 'info') . '</div>';
    echo '<div class="row g-3"><div class="col-lg-7"><div class="card shadow-sm"><div class="card-body"><h2 class="h6">' . e(t('Recent records')) . '</h2><table class="table table-sm"><tbody>';
    foreach ($rows as $r) if ($r['status'] !== 'present') echo '<tr><td>' . e(fdate($r['date'])) . '</td><td>' . e($r['pname'] ?: t('Daily register')) . '</td><td>' . badge($r['status']) . '</td><td class="small">' . e($r['note']) . '</td></tr>';
    echo '</tbody></table>' . (!array_filter($rows, fn($r) => $r['status'] !== 'present') ? empty_state(t('No absences or late arrivals recorded.'), 'emoji-smile') : '') . '</div></div></div>';
    $js = all('SELECT * FROM absence_justifications WHERE student_id=? AND parent_id=? ORDER BY created_at DESC', [$st['id'], uid()]);
    echo '<div class="col-lg-5"><form method="post" enctype="multipart/form-data" action="' . e(url('sms/parent', ['a' => 'justify', 'id' => $st['id']])) . '" class="card shadow-sm"><div class="card-body">' . csrf_field() . '<h2 class="h6">' . e(t('Justify an absence')) . '</h2><div class="d-flex gap-2 mb-2"><input class="form-control form-control-sm" type="date" name="date_from" required aria-label="' . e(t('From')) . '"><input class="form-control form-control-sm" type="date" name="date_to" aria-label="' . e(t('To')) . '"></div><textarea class="form-control form-control-sm mb-2" name="reason" rows="3" placeholder="' . e(t('Reason')) . '" required></textarea><input class="form-control form-control-sm mb-2" type="file" name="file" accept="image/*,.pdf"><button class="btn btn-sm btn-primary w-100">' . e(t('Send')) . '</button></div></form>';
    if ($js) { echo '<div class="card shadow-sm mt-3"><div class="card-body"><h2 class="h6">' . e(t('My justifications')) . '</h2>'; foreach ($js as $j) echo '<div class="small border-bottom py-1">' . e(fdate($j['date_from'])) . '–' . e(fdate($j['date_to'])) . ' ' . badge($j['status']) . ' ' . e($j['review_note']) . '</div>'; echo '</div></div>'; }
    echo '</div></div>';
}

if ($a === 'timetable') {
    $v = one("SELECT * FROM timetable_versions WHERE school_id=? AND status='published' ORDER BY published_at DESC LIMIT 1", [$sid]);
    if (!$v || !$st['class_id']) echo empty_state(t('No timetable has been published yet.'), 'calendar');
    else {
        $days = tt_days($sid);
        $periods = all('SELECT * FROM periods WHERE school_id=? ORDER BY sort', [$sid]);
        $map = [];
        foreach (all('SELECT e.*, s.name sname, u.name tname, r.name rname FROM timetable_entries e JOIN subjects s ON s.id=e.subject_id LEFT JOIN users u ON u.id=e.teacher_id LEFT JOIN rooms r ON r.id=e.room_id WHERE e.version_id=? AND e.class_id=?', [$v['id'], $st['class_id']]) as $en) $map[$en['day']][$en['period_id']] = $en;
        echo '<div class="card shadow-sm"><div class="card-body table-responsive"><table class="table table-bordered tt-grid"><thead><tr><th></th>';
        foreach ($days as $d) echo '<th>' . e(day_name($d)) . '</th>';
        echo '</tr></thead><tbody>';
        foreach ($periods as $p) {
            if ($p['is_break']) { echo '<tr class="tt-break"><td colspan="' . (count($days) + 1) . '">' . e($p['name']) . '</td></tr>'; continue; }
            echo '<tr><th class="small">' . e(substr($p['start_time'], 0, 5)) . '</th>';
            foreach ($days as $d) { $en = $map[$d][$p['id']] ?? null; echo '<td>' . ($en ? '<div class="tt-cell"><strong>' . e($en['sname']) . '</strong><br>' . e($en['tname']) . '</div>' : '') . '</td>'; }
            echo '</tr>';
        }
        echo '</tbody></table></div></div>';
    }
}

if ($a === 'transport') {
    $bus = one('SELECT r.name route_name, r.vehicle, r.driver_name, r.driver_phone, r.fee, r.notes,
            s.name stop_name, s.pickup_time, s.dropoff_time
        FROM transport_assignments ta
        JOIN transport_routes r ON r.id=ta.route_id AND r.school_id=ta.school_id
        LEFT JOIN transport_stops s ON s.id=ta.stop_id AND s.route_id=r.id AND s.school_id=ta.school_id
        WHERE ta.student_id=? AND ta.school_id=? LIMIT 1', [$st['id'], $sid]);
    if (!$bus) {
        echo empty_state(t('No transport route has been assigned to this child yet. Please contact the school to confirm the arrangements.'), 'bus-front');
    } else {
        echo '<div class="row g-3"><div class="col-lg-7"><section class="card shadow-sm h-100"><div class="card-body"><div class="d-flex align-items-center gap-3 mb-3"><div class="rounded-circle bg-primary-subtle text-primary p-3"><i class="bi bi-bus-front fs-4"></i></div><div><div class="small text-muted">' . e(t('Assigned school route')) . '</div><h2 class="h4 mb-0">' . e($bus['route_name']) . '</h2></div></div>';
        echo '<div class="row g-3"><div class="col-sm-6"><div class="small text-muted">' . e(t('Vehicle / plate')) . '</div><div class="fw-semibold">' . e($bus['vehicle'] ?: '—') . '</div></div><div class="col-sm-6"><div class="small text-muted">' . e(t('Stop')) . '</div><div class="fw-semibold">' . e($bus['stop_name'] ?: t('Stop to be confirmed')) . '</div></div>';
        echo '<div class="col-sm-6"><div class="small text-muted"><i class="bi bi-sunrise me-1"></i>' . e(t('Morning pick-up')) . '</div><div class="fw-semibold">' . e($bus['pickup_time'] ? substr($bus['pickup_time'], 0, 5) : '—') . '</div></div><div class="col-sm-6"><div class="small text-muted"><i class="bi bi-sunset me-1"></i>' . e(t('Afternoon drop-off')) . '</div><div class="fw-semibold">' . e($bus['dropoff_time'] ? substr($bus['dropoff_time'], 0, 5) : '—') . '</div></div></div>';
        if (trim((string)$bus['notes']) !== '') echo '<div class="alert alert-light border mt-3 mb-0 small"><i class="bi bi-info-circle me-1"></i>' . nl2br(e($bus['notes'])) . '</div>';
        if ((float)$bus['fee'] > 0) echo '<div class="small text-muted mt-3">' . e(t('Transport fee per term')) . ': <strong class="text-body">' . money($bus['fee']) . '</strong></div>';
        echo '</div></section></div><div class="col-lg-5"><section class="card shadow-sm h-100"><div class="card-body"><h2 class="h6"><i class="bi bi-person-lines-fill me-1"></i>' . e(t('Driver contact')) . '</h2>';
        if (trim((string)$bus['driver_name']) !== '') echo '<div class="mb-2">' . e($bus['driver_name']) . '</div>';
        if (trim((string)$bus['driver_phone']) !== '') {
            $tel = preg_replace('/[^0-9+]/', '', (string)$bus['driver_phone']);
            echo '<a class="btn btn-primary" href="tel:' . e($tel) . '"><i class="bi bi-telephone me-1"></i>' . e($bus['driver_phone']) . '</a>';
        } else echo '<p class="small text-muted mb-0">' . e(t('The school has not added a driver phone number. Contact the school office for help.')) . '</p>';
        echo '</div></section></div></div>';
    }
}

if ($a === 'canteen') {
    $plan = one('SELECT plan, start_date, end_date, fee, notes FROM canteen_subscriptions
        WHERE school_id=? AND student_id=? AND start_date<=CURDATE() AND end_date>=CURDATE()
        ORDER BY start_date DESC, id DESC LIMIT 1', [$sid, $st['id']]);
    $menus = all("SELECT date, meal, description, price FROM canteen_menus
        WHERE school_id=? AND date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 6 DAY)
        ORDER BY date, CASE meal WHEN 'breakfast' THEN 1 WHEN 'lunch' THEN 2 ELSE 3 END, id", [$sid]);
    if ($plan) {
        echo '<section class="card shadow-sm mb-3"><div class="card-body"><div class="d-flex align-items-start gap-3"><div class="rounded-circle bg-success-subtle text-success p-3"><i class="bi bi-cup-hot fs-4"></i></div><div class="flex-grow-1"><div class="small text-muted">' . e(t('Current meal plan')) . '</div><h2 class="h5 mb-1">' . e($plan['plan']) . '</h2><div class="small text-muted">' . e(t(':from to :to', ['from' => fdate($plan['start_date']), 'to' => fdate($plan['end_date'])])) . ($plan['fee'] > 0 ? ' · ' . e(t('Fee')) . ': ' . money($plan['fee']) : '') . '</div></div></div>';
        if (trim((string)$plan['notes']) !== '') echo '<div class="alert alert-warning mt-3 mb-0 small"><i class="bi bi-heart-pulse me-1"></i><strong>' . e(t('Dietary notes')) . '</strong><div>' . nl2br(e($plan['notes'])) . '</div></div>';
        echo '</div></section>';
    }
    if (!$menus) {
        echo empty_state(t('No canteen menu has been published for the coming week.'), 'cup-hot');
    } else {
        $mealLabels = ['breakfast' => 'Breakfast', 'lunch' => 'Lunch', 'snack' => 'Snack'];
        $byDate = [];
        foreach ($menus as $menu) $byDate[$menu['date']][] = $menu;
        echo '<div class="d-flex flex-wrap align-items-end justify-content-between gap-2 mb-3"><div><h2 class="h5 mb-1">' . e(t('This week at the canteen')) . '</h2><div class="small text-muted">' . e(t('Menus published by the school')) . '</div></div></div><div class="row g-3">';
        foreach ($byDate as $date => $items) {
            echo '<div class="col-md-6 col-xl-4"><section class="card shadow-sm h-100"><div class="card-header bg-white fw-semibold"><i class="bi bi-calendar-event text-primary me-1"></i>' . e(fdate($date)) . '</div><div class="list-group list-group-flush">';
            foreach ($items as $item) echo '<div class="list-group-item"><div class="d-flex justify-content-between gap-2"><span class="small text-muted">' . e(t($mealLabels[$item['meal']] ?? $item['meal'])) . '</span>' . ((float)$item['price'] > 0 ? '<span class="small fw-semibold">' . money($item['price']) . '</span>' : '') . '</div><div>' . e($item['description']) . '</div></div>';
            echo '</div></section></div>';
        }
        echo '</div>';
    }
}

if ($a === 'results') {
    $cards = all("SELECT rc.*, t.name tname FROM report_cards rc JOIN terms t ON t.id=rc.term_id WHERE rc.student_id=? AND rc.status='published' ORDER BY t.start_date DESC", [$st['id']]);
    $marks = all("SELECT m.score, m.comment, e.name ename, e.max_mark, sb.name sname FROM marks m JOIN exams e ON e.id=m.exam_id JOIN subjects sb ON sb.id=m.subject_id JOIN result_submissions rs ON rs.exam_id=m.exam_id AND rs.subject_id=m.subject_id AND rs.class_id=? AND rs.status='published' WHERE m.student_id=? ORDER BY e.id DESC, sb.name", [$st['class_id'], $st['id']]);
    echo '<div class="card shadow-sm mb-3"><div class="card-body"><h2 class="h6">' . e(t('Report cards')) . '</h2>';
    if (!$cards) echo empty_state(t('No report card has been published yet.'), 'award');
    foreach ($cards as $c) echo '<div class="d-flex justify-content-between align-items-center border-bottom py-2"><span><strong>' . e($c['tname']) . '</strong> — ' . e(t('Average')) . ' ' . e($c['average']) . ' · ' . e(t('Rank')) . ' ' . (int)$c['rank_pos'] . '/' . (int)$c['class_size'] . '</span><a class="btn btn-sm btn-outline-primary" href="' . e(url('sms/results', ['a' => 'card', 'term' => $c['term_id'], 'student' => $st['id']])) . '">' . e(t('Open')) . '</a></div>';
    echo '</div></div>';
    if ($marks) {
        echo '<div class="card shadow-sm"><div class="card-body"><h2 class="h6">' . e(t('Published marks')) . '</h2><table class="table table-sm"><thead><tr><th>' . e(t('Exam')) . '</th><th>' . e(t('Subject')) . '</th><th>' . e(t('Score')) . '</th></tr></thead><tbody>';
        foreach ($marks as $m) echo '<tr><td>' . e($m['ename']) . '</td><td>' . e($m['sname']) . '</td><td>' . ($m['score'] !== null ? e($m['score']) . ' / ' . (float)$m['max_mark'] : e($m['comment'])) . '</td></tr>';
        echo '</tbody></table></div></div>';
        if (get('explain')) {
            // AI-FR-023: only published data for this linked child, pseudonymised
            $summary = implode("\n", array_map(fn($m) => $m['ename'] . ' · ' . $m['sname'] . ': ' . ($m['score'] ?? 'ABS') . '/' . (float)$m['max_mark'], array_slice($marks, 0, 40)));
            $r = ai_run('progress_explain', 'progress_explain', ['marks' => $summary, 'summary' => t('Published marks for your child:') . "\n" . $summary, 'name' => $st['first_name']], [$st['first_name'], $st['last_name']]);
            echo '<div class="card shadow-sm mt-3"><div class="card-body">' . ai_note($r) . '<div style="white-space:pre-wrap">' . e($r['text']) . '</div></div></div>';
        } else echo '<a class="btn btn-sm btn-outline-primary mt-3" href="' . e(url('sms/parent', ['a' => 'results', 'id' => $st['id'], 'explain' => 1])) . '"><i class="bi bi-stars"></i> ' . e(t('Help me understand these results')) . '</a>';
    }
}

if ($a === 'assignments') {
    $rows = all('SELECT a.*, s.name sname, sb.status sstatus, sb.score, sb.feedback FROM assignments a JOIN subjects s ON s.id=a.subject_id LEFT JOIN submissions sb ON sb.assignment_id=a.id AND sb.student_id=? WHERE a.class_id=? AND a.visible_to_parents=1 ORDER BY a.due_at DESC LIMIT 50', [$st['id'], $st['class_id']]);
    $docs = all('SELECT l.*, s.name sname FROM lesson_plans l LEFT JOIN subjects s ON s.id=l.subject_id WHERE l.class_id=? AND l.share_with_parents=1 ORDER BY l.created_at DESC LIMIT 20', [$st['class_id']]);
    echo '<div class="card shadow-sm"><div class="list-group list-group-flush">';
    foreach ($rows as $r) echo '<div class="list-group-item"><div class="d-flex justify-content-between"><strong>' . e($r['title']) . '</strong>' . badge($r['sstatus'] ?? 'pending') . '</div><div class="small text-muted">' . e($r['sname']) . ' · ' . e(t('Due')) . ' ' . e(fdate($r['due_at'], true)) . ($r['score'] !== null ? ' · ' . e(t('Score')) . ' ' . e($r['score']) . '/' . (float)$r['max_score'] : '') . '</div>' . ($r['instructions'] ? '<div class="small mt-1">' . nl2br(e(mb_strimwidth($r['instructions'], 0, 300, '…'))) . '</div>' : '') . ($r['feedback'] ? '<div class="small mt-1 text-primary"><i class="bi bi-chat-left-quote"></i> ' . e($r['feedback']) . '</div>' : '') . ($r['file_path'] ? '<a class="small" href="' . e(file_url($r['file_path'])) . '"><i class="bi bi-paperclip"></i> ' . e(t('Attachment')) . '</a>' : '') . '</div>';
    if (!$rows) echo empty_state(t('No assignments shared yet.'));
    echo '</div></div>';
    if ($docs) { echo '<div class="card shadow-sm mt-3"><div class="card-body"><h2 class="h6">' . e(t('Learning materials')) . '</h2>'; foreach ($docs as $d) echo '<div class="border-bottom py-1">' . e($d['title']) . ' <span class="small text-muted">' . e($d['sname']) . '</span>' . ($d['file_path'] ? ' <a class="small" href="' . e(file_url($d['file_path'])) . '"><i class="bi bi-download"></i></a>' : '') . '</div>'; echo '</div></div>'; }
}

if ($a === 'prep') {
    $sessions = all("SELECT x.id exam_id, x.name exam_name, x.board, x.session_year, oc.subjects,
            p.id paper_id, p.subject_id, p.paper, p.date, p.start_time, p.end_time, sb.name subject_name
        FROM off_candidates oc
        JOIN students st ON st.id=oc.student_id AND st.school_id=oc.school_id
        JOIN off_exams x ON x.id=oc.off_exam_id AND x.school_id=oc.school_id
        JOIN off_papers p ON p.off_exam_id=x.id AND p.school_id=x.school_id
        LEFT JOIN subjects sb ON sb.id=p.subject_id AND sb.school_id=p.school_id
        WHERE oc.student_id=? AND oc.school_id=? AND p.date>=CURDATE() AND x.session_year>=YEAR(CURDATE())
        ORDER BY x.session_year, p.date, p.start_time, p.id", [$st['id'], $sid]);
    $sessions = array_values(array_filter($sessions, function ($row) {
        if (!$row['subject_id']) return true;
        $subjects = array_map('intval', json_decode((string)$row['subjects'], true) ?: []);
        return in_array((int)$row['subject_id'], $subjects, true);
    }));
    $paperIds = array_values(array_unique(array_map('intval', array_column($sessions, 'paper_id'))));
    $completed = [];
    if ($paperIds) {
        foreach (all('SELECT off_paper_id, step_key FROM exam_prep_progress WHERE school_id=? AND student_id=? AND off_paper_id IN (' . in_list($paperIds) . ')', array_merge([$sid, $st['id']], $paperIds)) as $row) $completed[(int)$row['off_paper_id']][$row['step_key']] = true;
    }
    if (!$sessions) {
        echo empty_state(t('No upcoming exam papers are registered for this child yet. The school timetable will appear here when it is entered.'), 'mortarboard');
    } else {
        $byExam = [];
        foreach ($sessions as $row) $byExam[$row['exam_id']]['details'] = $row;
        foreach ($sessions as $row) $byExam[$row['exam_id']]['papers'][] = $row;
        $boards = ['gce_ol' => 'GCE O Level', 'gce_al' => 'GCE A Level', 'bepc' => 'BEPC', 'probatoire' => 'Probatoire', 'bac' => 'Baccalauréat', 'cap' => 'CAP', 'fslc' => 'FSLC / CEP', 'mock' => 'Mock exam', 'other' => 'Other'];
        $stepLabels = ['review' => 'Review course notes', 'practice' => 'Complete a timed practice paper', 'correct' => 'Correct it and note difficult points'];
        foreach ($byExam as $exam) {
            $meta = $exam['details'];
            $totalSteps = count($exam['papers']) * count($stepLabels);
            $doneSteps = 0;
            foreach ($exam['papers'] as $paper) foreach (array_keys($stepLabels) as $key) if (!empty($completed[(int)$paper['paper_id']][$key])) $doneSteps++;
            $pct = $totalSteps ? (int)round(100 * $doneSteps / $totalSteps) : 0;
            echo '<section class="card shadow-sm mb-3"><div class="card-body"><div class="d-flex flex-wrap justify-content-between align-items-start gap-2"><div><h2 class="h5 mb-1">' . e($meta['exam_name']) . '</h2><div class="small text-muted">' . e(t($boards[$meta['board']] ?? $meta['board'])) . ' · ' . (int)$meta['session_year'] . '</div></div><div class="text-end small">' . e(t(':n of :total steps', ['n' => $doneSteps, 'total' => $totalSteps])) . '</div></div><div class="progress mt-2 mb-3" role="progressbar" aria-label="' . e(t('Preparation progress')) . '" aria-valuenow="' . $pct . '" aria-valuemin="0" aria-valuemax="100"><div class="progress-bar" style="width:' . $pct . '%">' . $pct . '%</div></div>';
            foreach ($exam['papers'] as $paper) {
                $subject = $paper['subject_name'] ?: $paper['paper'];
                echo '<div class="border rounded p-3 mb-2"><div class="d-flex flex-wrap justify-content-between gap-2 mb-2"><strong>' . e(t($subject)) . '</strong><span class="small text-muted">' . e(fdate($paper['date'])) . ' · ' . e(substr($paper['start_time'], 0, 5) . '–' . substr($paper['end_time'], 0, 5)) . '</span></div><div class="d-flex flex-column gap-2">';
                foreach ($stepLabels as $key => $label) {
                    $isDone = !empty($completed[(int)$paper['paper_id']][$key]);
                    echo '<form method="post" action="' . e(url('sms/parent', ['a' => 'prep_step', 'id' => $st['id']])) . '" class="d-flex justify-content-between align-items-center gap-2">' . csrf_field() . '<input type="hidden" name="paper" value="' . (int)$paper['paper_id'] . '"><input type="hidden" name="step" value="' . e($key) . '"><input type="hidden" name="done" value="' . ($isDone ? '0' : '1') . '"><span class="small' . ($isDone ? ' text-success' : '') . '">' . ($isDone ? '<i class="bi bi-check-circle-fill me-1"></i>' : '<i class="bi bi-circle me-1"></i>') . e(t($label)) . '</span><button class="btn btn-sm ' . ($isDone ? 'btn-outline-secondary' : 'btn-outline-primary') . '">' . e(t($isDone ? 'Undo' : 'Mark done')) . '</button></form>';
                }
                echo '</div></div>';
            }
            echo '</div></section>';
        }
    }
}

if ($a === 'fees' || $a === 'payments') {
    $invs = all("SELECT i.*, t.name tname FROM invoices i LEFT JOIN terms t ON t.id=i.term_id WHERE i.student_id=? AND i.status<>'void' ORDER BY i.issue_date DESC", [$st['id']]);
    $bal = student_balance((int)$st['id']);
    echo '<div class="row g-3 mb-3">' . stat_tile(t('Balance due'), money($bal), 'wallet2', $bal > 0 ? 'danger' : 'success') . stat_tile(t('Paid to date'), money((int)val("SELECT COALESCE(SUM(amount),0) FROM payments WHERE student_id=? AND status IN ('verified','reversed')", [$st['id']])), 'cash-coin', 'success') . '</div>';
    if ($a === 'fees') {
        foreach ($invs as $i) {
            $b = (int)$i['total'] - (int)$i['paid'];
            echo '<div class="card shadow-sm mb-2"><div class="card-body"><div class="d-flex flex-wrap justify-content-between gap-2"><div><strong>' . e($i['invoice_no']) . '</strong> · ' . e($i['tname']) . ' ' . badge($i['status']) . '<div class="small text-muted">' . e(t('Total')) . ' ' . money($i['total']) . ' · ' . e(t('Paid')) . ' ' . money($i['paid']) . ' · ' . e(t('Due')) . ' ' . e(fdate($i['due_date'])) . '</div></div><a class="btn btn-sm btn-light" href="' . e(url('sms/finance', ['a' => 'invoice', 'id' => $i['id']])) . '">' . e(t('Details')) . '</a></div>';
            if ($b > 0 && school_has('mobile_money')) echo '<form method="post" action="' . e(url('sms/parent', ['a' => 'pay'])) . '" class="row g-2 mt-2">' . csrf_field() . '<input type="hidden" name="invoice" value="' . (int)$i['id'] . '"><div class="col-md-4"><input class="form-control form-control-sm" name="phone" placeholder="' . e(t('MoMo / Orange Money number')) . '" required pattern="^(\+?237)?6\d{8}$" value="' . e(sms_user()['phone']) . '"></div><div class="col-md-3"><input class="form-control form-control-sm" type="number" name="amount" value="' . $b . '" max="' . $b . '" min="100"></div><div class="col-md-3"><button class="btn btn-sm btn-primary w-100"><i class="bi bi-phone"></i> ' . e(t('Pay with Mobile Money')) . '</button></div></form>';
            echo '</div></div>';
        }
        if (!$invs) echo empty_state(t('No invoices.'));
    } else {
        $pays = all("SELECT * FROM payments WHERE student_id=? AND status IN ('verified','pending','reversed') ORDER BY paid_at DESC", [$st['id']]);
        echo '<div class="card shadow-sm"><div class="list-group list-group-flush">';
        foreach ($pays as $p) echo '<div class="list-group-item d-flex justify-content-between"><span>' . e(fdate($p['paid_at'], true)) . ' · ' . e(t(ucwords(str_replace('_', ' ', $p['method'])))) . ' ' . badge($p['status']) . '</span><span>' . money($p['amount']) . ($p['status'] === 'verified' && $p['amount'] > 0 ? ' · <a href="' . e(url('sms/finance', ['a' => 'receipt', 'id' => $p['id']])) . '">' . e($p['receipt_no']) . '</a>' : '') . '</span></div>';
        if (!$pays) echo empty_state(t('No payments yet.'));
        echo '</div></div><a class="btn btn-sm btn-light mt-2" href="' . e(url('sms/finance', ['a' => 'statement', 'student' => $st['id']])) . '">' . e(t('Full statement')) . '</a>';
    }
}
sms_layout_end();
