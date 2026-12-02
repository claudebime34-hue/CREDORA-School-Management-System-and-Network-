<?php
/** Role-specific dashboards (SMS-FR-003, SMS-FR-110/111/113). */
require_sms();
$s = school();
$sid = sid();
$r = role();
$term = current_term();
$a = action();

function chart_json(string $type, array $labels, array $datasets, array $options = []): string
{
    return e(json_encode(['type' => $type, 'labels' => array_values($labels), 'datasets' => $datasets, 'options' => $options ?: new stdClass()], JSON_UNESCAPED_UNICODE));
}

function attendance_rate(int $sid, string $from, string $to, ?array $studentIds = null): ?float
{
    $sql = "SELECT SUM(ar.status IN ('present','late')) p, COUNT(*) n FROM attendance_records ar JOIN attendance_sessions s ON s.id=ar.session_id WHERE ar.school_id=? AND s.date BETWEEN ? AND ?";
    $args = [$sid, $from, $to];
    if ($studentIds !== null) { if (!$studentIds) return null; $sql .= ' AND ar.student_id IN (' . in_list($studentIds) . ')'; $args = array_merge($args, $studentIds); }
    $x = one($sql, $args);
    return $x && $x['n'] ? round($x['p'] * 100 / $x['n'], 1) : null;
}

if ($a === 'governance') {
    require_perm('governance.view');
    sms_layout_start(t('Governance'), t('Operational and governance summary for owners'));
    $since = date('Y-m-d', strtotime('-30 days'));
    $sensitive = all("SELECT action, COUNT(*) n FROM audit_logs WHERE school_id=? AND created_at>=? AND (action LIKE 'results.%' OR action LIKE 'finance.%' OR action LIKE 'users.%' OR action LIKE 'settings.%' OR action LIKE 'security.%' OR action LIKE 'sso.%') GROUP BY action ORDER BY n DESC", [$sid, $since]);
    $denied = (int) val("SELECT COUNT(*) FROM audit_logs WHERE school_id=? AND outcome='denied' AND created_at>=?", [$sid, $since]);
    $refunds = (int) val("SELECT COUNT(*) FROM refunds WHERE school_id=? AND status='requested'", [$sid]);
    $budgets = (int) val("SELECT COUNT(*) FROM budgets WHERE school_id=? AND status='draft'", [$sid]);
    $payroll = (int) val("SELECT COUNT(*) FROM payroll_runs WHERE school_id=? AND status='draft'", [$sid]);
    $pendingResults = (int) val("SELECT COUNT(*) FROM result_submissions WHERE school_id=? AND status='submitted'", [$sid]);
    echo '<div class="row g-3 mb-3">' . stat_tile(t('Access denials (30 d)'), $denied, 'shield-exclamation', 'danger') . stat_tile(t('Refunds awaiting approval'), $refunds, 'arrow-counterclockwise', 'warning') . stat_tile(t('Budgets awaiting approval'), $budgets, 'pie-chart', 'info') . stat_tile(t('Payroll runs to approve'), $payroll, 'people-fill', 'primary') . '</div>';
    echo '<div class="row g-3"><div class="col-lg-6"><div class="card shadow-sm"><div class="card-body"><h2 class="h6">' . e(t('Sensitive actions in the last 30 days')) . '</h2>';
    if (!$sensitive) echo empty_state(t('No sensitive actions recorded.'));
    else { echo '<table class="table table-sm"><tbody>'; foreach ($sensitive as $x) echo '<tr><td><code>' . e($x['action']) . '</code></td><td class="text-end">' . (int)$x['n'] . '</td></tr>'; echo '</tbody></table>'; }
    echo '<a href="' . e(url('sms/audit')) . '" class="btn btn-sm btn-outline-primary">' . e(t('Open audit log')) . '</a></div></div></div>';
    echo '<div class="col-lg-6"><div class="card shadow-sm"><div class="card-body"><h2 class="h6">' . e(t('Operational checklist')) . '</h2><ul class="list-group list-group-flush small">';
    $tv = one("SELECT * FROM timetable_versions WHERE school_id=? AND status='published' ORDER BY published_at DESC LIMIT 1", [$sid]);
    echo '<li class="list-group-item d-flex justify-content-between">' . e(t('Published timetable')) . '<span>' . ($tv ? badge('published') . ' ' . e(fdate($tv['published_at'])) : badge('missing')) . '</span></li>';
    echo '<li class="list-group-item d-flex justify-content-between">' . e(t('Result sheets awaiting approval')) . '<span>' . $pendingResults . '</span></li>';
    echo '<li class="list-group-item d-flex justify-content-between">' . e(t('Unverified parent links')) . '<span>' . (int)val('SELECT COUNT(*) FROM student_guardians WHERE school_id=? AND verified=0', [$sid]) . '</span></li>';
    echo '<li class="list-group-item d-flex justify-content-between">' . e(t('Pending admissions')) . '<span>' . (int)val("SELECT COUNT(*) FROM admissions WHERE school_id=? AND status IN ('pending','under_review')", [$sid]) . '</span></li>';
    echo '<li class="list-group-item d-flex justify-content-between">' . e(t('Active My School links')) . '<span>' . (int)val("SELECT COUNT(*) FROM sso_grants WHERE school_id=? AND status='active'", [$sid]) . '</span></li>';
    echo '<li class="list-group-item d-flex justify-content-between">' . e(t('Plan')) . '<span>' . e(plan($s['plan_code'])['name'] ?? $s['plan_code']) . '</span></li>';
    echo '<li class="list-group-item d-flex justify-content-between">' . e(t('AI credits remaining this year')) . '<span>' . ai_remaining('sms', uid(), $sid) . '</span></li>';
    echo '</ul></div></div></div></div>';
    // AI insight summary (AI-FR-025) — grounded in authorized figures only
    if (is_post() || get('insight')) {
        $sum = owner_figures($sid, $term);
        $res = ai_run('school_insights', 'school_insights', ['figures' => $sum['text'], 'summary' => $sum['text']]);
        echo '<div class="card shadow-sm mt-3"><div class="card-body"><h2 class="h6"><i class="bi bi-stars"></i> ' . e(t('Insight summary')) . '</h2>' . ai_note($res) . '<div style="white-space:pre-wrap">' . e($res['text']) . '</div></div></div>';
    } else {
        echo '<a class="btn btn-outline-primary mt-3" href="' . e(url('sms/dashboard', ['a' => 'governance', 'insight' => 1])) . '"><i class="bi bi-stars"></i> ' . e(t('Generate insight summary')) . '</a>';
    }
    sms_layout_end();
    exit;
}

