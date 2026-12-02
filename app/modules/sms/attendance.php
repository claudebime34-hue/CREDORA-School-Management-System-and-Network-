<?php
/** Attendance: taking, editing with reasons, notifications, justifications, reports (SMS-FR-040..045). */
require_sms();
$a = action();
$sid = sid();

function guard_class_attendance(int $classId): array
{
    $c = tfind('classes', $classId);
    if (can('attendance.manage')) return $c;
    if (role() === 'teacher' && teacher_has($classId)) return $c;
    audit('security.attendance_denied', 'class', $classId, 'denied', ['role' => role()]);
    abort(403, t('You can only take attendance for your assigned classes.'));
}

if (is_post() && $a === 'save') {
    csrf_check();
    if (!can('attendance.take')) abort(403);
    $cls = guard_class_attendance(int_in('class'));
    $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)post('date')) ? post('date') : date('Y-m-d');
    if ($date > date('Y-m-d')) {
        $message = t('You cannot record attendance for a future date.');
        offline_sync_reply(false, $message, 422);
        flash('error', $message);
        back();
    }
    $period = int_in('period');
    if ($period) tfind('periods', $period);
    $subject = int_in('subject') ?: null;
    $reason = trim((string)post('reason'));
    $statuses = (array)($_POST['st'] ?? []);
    $notes = (array)($_POST['note'] ?? []);
    $students = array_map('intval', array_column(all("SELECT id FROM students WHERE school_id=? AND class_id=? AND status='active'", [$sid, $cls['id']]), 'id'));
    $changed = [];
    $notifyList = [];
    try {
        tx(function () use ($sid, $cls, $date, $period, $subject, $statuses, $notes, $students, $reason, &$changed, &$notifyList) {
            $sess = one('SELECT * FROM attendance_sessions WHERE school_id=? AND class_id=? AND date=? AND period_id=?', [$sid, $cls['id'], $date, $period]);
            $sessId = $sess ? (int)$sess['id'] : insert('attendance_sessions', ['school_id' => $sid, 'class_id' => $cls['id'], 'date' => $date, 'period_id' => $period, 'subject_id' => $subject, 'taken_by' => uid()]);
            foreach ($students as $stId) {
                $st = $statuses[$stId] ?? 'present';
                if (!in_array($st, ['present', 'absent', 'late', 'excused'], true)) $st = 'present';
                $note = mb_substr((string)($notes[$stId] ?? ''), 0, 255);
                $old = one('SELECT * FROM attendance_records WHERE session_id=? AND student_id=?', [$sessId, $stId]);
                if ($old) {
                    if ($old['status'] !== $st || (string)$old['note'] !== $note) {
                        $changed[] = ['student' => $stId, 'from' => $old['status'], 'to' => $st];
                        update('attendance_records', ['status' => $st, 'note' => $note, 'updated_by' => uid()], 'id=?', [$old['id']]);
                        if (in_array($st, ['absent', 'late'], true) && $old['status'] !== $st) $notifyList[] = [$stId, $st];
                    }
                } else {
                    insert('attendance_records', ['school_id' => $sid, 'session_id' => $sessId, 'student_id' => $stId, 'status' => $st, 'note' => $note, 'updated_by' => uid()]);
                    if (in_array($st, ['absent', 'late'], true)) $notifyList[] = [$stId, $st];
                }
            }
            if ($changed && $reason === '') throw new DomainException(t('You changed existing attendance. Please give a reason for the change.'));
        });
    } catch (DomainException $e) {
        offline_sync_reply(false, $e->getMessage(), 422);
        flash('error', $e->getMessage());
        redirect(url('sms/attendance', ['a' => 'take', 'class' => $cls['id'], 'date' => $date, 'period' => $period, 'subject' => $subject]));
    }
    audit($changed ? 'attendance.edit' : 'attendance.take', 'class', $cls['id'], 'success', ['date' => $date, 'period' => $period, 'changes' => $changed, 'reason' => $reason ?: null]);
    foreach ($notifyList as [$stId, $st]) {
        $name = (string) val('SELECT CONCAT(first_name, " ", last_name) FROM students WHERE id=?', [$stId]);
        notify_guardians($stId, $st === 'absent' ? t('Absence recorded') : t('Late arrival recorded'), t(':n was marked :s on :d.', ['n' => $name, 's' => t($st), 'd' => fdate($date)]), url('sms/parent', ['a' => 'attendance', 'id' => $stId]), ['email', 'sms']);
    }
    $success = t('Attendance saved for :n students.', ['n' => count($students)]) . ($notifyList ? ' ' . t(':n parent notification(s) sent.', ['n' => count($notifyList)]) : '');
    offline_sync_reply(true, $success);
    flash('success', $success);
    redirect(url('sms/attendance', ['a' => 'take', 'class' => $cls['id'], 'date' => $date, 'period' => $period, 'subject' => $subject]));
}

