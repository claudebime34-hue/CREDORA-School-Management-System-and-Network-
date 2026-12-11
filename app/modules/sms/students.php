<?php
/** Student records, guardians, lifecycle, documents, duplicates (SMS-FR-011..015, SMS-FR-090/091). */
require_sms();
$a = action();
$sid = sid();

require_once __DIR__ . '/_student_helpers.php';

// ---------------------------------------------------------------- POST actions
if (is_post()) {
    csrf_check();
    if ($a === 'save') {
        require_perm('students.manage');
        $id = int_in('id');
        $d = [
            'first_name' => post('first_name'), 'last_name' => post('last_name'), 'gender' => in_array(post('gender'), ['M', 'F'], true) ? post('gender') : null,
            'dob' => post('dob') ?: null, 'place_of_birth' => post('place_of_birth'), 'nationality' => post('nationality'), 'address' => post('address'), 'phone' => post('phone'),
            'emergency_contact' => post('emergency_contact'), 'emergency_phone' => post('emergency_phone'), 'medical_notes' => post('medical_notes'),
        ];
        if (!$d['first_name'] || !$d['last_name']) { flash('error', t('First and last name are required.')); back(); }
        $cls = int_in('class_id');
        if ($cls) tfind('classes', $cls);
        try { if ($up = handle_upload('photo', 'students', ['jpg', 'jpeg', 'png', 'webp'])) $d['photo'] = $up['path']; } catch (RuntimeException $e) { flash('error', $e->getMessage()); back(); }
        if ($id) {
            $old = tfind('students', $id);
            update('students', $d, 'id=? AND school_id=?', [$id, $sid]);
            if ($cls && (int)$old['class_id'] !== $cls) {
                update('students', ['class_id' => $cls], 'id=?', [$id]);
                insert('enrolments', ['school_id' => $sid, 'student_id' => $id, 'from_class_id' => $old['class_id'], 'class_id' => $cls, 'action' => 'class_change', 'created_by' => uid(), 'academic_year_id' => current_year()['id'] ?? null]);
            }
            audit('students.update', 'student', $id, 'success', ['fields' => array_keys($d)]);
        } else {
            $dups = find_duplicates($d['first_name'], $d['last_name'], $d['dob']);
            if ($dups && !post('confirm_duplicate')) {
                $_SESSION['_old'] = $_POST;
                $_SESSION['_dups'] = $dups;
                flash('warning', t('Possible duplicate student found. Review below, then tick “Create anyway” if this is a different student.'));
                redirect(url('sms/students', ['a' => 'form']));
            }
            $d['class_id'] = $cls ?: null;
            $d['admission_no'] = post('admission_no') ?: '';
            if ($d['admission_no'] && val('SELECT 1 FROM students WHERE school_id=? AND admission_no=?', [$sid, $d['admission_no']])) { flash('error', t('That admission number is already used.')); back(); }
            $id = create_student($d);
            if (post('guardian_email')) link_parent($id, (string)post('guardian_name'), (string)post('guardian_email'), (string)post('guardian_phone'), (string)post('guardian_relationship', 'Parent'), true);
        }
        flash('success', t('Student saved.'));
        redirect(url('sms/students', ['a' => 'view', 'id' => $id]));
    }
    if ($a === 'lifecycle') {
        require_perm('students.manage');
        $st = tfind('students', int_in('id'));
        $act = post('action');
        $map = ['promote' => 'active', 'repeat' => 'active', 'transfer' => 'transferred', 'withdraw' => 'withdrawn', 'graduate' => 'graduated', 'reinstate' => 'active', 'class_change' => 'active'];
        if (!isset($map[$act])) abort(400);
        $to = int_in('class_id') ?: null;
        if ($to) tfind('classes', $to);
        if (in_array($act, ['promote', 'class_change'], true) && !$to) { flash('error', t('Choose the destination class.')); back(); }
        tx(function () use ($st, $act, $map, $to, $sid) {
            $upd = ['status' => $map[$act]];
            if (in_array($act, ['promote', 'class_change', 'reinstate'], true) && $to) $upd['class_id'] = $to;
            update('students', $upd, 'id=?', [$st['id']]);
            insert('enrolments', ['school_id' => $sid, 'student_id' => $st['id'], 'academic_year_id' => current_year()['id'] ?? null, 'from_class_id' => $st['class_id'], 'class_id' => $upd['class_id'] ?? $st['class_id'], 'action' => $act, 'notes' => mb_substr((string)post('notes'), 0, 255), 'created_by' => uid()]);
        });
        audit('students.lifecycle', 'student', $st['id'], 'success', ['action' => $act, 'to_class' => $to]);
        flash('success', t('Student record updated. History preserved.'));
        redirect(url('sms/students', ['a' => 'view', 'id' => $st['id']]));
    }
    if ($a === 'bulk_promote') {
        require_perm('students.manage');
        $from = tfind('classes', int_in('from'));
        $to = int_in('to') ? tfind('classes', int_in('to')) : null;
        $mode = post('mode') === 'graduate' ? 'graduate' : 'promote';
        $ids = array_map('intval', (array)($_POST['students'] ?? []));
        $n = 0;
        foreach ($ids as $i) {
            $st = one('SELECT * FROM students WHERE id=? AND school_id=? AND class_id=? AND status="active"', [$i, $sid, $from['id']]);
            if (!$st) continue;
            if ($mode === 'promote' && !$to) break;
            update('students', $mode === 'promote' ? ['class_id' => $to['id']] : ['status' => 'graduated'], 'id=?', [$i]);
            insert('enrolments', ['school_id' => $sid, 'student_id' => $i, 'academic_year_id' => current_year()['id'] ?? null, 'from_class_id' => $from['id'], 'class_id' => $to['id'] ?? $from['id'], 'action' => $mode, 'created_by' => uid()]);
            $n++;
        }
        audit('students.bulk_' . $mode, 'class', $from['id'], 'success', ['count' => $n, 'to' => $to['id'] ?? null]);
        flash('success', t(':n students updated.', ['n' => $n]));
        redirect(url('sms/students', ['a' => 'promote', 'from' => $from['id']]));
    }
    if ($a === 'guardian_add') {
        require_perm('students.manage');
        $st = tfind('students', int_in('id'));
        if (!filter_var(post('email'), FILTER_VALIDATE_EMAIL)) { field_error('email', t('Enter a valid email.')); back(); }
        [$u, $tmp] = link_parent((int)$st['id'], (string)post('name'), (string)post('email'), (string)post('phone'), (string)post('relationship'), (bool)post('verify'));
        flash('success', $tmp ? t('Parent account created; login details were emailed.') : t('Parent linked.'));
        redirect(url('sms/students', ['a' => 'view', 'id' => $st['id'], 'tab' => 'guardians']));
    }
    if ($a === 'guardian_verify' || $a === 'guardian_remove') {
        require_perm('guardians.verify');
        $g = one('SELECT * FROM student_guardians WHERE id=? AND school_id=?', [int_in('gid'), $sid]);
        if (!$g) abort(404);
        if ($a === 'guardian_verify') {
            update('student_guardians', ['verified' => 1, 'verified_by' => uid(), 'verified_at' => date('Y-m-d H:i:s')], 'id=?', [$g['id']]);
            notify('sms', (int)$g['user_id'], t('Child link verified'), t('You can now follow your child on CREDORA.'), url('sms/dashboard'), ['email']);
        } else {
            q('DELETE FROM student_guardians WHERE id=?', [$g['id']]);
        }
        audit('guardians.' . ($a === 'guardian_verify' ? 'verify' : 'remove'), 'student_guardian', $g['id'], 'success', ['student' => $g['student_id'], 'parent' => $g['user_id']]);
        flash('success', t('Done.'));
        back();
    }
    if ($a === 'doc_upload') {
        require_perm('students.manage');
        $st = tfind('students', int_in('id'));
        try {
            $up = handle_upload('file', 'student_docs');
            if (!$up) throw new RuntimeException(t('Choose a file.'));
            $did = insert('documents', ['school_id' => $sid, 'owner_type' => 'student', 'owner_id' => $st['id'], 'title' => post('title') ?: $up['name'], 'file_path' => $up['path'], 'mime' => $up['mime'], 'size' => $up['size'], 'uploaded_by' => uid()]);
            audit('documents.upload', 'document', $did, 'success', ['student' => $st['id']]);
            flash('success', t('Document uploaded.'));
        } catch (RuntimeException $e) { flash('error', $e->getMessage()); }
        redirect(url('sms/students', ['a' => 'view', 'id' => $st['id'], 'tab' => 'documents']));
    }
    if ($a === 'merge') {
        require_perm('students.manage');
        $keep = tfind('students', int_in('keep'));
        $dup = tfind('students', int_in('dup'));
        if ($keep['id'] === $dup['id']) back();
        tx(function () use ($keep, $dup) {
            foreach (['attendance_records', 'marks', 'invoices', 'payments', 'submissions', 'report_cards', 'enrolments', 'absence_justifications'] as $tbl) {
                q('UPDATE IGNORE ' . qi($tbl) . ' SET student_id=? WHERE student_id=? AND school_id=?', [$keep['id'], $dup['id'], sid()]);
            }
            q('UPDATE IGNORE student_guardians SET student_id=? WHERE student_id=?', [$keep['id'], $dup['id']]);
            q("UPDATE documents SET owner_id=? WHERE owner_type='student' AND owner_id=? AND school_id=?", [$keep['id'], $dup['id'], sid()]);
            update('students', ['status' => 'withdrawn'], 'id=?', [$dup['id']]);
            insert('enrolments', ['school_id' => sid(), 'student_id' => $dup['id'], 'action' => 'withdraw', 'notes' => 'Merged into ' . $keep['admission_no'], 'created_by' => uid()]);
        });
        audit('students.merge_duplicate', 'student', $keep['id'], 'success', ['merged' => $dup['id']]);
        flash('success', t('Records merged. The duplicate was withdrawn and its history moved.'));
        redirect(url('sms/students', ['a' => 'view', 'id' => $keep['id']]));
    }
    if ($a === 'import') {
        require_perm('students.manage');
        if (empty($_FILES['csv']['tmp_name'])) { flash('error', t('Choose a CSV file.')); back(); }
        $fh = fopen($_FILES['csv']['tmp_name'], 'r');
        $head = array_map(fn($h) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', $h))), fgetcsv($fh) ?: []);
        $classes = array_change_key_case(array_flip(classes_list()));
        $n = 0; $skipped = 0;
        while (($row = fgetcsv($fh)) !== false) {
            $r = @array_combine($head, array_pad($row, count($head), '')) ?: [];
            if (empty($r['first_name']) || empty($r['last_name'])) { $skipped++; continue; }
            if (find_duplicates($r['first_name'], $r['last_name'], $r['dob'] ?? null)) { $skipped++; continue; }
            $id = create_student(['first_name' => $r['first_name'], 'last_name' => $r['last_name'], 'gender' => in_array(strtoupper($r['gender'] ?? ''), ['M', 'F'], true) ? strtoupper($r['gender']) : null, 'dob' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $r['dob'] ?? '') ? $r['dob'] : null, 'class_id' => $classes[strtolower($r['class'] ?? '')] ?? null, 'admission_no' => '', 'phone' => $r['phone'] ?? null]);
            if (!empty($r['guardian_email']) && filter_var($r['guardian_email'], FILTER_VALIDATE_EMAIL)) link_parent($id, $r['guardian_name'] ?? 'Parent', $r['guardian_email'], $r['guardian_phone'] ?? '', 'Parent', true);
            $n++;
        }
        audit('students.import', 'student', null, 'success', ['imported' => $n, 'skipped' => $skipped]);
        flash('success', t(':n imported, :s skipped (missing names or possible duplicates).', ['n' => $n, 's' => $skipped]));
        redirect(url('sms/students'));
    }
}