function owner_figures(int $sid, ?array $term): array
{
    $students = (int) val("SELECT COUNT(*) FROM students WHERE school_id=? AND status='active'", [$sid]);
    $from = $term['start_date'] ?? date('Y-01-01');
    $to = $term['end_date'] ?? date('Y-12-31');
    $att = attendance_rate($sid, $from, $to);
    $billed = (int) val("SELECT COALESCE(SUM(total),0) FROM invoices WHERE school_id=? AND status<>'void'" . ($term ? ' AND term_id=' . (int)$term['id'] : ''), [$sid]);
    $collected = (int) val("SELECT COALESCE(SUM(amount),0) FROM payments WHERE school_id=? AND status IN ('verified','reversed') AND paid_at BETWEEN ? AND ?", [$sid, $from, $to . ' 23:59:59']);
    $expenses = (int) val('SELECT COALESCE(SUM(amount),0) FROM expenses WHERE school_id=? AND expense_date BETWEEN ? AND ?', [$sid, $from, $to]);
    $avg = val("SELECT AVG(rc.average) FROM report_cards rc WHERE rc.school_id=? AND rc.status='published'" . ($term ? ' AND rc.term_id=' . (int)$term['id'] : ''), [$sid]);
    $pass = val("SELECT AVG(rc.average >= s.pass_mark)*100 FROM report_cards rc JOIN schools s ON s.id=rc.school_id WHERE rc.school_id=? AND rc.status='published'" . ($term ? ' AND rc.term_id=' . (int)$term['id'] : ''), [$sid]);
    $text = "Active students: $students\nAttendance rate this term: " . ($att ?? 'n/a') . "%\nBilled this term: $billed XAF\nCollected this term: $collected XAF\nCollection rate: " . ($billed ? round($collected * 100 / $billed, 1) : 'n/a') . "%\nExpenses this term: $expenses XAF\nAverage published result: " . ($avg !== null ? round((float)$avg, 2) : 'n/a') . "\nPass rate: " . ($pass !== null ? round((float)$pass, 1) . '%' : 'n/a');
    return compact('students', 'att', 'billed', 'collected', 'expenses', 'avg', 'pass', 'text');
}

