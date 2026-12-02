<?php
/** Teacher mark entry and submission (SMS-FR-061..063, AC-004). */
require_sms();
$a = action();
$sid = sid();

function rs_get(int $exam, int $class, int $subject): array
{
    $r = one('SELECT * FROM result_submissions WHERE exam_id=? AND class_id=? AND subject_id=?', [$exam, $class, $subject]);
    if (!$r) {
        insert('result_submissions', ['school_id' => sid(), 'exam_id' => $exam, 'class_id' => $class, 'subject_id' => $subject, 'status' => 'draft']);
        $r = one('SELECT * FROM result_submissions WHERE exam_id=? AND class_id=? AND subject_id=?', [$exam, $class, $subject]);
    }
    return $r;
}

function guard_marks(int $class, int $subject): void
{
    if (role() === 'teacher' && teacher_has($class, $subject)) return;
    if (can('results.approve')) return; // administrators may view sheets
    audit('security.marks_denied', 'class', $class, 'denied', ['subject' => $subject, 'role' => role()]);
    abort(403, t('You can only enter marks for your assigned classes and subjects.'));
}

if ($a === 'exams') redirect(url('sms/marks'));

if (is_post() && in_array($a, ['save', 'submit'], true)) {
    csrf_check();
    if (!can('marks.enter')) abort(403);
    $exam = tfind('exams', int_in('exam'));
    $cls = tfind('classes', int_in('class'));
    $sub = tfind('subjects', int_in('subject'));
    if (!teacher_has((int)$cls['id'], (int)$sub['id'])) { guard_marks((int)$cls['id'], (int)$sub['id']); abort(403); }
    $rs = rs_get((int)$exam['id'], (int)$cls['id'], (int)$sub['id']);
    if (!in_array($rs['status'], ['draft', 'returned'], true)) {
        $message = t('This mark sheet is :s and can no longer be edited. Ask an administrator to reopen it.', ['s' => t($rs['status'])]);
        offline_sync_reply(false, $message, 409);
        flash('error', $message);
        back();
    }
    $max = (float)$exam['max_mark'];
    $students = array_map('intval', array_column(all("SELECT id FROM students WHERE school_id=? AND class_id=? AND status='active'", [$sid, $cls['id']]), 'id'));
    $scores = (array)($_POST['score'] ?? []);
    $comments = (array)($_POST['comment'] ?? []);
    $errors = [];
    $changes = 0;
    tx(function () use ($students, $scores, $comments, $max, $exam, $sub, $sid, &$errors, &$changes) {
        foreach ($students as $stId) {
            $raw = trim((string)($scores[$stId] ?? ''));
            $score = null;
            if ($raw !== '' && strtoupper($raw) !== 'ABS') {
                $raw = str_replace(',', '.', $raw);
                if (!is_numeric($raw) || (float)$raw < 0 || (float)$raw > $max) { $errors[] = $stId; continue; } // SMS-FR-062
                $score = round((float)$raw, 2);
            }
            $comment = mb_substr((string)($comments[$stId] ?? ''), 0, 255);
            if (strtoupper($raw) === 'ABS') $comment = $comment ?: 'ABS';
            $old = one('SELECT * FROM marks WHERE exam_id=? AND student_id=? AND subject_id=?', [$exam['id'], $stId, $sub['id']]);
            if ($old) {
                if ((string)$old['score'] !== (string)$score || (string)$old['comment'] !== $comment) {
                    update('marks', ['score' => $score, 'comment' => $comment, 'entered_by' => uid()], 'id=?', [$old['id']]);
                    audit('marks.edit', 'mark', $old['id'], 'success', ['student' => $stId, 'from' => $old['score'], 'to' => $score]);
                    $changes++;
                }
            } elseif ($raw !== '') {
                insert('marks', ['school_id' => $sid, 'exam_id' => $exam['id'], 'student_id' => $stId, 'subject_id' => $sub['id'], 'score' => $score, 'comment' => $comment, 'entered_by' => uid()]);
                $changes++;
            }
        }
    });
    $errorMessage = $errors ? t(':n mark(s) were outside 0–:m and were not saved.', ['n' => count($errors), 'm' => $max]) : '';
    if ($errors && $a === 'save') offline_sync_reply(false, $errorMessage, 422);
    if ($errors) flash('error', $errorMessage);
    if ($a === 'submit' && !$errors) {
        $missing = (int) val("SELECT COUNT(*) FROM students s WHERE s.school_id=? AND s.class_id=? AND s.status='active' AND NOT EXISTS (SELECT 1 FROM marks m WHERE m.student_id=s.id AND m.exam_id=? AND m.subject_id=? AND (m.score IS NOT NULL OR m.comment='ABS'))", [$sid, $cls['id'], $exam['id'], $sub['id']]);
        if ($missing) { flash('error', t(':n student(s) have no mark. Enter a score or ABS for every student before submitting.', ['n' => $missing])); back(); }
        update('result_submissions', ['status' => 'submitted', 'submitted_by' => uid(), 'submitted_at' => date('Y-m-d H:i:s')], 'id=?', [$rs['id']]);
        audit('results.submitted', 'result_submission', $rs['id']);
        $admins = array_column(all("SELECT u.id FROM users u JOIN user_roles r ON r.user_id=u.id AND r.role='admin' WHERE u.school_id=?", [$sid]), 'id');
        notify_many('sms', $admins, t('Marks submitted for approval'), $exam['name'] . ' · ' . $cls['name'] . ' · ' . $sub['name'], url('sms/results', ['a' => 'sheet', 'id' => $rs['id']]));
        flash('success', t('Mark sheet submitted for approval.'));
    } elseif (!$errors) {
        $success = t('Draft saved (:n change(s)).', ['n' => $changes]);
        if ($a === 'save') offline_sync_reply(true, $success);
        flash('success', $success);
    }
    redirect(url('sms/marks', ['a' => 'enter', 'exam' => $exam['id'], 'class' => $cls['id'], 'subject' => $sub['id']]));
}