if (is_post() && $a === 'justify_review') {
    csrf_check();
    require_perm('attendance.manage');
    $j = tfind('absence_justifications', int_in('id'));
    $to = post('decision') === 'accepted' ? 'accepted' : 'rejected';
    tx(function () use ($j, $to) {
        update('absence_justifications', ['status' => $to, 'reviewed_by' => uid(), 'review_note' => mb_substr((string)post('note'), 0, 255)], 'id=?', [$j['id']]);
        if ($to === 'accepted') {
            q("UPDATE attendance_records ar JOIN attendance_sessions s ON s.id=ar.session_id SET ar.status='excused', ar.note=CONCAT('Justified #', ?), ar.updated_by=? WHERE ar.student_id=? AND ar.status='absent' AND s.date BETWEEN ? AND ?", [$j['id'], uid(), $j['student_id'], $j['date_from'], $j['date_to']]);
        }
    });
    audit('attendance.justification_' . $to, 'absence_justification', $j['id']);
    notify('sms', (int)$j['parent_id'], t('Absence justification :s', ['s' => t($to)]), (string)post('note'), url('sms/parent', ['a' => 'attendance', 'id' => $j['student_id']]), ['email']);
    flash('success', t('Decision recorded.'));
    back();
}

if ($a === 'take') {
    if (!can('attendance.take')) abort(403);
    $cls = guard_class_attendance(int_in('class'));
    $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)get('date')) ? get('date') : date('Y-m-d');
    $period = int_in('period');
    $subject = int_in('subject');
    $sess = one('SELECT * FROM attendance_sessions WHERE school_id=? AND class_id=? AND date=? AND period_id=?', [$sid, $cls['id'], $date, $period]);
    $existing = $sess ? pairs('SELECT student_id, status FROM attendance_records WHERE session_id=?', [$sess['id']]) : [];
    $exNotes = $sess ? pairs('SELECT student_id, note FROM attendance_records WHERE session_id=?', [$sess['id']]) : [];
    $students = all("SELECT * FROM students WHERE school_id=? AND class_id=? AND status='active' ORDER BY last_name, first_name", [$sid, $cls['id']]);
    $periods = pairs('SELECT id, CONCAT(name, " ", TIME_FORMAT(start_time, "%H:%i")) FROM periods WHERE school_id=? AND is_break=0 ORDER BY sort', [$sid]);
    sms_layout_start(t('Attendance') . ' — ' . $cls['name'], fdate($date) . ($period ? ' · ' . ($periods[$period] ?? '') : ' · ' . t('Daily register')));
    ?>
    <form class="row g-2 mb-3" action="index.php"><input type="hidden" name="r" value="sms/attendance"><input type="hidden" name="a" value="take"><input type="hidden" name="class" value="<?= (int)$cls['id'] ?>"><input type="hidden" name="subject" value="<?= (int)$subject ?>">
      <div class="col-auto"><input type="date" class="form-control form-control-sm" name="date" value="<?= e($date) ?>" max="<?= date('Y-m-d') ?>" onchange="this.form.submit()"></div>
      <div class="col-auto"><select class="form-select form-select-sm" name="period" onchange="this.form.submit()"><?= sel([0 => t('Daily register')] + $periods, $period, false) ?></select></div>
    </form>
    <form method="post" action="<?= e(url('sms/attendance', ['a' => 'save'])) ?>" data-draft="att-<?= (int)$cls['id'] ?>-<?= e($date) ?>-<?= (int)$period ?>"<?= $sess ? ' data-fresh' : '' ?> data-offline-msg="<?= e(t('You are offline. Your marks are saved on this device; submit again when you are back online.')) ?>">
      <?= csrf_field() ?><input type="hidden" name="class" value="<?= (int)$cls['id'] ?>"><input type="hidden" name="date" value="<?= e($date) ?>"><input type="hidden" name="period" value="<?= (int)$period ?>"><input type="hidden" name="subject" value="<?= (int)$subject ?>">
      <div class="alert alert-info small d-none draft-note"><?= e(t('Restored unsent entries saved on this device.')) ?></div>
      <div class="card shadow-sm"><div class="card-body">
        <div class="d-flex flex-wrap gap-2 mb-2"><span class="me-auto small text-muted"><?= count($students) ?> <?= e(t('students')) ?><?= $sess ? ' · ' . e(t('already taken — editing requires a reason')) : '' ?></span>
          <button type="button" class="btn btn-sm btn-outline-success" data-mark-all="present"><?= e(t('All present')) ?></button></div>
        <div class="table-responsive"><table class="table align-middle"><tbody>
        <?php foreach ($students as $s): $cur = $existing[$s['id']] ?? 'present'; ?>
          <tr><td><?= avatar($s['photo'], $s['first_name'] . ' ' . $s['last_name'], 30) ?> <?= e($s['last_name'] . ' ' . $s['first_name']) ?></td>
            <td class="att-opt text-nowrap">
              <?php foreach (['present' => ['P', 'p'], 'absent' => ['A', 'a'], 'late' => ['L', 'l'], 'excused' => ['E', 'e']] as $k => [$lbl, $c]): $rid = 'st' . $s['id'] . $k; ?>
                <input type="radio" name="st[<?= (int)$s['id'] ?>]" value="<?= $k ?>" id="<?= $rid ?>"<?= $cur === $k ? ' checked' : '' ?>><label class="<?= $c ?>" for="<?= $rid ?>" title="<?= e(t(ucfirst($k))) ?>"><?= $lbl ?></label>
              <?php endforeach; ?>
            </td><td><input class="form-control form-control-sm" name="note[<?= (int)$s['id'] ?>]" placeholder="<?= e(t('Note')) ?>" value="<?= e($exNotes[$s['id']] ?? '') ?>"></td></tr>
        <?php endforeach; ?>
        </tbody></table></div>
        <?php if (!$students) echo empty_state(t('No active students in this class.')); ?>
        <?php if ($sess): ?><input class="form-control mb-2" name="reason" placeholder="<?= e(t('Reason for changes (required when editing)')) ?>"><?php endif; ?>
        <button class="btn btn-primary"><i class="bi bi-check2"></i> <?= e(t('Save attendance')) ?></button>
        <span class="small text-muted ms-2"><?= e(t('P = present, A = absent, L = late, E = excused. Parents of absent/late students are notified.')) ?></span>
      </div></div>
    </form>
    <?php
    sms_layout_end();
    exit;
}

