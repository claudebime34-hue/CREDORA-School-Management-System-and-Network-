<?php
/** Staff, user accounts, roles, permission grants, teacher assignments, availability (SMS-FR-002, 020..023). */
require_sms();
$a = action();
$sid = sid();

if (is_post()) {
    csrf_check();
    if ($a === 'save') {
        require_perm('staff.manage');
        $id = int_in('id');
        $email = strtolower((string)post('email'));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !post('name')) { flash('error', t('Name and a valid email are required.')); back(); }
        $roles = array_values(array_intersect((array)($_POST['roles'] ?? []), SMS_ROLES));
        if (!$roles) { flash('error', t('Choose at least one role.')); back(); }
        if (val('SELECT 1 FROM users WHERE school_id=? AND email=? AND id<>?', [$sid, $email, $id])) { field_error('email', t('Another account in this school uses that email.')); back(); }
        $tmp = null;
        try {
        $id = tx(function () use ($id, $email, $roles, $sid, &$tmp) {
            $u = ['name' => post('name'), 'email' => $email, 'phone' => post('phone')];
            if ($id) {
                tfind('users', $id);
                $before = sms_roles_for($id);
                update('users', $u, 'id=? AND school_id=?', [$id, $sid]);
                if ($before != $roles || array_diff($before, $roles) || array_diff($roles, $before)) {
                    if ($id === uid() && in_array('admin', $before, true) && !in_array('admin', $roles, true)) throw new RuntimeException(t('You cannot remove your own administrator role.'));
                    q('DELETE FROM user_roles WHERE user_id=?', [$id]);
                    foreach ($roles as $r) insert('user_roles', ['user_id' => $id, 'role' => $r]);
                    bump_epoch($id); // privilege change => sessions re-validated (SRS 14.1)
                    audit('users.role_change', 'user', $id, 'success', ['from' => $before, 'to' => $roles]);
                    if (!in_array('teacher', $roles, true)) q("UPDATE sso_grants SET status='revoked', revoked_at=NOW(), revoked_by=? WHERE user_id=? AND status='active'", [uid(), $id]);
                }
            } else {
                $tmp = 'Edv' . random_int(100000, 999999) . 'x';
                $u['school_id'] = $sid;
                $u['password_hash'] = hash_password($tmp);
                $id = insert('users', $u);
                foreach ($roles as $r) insert('user_roles', ['user_id' => $id, 'role' => $r]);
                audit('users.create', 'user', $id, 'success', ['roles' => $roles]);
            }
            $sp = ['staff_no' => post('staff_no'), 'position' => post('position'), 'department' => post('department'), 'qualifications' => post('qualifications'), 'specialties' => post('specialties'),
                'employment_status' => in_array(post('employment_status'), ['permanent', 'contract', 'part_time', 'volunteer', 'left'], true) ? post('employment_status') : 'permanent',
                'hire_date' => post('hire_date') ?: null, 'base_salary' => (int)post('base_salary'), 'max_periods_day' => max(1, min(12, (int)post('max_periods_day', 6))), 'address' => post('address')];
            if (array_diff($roles, ['parent'])) {
                if (val('SELECT 1 FROM staff_profiles WHERE user_id=?', [$id])) update('staff_profiles', $sp, 'user_id=?', [$id]);
                else insert('staff_profiles', $sp + ['school_id' => $sid, 'user_id' => $id]);
            }
            return $id;
        });
        } catch (RuntimeException $e) { flash('error', $e->getMessage()); back(); }
        if ($tmp) send_email($email, t('Your CREDORA staff account'), t('Welcome to :s on CREDORA.', ['s' => school()['name']]) . "\n" . t('Email') . ": $email\n" . t('Temporary password') . ": $tmp\n" . base_url(url('sms/auth')));
        flash('success', $tmp ? t('Account created. Login details were emailed.') : t('Saved.'));
        redirect(url('sms/staff', ['a' => 'view', 'id' => $id]));
    }
    if ($a === 'status') {
        require_perm('users.manage');
        $u = tfind('users', int_in('id'));
        if ((int)$u['id'] === uid()) { flash('error', t('You cannot suspend yourself.')); back(); }
        $to = $u['status'] === 'active' ? 'suspended' : 'active';
        update('users', ['status' => $to], 'id=?', [$u['id']]);
        bump_epoch((int)$u['id']);
        if ($to === 'suspended') q("UPDATE sso_grants SET status='suspended' WHERE user_id=? AND status='active'", [$u['id']]);
        audit('users.' . ($to === 'active' ? 'activate' : 'suspend'), 'user', $u['id']);
        flash('success', t('Account :s.', ['s' => t($to)]));
        back();
    }
    if ($a === 'reset_password') {
        require_perm('users.manage');
        $u = tfind('users', int_in('id'));
        create_reset('sms', (int)$u['id'], $u['email']);
        audit('users.reset_link_sent', 'user', $u['id']);
        flash('success', t('A reset link was sent to :e.', ['e' => $u['email']]));
        back();
    }
    if ($a === 'grant') {
        require_perm('users.manage');
        $u = tfind('users', int_in('id'));
        $perm = (string)post('perm');
        if (!array_key_exists($perm, permission_matrix())) abort(400);
        if (post('revoke')) q('DELETE FROM user_permissions WHERE user_id=? AND perm=?', [$u['id'], $perm]);
        else q('INSERT IGNORE INTO user_permissions (user_id, perm, granted_by) VALUES (?,?,?)', [$u['id'], $perm, uid()]);
        bump_epoch((int)$u['id']);
        audit(post('revoke') ? 'users.permission_revoked' : 'users.permission_granted', 'user', $u['id'], 'success', ['perm' => $perm]);
        flash('success', t('Permissions updated.'));
        back();
    }
    if ($a === 'assign') {
        require_perm('staff.manage');
        $t = tfind('users', int_in('teacher_id'));
        $cls = tfind('classes', int_in('class_id'));
        $sub = tfind('subjects', int_in('subject_id'));
        if (!in_array('teacher', sms_roles_for((int)$t['id']), true)) { flash('error', t('This user does not have the Teacher role.')); back(); }
        // Validate against academic structure (SMS-FR-022)
        if (!val('SELECT 1 FROM class_subjects WHERE class_id=? AND subject_id=?', [$cls['id'], $sub['id']])) { flash('error', t(':s is not part of the :c curriculum. Add it under Academic Setup → Curriculum first.', ['s' => $sub['name'], 'c' => $cls['name']])); back(); }
        $start = post('start_date') ?: date('Y-m-d');
        // Shared subject: several teachers teach different parts of one subject in one class, each with their own periods
        $share = (bool) post('share');
        $periods = int_in('periods') ?: null;
        $part = mb_substr(trim((string)post('part')), 0, 80) ?: null;
        $ppw = (int) val('SELECT periods_per_week FROM class_subjects WHERE class_id=? AND subject_id=?', [$cls['id'], $sub['id']]);
        if ($share) {
            if (!$periods || $periods >= $ppw) { field_error('periods', t('Give this teacher’s share in periods a week: fewer than the :n periods of :s.', ['n' => $ppw, 's' => $sub['name']])); back(); }
            $others = (int) val('SELECT COALESCE(SUM(periods),0) FROM teacher_assignments WHERE school_id=? AND class_id=? AND subject_id=? AND teacher_id<>? AND (end_date IS NULL OR end_date>=CURDATE())', [$sid, $cls['id'], $sub['id'], $t['id']]);
            if ($others + $periods > $ppw) { field_error('periods', t('The shares would add up to :m periods, but :s has :n a week in :c.', ['m' => $others + $periods, 's' => $sub['name'], 'n' => $ppw, 'c' => $cls['name']])); back(); }
            $prev = [];
        } else {
            // End any current assignment of another teacher for the same class/subject (date-stamped history, SMS-FR-023)
            $prev = all('SELECT * FROM teacher_assignments WHERE school_id=? AND class_id=? AND subject_id=? AND (end_date IS NULL OR end_date >= ?) AND teacher_id<>?', [$sid, $cls['id'], $sub['id'], $start, $t['id']]);
            foreach ($prev as $p) update('teacher_assignments', ['end_date' => date('Y-m-d', strtotime($start . ' -1 day'))], 'id=?', [$p['id']]);
            $periods = null;
        }
        $mine = one('SELECT id FROM teacher_assignments WHERE school_id=? AND teacher_id=? AND class_id=? AND subject_id=? AND (end_date IS NULL OR end_date>=CURDATE())', [$sid, $t['id'], $cls['id'], $sub['id']]);
        if ($mine) update('teacher_assignments', ['periods' => $periods, 'part' => $share ? $part : null], 'id=?', [$mine['id']]);
        else {
            $id = insert('teacher_assignments', ['school_id' => $sid, 'teacher_id' => $t['id'], 'class_id' => $cls['id'], 'subject_id' => $sub['id'], 'start_date' => $start, 'created_by' => uid(), 'periods' => $periods, 'part' => $share ? $part : null]);
            audit('assignments.create', 'teacher_assignment', $id, 'success', ['ended' => array_column($prev, 'id'), 'shared' => $share]);
        }
        flash('success', t('Assignment saved.') . ($prev ? ' ' . t('Previous teacher’s assignment was end-dated.') : '') . ($share ? ' ' . t('The subject is shared: :n period(s) a week for this teacher.', ['n' => $periods]) : ''));
        back();
    }
    if ($a === 'end_assign') {
        require_perm('staff.manage');
        $as = tfind('teacher_assignments', int_in('aid'));
        update('teacher_assignments', ['end_date' => date('Y-m-d')], 'id=?', [$as['id']]);
        audit('assignments.end', 'teacher_assignment', $as['id']);
        flash('success', t('Assignment ended (history kept).'));
        back();
    }
    if ($a === 'availability') {
        require_perm('staff.manage');
        $t = tfind('users', int_in('id'));
        q('DELETE FROM teacher_unavailability WHERE teacher_id=? AND school_id=?', [$t['id'], $sid]);
        $valid = array_column(tt_teaching_periods($sid), 'id');
        foreach ((array)($_POST['off'] ?? []) as $k) {
            [$d, $p] = array_map('intval', explode('-', (string)$k) + [0, 0]);
            if ($d >= 1 && $d <= 7 && in_array($p, array_map('intval', $valid), true)) insert('teacher_unavailability', ['school_id' => $sid, 'teacher_id' => $t['id'], 'day' => $d, 'period_id' => $p]);
        }
        audit('staff.availability', 'user', $t['id']);
        flash('success', t('Availability saved.'));
        back();
    }
}

