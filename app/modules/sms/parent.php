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
$titles = ['index' => 'My Children', 'child' => 'Profile', 'attendance' => 'Attendance', 'timetable' => 'Timetable', 'results' => 'Results', 'assignments' => 'Assignments', 'fees' => 'Fees', 'payments' => 'Payments'];
if (!isset($titles[$a])) abort(404);
if ($a === 'index') redirect(url('sms/dashboard'));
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
        $days = tt_class_days((int)$st['class_id']);   // Monday–Saturday for classes with Saturday lessons
        $periods = all('SELECT * FROM periods WHERE school_id=? ORDER BY sort', [$sid]);
        $map = [];
        // several lessons can share a slot in a class split into streams (arts beside science): keep them all
        foreach (all('SELECT e.*, s.name sname, s.stream, c.split_streams, u.name tname, r.name rname FROM timetable_entries e JOIN subjects s ON s.id=e.subject_id JOIN classes c ON c.id=e.class_id LEFT JOIN users u ON u.id=e.teacher_id LEFT JOIN rooms r ON r.id=e.room_id WHERE e.version_id=? AND e.class_id=?', [$v['id'], $st['class_id']]) as $en) $map[$en['day']][$en['period_id']][] = $en;
        echo '<div class="card shadow-sm"><div class="card-body table-responsive"><table class="table table-bordered tt-grid"><thead><tr><th></th>';
        foreach ($days as $d) echo '<th>' . e(day_name($d)) . '</th>';
        echo '</tr></thead><tbody>';
        foreach ($periods as $p) {
            if ($p['is_break']) { echo '<tr class="tt-break"><td colspan="' . (count($days) + 1) . '">' . e($p['name']) . '</td></tr>'; continue; }
            echo '<tr><th class="small">' . e(substr($p['start_time'], 0, 5)) . '</th>';
            foreach ($days as $d) {
                echo '<td>';
                foreach ($map[$d][$p['id']] ?? [] as $en) echo '<div class="tt-cell"><strong>' . e($en['sname']) . '</strong>' . ((int)$en['split_streams'] === 1 && $en['stream'] !== 'general' ? ' <span class="tt-stream">' . e(tt_stream_name($en['stream'])) . '</span>' : '') . '<br>' . e($en['tname']) . '</div>';
                echo '</td>';
            }
            echo '</tr>';
        }
        echo '</tbody></table></div></div>';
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

