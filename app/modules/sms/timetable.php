<?php
/** Timetable: constraints, generation, conflicts, locks, versions, publication, substitutes (SMS-FR-030..038). */
require_perm('timetable.view');
$a = action();
$sid = sid();

/** Colour per subject (class/room view) or per class (teacher view), so a week can be read at a glance. */
const TT_PALETTE = [['#E8EDFF', '#4F5BD5'], ['#DDF5EC', '#1E9E6A'], ['#FFF1D6', '#C98A00'], ['#FDE3E3', '#D14343'], ['#EDE4FF', '#7C4DDB'], ['#DDF1FB', '#1C8BC2'], ['#EAF7D9', '#5E9E1E'], ['#FCE7F3', '#C2417F'], ['#E6F4F1', '#2A8C7A'], ['#FFF7CC', '#A68A00'], ['#E9ECF2', '#5B6478'], ['#FFE8D6', '#D9701E']];
function tt_tone(array $en, string $mode): array
{
    return TT_PALETTE[($mode === 'class' ? (int)$en['subject_id'] : (int)$en['class_id'] * 5) % count(TT_PALETTE)];
}

function tt_entries(int $versionId, string $mode, int $key): array
{
    $col = ['class' => 'e.class_id', 'teacher' => 'e.teacher_id', 'room' => 'e.room_id'][$mode];
    return all("SELECT e.*, c.name cname, c.split_streams, s.name sname, s.stream, u.name tname, r.name rname, p.name pname, p.start_time, p.end_time, p.sort FROM timetable_entries e JOIN classes c ON c.id=e.class_id JOIN subjects s ON s.id=e.subject_id JOIN periods p ON p.id=e.period_id LEFT JOIN users u ON u.id=e.teacher_id LEFT JOIN rooms r ON r.id=e.room_id WHERE e.version_id=? AND e.school_id=? AND $col=? ORDER BY e.day, p.sort, p.start_time", [$versionId, sid(), $key]);
}

/** Colour key under a grid: what each colour means. */
function tt_legend(array $entries, string $mode): string
{
    $seen = [];
    foreach ($entries as $en) { $k = $mode === 'class' ? $en['sname'] : $en['cname']; $seen[$k] ??= tt_tone($en, $mode); }
    if (!$seen) return '';
    ksort($seen);
    $h = '<div class="tt-legend">';
    foreach ($seen as $name => [$bg, $fg]) $h .= '<span style="background:' . $bg . ';border-color:' . $fg . '">' . e($name) . '</span>';
    return $h . '</div>';
}

/** Day-by-day list (used on phones, where a 6-column grid is too wide). */
function tt_daylist(array $entries, string $mode): string
{
    $byDay = [];
    foreach ($entries as $en) $byDay[(int)$en['day']][] = $en;
    $today = (int)date('N');
    $h = '<div class="tt-daylist">';
    foreach (tt_all_days(sid()) as $d) {
        if ($d === 6 && empty($byDay[6]) && !in_array(6, tt_days(sid()), true)) continue; // Saturday only when there are lessons
        $list = $byDay[$d] ?? [];
        $h .= '<details class="tt-day"' . ($d === $today || (!isset($byDay[$today]) && $d === array_key_first($byDay)) ? ' open' : '') . '><summary><span>' . e(day_name($d)) . ($d === $today ? ' <span class="badge text-bg-primary">' . e(t('Today')) . '</span>' : '') . '</span><span class="small text-muted">' . e(t(':n lesson(s)', ['n' => count($list)])) . '</span></summary>';
        if (!$list) $h .= '<div class="small text-muted px-2 pb-2">' . e(t('No lessons.')) . '</div>';
        foreach ($list as $en) {
            [$bg, $fg] = tt_tone($en, $mode);
            $h .= '<div class="tt-row" style="border-left-color:' . $fg . ';background:' . $bg . '"><div class="tt-time-col"><b>' . e(substr($en['start_time'], 0, 5)) . '</b><span>' . e(substr($en['end_time'], 0, 5)) . '</span></div><div><b>' . e($en['sname']) . '</b><div class="small">' . e($mode === 'class' ? ($en['tname'] ?? '—') : $en['cname']) . ($en['rname'] && $mode !== 'room' ? ' · ' . e($en['rname']) : '') . ' · ' . e($en['pname']) . '</div></div></div>';
        }
        $h .= '</details>';
    }
    return $h . '</div>';
}

/** "Now / next" card for a teacher's day. */
function tt_today_card(array $entries): string
{
    $today = (int)date('N');
    $now = date('H:i:s');
    $list = array_values(array_filter($entries, fn($en) => (int)$en['day'] === $today));
    $h = '<div class="card shadow-sm mb-3 tt-today"><div class="card-body"><div class="d-flex justify-content-between align-items-center mb-2"><h2 class="h6 mb-0"><i class="bi bi-sun"></i> ' . e(t('Today')) . ' · ' . e(day_name($today)) . '</h2><span class="small text-muted">' . e(date('H:i')) . '</span></div>';
    if (!$list) {
        $next = null;
        foreach ($entries as $en) if ((int)$en['day'] > $today) { $next = $en; break; }
        $next ??= $entries[0] ?? null;
        $h .= '<div class="text-muted">' . e(t('No lessons today.')) . '</div>';
        if ($next) $h .= '<div class="small mt-1">' . e(t('Next lesson: :d at :t, :s with :c.', ['d' => day_name((int)$next['day']), 't' => substr($next['start_time'], 0, 5), 's' => $next['sname'], 'c' => $next['cname']])) . '</div>';
        return $h . '</div></div>';
    }
    $nextShown = false;
    foreach ($list as $en) {
        $state = $en['end_time'] <= $now ? 'done' : ($en['start_time'] <= $now ? 'now' : (!$nextShown ? 'next' : ''));
        if ($state === 'next') $nextShown = true;
        if ($state === 'now') $nextShown = true;
        $tag = ['now' => '<span class="badge text-bg-success">' . e(t('Now')) . '</span>', 'next' => '<span class="badge text-bg-primary">' . e(t('Next')) . '</span>', 'done' => '<i class="bi bi-check2 text-muted"></i>', '' => ''][$state];
        [$bg, $fg] = tt_tone($en, 'teacher');
        $h .= '<div class="tt-row ' . $state . '" style="border-left-color:' . $fg . ';background:' . ($state === 'done' ? '#F6F7FA' : $bg) . '"><div class="tt-time-col"><b>' . e(substr($en['start_time'], 0, 5)) . '</b><span>' . e(substr($en['end_time'], 0, 5)) . '</span></div><div class="flex-grow-1"><b>' . e($en['cname']) . '</b> · ' . e($en['sname']) . (!empty($en['swapped']) ? ' <span class="badge text-bg-warning"><i class="bi bi-arrow-left-right"></i> ' . e(t('Swapped today')) . '</span>' : '') . '<div class="small text-muted">' . e($en['pname']) . ($en['rname'] ? ' · ' . e($en['rname']) : '') . '</div></div>' . $tag . '</div>';
    }
    return $h . '</div></div>';
}

/** Plain-language checks before generating: what would stop a complete timetable, with a link to fix it. */
function tt_readiness(int $sid): array
{
    $issues = [];
    $periods = tt_teaching_periods($sid);
    $days = tt_days($sid);
    $slots = count($periods) * count($days);
    if (!$periods) $issues[] = ['step' => 1, 'msg' => t('The school day has no lesson periods yet.'), 'fix' => '#tt-step1', 'label' => t('Set the school day')];
    $cs = all('SELECT cs.class_id, cs.subject_id, cs.periods_per_week ppw, cs.double_periods dbl, c.name cname, c.split_streams, c.saturday, s.name sname, s.stream FROM class_subjects cs JOIN classes c ON c.id=cs.class_id JOIN subjects s ON s.id=cs.subject_id WHERE cs.school_id=? ORDER BY c.name, s.name', [$sid]);
    if (!$cs) $issues[] = ['step' => 2, 'msg' => t('No class has subjects yet. Add the subjects each class studies and how many periods a week.'), 'fix' => url('sms/academic', ['a' => 'curriculum']), 'label' => t('Add subjects to classes')];
    // A subject may be shared by several teachers: each gets their stated share, the rest split evenly
    $shares = [];
    foreach (all('SELECT class_id, subject_id, teacher_id, periods FROM teacher_assignments WHERE school_id=? AND start_date<=CURDATE() AND (end_date IS NULL OR end_date>=CURDATE()) ORDER BY id', [$sid]) as $a) $shares[$a['class_id'] . ':' . $a['subject_id']][(int)$a['teacher_id']] ??= $a['periods'] !== null ? (int)$a['periods'] : null;
    $assign = [];
    foreach ($cs as $r) {
        $k = $r['class_id'] . ':' . $r['subject_id'];
        if (empty($shares[$k])) continue;
        $fixed = array_sum(array_filter($shares[$k], fn($v) => $v !== null));
        $open = array_keys(array_filter($shares[$k], fn($v) => $v === null));
        foreach ($shares[$k] as $tid => $v) $assign[$k][$tid] = $v ?? (count($shares[$k]) === 1 ? (int)$r['ppw'] : (int) ceil(max(0, (int)$r['ppw'] - $fixed) / max(1, count($open))));
    }
    $teachers = [];
    foreach (all("SELECT u.id, u.name, COALESCE(sp.max_periods_day, 6) max_day FROM users u JOIN user_roles r ON r.user_id=u.id AND r.role='teacher' LEFT JOIN staff_profiles sp ON sp.user_id=u.id WHERE u.school_id=?", [$sid]) as $t) $teachers[(int)$t['id']] = $t;
    foreach (all("SELECT params FROM timetable_constraints WHERE school_id=? AND kind='teacher_max_day' AND hard=1", [$sid]) as $c) { $p = json_decode($c['params'], true) ?: []; if (isset($teachers[$p['teacher_id'] ?? 0])) $teachers[$p['teacher_id']]['max_day'] = (int)$p['max']; }
    $byClass = $byTeacher = $classSlots = [];
    $missing = 0;
    foreach ($cs as $r) {
        // In a class split into streams, arts and science lessons run side by side: they use the busiest stream's periods
        $st = (int)$r['split_streams'] === 1 ? ($r['stream'] ?: 'general') : 'general';
        $byClass[$r['cname']][$st] = ($byClass[$r['cname']][$st] ?? 0) + (int)$r['ppw'];
        $classSlots[$r['cname']] = count($periods) * (count($days) + ((int)$r['saturday'] === 1 && !in_array(6, $days, true) ? 1 : 0));
        $who = $assign[$r['class_id'] . ':' . $r['subject_id']] ?? [];
        if (!$who) { if (++$missing <= 6) $issues[] = ['step' => 2, 'msg' => t('Nobody teaches :s in :c yet.', ['s' => $r['sname'], 'c' => $r['cname']]), 'fix' => url('sms/staff'), 'label' => t('Assign a teacher')]; }
        else foreach ($who as $tid => $n) $byTeacher[$tid] = ($byTeacher[$tid] ?? 0) + $n;
        if ((int)$r['dbl'] * 2 > (int)$r['ppw']) $issues[] = ['step' => 2, 'msg' => t(':s in :c asks for :d double periods but only has :n periods a week.', ['s' => $r['sname'], 'c' => $r['cname'], 'd' => $r['dbl'], 'n' => $r['ppw']]), 'fix' => url('sms/academic', ['a' => 'curriculum']), 'label' => t('Fix the curriculum')];
    }
    if ($missing > 6) $issues[] = ['step' => 2, 'msg' => t('…and :n more subjects without a teacher.', ['n' => $missing - 6]), 'fix' => url('sms/staff'), 'label' => t('Assign teachers')];
    $classNeeds = [];
    foreach ($byClass as $c => $streams) { $other = array_diff_key($streams, ['general' => 1]); $classNeeds[$c] = ($streams['general'] ?? 0) + ($other ? max($other) : 0); }
    foreach ($classNeeds as $c => $n) if ($classSlots[$c] && $n > $classSlots[$c]) $issues[] = ['step' => 2, 'msg' => t(':c needs :n periods a week, but the school week only has :s.', ['c' => $c, 'n' => $n, 's' => $classSlots[$c]]), 'fix' => url('sms/academic', ['a' => 'curriculum']), 'label' => t('Reduce periods')];
    $byClass = $classNeeds;
    $allDays = tt_all_days($sid);
    $unav = [];
    foreach (all('SELECT teacher_id, COUNT(*) n FROM teacher_unavailability WHERE school_id=? GROUP BY teacher_id', [$sid]) as $u) $unav[(int)$u['teacher_id']] = (int)$u['n'];
    foreach ($byTeacher as $tid => $n) {
        if (!isset($teachers[$tid])) continue;
        $cap = min(count($periods) * count($allDays) - ($unav[$tid] ?? 0), (int)$teachers[$tid]['max_day'] * count($allDays));
        if ($n > $cap) $issues[] = ['step' => 3, 'msg' => t(':t has :n periods to teach but is only free for :c.', ['t' => $teachers[$tid]['name'], 'n' => $n, 'c' => $cap]), 'fix' => url('sms/staff', ['a' => 'view', 'id' => $tid]), 'label' => t('Share the load or free more time')];
    }
    return ['issues' => $issues, 'periods' => count($periods), 'days' => count($days), 'slots' => $slots, 'classes' => count($byClass), 'lessons' => array_sum($byClass), 'teachers' => count($byTeacher), 'subjects' => count($cs)];
}

/**
 * Lessons a teacher could swap with on a date: same class, same day, another teacher, both teachers free
 * at the other's period, nobody unavailable or on leave, and neither lesson already in another swap.
 */
function tt_swap_candidates(array $ea, string $date): array
{
    $sid = sid();
    $d = (int) date('N', strtotime($date));
    if ($date < date('Y-m-d') || $d !== (int)$ea['day'] || empty($ea['teacher_id'])) return [];
    $vid = (int)$ea['version_id'];
    $busy = fn(int $t, int $p) => (bool) val('SELECT 1 FROM timetable_entries WHERE version_id=? AND teacher_id=? AND day=? AND period_id=?', [$vid, $t, $d, $p]);
    $unav = fn(int $t, int $p) => (bool) val('SELECT 1 FROM teacher_unavailability WHERE teacher_id=? AND day=? AND period_id=?', [$t, $d, $p]);
    $leave = fn(int $t) => (bool) val("SELECT 1 FROM leave_requests WHERE user_id=? AND status='approved' AND ? BETWEEN start_date AND end_date", [$t, $date]);
    $taken = [];
    foreach (all("SELECT entry_a, entry_b FROM lesson_swaps WHERE school_id=? AND date=? AND status IN ('pending','accepted','approved')", [$sid, $date]) as $r) { $taken[(int)$r['entry_a']] = 1; $taken[(int)$r['entry_b']] = 1; }
    if (isset($taken[(int)$ea['id']])) return [];
    $me = (int)$ea['teacher_id'];
    $out = [];
    foreach (all('SELECT e.*, u.name tname, s.name sname, c.name cname, p.start_time FROM timetable_entries e JOIN users u ON u.id=e.teacher_id JOIN subjects s ON s.id=e.subject_id JOIN classes c ON c.id=e.class_id JOIN periods p ON p.id=e.period_id WHERE e.version_id=? AND e.class_id=? AND e.day=? AND e.teacher_id IS NOT NULL AND e.teacher_id<>? AND e.period_id<>? ORDER BY p.sort', [$vid, $ea['class_id'], $d, $me, $ea['period_id']]) as $eb) {
        $them = (int)$eb['teacher_id'];
        if (isset($taken[(int)$eb['id']]) || $busy($me, (int)$eb['period_id']) || $busy($them, (int)$ea['period_id']) || $unav($me, (int)$eb['period_id']) || $unav($them, (int)$ea['period_id']) || $leave($them)) continue;
        $out[(int)$eb['id']] = $eb;
    }
    return $out;
}