$title = ['admin' => t('Dashboard'), 'owner' => t('Executive Dashboard'), 'finance' => t('Finance Dashboard'), 'parent' => t('My Children'), 'teacher' => t('Dashboard')][$r] ?? t('Dashboard');
sms_layout_start($title, ($s['name'] ?? '') . ($term ? ' · ' . $term['name'] : ''));
if (in_array($r, TOTP_ROLES, true) && empty(sms_user()['totp_enabled']) && !demo_active() && empty($_SESSION['sms_via_sso'])) {
    echo '<div class="alert alert-light border d-flex flex-wrap align-items-center gap-2"><i class="bi bi-shield-lock-fill text-primary fs-4"></i><span class="flex-grow-1">' . e(t('Protect fees and student records: turn on two-step sign-in for your account.')) . '</span><a class="btn btn-sm btn-primary" href="' . e(url('sms/profile')) . '#tfa">' . e(t('Set up')) . '</a></div>';
}

if (!$term && in_array($r, ['admin', 'owner'], true)) {
    echo '<div class="alert alert-warning">' . e(t('No academic year or term is configured yet.')) . ' <a href="' . e(url('sms/academic', ['a' => 'years'])) . '">' . e(t('Set it up')) . '</a></div>';
}

if ($r === 'admin') {
    $active = (int) val("SELECT COUNT(*) FROM students WHERE school_id=? AND status='active'", [$sid]);
    $staff = (int) val('SELECT COUNT(*) FROM staff_profiles WHERE school_id=? AND employment_status<>"left"', [$sid]);
    $pendingAdm = (int) val("SELECT COUNT(*) FROM admissions WHERE school_id=? AND status IN ('pending','under_review')", [$sid]);
    $toApprove = (int) val("SELECT COUNT(*) FROM result_submissions WHERE school_id=? AND status='submitted'", [$sid]);
    $todayAtt = attendance_rate($sid, date('Y-m-d'), date('Y-m-d'));
    echo '<div class="row g-3 mb-3">' . stat_tile(t('Active students'), $active, 'people', 'primary') . stat_tile(t('Staff'), $staff, 'person-badge', 'success')
        . stat_tile(t('Attendance today'), $todayAtt === null ? '—' : $todayAtt . '%', 'check2-square', 'info') . stat_tile(t('Results to approve'), $toApprove, 'award', 'warning') . '</div>';
    $byClass = all("SELECT c.name, COUNT(s.id) n FROM classes c LEFT JOIN students s ON s.class_id=c.id AND s.status='active' WHERE c.school_id=? GROUP BY c.id ORDER BY c.name", [$sid]);
    $days = [];
    for ($i = 13; $i >= 0; $i--) { $d = date('Y-m-d', strtotime("-$i days")); $days[$d] = attendance_rate($sid, $d, $d); }
    echo '<div class="row g-3"><div class="col-lg-6"><div class="card shadow-sm"><div class="card-body"><h2 class="h6">' . e(t('Enrollment by class')) . '</h2><div style="height:260px"><canvas data-chart="' . chart_json('bar', array_column($byClass, 'name'), [['label' => t('Students'), 'data' => array_map('intval', array_column($byClass, 'n'))]]) . '"></canvas></div></div></div></div>';
    echo '<div class="col-lg-6"><div class="card shadow-sm"><div class="card-body"><h2 class="h6">' . e(t('Attendance — last 14 days')) . '</h2><div style="height:260px"><canvas data-chart="' . chart_json('line', array_map(fn($d) => date('d/m', strtotime($d)), array_keys($days)), [['label' => '%', 'data' => array_values($days), 'tension' => .3, 'spanGaps' => true]], ['scales' => ['y' => ['min' => 0, 'max' => 100]]]) . '"></canvas></div></div></div></div></div>';
    echo '<div class="row g-3 mt-1"><div class="col-lg-6"><div class="card shadow-sm"><div class="card-body"><h2 class="h6">' . e(t('Needs attention')) . '</h2><ul class="list-group list-group-flush">';
    echo '<li class="list-group-item d-flex justify-content-between"><a href="' . e(url('sms/admissions')) . '">' . e(t('Pending admissions')) . '</a><span class="badge text-bg-warning">' . $pendingAdm . '</span></li>';
    echo '<li class="list-group-item d-flex justify-content-between"><a href="' . e(url('sms/results')) . '">' . e(t('Result sheets to approve')) . '</a><span class="badge text-bg-warning">' . $toApprove . '</span></li>';
    echo '<li class="list-group-item d-flex justify-content-between"><a href="' . e(url('sms/attendance', ['a' => 'justifications'])) . '">' . e(t('Absence justifications')) . '</a><span class="badge text-bg-warning">' . (int)val("SELECT COUNT(*) FROM absence_justifications WHERE school_id=? AND status='pending'", [$sid]) . '</span></li>';
    echo '<li class="list-group-item d-flex justify-content-between"><a href="' . e(url('sms/students', ['a' => 'guardians'])) . '">' . e(t('Parent links to verify')) . '</a><span class="badge text-bg-warning">' . (int)val('SELECT COUNT(*) FROM student_guardians WHERE school_id=? AND verified=0', [$sid]) . '</span></li>';
    echo '<li class="list-group-item d-flex justify-content-between"><a href="' . e(url('sms/teacher', ['a' => 'leave'])) . '">' . e(t('Leave requests')) . '</a><span class="badge text-bg-warning">' . (int)val("SELECT COUNT(*) FROM leave_requests WHERE school_id=? AND status='pending'", [$sid]) . '</span></li>';
    echo '</ul></div></div></div>';
    $events = all('SELECT * FROM calendar_events WHERE school_id=? AND start_date >= CURDATE() ORDER BY start_date LIMIT 6', [$sid]);
    echo '<div class="col-lg-6"><div class="card shadow-sm"><div class="card-body"><h2 class="h6">' . e(t('Upcoming calendar')) . '</h2>';
    if (!$events) echo empty_state(t('No upcoming events.'), 'calendar');
    foreach ($events as $ev) echo '<div class="d-flex justify-content-between border-bottom py-2"><span>' . e($ev['title']) . ' ' . badge($ev['type']) . '</span><span class="small text-muted">' . e(fdate($ev['start_date'])) . '</span></div>';
    echo '</div></div></div></div>';
}