if ($a === 'fees' || $a === 'payments') {
    $invs = all("SELECT i.*, t.name tname FROM invoices i LEFT JOIN terms t ON t.id=i.term_id WHERE i.student_id=? AND i.status<>'void' ORDER BY i.issue_date DESC", [$st['id']]);
    $bal = student_balance((int)$st['id']);
    echo '<div class="row g-3 mb-3">' . stat_tile(t('Balance due'), money($bal), 'wallet2', $bal > 0 ? 'danger' : 'success') . stat_tile(t('Paid to date'), money((int)val("SELECT COALESCE(SUM(amount),0) FROM payments WHERE student_id=? AND status IN ('verified','reversed')", [$st['id']])), 'cash-coin', 'success') . '</div>';
    if ($a === 'fees') {
        // Payment plan (moratorium): current plan, or a way to ask for one
        $plan = feeplan_open((int)$st['id']) ?: one("SELECT * FROM fee_plans WHERE student_id=? AND status IN ('completed','defaulted','declined') AND COALESCE(decided_at, created_at) > NOW() - INTERVAL 30 DAY ORDER BY id DESC LIMIT 1", [$st['id']]);
        $nextDue = null;
        if ($plan) {
            $g = feeplan_progress($plan);
            $nextDue = $plan['status'] === 'active' ? $g['next'] : null;
            echo '<div class="card shadow-sm mb-3 border-' . ($plan['status'] === 'active' ? ($g['late'] ? 'danger' : 'success') : 'secondary') . '"><div class="card-body"><div class="d-flex flex-wrap justify-content-between gap-2 mb-2"><h2 class="h6 mb-0"><i class="bi bi-calendar2-range"></i> ' . e(t('Payment plan')) . ' ' . e($plan['plan_no']) . '</h2>' . badge($plan['status']) . '</div>';
            if ($plan['status'] === 'requested') echo '<div class="small">' . e(t('Your request was sent on :d. The bursary will reply soon; you will get a notification.', ['d' => fdate($plan['created_at'])])) . '</div>';
            elseif ($plan['status'] === 'declined') echo '<div class="small">' . e(t('Your request was not approved:')) . ' ' . e($plan['decision_note']) . '</div>';
            else {
                echo '<div class="progress mb-2" style="height:8px"><div class="progress-bar bg-success" style="width:' . $g['pct'] . '%"></div></div><div class="small mb-2">' . e(t(':p of :t paid', ['p' => money($g['paid']), 't' => money($plan['total'])])) . ($nextDue ? ' · <b>' . e(t('Next: :a by :d', ['a' => money($nextDue['remaining']), 'd' => fdate($nextDue['due_date'])])) . '</b>' : '') . '</div>';
                if ($plan['status'] === 'defaulted') echo '<div class="alert alert-danger small py-2">' . e(t('This payment plan has ended because an instalment was not paid in time. The remaining balance is now due; please contact the bursary.')) . '</div>';
                elseif ($g['late']) echo '<div class="alert alert-danger small py-2">' . e(t('An instalment is late. Please pay it quickly: after :n days the moratorium ends.', ['n' => FEEPLAN_GRACE_DAYS])) . '</div>';
                echo '<div class="d-flex flex-wrap gap-2 small mb-2">';
                foreach ($g['rows'] as $r) echo '<span class="chip">' . (int)$r['seq'] . '. ' . e(fdate($r['due_date'])) . ' · ' . money($r['amount']) . ' ' . ($r['state'] === 'paid' ? '<i class="bi bi-check-circle-fill text-success"></i>' : ($r['state'] === 'late' ? '<i class="bi bi-exclamation-circle-fill text-danger"></i>' : '')) . '</span>';
                echo '</div><a class="btn btn-sm btn-outline-primary" target="_blank" href="' . e(url('sms/plans', ['a' => 'doc', 'id' => $plan['id']])) . '"><i class="bi bi-file-earmark-text"></i> ' . e(t('Moratorium (PDF)')) . '</a>';
            }
            echo '</div></div>';
        }
        if ($bal > 0 && (!$plan || !in_array($plan['status'], ['requested', 'active'], true))) {
            $maxN = (int) val('SELECT MAX(installments) FROM fee_structures WHERE school_id=? AND (class_id=? OR class_id IS NULL)', [$sid, $st['class_id']]);
            $maxN = $maxN >= 2 ? min(6, $maxN) : 4;
            echo '<details class="card shadow-sm mb-3"><summary class="card-body py-3"><b><i class="bi bi-calendar2-range"></i> ' . e(t('Can’t pay everything at once? Ask for a payment plan')) . '</b><div class="small text-muted">' . e(t('Spread the balance over several instalments. Once the bursary approves, you receive a moratorium to sign.')) . '</div></summary>'
                . '<form method="post" action="' . e(url('sms/plans', ['a' => 'request'])) . '" class="card-body pt-0 row g-2">' . csrf_field() . '<input type="hidden" name="student" value="' . (int)$st['id'] . '">'
                . '<div class="col-6 col-md-3"><label class="form-label small">' . e(t('Instalments')) . '</label><select class="form-select form-select-sm" name="n">' . implode('', array_map(fn($n) => '<option' . ($n === min(3, $maxN) ? ' selected' : '') . '>' . $n . '</option>', range(2, $maxN))) . '</select></div>'
                . '<div class="col-6 col-md-3"><label class="form-label small">' . e(t('Every')) . '</label><select class="form-select form-select-sm" name="every"><option value="month">' . e(t('month')) . '</option><option value="fortnight">' . e(t('2 weeks')) . '</option></select></div>'
                . '<div class="col-md-3"><label class="form-label small">' . e(t('First payment')) . '</label><input class="form-control form-control-sm" type="date" name="first" min="' . date('Y-m-d') . '" value="' . date('Y-m-d', strtotime('+7 days')) . '" required></div>'
                . '<div class="col-12"><label class="form-label small">' . e(t('Why do you need a plan?')) . '</label><textarea class="form-control form-control-sm" name="reason" rows="2" required minlength="5" maxlength="1000"></textarea></div>'
                . '<div class="col-12"><button class="btn btn-sm btn-primary">' . e(t('Send the request')) . '</button></div></form></details>';
        }
        foreach ($invs as $i) {
            $b = (int)$i['total'] - (int)$i['paid'];
            echo '<div class="card shadow-sm mb-2"><div class="card-body"><div class="d-flex flex-wrap justify-content-between gap-2"><div><strong>' . e($i['invoice_no']) . '</strong> · ' . e($i['tname']) . ' ' . badge($i['status']) . '<div class="small text-muted">' . e(t('Total')) . ' ' . money($i['total']) . ' · ' . e(t('Paid')) . ' ' . money($i['paid']) . ' · ' . e(t('Due')) . ' ' . e(fdate($i['due_date'])) . '</div></div><a class="btn btn-sm btn-light" href="' . e(url('sms/finance', ['a' => 'invoice', 'id' => $i['id']])) . '">' . e(t('Details')) . '</a></div>';
            if ($b > 0 && school_has('mobile_money')) echo '<form method="post" action="' . e(url('sms/parent', ['a' => 'pay'])) . '" class="row g-2 mt-2">' . csrf_field() . '<input type="hidden" name="invoice" value="' . (int)$i['id'] . '"><div class="col-md-4"><input class="form-control form-control-sm" name="phone" placeholder="' . e(t('MoMo / Orange Money number')) . '" required pattern="^(\+?237)?6\d{8}$" value="' . e(sms_user()['phone']) . '"></div><div class="col-md-3"><input class="form-control form-control-sm" type="number" name="amount" value="' . ($nextDue ? min($b, (int)$nextDue['remaining']) : $b) . '" max="' . $b . '" min="100"></div><div class="col-md-3"><button class="btn btn-sm btn-primary w-100"><i class="bi bi-phone"></i> ' . e(t('Pay with Mobile Money')) . '</button></div></form>';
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