/** Is a requested swap still possible? (date not past, lessons still in the published timetable, both teachers free) */
function tt_swap_valid(array $sw): bool
{
    $pub = latest_published();
    $ea = one('SELECT * FROM timetable_entries WHERE id=?', [$sw['entry_a']]);
    $eb = one('SELECT * FROM timetable_entries WHERE id=?', [$sw['entry_b']]);
    if (!$pub || !$ea || !$eb || $sw['date'] < date('Y-m-d') || (int)$ea['version_id'] !== (int)$pub['id'] || (int)$eb['version_id'] !== (int)$pub['id']) return false;
    $d = (int) date('N', strtotime($sw['date']));
    $busy = fn(int $t, int $p) => (bool) val('SELECT 1 FROM timetable_entries WHERE version_id=? AND teacher_id=? AND day=? AND period_id=?', [$pub['id'], $t, $d, $p]);
    if ($busy((int)$ea['teacher_id'], (int)$eb['period_id']) || $busy((int)$eb['teacher_id'], (int)$ea['period_id'])) return false;
    // Another approved swap the same day on either lesson
    return !val("SELECT 1 FROM lesson_swaps WHERE id<>? AND school_id=? AND date=? AND status='approved' AND (entry_a IN (?,?) OR entry_b IN (?,?))", [$sw['id'], $sw['school_id'], $sw['date'], $ea['id'], $eb['id'], $ea['id'], $eb['id']]);
}

