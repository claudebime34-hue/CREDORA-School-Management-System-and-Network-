<?php
/** Academic setup: years, terms, levels, classes, subjects, curriculum, rooms, periods, assessment & grading (SMS-FR-004/005/021, 060). */
require_perm('academic.view');
$tab = get('a', 'classes');
$sid = sid();

$setCurrent = function (string $table) {
    return function (array &$data, int $id) use ($table) {
        if (!empty($data['is_current'])) q('UPDATE ' . qi($table) . ' SET is_current=0 WHERE school_id=? AND id<>?', [sid(), $id]);
    };
};
$roomTypes = ['classroom' => t('Classroom'), 'laboratory' => t('Laboratory'), 'computer_lab' => t('Computer lab'), 'hall' => t('Hall'), 'sports' => t('Sports ground'), 'library' => t('Library')];

$cfgs = [
    'years' => ['table' => 'academic_years', 'title' => 'Academic years', 'singular' => 'Academic year', 'order' => 'start_date DESC',
        'fields' => ['name' => ['label' => 'Name', 'required' => true, 'help' => 'e.g. 2026/2027'], 'start_date' => ['label' => 'Start date', 'type' => 'date', 'required' => true], 'end_date' => ['label' => 'End date', 'type' => 'date', 'required' => true], 'is_current' => ['label' => 'Current year', 'type' => 'checkbox']],
        'list' => ['name', 'start_date', 'end_date', 'is_current'], 'before_save' => $setCurrent('academic_years'),
        'validate' => fn($d) => $d['end_date'] <= $d['start_date'] ? t('End date must be after start date.') : null],
    'terms' => ['table' => 'terms', 'title' => 'Terms / semesters', 'singular' => 'Term', 'order' => 'start_date DESC',
        'fields' => ['academic_year_id' => ['label' => 'Academic year', 'type' => 'select', 'required' => true, 'options' => fn() => pairs('SELECT id, name FROM academic_years WHERE school_id=? ORDER BY start_date DESC', [sid()])],
            'name' => ['label' => 'Name', 'required' => true, 'help' => 'e.g. First Term / Premier trimestre'], 'start_date' => ['label' => 'Start date', 'type' => 'date', 'required' => true], 'end_date' => ['label' => 'End date', 'type' => 'date', 'required' => true], 'is_current' => ['label' => 'Current term', 'type' => 'checkbox']],
        'list' => ['name', 'academic_year_id', 'start_date', 'end_date', 'is_current'], 'before_save' => $setCurrent('terms')],
    'levels' => ['table' => 'levels', 'title' => 'Levels', 'singular' => 'Level', 'order' => 'sort, name',
        'fields' => ['name' => ['label' => 'Name', 'required' => true, 'help' => 'e.g. Form 1 / 6ème'], 'sort' => ['label' => 'Order', 'type' => 'number', 'default' => 0]], 'list' => ['name', 'sort']],
    'classes' => ['table' => 'classes', 'title' => 'Classes', 'singular' => 'Class', 'order' => 'name', 'search' => ['name'],
        'fields' => ['name' => ['label' => 'Name', 'required' => true], 'level_id' => ['label' => 'Level', 'type' => 'select', 'options' => fn() => pairs('SELECT id, name FROM levels WHERE school_id=? ORDER BY sort', [sid()])],
            'stream' => ['label' => 'Stream', 'help' => 'e.g. Science, Arts, A, B'], 'capacity' => ['label' => 'Capacity', 'type' => 'number', 'default' => 50, 'min' => 1],
            'home_room_id' => ['label' => 'Home room', 'type' => 'select', 'options' => fn() => pairs('SELECT id, name FROM rooms WHERE school_id=? ORDER BY name', [sid()])],
            'class_master_id' => ['label' => 'Class master', 'type' => 'select', 'options' => fn() => teachers_list()],
            'split_streams' => ['label' => 'Students split into streams (from Form 4: arts, science, commercial or technical lessons run at the same time; general subjects together)', 'type' => 'checkbox'],
            'saturday' => ['label' => 'Saturday classes (lessons Monday to Saturday, e.g. Form 5, Upper Sixth)', 'type' => 'checkbox']],
        'list' => ['name', 'level_id', 'stream', 'capacity', 'home_room_id', 'class_master_id', 'split_streams', 'saturday'],
        'can_delete' => fn($r) => val('SELECT 1 FROM students WHERE class_id=? LIMIT 1', [$r['id']]) ? t('This class has students. Move them first.') : null],
    'subjects' => ['table' => 'subjects', 'title' => 'Subjects', 'singular' => 'Subject', 'order' => 'name', 'search' => ['name', 'code'],
        'fields' => ['name' => ['label' => 'Name', 'required' => true], 'code' => ['label' => 'Code'], 'coefficient' => ['label' => 'Default coefficient', 'type' => 'number', 'default' => 1, 'min' => 0], 'room_type' => ['label' => 'Room type needed', 'type' => 'select', 'options' => $roomTypes, 'default' => 'classroom', 'required' => true],
            'stream' => ['label' => 'Stream (general = taught to the whole class)', 'type' => 'select', 'options' => array_combine(array_keys(TT_STREAMS), array_map('tt_stream_name', array_keys(TT_STREAMS))), 'default' => 'general', 'required' => true]],
        'list' => ['name', 'code', 'coefficient', 'room_type', 'stream']],
    'curriculum' => ['table' => 'class_subjects', 'title' => 'Curriculum (subjects per class)', 'singular' => 'Class subject', 'order' => 'class_id, subject_id',
        'fields' => ['class_id' => ['label' => 'Class', 'type' => 'select', 'required' => true, 'options' => fn() => classes_list()], 'subject_id' => ['label' => 'Subject', 'type' => 'select', 'required' => true, 'options' => fn() => subjects_list()],
            'periods_per_week' => ['label' => 'Periods per week', 'type' => 'number', 'default' => 4, 'min' => 1, 'max' => 20, 'required' => true], 'double_periods' => ['label' => 'Double periods per week', 'type' => 'number', 'default' => 0, 'min' => 0], 'coefficient' => ['label' => 'Coefficient (override)', 'type' => 'number']],
        'list' => ['class_id', 'subject_id', 'periods_per_week', 'double_periods', 'coefficient'],
        'where' => int_in('class') ? ['class_id=?', [int_in('class')]] : null,
        'validate' => fn($d, $id) => val('SELECT 1 FROM class_subjects WHERE class_id=? AND subject_id=? AND id<>?', [$d['class_id'], $d['subject_id'], $id]) ? t('This subject is already in that class curriculum.') : (($d['double_periods'] ?? 0) * 2 > $d['periods_per_week'] ? t('Too many double periods for the weekly total.') : null)],
    'rooms' => ['table' => 'rooms', 'title' => 'Rooms', 'singular' => 'Room', 'order' => 'name',
        'fields' => ['name' => ['label' => 'Name', 'required' => true], 'capacity' => ['label' => 'Capacity', 'type' => 'number', 'default' => 40, 'min' => 1], 'room_type' => ['label' => 'Type', 'type' => 'select', 'options' => $roomTypes, 'required' => true, 'default' => 'classroom']],
        'list' => ['name', 'capacity', 'room_type']],
    'periods' => ['table' => 'periods', 'title' => 'Periods & breaks', 'singular' => 'Period', 'order' => 'sort, start_time',
        'fields' => ['name' => ['label' => 'Name', 'required' => true], 'start_time' => ['label' => 'Start', 'type' => 'time', 'required' => true], 'end_time' => ['label' => 'End', 'type' => 'time', 'required' => true], 'sort' => ['label' => 'Order', 'type' => 'number', 'default' => 0], 'is_break' => ['label' => 'Break (no lessons)', 'type' => 'checkbox']],
        'list' => ['sort', 'name', 'start_time', 'end_time', 'is_break'],
        'validate' => fn($d) => $d['end_time'] <= $d['start_time'] ? t('End must be after start.') : null],
    'assessment' => ['table' => 'assessment_types', 'title' => 'Assessment types', 'singular' => 'Assessment type', 'order' => 'name',
        'fields' => ['name' => ['label' => 'Name', 'required' => true, 'help' => 'e.g. Sequence, Continuous assessment, Exam'], 'weight' => ['label' => 'Default weight', 'type' => 'number', 'default' => 1, 'min' => 0]], 'list' => ['name', 'weight']],
    'grading' => ['table' => 'grading_scales', 'title' => 'Grading scale', 'singular' => 'Grade band', 'order' => 'min_score DESC',
        'fields' => ['min_score' => ['label' => 'From', 'type' => 'number', 'required' => true, 'min' => 0], 'max_score' => ['label' => 'To', 'type' => 'number', 'required' => true], 'grade' => ['label' => 'Grade', 'required' => true], 'remark' => ['label' => 'Remark']],
        'list' => ['min_score', 'max_score', 'grade', 'remark'],
        'validate' => fn($d) => $d['max_score'] < $d['min_score'] ? t('“To” must be greater than “From”.') : null],
];
if (!isset($cfgs[$tab])) $tab = 'classes';
$c = $cfgs[$tab] + ['route' => 'sms/academic', 'params' => ['a' => $tab], 'perm_view' => 'academic.view', 'perm_manage' => 'academic.manage'];
if ($tab === 'curriculum' && int_in('class')) $c['params']['class'] = int_in('class');
crud_post($c);