if ($r === 'owner') {
    $f = owner_figures($sid, $term);
    $prevTerm = $term ? one('SELECT * FROM terms WHERE school_id=? AND start_date < ? ORDER BY start_date DESC LIMIT 1', [$sid, $term['start_date']]) : null;
    $pf = $prevTerm ? owner_figures($sid, $prevTerm) : null;
    $delta = fn($a, $b) => $pf && $b ? (($a - $b) >= 0 ? '▲ ' : '▼ ') . round(abs($a - $b) * 100 / max(1, $b), 1) . '% ' . t('vs previous term') : '';
    echo '<div class="row g-3 mb-3">' . stat_tile(t('Enrollment'), $f['students'], 'people', 'primary')
        . stat_tile(t('Attendance rate'), $f['att'] === null ? '—' : $f['att'] . '%', 'check2-square', 'info', $pf && $pf['att'] !== null && $f['att'] !== null ? $delta($f['att'], $pf['att']) : '')
        . stat_tile(t('Collected this term'), money($f['collected']), 'cash-coin', 'success', $delta($f['collected'], $pf['collected'] ?? 0))
        . stat_tile(t('Collection rate'), $f['billed'] ? round($f['collected'] * 100 / $f['billed'], 1) . '%' : '—', 'percent', 'warning') . '</div>';
    echo '<div class="row g-3 mb-3">' . stat_tile(t('Average result'), $f['avg'] !== null ? round((float)$f['avg'], 2) . ' / ' . (float)$s['mark_max'] : '—', 'award', 'primary')
        . stat_tile(t('Pass rate'), $f['pass'] !== null ? round((float)$f['pass'], 1) . '%' : '—', 'graph-up-arrow', 'success')
        . stat_tile(t('Expenses this term'), money($f['expenses']), 'wallet2', 'danger')
        . stat_tile(t('Teaching staff'), (int)val("SELECT COUNT(*) FROM user_roles r JOIN users u ON u.id=r.user_id WHERE u.school_id=? AND r.role='teacher' AND u.status='active'", [$sid]), 'person-badge', 'info') . '</div>';
    $months = [];
    for ($i = 5; $i >= 0; $i--) {
        $m = date('Y-m', strtotime("first day of -$i month"));
        $months[$m] = [
            (int)val("SELECT COALESCE(SUM(amount),0) FROM payments WHERE school_id=? AND status IN ('verified','reversed') AND DATE_FORMAT(paid_at,'%Y-%m')=?", [$sid, $m]),
            (int)val("SELECT COALESCE(SUM(amount),0) FROM expenses WHERE school_id=? AND DATE_FORMAT(expense_date,'%Y-%m')=?", [$sid, $m]),
        ];
    }
    $perf = all("SELECT c.name, ROUND(AVG(rc.average),2) avg FROM report_cards rc JOIN classes c ON c.id=rc.class_id WHERE rc.school_id=? AND rc.status='published'" . ($term ? ' AND rc.term_id=' . (int)$term['id'] : '') . ' GROUP BY c.id ORDER BY c.name', [$sid]);
    echo '<div class="row g-3"><div class="col-lg-7"><div class="card shadow-sm"><div class="card-body"><h2 class="h6">' . e(t('Revenue vs expenses — 6 months')) . '</h2><div style="height:280px"><canvas data-chart="' . chart_json('bar', array_keys($months), [['label' => t('Collected'), 'data' => array_column($months, 0)], ['label' => t('Expenses'), 'data' => array_column($months, 1)]]) . '"></canvas></div></div></div></div>';
    echo '<div class="col-lg-5"><div class="card shadow-sm"><div class="card-body"><h2 class="h6">' . e(t('Average by class (published)')) . '</h2>' . ($perf ? '<div style="height:280px"><canvas data-chart="' . chart_json('bar', array_column($perf, 'name'), [['label' => t('Average'), 'data' => array_map('floatval', array_column($perf, 'avg'))]], ['indexAxis' => 'y']) . '"></canvas></div>' : empty_state(t('No published results yet.'), 'award')) . '</div></div></div></div>';
    echo '<div class="alert alert-light border mt-3 small"><i class="bi bi-info-circle"></i> ' . e(t('Owner access is oversight: figures here are read-only. Financial editing requires an explicit permission grant.')) . '</div>';
}