// ---------------------------------------------------------------- Views
if ($a === 'export') {
    require_perm('students.view');
    $rows = all("SELECT s.admission_no, s.last_name, s.first_name, s.gender, s.dob, c.name, s.status FROM students s LEFT JOIN classes c ON c.id=s.class_id WHERE s.school_id=? ORDER BY c.name, s.last_name", [$sid]);
    audit('export.students', 'students', null, 'success', ['rows' => count($rows)]);
    csv_download('students.csv', [t('Admission no'), t('Last name'), t('First name'), t('Gender'), t('Date of birth'), t('Class'), t('Status')], $rows);
}

if ($a === 'form') {
    require_perm('students.manage');
    $id = int_in('id');
    $st = $id ? tfind('students', $id) : [];
    if (!empty($_SESSION['_old'])) { $st = array_merge($st, $_SESSION['_old']); unset($_SESSION['_old']); }
    $dups = $_SESSION['_dups'] ?? [];
    unset($_SESSION['_dups']);
    sms_layout_start($id ? t('Edit student') : t('New student'));
    if ($dups) {
        echo '<div class="card border-warning mb-3"><div class="card-body"><h2 class="h6 text-warning-emphasis">' . e(t('Possible duplicates')) . '</h2><ul class="mb-0">';
        foreach ($dups as $d) echo '<li><a href="' . e(url('sms/students', ['a' => 'view', 'id' => $d['id']])) . '" target="_blank">' . e($d['last_name'] . ' ' . $d['first_name']) . '</a> · ' . e($d['admission_no']) . ' · ' . e($d['cname']) . ' · ' . e(fdate($d['dob'])) . '</li>';
        echo '</ul></div></div>';
    }
    $v = fn($k) => e($st[$k] ?? '');
    ?>
    <form method="post" enctype="multipart/form-data" action="<?= e(url('sms/students', ['a' => 'save'])) ?>" class="card shadow-sm"><div class="card-body row g-3">
      <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$id ?>">
      <div class="col-md-4"><label class="form-label"><?= e(t('Last name')) ?> *</label><input class="form-control" name="last_name" required value="<?= $v('last_name') ?>"></div>
      <div class="col-md-4"><label class="form-label"><?= e(t('First name')) ?> *</label><input class="form-control" name="first_name" required value="<?= $v('first_name') ?>"></div>
      <div class="col-md-2"><label class="form-label"><?= e(t('Gender')) ?></label><select class="form-select" name="gender"><?= sel(['M' => t('Male'), 'F' => t('Female')], $st['gender'] ?? '') ?></select></div>
      <div class="col-md-2"><label class="form-label"><?= e(t('Date of birth')) ?></label><input type="date" class="form-control" name="dob" value="<?= $v('dob') ?>"></div>
      <div class="col-md-4"><label class="form-label"><?= e(t('Place of birth')) ?></label><input class="form-control" name="place_of_birth" value="<?= $v('place_of_birth') ?>"></div>
      <div class="col-md-4"><label class="form-label"><?= e(t('Nationality')) ?></label><input class="form-control" name="nationality" value="<?= $v('nationality') ?: 'Cameroonian' ?>"></div>
      <div class="col-md-4"><label class="form-label"><?= e(t('Class')) ?></label><select class="form-select" name="class_id"><?= sel(classes_list(), $st['class_id'] ?? '') ?></select></div>
      <?php if (!$id): ?><div class="col-md-4"><label class="form-label"><?= e(t('Admission number')) ?></label><input class="form-control" name="admission_no" placeholder="<?= e(t('Auto-generated if empty')) ?>" value="<?= $v('admission_no') ?>"></div><?php endif; ?>
      <div class="col-md-4"><label class="form-label"><?= e(t('Phone')) ?></label><input class="form-control" name="phone" value="<?= $v('phone') ?>"></div>
      <div class="col-md-4"><label class="form-label"><?= e(t('Photo')) ?></label><input type="file" class="form-control" name="photo" accept="image/*"></div>
      <div class="col-12"><label class="form-label"><?= e(t('Address')) ?></label><input class="form-control" name="address" value="<?= $v('address') ?>"></div>
      <div class="col-md-6"><label class="form-label"><?= e(t('Emergency contact')) ?></label><input class="form-control" name="emergency_contact" value="<?= $v('emergency_contact') ?>"></div>
      <div class="col-md-6"><label class="form-label"><?= e(t('Emergency phone')) ?></label><input class="form-control" name="emergency_phone" value="<?= $v('emergency_phone') ?>"></div>
      <div class="col-12"><label class="form-label"><?= e(t('Medical notes (restricted)')) ?></label><textarea class="form-control" name="medical_notes" rows="2"><?= $v('medical_notes') ?></textarea></div>
      <?php if (!$id): ?>
        <div class="col-12"><h3 class="h6 mt-2"><?= e(t('Primary guardian')) ?></h3></div>
        <div class="col-md-3"><input class="form-control" name="guardian_name" placeholder="<?= e(t('Full name')) ?>" value="<?= $v('guardian_name') ?>"></div>
        <div class="col-md-3"><input class="form-control" type="email" name="guardian_email" placeholder="<?= e(t('Email')) ?>" value="<?= $v('guardian_email') ?>"></div>
        <div class="col-md-3"><input class="form-control" name="guardian_phone" placeholder="<?= e(t('Phone')) ?>" value="<?= $v('guardian_phone') ?>"></div>
        <div class="col-md-3"><input class="form-control" name="guardian_relationship" placeholder="<?= e(t('Relationship')) ?>" value="<?= $v('guardian_relationship') ?: 'Parent' ?>"></div>
        <?php if ($dups): ?><div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" name="confirm_duplicate" value="1" id="cd"><label class="form-check-label" for="cd"><?= e(t('Create anyway — this is a different student')) ?></label></div></div><?php endif; ?>
      <?php endif; ?>
      <div class="col-12"><button class="btn btn-primary"><?= e(t('Save')) ?></button> <a class="btn btn-light" href="<?= e(url('sms/students')) ?>"><?= e(t('Cancel')) ?></a></div>
    </div></form>
    <?php
    sms_layout_end();
    exit;
}