/** Apply approved swaps for one date to a teacher's lessons (each swapped lesson moves to the other period). */
function tt_apply_swaps(array $entries, int $me, string $date): array
{
    $swaps = all("SELECT sw.*, pa.id pa_id, pa.name pa_name, pa.start_time pa_s, pa.end_time pa_e, pb.id pb_id, pb.name pb_name, pb.start_time pb_s, pb.end_time pb_e, ra.name ra, rb.name rb
        FROM lesson_swaps sw JOIN timetable_entries ea ON ea.id=sw.entry_a JOIN timetable_entries eb ON eb.id=sw.entry_b JOIN periods pa ON pa.id=ea.period_id JOIN periods pb ON pb.id=eb.period_id
        LEFT JOIN rooms ra ON ra.id=ea.room_id LEFT JOIN rooms rb ON rb.id=eb.room_id WHERE sw.date=? AND sw.status='approved' AND (sw.requester_id=? OR sw.target_id=?)", [$date, $me, $me]);
    foreach ($swaps as $s) foreach ($entries as &$en) {
        $mineA = (int)$en['id'] === (int)$s['entry_a'] && (int)$s['requester_id'] === $me;
        $mineB = (int)$en['id'] === (int)$s['entry_b'] && (int)$s['target_id'] === $me;
        if (!$mineA && !$mineB) continue;
        $to = $mineA ? 'pb' : 'pa';
        $en['period_id'] = $s[$to . '_id']; $en['pname'] = $s[$to . '_name']; $en['start_time'] = $s[$to . '_s']; $en['end_time'] = $s[$to . '_e'];
        $en['rname'] = $s[$mineA ? 'rb' : 'ra'] ?: $en['rname'];
        $en['swapped'] = true;
    }
    unset($en);
    usort($entries, fn($x, $y) => [$x['day'], $x['start_time']] <=> [$y['day'], $y['start_time']]);
    return $entries;
}

/** One clash, described for a person: who/what is double-booked, when, and which lessons. */
function tt_conflict_html(array $c): string
{
    $ens = all('SELECT e.id, c.name cname, s.name sname, u.name tname, r.name rname FROM timetable_entries e JOIN classes c ON c.id=e.class_id JOIN subjects s ON s.id=e.subject_id LEFT JOIN users u ON u.id=e.teacher_id LEFT JOIN rooms r ON r.id=e.room_id WHERE e.id IN (' . in_list($c['entry_ids']) . ')', $c['entry_ids']);
    $when = day_name($c['day']) . ', ' . (string) val('SELECT name FROM periods WHERE id=?', [$c['period_id']]);
    $first = $ens[0] ?? ['tname' => '', 'cname' => '', 'rname' => ''];
    $n = count($ens);
    $msg = match ($c['type']) {
        'teacher' => t(':t has :n lessons at the same time', ['t' => $first['tname'], 'n' => $n]),
        'class' => t(':c has :n lessons at the same time', ['c' => $first['cname'], 'n' => $n]),
        'room' => t(':r is booked for :n lessons at the same time', ['r' => $first['rname'], 'n' => $n]),
        default => t(':t is teaching at a time they said they are not available', ['t' => $first['tname']]),
    };
    $h = '<li><b>' . e($msg) . '</b> · ' . e($when) . '<div class="small">';
    foreach ($ens as $en) $h .= '<a class="me-3" href="' . e(url('sms/timetable', ['a' => 'entry', 'id' => $en['id']])) . '"><i class="bi bi-pencil"></i> ' . e($en['cname'] . ' · ' . $en['sname'] . ($en['tname'] ? ' · ' . $en['tname'] : '')) . '</a>';
    return $h . '</div></li>';
}

function tt_grid(int $versionId, string $mode, int $key, bool $editable, array $clashIds = []): string
{
    $sid = sid();
    $days = $mode === 'class' ? tt_class_days($key) : tt_all_days($sid);   // a class's own week (Saturday for exam classes)
    $today = (int)date('N');
    $periods = all('SELECT * FROM periods WHERE school_id=? ORDER BY sort, start_time', [$sid]);
    $entries = tt_entries($versionId, $mode, $key);
    $map = [];
    foreach ($entries as $en) $map[$en['day']][$en['period_id']][] = $en;
    $h = '<div class="table-responsive"><table class="table table-bordered tt-grid"><thead><tr><th style="width:110px"></th>';
    foreach ($days as $d) $h .= '<th class="text-center' . ($d === $today ? ' tt-today-col' : '') . '">' . e(day_name($d)) . ($d === $today ? ' <span class="badge text-bg-primary">' . e(t('Today')) . '</span>' : '') . '</th>';
    $h .= '</tr></thead><tbody>';
    foreach ($periods as $p) {
        if ($p['is_break']) { $h .= '<tr class="tt-break"><td colspan="' . (count($days) + 1) . '"><i class="bi bi-cup-hot"></i> ' . e($p['name']) . ' · ' . e(substr($p['start_time'], 0, 5)) . '–' . e(substr($p['end_time'], 0, 5)) . '</td></tr>'; continue; }
        $h .= '<tr><th class="small">' . e($p['name']) . '<div class="text-muted fw-normal">' . e(substr($p['start_time'], 0, 5)) . '–' . e(substr($p['end_time'], 0, 5)) . '</div></th>';
        foreach ($days as $d) {
            $h .= '<td' . ($d === $today ? ' class="tt-today-col"' : '') . '>';
            foreach ($map[$d][$p['id']] ?? [] as $en) {
                $clash = in_array((int)$en['id'], $clashIds, true);
                [$bg, $fg] = tt_tone($en, $mode);
                $h .= '<div class="tt-cell' . ($clash ? ' clash' : '') . '"' . ($clash ? '' : ' style="background:' . $bg . ';border-left-color:' . $fg . '"') . '><strong>' . e($en['sname']) . '</strong>' . ((int)($en['split_streams'] ?? 0) === 1 && ($en['stream'] ?? 'general') !== 'general' ? ' <span class="tt-stream">' . e(tt_stream_name($en['stream'])) . '</span>' : '') . '<br>' . e($mode === 'class' ? ($en['tname'] ?? '—') : $en['cname']) . ($en['rname'] && $mode !== 'room' ? ' · ' . e($en['rname']) : '') . ($en['locked'] && $editable ? ' <i class="bi bi-lock-fill" title="' . e(t('Locked: kept when you generate again')) . '"></i>' : '');
                if ($editable) $h .= '<div class="mt-1 no-print"><a class="small" href="' . e(url('sms/timetable', ['a' => 'entry', 'id' => $en['id']])) . '">' . e(t('Edit')) . '</a></div>';
                $h .= '</div>';
            }
            if ($editable && empty($map[$d][$p['id']])) $h .= '<a class="small text-muted no-print" href="' . e(url('sms/timetable', ['a' => 'entry', 'version' => $versionId, 'day' => $d, 'period' => $p['id'], $mode => $key])) . '">+</a>';
            $h .= '</td>';
        }
        $h .= '</tr>';
    }
    return $h . '</tbody></table></div>';
}

function latest_published(): ?array
{
    return one("SELECT * FROM timetable_versions WHERE school_id=? AND status='published' ORDER BY published_at DESC LIMIT 1", [sid()]);
}

/** One landscape A4 timetable (class, teacher or room) in the official document format. */
function tt_doc_page(array $v, string $mode, int $key): string
{
    $sid = sid();
    $days = $mode === 'class' ? tt_class_days($key) : tt_all_days($sid);
    $periods = all('SELECT * FROM periods WHERE school_id=? ORDER BY sort, start_time', [$sid]);
    $col = ['class' => 'e.class_id', 'teacher' => 'e.teacher_id', 'room' => 'e.room_id'][$mode];
    $entries = all("SELECT e.*, c.name cname, s.name sname, s.code scode, u.name tname, r.name rname FROM timetable_entries e JOIN classes c ON c.id=e.class_id JOIN subjects s ON s.id=e.subject_id LEFT JOIN users u ON u.id=e.teacher_id LEFT JOIN rooms r ON r.id=e.room_id WHERE e.version_id=? AND e.school_id=? AND $col=?", [$v['id'], $sid, $key]);
    $map = [];
    foreach ($entries as $en) $map[$en['day']][$en['period_id']][] = $en;
    $tone = fn(array $en) => tt_tone($en, $mode === 'teacher' ? 'teacher' : 'class')[0]; // same colours as on screen
    $breaks = array_filter($periods, fn($p) => $p['is_break']);
    $dur = fn($p) => strtotime($p['end_time']) - strtotime($p['start_time']);
    $longId = $breaks ? array_reduce($breaks, fn($c, $p) => $c === null || $dur($p) > $dur($c) ? $p : $c)['id'] : 0;
    if ($mode === 'class') {
        $c = one('SELECT c.*, u.name master FROM classes c LEFT JOIN users u ON u.id=c.class_master_id WHERE c.id=?', [$key]);
        [$title, $info] = [t('Class timetable') . ' — ' . $c['name'], [[t('Class'), $c['name']], [t('Class master'), $c['master'] ?: '—'], [t('Lessons per week'), count($entries)], [t('Version'), $v['name']]]];
    } elseif ($mode === 'teacher') {
        $u = one('SELECT u.name, sp.staff_no FROM users u LEFT JOIN staff_profiles sp ON sp.user_id=u.id WHERE u.id=?', [$key]);
        $cls = array_unique(array_column($entries, 'cname')); sort($cls);
        [$title, $info] = [t('Personal timetable') . ' — ' . $u['name'], [[t('Teacher'), $u['name']], [t('Lessons per week'), count($entries)], [t('Classes'), implode(', ', $cls) ?: '—'], [t('Version'), $v['name']]]];
    } else {
        $r = one('SELECT * FROM rooms WHERE id=?', [$key]);
        [$title, $info] = [t('Room timetable') . ' — ' . $r['name'], [[t('Room'), $r['name']], [t('Capacity'), $r['capacity']], [t('Lessons per week'), count($entries)], [t('Version'), $v['name']]]];
    }
    $term = current_term();
    $h = doc_page_open() . doc_header(school(), $title, ($term['name'] ?? '') . ' · ' . t('Academic year') . ' ' . (string) val('SELECT name FROM academic_years WHERE school_id=? AND is_current=1', [$sid]));
    $h .= doc_info($info, 4);
    $h .= '<table class="tt-doc"><thead><tr><th class="tt-time">' . e(t('Time')) . '</th>';
    foreach ($days as $d) $h .= '<th>' . e(day_name($d)) . '</th>';
    $h .= '</tr></thead><tbody>';
    foreach ($periods as $p) {
        $time = substr($p['start_time'], 0, 5) . ' – ' . substr($p['end_time'], 0, 5);
        if ($p['is_break']) {
            $long = (int)$p['id'] === (int)$longId && count($breaks) > 1;
            $h .= '<tr class="tt-break ' . ($long ? 'long' : 'short') . '"><td class="tt-time">' . e($time) . '</td><td colspan="' . count($days) . '"><i class="bi bi-' . ($long ? 'cup-hot' : 'cup-straw') . '"></i> ' . e($p['name']) . ' · ' . (int)($dur($p) / 60) . ' min</td></tr>';
            continue;
        }
        $h .= '<tr><td class="tt-time"><b>' . e($p['name']) . '</b>' . e($time) . '</td>';
        foreach ($days as $d) {
            $cell = $map[$d][$p['id']] ?? [];
            if (!$cell) { $h .= '<td class="tt-free"></td>'; continue; }
            $h .= '<td>';
            foreach ($cell as $en) $h .= '<div class="tt-lesson" style="background:' . $tone($en) . '"><b>' . e($en['sname']) . '</b><span>' . e($mode === 'class' ? ($en['tname'] ?? '—') : $en['cname']) . ($en['rname'] && $mode !== 'room' ? ' · ' . e($en['rname']) : '') . '</span></div>';
            $h .= '</td>';
        }
        $h .= '</tr>';
    }
    $h .= '</tbody></table>';
    if (!$entries) $h .= '<div class="doc-box mt-2">' . e(t('No lessons in this timetable.')) . '</div>';
    return $h . doc_signatures($mode === 'teacher' ? [t('Teacher'), t('Principal')] : [t('Class master'), t('Principal')]) . doc_footer('TT-' . $v['id'] . '-' . $mode . $key) . doc_page_close();
}

// Printable timetables (landscape PDF): one class/teacher/room, or all of them
if ($a === 'pdf') {
    require_doc('timetable');
    $mode = in_array(get('mode'), ['class', 'teacher', 'room'], true) ? get('mode') : 'class';
    $manage = can('timetable.manage');
    $v = $manage && int_in('version') ? tfind('timetable_versions', int_in('version')) : latest_published();
    if (!$v) abort(404, t('No timetable has been published yet.'));
    if (role() === 'teacher' && !$manage) { $mode = 'teacher'; $keys = [uid()]; }
    elseif (get('all')) $keys = array_map('intval', array_keys(['class' => classes_list(), 'teacher' => teachers_list(), 'room' => pairs('SELECT id, name FROM rooms WHERE school_id=? ORDER BY name', [$sid])][$mode]));
    else $keys = [int_in('key') ?: abort(400)];
    if ($mode === 'teacher' && get('all')) $keys = array_map('intval', array_column(all('SELECT DISTINCT e.teacher_id FROM timetable_entries e JOIN users u ON u.id=e.teacher_id WHERE e.version_id=? AND e.teacher_id IS NOT NULL ORDER BY u.name', [$v['id']]), 'teacher_id'));
    audit('timetable.pdf', 'timetable_version', $v['id'], 'success', ['mode' => $mode, 'count' => count($keys)]);
    doc_layout_start(t('Timetable') . ' — ' . $v['name'], true);
    foreach ($keys as $k) echo tt_doc_page($v, $mode, $k);
    doc_layout_end();
    exit;
}

// Teacher: own timetable
if ($a === 'mine') {
    require_sms(['teacher']);
    $v = latest_published();
    sms_layout_start(t('My timetable'), $v ? t('Published on :d', ['d' => fdate($v['published_at'])]) : '');
    $toChoose = (int) val("SELECT COUNT(*) FROM tt_proposals p JOIN timetable_versions v ON v.id=p.version_id WHERE p.teacher_id=? AND p.status='pending' AND v.status='draft'", [uid()]);
    if ($toChoose) echo '<div class="alert alert-warning d-flex justify-content-between align-items-center gap-2"><span><i class="bi bi-calendar-plus"></i> ' . e(t(':n lesson(s) did not fit in the days you gave. Please choose a time.', ['n' => $toChoose])) . '</span><a class="btn btn-sm btn-primary" href="' . e(url('sms/timetable', ['a' => 'proposals'])) . '">' . e(t('Choose')) . '</a></div>';
    if (!$v) echo empty_state(t('No timetable has been published yet.'), 'calendar') . '<div class="text-center"><a class="btn btn-sm btn-outline-primary" href="' . e(url('sms/timetable', ['a' => 'availability'])) . '"><i class="bi bi-calendar-check"></i> ' . e(t('Tell the school when you can teach')) . '</a></div>';
    else {
        $entries = tt_entries((int)$v['id'], 'teacher', uid());
        $perDay = array_count_values(array_map(fn($en) => (int)$en['day'], $entries));
        $classes = array_unique(array_column($entries, 'cname')); sort($classes);
        arsort($perDay);
        $slots = count(tt_teaching_periods(sid())) * count(tt_all_days(sid()));
        $waiting = (int) val("SELECT COUNT(*) FROM lesson_swaps WHERE target_id=? AND status='pending' AND date>=CURDATE()", [uid()]);
        if ($waiting) echo '<div class="alert alert-info d-flex justify-content-between align-items-center gap-2"><span><i class="bi bi-arrow-left-right"></i> ' . e(t('A colleague asked to swap a lesson with you.')) . '</span><a class="btn btn-sm btn-primary" href="' . e(url('sms/timetable', ['a' => 'swaps'])) . '">' . e(t('Answer')) . '</a></div>';
        echo '<div class="row g-3"><div class="col-md-6">' . tt_today_card(tt_apply_swaps($entries, uid(), date('Y-m-d'))) . '</div><div class="col-md-6">';
        echo '<div class="card shadow-sm mb-3"><div class="card-body"><h2 class="h6"><i class="bi bi-calendar-week"></i> ' . e(t('My week')) . '</h2>'
            . '<div class="tt-stats"><div><b>' . count($entries) . '</b><span>' . e(t('lessons a week')) . '</span></div><div><b>' . count($classes) . '</b><span>' . e(t('classes')) . '</span></div><div><b>' . max(0, $slots - count($entries)) . '</b><span>' . e(t('free periods')) . '</span></div></div>'
            . ($perDay ? '<div class="small text-muted mt-2">' . e(t('Busiest day: :d (:n lessons).', ['d' => day_name((int)array_key_first($perDay)), 'n' => reset($perDay)])) . '</div>' : '')
            . ($classes ? '<div class="small mt-1">' . e(t('Classes')) . ': ' . e(implode(', ', $classes)) . '</div>' : '')
            . '<a class="btn btn-sm btn-outline-primary w-100 mt-3" target="_blank" href="' . e(url('sms/timetable', ['a' => 'pdf', 'mode' => 'teacher', 'key' => uid()])) . '"><i class="bi bi-printer"></i> ' . e(t('Print or download (PDF)')) . '</a>'
            . '<div class="d-flex gap-2 mt-2"><a class="btn btn-sm btn-light flex-fill" href="' . e(url('sms/timetable', ['a' => 'availability'])) . '"><i class="bi bi-calendar-check"></i> ' . e(t('My availability')) . '</a><a class="btn btn-sm btn-light flex-fill" href="' . e(url('sms/timetable', ['a' => 'swaps'])) . '"><i class="bi bi-arrow-left-right"></i> ' . e(t('Swap a lesson')) . '</a></div></div></div>';
        echo '</div><div class="col-12"><div class="card shadow-sm"><div class="card-body"><h2 class="h6">' . e(t('Whole week')) . '</h2>'
            . '<div class="d-none d-md-block">' . tt_grid((int)$v['id'], 'teacher', uid(), false) . '</div><div class="d-md-none">' . tt_daylist($entries, 'teacher') . '</div>'
            . tt_legend($entries, 'teacher') . '</div></div>'
            . '<div class="small text-muted mt-2"><i class="bi bi-info-circle"></i> ' . e(t('This timetable is set by the school administration. If something looks wrong, tell them, and they will publish a corrected version. You will get a notification.')) . '</div></div></div>';
    }
    $subs = all('SELECT sa.*, e.day, p.name pname, c.name cname, s.name sname FROM substitute_assignments sa JOIN timetable_entries e ON e.id=sa.entry_id JOIN periods p ON p.id=e.period_id JOIN classes c ON c.id=e.class_id JOIN subjects s ON s.id=e.subject_id WHERE sa.substitute_id=? AND sa.date>=CURDATE() ORDER BY sa.date', [uid()]);
    if ($subs) {
        echo '<div class="card shadow-sm mt-3"><div class="card-body"><h2 class="h6">' . e(t('Substitution duties')) . '</h2>';
        foreach ($subs as $s) echo '<div class="border-bottom py-1">' . e(fdate($s['date'])) . ' · ' . e($s['pname']) . ' · ' . e($s['cname']) . ' · ' . e($s['sname']) . '</div>';
        echo '</div></div>';
    }
    sms_layout_end();
    exit;
}

// ----------------------------------------------------------------- Teachers: own availability and lesson swaps
// Teachers: choose a proposed time for lessons that did not fit in the days they gave
if (role() === 'teacher' && in_array($a, ['proposals', 'proposal_answer'], true)) {
    $me = uid();
    if (is_post()) {
        csrf_check();
        $p = one('SELECT * FROM tt_proposals WHERE id=? AND school_id=? AND teacher_id=?', [int_in('id'), $sid, $me]) ?: abort(404);
        if ($p['status'] !== 'pending') { flash('error', t('This lesson has already been answered.')); redirect(url('sms/timetable', ['a' => 'proposals'])); }
        $admins = array_map('intval', array_column(all("SELECT u.id FROM users u JOIN user_roles r ON r.user_id=u.id AND r.role='admin' WHERE u.school_id=? AND u.status='active'", [$sid]), 'id'));
        if (post('decision') === 'decline') {
            update('tt_proposals', ['status' => 'declined', 'decided_by' => $me, 'decided_at' => date('Y-m-d H:i:s')], 'id=?', [$p['id']]);
            notify_many('sms', $admins, t('A teacher cannot take the proposed times'), sms_user()['name'] . ' · ' . (string) val('SELECT name FROM classes WHERE id=?', [$p['class_id']]) . ' · ' . (string) val('SELECT name FROM subjects WHERE id=?', [$p['subject_id']]) . (trim((string)post('note')) !== '' ? ' — ' . mb_substr(trim((string)post('note')), 0, 300) : ''), url('sms/timetable', ['a' => 'version', 'id' => $p['version_id']]));
            flash('success', t('The administration has been told and will find another solution.'));
        } elseif (tt_proposal_place($p, int_in('option'), $me)) {
            update('timetable_versions', ['hard_conflicts' => count(tt_conflicts((int)$p['version_id']))], 'id=?', [$p['version_id']]);
            audit('timetable.proposal_accepted', 'tt_proposal', $p['id']);
            notify_many('sms', $admins, t('A teacher chose a time'), sms_user()['name'] . ' · ' . (string) val('SELECT name FROM classes WHERE id=?', [$p['class_id']]), url('sms/timetable', ['a' => 'version', 'id' => $p['version_id']]));
            flash('success', t('Thank you. The lesson is now in the timetable.'));
        } else flash('error', t('That time has just been taken. Please choose another one.'));
        redirect(url('sms/timetable', ['a' => 'proposals']));
    }
    $list = all("SELECT p.*, c.name cname, s.name sname, v.name vname, v.status vstatus FROM tt_proposals p JOIN classes c ON c.id=p.class_id JOIN subjects s ON s.id=p.subject_id JOIN timetable_versions v ON v.id=p.version_id WHERE p.teacher_id=? AND p.school_id=? AND v.status<>'archived' ORDER BY p.status='pending' DESC, p.id DESC LIMIT 50", [$me, $sid]);
    sms_layout_start(t('Lessons to place'), t('These lessons did not fit in the days you gave. Choose the time that suits you best.'));
    echo '<div class="mb-2"><a class="small" href="' . e(url('sms/timetable', ['a' => 'mine'])) . '"><i class="bi bi-arrow-left"></i> ' . e(t('My timetable')) . '</a></div>';
    foreach ($list as $p) {
        $opts = $p['vstatus'] === 'draft' ? tt_proposal_options($p) : (json_decode((string)$p['options'], true) ?: []);
        echo '<div class="card shadow-sm mb-3"><div class="card-body"><div class="d-flex justify-content-between gap-2 mb-2"><div><b>' . e($p['cname']) . ' · ' . e($p['sname']) . '</b>' . ((int)$p['len'] === 2 ? ' <span class="badge text-bg-light">' . e(t('double period')) . '</span>' : '') . '<div class="small text-muted">' . e($p['vname']) . '</div></div>' . badge($p['status']) . '</div>';
        if ($p['status'] === 'pending') {
            if (!$opts) echo '<div class="small text-muted">' . e(t('No free time was found. The administration will contact you.')) . '</div>';
            echo '<div class="d-grid gap-2">';
            foreach ($opts as $i => $o) echo '<form method="post" action="' . e(url('sms/timetable', ['a' => 'proposal_answer'])) . '">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$p['id'] . '"><input type="hidden" name="option" value="' . $i . '"><button class="btn btn-outline-primary w-100 text-start d-flex justify-content-between align-items-center"><span><b>' . e(day_name((int)$o['day'])) . '</b> · ' . e($o['start'] . '–' . $o['end']) . '</span><span class="small">' . e(!empty($o['declared']) ? t('within your hours') : t('a new time for you')) . '</span></button></form>';
            echo '</div><form method="post" action="' . e(url('sms/timetable', ['a' => 'proposal_answer'])) . '" class="d-flex gap-2 mt-2">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$p['id'] . '"><input type="hidden" name="decision" value="decline"><input class="form-control form-control-sm" name="note" maxlength="300" placeholder="' . e(t('None of these times suits me because…')) . '"><button class="btn btn-sm btn-light text-nowrap">' . e(t('None works')) . '</button></form>';
        } elseif ($p['status'] === 'accepted' && ($c = json_decode((string)$p['chosen'], true))) echo '<div class="small text-success"><i class="bi bi-check-circle"></i> ' . e(day_name((int)$c['day']) . ' · ' . $c['start'] . '–' . $c['end']) . '</div>';
        echo '</div></div>';
    }
    if (!$list) echo empty_state(t('Nothing to choose. All your lessons fit in your available days.'), 'check2-circle');
    sms_layout_end();
    exit;
}

if (role() === 'teacher' && in_array($a, ['availability', 'availability_save', 'swaps', 'swap_request', 'swap_answer', 'swap_cancel'], true)) {
    $me = uid();
    $selfOk = (int)(school()['availability_self'] ?? 1) === 1;
    $periods = tt_teaching_periods($sid);
    $days = tt_all_days($sid);
    $pub = latest_published();
    if (is_post()) {
        csrf_check();
        if ($a === 'availability_save') {
            if (!$selfOk) abort(403);
            $off = [];
            $valid = array_map('intval', array_column($periods, 'id'));
            foreach ($days as $d) foreach ($valid as $p) if (empty($_POST['on'][$d . '-' . $p])) $off[] = [$d, $p];
            // Keep enough free slots for the periods this teacher must teach
            $need = (int) val('SELECT COALESCE(SUM(cs.periods_per_week),0) FROM teacher_assignments ta JOIN class_subjects cs ON cs.class_id=ta.class_id AND cs.subject_id=ta.subject_id WHERE ta.teacher_id=? AND ta.school_id=? AND ta.start_date<=CURDATE() AND (ta.end_date IS NULL OR ta.end_date>=CURDATE())', [$me, $sid]);
            $free = count($days) * count($valid) - count($off);
            if ($free < $need) { flash('error', t('You teach :n periods a week, so you need at least :n available periods. You marked only :f.', ['n' => $need, 'f' => $free])); back(); }
            tx(function () use ($me, $sid, $off) {
                q('DELETE FROM teacher_unavailability WHERE teacher_id=? AND school_id=?', [$me, $sid]);
                foreach ($off as [$d, $p]) insert('teacher_unavailability', ['school_id' => $sid, 'teacher_id' => $me, 'day' => $d, 'period_id' => $p]);
            });
            audit('timetable.availability_self', 'user', $me, 'success', ['unavailable' => count($off)]);
            $admins = array_map('intval', array_column(all("SELECT u.id FROM users u JOIN user_roles r ON r.user_id=u.id AND r.role='admin' WHERE u.school_id=? AND u.status='active'", [$sid]), 'id'));
            notify_many('sms', $admins, t('Availability updated'), t(':t changed their availability. It will be used the next time you create a timetable.', ['t' => sms_user()['name']]), url('sms/timetable'));
            flash('success', t('Availability saved. The administration will use it for the next timetable.'));
            redirect(url('sms/timetable', ['a' => 'availability']));
        }
        if ($a === 'swap_request') {
            if (!$pub) abort(404);
            $date = (string)post('date');
            $ea = one('SELECT * FROM timetable_entries WHERE id=? AND version_id=? AND teacher_id=?', [int_in('entry_a'), $pub['id'], $me]);
            $cands = $ea && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? tt_swap_candidates($ea, $date) : [];
            $eb = $cands[int_in('entry_b')] ?? null;
            if (!$eb) { flash('error', t('This swap is no longer possible. Please choose again.')); back(); }
            $id = insert('lesson_swaps', ['school_id' => $sid, 'date' => $date, 'requester_id' => $me, 'entry_a' => $ea['id'], 'target_id' => $eb['teacher_id'], 'entry_b' => $eb['id'], 'note' => mb_substr((string)post('note'), 0, 500) ?: null]);
            audit('timetable.swap_request', 'lesson_swap', $id);
            notify('sms', (int)$eb['teacher_id'], t('Lesson swap request'), t(':t asks to swap lessons with you on :d (:c).', ['t' => sms_user()['name'], 'd' => fdate($date), 'c' => $eb['cname']]), url('sms/timetable', ['a' => 'swaps']));
            flash('success', t('Request sent to :t.', ['t' => $eb['tname']]));
            redirect(url('sms/timetable', ['a' => 'swaps']));
        }
        $sw = one('SELECT * FROM lesson_swaps WHERE id=? AND school_id=?', [int_in('id'), $sid]) ?: abort(404);
        if ($a === 'swap_answer') {
            if ((int)$sw['target_id'] !== $me || $sw['status'] !== 'pending') abort(403);
            $ok = post('decision') === 'accept';
            update('lesson_swaps', ['status' => $ok ? 'accepted' : 'declined', 'updated_at' => date('Y-m-d H:i:s')], 'id=?', [$sw['id']]);
            notify('sms', (int)$sw['requester_id'], $ok ? t('Swap accepted') : t('Swap declined'), $ok ? t(':t accepted the swap on :d. It now waits for the administration’s approval.', ['t' => sms_user()['name'], 'd' => fdate($sw['date'])]) : t(':t cannot swap on :d.', ['t' => sms_user()['name'], 'd' => fdate($sw['date'])]), url('sms/timetable', ['a' => 'swaps']));
            if ($ok) {
                $admins = array_map('intval', array_column(all("SELECT u.id FROM users u JOIN user_roles r ON r.user_id=u.id AND r.role='admin' WHERE u.school_id=? AND u.status='active'", [$sid]), 'id'));
                notify_many('sms', $admins, t('Lesson swap to approve'), fdate($sw['date']), url('sms/timetable', ['a' => 'swaps']));
            }
            flash('success', $ok ? t('Accepted. The administration will confirm.') : t('Declined.'));
            redirect(url('sms/timetable', ['a' => 'swaps']));
        }
        if ($a === 'swap_cancel') {
            if ((int)$sw['requester_id'] !== $me || !in_array($sw['status'], ['pending', 'accepted'], true)) abort(403);
            update('lesson_swaps', ['status' => 'cancelled', 'updated_at' => date('Y-m-d H:i:s')], 'id=?', [$sw['id']]);
            flash('success', t('Request withdrawn.'));
            redirect(url('sms/timetable', ['a' => 'swaps']));
        }
        abort(404);
    }
    if ($a === 'availability') {
        $off = [];
        foreach (all('SELECT day, period_id FROM teacher_unavailability WHERE teacher_id=? AND school_id=?', [$me, $sid]) as $u) $off[$u['day'] . '-' . $u['period_id']] = true;
        sms_layout_start(t('My availability'), t('Tell the school when you can teach. Used the next time the timetable is created.'));
        echo '<div class="mb-2"><a class="small" href="' . e(url('sms/timetable', ['a' => 'mine'])) . '"><i class="bi bi-arrow-left"></i> ' . e(t('My timetable')) . '</a></div>';
        if (!$selfOk) echo '<div class="alert alert-info">' . e(t('Your school manages availability for you. Please speak to the administration to change it.')) . '</div>';
        echo '<form method="post" action="' . e(url('sms/timetable', ['a' => 'availability_save'])) . '" class="card shadow-sm"><div class="card-body">' . csrf_field()
            . '<div class="small text-muted mb-2">' . e(t('Green = I can teach. Tap a box to switch it to grey (not available). Tap a day to switch the whole day.')) . '</div><div class="table-responsive"><table class="table table-sm text-center av-grid"><thead><tr><th></th>';
        foreach ($days as $d) echo '<th><button type="button" class="btn btn-sm btn-link p-0 fw-semibold" data-av-day="' . $d . '"' . ($selfOk ? '' : ' disabled') . '>' . e(day_name($d)) . '</button></th>';
        echo '</tr></thead><tbody>';
        foreach ($periods as $p) {
            echo '<tr><th class="small text-start">' . e($p['name']) . '<div class="text-muted fw-normal">' . e(substr($p['start_time'], 0, 5)) . '</div></th>';
            foreach ($days as $d) { $k = $d . '-' . $p['id']; echo '<td><label class="av-cell"><input type="checkbox" name="on[' . $k . ']" value="1" data-day="' . $d . '"' . (isset($off[$k]) ? '' : ' checked') . ($selfOk ? '' : ' disabled') . '><span></span></label></td>'; }
            echo '</tr>';
        }
        echo '</tbody></table></div>' . ($selfOk ? '<button class="btn btn-primary">' . e(t('Save my availability')) . '</button>' : '') . '</div></form>';
        echo '<script>document.querySelectorAll("[data-av-day]").forEach(function(b){b.addEventListener("click",function(){var c=document.querySelectorAll("input[data-day=\'"+b.dataset.avDay+"\']"),all=[].every.call(c,function(i){return i.checked});c.forEach(function(i){i.checked=!all})})});</script>';
        sms_layout_end();
        exit;
    }
    // Swaps page
    sms_layout_start(t('Lesson swaps'), t('Exchange a lesson with a colleague who teaches the same class on the same day.'));
    echo '<div class="mb-2"><a class="small" href="' . e(url('sms/timetable', ['a' => 'mine'])) . '"><i class="bi bi-arrow-left"></i> ' . e(t('My timetable')) . '</a></div>';
    if (!$pub) { echo empty_state(t('No timetable has been published yet.'), 'calendar'); sms_layout_end(); exit; }
    echo '<div class="row g-3"><div class="col-lg-6"><div class="card shadow-sm"><div class="card-body"><h2 class="h6">' . e(t('Ask for a swap')) . '</h2>';
    $dates = [];
    for ($i = 0, $dt = strtotime('today'); count($dates) < 10 && $i < 21; $i++, $dt = strtotime('+1 day', $dt)) if (in_array((int)date('N', $dt), $days, true)) $dates[date('Y-m-d', $dt)] = day_name((int)date('N', $dt)) . ' ' . date('d/m', $dt);
    $date = isset($dates[get('date')]) ? get('date') : array_key_first($dates);
    echo '<form action="index.php" class="row g-2 mb-3"><input type="hidden" name="r" value="sms/timetable"><input type="hidden" name="a" value="swaps"><div class="col-8"><select class="form-select form-select-sm" name="date" onchange="this.form.submit()">' . sel($dates, $date, false) . '</select></div></form>';
    $mine = all('SELECT e.*, c.name cname, s.name sname, p.name pname, p.start_time FROM timetable_entries e JOIN classes c ON c.id=e.class_id JOIN subjects s ON s.id=e.subject_id JOIN periods p ON p.id=e.period_id WHERE e.version_id=? AND e.teacher_id=? AND e.day=? ORDER BY p.sort', [$pub['id'], $me, (int)date('N', strtotime($date))]);
    if (!$mine) echo '<div class="small text-muted">' . e(t('You have no lessons that day.')) . '</div>';
    foreach ($mine as $l) {
        $cands = tt_swap_candidates($l, $date);
        echo '<div class="border rounded-3 p-2 mb-2"><div><b>' . e(substr($l['start_time'], 0, 5)) . ' · ' . e($l['cname']) . '</b> · ' . e($l['sname']) . '</div>';
        if (!$cands) echo '<div class="small text-muted">' . e(t('No colleague of this class is free to swap.')) . '</div>';
        foreach ($cands as $c) echo '<form method="post" action="' . e(url('sms/timetable', ['a' => 'swap_request'])) . '" class="d-flex flex-wrap gap-2 align-items-center small border-top pt-2 mt-2">' . csrf_field() . '<input type="hidden" name="date" value="' . e($date) . '"><input type="hidden" name="entry_a" value="' . (int)$l['id'] . '"><input type="hidden" name="entry_b" value="' . (int)$c['id'] . '"><span class="flex-grow-1"><i class="bi bi-arrow-left-right"></i> ' . e(t('with :t (:s at :h)', ['t' => $c['tname'], 's' => $c['sname'], 'h' => substr($c['start_time'], 0, 5)])) . '</span><input class="form-control form-control-sm" style="max-width:180px" name="note" maxlength="500" placeholder="' . e(t('Message (optional)')) . '"><button class="btn btn-sm btn-outline-primary">' . e(t('Ask')) . '</button></form>';
        echo '</div>';
    }
    echo '</div></div></div><div class="col-lg-6"><div class="card shadow-sm"><div class="card-body"><h2 class="h6">' . e(t('My requests')) . '</h2>';
    $list = all('SELECT sw.*, ua.name aname, ub.name bname, ca.name cname, pa.start_time ta, pb.start_time tb, sa.name sa, sb.name sb FROM lesson_swaps sw JOIN users ua ON ua.id=sw.requester_id JOIN users ub ON ub.id=sw.target_id JOIN timetable_entries ea ON ea.id=sw.entry_a JOIN timetable_entries eb ON eb.id=sw.entry_b JOIN classes ca ON ca.id=ea.class_id JOIN periods pa ON pa.id=ea.period_id JOIN periods pb ON pb.id=eb.period_id JOIN subjects sa ON sa.id=ea.subject_id JOIN subjects sb ON sb.id=eb.subject_id WHERE sw.school_id=? AND (sw.requester_id=? OR sw.target_id=?) AND sw.date >= CURDATE() - INTERVAL 7 DAY ORDER BY sw.date DESC, sw.id DESC LIMIT 30', [$sid, $me, $me]);
    foreach ($list as $s) {
        $incoming = (int)$s['target_id'] === $me;
        echo '<div class="border-bottom py-2 small"><div class="d-flex justify-content-between gap-2"><b>' . e(fdate($s['date'])) . ' · ' . e($s['cname']) . '</b>' . badge($s['status']) . '</div>'
            . '<div>' . e(t(':a (:sa, :ta) ⇄ :b (:sb, :tb)', ['a' => $s['aname'], 'sa' => $s['sa'], 'ta' => substr($s['ta'], 0, 5), 'b' => $s['bname'], 'sb' => $s['sb'], 'tb' => substr($s['tb'], 0, 5)])) . '</div>' . ($s['note'] ? '<div class="text-muted">“' . e($s['note']) . '”</div>' : '');
        if ($incoming && $s['status'] === 'pending') echo '<div class="d-flex gap-2 mt-1">' . post_button(url('sms/timetable', ['a' => 'swap_answer']), e(t('Accept')), 'btn-sm btn-success', '', ['id' => $s['id'], 'decision' => 'accept']) . post_button(url('sms/timetable', ['a' => 'swap_answer']), e(t('Decline')), 'btn-sm btn-outline-secondary', '', ['id' => $s['id'], 'decision' => 'decline']) . '</div>';
        if (!$incoming && in_array($s['status'], ['pending', 'accepted'], true)) echo '<div class="mt-1">' . post_button(url('sms/timetable', ['a' => 'swap_cancel']), e(t('Withdraw')), 'btn-sm btn-link text-danger p-0', t('Withdraw this request?'), ['id' => $s['id']]) . '</div>';
        echo '</div>';
    }
    if (!$list) echo '<div class="small text-muted">' . e(t('No swap requests yet.')) . '</div>';
    echo '</div></div></div></div>';
    sms_layout_end();
    exit;
}

if (!can('timetable.manage')) {
    // Owners (view) see the published timetable by class
    $v = latest_published();
    $cls = int_in('class') ?: (int) val('SELECT id FROM classes WHERE school_id=? ORDER BY name LIMIT 1', [$sid]);
    sms_layout_start(t('Timetable'), $v ? $v['name'] : '');
    echo '<form class="mb-3" action="index.php"><input type="hidden" name="r" value="sms/timetable"><select class="form-select form-select-sm w-auto" name="class" onchange="this.form.submit()">' . sel(classes_list(), $cls, false) . '</select></form>';
    if ($v) echo '<div class="mb-2"><a class="btn btn-sm btn-light" target="_blank" href="' . e(url('sms/timetable', ['a' => 'pdf', 'mode' => 'class', 'key' => $cls])) . '"><i class="bi bi-file-earmark-pdf"></i> PDF</a></div>';
    if ($v && $cls) {
        $entries = tt_entries((int)$v['id'], 'class', $cls);
        echo '<div class="card shadow-sm"><div class="card-body"><div class="d-none d-md-block">' . tt_grid((int)$v['id'], 'class', $cls, false) . '</div><div class="d-md-none">' . tt_daylist($entries, 'class') . '</div>' . tt_legend($entries, 'class') . '</div></div>';
    } else echo empty_state(t('No timetable has been published yet.'), 'calendar');
    sms_layout_end();
    exit;
}

// ----------------------------------------------------------------- Admin actions
if (is_post()) {
    csrf_check();
    if ($a === 'generate') {
        $lockFrom = int_in('lock_from') ?: null;
        if ($lockFrom) tfind('timetable_versions', $lockFrom);
        if (!school_has('solver') && post('engine') !== 'manual') {
            flash('warning', t('The automatic solver is part of the Professional plan. A blank draft was created for manual timetabling.'));
            $vid = insert('timetable_versions', ['school_id' => $sid, 'term_id' => current_term()['id'] ?? null, 'name' => post('name') ?: t('Manual timetable'), 'solver' => 'manual', 'created_by' => uid()]);
            redirect(url('sms/timetable', ['a' => 'version', 'id' => $vid]));
        }
        if (post('engine') === 'manual') {
            $vid = insert('timetable_versions', ['school_id' => $sid, 'term_id' => current_term()['id'] ?? null, 'name' => post('name') ?: t('Manual timetable'), 'solver' => 'manual', 'created_by' => uid()]);
            audit('timetable.create_manual', 'timetable_version', $vid);
            redirect(url('sms/timetable', ['a' => 'version', 'id' => $vid]));
        }
        @set_time_limit(120);
        $P = tt_build_problem($sid, $lockFrom);
        try {
            $res = config('solver.engine') === 'ortools' && empty($P['php_only']) ? tt_solve_ortools($P) : tt_solve_php($P);
        } catch (Throwable $e) {
            log_line('solver.log', $e->getMessage());
            flash('warning', t('The OR-Tools service is unavailable; the built-in solver was used.'));
            $res = tt_solve_php($P);
        }
        $vid = tt_store_result($sid, $P, $res, post('name') ?: (t('Generated') . ' ' . date('d/m H:i')), current_term()['id'] ?? null, uid());
        audit('timetable.generate', 'timetable_version', $vid, $res['status'] === 'ok' ? 'success' : 'failure', ['status' => $res['status'], 'stats' => $res['stats']]);
        flash($res['status'] === 'ok' ? 'success' : 'warning', $res['status'] === 'ok' ? t('A valid timetable was generated with no hard conflicts.') : t('The constraints cannot all be satisfied. Nothing clashes, but some lessons are unplaced — see diagnostics.'));
        redirect(url('sms/timetable', ['a' => 'version', 'id' => $vid]));
    }
    if ($a === 'bell') {
        if ($err = setup_bell_schedule($sid, $_POST, (bool) post('reset'))) { flash('error', $err); redirect(url('sms/timetable')); }
        flash('success', t('School day rebuilt. Generate the timetable again to use the new periods.'));
        redirect(url('sms/timetable'));
    }
    if ($a === 'constraint_add') {
        $kind = post('kind');
        $params = json_decode((string)post('params', '{}'), true) ?: [];
        if ($kind === 'teacher_max_day' && int_in('teacher_id')) {
            $tch = tfind('users', int_in('teacher_id'));
            $params = ['teacher_id' => (int)$tch['id'], 'max' => max(1, min(12, int_in('mx', 5)))];
            $_POST['note'] = t(':t teaches at most :n periods a day.', ['t' => $tch['name'], 'n' => $params['max']]);
        }
        if ($kind === 'teacher_unavailable' && int_in('teacher_id')) {
            $tch = tfind('users', int_in('teacher_id'));
            $day = int_in('day');
            if (!in_array($day, tt_all_days($sid), true)) { flash('error', t('Choose a school day.')); redirect(url('sms/timetable') . '#tt-step3'); }
            $part = in_array(post('part'), ['all', 'morning', 'afternoon'], true) ? post('part') : 'all';
            $params = ['teacher_id' => (int)$tch['id'], 'day' => $day, 'part' => $part];
            $_POST['hard'] = 1;
            $_POST['note'] = t(':t is not available on :d (:p).', ['t' => $tch['name'], 'd' => day_name($day), 'p' => t(['all' => 'whole day', 'morning' => 'morning', 'afternoon' => 'afternoon'][$part])]);
        }
        if ($kind === 'subject_morning' && int_in('subject_id')) {
            $sub = tfind('subjects', int_in('subject_id'));
            $params = ['subject_id' => (int)$sub['id']];
            $_POST['hard'] = 0;
            $_POST['note'] = t('Prefer :s in the morning.', ['s' => $sub['name']]);
        }
        if (!in_array($kind, ['teacher_unavailable', 'teacher_max_day', 'subject_morning'], true)) abort(400);
        insert('timetable_constraints', ['school_id' => $sid, 'kind' => $kind, 'params' => json_encode($params), 'hard' => (int)post('hard'), 'weight' => max(1, (int)post('weight', 1)), 'note' => mb_substr((string)post('note'), 0, 255), 'source' => post('source') === 'ai' ? 'ai' : 'admin']);
        if ($kind === 'teacher_unavailable' && !empty($params['teacher_id'])) {
            // Also reflect on the teacher availability grid for hard unavailability
            foreach (tt_teaching_periods($sid) as $p) {
                if ($params['part'] === 'all' || ($params['part'] === 'morning' && $p['start_time'] < '12:00:00') || ($params['part'] === 'afternoon' && $p['start_time'] >= '12:00:00')) {
                    q('INSERT IGNORE INTO teacher_unavailability (school_id, teacher_id, day, period_id) VALUES (?,?,?,?)', [$sid, (int)$params['teacher_id'], (int)$params['day'], $p['id']]);
                }
            }
        }
        audit('timetable.constraint_add', 'timetable_constraint', null, 'success', ['kind' => $kind]);
        flash('success', t('Rule added. It will be used the next time you create a timetable.'));
        redirect(url('sms/timetable') . '#tt-step3');
    }
    if ($a === 'constraint_del') {
        $c = tfind('timetable_constraints', int_in('id'));
        q('DELETE FROM timetable_constraints WHERE id=?', [$c['id']]);
        // An unavailability rule also blocked periods on the teacher's availability grid; free them again
        $p = json_decode((string)$c['params'], true) ?: [];
        if ($c['kind'] === 'teacher_unavailable' && !empty($p['teacher_id']) && !empty($p['day'])) {
            foreach (tt_teaching_periods($sid) as $per) {
                if (($p['part'] ?? 'all') === 'all' || ($p['part'] === 'morning' && $per['start_time'] < '12:00:00') || ($p['part'] === 'afternoon' && $per['start_time'] >= '12:00:00')) {
                    q('DELETE FROM teacher_unavailability WHERE school_id=? AND teacher_id=? AND day=? AND period_id=?', [$sid, (int)$p['teacher_id'], (int)$p['day'], $per['id']]);
                }
            }
        }
        flash('success', t('Rule removed.'));
        redirect(url('sms/timetable') . '#tt-step3');
    }
    if ($a === 'entry_save') {
        $id = int_in('id');
        $vid = $id ? (int)tfind('timetable_entries', $id)['version_id'] : int_in('version');
        $v = tfind('timetable_versions', $vid);
        if ($v['status'] !== 'draft') { flash('error', t('Only draft versions can be edited. Duplicate the published version first.')); back(); }
        $d = ['class_id' => (int)tfind('classes', int_in('class_id'))['id'], 'subject_id' => (int)tfind('subjects', int_in('subject_id'))['id'], 'teacher_id' => int_in('teacher_id') ?: null, 'room_id' => int_in('room_id') ?: null, 'day' => int_in('day'), 'period_id' => (int)tfind('periods', int_in('period_id'))['id'], 'locked' => post('locked') ? 1 : 0];
        if ($d['teacher_id']) tfind('users', $d['teacher_id']);
        if ($d['room_id']) tfind('rooms', $d['room_id']);
        // Conflict check before saving (SMS-FR-034)
        $clash = [];
        $base = 'SELECT COUNT(*) FROM timetable_entries WHERE version_id=? AND day=? AND period_id=? AND id<>?';
        $args = [$vid, $d['day'], $d['period_id'], $id];
        // A class split into streams may have one lesson per stream at the same time (arts beside science)
        $split = (int) val('SELECT split_streams FROM classes WHERE id=?', [$d['class_id']]) === 1;
        $myStream = $split ? ((string) val('SELECT stream FROM subjects WHERE id=?', [$d['subject_id']]) ?: 'general') : 'general';
        foreach (all('SELECT s.stream FROM timetable_entries e JOIN subjects s ON s.id=e.subject_id WHERE e.version_id=? AND e.day=? AND e.period_id=? AND e.id<>? AND e.class_id=?', array_merge($args, [$d['class_id']])) as $other) {
            $os = $split ? ($other['stream'] ?: 'general') : 'general';
            if ($myStream === 'general' || $os === 'general' || $os === $myStream) { $clash[] = t('class already has a lesson'); break; }
        }
        if ($d['teacher_id'] && val($base . ' AND teacher_id=?', array_merge($args, [$d['teacher_id']]))) $clash[] = t('teacher is already teaching');
        if ($d['room_id'] && val($base . ' AND room_id=?', array_merge($args, [$d['room_id']]))) $clash[] = t('room is occupied');
        if ($d['teacher_id'] && val('SELECT 1 FROM teacher_unavailability WHERE teacher_id=? AND day=? AND period_id=?', [$d['teacher_id'], $d['day'], $d['period_id']])) $clash[] = t('teacher is unavailable');
        if ($clash && !post('force')) {
            flash('error', t('Hard conflict: :c. Choose another slot (or save as a draft clash to resolve later).', ['c' => implode(', ', $clash)]));
            back();
        }
        if ($id) update('timetable_entries', $d, 'id=? AND school_id=?', [$id, $sid]);
        else $id = insert('timetable_entries', $d + ['school_id' => $sid, 'version_id' => $vid]);
        update('timetable_versions', ['hard_conflicts' => count(tt_conflicts($vid))], 'id=?', [$vid]);
        audit('timetable.entry_save', 'timetable_entry', $id, 'success', ['version' => $vid, 'clash' => $clash]);
        flash($clash ? 'warning' : 'success', $clash ? t('Saved with a conflict — this version cannot be published until it is resolved.') : t('Saved.'));
        redirect(url('sms/timetable', ['a' => 'version', 'id' => $vid, 'mode' => 'class', 'key' => $d['class_id']]));
    }
    if ($a === 'entry_delete' || $a === 'entry_lock') {
        $en = tfind('timetable_entries', int_in('id'));
        $v = tfind('timetable_versions', $en['version_id']);
        if ($v['status'] !== 'draft') abort(403);
        if ($a === 'entry_delete') q('DELETE FROM timetable_entries WHERE id=?', [$en['id']]);
        else update('timetable_entries', ['locked' => $en['locked'] ? 0 : 1], 'id=?', [$en['id']]);
        update('timetable_versions', ['hard_conflicts' => count(tt_conflicts((int)$v['id']))], 'id=?', [$v['id']]);
        redirect(url('sms/timetable', ['a' => 'version', 'id' => $v['id'], 'mode' => 'class', 'key' => $en['class_id']]));
    }
    if ($a === 'lock_class') {
        $v = tfind('timetable_versions', int_in('id'));
        q('UPDATE timetable_entries SET locked=? WHERE version_id=? AND class_id=? AND school_id=?', [post('lock') ? 1 : 0, $v['id'], int_in('class'), $sid]);
        flash('success', t('Updated locks.'));
        back();
    }
    if ($a === 'publish') {
        $v = tfind('timetable_versions', int_in('id'));
        $conf = tt_conflicts((int)$v['id']);
        if ($conf) {
            audit('timetable.publish_blocked', 'timetable_version', $v['id'], 'denied', ['conflicts' => count($conf)]);
            flash('error', t('Publication blocked: :n hard conflict(s) must be resolved first.', ['n' => count($conf)]));
            back();
        }
        $diag = json_decode((string)$v['diagnostics'], true) ?: [];
        $hasProps = (int) val('SELECT COUNT(*) FROM tt_proposals WHERE version_id=?', [$v['id']]);
        $missing = $hasProps ? (int) val("SELECT COUNT(*) FROM tt_proposals WHERE version_id=? AND status<>'accepted'", [$v['id']]) : count($diag['unplaced'] ?? []);
        if ($missing && !post('accept_incomplete')) { flash('error', t('Some lessons are unplaced. Tick “Publish incomplete timetable” to confirm.')); back(); }
        tx(function () use ($v, $sid) {
            q("UPDATE timetable_versions SET status='archived' WHERE school_id=? AND status='published'", [$sid]);
            update('timetable_versions', ['status' => 'published', 'published_by' => uid(), 'published_at' => date('Y-m-d H:i:s'), 'hard_conflicts' => 0], 'id=?', [$v['id']]);
        });
        audit('timetable.publish', 'timetable_version', $v['id']);
        $teachers = array_column(all('SELECT DISTINCT teacher_id FROM timetable_entries WHERE version_id=? AND teacher_id IS NOT NULL', [$v['id']]), 'teacher_id');
        notify_many('sms', $teachers, t('New timetable published'), $v['name'], url('sms/timetable', ['a' => 'mine']));
        flash('success', t('Timetable published. Teachers have been notified.'));
        redirect(url('sms/timetable', ['a' => 'version', 'id' => $v['id']]));
    }
    if ($a === 'duplicate' || $a === 'archive') {
        $v = tfind('timetable_versions', int_in('id'));
        if ($a === 'archive') {
            update('timetable_versions', ['status' => 'archived'], 'id=?', [$v['id']]);
            audit('timetable.archive', 'timetable_version', $v['id']);
            redirect(url('sms/timetable'));
        }
        $nid = tx(function () use ($v, $sid) {
            $nid = insert('timetable_versions', ['school_id' => $sid, 'term_id' => $v['term_id'], 'name' => $v['name'] . ' (' . t('copy') . ')', 'solver' => 'manual', 'diagnostics' => $v['diagnostics'], 'created_by' => uid()]);
            q('INSERT INTO timetable_entries (school_id, version_id, class_id, subject_id, teacher_id, room_id, day, period_id, locked) SELECT school_id, ?, class_id, subject_id, teacher_id, room_id, day, period_id, locked FROM timetable_entries WHERE version_id=?', [$nid, $v['id']]);
            return $nid;
        });
        audit('timetable.duplicate', 'timetable_version', $nid, 'success', ['from' => $v['id']]);
        redirect(url('sms/timetable', ['a' => 'version', 'id' => $nid]));
    }
    if ($a === 'sheet_import') {
        $f = $_FILES['sheet'] ?? null;
        $ext = strtolower(pathinfo((string)($f['name'] ?? ''), PATHINFO_EXTENSION));
        if (!$f || $f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) { flash('error', t('Choose the filled Excel file first.')); redirect(url('sms/timetable') . '#tt-sheet'); }
        if (!in_array($ext, ['xlsx', 'csv'], true) || $f['size'] > 2 * 1024 * 1024) { flash('error', t('Upload the sheet as an Excel (.xlsx) or CSV file, under 2 MB.')); redirect(url('sms/timetable') . '#tt-sheet'); }
        try { $rows = $ext === 'csv' ? csv_read($f['tmp_name']) : xlsx_read($f['tmp_name'], t('Teachers')); }
        catch (Throwable $e) { flash('error', $e->getMessage()); redirect(url('sms/timetable') . '#tt-sheet'); }
        $parsed = tt_sheet_parse($rows, $sid);
        $_SESSION['tt_sheet'] = ['parsed' => $parsed, 'file' => mb_substr((string)$f['name'], 0, 120), 'at' => time()];
        audit('timetable.sheet_uploaded', 'school', $sid, 'success', ['teachers' => count($parsed['teachers']), 'errors' => count($parsed['errors'])]);
        redirect(url('sms/timetable', ['a' => 'sheet_review']));
    }
    if ($a === 'sheet_apply') {
        $s = $_SESSION['tt_sheet'] ?? null;
        if (!$s || $s['parsed']['errors'] || !$s['parsed']['teachers']) { flash('error', t('Upload a sheet without errors first.')); redirect(url('sms/timetable') . '#tt-sheet'); }
        $plan = tt_sheet_allocate($s['parsed'], $sid);
        $res0 = tt_sheet_apply($s['parsed'], $plan, $sid, uid());
        unset($_SESSION['tt_sheet']);
        audit('timetable.sheet_applied', 'school', $sid, 'success', ['teachers' => count($s['parsed']['teachers']), 'assignments_changed' => $res0['assignments_changed']]);
        if (!school_has('solver')) { flash('warning', t('Availability and classes were saved. Automatic creation is part of the Professional plan, so the timetable itself must be filled in by hand.')); redirect(url('sms/timetable')); }
        @set_time_limit(120);
        $P = tt_build_problem($sid);
        $P['priority_daily'] = true;   // clash rule: the teacher with more periods a day keeps the day
        $P['source'] = 'sheet';
        $res = tt_solve_php($P);
        $vid = tt_store_result($sid, $P, $res, t('From teachers’ sheet') . ' ' . date('d/m H:i'), current_term()['id'] ?? null, uid());
        $n = tt_build_proposals($vid, $res['unplaced_units'] ?? [], $sid);
        audit('timetable.generate', 'timetable_version', $vid, $res['status'] === 'ok' ? 'success' : 'failure', ['source' => 'sheet', 'proposals' => $n]);
        flash($n ? 'warning' : 'success', $n ? t('Timetable created from the sheet. :n lesson(s) did not fit; their teachers have been asked to choose one of the proposed times.', ['n' => $n]) : t('Timetable created from the sheet with every lesson placed and no clashes.'));
        redirect(url('sms/timetable', ['a' => 'version', 'id' => $vid]));
    }
    if ($a === 'proposal_place') {
        $p = one('SELECT * FROM tt_proposals WHERE id=? AND school_id=?', [int_in('id'), $sid]) ?: abort(404);
        $v = tfind('timetable_versions', (int)$p['version_id']);
        if ($v['status'] !== 'draft') { flash('error', t('Only draft versions can be edited. Duplicate the published version first.')); back(); }
        if (tt_proposal_place($p, int_in('option'), uid())) {
            update('timetable_versions', ['hard_conflicts' => count(tt_conflicts((int)$v['id']))], 'id=?', [$v['id']]);
            notify('sms', (int)$p['teacher_id'], t('A lesson was added to your timetable'), (string) val('SELECT name FROM classes WHERE id=?', [$p['class_id']]) . ' · ' . (string) val('SELECT name FROM subjects WHERE id=?', [$p['subject_id']]), url('sms/timetable', ['a' => 'proposals']));
            audit('timetable.proposal_placed', 'tt_proposal', $p['id']);
            flash('success', t('Lesson placed. The teacher has been told.'));
        } else flash('error', t('That time has just been taken. Please choose another one.'));
        redirect(url('sms/timetable', ['a' => 'version', 'id' => $v['id']]));
    }
    if ($a === 'availability_self') {
        update('schools', ['availability_self' => post('on') ? 1 : 0], 'id=?', [$sid]);
        audit('timetable.availability_self_setting', 'school', $sid, 'success', ['on' => (bool)post('on')]);
        flash('success', t('Saved.'));
        redirect(url('sms/timetable') . '#tt-step3');
    }
    if ($a === 'swap_decide') {
        $sw = one('SELECT * FROM lesson_swaps WHERE id=? AND school_id=?', [int_in('id'), $sid]) ?: abort(404);
        if ($sw['status'] !== 'accepted') { flash('error', t('This swap is not waiting for approval.')); back(); }
        $ok = post('decision') === 'approve';
        // Re-check at approval time: the timetable or other swaps may have changed since the request
        if ($ok && !tt_swap_valid($sw)) { update('lesson_swaps', ['status' => 'rejected', 'decided_by' => uid(), 'updated_at' => date('Y-m-d H:i:s')], 'id=?', [$sw['id']]); flash('error', t('This swap is no longer possible (the timetable changed, or a teacher is now busy). It was rejected.')); redirect(url('sms/timetable', ['a' => 'swaps'])); }
        update('lesson_swaps', ['status' => $ok ? 'approved' : 'rejected', 'decided_by' => uid(), 'updated_at' => date('Y-m-d H:i:s')], 'id=?', [$sw['id']]);
        foreach ([(int)$sw['requester_id'], (int)$sw['target_id']] as $u) notify('sms', $u, $ok ? t('Lesson swap approved') : t('Lesson swap not approved'), fdate($sw['date']), url('sms/timetable', ['a' => 'mine']));
        audit('timetable.swap_' . ($ok ? 'approved' : 'rejected'), 'lesson_swap', $sw['id']);
        flash('success', $ok ? t('Swap approved. Both teachers have been told.') : t('Swap rejected. Both teachers have been told.'));
        redirect(url('sms/timetable', ['a' => 'swaps']));
    }
    if ($a === 'substitute') {
        $en = tfind('timetable_entries', int_in('entry'));
        $sub = tfind('users', int_in('substitute'));
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)post('date')) ? post('date') : date('Y-m-d');
        $id = insert('substitute_assignments', ['school_id' => $sid, 'entry_id' => $en['id'], 'date' => $date, 'original_teacher_id' => (int)$en['teacher_id'], 'substitute_id' => $sub['id'], 'created_by' => uid()]);
        notify('sms', (int)$sub['id'], t('Substitution request'), t('Please cover a lesson on :d.', ['d' => fdate($date)]), url('sms/timetable', ['a' => 'mine']), ['email']);
        audit('timetable.substitute', 'substitute_assignment', $id);
        flash('success', t('Substitute assigned and notified.'));
        redirect(url('sms/timetable', ['a' => 'substitutes']));
    }
}