if ($r === 'finance') {
    $billed = (int) val("SELECT COALESCE(SUM(total),0) FROM invoices WHERE school_id=? AND status<>'void'", [$sid]);
    $paid = (int) val("SELECT COALESCE(SUM(amount),0) FROM payments WHERE school_id=? AND status IN ('verified','reversed')", [$sid]);
    $today = (int) val("SELECT COALESCE(SUM(amount),0) FROM payments WHERE school_id=? AND status='verified' AND DATE(paid_at)=CURDATE()", [$sid]);
    $pending = (int) val("SELECT COUNT(*) FROM payments WHERE school_id=? AND status='pending'", [$sid]);
    echo '<div class="row g-3 mb-3">' . stat_tile(t('Total billed'), money($billed), 'receipt', 'primary') . stat_tile(t('Collected'), money($paid), 'cash-coin', 'success') . stat_tile(t('Outstanding'), money($billed - $paid), 'exclamation-triangle', 'danger') . stat_tile(t('Collected today'), money($today), 'calendar-check', 'info', $pending ? $pending . ' ' . t('pending online') : '') . '</div>';
    $byMethod = all("SELECT method, SUM(amount) s FROM payments WHERE school_id=? AND status='verified' GROUP BY method", [$sid]);
    $arrears = all("SELECT st.id, st.first_name, st.last_name, c.name cls, SUM(i.total - i.paid) bal FROM invoices i JOIN students st ON st.id=i.student_id LEFT JOIN classes c ON c.id=st.class_id WHERE i.school_id=? AND i.status IN ('unpaid','partial') AND i.due_date < CURDATE() GROUP BY st.id ORDER BY bal DESC LIMIT 8", [$sid]);
    echo '<div class="row g-3"><div class="col-lg-5"><div class="card shadow-sm"><div class="card-body"><h2 class="h6">' . e(t('Collections by method')) . '</h2><div style="height:250px"><canvas data-chart="' . chart_json('doughnut', array_map(fn($m) => t(ucwords(str_replace('_', ' ', $m))), array_column($byMethod, 'method')), [['data' => array_map('intval', array_column($byMethod, 's'))]]) . '"></canvas></div></div></div></div>';
    echo '<div class="col-lg-7"><div class="card shadow-sm"><div class="card-body"><h2 class="h6">' . e(t('Largest overdue balances')) . '</h2>';
    if (!$arrears) echo empty_state(t('No overdue balances.'), 'emoji-smile');
    else { echo '<table class="table table-sm"><tbody>'; foreach ($arrears as $x) echo '<tr><td><a href="' . e(url('sms/finance', ['a' => 'statement', 'student' => $x['id']])) . '">' . e($x['last_name'] . ' ' . $x['first_name']) . '</a></td><td>' . e($x['cls']) . '</td><td class="text-end text-danger">' . money($x['bal']) . '</td></tr>'; echo '</tbody></table>'; }
    echo '<a class="btn btn-sm btn-primary" href="' . e(url('sms/finance', ['a' => 'payments', 'do' => 'new'])) . '"><i class="bi bi-plus"></i> ' . e(t('Record payment')) . '</a> <a class="btn btn-sm btn-outline-primary" href="' . e(url('sms/finance', ['a' => 'reminders'])) . '">' . e(t('Send balance reminders')) . '</a></div></div></div></div>';
}