if ($a === 'view') {
    $st = guard_student(int_in('id'));
    $tab = get('tab', 'details');
    if (role() === 'teacher' || role() === 'parent') $tab = 'details';
    $cls = $st['class_id'] ? one('SELECT * FROM classes WHERE id=?', [$st['class_id']]) : null;
    audit('students.view', 'student', $st['id']);
    sms_layout_start($st['last_name'] . ' ' . $st['first_name'], $st['admission_no'] . ' · ' . ($cls['name'] ?? t('No class')));
    echo '<div class="d-flex flex-wrap gap-3 align-items-center mb-3">' . avatar($st['photo'], $st['first_name'] . ' ' . $st['last_name'], 64) . '<div class="me-auto">' . badge($st['status']) . '</div>';
    if (can('students.manage')) echo '<a class="btn btn-sm btn-outline-primary" href="' . e(url('sms/students', ['a' => 'form', 'id' => $st['id']])) . '"><i class="bi bi-pencil"></i> ' . e(t('Edit')) . '</a>';
    if (can('finance.view') || can('finance.manage')) echo '<a class="btn btn-sm btn-outline-primary" href="' . e(url('sms/finance', ['a' => 'statement', 'student' => $st['id']])) . '"><i class="bi bi-receipt"></i> ' . e(t('Statement')) . '</a>';
    echo '<a class="btn btn-sm btn-outline-primary" target="_blank" href="' . e(url('sms/students', ['a' => 'id_cards', 'id' => $st['id']])) . '"><i class="bi bi-person-badge"></i> ' . e(t('ID card')) . '</a>';
    if (can('results.approve')) echo '<a class="btn btn-sm btn-outline-primary" target="_blank" href="' . e(url('sms/results', ['a' => 'transcript', 'student' => $st['id']])) . '"><i class="bi bi-journal-bookmark"></i> ' . e(t('Transcript')) . '</a>';
    echo '</div>';
    if (in_array(role(), ['admin', 'owner'], true)) {
        echo '<ul class="nav nav-tabs mb-3">';
        foreach (['details' => 'Details', 'guardians' => 'Guardians', 'history' => 'Class history', 'documents' => 'Documents', 'academics' => 'Academics'] as $k => $l) echo '<li class="nav-item"><a class="nav-link' . ($tab === $k ? ' active' : '') . '" href="' . e(url('sms/students', ['a' => 'view', 'id' => $st['id'], 'tab' => $k])) . '">' . e(t($l)) . '</a></li>';
        echo '</ul>';
    }
    if ($tab === 'details') {
        $fields = ['Gender' => $st['gender'], 'Date of birth' => fdate($st['dob']), 'Place of birth' => $st['place_of_birth'], 'Nationality' => $st['nationality'], 'Address' => $st['address'], 'Phone' => $st['phone'], 'Emergency contact' => trim($st['emergency_contact'] . ' ' . $st['emergency_phone'])];
        if (role() === 'finance') $fields = ['Class' => $cls['name'] ?? '—']; // minimum necessary details (SRS 4.1)
        echo '<div class="card shadow-sm"><div class="card-body"><dl class="row mb-0">';
        foreach ($fields as $k => $v) echo '<dt class="col-sm-3">' . e(t($k)) . '</dt><dd class="col-sm-9">' . e($v ?: '—') . '</dd>';
        if (in_array(role(), ['admin'], true) && $st['medical_notes']) echo '<dt class="col-sm-3">' . e(t('Medical notes')) . '</dt><dd class="col-sm-9">' . nl2br(e($st['medical_notes'])) . '</dd>';
        echo '</dl></div></div>';
        if (can('students.manage')) {
            ?>
            <div class="card shadow-sm mt-3"><div class="card-body"><h2 class="h6"><?= e(t('Lifecycle action')) ?></h2>
            <form method="post" action="<?= e(url('sms/students', ['a' => 'lifecycle'])) ?>" class="row g-2"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$st['id'] ?>">
              <div class="col-md-3"><select class="form-select" name="action" required><?= sel(['promote' => t('Promote'), 'repeat' => t('Repeat'), 'class_change' => t('Change class'), 'transfer' => t('Transfer out'), 'withdraw' => t('Withdraw'), 'graduate' => t('Graduate'), 'reinstate' => t('Reinstate')], '') ?></select></div>
              <div class="col-md-3"><select class="form-select" name="class_id"><?= sel(classes_list(), '', true, t('Destination class')) ?></select></div>
              <div class="col-md-4"><input class="form-control" name="notes" placeholder="<?= e(t('Notes / reason')) ?>"></div>
              <div class="col-md-2"><button class="btn btn-primary w-100"><?= e(t('Apply')) ?></button></div>
            </form></div></div>
            <?php
        }
    }
    if ($tab === 'guardians') {
        $gs = all('SELECT g.*, u.name, u.email, u.phone FROM student_guardians g JOIN users u ON u.id=g.user_id WHERE g.student_id=? AND g.school_id=?', [$st['id'], $sid]);
        echo '<div class="card shadow-sm"><div class="card-body"><table class="table"><thead><tr><th>' . e(t('Name')) . '</th><th>' . e(t('Relationship')) . '</th><th>' . e(t('Contact')) . '</th><th>' . e(t('Status')) . '</th><th></th></tr></thead><tbody>';
        foreach ($gs as $g) {
            echo '<tr><td>' . e($g['name']) . '</td><td>' . e($g['relationship']) . '</td><td class="small">' . e($g['email']) . '<br>' . e($g['phone']) . '</td><td>' . ($g['verified'] ? badge('verified') : badge('pending')) . '</td><td class="text-end">';
            if (!$g['verified'] && can('guardians.verify')) echo post_button(url('sms/students', ['a' => 'guardian_verify']), e(t('Verify')), 'btn-sm btn-success', '', ['gid' => $g['id']]) . ' ';
            if (can('guardians.verify')) echo post_button(url('sms/students', ['a' => 'guardian_remove']), '<i class="bi bi-x"></i>', 'btn-sm btn-light text-danger', t('Remove this link?'), ['gid' => $g['id']]);
            echo '</td></tr>';
        }
        echo '</tbody></table>';
        if (can('students.manage')) {
            ?>
            <h3 class="h6 mt-3"><?= e(t('Link a parent / guardian')) ?></h3>
            <form method="post" action="<?= e(url('sms/students', ['a' => 'guardian_add'])) ?>" class="row g-2"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$st['id'] ?>">
              <div class="col-md-3"><input class="form-control" name="name" placeholder="<?= e(t('Full name')) ?>" required></div>
              <div class="col-md-3"><input class="form-control" type="email" name="email" placeholder="<?= e(t('Email')) ?>" required></div>
              <div class="col-md-2"><input class="form-control" name="phone" placeholder="<?= e(t('Phone')) ?>"></div>
              <div class="col-md-2"><input class="form-control" name="relationship" value="Parent"></div>
              <div class="col-md-2"><div class="form-check mt-2"><input class="form-check-input" type="checkbox" name="verify" value="1" id="vf" checked><label class="form-check-label small" for="vf"><?= e(t('Verified by staff')) ?></label></div></div>
              <div class="col-12"><button class="btn btn-primary btn-sm"><?= e(t('Link parent')) ?></button><span class="small text-muted ms-2"><?= e(t('If the email has no account yet, a parent account is created and login details are emailed.')) ?></span></div>
            </form>
            <?php
        }
        echo '</div></div>';
    }
    if ($tab === 'history') {
        $h = all('SELECT e.*, c1.name fc, c2.name tc, u.name by_name, y.name yname FROM enrolments e LEFT JOIN classes c1 ON c1.id=e.from_class_id LEFT JOIN classes c2 ON c2.id=e.class_id LEFT JOIN users u ON u.id=e.created_by LEFT JOIN academic_years y ON y.id=e.academic_year_id WHERE e.student_id=? AND e.school_id=? ORDER BY e.created_at DESC', [$st['id'], $sid]);
        echo '<div class="card shadow-sm"><div class="card-body"><table class="table table-sm"><thead><tr><th>' . e(t('Date')) . '</th><th>' . e(t('Action')) . '</th><th>' . e(t('From')) . '</th><th>' . e(t('To')) . '</th><th>' . e(t('Year')) . '</th><th>' . e(t('By')) . '</th><th>' . e(t('Notes')) . '</th></tr></thead><tbody>';
        foreach ($h as $x) echo '<tr><td>' . e(fdate($x['created_at'], true)) . '</td><td>' . e(t(ucfirst(str_replace('_', ' ', $x['action'])))) . '</td><td>' . e($x['fc']) . '</td><td>' . e($x['tc']) . '</td><td>' . e($x['yname']) . '</td><td>' . e($x['by_name']) . '</td><td>' . e($x['notes']) . '</td></tr>';
        echo '</tbody></table></div></div>';
    }
    if ($tab === 'documents') {
        $docs = all("SELECT d.*, u.name by_name FROM documents d LEFT JOIN users u ON u.id=d.uploaded_by WHERE d.school_id=? AND d.owner_type='student' AND d.owner_id=? ORDER BY d.created_at DESC", [$sid, $st['id']]);
        echo '<div class="card shadow-sm"><div class="card-body">';
        if (!$docs) echo empty_state(t('No documents.'), 'folder');
        foreach ($docs as $d) echo '<div class="d-flex justify-content-between border-bottom py-2"><a href="' . e(file_url($d['file_path'], 600)) . '"><i class="bi bi-file-earmark"></i> ' . e($d['title']) . '</a><span class="small text-muted">' . e($d['by_name']) . ' · ' . e(fdate($d['created_at'])) . '</span></div>';
        if (can('students.manage')) echo '<form method="post" enctype="multipart/form-data" action="' . e(url('sms/students', ['a' => 'doc_upload'])) . '" class="row g-2 mt-3">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$st['id'] . '"><div class="col-md-5"><input class="form-control" name="title" placeholder="' . e(t('Title (e.g. Birth certificate)')) . '"></div><div class="col-md-5"><input class="form-control" type="file" name="file" required></div><div class="col-md-2"><button class="btn btn-primary w-100">' . e(t('Upload')) . '</button></div></form>';
        echo '<div class="small text-muted mt-2"><i class="bi bi-lock"></i> ' . e(t('Documents are private; links expire and every upload is audited.')) . '</div></div></div>';
    }
    if ($tab === 'academics') {
        $rcs = all('SELECT rc.*, t.name tname FROM report_cards rc JOIN terms t ON t.id=rc.term_id WHERE rc.student_id=? ORDER BY t.start_date DESC', [$st['id']]);
        echo '<div class="card shadow-sm"><div class="card-body"><h2 class="h6">' . e(t('Report cards')) . '</h2>';
        if (!$rcs) echo empty_state(t('No report cards yet.'));
        foreach ($rcs as $rc) echo '<div class="d-flex justify-content-between border-bottom py-2"><span>' . e($rc['tname']) . ' — ' . e(t('Average')) . ' ' . e($rc['average']) . ' · ' . e(t('Rank')) . ' ' . (int)$rc['rank_pos'] . '/' . (int)$rc['class_size'] . ' ' . badge($rc['status']) . '</span><a href="' . e(url('sms/results', ['a' => 'card', 'term' => $rc['term_id'], 'student' => $st['id']])) . '">' . e(t('Open')) . '</a></div>';
        echo '</div></div>';
    }
    sms_layout_end();
    exit;
}