if ($a === 'justifications') {
    require_perm('attendance.manage');
    $rows = all("SELECT j.*, s.first_name, s.last_name, c.name cname, u.name pname FROM absence_justifications j JOIN students s ON s.id=j.student_id LEFT JOIN classes c ON c.id=s.class_id JOIN users u ON u.id=j.parent_id WHERE j.school_id=? ORDER BY j.status='pending' DESC, j.created_at DESC LIMIT 100", [$sid]);
    sms_layout_start(t('Absence justifications'));
    echo '<div class="card shadow-sm"><div class="card-body">';
    if (!$rows) echo empty_state(t('No justifications submitted.'));
    foreach ($rows as $j) {
        echo '<div class="border-bottom py-2"><div class="d-flex justify-content-between"><strong>' . e($j['last_name'] . ' ' . $j['first_name']) . ' · ' . e($j['cname']) . '</strong>' . badge($j['status']) . '</div><div class="small text-muted">' . e(fdate($j['date_from'])) . ' → ' . e(fdate($j['date_to'])) . ' · ' . e(t('by')) . ' ' . e($j['pname']) . '</div><div>' . nl2br(e($j['reason'])) . '</div>' . ($j['file_path'] ? '<a class="small" href="' . e(file_url($j['file_path'])) . '"><i class="bi bi-paperclip"></i> ' . e(t('Attachment')) . '</a>' : '');
        if ($j['status'] === 'pending') echo '<form method="post" action="' . e(url('sms/attendance', ['a' => 'justify_review'])) . '" class="d-flex gap-2 mt-2">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$j['id'] . '"><input class="form-control form-control-sm" name="note" placeholder="' . e(t('Note to parent')) . '"><button class="btn btn-sm btn-success" name="decision" value="accepted">' . e(t('Accept')) . '</button><button class="btn btn-sm btn-outline-danger" name="decision" value="rejected">' . e(t('Reject')) . '</button></form>';
        echo '</div>';
    }
    echo '</div></div>';
    sms_layout_end();
    exit;
}