if ($a === 'entry') {
    $id = int_in('id');
    $en = $id ? tfind('timetable_entries', $id) : ['version_id' => int_in('version'), 'day' => int_in('day'), 'period_id' => int_in('period'), 'class_id' => int_in('class'), 'teacher_id' => int_in('teacher'), 'room_id' => int_in('room'), 'subject_id' => 0, 'locked' => 0];
    $v = tfind('timetable_versions', $en['version_id']);
    sms_layout_start($id ? t('Edit lesson') : t('Add lesson'), $v['name']);
    $periods = pairs('SELECT id, CONCAT(name, " (", TIME_FORMAT(start_time, "%H:%i"), ")") FROM periods WHERE school_id=? AND is_break=0 ORDER BY sort', [$sid]);
    $dayOpts = [];
    foreach (tt_all_days($sid) as $d) $dayOpts[$d] = day_name($d);
    ?>
    <form method="post" action="<?= e(url('sms/timetable', ['a' => 'entry_save'])) ?>" class="card shadow-sm" style="max-width:720px"><div class="card-body row g-3"><?= csrf_field() ?>
      <input type="hidden" name="id" value="<?= (int)$id ?>"><input type="hidden" name="version" value="<?= (int)$v['id'] ?>">
      <div class="col-md-6"><label class="form-label"><?= e(t('Class')) ?></label><select class="form-select" name="class_id" required><?= sel(classes_list(), $en['class_id']) ?></select></div>
      <div class="col-md-6"><label class="form-label"><?= e(t('Subject')) ?></label><select class="form-select" name="subject_id" required><?= sel(subjects_list(), $en['subject_id']) ?></select></div>
      <div class="col-md-6"><label class="form-label"><?= e(t('Teacher')) ?></label><select class="form-select" name="teacher_id"><?= sel(teachers_list(), $en['teacher_id']) ?></select></div>
      <div class="col-md-6"><label class="form-label"><?= e(t('Room')) ?></label><select class="form-select" name="room_id"><?= sel(pairs('SELECT id, name FROM rooms WHERE school_id=? ORDER BY name', [$sid]), $en['room_id']) ?></select></div>
      <div class="col-md-6"><label class="form-label"><?= e(t('Day')) ?></label><select class="form-select" name="day" required><?= sel($dayOpts, $en['day'], false) ?></select></div>
      <div class="col-md-6"><label class="form-label"><?= e(t('Period')) ?></label><select class="form-select" name="period_id" required><?= sel($periods, $en['period_id'], false) ?></select></div>
      <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" name="locked" value="1" id="lk"<?= $en['locked'] ? ' checked' : '' ?>><label class="form-check-label" for="lk"><?= e(t('Lock this lesson (kept when regenerating)')) ?></label></div>
        <div class="form-check"><input class="form-check-input" type="checkbox" name="force" value="1" id="fc"><label class="form-check-label text-danger" for="fc"><?= e(t('Save even if it clashes (blocks publication until resolved)')) ?></label></div></div>
      <div class="col-12 d-flex gap-2"><button class="btn btn-primary"><?= e(t('Save')) ?></button><a class="btn btn-light" href="<?= e(url('sms/timetable', ['a' => 'version', 'id' => $v['id']])) ?>"><?= e(t('Cancel')) ?></a>
    </div></div></form>
    <?php if ($id): ?>
      <div class="mt-2 d-flex gap-2"><?= post_button(url('sms/timetable', ['a' => 'entry_lock']), e($en['locked'] ? t('Unlock') : t('Lock')), 'btn-sm btn-outline-secondary', '', ['id' => $id]) ?> <?= post_button(url('sms/timetable', ['a' => 'entry_delete']), e(t('Delete lesson')), 'btn-sm btn-outline-danger', t('Delete this lesson?'), ['id' => $id]) ?></div>
    <?php endif;
    sms_layout_end();
    exit;
}