if ($a === 'guardians') {
    require_perm('guardians.verify');
    sms_layout_start(t('Parent links to verify'));
    $rows = all('SELECT g.*, u.name, u.email, s.first_name, s.last_name, s.admission_no FROM student_guardians g JOIN users u ON u.id=g.user_id JOIN students s ON s.id=g.student_id WHERE g.school_id=? AND g.verified=0', [$sid]);
    echo '<div class="card shadow-sm"><div class="card-body">';
    if (!$rows) echo empty_state(t('All parent links are verified.'), 'check-circle');
    foreach ($rows as $g) echo '<div class="d-flex justify-content-between align-items-center border-bottom py-2"><span>' . e($g['name']) . ' (' . e($g['email']) . ') → ' . e($g['last_name'] . ' ' . $g['first_name']) . ' · ' . e($g['admission_no']) . '</span><span>' . post_button(url('sms/students', ['a' => 'guardian_verify']), e(t('Verify')), 'btn-sm btn-success', '', ['gid' => $g['id']]) . ' ' . post_button(url('sms/students', ['a' => 'guardian_remove']), e(t('Reject')), 'btn-sm btn-outline-danger', t('Reject this link?'), ['gid' => $g['id']]) . '</span></div>';
    echo '</div></div>';
    sms_layout_end();
    exit;
}