/** One A4 mark sheet (filled with entered marks, or blank for handwriting). */
function marksheet_page(array $exam, array $cls, array $sub, bool $blank, array $term): string
{
    $sid = sid();
    $status = (string) val('SELECT status FROM result_submissions WHERE exam_id=? AND class_id=? AND subject_id=?', [$exam['id'], $cls['id'], $sub['id']]) ?: 'draft';
    $students = all("SELECT s.*, m.score, m.comment FROM students s LEFT JOIN marks m ON m.student_id=s.id AND m.exam_id=? AND m.subject_id=? WHERE s.school_id=? AND s.class_id=? AND s.status='active' ORDER BY s.last_name, s.first_name", [$exam['id'], $sub['id'], $sid, $cls['id']]);
    $teacher = (string) val('SELECT u.name FROM teacher_assignments ta JOIN users u ON u.id=ta.teacher_id WHERE ta.class_id=? AND ta.subject_id=? AND (ta.end_date IS NULL OR ta.end_date>=CURDATE()) LIMIT 1', [$cls['id'], $sub['id']]);
    $max = (float)$exam['max_mark'];
    $vals = $blank ? [] : array_map('floatval', array_filter(array_column($students, 'score'), fn($v) => $v !== null));
    $pass = (float)school()['pass_mark'] / (float)school()['mark_max'] * $max;
    $h = doc_page_open() . doc_header(school(), t('Mark sheet'), $exam['name'] . ' · ' . $term['name'] . ' · ' . t('Academic year') . ' ' . $term['yname']);
    $h .= doc_info([[t('Subject'), $sub['name']], [t('Class'), $cls['name']], [t('Marked out of'), $max], [t('Teacher'), $teacher ?: '—', true], [t('Status'), $blank ? t('Blank sheet') : t(ucfirst($status))]], 3);
    $h .= '<table class="doc-table"><thead><tr><th style="width:34px">#</th><th class="l">' . e(t('Student name')) . '</th><th>' . e(t('Matricule')) . '</th><th style="width:90px">' . e(t('Mark')) . '<small>/' . $max . '</small></th><th class="l" style="width:34%">' . e(t('Observation')) . '</th></tr></thead><tbody>';
    foreach ($students as $i => $st) {
        $v = $blank ? '' : ($st['score'] !== null ? fmark($st['score']) : ($st['comment'] === 'ABS' ? 'ABS' : ''));
        $low = !$blank && $st['score'] !== null && (float)$st['score'] < $pass;
        $h .= '<tr><td>' . ($i + 1) . '</td><td class="l strong">' . e(mb_strtoupper($st['last_name']) . ' ' . $st['first_name']) . '</td><td>' . e($st['admission_no']) . '</td><td class="strong' . ($low || $v === 'ABS' ? ' fail' : '') . '">' . e($v) . '</td><td class="l">' . ($blank || $st['comment'] === 'ABS' ? '' : e($st['comment'])) . '</td></tr>';
    }
    if (!$students) $h .= '<tr><td colspan="5">' . e(t('No students in this class.')) . '</td></tr>';
    $h .= '</tbody></table>';
    if ($vals) $h .= '<div class="doc-kpis" style="--n:5"><div class="doc-kpi hl"><b>' . fmark(array_sum($vals) / count($vals)) . '</b><span>' . e(t('Class average')) . '</span></div><div class="doc-kpi"><b>' . fmark(max($vals)) . '</b><span>' . e(t('Highest')) . '</span></div><div class="doc-kpi"><b>' . fmark(min($vals)) . '</b><span>' . e(t('Lowest')) . '</span></div><div class="doc-kpi"><b>' . count(array_filter($vals, fn($x) => $x >= $pass)) . '/' . count($vals) . '</b><span>' . e(t('Passed')) . '</span></div><div class="doc-kpi"><b>' . round(count(array_filter($vals, fn($x) => $x >= $pass)) / count($vals) * 100) . '%</b><span>' . e(t('Pass rate')) . '</span></div></div>';
    return $h . doc_signatures([t('Subject teacher'), t('Head of department'), t('Principal')]) . doc_footer($cls['name'] . '-' . ($sub['code'] ?: $sub['id']) . '-' . $exam['id']) . doc_page_close();
}