if ($a === 'version') {
    $v = tfind('timetable_versions', int_in('id'));
    $mode = in_array(get('mode'), ['class', 'teacher', 'room'], true) ? get('mode') : 'class';
    $opts = ['class' => classes_list(), 'teacher' => teachers_list(), 'room' => pairs('SELECT id, name FROM rooms WHERE school_id=? ORDER BY name', [$sid])][$mode];
    $key = int_in('key') ?: (int) array_key_first($opts);
    $conf = tt_conflicts((int)$v['id']);
    $clashIds = [];
    foreach ($conf as $c) $clashIds = array_merge($clashIds, $c['entry_ids']);
    $diag = json_decode((string)$v['diagnostics'], true) ?: [];
    $statusHelp = ['draft' => t('Draft: only administrators can see it. Check it, fix anything in red, then publish.'), 'published' => t('Published: teachers, parents and students see this timetable.'), 'archived' => t('Archived: an old version, kept for reference.')][$v['status']] ?? '';
    sms_layout_start($v['name'], $statusHelp);
    echo '<div class="mb-2 no-print"><a class="small" href="' . e(url('sms/timetable')) . '"><i class="bi bi-arrow-left"></i> ' . e(t('Timetable builder')) . '</a></div>';
    // Summary in one sentence: can this be published?
    $placed = (int) val('SELECT COUNT(*) FROM timetable_entries WHERE version_id=?', [$v['id']]);
    $props = all('SELECT p.*, c.name cname, s.name sname, u.name tname FROM tt_proposals p JOIN classes c ON c.id=p.class_id JOIN subjects s ON s.id=p.subject_id JOIN users u ON u.id=p.teacher_id WHERE p.version_id=? ORDER BY p.status=\'pending\' DESC, u.name', [$v['id']]);
    // Lessons still missing = proposals not yet accepted (sheet imports), else what the generator could not place
    $unplacedN = $props ? count(array_filter($props, fn($p) => $p['status'] !== 'accepted')) : count($diag['unplaced'] ?? []);
    if ($v['status'] === 'draft') {
        if ($conf) echo '<div class="alert alert-danger d-flex gap-3 align-items-start"><i class="bi bi-x-octagon fs-4"></i><div><b>' . e(t('Not ready yet: :n clash(es) to fix.', ['n' => count($conf)])) . '</b><div class="small">' . e(t('A clash means a teacher, class or room is in two places at once. Click a lesson below to move it.')) . '</div></div></div>';
        elseif ($unplacedN) echo '<div class="alert alert-warning d-flex gap-3 align-items-start"><i class="bi bi-exclamation-triangle fs-4"></i><div><b>' . e(t(':p lessons placed, :n could not be placed.', ['p' => $placed, 'n' => $unplacedN])) . '</b><div class="small">' . e(t('Nothing clashes, but some lessons have no slot. See “What could not be done” below, fix the cause and create the timetable again, or add the missing lessons by hand.')) . '</div></div></div>';
        else echo '<div class="alert alert-success d-flex gap-3 align-items-start"><i class="bi bi-check-circle fs-4"></i><div><b>' . e(t('Ready to publish: all :p lessons placed, no clashes.', ['p' => $placed])) . '</b><div class="small">' . e(t('Check a few classes and teachers below. When you are happy, click Publish: teachers are notified and parents see it straight away.')) . '</div></div></div>';
    }
    echo '<div class="d-flex flex-wrap gap-2 mb-3 no-print"><div class="btn-group btn-group-sm">';
    foreach (['class' => 'By class', 'teacher' => 'By teacher', 'room' => 'By room'] as $m => $l) echo '<a class="btn ' . ($m === $mode ? 'btn-primary' : 'btn-light') . '" href="' . e(url('sms/timetable', ['a' => 'version', 'id' => $v['id'], 'mode' => $m])) . '">' . e(t($l)) . '</a>';
    echo '</div><form action="index.php"><input type="hidden" name="r" value="sms/timetable"><input type="hidden" name="a" value="version"><input type="hidden" name="id" value="' . (int)$v['id'] . '"><input type="hidden" name="mode" value="' . e($mode) . '"><select class="form-select form-select-sm" name="key" onchange="this.form.submit()">' . sel($opts, $key, false) . '</select></form>';
    echo '<div class="ms-auto d-flex gap-2">';
    if ($v['status'] === 'draft') {
        echo '<form method="post" action="' . e(url('sms/timetable', ['a' => 'publish'])) . '" class="d-flex gap-2 align-items-center">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$v['id'] . '">' . ($unplacedN ? '<label class="small"><input type="checkbox" name="accept_incomplete" value="1"> ' . e(t('Publish incomplete timetable')) . '</label>' : '') . '<button class="btn btn-sm btn-success"' . ($conf ? ' disabled title="' . e(t('Resolve conflicts first')) . '"' : '') . '><i class="bi bi-send"></i> ' . e(t('Publish')) . '</button></form>';
        if ($mode === 'class') echo post_button(url('sms/timetable', ['a' => 'lock_class']), '<i class="bi bi-lock"></i> ' . e(t('Lock class')), 'btn-sm btn-outline-secondary', '', ['id' => $v['id'], 'class' => $key, 'lock' => 1]);
    }
    echo post_button(url('sms/timetable', ['a' => 'duplicate']), '<i class="bi bi-files"></i> ' . e(t('Duplicate')), 'btn-sm btn-light', '', ['id' => $v['id']]);
    if ($v['status'] !== 'archived') echo post_button(url('sms/timetable', ['a' => 'archive']), e(t('Archive')), 'btn-sm btn-light', t('Archive this version?'), ['id' => $v['id']]);
    echo '<a class="btn btn-sm btn-light" target="_blank" href="' . e(url('sms/timetable', ['a' => 'pdf', 'version' => $v['id'], 'mode' => $mode, 'key' => $key])) . '"><i class="bi bi-file-earmark-pdf"></i> PDF</a><a class="btn btn-sm btn-light" target="_blank" href="' . e(url('sms/timetable', ['a' => 'pdf', 'version' => $v['id'], 'mode' => $mode, 'all' => 1])) . '"><i class="bi bi-files"></i> ' . e(t('All (PDF)')) . '</a></div></div>';
    if ($conf) {
        echo '<div class="card shadow-sm border-danger mb-3"><div class="card-body"><h2 class="h6 text-danger"><i class="bi bi-exclamation-octagon"></i> ' . e(t('Clashes to fix')) . '</h2><ul class="mb-0">';
        foreach ($conf as $c) echo tt_conflict_html($c);
        echo '</ul></div></div>';
    }
    if ($props) {
        $pend = array_filter($props, fn($p) => $p['status'] !== 'accepted');
        echo '<div class="card shadow-sm mb-3' . ($pend ? ' border-warning' : '') . '"><div class="card-body"><h2 class="h6"><i class="bi bi-calendar-plus"></i> ' . e(t('Lessons waiting for a teacher’s choice')) . ' <span class="badge text-bg-' . ($pend ? 'warning' : 'success') . '">' . count($pend) . '</span></h2>'
            . '<div class="small text-muted mb-2">' . e(t('These lessons lost a clash to a teacher with more periods that day. Their teacher was offered the free times below; you can also place one yourself.')) . '</div>';
        foreach ($props as $p) {
            $opts = $v['status'] === 'draft' ? tt_proposal_options($p) : (json_decode((string)$p['options'], true) ?: []);
            echo '<div class="border-top py-2"><div class="d-flex flex-wrap justify-content-between gap-2"><div><b>' . e($p['tname']) . '</b> · ' . e($p['cname']) . ' · ' . e($p['sname']) . ((int)$p['len'] === 2 ? ' (' . e(t('double')) . ')' : '') . '</div>' . badge($p['status']) . '</div>';
            if ($p['status'] === 'pending' && $v['status'] === 'draft') {
                echo '<div class="d-flex flex-wrap gap-2 mt-1">';
                foreach ($opts as $i => $o) echo post_button(url('sms/timetable', ['a' => 'proposal_place']), e(day_name((int)$o['day']) . ' ' . $o['start'] . '–' . $o['end']), 'btn-sm btn-outline-primary', t('Place this lesson here?'), ['id' => $p['id'], 'option' => $i]);
                if (!$opts) echo '<span class="small text-muted">' . e(t('No free time left for this class and teacher. Move another lesson, or add it by hand.')) . '</span>';
                echo '</div>';
            } elseif ($p['status'] === 'accepted' && ($c = json_decode((string)$p['chosen'], true))) echo '<div class="small text-success"><i class="bi bi-check-circle"></i> ' . e(day_name((int)$c['day']) . ' · ' . $c['start'] . '–' . $c['end']) . '</div>';
            elseif ($p['status'] === 'declined') echo '<div class="small text-danger">' . e(t('The teacher cannot take any of these times.')) . '</div>';
            echo '</div>';
        }
        echo '</div></div>';
    }
    $gridEntries = tt_entries((int)$v['id'], $mode, $key);
    echo '<div class="card shadow-sm"><div class="card-body">' . tt_grid((int)$v['id'], $mode, $key, $v['status'] === 'draft', $clashIds) . tt_legend($gridEntries, $mode)
        . ($v['status'] === 'draft' ? '<div class="small text-muted mt-2 no-print"><i class="bi bi-info-circle"></i> ' . e(t('Click “Edit” on a lesson to move it, or “+” in an empty box to add one. Red = clash. The lock icon means the lesson stays where it is when you create the timetable again.')) . '</div>' : '') . '</div></div>';
    if ($diag) {
        echo '<div class="card shadow-sm mt-3 no-print"><div class="card-body"><h2 class="h6">' . e(empty($diag['diagnostics']) ? t('Generator report') : t('What could not be done')) . '</h2>';
        foreach ($diag['diagnostics'] ?? [] as $d) echo '<div class="d-flex gap-2 small mb-1"><i class="bi bi-' . ($d['level'] === 'error' ? 'x-circle text-danger' : 'exclamation-triangle text-warning') . '"></i><span>' . e($d['msg']) . '</span></div>';
        if (empty($diag['diagnostics'])) echo '<div class="small text-success"><i class="bi bi-check-circle"></i> ' . e(t('Every rule was respected: no teacher, class or room is double-booked, and everyone’s availability is respected.')) . '</div>';
        else echo '<div class="small text-muted mt-2">' . e(t('Usual fixes: assign a teacher to the subject, give an overloaded teacher fewer classes or more free time, or reduce periods per week in the curriculum. Then create the timetable again.')) . '</div>';
        if (!empty($diag['stats'])) echo '<details class="mt-2"><summary class="small text-muted">' . e(t('Details')) . '</summary><div class="small text-muted">' . e(t('Lessons to place')) . ': ' . (int)($diag['stats']['units'] ?? 0) . ' · ' . e(t('Free periods between a teacher’s lessons (lower is better)')) . ': ' . (int)($diag['stats']['teacher_gaps'] ?? 0) . ' · ' . e(t('Time taken')) . ': ' . e($diag['stats']['seconds'] ?? '') . 's · ' . e($diag['stats']['engine'] ?? '') . '</div></details>';
        if (!empty($diag['diagnostics'])) {
            if (get('explain')) {
                $txt = implode("\n", array_map(fn($d) => '- ' . $d['msg'], $diag['diagnostics']));
                $r = ai_run('timetable_explain', 'timetable_explain', ['diagnostics' => $txt]);
                echo '<div class="mt-3">' . ai_note($r) . '<div style="white-space:pre-wrap" class="small">' . e($r['text']) . '</div></div>';
            } else echo '<a class="btn btn-sm btn-outline-primary mt-2" href="' . e(url('sms/timetable', ['a' => 'version', 'id' => $v['id'], 'mode' => $mode, 'key' => $key, 'explain' => 1])) . '"><i class="bi bi-stars"></i> ' . e(t('Explain with AI')) . '</a>';
        }
        echo '</div></div>';
    }
    sms_layout_end();
    exit;
}