if ($a === 'duplicates') {
    require_perm('students.manage');
    sms_layout_start(t('Possible duplicate records'));
    $pairs = all("SELECT a.id aid, b.id bid, a.first_name, a.last_name, a.admission_no ano, b.admission_no bno, a.dob adob, b.dob bdob FROM students a JOIN students b ON a.school_id=b.school_id AND a.id<b.id AND LOWER(a.first_name)=LOWER(b.first_name) AND LOWER(a.last_name)=LOWER(b.last_name) WHERE a.school_id=? AND a.status<>'withdrawn' AND b.status<>'withdrawn'", [$sid]);
    echo '<div class="card shadow-sm"><div class="card-body">';
    if (!$pairs) echo empty_state(t('No likely duplicates found.'), 'check-circle');
    foreach ($pairs as $p) {
        echo '<div class="border-bottom py-2 d-flex flex-wrap justify-content-between gap-2"><span>' . e($p['last_name'] . ' ' . $p['first_name']) . ': <a href="' . e(url('sms/students', ['a' => 'view', 'id' => $p['aid']])) . '">' . e($p['ano']) . '</a> (' . e(fdate($p['adob'])) . ') ↔ <a href="' . e(url('sms/students', ['a' => 'view', 'id' => $p['bid']])) . '">' . e($p['bno']) . '</a> (' . e(fdate($p['bdob'])) . ')</span>';
        echo post_button(url('sms/students', ['a' => 'merge']), e(t('Keep first, merge second')), 'btn-sm btn-outline-primary', t('Merge these records? History of the second record moves to the first.'), ['keep' => $p['aid'], 'dup' => $p['bid']]) . '</div>';
    }
    echo '</div></div>';
    sms_layout_end();
    exit;
}