if ($r === 'teacher') {
    $assign = teacher_assignments();
    $tv = one("SELECT id FROM timetable_versions WHERE school_id=? AND status='published' ORDER BY published_at DESC LIMIT 1", [$sid]);
    $dow = (int)date('N');
    $today = $tv ? all('SELECT e.*, p.name pname, p.start_time, p.end_time, c.name cname, sb.name sname, rm.name room FROM timetable_entries e JOIN periods p ON p.id=e.period_id JOIN classes c ON c.id=e.class_id JOIN subjects sb ON sb.id=e.subject_id LEFT JOIN rooms rm ON rm.id=e.room_id WHERE e.version_id=? AND e.teacher_id=? AND e.day=? ORDER BY p.sort', [$tv['id'], uid(), $dow]) : [];
    $toMark = (int) val("SELECT COUNT(*) FROM submissions sb JOIN assignments a ON a.id=sb.assignment_id WHERE a.teacher_id=? AND sb.status IN ('submitted','late')", [uid()]);
    $draftMarks = (int) val("SELECT COUNT(*) FROM result_submissions rs WHERE rs.school_id=? AND rs.status IN ('draft','returned') AND EXISTS (SELECT 1 FROM teacher_assignments ta WHERE ta.teacher_id=? AND ta.class_id=rs.class_id AND ta.subject_id=rs.subject_id AND (ta.end_date IS NULL OR ta.end_date>=CURDATE()))", [$sid, uid()]);
    echo '<div class="row g-3 mb-3">' . stat_tile(t('Classes / subjects'), count($assign), 'easel', 'primary') . stat_tile(t('Lessons today'), count($today), 'calendar3-week', 'info') . stat_tile(t('Submissions to grade'), $toMark, 'clipboard-check', 'warning') . stat_tile(t('Mark sheets in progress'), $draftMarks, 'pencil-square', 'success') . '</div>';
    echo '<div class="row g-3"><div class="col-lg-6"><div class="card shadow-sm"><div class="card-body"><h2 class="h6">' . e(t('Today')) . ' — ' . e(day_name($dow)) . '</h2>';
    if (!$today) echo empty_state($tv ? t('No lessons today.') : t('No timetable has been published yet.'), 'calendar');
    foreach ($today as $l) echo '<div class="d-flex justify-content-between align-items-center border-bottom py-2"><div><strong>' . e(substr($l['start_time'], 0, 5)) . '</strong> · ' . e($l['cname']) . ' · ' . e($l['sname']) . ($l['room'] ? ' · <span class="text-muted">' . e($l['room']) . '</span>' : '') . '</div><a class="btn btn-sm btn-outline-primary" href="' . e(url('sms/attendance', ['a' => 'take', 'class' => $l['class_id'], 'period' => $l['period_id'], 'subject' => $l['subject_id']])) . '">' . e(t('Take attendance')) . '</a></div>';
    echo '</div></div></div><div class="col-lg-6"><div class="card shadow-sm"><div class="card-body"><h2 class="h6">' . e(t('My classes')) . '</h2>';
    if (!$assign) echo empty_state(t('You have no class assignments yet.'), 'easel');
    foreach ($assign as $x) echo '<div class="d-flex justify-content-between border-bottom py-2"><a href="' . e(url('sms/teacher', ['a' => 'class', 'class' => $x['class_id']])) . '">' . e($x['class_name']) . '</a><span class="chip">' . e($x['subject_name']) . '</span></div>';
    echo '</div></div></div></div>';
    // Offline: keep today's attendance registers and this term's mark sheets on the device
    if ($assign) {
        $urls = [url('sms/dashboard'), url('sms/attendance'), url('sms/marks'), url('sms/timetable', ['a' => 'mine'])];
        foreach (array_unique(array_column($assign, 'class_id')) as $c) $urls[] = url('sms/attendance', ['a' => 'take', 'class' => $c]);
        foreach ($today as $l) $urls[] = url('sms/attendance', ['a' => 'take', 'class' => $l['class_id'], 'period' => $l['period_id'], 'subject' => $l['subject_id']]);
        foreach (all('SELECT id FROM exams WHERE school_id=? AND term_id=?', [$sid, $term['id'] ?? 0]) as $ex) foreach ($assign as $x) $urls[] = url('sms/marks', ['a' => 'enter', 'exam' => $ex['id'], 'class' => $x['class_id'], 'subject' => $x['subject_id']]);
        $urls = array_slice(array_values(array_unique($urls)), 0, 60);
        echo '<div class="card shadow-sm mt-3"><div class="card-body d-flex flex-wrap align-items-center gap-3"><i class="bi bi-wifi-off fs-3 text-primary"></i><div class="flex-grow-1"><h2 class="h6 mb-1">' . e(t('Work without a connection')) . '</h2><div class="small text-muted">' . e(t('Save your registers and mark sheets on this phone. Attendance and marks entered offline are sent automatically when the connection returns.')) . '</div></div>'
            . '<button type="button" class="btn btn-outline-primary" data-prefetch-offline="' . e(json_encode($urls)) . '" data-done="' . e(t('Ready offline')) . '"><i class="bi bi-cloud-download"></i> ' . e(t('Prepare for offline')) . '</button></div></div>';
    }
}