if ($a === 'sheet_template') {
    $bytes = tt_sheet_template($sid);
    audit('timetable.sheet_downloaded', 'school', $sid);
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="credora-teachers-availability.xlsx"');
    header('Content-Length: ' . strlen($bytes));
    echo $bytes;
    exit;
}

if ($a === 'sheet_review') {
    $s = $_SESSION['tt_sheet'] ?? null;
    if (!$s) redirect(url('sms/timetable') . '#tt-sheet');
    $parsed = $s['parsed'];
    $ok = !$parsed['errors'] && $parsed['teachers'];
    $plan = $ok ? tt_sheet_allocate($parsed, $sid) : null;
    $periods = tt_teaching_periods($sid);
    sms_layout_start(t('Check the teachers’ sheet'), $s['file']);
    echo '<div class="mb-2"><a class="small" href="' . e(url('sms/timetable')) . '"><i class="bi bi-arrow-left"></i> ' . e(t('Timetable builder')) . '</a></div>';
    if ($parsed['errors']) {
        echo '<div class="card shadow-sm border-danger mb-3"><div class="card-body"><h2 class="h6 text-danger"><i class="bi bi-x-octagon"></i> ' . e(t('Correct these lines in the sheet, then upload it again')) . '</h2>';
        foreach ($parsed['errors'] as [$line, $msg]) echo '<div class="tt-issue"><span class="badge text-bg-danger">' . ($line ? e(t('Line :n', ['n' => $line])) : '') . '</span><span>' . e($msg) . '</span></div>';
        echo '</div></div>';
    }
    if ($parsed['warnings']) {
        echo '<div class="card shadow-sm mb-3"><div class="card-body"><h2 class="h6"><i class="bi bi-exclamation-triangle text-warning"></i> ' . e(t('Worth a look')) . '</h2>';
        foreach ($parsed['warnings'] as [$line, $msg]) echo '<div class="small mb-1"><span class="badge text-bg-light">' . e(t('Line :n', ['n' => $line])) . '</span> ' . e($msg) . '</div>';
        echo '</div></div>';
    }
    // What each teacher wrote, as understood
    echo '<div class="card shadow-sm mb-3"><div class="card-body"><h2 class="h6">' . e(t(':n teacher(s) read from the sheet', ['n' => count($parsed['teachers'])])) . '</h2><div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th>' . e(t('Teacher')) . '</th><th>' . e(t('Subjects')) . '</th><th>' . e(t('Available days')) . '</th><th>' . e(t('Hours')) . '</th>' . ($plan ? '<th class="text-end">' . e(t('Periods given')) . '</th>' : '') . '</tr></thead><tbody>';
    foreach ($parsed['teachers'] as $tid => $t) {
        $hours = ($t['from'] ? substr($t['from'], 0, 5) : '') . ($t['from'] || $t['until'] ? '–' : '') . ($t['until'] ? substr($t['until'], 0, 5) : '');
        $over = $plan && $plan['load'][$tid] > $plan['cap'][$tid];
        echo '<tr><td><b>' . e($t['name']) . '</b>' . (tt_norm($t['sheet_name']) !== tt_norm($t['name']) ? '<div class="x-small text-muted">' . e(t('written “:n”', ['n' => $t['sheet_name']])) . '</div>' : '') . '</td><td class="small">' . e(implode(', ', $t['subjects'])) . '</td><td class="small">' . e(implode(', ', array_map(fn($d) => day_name($d), $t['days']))) . '</td><td class="small">' . e($hours ?: t('all day')) . ($t['max_day'] ? '<div class="x-small text-muted">' . e(t('max :n a day', ['n' => $t['max_day']])) . '</div>' : '') . '</td>'
            . ($plan ? '<td class="text-end"><span class="' . ($over ? 'text-danger fw-semibold' : '') . '">' . (int)$plan['load'][$tid] . '</span> / ' . (int)$plan['cap'][$tid] . '</td>' : '') . '</tr>';
    }
    echo '</tbody></table></div>' . ($plan ? '<div class="small text-muted">' . e(t('Periods given / periods the teacher is available in a week.')) . '</div>' : '') . '</div></div>';
    if ($plan) {
        if ($plan['issues']) { echo '<div class="card shadow-sm mb-3"><div class="card-body"><h2 class="h6"><i class="bi bi-info-circle text-primary"></i> ' . e(t('Before you continue')) . '</h2>'; foreach ($plan['issues'] as $m) echo '<div class="tt-issue"><i class="bi bi-exclamation-circle"></i><span>' . e($m) . '</span></div>'; echo '</div></div>'; }
        $names = array_column(all("SELECT u.id, u.name FROM users u WHERE u.school_id=?", [$sid]), 'name', 'id');
        $changes = array_filter($plan['alloc'], fn($x) => !$x['kept'] && $x['previous'] !== $x['teacher']);
        echo '<div class="card shadow-sm mb-3"><div class="card-body"><h2 class="h6">' . e(t('Classes allocated to teachers')) . '</h2><div class="small text-muted mb-2">' . e(t(':n change(s) from the current allocation are highlighted.', ['n' => count($changes)])) . '</div><div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th>' . e(t('Class')) . '</th><th>' . e(t('Subject')) . '</th><th class="text-end">' . e(t('Periods a week')) . '</th><th>' . e(t('Teacher')) . '</th></tr></thead><tbody>';
        foreach ($plan['alloc'] as $x) {
            $chg = !$x['kept'] && $x['previous'] !== $x['teacher'];
            echo '<tr' . ($chg ? ' class="table-warning"' : '') . '><td>' . e($x['cname']) . '</td><td>' . e($x['sname']) . '</td><td class="text-end">' . (int)$x['ppw'] . '</td><td>' . e($names[$x['teacher']] ?? '?') . ($chg ? '<div class="x-small text-muted">' . e($x['previous'] ? t('was :t', ['t' => $names[$x['previous']] ?? '?']) : t('new')) . '</div>' : '') . ($x['kept'] ? ' <span class="x-small text-muted">' . e(t('(not in the sheet, kept)')) . '</span>' : '') . '</td></tr>';
        }
        echo '</tbody></table></div></div></div>';
        echo '<form method="post" action="' . e(url('sms/timetable', ['a' => 'sheet_apply'])) . '" class="card shadow-sm border-primary"><div class="card-body">' . csrf_field()
            . '<h2 class="h6">' . e(t('Create the timetable')) . '</h2><ul class="small mb-3 ps-3"><li>' . e(t('Each teacher’s available days and hours are saved.')) . '</li><li>' . e(t('The classes above are allocated to the teachers.')) . '</li><li>' . e(t('A draft timetable is created. When two teachers compete for a day, the teacher with more periods that day keeps it.')) . '</li><li>' . e(t('Lessons that do not fit are proposed to their teacher on other free days and times; the teacher chooses one in the app.')) . '</li></ul>'
            . '<button class="btn btn-primary btn-lg"><i class="bi bi-magic"></i> ' . e(t('Save and create the timetable')) . '</button></div></form>';
    } else echo '<a class="btn btn-outline-primary" href="' . e(url('sms/timetable') . '#tt-sheet') . '">' . e(t('Upload the corrected sheet')) . '</a>';
    sms_layout_end();
    exit;
}