if ($a === 'promote') {
    require_perm('students.manage');
    $from = int_in('from');
    sms_layout_start(t('End-of-year promotion'));
    echo '<form class="row g-2 mb-3" action="index.php"><input type="hidden" name="r" value="sms/students"><input type="hidden" name="a" value="promote"><div class="col-md-4"><select class="form-select" name="from" onchange="this.form.submit()">' . sel(classes_list(), $from, true, t('Choose class')) . '</select></div></form>';
    if ($from) {
        tfind('classes', $from);
        $sts = all("SELECT s.*, (SELECT average FROM report_cards rc WHERE rc.student_id=s.id ORDER BY generated_at DESC LIMIT 1) avg FROM students s WHERE s.school_id=? AND s.class_id=? AND s.status='active' ORDER BY s.last_name", [$sid, $from]);
        $pass = (float) school()['pass_mark'];
        echo '<form method="post" action="' . e(url('sms/students', ['a' => 'bulk_promote'])) . '" class="card shadow-sm"><div class="card-body">' . csrf_field() . '<input type="hidden" name="from" value="' . $from . '"><table class="table table-sm"><thead><tr><th></th><th>' . e(t('Student')) . '</th><th>' . e(t('Last average')) . '</th></tr></thead><tbody>';
        foreach ($sts as $s) echo '<tr><td><input type="checkbox" class="form-check-input" name="students[]" value="' . (int)$s['id'] . '"' . ($s['avg'] === null || $s['avg'] >= $pass ? ' checked' : '') . '></td><td>' . e($s['last_name'] . ' ' . $s['first_name']) . '</td><td>' . ($s['avg'] === null ? '—' : e($s['avg'])) . '</td></tr>';
        echo '</tbody></table><div class="row g-2"><div class="col-md-3"><select class="form-select" name="mode"><option value="promote">' . e(t('Promote to')) . '</option><option value="graduate">' . e(t('Graduate')) . '</option></select></div><div class="col-md-4"><select class="form-select" name="to">' . sel(classes_list(), '', true, t('Destination class')) . '</select></div><div class="col-md-3"><button class="btn btn-primary">' . e(t('Apply to selected')) . '</button></div></div><div class="small text-muted mt-2">' . e(t('Students below the pass mark are unticked by default (repeaters). History is preserved for every student.')) . '</div></div></form>';
    }
    sms_layout_end();
    exit;
}

