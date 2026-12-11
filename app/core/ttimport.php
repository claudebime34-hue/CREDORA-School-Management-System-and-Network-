<?php
/**
 * Timetable from a teachers' sheet.
 *  1. The school downloads an Excel sheet (pre-filled with its teachers); each teacher writes their subjects
 *     (as many as they teach), the days they can come and, optionally, hours, classes and a daily maximum.
 *  2. The sheet is imported: names, subjects, days and classes are matched to the school's records.
 *  3. Classes are allocated: each subject of each class goes to a teacher of that subject (the teacher who
 *     already has it when possible, otherwise the least loaded), within each teacher's available periods.
 *  4. The timetable is generated; when teachers clash on a day, the teacher with more periods per day is
 *     placed first and the other gets proposals: free days and times to accept (tt_proposals).
 */

const TT_SHEET_HEADERS = ['Full name', 'Subjects (separate with commas)', 'Available days', 'Available from (optional)', 'Available until (optional)', 'Classes (optional)', 'Max periods a day (optional)'];

/** Lower-case, no accents, no punctuation: for matching names written by hand. */
function tt_norm(string $s): string
{
    $s = mb_strtolower(trim($s));
    $s = strtr($s, ['à' => 'a', 'â' => 'a', 'ä' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'ö' => 'o', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ç' => 'c', 'ñ' => 'n', '’' => "'"]);
    return trim(preg_replace('/\s+/', ' ', preg_replace('/[^a-z0-9 ]+/', ' ', $s)));
}

/** A person's name as a set of words, without titles: "Mr. Tabi Emmanuel" = "emmanuel tabi". */
function tt_name_key(string $s): array
{
    $w = array_values(array_diff(explode(' ', tt_norm($s)), ['mr', 'mrs', 'ms', 'miss', 'dr', 'm', 'mme', 'mlle', 'madame', 'monsieur', 'sir', 'prof', '']));
    sort($w);
    return $w;
}

/** Days written in many ways ("Mon, Wed", "Monday to Friday", "lundi-mercredi", "every day") → [day numbers, unknown words]. */
function tt_parse_days(string $txt, array $schoolDays): array
{
    $map = ['mon' => 1, 'monday' => 1, 'lun' => 1, 'lundi' => 1, 'tue' => 2, 'tues' => 2, 'tuesday' => 2, 'mar' => 2, 'mardi' => 2, 'wed' => 3, 'wednesday' => 3, 'mer' => 3, 'mercredi' => 3,
        'thu' => 4, 'thur' => 4, 'thurs' => 4, 'thursday' => 4, 'jeu' => 4, 'jeudi' => 4, 'fri' => 5, 'friday' => 5, 'ven' => 5, 'vendredi' => 5, 'sat' => 6, 'saturday' => 6, 'sam' => 6, 'samedi' => 6, 'sun' => 7, 'sunday' => 7, 'dim' => 7, 'dimanche' => 7];
    $s = tt_norm(str_replace(['–', '—', '-'], ' to ', $txt)); // a hyphen means a range; tt_norm would drop it
    if ($s === '') return [[], []];
    if (preg_match('/\b(all|every ?day|everyday|all week|tous|tous les jours|toute la semaine)\b/', $s)) return [$schoolDays, []];
    $s = preg_replace('/\s+(to|au|a|jusqu au|until)\s+/', '-', $s);
    $s = str_replace(' - ', '-', $s);
    $days = []; $bad = [];
    foreach (preg_split('/[\s,;\/&+]+|\band\b|\bet\b/', $s) as $tok) {
        if ($tok === '') continue;
        if (str_contains($tok, '-')) {
            [$a, $b] = array_pad(explode('-', $tok, 2), 2, '');
            if (isset($map[$a], $map[$b]) && $map[$a] <= $map[$b]) { for ($d = $map[$a]; $d <= $map[$b]; $d++) $days[] = $d; continue; }
            $bad[] = $tok; continue;
        }
        if (isset($map[$tok])) $days[] = $map[$tok]; elseif (ctype_digit($tok) && $tok >= 1 && $tok <= 7) $days[] = (int)$tok; else $bad[] = $tok;
    }
    $days = array_values(array_intersect($schoolDays, array_unique($days)));
    return [$days, $bad];
}

/** "7:30", "07h30", "7h", "13.15" → "07:30:00"; '' → null; anything else → false. */
function tt_parse_time(string $s)
{
    $s = trim(mb_strtolower($s));
    if ($s === '') return null;
    if (!preg_match('/^(\d{1,2})\s*(?:[:h.]\s*(\d{2}))?\s*(?:h)?$/', $s, $m) || (int)$m[1] > 23 || (int)($m[2] ?? 0) > 59) return false;
    return sprintf('%02d:%02d:00', (int)$m[1], (int)($m[2] ?? 0));
}

/** The Excel sheet to download: the school's teachers pre-filled with their current subjects, plus help and lists. */
function tt_sheet_template(int $sid): string
{
    $rows = [TT_SHEET_HEADERS];
    foreach (all("SELECT u.id, u.name, (SELECT GROUP_CONCAT(DISTINCT s.name ORDER BY s.name SEPARATOR ', ') FROM teacher_assignments ta JOIN subjects s ON s.id=ta.subject_id WHERE ta.teacher_id=u.id AND ta.school_id=? AND (ta.end_date IS NULL OR ta.end_date>=CURDATE())) subj FROM users u JOIN user_roles r ON r.user_id=u.id AND r.role='teacher' WHERE u.school_id=? AND u.status='active' ORDER BY u.name", [$sid, $sid]) as $t) {
        $rows[] = [$t['name'], $t['subj'] ?? '', '', '', '', '', ''];
    }
    $days = implode(', ', array_map(fn($d) => day_name($d), tt_all_days($sid)));
    $help = [[t('How to fill this sheet')], [''],
        [t('1. One line per teacher. Keep the names as they are; add a line for a teacher who is missing (they must also exist in Staff).')],
        [t('2. Subjects: every subject the teacher teaches, separated by commas, for example: Mathematics, Physics, Chemistry.')],
        [t('3. Available days: the days the teacher can come, for example: Mon, Tue, Thu — or Monday to Friday — or every day.')],
        [t('4. Hours (optional): the earliest and latest time the teacher can teach on those days, for example 07:30 and 12:30.')],
        [t('5. Classes (optional): only if a teacher must take particular classes. Leave empty and CREDORA allocates the classes.')],
        [t('6. Max periods a day (optional): the most lessons the teacher accepts in one day.')],
        [''], [t('School days: :d', ['d' => $days])],
        [t('Lesson periods: :p', ['p' => implode(', ', array_map(fn($p) => $p['name'] . ' ' . substr($p['start_time'], 0, 5) . '–' . substr($p['end_time'], 0, 5), tt_teaching_periods($sid)))])]];
    $lists = [[t('Subjects'), t('Classes')]];
    $subs = array_values(subjects_list()); $cls = array_values(classes_list());
    for ($i = 0; $i < max(count($subs), count($cls)); $i++) $lists[] = [$subs[$i] ?? '', $cls[$i] ?? ''];
    return xlsx_write([
        ['name' => t('Teachers'), 'rows' => $rows, 'widths' => [30, 44, 26, 16, 16, 30, 14], 'header' => true],
        ['name' => t('How to fill'), 'rows' => $help, 'widths' => [120]],
        ['name' => t('Lists'), 'rows' => $lists, 'widths' => [30, 24], 'header' => true],
    ]);
}

/**
 * Read the filled sheet into teachers with subjects, days, hours, classes and limits.
 * Returns ['teachers' => [teacherId => [...]], 'errors' => [[row, msg]], 'warnings' => [[row, msg]]].
 */
function tt_sheet_parse(array $rows, int $sid): array
{
    $errors = []; $warnings = [];
    // Find the header row and the columns by their words (so a re-ordered or translated sheet still works)
    $h = -1; $col = ['name' => 0, 'subjects' => 1, 'days' => 2, 'from' => 3, 'until' => 4, 'classes' => 5, 'max' => 6];
    foreach (array_slice($rows, 0, 5, true) as $i => $r) {
        $line = tt_norm(implode(' | ', $r));
        if (preg_match('/\b(name|nom)\b/', $line) && preg_match('/\b(subject|matiere)/', $line)) {
            $h = $i;
            foreach ($r as $c => $txt) {
                $n = tt_norm($txt);
                // "max" before "day": the "Max periods a day" header also contains the word "day"
                if (preg_match('/\b(name|nom)\b/', $n)) $col['name'] = $c;
                elseif (preg_match('/subject|matiere/', $n)) $col['subjects'] = $c;
                elseif (preg_match('/\bmax/', $n)) $col['max'] = $c;
                elseif (preg_match('/\b(day|days|jours?)\b/', $n)) $col['days'] = $c;
                elseif (preg_match('/\b(from|debut|de)\b/', $n)) $col['from'] = $c;
                elseif (preg_match('/\b(until|to|fin|jusqu)\b/', $n)) $col['until'] = $c;
                elseif (preg_match('/class/', $n)) $col['classes'] = $c;
            }
            break;
        }
    }
    if ($h < 0) $h = 0; // no recognisable header: assume the template's column order and skip the first row
    $schoolDays = tt_all_days($sid);
    $teachers = [];
    foreach (all("SELECT u.id, u.name FROM users u JOIN user_roles r ON r.user_id=u.id AND r.role='teacher' WHERE u.school_id=? AND u.status='active'", [$sid]) as $t) $teachers[] = $t + ['key' => tt_name_key($t['name'])];
    $subjects = [];
    foreach (all('SELECT id, name, code FROM subjects WHERE school_id=?', [$sid]) as $s) { $subjects[tt_norm($s['name'])] = $s; if ($s['code']) $subjects[tt_norm($s['code'])] = $s; }
    $classes = [];
    foreach (all('SELECT id, name FROM classes WHERE school_id=?', [$sid]) as $c) $classes[tt_norm($c['name'])] = $c;
    $findSubject = function (string $w) use ($subjects) {
        $n = tt_norm($w);
        if (isset($subjects[$n])) return $subjects[$n];
        $hits = array_values(array_filter($subjects, fn($s, $k) => strlen($n) >= 3 && (str_starts_with($k, $n) || str_starts_with($n, $k)), ARRAY_FILTER_USE_BOTH));
        $ids = array_unique(array_column($hits, 'id'));
        return count($ids) === 1 ? $hits[0] : null; // "Maths" → Mathematics, but never a guess between two subjects
    };
    $out = [];
    foreach ($rows as $i => $r) {
        if ($i <= $h) continue;
        $line = $i + 1;
        $name = trim($r[$col['name']] ?? '');
        if ($name === '' && !array_filter($r, fn($v) => trim((string)$v) !== '')) continue;
        if ($name === '') { $errors[] = [$line, t('A line has no teacher name.')]; continue; }
        // Name → teacher account: same words, or one name's words all inside the other's (unique)
        $k = tt_name_key($name);
        $match = array_values(array_filter($teachers, fn($t) => $t['key'] === $k));
        if (!$match) $match = array_values(array_filter($teachers, fn($t) => $k && (!array_diff($k, $t['key']) || !array_diff($t['key'], $k))));
        if (count($match) !== 1) { $errors[] = [$line, count($match) ? t('“:n” matches several teachers. Write the full name as in Staff.', ['n' => $name]) : t('“:n” is not a teacher of this school. Add them in Staff first, or correct the spelling.', ['n' => $name])]; continue; }
        $tid = (int)$match[0]['id'];
        $o = $out[$tid] ?? ['id' => $tid, 'name' => $match[0]['name'], 'sheet_name' => $name, 'subjects' => [], 'days' => [], 'from' => null, 'until' => null, 'classes' => [], 'max_day' => null, 'lines' => []];
        $o['lines'][] = $line;
        $subTxt = trim($r[$col['subjects']] ?? '');
        if ($subTxt === '') $warnings[] = [$line, t(':n: no subject given.', ['n' => $name])];
        foreach (preg_split('/\s*[,;\/]\s*|\s+and\s+|\s+et\s+/', $subTxt) as $w) {
            if (trim($w) === '') continue;
            $s = $findSubject($w);
            if ($s) $o['subjects'][(int)$s['id']] = $s['name']; else $errors[] = [$line, t(':n: “:s” is not a subject of this school. Use the names in the Lists sheet.', ['n' => $name, 's' => trim($w)])];
        }
        [$days, $bad] = tt_parse_days((string)($r[$col['days']] ?? ''), $schoolDays);
        if ($bad) $errors[] = [$line, t(':n: “:d” is not a day.', ['n' => $name, 'd' => implode(', ', $bad)])];
        if (!$days && !$bad) $errors[] = [$line, t(':n: no available day given.', ['n' => $name])];
        $o['days'] = array_values(array_unique(array_merge($o['days'], $days)));
        sort($o['days']);
        foreach (['from', 'until'] as $f) {
            $tm = tt_parse_time((string)($r[$col[$f]] ?? ''));
            if ($tm === false) $errors[] = [$line, t(':n: “:t” is not a time. Write it like 07:30.', ['n' => $name, 't' => $r[$col[$f]]])];
            elseif ($tm) $o[$f] = $tm;
        }
        if ($o['from'] && $o['until'] && $o['from'] >= $o['until']) $errors[] = [$line, t(':n: the start time must be before the end time.', ['n' => $name])];
        foreach (preg_split('/\s*[,;\/]\s*/', trim($r[$col['classes']] ?? '')) as $c) {
            if (trim($c) === '') continue;
            if (isset($classes[tt_norm($c)])) $o['classes'][] = (int)$classes[tt_norm($c)]['id']; else $warnings[] = [$line, t(':n: class “:c” not found; it was ignored.', ['n' => $name, 'c' => trim($c)])];
        }
        $mx = trim((string)($r[$col['max']] ?? ''));
        if ($mx !== '') { if (ctype_digit($mx) && (int)$mx >= 1 && (int)$mx <= 12) $o['max_day'] = (int)$mx; else $warnings[] = [$line, t(':n: “:m” is not a number of periods; ignored.', ['n' => $name, 'm' => $mx])]; }
        $out[$tid] = $o;
    }
    if (!$out && !$errors) $errors[] = [0, t('The sheet has no teacher lines.')];
    return ['teachers' => $out, 'errors' => $errors, 'warnings' => $warnings];
}

/** Periods a teacher from the sheet can take in a week: [list of [day, period id], number]. */
function tt_sheet_slots(array $t, array $periods): array
{
    $slots = [];
    foreach ($t['days'] as $d) foreach ($periods as $p) {
        if ($t['from'] && $p['start_time'] < $t['from']) continue;
        if ($t['until'] && $p['end_time'] > $t['until']) continue;
        $slots[] = [$d, (int)$p['id']];
    }
    $perDay = $t['max_day'] ? min(count($periods), $t['max_day']) : count($periods);
    return [$slots, min(count($slots), $perDay * count($t['days']))];
}

/**
 * Give every subject of every class to a teacher from the sheet. Keeps the current teacher when they are in
 * the sheet with that subject and still have room; otherwise picks the least loaded teacher of that subject.
 * Returns ['alloc' => [[class, subject, ppw, teacher, previous]], 'load' => [tid => periods], 'cap' => [tid => periods], 'issues' => [...]].
 */
function tt_sheet_allocate(array $parsed, int $sid): array
{
    $periods = tt_teaching_periods($sid);
    $T = $parsed['teachers'];
    $cap = []; $load = [];
    foreach ($T as $tid => $t) { $cap[$tid] = tt_sheet_slots($t, $periods)[1]; $load[$tid] = 0; }
    $current = [];
    foreach (all('SELECT class_id, subject_id, teacher_id FROM teacher_assignments WHERE school_id=? AND start_date<=CURDATE() AND (end_date IS NULL OR end_date>=CURDATE())', [$sid]) as $a) $current[$a['class_id'] . ':' . $a['subject_id']] ??= (int)$a['teacher_id'];
    $cs = all('SELECT cs.class_id, cs.subject_id, cs.periods_per_week ppw, c.name cname, s.name sname FROM class_subjects cs JOIN classes c ON c.id=cs.class_id JOIN subjects s ON s.id=cs.subject_id WHERE cs.school_id=? ORDER BY cs.periods_per_week DESC, c.name, s.name', [$sid]);
    $alloc = []; $issues = [];
    foreach ($cs as $r) {
        $key = $r['class_id'] . ':' . $r['subject_id'];
        $cands = array_keys(array_filter($T, fn($t) => isset($t['subjects'][(int)$r['subject_id']])));
        $prev = $current[$key] ?? null;
        if (!$cands) {
            if ($prev && !isset($T[$prev])) { $alloc[] = ['class' => (int)$r['class_id'], 'subject' => (int)$r['subject_id'], 'ppw' => (int)$r['ppw'], 'teacher' => $prev, 'previous' => $prev, 'cname' => $r['cname'], 'sname' => $r['sname'], 'kept' => true]; continue; }
            $issues[] = t('Nobody in the sheet teaches :s, so :c gets no :s lessons (:n a week).', ['s' => $r['sname'], 'c' => $r['cname'], 'n' => $r['ppw']]);
            continue;
        }
        $named = array_values(array_filter($cands, fn($tid) => in_array((int)$r['class_id'], $T[$tid]['classes'], true)));
        $room = fn($tid) => $cap[$tid] - $load[$tid] >= (int)$r['ppw'];
        if ($named) $pick = $named[0];
        elseif ($prev && in_array($prev, $cands, true) && $room($prev)) $pick = $prev;
        else {
            usort($cands, fn($a, $b) => [!$room($a), $cap[$a] ? $load[$a] / $cap[$a] : 9, $load[$a], $T[$a]['name']] <=> [!$room($b), $cap[$b] ? $load[$b] / $cap[$b] : 9, $load[$b], $T[$b]['name']]);
            $pick = $cands[0];
        }
        $load[$pick] += (int)$r['ppw'];
        $alloc[] = ['class' => (int)$r['class_id'], 'subject' => (int)$r['subject_id'], 'ppw' => (int)$r['ppw'], 'teacher' => $pick, 'previous' => $prev, 'cname' => $r['cname'], 'sname' => $r['sname'], 'kept' => false];
    }
    foreach ($T as $tid => $t) {
        if ($load[$tid] > $cap[$tid]) $issues[] = t(':t has :n periods to teach but is available for only :c. Lessons that do not fit will be proposed on other days.', ['t' => $t['name'], 'n' => $load[$tid], 'c' => $cap[$tid]]);
        if (!$load[$tid] && $t['subjects']) $issues[] = t(':t (:s): no class needs these subjects, so no lessons were given.', ['t' => $t['name'], 's' => implode(', ', $t['subjects'])]);
    }
    usort($alloc, fn($a, $b) => [$a['cname'], $a['sname']] <=> [$b['cname'], $b['sname']]);
    return ['alloc' => $alloc, 'load' => $load, 'cap' => $cap, 'issues' => $issues];
}

/** Save the sheet: availability, daily maximums and class allocation (replacing changed assignments). */
function tt_sheet_apply(array $parsed, array $plan, int $sid, int $by): array
{
    $periods = tt_teaching_periods($sid);
    $days = tt_all_days($sid);
    $changed = 0;
    tx(function () use ($parsed, $plan, $sid, $by, $periods, $days, &$changed) {
        foreach ($parsed['teachers'] as $tid => $t) {
            $ok = [];
            foreach (tt_sheet_slots($t, $periods)[0] as [$d, $p]) $ok[$d . '-' . $p] = true;
            q('DELETE FROM teacher_unavailability WHERE school_id=? AND teacher_id=?', [$sid, $tid]);
            foreach ($days as $d) foreach ($periods as $p) if (!isset($ok[$d . '-' . $p['id']])) insert('teacher_unavailability', ['school_id' => $sid, 'teacher_id' => $tid, 'day' => $d, 'period_id' => $p['id']]);
            if ($t['max_day']) {
                if (val('SELECT 1 FROM staff_profiles WHERE user_id=?', [$tid])) update('staff_profiles', ['max_periods_day' => $t['max_day']], 'user_id=?', [$tid]);
                else insert('staff_profiles', ['school_id' => $sid, 'user_id' => $tid, 'max_periods_day' => $t['max_day']]);
            }
        }
        $yesterday = date('Y-m-d', strtotime('-1 day'));
        foreach ($plan['alloc'] as $a) {
            if ($a['kept'] || $a['previous'] === $a['teacher']) continue;
            q('UPDATE teacher_assignments SET end_date=? WHERE school_id=? AND class_id=? AND subject_id=? AND (end_date IS NULL OR end_date>=CURDATE())', [$yesterday, $sid, $a['class'], $a['subject']]);
            insert('teacher_assignments', ['school_id' => $sid, 'teacher_id' => $a['teacher'], 'class_id' => $a['class'], 'subject_id' => $a['subject'], 'start_date' => date('Y-m-d'), 'created_by' => $by]);
            $changed++;
        }
    });
    return ['assignments_changed' => $changed];
}

/**
 * For each lesson the generator could not place (it lost a clash), find free times in the draft where both the class
 * and the teacher are free, best first: times the teacher said they are available, a day they already teach,
 * then other days. Saves up to three options per lesson and tells the teacher.
 */
function tt_build_proposals(int $vid, array $units, int $sid): int
{
    if (!$units) return 0;
    $made = 0; $perTeacher = [];
    foreach ($units as $u) {
        insert('tt_proposals', ['school_id' => $sid, 'version_id' => $vid, 'teacher_id' => $u['teacher'], 'class_id' => $u['class'], 'subject_id' => $u['subject'], 'len' => $u['len'], 'options' => json_encode(tt_find_options($vid, $u, $sid))]);
        $made++;
        $perTeacher[$u['teacher']] = ($perTeacher[$u['teacher']] ?? 0) + 1;
    }
    foreach ($perTeacher as $tid => $n) notify('sms', (int)$tid, t('Choose a time for :n lesson(s)', ['n' => $n]), t('Some of your lessons did not fit in the days you gave. Please choose one of the proposed times.'), url('sms/timetable', ['a' => 'proposals']));
    return $made;
}

/** The current choices for a waiting lesson: outdated times are dropped, and fresh ones found if none are left. */
function tt_proposal_options(array $p): array
{
    $opts = json_decode((string)$p['options'], true) ?: [];
    if ($p['status'] !== 'pending') return $opts;
    $fresh = array_values(array_filter($opts, fn($o) => tt_proposal_option_free($p, $o)));
    if (!$fresh) $fresh = tt_find_options((int)$p['version_id'], ['class' => (int)$p['class_id'], 'subject' => (int)$p['subject_id'], 'teacher' => (int)$p['teacher_id'], 'len' => (int)$p['len']], (int)$p['school_id']);
    if ($fresh !== $opts) update('tt_proposals', ['options' => json_encode($fresh)], 'id=?', [$p['id']]);
    return $fresh;
}

/** Up to three free times for one lesson in a draft: the teacher's declared hours first, then days they already teach. */
function tt_find_options(int $vid, array $u, int $sid): array
{
    $periods = tt_teaching_periods($sid);
    $days = tt_class_days((int)$u['class']);
    $allP = all('SELECT id, sort FROM periods WHERE school_id=? ORDER BY sort, start_time', [$sid]);
    $pos = array_flip(array_map('intval', array_column($allP, 'id')));
    $busy = ['c' => [], 't' => []];
    foreach (all('SELECT class_id, teacher_id, day, period_id FROM timetable_entries WHERE version_id=?', [$vid]) as $e) {
        $busy['c'][$e['class_id']][$e['day']][$e['period_id']] = true;
        if ($e['teacher_id']) { $busy['t'][$e['teacher_id']][$e['day']][$e['period_id']] = true; }
    }
    $unav = [];
    foreach (all('SELECT day, period_id FROM teacher_unavailability WHERE school_id=? AND teacher_id=?', [$sid, $u['teacher']]) as $x) $unav[$x['day']][$x['period_id']] = true;
    $opts = [];
    foreach ($days as $d) {
        foreach (array_keys($periods) as $i) {
            $run = array_slice($periods, $i, $u['len']);
            if (count($run) < $u['len']) continue;
            if ($u['len'] === 2 && ($pos[(int)$run[1]['id']] ?? -9) - ($pos[(int)$run[0]['id']] ?? -9) !== 1) continue; // a double needs two periods in a row
            $free = true; $declared = true;
            foreach ($run as $rp) {
                if (!empty($busy['c'][$u['class']][$d][$rp['id']]) || !empty($busy['t'][$u['teacher']][$d][$rp['id']])) { $free = false; break; }
                if (!empty($unav[$d][$rp['id']])) $declared = false;
            }
            if (!$free) continue;
            $teachesThatDay = !empty($busy['t'][$u['teacher']][$d]);
            $opts[] = ['rank' => ($declared ? 0 : 2) + ($teachesThatDay ? 0 : 1) + $i * 0.01, 'day' => $d, 'periods' => array_map(fn($x) => (int)$x['id'], $run), 'start' => substr($run[0]['start_time'], 0, 5), 'end' => substr(end($run)['end_time'], 0, 5), 'declared' => $declared];
        }
    }
    usort($opts, fn($a, $b) => $a['rank'] <=> $b['rank']);
    return array_map(fn($o) => array_diff_key($o, ['rank' => 1]), array_slice($opts, 0, 3));
}

/** Can this option still be used in the draft (class and teacher free in every period)? */
function tt_proposal_option_free(array $p, array $o): bool
{
    foreach ($o['periods'] as $pid) {
        if (val('SELECT 1 FROM timetable_entries WHERE version_id=? AND day=? AND period_id=? AND (class_id=? OR teacher_id=?) LIMIT 1', [$p['version_id'], $o['day'], $pid, $p['class_id'], $p['teacher_id']])) return false;
    }
    return true;
}

/** Place a proposal in the draft at the chosen option; the teacher becomes available at that time. */
function tt_proposal_place(array $p, int $optIndex, int $by): bool
{
    $opts = json_decode((string)$p['options'], true) ?: [];   // the list the person was shown (kept current by tt_proposal_options)
    $o = $opts[$optIndex] ?? null;
    if (!$o || $p['status'] !== 'pending' || !tt_proposal_option_free($p, $o)) return false;
    tx(function () use ($p, $o, $by) {
        foreach ($o['periods'] as $pid) {
            insert('timetable_entries', ['school_id' => $p['school_id'], 'version_id' => $p['version_id'], 'class_id' => $p['class_id'], 'subject_id' => $p['subject_id'], 'teacher_id' => $p['teacher_id'], 'day' => $o['day'], 'period_id' => $pid, 'locked' => 0]);
            q('DELETE FROM teacher_unavailability WHERE teacher_id=? AND day=? AND period_id=?', [$p['teacher_id'], $o['day'], $pid]);
        }
        update('tt_proposals', ['status' => 'accepted', 'chosen' => json_encode($o), 'decided_by' => $by, 'decided_at' => date('Y-m-d H:i:s')], 'id=?', [$p['id']]);
    });
    return true;
}
