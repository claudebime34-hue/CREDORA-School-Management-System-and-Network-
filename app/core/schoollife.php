<?php
/** Shared school-life helpers: conduct records and the early-warning (students at risk) scan. */

/** Conduct categories: [label, default severity]. */
const CONDUCT_CATEGORIES = [
    'lateness' => ['Repeated lateness', 'minor'], 'truancy' => ['Truancy / unexcused absence', 'moderate'], 'homework' => ['Homework not done', 'minor'],
    'uniform' => ['Uniform / appearance', 'minor'], 'disruption' => ['Disrupting the class', 'minor'], 'phone' => ['Phone in class', 'minor'],
    'disrespect' => ['Disrespect to staff', 'moderate'], 'cheating' => ['Cheating', 'serious'], 'fighting' => ['Fighting', 'serious'],
    'bullying' => ['Bullying', 'serious'], 'damage' => ['Damage to property', 'moderate'], 'substance' => ['Drugs, alcohol or tobacco', 'serious'], 'other' => ['Other', 'minor'],
];
const CONDUCT_POINTS = ['minor' => 1, 'moderate' => 3, 'serious' => 5];

/** Conduct summary for a period: points, incident count and a conduct grade. */
function conduct_summary(int $studentId, string $from, string $to): array
{
    $r = one('SELECT COALESCE(SUM(points),0) pts, COUNT(*) n, SUM(severity="serious") serious FROM conduct_incidents WHERE student_id=? AND date BETWEEN ? AND ?', [$studentId, $from, $to]);
    $p = (int)$r['pts'];
    $grade = (int)$r['serious'] > 1 || $p > 12 ? 'Poor' : ($p > 7 ? 'Fair' : ($p > 3 ? 'Good' : ($p > 0 ? 'Very good' : 'Excellent')));
    return ['points' => $p, 'count' => (int)$r['n'], 'serious' => (int)$r['serious'], 'grade' => $grade];
}

/**
 * Early warning: score every active student (optionally limited to some classes) on
 * attendance (last 30 days), marks (latest exam vs previous exam this year), conduct (last 30 days) and overdue fees.
 * Returns rows sorted by risk score, each with the reasons that triggered it.
 */
function risk_scan(?array $classIds = null, bool $withFees = true): array
{
    $sid = sid();
    $s = school();
    $pass = (float)($s['pass_mark'] ?? 10);
    $scale = (float)($s['mark_max'] ?? 20);
    $where = "st.school_id=? AND st.status='active'";
    $args = [$sid];
    if ($classIds !== null) { $where .= ' AND st.class_id IN (' . in_list($classIds ?: [0]) . ')'; $args = array_merge($args, $classIds ?: [0]); }
    $students = all("SELECT st.id, st.first_name, st.last_name, st.photo, st.class_id, c.name cname FROM students st LEFT JOIN classes c ON c.id=st.class_id WHERE $where", $args);
    if (!$students) return [];
    $ids = array_map('intval', array_column($students, 'id'));
    $in = in_list($ids);
    $att = [];
    foreach (all("SELECT ar.student_id, COUNT(*) n, SUM(ar.status='absent') abs, SUM(ar.status='late') late FROM attendance_records ar JOIN attendance_sessions s ON s.id=ar.session_id WHERE s.school_id=? AND s.date >= CURDATE() - INTERVAL 30 DAY AND ar.student_id IN ($in) GROUP BY ar.student_id", array_merge([$sid], $ids)) as $a) $att[$a['student_id']] = $a;
    // Exams of the current academic year that have marks, oldest → newest
    $year = current_year();
    $exams = $year ? array_map('intval', array_column(all('SELECT e.id FROM exams e JOIN terms t ON t.id=e.term_id WHERE e.school_id=? AND t.academic_year_id=? AND EXISTS (SELECT 1 FROM marks m WHERE m.exam_id=e.id) ORDER BY COALESCE(e.start_date, t.start_date), e.id', [$sid, $year['id']]), 'id')) : [];
    $last = array_slice($exams, -2);
    $avg = [];
    if ($last) foreach (all("SELECT m.student_id, m.exam_id, AVG(m.score / e.max_mark * ?) a FROM marks m JOIN exams e ON e.id=m.exam_id WHERE m.exam_id IN (" . in_list($last) . ") AND m.score IS NOT NULL AND m.student_id IN ($in) GROUP BY m.student_id, m.exam_id", array_merge([$scale], $last, $ids)) as $m) $avg[$m['student_id']][(int)$m['exam_id']] = (float)$m['a'];
    $cond = pairs("SELECT student_id, SUM(points) FROM conduct_incidents WHERE school_id=? AND date >= CURDATE() - INTERVAL 30 DAY AND student_id IN ($in) GROUP BY student_id", array_merge([$sid], $ids));
    $fees = $withFees ? pairs("SELECT student_id, SUM(total - paid) FROM invoices WHERE school_id=? AND status IN ('unpaid','partial') AND due_date < CURDATE() AND student_id IN ($in) GROUP BY student_id", array_merge([$sid], $ids)) : [];
    $out = [];
    foreach ($students as $st) {
        $id = (int)$st['id'];
        $score = 0; $why = [];
        $a = $att[$id] ?? null;
        $rate = $a && $a['n'] > 0 ? round(100 * (1 - $a['abs'] / $a['n'])) : null;
        if ($rate !== null && $rate < 75) { $score += 3; $why[] = t('Attendance :p%', ['p' => $rate]); }
        elseif ($rate !== null && $rate < 85) { $score += 2; $why[] = t('Attendance :p%', ['p' => $rate]); }
        $cur = count($last) ? ($avg[$id][end($last)] ?? null) : null;
        $prev = count($last) === 2 ? ($avg[$id][$last[0]] ?? null) : null;
        if ($cur !== null && $cur < $pass) { $score += $cur < $pass - 2 ? 3 : 2; $why[] = t('Average :a', ['a' => fmark($cur)]); }
        if ($cur !== null && $prev !== null && $prev - $cur >= 2) { $score += 2; $why[] = t('Marks down :d', ['d' => fmark($prev - $cur)]); }
        $c = (int)($cond[$id] ?? 0);
        if ($c >= 8) { $score += 3; $why[] = t('Conduct :p pts', ['p' => $c]); }
        elseif ($c >= 4) { $score += 2; $why[] = t('Conduct :p pts', ['p' => $c]); }
        $f = (float)($fees[$id] ?? 0);
        if ($f > 0 && !feeplan_on_track($id)) { $score += 1; $why[] = t('Fees overdue'); } // a family keeping to its payment plan is not flagged
        if ($score === 0) continue;
        $out[] = $st + ['score' => $score, 'level' => $score >= 5 ? 'high' : ($score >= 3 ? 'medium' : 'low'), 'reasons' => $why, 'attendance' => $rate, 'avg' => $cur, 'prev' => $prev, 'conduct' => $c, 'fees' => $f];
    }
    usort($out, fn($x, $y) => $y['score'] <=> $x['score'] ?: strcmp($x['last_name'], $y['last_name']));
    return $out;
}