// ---------------------------------------------------------------- List
require_perm('students.view');
$cls = int_in('class');
$status = get('status', 'active');
$qv = (string)get('q', '');
$where = 's.school_id=?';
$args = [$sid];
if ($cls) { $where .= ' AND s.class_id=?'; $args[] = $cls; }
if ($status !== 'all') { $where .= ' AND s.status=?'; $args[] = $status; }
if ($qv !== '') { $where .= ' AND (s.first_name LIKE ? OR s.last_name LIKE ? OR s.admission_no LIKE ?)'; array_push($args, "%$qv%", "%$qv%", "%$qv%"); }
if ($a === 'id_cards') {
    $one = int_in('id');
    $list = all("SELECT s.*, c.name cname FROM students s LEFT JOIN classes c ON c.id=s.class_id WHERE " . ($one ? 's.school_id=? AND s.id=?' : $where) . " ORDER BY c.name, s.last_name, s.first_name", $one ? [$sid, $one] : $args);
    if ($one && !$list) abort(404);
    $yr = one('SELECT y.name, y.end_date FROM academic_years y WHERE y.school_id=? AND y.is_current=1 LIMIT 1', [$sid]) ?: ['name' => date('Y'), 'end_date' => date('Y-07-31')];
    audit('export.student_id_cards', 'student', $one ?: null, 'success', ['count' => count($list)]);
    require_doc('id_card');
    doc_layout_start(t('Student ID cards') . ' (' . count($list) . ')');
    foreach (array_chunk($list, 5) as $chunk) {
        echo doc_page_open('cards');
        foreach ($chunk as $st) echo doc_id_card(school(), ['kind' => 'student', 'name' => $st['last_name'] . ' ' . $st['first_name'], 'number' => $st['admission_no'], 'photo' => $st['photo'],
            'lines' => [[t('Class'), $st['cname'] ?: '—'], [t('Born'), ($st['dob'] ? date('d/m/Y', strtotime($st['dob'])) : '—') . ($st['place_of_birth'] ? ', ' . $st['place_of_birth'] : '')], [t('Sex'), $st['gender'] ?: '—']],
            'year' => $yr['name'], 'valid' => date('d/m/Y', strtotime($yr['end_date'])), 'emergency' => trim(($st['emergency_contact'] ?? '') . ' ' . ($st['emergency_phone'] ?? '')), 'ref' => 'ID-' . $st['id'], 'verify' => ['student', (int)$st['id']]]);
        echo doc_page_close();
    }
    if (!$list) echo doc_page_open() . doc_header(school(), t('Student ID cards')) . empty_state(t('No students match this selection.')) . doc_page_close();
    doc_layout_end();
    exit;
}

if ($a === 'print_list') {
    $list = all("SELECT s.*, c.name cname FROM students s LEFT JOIN classes c ON c.id=s.class_id WHERE $where ORDER BY c.name, s.last_name, s.first_name", $args);
    $cname = $cls ? (string) val('SELECT name FROM classes WHERE id=?', [$cls]) : '';
    audit('export.students_list', 'class', $cls ?: null, 'success', ['count' => count($list)]);
    $m = count(array_filter($list, fn($r) => $r['gender'] === 'M')); $f = count(array_filter($list, fn($r) => $r['gender'] === 'F'));
    require_doc('students_list');
    doc_layout_start(t('Class list') . ($cname ? ' — ' . $cname : ''));
    echo doc_page_open() . doc_header(school(), $cname ? t('Class list') . ' — ' . $cname : t('Class list for all students'), t('Academic year') . ' ' . (string) val('SELECT y.name FROM academic_years y JOIN terms t ON t.academic_year_id=y.id WHERE t.school_id=? AND t.is_current=1 LIMIT 1', [$sid]));
    echo '<div class="doc-kpis" style="--n:3"><div class="doc-kpi hl"><b>' . count($list) . '</b><span>' . e(t('Students')) . '</span></div><div class="doc-kpi"><b>' . $m . '</b><span>' . e(t('Boys')) . '</span></div><div class="doc-kpi"><b>' . $f . '</b><span>' . e(t('Girls')) . '</span></div></div>';
    echo '<table class="doc-table compact"><thead><tr><th style="width:36px">No</th><th class="l">' . e(t('Name')) . '</th><th>' . e(t('Matricule')) . '</th>' . ($cls ? '' : '<th>' . e(t('Class')) . '</th>') . '<th>' . e(t('Date of birth')) . '</th><th class="l">' . e(t('Place of birth')) . '</th><th>' . e(t('Sex')) . '</th></tr></thead><tbody>';
    foreach ($list as $i => $r) echo '<tr><td>' . ($i + 1) . '</td><td class="l strong">' . e(mb_strtoupper($r['last_name']) . ' ' . $r['first_name']) . '</td><td>' . e($r['admission_no']) . '</td>' . ($cls ? '' : '<td>' . e($r['cname']) . '</td>') . '<td>' . e($r['dob'] ? date('d/m/Y', strtotime($r['dob'])) : '—') . '</td><td class="l">' . e(mb_strtoupper((string)$r['place_of_birth']) ?: '—') . '</td><td class="strong">' . e($r['gender'] ?: '—') . '</td></tr>';
    if (!$list) echo '<tr><td colspan="7">' . e(t('No students match this selection.')) . '</td></tr>';
    echo '</tbody><tfoot><tr><td colspan="' . ($cls ? 6 : 7) . '" class="l">' . e(t('Total')) . ': ' . count($list) . ' ' . e(t('student(s) listed')) . '</td></tr></tfoot></table>';
    echo doc_signatures([t('Class master'), t('Principal')]) . doc_footer($cname ?: 'ALL') . doc_page_close();
    doc_layout_end();
    exit;
}