if ($a === 'print') {
    $exam = tfind('exams', int_in('exam'));
    $cls = tfind('classes', int_in('class'));
    $sub = tfind('subjects', int_in('subject'));
    guard_marks((int)$cls['id'], (int)$sub['id']);
    require_doc('marksheet');
    $term = one('SELECT t.name, y.name yname FROM terms t JOIN academic_years y ON y.id=t.academic_year_id WHERE t.id=?', [$exam['term_id']]);
    audit('marks.sheet_print', 'class', $cls['id'], 'success', ['exam' => $exam['id'], 'subject' => $sub['id']]);
    doc_layout_start(t('Mark sheet') . ' — ' . $sub['name'] . ' · ' . $cls['name']);
    echo marksheet_page($exam, $cls, $sub, (bool) get('blank'), $term);
    doc_layout_end();
    exit;
}

/** Every mark sheet of a sequence: all classes × all their subjects (or one class), filled or blank. */
if ($a === 'print_all') {
    if (!can('results.approve')) abort(403);
    require_doc('marksheet');
    $exam = tfind('exams', int_in('exam'));
    $term = one('SELECT t.name, y.name yname FROM terms t JOIN academic_years y ON y.id=t.academic_year_id WHERE t.id=?', [$exam['term_id']]);
    $pairs = all('SELECT c.id cid, sb.id sbid FROM class_subjects cs JOIN classes c ON c.id=cs.class_id JOIN subjects sb ON sb.id=cs.subject_id WHERE cs.school_id=?' . (int_in('class') ? ' AND c.id=' . int_in('class') : '') . ' ORDER BY c.name, sb.name', [$sid]);
    audit('marks.sheets_print_all', 'exam', $exam['id'], 'success', ['sheets' => count($pairs), 'blank' => (bool) get('blank')]);
    doc_layout_start(t('All mark sheets') . ' — ' . $exam['name'] . ' (' . count($pairs) . ')');
    $cache = [];
    foreach ($pairs as $p) {
        $cache['c' . $p['cid']] ??= one('SELECT * FROM classes WHERE id=?', [$p['cid']]);
        $cache['s' . $p['sbid']] ??= one('SELECT * FROM subjects WHERE id=?', [$p['sbid']]);
        echo marksheet_page($exam, $cache['c' . $p['cid']], $cache['s' . $p['sbid']], (bool) get('blank'), $term);
    }
    if (!$pairs) echo doc_page_open() . doc_header(school(), t('Mark sheets')) . empty_state(t('No subjects are assigned to classes yet.')) . doc_page_close();
    doc_layout_end();
    exit;
}