if ($a === 'form') {
    require_perm('staff.manage');
    $id = int_in('id');
    $u = $id ? tfind('users', $id) : [];
    $sp = $id ? (one('SELECT * FROM staff_profiles WHERE user_id=?', [$id]) ?? []) : [];
    $roles = $id ? sms_roles_for($id) : ['teacher'];
    sms_layout_start($id ? t('Edit staff member') : t('Add staff member'));
    $v = fn($arr, $k) => e($arr[$k] ?? '');
    ?>
    <form method="post" action="<?= e(url('sms/staff', ['a' => 'save'])) ?>" class="card shadow-sm"><div class="card-body row g-3"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$id ?>">
      <div class="col-md-4"><label class="form-label"><?= e(t('Full name')) ?> *</label><input class="form-control" name="name" required value="<?= $v($u, 'name') ?>"></div>
      <div class="col-md-4"><label class="form-label"><?= e(t('Email')) ?> *</label><input class="form-control" type="email" name="email" required value="<?= $v($u, 'email') ?>"></div>
      <div class="col-md-4"><label class="form-label"><?= e(t('Phone')) ?></label><input class="form-control" name="phone" value="<?= $v($u, 'phone') ?>"></div>
      <div class="col-12"><label class="form-label d-block"><?= e(t('Roles')) ?> *</label>
        <?php foreach (SMS_ROLES as $r): ?><div class="form-check form-check-inline"><input class="form-check-input" type="checkbox" name="roles[]" value="<?= $r ?>" id="r<?= $r ?>"<?= in_array($r, $roles, true) ? ' checked' : '' ?>><label class="form-check-label" for="r<?= $r ?>"><?= e(role_label($r)) ?></label></div><?php endforeach; ?>
        <div class="form-text"><?= e(t('Roles are independent per school. Changing roles signs the user out of active sessions.')) ?></div></div>
      <div class="col-md-3"><label class="form-label"><?= e(t('Staff number')) ?></label><input class="form-control" name="staff_no" value="<?= $v($sp, 'staff_no') ?>"></div>
      <div class="col-md-3"><label class="form-label"><?= e(t('Position')) ?></label><input class="form-control" name="position" value="<?= $v($sp, 'position') ?>"></div>
      <div class="col-md-3"><label class="form-label"><?= e(t('Department')) ?></label><input class="form-control" name="department" value="<?= $v($sp, 'department') ?>"></div>
      <div class="col-md-3"><label class="form-label"><?= e(t('Employment status')) ?></label><select class="form-select" name="employment_status"><?= sel(['permanent' => t('Permanent'), 'contract' => t('Contract'), 'part_time' => t('Part time'), 'volunteer' => t('Volunteer'), 'left' => t('Left')], $sp['employment_status'] ?? 'permanent', false) ?></select></div>
      <div class="col-md-6"><label class="form-label"><?= e(t('Qualifications')) ?></label><textarea class="form-control" name="qualifications" rows="2"><?= $v($sp, 'qualifications') ?></textarea></div>
      <div class="col-md-6"><label class="form-label"><?= e(t('Subject specialties')) ?></label><textarea class="form-control" name="specialties" rows="2"><?= $v($sp, 'specialties') ?></textarea></div>
      <div class="col-md-3"><label class="form-label"><?= e(t('Hire date')) ?></label><input class="form-control" type="date" name="hire_date" value="<?= $v($sp, 'hire_date') ?>"></div>
      <div class="col-md-3"><label class="form-label"><?= e(t('Base salary (XAF)')) ?></label><input class="form-control" type="number" name="base_salary" value="<?= $v($sp, 'base_salary') ?>"></div>
      <div class="col-md-3"><label class="form-label"><?= e(t('Max periods per day')) ?></label><input class="form-control" type="number" name="max_periods_day" min="1" max="12" value="<?= $v($sp, 'max_periods_day') ?: 6 ?>"></div>
      <div class="col-md-3"><label class="form-label"><?= e(t('Address')) ?></label><input class="form-control" name="address" value="<?= $v($sp, 'address') ?>"></div>
      <div class="col-12"><button class="btn btn-primary"><?= e(t('Save')) ?></button> <a class="btn btn-light" href="<?= e(url('sms/staff')) ?>"><?= e(t('Cancel')) ?></a></div>
    </div></form>
    <?php
    sms_layout_end();
    exit;
}