if ($a === 'report') {
    if (!can('attendance.reports') && role() !== 'teacher') abort(403);
    $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)get('from')) ? get('from') : (current_term()['start_date'] ?? date('Y-m-01'));
    $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)get('to')) ? get('to') : date('Y-m-d');
    $cls = int_in('class');
    if ($cls) guard_class_attendance($cls);
    elseif (role() === 'teacher') { $ids = teacher_class_ids(); $cls = $ids[0] ?? 0; }
    $rows = $cls ? all("SELECT st.id, st.last_name, st.first_name, SUM(ar.status='present') p, SUM(ar.status='absent') ab, SUM(ar.status='late') l, SUM(ar.status='excused') ex, COUNT(ar.id) n
        FROM students st LEFT JOIN attendance_records ar ON ar.student_id=st.id AND ar.session_id IN (SELECT id FROM attendance_sessions WHERE class_id=? AND date BETWEEN ? AND ?)
        WHERE st.school_id=? AND st.class_id=? AND st.status='active' GROUP BY st.id ORDER BY st.last_name", [$cls, $from, $to, $sid, $cls]) : [];
    if (get('export')) {
        audit('export.attendance', 'class', $cls);
        csv_download('attendance.csv', [t('Student'), t('Present'), t('Absent'), t('Late'), t('Excused'), t('Rate %')], array_map(fn($r) => [$r['last_name'] . ' ' . $r['first_name'], $r['p'], $r['ab'], $r['l'], $r['ex'], $r['n'] ? round(($r['p'] + $r['l']) * 100 / $r['n'], 1) : ''], $rows));
    }
    sms_layout_start(t('Attendance report'));
    $clsOpts = role() === 'teacher' ? array_intersect_key(classes_list(), array_flip(teacher_class_ids())) : classes_list();
    echo '<form class="row g-2 mb-3" action="index.php"><input type="hidden" name="r" value="sms/attendance"><input type="hidden" name="a" value="report"><div class="col-auto"><select class="form-select form-select-sm" name="class">' . sel($clsOpts, $cls, false) . '</select></div><div class="col-auto"><input class="form-control form-control-sm" type="date" name="from" value="' . e($from) . '"></div><div class="col-auto"><input class="form-control form-control-sm" type="date" name="to" value="' . e($to) . '"></div><div class="col-auto"><button class="btn btn-sm btn-primary">' . e(t('Show')) . '</button> <button class="btn btn-sm btn-light" name="export" value="1"><i class="bi bi-download"></i> CSV</button></div></form>';
    echo '<div class="card shadow-sm"><div class="table-responsive"><table class="table table-sm mb-0"><thead><tr><th>' . e(t('Student')) . '</th><th>' . e(t('Present')) . '</th><th>' . e(t('Absent')) . '</th><th>' . e(t('Late')) . '</th><th>' . e(t('Excused')) . '</th><th>' . e(t('Rate')) . '</th></tr></thead><tbody>';
    foreach ($rows as $r) { $rate = $r['n'] ? round(($r['p'] + $r['l']) * 100 / $r['n'], 1) : null; echo '<tr><td>' . e($r['last_name'] . ' ' . $r['first_name']) . '</td><td>' . (int)$r['p'] . '</td><td class="text-danger">' . (int)$r['ab'] . '</td><td>' . (int)$r['l'] . '</td><td>' . (int)$r['ex'] . '</td><td>' . ($rate === null ? '—' : '<span class="' . ($rate < 80 ? 'text-danger fw-semibold' : '') . '">' . $rate . '%</span>') . '</td></tr>'; }
    echo '</tbody></table></div></div>';
    sms_layout_end();
    exit;
}