if ($a === 'enter') {
    $exam = tfind('exams', int_in('exam'));
    $cls = tfind('classes', int_in('class'));
    $sub = tfind('subjects', int_in('subject'));
    guard_marks((int)$cls['id'], (int)$sub['id']);
    $rs = rs_get((int)$exam['id'], (int)$cls['id'], (int)$sub['id']);
    $editable = role() === 'teacher' && in_array($rs['status'], ['draft', 'returned'], true);
    $students = all("SELECT s.*, m.score, m.comment FROM students s LEFT JOIN marks m ON m.student_id=s.id AND m.exam_id=? AND m.subject_id=? WHERE s.school_id=? AND s.class_id=? AND s.status='active' ORDER BY s.last_name, s.first_name", [$exam['id'], $sub['id'], $sid, $cls['id']]);
    sms_layout_start($exam['name'] . ' — ' . $cls['name'], $sub['name'] . ' · /' . (float)$exam['max_mark']);
    $pq = ['a' => 'print', 'exam' => $exam['id'], 'class' => $cls['id'], 'subject' => $sub['id']];
    echo '<div class="mb-2 d-flex flex-wrap align-items-center gap-2">' . badge($rs['status']) . ($rs['note'] ? ' <span class="small text-muted">' . e($rs['note']) . '</span>' : '')
        . '<span class="ms-auto d-flex gap-2"><a class="btn btn-sm btn-light" target="_blank" href="' . e(url('sms/marks', $pq)) . '"><i class="bi bi-printer"></i> ' . e(t('Print mark sheet')) . '</a><a class="btn btn-sm btn-light" target="_blank" href="' . e(url('sms/marks', $pq + ['blank' => 1])) . '"><i class="bi bi-file-earmark"></i> ' . e(t('Blank sheet')) . '</a></span></div>';
    if ($rs['status'] === 'returned') echo '<div class="alert alert-warning">' . e(t('Returned for correction:')) . ' ' . e($rs['note']) . '</div>';
    ?>
    <form method="post" action="<?= e(url('sms/marks', ['a' => 'save'])) ?>" data-draft="marks-<?= (int)$exam['id'] ?>-<?= (int)$cls['id'] ?>-<?= (int)$sub['id'] ?>" data-fresh>
      <?= csrf_field() ?><input type="hidden" name="exam" value="<?= (int)$exam['id'] ?>"><input type="hidden" name="class" value="<?= (int)$cls['id'] ?>"><input type="hidden" name="subject" value="<?= (int)$sub['id'] ?>">
      <div class="card shadow-sm"><div class="table-responsive"><table class="table align-middle mb-0"><thead><tr><th>#</th><th><?= e(t('Student')) ?></th><th style="width:130px"><?= e(t('Score')) ?> /<?= (float)$exam['max_mark'] ?></th><th><?= e(t('Comment')) ?></th></tr></thead><tbody>
      <?php foreach ($students as $i => $s): ?>
        <tr><td class="text-muted"><?= $i + 1 ?></td><td><?= e($s['last_name'] . ' ' . $s['first_name']) ?></td>
          <td><input class="form-control form-control-sm" name="score[<?= (int)$s['id'] ?>]" value="<?= e($s['score'] ?? ($s['comment'] === 'ABS' ? 'ABS' : '')) ?>" inputmode="decimal" pattern="^(ABS|abs|\d+([.,]\d+)?)$" <?= $editable ? '' : 'disabled' ?> aria-label="<?= e(t('Score for :n', ['n' => $s['first_name']])) ?>"></td>
          <td><input class="form-control form-control-sm" name="comment[<?= (int)$s['id'] ?>]" value="<?= e($s['comment'] === 'ABS' ? '' : $s['comment']) ?>" <?= $editable ? '' : 'disabled' ?>></td></tr>
      <?php endforeach; ?>
      </tbody></table></div></div>
      <?php if ($editable): ?>
        <div class="d-flex gap-2 mt-2"><button class="btn btn-outline-primary"><?= e(t('Save draft')) ?></button>
        <button class="btn btn-primary" formaction="<?= e(url('sms/marks', ['a' => 'submit'])) ?>" onclick="return confirm('<?= e(t('Submit for approval? You will not be able to edit afterwards.')) ?>')"><?= e(t('Submit for approval')) ?></button>
        <span class="small text-muted align-self-center"><?= e(t('Enter ABS for an absent student. Marks are validated against the maximum.')) ?></span></div>
      <?php endif; ?>
    </form>
    <?php
    sms_layout_end();
    exit;
}

// Index for teacher
if (!can('marks.enter')) redirect(url('sms/results'));
$term = current_term();
$exams = $term ? all('SELECT * FROM exams WHERE school_id=? AND term_id=? ORDER BY start_date, id', [$sid, $term['id']]) : [];
$assign = teacher_assignments();
sms_layout_start(t('Marks'), $term['name'] ?? '');
if (!$exams) echo empty_state(t('No exams are configured for the current term.'), 'pencil-square');
foreach ($exams as $ex) {
    echo '<div class="card shadow-sm mb-3"><div class="card-body"><h2 class="h6">' . e($ex['name']) . ' <span class="small text-muted">/' . (float)$ex['max_mark'] . ' · ' . e(t('weight')) . ' ' . (float)$ex['weight'] . '</span></h2><div class="row g-2">';
    foreach ($assign as $as) {
        $rs = one('SELECT status FROM result_submissions WHERE exam_id=? AND class_id=? AND subject_id=?', [$ex['id'], $as['class_id'], $as['subject_id']]);
        $n = (int) val('SELECT COUNT(*) FROM marks m JOIN students s ON s.id=m.student_id WHERE m.exam_id=? AND m.subject_id=? AND s.class_id=?', [$ex['id'], $as['subject_id'], $as['class_id']]);
        echo '<div class="col-md-6 col-xl-4"><a class="d-flex justify-content-between align-items-center border rounded p-2 text-decoration-none" href="' . e(url('sms/marks', ['a' => 'enter', 'exam' => $ex['id'], 'class' => $as['class_id'], 'subject' => $as['subject_id']])) . '"><span>' . e($as['class_name']) . ' · ' . e($as['subject_name']) . '<span class="d-block x-small text-muted">' . $n . ' ' . e(t('marks entered')) . '</span></span>' . badge($rs['status'] ?? 'draft') . '</a></div>';
    }
    echo '</div></div></div>';
}
sms_layout_end();