if ($tab === 'curriculum' && is_post() && post('_copy')) {
    csrf_check();
    require_perm('academic.manage');
    $from = tfind('classes', int_in('from'));
    $to = tfind('classes', int_in('to'));
    $n = 0;
    foreach (all('SELECT * FROM class_subjects WHERE class_id=?', [$from['id']]) as $r) {
        $n += q('INSERT IGNORE INTO class_subjects (school_id, class_id, subject_id, periods_per_week, double_periods, coefficient) VALUES (?,?,?,?,?,?)', [$sid, $to['id'], $r['subject_id'], $r['periods_per_week'], $r['double_periods'], $r['coefficient']])->rowCount();
    }
    audit('academic.curriculum_copy', 'class', $to['id'], 'success', ['from' => $from['id'], 'rows' => $n]);
    flash('success', t(':n subjects copied.', ['n' => $n]));
    redirect(url('sms/academic', ['a' => 'curriculum', 'class' => $to['id']]));
}

sms_layout_start(t('Academic Setup'));
echo '<ul class="nav nav-pills flex-wrap gap-1 mb-3">';
foreach ($cfgs as $k => $cf) echo '<li class="nav-item"><a class="nav-link py-1 px-3' . ($k === $tab ? ' active' : '') . '" href="' . e(url('sms/academic', ['a' => $k])) . '">' . e(t($cf['title'])) . '</a></li>';
echo '</ul>';
if ($tab === 'curriculum') {
    $cls = int_in('class');
    echo '<div class="d-flex flex-wrap gap-2 mb-3"><form action="index.php" class="d-flex gap-2"><input type="hidden" name="r" value="sms/academic"><input type="hidden" name="a" value="curriculum"><select class="form-select form-select-sm" name="class" onchange="this.form.submit()">' . sel(classes_list(), $cls, true, t('All classes')) . '</select></form>';
    if (can('academic.manage')) echo '<form method="post" class="d-flex gap-2 ms-auto">' . csrf_field() . '<input type="hidden" name="_copy" value="1"><select class="form-select form-select-sm" name="from" required>' . sel(classes_list(), '', true, t('Copy from')) . '</select><select class="form-select form-select-sm" name="to" required>' . sel(classes_list(), $cls, true, t('to')) . '</select><button class="btn btn-sm btn-outline-primary">' . e(t('Copy curriculum')) . '</button></form>';
    echo '</div>';
    if ($cls) {
        $split = (int) val('SELECT split_streams FROM classes WHERE id=? AND school_id=?', [$cls, $sid]);
        $by = pairs('SELECT COALESCE(s.stream,\'general\'), SUM(cs.periods_per_week) FROM class_subjects cs JOIN subjects s ON s.id=cs.subject_id WHERE cs.class_id=? GROUP BY COALESCE(s.stream,\'general\')', [$cls]);
        if ($split) {
            $streams = array_diff_key($by, ['general' => 1]);
            $tot = (int) ($by['general'] ?? 0) + (int) ($streams ? max($streams) : 0);
        } else {
            $tot = (int) array_sum($by);
        }
        $slots = count(tt_class_days($cls)) * count(tt_teaching_periods($sid));
        echo '<div class="alert ' . ($tot > $slots ? 'alert-danger' : 'alert-light border') . ' small">' . e(t('Weekly load: :n of :s available teaching slots.', ['n' => $tot, 's' => $slots]));
        if ($split && count($by) > 1) echo ' ' . e(t('Stream lessons run at the same time, so only the busiest stream counts.'));
        echo '</div>';
    }
}
if ($tab === 'grading') echo '<div class="alert alert-light border small">' . e(t('Marks are on /:m. Pass mark: :p. Change these in Settings.', ['m' => (float)school()['mark_max'], 'p' => (float)school()['pass_mark']])) . '</div>';
crud_render($c);
sms_layout_end();