// Index
if (!can('attendance.take') && !can('attendance.reports')) abort(403);
$date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)get('date')) ? get('date') : date('Y-m-d');
$classIds = role() === 'teacher' ? teacher_class_ids() : array_map('intval', array_keys(classes_list()));
sms_layout_start(t('Attendance'), fdate($date));
echo '<div class="d-flex flex-wrap gap-2 mb-3"><form action="index.php" class="me-auto"><input type="hidden" name="r" value="sms/attendance"><input class="form-control form-control-sm" type="date" name="date" value="' . e($date) . '" onchange="this.form.submit()"></form>';
echo '<a class="btn btn-sm btn-light" href="' . e(url('sms/attendance', ['a' => 'report'])) . '"><i class="bi bi-bar-chart"></i> ' . e(t('Reports')) . '</a>';
if (can('attendance.manage')) echo '<a class="btn btn-sm btn-light" href="' . e(url('sms/attendance', ['a' => 'justifications'])) . '"><i class="bi bi-envelope-paper"></i> ' . e(t('Justifications')) . ' <span class="badge text-bg-warning">' . (int)val("SELECT COUNT(*) FROM absence_justifications WHERE school_id=? AND status='pending'", [$sid]) . '</span></a>';
echo '</div><div class="row g-3">';
if (!$classIds) echo '<div class="col-12">' . empty_state(t('You have no assigned classes.')) . '</div>';
foreach ($classIds as $cid) {
    $c = one('SELECT * FROM classes WHERE id=?', [$cid]);
    $st = one("SELECT SUM(ar.status IN ('present','late')) p, SUM(ar.status='absent') ab, COUNT(*) n FROM attendance_records ar JOIN attendance_sessions s ON s.id=ar.session_id WHERE s.class_id=? AND s.date=? AND s.period_id=0", [$cid, $date]);
    $size = (int) val("SELECT COUNT(*) FROM students WHERE class_id=? AND status='active'", [$cid]);
    echo '<div class="col-md-6 col-xl-4"><div class="card shadow-sm h-100"><div class="card-body"><div class="d-flex justify-content-between"><h2 class="h6">' . e($c['name']) . '</h2><span class="small text-muted">' . $size . ' ' . e(t('students')) . '</span></div>';
    echo $st && $st['n'] ? '<div class="small mb-2">' . e(t('Daily register')) . ': <span class="text-success">' . (int)$st['p'] . ' ' . e(t('present')) . '</span> · <span class="text-danger">' . (int)$st['ab'] . ' ' . e(t('absent')) . '</span></div>' : '<div class="small text-muted mb-2">' . e(t('Daily register not taken yet')) . '</div>';
    if (can('attendance.take')) echo '<a class="btn btn-sm btn-primary" href="' . e(url('sms/attendance', ['a' => 'take', 'class' => $cid, 'date' => $date])) . '">' . e($st && $st['n'] ? t('Edit register') : t('Take register')) . '</a>';
    echo '</div></div></div>';
}
echo '</div>';
sms_layout_end();