if ($a === 'swaps') {
    sms_layout_start(t('Lesson swaps'), t('Teachers agree a swap between themselves; you give the final approval.'));
    echo '<div class="mb-2"><a class="small" href="' . e(url('sms/timetable')) . '"><i class="bi bi-arrow-left"></i> ' . e(t('Timetable builder')) . '</a></div>';
    $list = all('SELECT sw.*, ua.name aname, ub.name bname, ca.name cname, pa.name pa, pb.name pb, sa.name sa, sb.name sb FROM lesson_swaps sw JOIN users ua ON ua.id=sw.requester_id JOIN users ub ON ub.id=sw.target_id JOIN timetable_entries ea ON ea.id=sw.entry_a JOIN timetable_entries eb ON eb.id=sw.entry_b JOIN classes ca ON ca.id=ea.class_id JOIN periods pa ON pa.id=ea.period_id JOIN periods pb ON pb.id=eb.period_id JOIN subjects sa ON sa.id=ea.subject_id JOIN subjects sb ON sb.id=eb.subject_id WHERE sw.school_id=? AND sw.date >= CURDATE() - INTERVAL 14 DAY ORDER BY sw.status=\'accepted\' DESC, sw.date DESC LIMIT 100', [$sid]);
    echo '<div class="card shadow-sm"><div class="list-group list-group-flush">';
    foreach ($list as $s) {
        echo '<div class="list-group-item"><div class="d-flex flex-wrap justify-content-between gap-2"><div><b>' . e(fdate($s['date'])) . ' · ' . e($s['cname']) . '</b> ' . badge($s['status']) . '<div class="small">' . e(t(':a gives :sa (:pa) and takes :sb (:pb) from :b.', ['a' => $s['aname'], 'sa' => $s['sa'], 'pa' => $s['pa'], 'sb' => $s['sb'], 'pb' => $s['pb'], 'b' => $s['bname']])) . '</div>' . ($s['note'] ? '<div class="small text-muted">“' . e($s['note']) . '”</div>' : '') . '</div>';
        if ($s['status'] === 'accepted') echo '<div class="d-flex gap-2 align-items-start">' . post_button(url('sms/timetable', ['a' => 'swap_decide']), '<i class="bi bi-check2"></i> ' . e(t('Approve')), 'btn-sm btn-success', '', ['id' => $s['id'], 'decision' => 'approve']) . post_button(url('sms/timetable', ['a' => 'swap_decide']), e(t('Reject')), 'btn-sm btn-outline-danger', t('Reject this swap?'), ['id' => $s['id'], 'decision' => 'reject']) . '</div>';
        echo '</div></div>';
    }
    if (!$list) echo '<div class="list-group-item">' . empty_state(t('No swap requests.'), 'arrow-left-right') . '</div>';
    echo '</div></div>';
    sms_layout_end();
    exit;
}

if ($a === 'substitutes') {
    $v = latest_published();
    $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)get('date')) ? get('date') : date('Y-m-d');
    $teacher = int_in('teacher');
    sms_layout_start(t('Substitute teachers'));
    echo '<form class="row g-2 mb-3" action="index.php"><input type="hidden" name="r" value="sms/timetable"><input type="hidden" name="a" value="substitutes"><div class="col-md-3"><input class="form-control" type="date" name="date" value="' . e($date) . '"></div><div class="col-md-4"><select class="form-select" name="teacher">' . sel(teachers_list(), $teacher, true, t('Absent teacher')) . '</select></div><div class="col-md-2"><button class="btn btn-primary w-100">' . e(t('Find lessons')) . '</button></div></form>';
    if (!$v) echo empty_state(t('Publish a timetable first.'));
    elseif ($teacher) {
        $dow = (int)date('N', strtotime($date));
        $lessons = all('SELECT e.*, p.name pname, c.name cname, s.name sname FROM timetable_entries e JOIN periods p ON p.id=e.period_id JOIN classes c ON c.id=e.class_id JOIN subjects s ON s.id=e.subject_id WHERE e.version_id=? AND e.teacher_id=? AND e.day=? ORDER BY p.sort', [$v['id'], $teacher, $dow]);
        if (!$lessons) echo empty_state(t('This teacher has no lessons that day.'));
        foreach ($lessons as $l) {
            $cands = tt_substitutes($l, $date);
            echo '<div class="card shadow-sm mb-2"><div class="card-body"><strong>' . e($l['pname']) . '</strong> · ' . e($l['cname']) . ' · ' . e($l['sname']) . '<div class="mt-2">';
            if (!$cands) echo '<span class="text-muted small">' . e(t('No free teacher in this period.')) . '</span>';
            foreach ($cands as $c) echo '<form method="post" action="' . e(url('sms/timetable', ['a' => 'substitute'])) . '" class="d-flex justify-content-between align-items-center border-bottom py-1">' . csrf_field() . '<input type="hidden" name="entry" value="' . (int)$l['id'] . '"><input type="hidden" name="substitute" value="' . (int)$c['id'] . '"><input type="hidden" name="date" value="' . e($date) . '"><span>' . e($c['name']) . ' <span class="small text-muted">' . e($c['why']) . '</span></span><button class="btn btn-sm btn-outline-primary">' . e(t('Assign')) . '</button></form>';
            echo '</div></div></div>';
        }
    }
    sms_layout_end();
    exit;
}

// ----------------------------------------------------------------- Index (admin): the timetable builder
$versions = all('SELECT v.*, u.name by_name, (SELECT COUNT(*) FROM timetable_entries e WHERE e.version_id=v.id) n FROM timetable_versions v LEFT JOIN users u ON u.id=v.created_by WHERE v.school_id=? ORDER BY v.created_at DESC LIMIT 30', [$sid]);
$constraints = all('SELECT * FROM timetable_constraints WHERE school_id=? ORDER BY created_at DESC', [$sid]);
$proposal = get('nl') ? tt_parse_preference((string)get('nl'), $sid) : null;
$ready = tt_readiness($sid);
$pub = latest_published();
$periodsNow = all('SELECT * FROM periods WHERE school_id=? ORDER BY sort, start_time', [$sid]);
$teachersMap = teachers_list();
$subjectsMap = subjects_list();
$dayOpts = [];
foreach (tt_all_days($sid) as $d) $dayOpts[$d] = day_name($d);
$issuesOf = fn(int $s) => array_values(array_filter($ready['issues'], fn($i) => $i['step'] === $s));
$step = function (int $n, string $title, string $sub, bool $ok, string $body, bool $optional = false) {
    return '<div class="card shadow-sm mb-3 tt-step" id="tt-step' . $n . '"><div class="card-body"><div class="d-flex gap-3 align-items-start">'
        . '<div class="tt-step-num ' . ($ok ? 'ok' : 'todo') . '">' . ($ok ? '<i class="bi bi-check-lg"></i>' : $n) . '</div><div class="flex-grow-1 min-w-0">'
        . '<h2 class="h6 mb-1">' . e($title) . ($optional ? ' <span class="badge text-bg-light">' . e(t('Optional')) . '</span>' : '') . '</h2><div class="small text-muted mb-3">' . e($sub) . '</div>' . $body . '</div></div></div></div>';
};
$issueList = function (array $issues): string {
    $h = '';
    foreach ($issues as $i) $h .= '<div class="tt-issue"><i class="bi bi-exclamation-circle"></i><span class="flex-grow-1">' . e($i['msg']) . '</span><a class="btn btn-sm btn-outline-primary" href="' . e($i['fix']) . '">' . e($i['label']) . '</a></div>';
    return $h;
};
$statusWord = ['draft' => t('Draft · only you see it'), 'published' => t('Published · everyone sees it'), 'archived' => t('Archived')];
sms_layout_start(t('Timetable builder'), t('Four steps: set the school day, check subjects and teachers, add teachers’ wishes, then let CREDORA build a timetable with no clashes.'));
?>
<div class="row g-3">
  <div class="col-lg-8">
    <div class="card shadow-sm mb-3 border-primary" id="tt-sheet"><div class="card-body">
      <h2 class="h6 mb-1"><i class="bi bi-file-earmark-spreadsheet text-success"></i> <?= e(t('Fastest: build it from a teachers’ sheet')) ?></h2>
      <div class="small text-muted mb-3"><?= e(t('Teachers write their subjects and the days they can come in one Excel sheet. CREDORA allocates the classes and creates the timetable.')) ?></div>
      <div class="row g-3 align-items-end">
        <div class="col-md-4"><div class="tt-mini"><span>1</span><?= e(t('Download the sheet: your teachers are already listed.')) ?></div><a class="btn btn-sm btn-outline-success mt-2 w-100" href="<?= e(url('sms/timetable', ['a' => 'sheet_template'])) ?>"><i class="bi bi-download"></i> <?= e(t('Excel sheet')) ?></a></div>
        <div class="col-md-4"><div class="tt-mini"><span>2</span><?= e(t('Each teacher fills in their subjects (one or several) and available days.')) ?></div></div>
        <div class="col-md-4"><form method="post" enctype="multipart/form-data" action="<?= e(url('sms/timetable', ['a' => 'sheet_import'])) ?>"><?= csrf_field() ?><div class="tt-mini"><span>3</span><?= e(t('Upload the filled sheet and check it.')) ?></div><input class="form-control form-control-sm mt-2" type="file" name="sheet" accept=".xlsx,.csv" required><button class="btn btn-sm btn-primary mt-2 w-100"><i class="bi bi-upload"></i> <?= e(t('Upload and check')) ?></button></form></div>
      </div>
      <div class="small text-muted mt-3"><i class="bi bi-info-circle"></i> <?= e(t('When two teachers compete for the same day, the one with more periods that day keeps it; the other is offered free days and times to choose from.')) ?></div>
    </div></div>