if ($a === 'view') {
    require_perm('staff.view');
    $u = tfind('users', int_in('id'));
    $sp = one('SELECT * FROM staff_profiles WHERE user_id=?', [$u['id']]) ?? [];
    $roles = sms_roles_for((int)$u['id']);
    sms_layout_start($u['name'], implode(' · ', array_map('role_label', $roles)));
    echo '<div class="d-flex gap-2 mb-3">' . badge($u['status']);
    if (can('staff.manage')) echo ' <a class="btn btn-sm btn-outline-primary ms-auto" href="' . e(url('sms/staff', ['a' => 'form', 'id' => $u['id']])) . '"><i class="bi bi-pencil"></i> ' . e(t('Edit')) . '</a>';
    if (can('users.manage')) {
        echo ' ' . post_button(url('sms/staff', ['a' => 'status']), e($u['status'] === 'active' ? t('Suspend') : t('Activate')), 'btn-sm btn-outline-' . ($u['status'] === 'active' ? 'danger' : 'success'), t('Are you sure?'), ['id' => $u['id']]);
        echo ' ' . post_button(url('sms/staff', ['a' => 'reset_password']), e(t('Send reset link')), 'btn-sm btn-light', '', ['id' => $u['id']]);
    }
    echo '</div><div class="row g-3"><div class="col-lg-5"><div class="card shadow-sm"><div class="card-body"><dl class="row mb-0 small">';
    foreach (['Email' => $u['email'], 'Phone' => $u['phone'], 'Staff number' => $sp['staff_no'] ?? '', 'Position' => $sp['position'] ?? '', 'Department' => $sp['department'] ?? '', 'Employment status' => t(ucfirst(str_replace('_', ' ', $sp['employment_status'] ?? ''))), 'Hire date' => fdate($sp['hire_date'] ?? null), 'Qualifications' => $sp['qualifications'] ?? '', 'Subject specialties' => $sp['specialties'] ?? '', 'Last login' => fdate($u['last_login'], true)] as $k => $v) echo '<dt class="col-5">' . e(t($k)) . '</dt><dd class="col-7">' . e($v ?: '—') . '</dd>';
    echo '</dl></div></div>';
    if (can('users.manage')) {
        $grants = user_grants((int)$u['id']);
        echo '<div class="card shadow-sm mt-3"><div class="card-body"><h2 class="h6">' . e(t('Additional permission grants')) . '</h2><p class="small text-muted">' . e(t('Grant individual permissions beyond the user’s roles (for example, finance editing for an owner). Every change is audited.')) . '</p>';
        foreach ($grants as $g) echo '<span class="chip">' . e($g) . ' ' . post_button(url('sms/staff', ['a' => 'grant']), '×', 'btn-link btn-sm p-0 text-danger', '', ['id' => $u['id'], 'perm' => $g, 'revoke' => 1]) . '</span>';
        echo '<form method="post" action="' . e(url('sms/staff', ['a' => 'grant'])) . '" class="d-flex gap-2 mt-2">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$u['id'] . '"><select class="form-select form-select-sm" name="perm">' . sel(array_combine(array_keys(permission_matrix()), array_keys(permission_matrix())), '', false) . '</select><button class="btn btn-sm btn-outline-primary">' . e(t('Grant')) . '</button></form></div></div>';
    }
    echo '</div><div class="col-lg-7">';
    if (in_array('teacher', $roles, true)) {
        $as = all('SELECT ta.*, c.name cname, s.name sname FROM teacher_assignments ta JOIN classes c ON c.id=ta.class_id JOIN subjects s ON s.id=ta.subject_id WHERE ta.teacher_id=? AND ta.school_id=? ORDER BY (ta.end_date IS NULL) DESC, ta.start_date DESC', [$u['id'], $sid]);
        echo '<div class="card shadow-sm"><div class="card-body"><h2 class="h6">' . e(t('Teaching assignments')) . '</h2><table class="table table-sm"><thead><tr><th>' . e(t('Class')) . '</th><th>' . e(t('Subject')) . '</th><th>' . e(t('From')) . '</th><th>' . e(t('To')) . '</th><th></th></tr></thead><tbody>';
        foreach ($as as $x) echo '<tr class="' . ($x['end_date'] && $x['end_date'] < date('Y-m-d') ? 'text-muted' : '') . '"><td>' . e($x['cname']) . '</td><td>' . e($x['sname']) . ($x['periods'] ? '<div class="x-small text-muted">' . e(t('Shared: :n period(s) a week', ['n' => $x['periods']])) . ($x['part'] ? ' · ' . e($x['part']) : '') . '</div>' : '') . '</td><td>' . e(fdate($x['start_date'])) . '</td><td>' . e($x['end_date'] ? fdate($x['end_date']) : t('current')) . '</td><td class="text-end">' . (!$x['end_date'] && can('staff.manage') ? post_button(url('sms/staff', ['a' => 'end_assign']), e(t('End')), 'btn-sm btn-light', t('End this assignment today?'), ['aid' => $x['id']]) : '') . '</td></tr>';
        echo '</tbody></table>';
        if (can('staff.manage')) echo '<form method="post" action="' . e(url('sms/staff', ['a' => 'assign'])) . '" class="row g-2">' . csrf_field() . '<input type="hidden" name="teacher_id" value="' . (int)$u['id'] . '"><div class="col-md-4"><select class="form-select form-select-sm" name="class_id" required>' . sel(classes_list(), '', true, t('Class')) . '</select></div><div class="col-md-4"><select class="form-select form-select-sm" name="subject_id" required>' . sel(subjects_list(), '', true, t('Subject')) . '</select></div><div class="col-md-2"><input class="form-control form-control-sm" type="date" name="start_date" value="' . date('Y-m-d') . '"></div><div class="col-md-2"><button class="btn btn-sm btn-primary w-100">' . e(t('Assign')) . '</button></div>'
            . '<div class="col-12"><details><summary class="small text-primary">' . e(t('Share the subject with another teacher (different parts)')) . '</summary><div class="row g-2 mt-1 align-items-start"><div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" name="share" value="1" id="share-' . (int)$u['id'] . '"><label class="form-check-label small" for="share-' . (int)$u['id'] . '">' . e(t('Keep the current teacher; this teacher takes part of the subject')) . '</label></div></div><div class="col-6 col-md-5"><input class="form-control form-control-sm" type="number" name="periods" min="1" max="20" placeholder="' . e(t('Periods a week')) . '"></div><div class="col-6 col-md-7"><input class="form-control form-control-sm" name="part" maxlength="80" placeholder="' . e(t('Part, e.g. Organic chemistry')) . '"></div></div></details></div></form>';
        echo '</div></div>';
        // Availability grid
        $periods = tt_teaching_periods($sid);
        $days = tt_all_days($sid);
        $off = [];
        foreach (all('SELECT day, period_id FROM teacher_unavailability WHERE teacher_id=?', [$u['id']]) as $x) $off[$x['day'] . '-' . $x['period_id']] = true;
        echo '<div class="card shadow-sm mt-3"><div class="card-body"><h2 class="h6">' . e(t('Availability (tick periods when NOT available)')) . '</h2><form method="post" action="' . e(url('sms/staff', ['a' => 'availability'])) . '">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$u['id'] . '"><div class="table-responsive"><table class="table table-sm text-center"><thead><tr><th></th>';
        foreach ($days as $d) echo '<th>' . e(mb_substr(day_name($d), 0, 3)) . '</th>';
        echo '</tr></thead><tbody>';
        foreach ($periods as $p) {
            echo '<tr><th class="text-start small">' . e($p['name']) . ' <span class="text-muted">' . e(substr($p['start_time'], 0, 5)) . '</span></th>';
            foreach ($days as $d) echo '<td><input class="form-check-input" type="checkbox" name="off[]" value="' . $d . '-' . $p['id'] . '"' . (isset($off[$d . '-' . $p['id']]) ? ' checked' : '') . (can('staff.manage') ? '' : ' disabled') . ' aria-label="' . e(day_name($d) . ' ' . $p['name']) . '"></td>';
            echo '</tr>';
        }
        echo '</tbody></table></div>' . (can('staff.manage') ? '<button class="btn btn-sm btn-primary">' . e(t('Save availability')) . '</button>' : '') . '</form></div></div>';
    }
    echo '</div></div>';
    sms_layout_end();
    exit;
}