[$off, $lim, $page] = pager(30);
$total = (int) val("SELECT COUNT(*) FROM students s WHERE $where", $args);
$rows = all("SELECT s.*, c.name cname, (SELECT COUNT(*) FROM student_guardians g WHERE g.student_id=s.id AND g.verified=1) gcount FROM students s LEFT JOIN classes c ON c.id=s.class_id WHERE $where ORDER BY c.name, s.last_name, s.first_name LIMIT $lim OFFSET $off", $args);
sms_layout_start(role() === 'owner' ? t('Enrollment') : t('Students'), $total . ' ' . t('records'));
?>
<div class="d-flex flex-wrap gap-2 mb-3">
  <form class="d-flex flex-wrap gap-2 me-auto" action="index.php"><input type="hidden" name="r" value="sms/students">
    <input class="form-control form-control-sm" style="width:200px" name="q" value="<?= e($qv) ?>" placeholder="<?= e(t('Name or admission no')) ?>">
    <select class="form-select form-select-sm" style="width:160px" name="class"><?= sel(classes_list(), $cls, true, t('All classes')) ?></select>
    <select class="form-select form-select-sm" style="width:140px" name="status"><?= sel(['active' => t('Active'), 'withdrawn' => t('Withdrawn'), 'transferred' => t('Transferred'), 'graduated' => t('Graduated'), 'all' => t('All')], $status, false) ?></select>
    <button class="btn btn-sm btn-outline-primary"><?= e(t('Filter')) ?></button>
  </form>
  <?php if (can('students.manage')): ?>
    <a class="btn btn-sm btn-primary" href="<?= e(url('sms/students', ['a' => 'form'])) ?>"><i class="bi bi-plus-lg"></i> <?= e(t('Add student')) ?></a>
    <div class="dropdown"><button class="btn btn-sm btn-light dropdown-toggle" data-bs-toggle="dropdown"><?= e(t('More')) ?></button><ul class="dropdown-menu dropdown-menu-end">
      <li><a class="dropdown-item" href="<?= e(url('sms/students', ['a' => 'promote'])) ?>"><?= e(t('End-of-year promotion')) ?></a></li>
      <li><a class="dropdown-item" href="<?= e(url('sms/students', ['a' => 'duplicates'])) ?>"><?= e(t('Find duplicates')) ?></a></li>
      <li><a class="dropdown-item" href="<?= e(url('sms/students', ['a' => 'guardians'])) ?>"><?= e(t('Verify parent links')) ?></a></li>
      <li><a class="dropdown-item" href="#" data-bs-toggle="modal" data-bs-target="#imp"><?= e(t('Import CSV')) ?></a></li>
    </ul></div>
  <?php endif; ?>
  <a class="btn btn-sm btn-light" target="_blank" href="<?= e(url('sms/students', ['a' => 'print_list', 'class' => $cls ?: null, 'status' => $status, 'q' => $qv ?: null])) ?>"><i class="bi bi-printer"></i> <?= e(t('Print list')) ?></a>
  <a class="btn btn-sm btn-light" target="_blank" href="<?= e(url('sms/students', ['a' => 'id_cards', 'class' => $cls ?: null, 'status' => $status, 'q' => $qv ?: null])) ?>"><i class="bi bi-person-badge"></i> <?= e(t('ID cards')) ?></a>
  <a class="btn btn-sm btn-light" href="<?= e(url('sms/students', ['a' => 'export'])) ?>"><i class="bi bi-download"></i> CSV</a>
</div>
<div class="card shadow-sm"><div class="table-responsive"><table class="table table-hover align-middle mb-0">
<thead><tr><th><?= e(t('Student')) ?></th><th><?= e(t('Admission no')) ?></th><th><?= e(t('Class')) ?></th><th><?= e(t('Gender')) ?></th><th><?= e(t('Guardians')) ?></th><th><?= e(t('Status')) ?></th></tr></thead><tbody>
<?php foreach ($rows as $r): ?>
<tr><td><a class="d-flex align-items-center gap-2 text-decoration-none" href="<?= e(url('sms/students', ['a' => 'view', 'id' => $r['id']])) ?>"><?= avatar($r['photo'], $r['first_name'] . ' ' . $r['last_name'], 30) ?><?= e($r['last_name'] . ' ' . $r['first_name']) ?></a></td><td><?= e($r['admission_no']) ?></td><td><?= e($r['cname']) ?></td><td><?= e($r['gender']) ?></td><td><?= (int)$r['gcount'] ?></td><td><?= badge($r['status']) ?></td></tr>
<?php endforeach; if (!$rows): ?><tr><td colspan="6"><?= empty_state(t('No students match.')) ?></td></tr><?php endif; ?>
</tbody></table></div></div>
<?= pager_links($total, $lim, $page) ?>
<div class="modal fade" id="imp" tabindex="-1"><div class="modal-dialog"><form class="modal-content" method="post" enctype="multipart/form-data" action="<?= e(url('sms/students', ['a' => 'import'])) ?>"><?= csrf_field() ?>
  <div class="modal-header"><h5 class="modal-title"><?= e(t('Import students from CSV')) ?></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body"><p class="small"><?= e(t('Columns:')) ?> <code>first_name,last_name,gender,dob,class,phone,guardian_name,guardian_email,guardian_phone</code></p><input type="file" class="form-control" name="csv" accept=".csv" required></div>
  <div class="modal-footer"><button class="btn btn-primary"><?= e(t('Import')) ?></button></div></form></div></div>
<?php sms_layout_end();