<?php
// Step 1 · the school day
$b = '';
if ($periodsNow) {
    $b .= '<div class="d-flex flex-wrap gap-1 mb-2">';
    foreach ($periodsNow as $p) $b .= '<span class="chip"' . ($p['is_break'] ? ' style="background:#FFF1D6;color:#9A6200"' : '') . '>' . e($p['name']) . ' ' . e(substr($p['start_time'], 0, 5)) . '–' . e(substr($p['end_time'], 0, 5)) . '</span>';
    $b .= '</div><div class="small mb-2">' . e(t(':p lesson periods a day × :d school days = :s lesson slots a week for each class.', ['p' => $ready['periods'], 'd' => $ready['days'], 's' => $ready['slots']])) . '</div>';
}
$b .= '<details' . ($periodsNow ? '' : ' open') . '><summary class="small text-primary mb-2">' . e($periodsNow ? t('Change the school day (start time, lesson length, breaks)') : t('Build the school day')) . '</summary>' . bell_schedule_form(url('sms/timetable', ['a' => 'bell']), (bool) val('SELECT 1 FROM timetable_entries WHERE school_id=? LIMIT 1', [$sid])) . '</details>';
echo $step(1, t('The school day'), t('When lessons start, how long they last, and when the breaks are.'), (bool)$periodsNow, $b);

// Step 2 · what each class studies, and who teaches it
$b = '<div class="tt-stats mb-3"><div><b>' . $ready['classes'] . '</b><span>' . e(t('classes')) . '</span></div><div><b>' . $ready['subjects'] . '</b><span>' . e(t('subjects across classes')) . '</span></div><div><b>' . $ready['lessons'] . '</b><span>' . e(t('lessons a week to place')) . '</span></div><div><b>' . $ready['teachers'] . '</b><span>' . e(t('teachers')) . '</span></div></div>';
$b .= $issuesOf(2) ? $issueList($issuesOf(2)) : '<div class="small text-success mb-2"><i class="bi bi-check-circle"></i> ' . e(t('Every subject has a teacher, and every class fits in the week.')) . '</div>';
$b .= '<div class="d-flex flex-wrap gap-2 mt-2"><a class="btn btn-sm btn-light" href="' . e(url('sms/academic', ['a' => 'curriculum'])) . '"><i class="bi bi-journal-bookmark"></i> ' . e(t('Subjects and periods per week')) . '</a><a class="btn btn-sm btn-light" href="' . e(url('sms/staff')) . '"><i class="bi bi-person-video3"></i> ' . e(t('Teachers and their classes')) . '</a></div>';
echo $step(2, t('Subjects and teachers'), t('CREDORA reads what each class studies (periods per week) and which teacher teaches it.'), !$issuesOf(2) && $ready['subjects'] > 0, $b);

// Step 3 · teachers' wishes
$b = $issueList($issuesOf(3));
$selfOn = (int)(school()['availability_self'] ?? 1) === 1;
$nSelf = (int) val('SELECT COUNT(DISTINCT teacher_id) FROM teacher_unavailability WHERE school_id=?', [$sid]);
$b .= '<form method="post" action="' . e(url('sms/timetable', ['a' => 'availability_self'])) . '" class="tt-rule-form mb-3">' . csrf_field() . '<div class="form-check form-switch mb-0"><input class="form-check-input" type="checkbox" role="switch" name="on" value="1" id="avself"' . ($selfOn ? ' checked' : '') . ' onchange="this.form.submit()"><label class="form-check-label small" for="avself">' . e(t('Teachers mark their own availability in the app')) . '</label></div><span class="small text-muted ms-auto">' . e(t(':n teacher(s) have times marked unavailable', ['n' => $nSelf])) . '</span></form>';
foreach ($constraints as $c) $b .= '<div class="tt-rule"><span class="badge ' . ($c['hard'] ? 'text-bg-danger' : 'text-bg-secondary') . '">' . e($c['hard'] ? t('Must') : t('If possible')) . '</span><span class="flex-grow-1">' . e($c['note'] ?: $c['kind']) . '</span>' . post_button(url('sms/timetable', ['a' => 'constraint_del']), '<i class="bi bi-trash"></i>', 'btn-sm btn-link text-danger', t('Remove this rule?'), ['id' => $c['id']]) . '</div>';
if (!$constraints) $b .= '<div class="small text-muted mb-2">' . e(t('No special wishes yet. CREDORA always makes sure nobody is in two places at once.')) . '</div>';
$form = fn(string $kind, string $fields) => '<form method="post" action="' . e(url('sms/timetable', ['a' => 'constraint_add'])) . '" class="tt-rule-form">' . csrf_field() . '<input type="hidden" name="kind" value="' . $kind . '">' . $fields . '<button class="btn btn-sm btn-outline-primary">' . e(t('Add')) . '</button></form>';
$b .= '<div class="mt-3 d-grid gap-2">'
    . $form('teacher_unavailable', '<select class="form-select form-select-sm" name="teacher_id" required>' . sel($teachersMap, '', true, t('Teacher…')) . '</select><span class="small">' . e(t('is not available on')) . '</span><select class="form-select form-select-sm" name="day">' . sel($dayOpts, '', false) . '</select><select class="form-select form-select-sm" name="part"><option value="all">' . e(t('whole day')) . '</option><option value="morning">' . e(t('morning')) . '</option><option value="afternoon">' . e(t('afternoon')) . '</option></select>')
    . $form('teacher_max_day', '<input type="hidden" name="hard" value="1"><select class="form-select form-select-sm" name="teacher_id" required>' . sel($teachersMap, '', true, t('Teacher…')) . '</select><span class="small">' . e(t('teaches at most')) . '</span><input class="form-control form-control-sm" style="max-width:80px" name="mx" type="number" value="5" min="1" max="10"><span class="small">' . e(t('periods a day')) . '</span>')
    . $form('subject_morning', '<span class="small">' . e(t('Put')) . '</span><select class="form-select form-select-sm" name="subject_id" required>' . sel($subjectsMap, '', true, t('Subject…')) . '</select><span class="small">' . e(t('in the morning when possible')) . '</span>')
    . '</div>';
$b .= '<form action="index.php" class="d-flex gap-2 mt-3"><input type="hidden" name="r" value="sms/timetable"><input class="form-control form-control-sm" name="nl" value="' . e(get('nl', '')) . '" placeholder="' . e(t('Or type it in your own words, e.g. “Mr Tabi is not available on Friday afternoon”')) . '"><button class="btn btn-sm btn-outline-primary text-nowrap"><i class="bi bi-magic"></i> ' . e(t('Understand')) . '</button></form>';
if (get('nl')) {
    $b .= $proposal
        ? '<div class="alert alert-info small mt-2 mb-0">' . e(t('Did you mean:')) . ' <strong>' . e($proposal['summary']) . '</strong><form method="post" action="' . e(url('sms/timetable', ['a' => 'constraint_add'])) . '" class="mt-2">' . csrf_field() . '<input type="hidden" name="kind" value="' . e($proposal['kind']) . '"><input type="hidden" name="params" value="' . e(json_encode($proposal['params'])) . '"><input type="hidden" name="hard" value="' . (int)$proposal['hard'] . '"><input type="hidden" name="note" value="' . e($proposal['summary']) . '"><input type="hidden" name="source" value="ai"><button class="btn btn-sm btn-primary">' . e(t('Yes, add this rule')) . '</button></form></div>'
        : '<div class="alert alert-warning small mt-2 mb-0">' . e(t('Sorry, I could not understand that. Mention a teacher and a day, a maximum number of periods, or a subject in the morning.')) . '</div>';
}
echo $step(3, t('Teachers’ wishes'), t('Days a teacher cannot come, a daily maximum, or subjects best taught in the morning. “Must” rules are never broken; “If possible” rules are followed when they can be.'), !$issuesOf(3), $b, true);

// Step 4 · create
$blocking = count($ready['issues']);
$b = '<ul class="small mb-3 ps-3"><li>' . e(t('Every lesson is placed so that no teacher, class or room is in two places at once.')) . '</li><li>' . e(t('Teachers’ wishes and daily maximums are respected, and double periods are kept together.')) . '</li><li>' . e(t('Nothing is shown to teachers or parents until you check it and click Publish.')) . '</li></ul>';
if ($blocking) $b .= '<div class="alert alert-warning small py-2">' . e(t('You can create a timetable now, but :n problem(s) above mean some lessons will not be placed. Fixing them first gives a complete timetable.', ['n' => $blocking])) . '</div>';
$b .= '<form method="post" action="' . e(url('sms/timetable', ['a' => 'generate'])) . '">' . csrf_field()
    . '<div class="row g-2 mb-2"><div class="col-md-6"><label class="form-label small">' . e(t('Name')) . '</label><input class="form-control" name="name" value="' . e((current_term()['name'] ?? t('Timetable')) . ' v' . (count($versions) + 1)) . '"></div>'
    . '<div class="col-md-6"><label class="form-label small">' . e(t('How?')) . '</label><select class="form-select" name="engine"><option value="solver">' . e(t('Automatically (recommended)')) . '</option><option value="manual">' . e(t('Start empty, I will place lessons myself')) . '</option></select></div></div>'
    . ($versions ? '<details class="mb-2"><summary class="small text-muted">' . e(t('Keep some lessons where they are')) . '</summary><div class="small text-muted my-1">' . e(t('Lessons you locked in an earlier version stay in place; everything else is rebuilt around them.')) . '</div><select class="form-select form-select-sm" name="lock_from">' . sel(pairs('SELECT id, name FROM timetable_versions WHERE school_id=? ORDER BY created_at DESC', [$sid]), '', true, t('Don’t keep any')) . '</select></details>' : '')
    . '<button class="btn btn-primary btn-lg"><i class="bi bi-magic"></i> ' . e(t('Create the timetable')) . '</button>'
    . (!school_has('solver') ? '<div class="small text-warning mt-2"><i class="bi bi-info-circle"></i> ' . e(t('Automatic creation is part of the Professional plan. On your plan you get an empty timetable to fill in by hand.')) . '</div>' : '')
    . '</form>';
echo $step(4, t('Create the timetable'), t('Takes a few seconds. You get a draft to check before anyone sees it.'), (bool)$versions, $b);
?>
  </div>
  <div class="col-lg-4">
    <div class="card shadow-sm mb-3"><div class="card-body">
      <h2 class="h6"><i class="bi bi-broadcast text-success"></i> <?= e(t('Timetable in use')) ?></h2>
      <?php if ($pub): ?>
        <div class="mb-2"><a href="<?= e(url('sms/timetable', ['a' => 'version', 'id' => $pub['id']])) ?>"><strong><?= e($pub['name']) ?></strong></a><div class="small text-muted"><?= e(t('Published on :d', ['d' => fdate($pub['published_at'])])) ?></div></div>
        <div class="d-grid gap-2">
          <a class="btn btn-sm btn-primary" target="_blank" href="<?= e(url('sms/timetable', ['a' => 'pdf', 'mode' => 'class', 'all' => 1])) ?>"><i class="bi bi-printer"></i> <?= e(t('Print all class timetables')) ?></a>
          <a class="btn btn-sm btn-outline-primary" target="_blank" href="<?= e(url('sms/timetable', ['a' => 'pdf', 'mode' => 'teacher', 'all' => 1])) ?>"><i class="bi bi-person-video3"></i> <?= e(t('Print every teacher’s timetable')) ?></a>
          <a class="btn btn-sm btn-outline-primary" target="_blank" href="<?= e(url('sms/timetable', ['a' => 'pdf', 'mode' => 'room', 'all' => 1])) ?>"><i class="bi bi-door-open"></i> <?= e(t('Print room timetables')) ?></a>
          <a class="btn btn-sm btn-light" href="<?= e(url('sms/timetable', ['a' => 'substitutes'])) ?>"><i class="bi bi-person-check"></i> <?= e(t('A teacher is absent: find a substitute')) ?></a>
          <?php $toApprove = (int) val("SELECT COUNT(*) FROM lesson_swaps WHERE school_id=? AND status='accepted' AND date>=CURDATE()", [$sid]); ?>
          <a class="btn btn-sm <?= $toApprove ? 'btn-warning' : 'btn-light' ?>" href="<?= e(url('sms/timetable', ['a' => 'swaps'])) ?>"><i class="bi bi-arrow-left-right"></i> <?= e(t('Lesson swaps')) ?><?= $toApprove ? ' · ' . e(t(':n to approve', ['n' => $toApprove])) : '' ?></a>
        </div>
      <?php else: ?><div class="small text-muted"><?= e(t('Nothing published yet. Teachers and parents will see the timetable once you publish one.')) ?></div><?php endif; ?>
    </div></div>
    <div class="card shadow-sm"><div class="card-body">
      <h2 class="h6"><?= e(t('Your timetables')) ?></h2>
      <?php foreach ($versions as $v): ?>
        <a class="tt-version d-block text-decoration-none" href="<?= e(url('sms/timetable', ['a' => 'version', 'id' => $v['id']])) ?>">
          <div class="d-flex justify-content-between gap-2"><strong class="text-body"><?= e($v['name']) ?></strong><?= badge($v['status']) ?></div>
          <div class="small text-muted"><?= e($statusWord[$v['status']] ?? '') ?> · <?= (int)$v['n'] ?> <?= e(t('lessons')) ?><?= $v['hard_conflicts'] ? ' · <span class="text-danger">' . e(t(':n clash(es)', ['n' => (int)$v['hard_conflicts']])) . '</span>' : '' ?></div>
          <div class="x-small text-muted"><?= e(fdate($v['created_at'], true)) ?> · <?= e($v['by_name']) ?></div>
        </a>
      <?php endforeach; if (!$versions) echo '<div class="small text-muted">' . e(t('None yet. Follow the steps to create your first timetable.')) . '</div>'; ?>
    </div></div>
  </div>
</div>
<?php sms_layout_end();