// List
require_perm('staff.view');
$roleF = get('role', 'staff');
$where = 'u.school_id=?';
$args = [$sid];
if ($roleF === 'staff') $where .= " AND EXISTS (SELECT 1 FROM user_roles r WHERE r.user_id=u.id AND r.role IN ('admin','owner','finance','teacher'))";
elseif (in_array($roleF, SMS_ROLES, true)) { $where .= ' AND EXISTS (SELECT 1 FROM user_roles r WHERE r.user_id=u.id AND r.role=?)'; $args[] = $roleF; }
if ($qv = get('q')) { $where .= ' AND (u.name LIKE ? OR u.email LIKE ?)'; $args[] = "%$qv%"; $args[] = "%$qv%"; }
$rows = all("SELECT u.*, sp.position, sp.employment_status, (SELECT GROUP_CONCAT(role) FROM user_roles r WHERE r.user_id=u.id) roles,
    (SELECT COUNT(*) FROM teacher_assignments ta WHERE ta.teacher_id=u.id AND (ta.end_date IS NULL OR ta.end_date>=CURDATE())) n_assign
    FROM users u LEFT JOIN staff_profiles sp ON sp.user_id=u.id WHERE $where ORDER BY u.name LIMIT 300", $args);
if ($a === 'id_cards') {
    $one = int_in('id');
    $list = $one ? all('SELECT u.*, sp.position, sp.staff_no FROM users u LEFT JOIN staff_profiles sp ON sp.user_id=u.id WHERE u.school_id=? AND u.id=?', [$sid, $one]) : array_values(array_filter($rows, fn($r) => array_intersect(explode(',', (string)$r['roles']), ['admin', 'owner', 'finance', 'teacher'])));
    if ($one && !$list) abort(404);
    $nos = pairs('SELECT user_id, staff_no FROM staff_profiles WHERE school_id=?', [$sid]);
    $yr = one('SELECT y.name, y.end_date FROM academic_years y WHERE y.school_id=? AND y.is_current=1 LIMIT 1', [$sid]) ?: ['name' => date('Y'), 'end_date' => date('Y-07-31')];
    $subj = pairs("SELECT ta.teacher_id, GROUP_CONCAT(DISTINCT sb.name ORDER BY sb.name SEPARATOR ', ') FROM teacher_assignments ta JOIN subjects sb ON sb.id=ta.subject_id WHERE ta.school_id=? AND (ta.end_date IS NULL OR ta.end_date>=CURDATE()) GROUP BY ta.teacher_id", [$sid]);
    audit('export.staff_id_cards', 'user', $one ?: null, 'success', ['count' => count($list)]);
    require_doc('id_card');
    doc_layout_start(t('Staff ID cards') . ' (' . count($list) . ')');
    foreach (array_chunk($list, 5) as $chunk) {
        echo doc_page_open('cards');
        foreach ($chunk as $u) echo doc_id_card(school(), ['kind' => 'staff', 'name' => $u['name'], 'number' => $nos[$u['id']] ?? ('STF-' . $u['id']), 'photo' => null,
            'lines' => [[t('Position'), $u['position'] ?: '—'], [t('Subjects'), $subj[$u['id']] ?? '—'], [t('Phone'), $u['phone'] ?: '—']],
            'year' => $yr['name'], 'valid' => date('d/m/Y', strtotime($yr['end_date'])), 'emergency' => '', 'ref' => 'STAFF-' . $u['id'], 'verify' => ['staff', (int)$u['id']]]);
        echo doc_page_close();
    }
    doc_layout_end();
    exit;
}

if ($a === 'print_list') {
    $subj = pairs("SELECT ta.teacher_id, GROUP_CONCAT(DISTINCT sb.name ORDER BY sb.name SEPARATOR ', ') FROM teacher_assignments ta JOIN subjects sb ON sb.id=ta.subject_id WHERE ta.school_id=? AND (ta.end_date IS NULL OR ta.end_date>=CURDATE()) GROUP BY ta.teacher_id", [$sid]);
    $year = (string) val('SELECT y.name FROM academic_years y JOIN terms t ON t.academic_year_id=y.id WHERE t.school_id=? AND t.is_current=1 LIMIT 1', [$sid]);
    $title = $roleF === 'teacher' ? t('Teachers list') : t('Staff list');
    audit('export.staff_list', 'school', $sid, 'success', ['count' => count($rows)]);
    require_doc('staff_list');
    doc_layout_start($title);
    echo doc_page_open() . doc_header(school(), $title, t('Academic year') . ' ' . $year);
    echo '<table class="doc-table"><thead><tr><th style="width:34px">#</th><th class="l">' . e(t('Name')) . '</th><th class="l">' . e(t('Position')) . '</th><th>' . e(t('Contact')) . '</th><th class="l">' . e(t('Subjects / specialization')) . '</th></tr></thead><tbody>';
    foreach ($rows as $i => $r) echo '<tr><td>' . ($i + 1) . '</td><td class="l strong">' . e($r['name']) . '<div class="x-small text-muted fw-normal">' . e($r['email']) . '</div></td><td class="l">' . e($r['position'] ?: implode(', ', array_map('role_label', array_filter(explode(',', (string)$r['roles']))))) . '</td><td>' . e($r['phone'] ?: '—') . '</td><td class="l">' . e($subj[$r['id']] ?? '—') . '</td></tr>';
    echo '</tbody><tfoot><tr><td colspan="5" class="l">' . e(t('Total')) . ': ' . count($rows) . '</td></tr></tfoot></table>';
    echo doc_signatures([t('Principal')]) . doc_footer('STAFF') . doc_page_close();
    doc_layout_end();
    exit;
}
sms_layout_start(role() === 'owner' ? t('Staff Overview') : t('Staff'));
if (role() === 'owner') {
    $byRole = pairs("SELECT r.role, COUNT(*) FROM user_roles r JOIN users u ON u.id=r.user_id WHERE u.school_id=? AND u.status='active' GROUP BY r.role", [$sid]);
    echo '<div class="row g-3 mb-3">' . stat_tile(t('Teachers'), $byRole['teacher'] ?? 0, 'person-video3') . stat_tile(t('Administrators'), $byRole['admin'] ?? 0, 'person-gear', 'info') . stat_tile(t('Finance staff'), $byRole['finance'] ?? 0, 'cash', 'success') . stat_tile(t('Pending leave requests'), (int)val("SELECT COUNT(*) FROM leave_requests WHERE school_id=? AND status='pending'", [$sid]), 'calendar-x', 'warning') . '</div>';
}
?>
<div class="d-flex flex-wrap gap-2 mb-3">
  <form class="d-flex gap-2 me-auto" action="index.php"><input type="hidden" name="r" value="sms/staff">
    <input class="form-control form-control-sm" name="q" value="<?= e(get('q', '')) ?>" placeholder="<?= e(t('Search')) ?>">
    <select class="form-select form-select-sm" name="role" onchange="this.form.submit()"><?= sel(['staff' => t('All staff'), 'admin' => role_label('admin'), 'owner' => role_label('owner'), 'finance' => role_label('finance'), 'teacher' => role_label('teacher'), 'parent' => t('Parents'), 'all' => t('All accounts')], $roleF, false) ?></select>
  </form>
  <a class="btn btn-sm btn-light" target="_blank" href="<?= e(url('sms/staff', ['a' => 'print_list', 'role' => $roleF, 'q' => get('q') ?: null])) ?>"><i class="bi bi-printer"></i> <?= e(t('Print list')) ?></a>
  <a class="btn btn-sm btn-light" target="_blank" href="<?= e(url('sms/staff', ['a' => 'id_cards', 'role' => $roleF, 'q' => get('q') ?: null])) ?>"><i class="bi bi-person-badge"></i> <?= e(t('ID cards')) ?></a>
  <?php if (can('staff.manage')): ?><a class="btn btn-sm btn-primary" href="<?= e(url('sms/staff', ['a' => 'form'])) ?>"><i class="bi bi-plus-lg"></i> <?= e(t('Add staff member')) ?></a><?php endif; ?>
</div>
<div class="card shadow-sm"><div class="table-responsive"><table class="table table-hover align-middle mb-0"><thead><tr><th><?= e(t('Name')) ?></th><th><?= e(t('Roles')) ?></th><th><?= e(t('Position')) ?></th><th><?= e(t('Assignments')) ?></th><th><?= e(t('Status')) ?></th></tr></thead><tbody>
<?php foreach ($rows as $r): ?>
<tr><td><a href="<?= e(url('sms/staff', ['a' => 'view', 'id' => $r['id']])) ?>"><?= e($r['name']) ?></a><div class="small text-muted"><?= e($r['email']) ?></div></td>
<td><?php foreach (explode(',', (string)$r['roles']) as $ro) if ($ro) echo '<span class="chip">' . e(role_label($ro)) . '</span>'; ?></td><td><?= e($r['position']) ?></td><td><?= (int)$r['n_assign'] ?></td><td><?= badge($r['status']) ?></td></tr>
<?php endforeach; ?>
</tbody></table></div></div>
<?php sms_layout_end();