if ($r === 'parent') {
    $kids = parent_child_ids();
    $pending = (int) val('SELECT COUNT(*) FROM student_guardians WHERE user_id=? AND verified=0', [uid()]);
    if ($pending) echo '<div class="alert alert-info">' . e(t(':n child link(s) are waiting for school verification.', ['n' => $pending])) . '</div>';
    if (!$kids) echo empty_state(t('No verified children are linked to your account yet. Please contact the school.'), 'people');
    echo '<div class="row g-3">';
    foreach ($kids as $kid) {
        $st = one('SELECT s.*, c.name cname FROM students s LEFT JOIN classes c ON c.id=s.class_id WHERE s.id=?', [$kid]);
        $att = attendance_rate($sid, $term['start_date'] ?? date('Y-01-01'), date('Y-m-d'), [$kid]);
        $bal = student_balance($kid);
        $rc = one("SELECT average, rank_pos, class_size FROM report_cards WHERE student_id=? AND status='published' ORDER BY generated_at DESC LIMIT 1", [$kid]);
        echo '<div class="col-md-6"><div class="card shadow-sm h-100"><div class="card-body"><div class="d-flex gap-3 align-items-center mb-3">' . avatar($st['photo'], $st['first_name'] . ' ' . $st['last_name'], 52) . '<div><h2 class="h5 mb-0">' . e($st['first_name'] . ' ' . $st['last_name']) . '</h2><div class="small text-muted">' . e($st['cname']) . ' · ' . e($st['admission_no']) . '</div></div></div>';
        echo '<div class="row text-center g-2 mb-3"><div class="col-4"><div class="fw-semibold">' . ($att === null ? '—' : $att . '%') . '</div><div class="x-small text-muted">' . e(t('Attendance')) . '</div></div><div class="col-4"><div class="fw-semibold">' . ($rc ? e($rc['average']) : '—') . '</div><div class="x-small text-muted">' . e(t('Last average')) . '</div></div><div class="col-4"><div class="fw-semibold ' . ($bal > 0 ? 'text-danger' : 'text-success') . '">' . money($bal) . '</div><div class="x-small text-muted">' . e(t('Balance')) . '</div></div></div>';
        echo '<div class="d-flex flex-wrap gap-2"><a class="btn btn-sm btn-outline-primary" href="' . e(url('sms/parent', ['a' => 'child', 'id' => $kid])) . '">' . e(t('Open profile')) . '</a><a class="btn btn-sm btn-outline-primary" href="' . e(url('sms/parent', ['a' => 'results', 'id' => $kid])) . '">' . e(t('Results')) . '</a><a class="btn btn-sm btn-outline-primary" href="' . e(url('sms/parent', ['a' => 'transport', 'id' => $kid])) . '"><i class="bi bi-bus-front me-1"></i>' . e(t('Transport')) . '</a><a class="btn btn-sm btn-outline-primary" href="' . e(url('sms/parent', ['a' => 'canteen', 'id' => $kid])) . '"><i class="bi bi-cup-hot me-1"></i>' . e(t('Canteen')) . '</a><a class="btn btn-sm btn-outline-primary" href="' . e(url('sms/exam_prep', ['student' => $kid])) . '">' . e(t('Prepare for exams')) . '</a>' . ($bal > 0 ? '<a class="btn btn-sm btn-primary" href="' . e(url('sms/parent', ['a' => 'fees', 'id' => $kid])) . '">' . e(t('Pay fees')) . '</a>' : '') . '</div></div></div></div>';
    }
    echo '</div>';
    $smsCommandsOn = config('sms.driver', 'log') === 'httpsms' && !empty($s['alert_sms'])
        && trim((string)config('sms.httpsms.api_key', '')) !== ''
        && trim((string)config('sms.httpsms.from', '')) !== ''
        && strlen(trim((string)config('sms.httpsms.webhook_secret', ''))) >= 32;
    $parentPhone = trim((string)(sms_user()['phone'] ?? ''));
    echo '<div class="card shadow-sm mt-3"><div class="card-body"><h2 class="h6"><i class="bi bi-chat-dots text-primary"></i> ' . e(t('SMS commands for parents')) . '</h2>';
    if (!$smsCommandsOn) {
        echo '<div class="alert alert-info small mb-0">' . e(t('SMS commands are not active yet. Your school can enable them with its SMS provider.')) . '</div>';
    } else {
        echo '<p class="small text-muted">' . e(t('Request school information by text message from the mobile number saved in your account.')) . '</p>';
        echo '<div class="row g-2">';
        $commandRows = lang() === 'fr' ? [
            ['FRAIS', 'Outstanding fee balance'], ['PAIEMENT', 'Latest payment status and receipt'],
            ['ABSENCE', 'Absences and late arrivals (last 30 days)'], ['NOTES', 'Latest published report card'],
        ] : [
            ['FEES', 'Outstanding fee balance'], ['PAYMENT', 'Latest payment status and receipt'],
            ['ATTENDANCE', 'Absences and late arrivals (last 30 days)'], ['GRADES', 'Latest published report card'],
        ];
        foreach ($commandRows as [$command, $description]) {
            echo '<div class="col-sm-6"><div class="border rounded p-2 h-100"><code>' . e($command) . '</code><div class="small mt-1">' . e(t($description)) . '</div></div></div>';
        }
        $helpCommand = lang() === 'fr' ? 'AIDE' : 'HELP';
        $stopCommand = lang() === 'fr' ? 'ARRET' : 'STOP';
        $startCommand = lang() === 'fr' ? 'REPRENDRE' : 'START';
        $feesCommand = lang() === 'fr' ? 'FRAIS' : 'FEES';
        echo '</div><div class="small mt-2"><code>' . e($helpCommand) . '</code> · <code>' . e($stopCommand) . '</code> ' . e(t('Pause automatic SMS alerts')) . ' · <code>' . e($startCommand) . '</code> ' . e(t('Resume SMS alerts')) . '</div>';
        echo '<div class="small text-muted mt-2">' . e(t('If your number is linked to multiple schools, prefix the command with your school code:')) . ' <code>' . e((string)$s['code'] . ' ' . $feesCommand) . '</code></div>';
        if ($parentPhone === '') echo '<div class="alert alert-warning small mt-3 mb-0">' . e(t('Add a phone number in My account to receive parent SMS replies.')) . ' <a href="' . e(url('sms/profile')) . '">' . e(t('My account')) . '</a></div>';
        elseif (!$kids) echo '<div class="alert alert-warning small mt-3 mb-0">' . e(t('SMS replies require a child link confirmed by the school.')) . '</div>';
        else echo '<div class="small text-muted mt-2">' . e(t('The school must confirm your child link before private information can be sent.')) . '</div>';
    }
    echo '</div></div>';
    $ann = all("SELECT * FROM announcements WHERE school_id=? AND (audience IN ('all','parents') OR (audience='class' AND class_id IN (SELECT class_id FROM students WHERE id IN (" . in_list($kids) . ")))) ORDER BY created_at DESC LIMIT 5", array_merge([$sid], $kids ?: [0]));
    echo '<div class="card shadow-sm mt-3"><div class="card-body"><h2 class="h6">' . e(t('Latest notices')) . '</h2>';
    if (!$ann) echo empty_state(t('No notices yet.'), 'megaphone');
    foreach ($ann as $n) echo '<div class="border-bottom py-2"><strong>' . e($n['title']) . '</strong> <span class="small text-muted">· ' . e(ago($n['created_at'])) . '</span><div class="small">' . nl2br(e(mb_strimwidth($n['body'], 0, 220, '…'))) . '</div></div>';
    echo '</div></div>';
}
sms_layout_end();
