<?php
/**
 * Timetable engine (SMS-FR-030..038).
 * AI may translate/explain; the optimisation itself is done by a constraint solver:
 *  - built-in PHP backtracking CSP solver (hard constraints never broken), or
 *  - Python OR-Tools CP-SAT service (solver/solver.py), selected in config.
 * Infeasible problems are reported with diagnostics; clashing entries are never produced.
 */

function tt_teaching_periods(int $schoolId): array
{
    return all('SELECT * FROM periods WHERE school_id=? AND is_break=0 ORDER BY sort, start_time', [$schoolId]);
}

function tt_days(int $schoolId): array
{
    $s = one('SELECT school_days FROM schools WHERE id=?', [$schoolId]);
    return array_values(array_filter(array_map('intval', explode(',', $s['school_days'] ?? '1,2,3,4,5'))));
}

/** Build the solver problem (shared by PHP and OR-Tools engines). */
function tt_build_problem(int $schoolId, ?int $lockFromVersion = null): array
{
    $days = tt_days($schoolId);
    $periods = tt_teaching_periods($schoolId);
    $allPeriods = all('SELECT id, sort, is_break FROM periods WHERE school_id=? ORDER BY sort, start_time', [$schoolId]);
    $pos = [];
    foreach ($allPeriods as $i => $p) $pos[$p['id']] = $i;
    $adj = [];
    foreach ($periods as $i => $p) {
        $adj[$i] = isset($periods[$i + 1]) && ($pos[$periods[$i + 1]['id']] - $pos[$p['id']] === 1);
    }
    $classes = all('SELECT c.*, (SELECT COUNT(*) FROM students st WHERE st.class_id=c.id AND st.status="active") AS size FROM classes c WHERE c.school_id=?', [$schoolId]);
    $rooms = all('SELECT * FROM rooms WHERE school_id=?', [$schoolId]);
    $cs = all('SELECT cs.*, s.room_type, s.name AS subject_name, c.name AS class_name FROM class_subjects cs JOIN subjects s ON s.id=cs.subject_id JOIN classes c ON c.id=cs.class_id WHERE cs.school_id=?', [$schoolId]);
    $assign = [];
    foreach (all('SELECT * FROM teacher_assignments WHERE school_id=? AND start_date<=CURDATE() AND (end_date IS NULL OR end_date>=CURDATE()) ORDER BY id', [$schoolId]) as $a) {
        $assign[$a['class_id'] . ':' . $a['subject_id']] ??= (int)$a['teacher_id'];
    }
    $teachers = [];
    foreach (all("SELECT u.id, u.name, COALESCE(sp.max_periods_day, 6) AS max_day FROM users u JOIN user_roles r ON r.user_id=u.id AND r.role='teacher' LEFT JOIN staff_profiles sp ON sp.user_id=u.id WHERE u.school_id=?", [$schoolId]) as $t) {
        $teachers[$t['id']] = ['name' => $t['name'], 'max_day' => (int)$t['max_day'], 'unavailable' => []];
    }
    $pIndex = array_flip(array_column($periods, 'id'));
    foreach (all('SELECT * FROM teacher_unavailability WHERE school_id=?', [$schoolId]) as $u) {
        if (isset($teachers[$u['teacher_id']], $pIndex[$u['period_id']])) $teachers[$u['teacher_id']]['unavailable'][] = [(int)$u['day'], $pIndex[$u['period_id']]];
    }
    // Soft / extra hard constraints
    $prefs = [];
    foreach (all('SELECT * FROM timetable_constraints WHERE school_id=?', [$schoolId]) as $c) {
        $p = json_decode($c['params'], true) ?: [];
        $prefs[] = ['kind' => $c['kind'], 'hard' => (bool)$c['hard'], 'weight' => (int)$c['weight'], 'params' => $p];
        if ($c['kind'] === 'teacher_max_day' && $c['hard'] && isset($teachers[$p['teacher_id'] ?? 0])) $teachers[$p['teacher_id']]['max_day'] = (int)$p['max'];
        if ($c['kind'] === 'teacher_unavailable' && isset($teachers[$p['teacher_id'] ?? 0])) {
            foreach ($periods as $i => $pp) {
                if (($p['day'] ?? 0) == 0 || (int)$p['day'] === 0) continue;
                if (empty($p['part']) || ($p['part'] === 'morning' && $pp['start_time'] < '12:00:00') || ($p['part'] === 'afternoon' && $pp['start_time'] >= '12:00:00') || ($p['part'] === 'all')) {
                    $teachers[$p['teacher_id']]['unavailable'][] = [(int)$p['day'], $i];
                }
            }
        }
    }
    $locked = [];
    if ($lockFromVersion) {
        foreach (all('SELECT * FROM timetable_entries WHERE version_id=? AND school_id=? AND locked=1', [$lockFromVersion, $schoolId]) as $e) {
            if (!isset($pIndex[$e['period_id']])) continue;
            $locked[] = ['class' => (int)$e['class_id'], 'subject' => (int)$e['subject_id'], 'teacher' => $e['teacher_id'] ? (int)$e['teacher_id'] : null, 'room' => $e['room_id'] ? (int)$e['room_id'] : null, 'day' => (int)$e['day'], 'pi' => $pIndex[$e['period_id']]];
        }
    }
    $lessons = [];
    $diag = [];
    foreach ($cs as $row) {
        $t = $assign[$row['class_id'] . ':' . $row['subject_id']] ?? null;
        if (!$t) {
            $diag[] = ['level' => 'error', 'msg' => t('No teacher assigned for :s in :c.', ['s' => $row['subject_name'], 'c' => $row['class_name']])];
            continue;
        }
        $lessons[] = ['class' => (int)$row['class_id'], 'subject' => (int)$row['subject_id'], 'teacher' => $t, 'ppw' => (int)$row['periods_per_week'], 'doubles' => (int)$row['double_periods'], 'room_type' => $row['room_type'] ?: 'classroom', 'label' => $row['class_name'] . ' · ' . $row['subject_name']];
    }
    return [
        'days' => $days,
        'periods' => array_map(fn($p) => ['id' => (int)$p['id'], 'name' => $p['name'], 'start' => $p['start_time']], $periods),
        'adjacent' => $adj,
        'classes' => array_map(fn($c) => ['id' => (int)$c['id'], 'name' => $c['name'], 'home_room' => $c['home_room_id'] ? (int)$c['home_room_id'] : null, 'size' => (int)$c['size']], $classes),
        'rooms' => array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name'], 'type' => $r['room_type'], 'capacity' => (int)$r['capacity']], $rooms),
        'teachers' => $teachers,
        'lessons' => $lessons,
        'locked' => $locked,
        'prefs' => $prefs,
        'pre_diagnostics' => $diag,
    ];
}

/** Static feasibility diagnostics before solving. */
function tt_precheck(array $P): array
{
    $diag = $P['pre_diagnostics'];
    $nSlots = count($P['days']) * count($P['periods']);
    $byClass = [];
    $byTeacher = [];
    $names = array_column($P['classes'], 'name', 'id');
    foreach ($P['lessons'] as $l) {
        $byClass[$l['class']] = ($byClass[$l['class']] ?? 0) + $l['ppw'];
        $byTeacher[$l['teacher']] = ($byTeacher[$l['teacher']] ?? 0) + $l['ppw'];
        if ($l['doubles'] * 2 > $l['ppw']) $diag[] = ['level' => 'error', 'msg' => t(':l asks for more double periods than weekly periods.', ['l' => $l['label']])];
    }
    foreach ($byClass as $c => $n) {
        if ($n > $nSlots) $diag[] = ['level' => 'error', 'msg' => t('Class :c needs :n periods but only :s teaching slots exist per week.', ['c' => $names[$c] ?? $c, 'n' => $n, 's' => $nSlots])];
    }
    foreach ($byTeacher as $t => $n) {
        $info = $P['teachers'][$t] ?? null;
        if (!$info) continue;
        $avail = $nSlots - count($info['unavailable']);
        $cap = min($avail, $info['max_day'] * count($P['days']));
        if ($n > $cap) $diag[] = ['level' => 'error', 'msg' => t(':t must teach :n periods but can only take :c (availability / daily maximum).', ['t' => $info['name'], 'n' => $n, 'c' => $cap])];
    }
    $types = array_unique(array_column($P['rooms'], 'type'));
    foreach ($P['lessons'] as $l) {
        if ($l['room_type'] !== 'classroom' && $P['rooms'] && !in_array($l['room_type'], $types, true)) {
            $diag[] = ['level' => 'warning', 'msg' => t('No room of type :t exists for :l; it will be scheduled without a special room.', ['t' => $l['room_type'], 'l' => $l['label']])];
        }
    }
    return $diag;
}

/** Built-in CSP solver. Returns ['status'=>'ok'|'infeasible', 'entries'=>[], 'unplaced'=>[], 'diagnostics'=>[], 'stats'=>[]] */
function tt_solve_php(array $P, int $nodeLimit = 4000): array
{
    $t0 = microtime(true);
    $diag = tt_precheck($P);
    $days = $P['days'];
    $nP = count($P['periods']);
    $adj = $P['adjacent'];
    $classInfo = [];
    foreach ($P['classes'] as $c) $classInfo[$c['id']] = $c;
    $roomsByType = [];
    foreach ($P['rooms'] as $r) $roomsByType[$r['type']][] = $r;
    $unavail = [];
    foreach ($P['teachers'] as $tid => $t) foreach ($t['unavailable'] as [$d, $pi]) $unavail[$tid][$d][$pi] = true;
    $preferMorning = [];
    $avoidAfternoon = [];
    foreach ($P['prefs'] as $pr) {
        if ($pr['kind'] === 'subject_morning') $preferMorning[(int)($pr['params']['subject_id'] ?? 0)] = max(1, $pr['weight']);
    }
    $morningCut = 0;
    foreach ($P['periods'] as $i => $p) if ($p['start'] < '12:00:00') $morningCut = $i + 1;

    $S = ['cb' => [], 'tb' => [], 'rb' => [], 'tdc' => [], 'sdc' => []];
    $entries = [];
    $place = function (array $u, int $d, int $pi, ?int $room) use (&$S, &$entries) {
        for ($k = 0; $k < $u['len']; $k++) {
            $S['cb'][$u['class']][$d][$pi + $k] = true;
            $S['tb'][$u['teacher']][$d][$pi + $k] = true;
            if ($room) $S['rb'][$room][$d][$pi + $k] = true;
            $entries[] = ['class' => $u['class'], 'subject' => $u['subject'], 'teacher' => $u['teacher'], 'room' => $room, 'day' => $d, 'pi' => $pi + $k, 'locked' => !empty($u['locked'])];
        }
        $S['tdc'][$u['teacher']][$d] = ($S['tdc'][$u['teacher']][$d] ?? 0) + $u['len'];
        $S['sdc'][$u['class']][$u['subject']][$d] = ($S['sdc'][$u['class']][$u['subject']][$d] ?? 0) + $u['len'];
    };
    $unplace = function (array $u, int $d, int $pi, ?int $room) use (&$S, &$entries) {
        for ($k = 0; $k < $u['len']; $k++) {
            unset($S['cb'][$u['class']][$d][$pi + $k], $S['tb'][$u['teacher']][$d][$pi + $k]);
            if ($room) unset($S['rb'][$room][$d][$pi + $k]);
            array_pop($entries);
        }
        $S['tdc'][$u['teacher']][$d] -= $u['len'];
        $S['sdc'][$u['class']][$u['subject']][$d] -= $u['len'];
    };
    // Locked entries first (SMS-FR-035)
    $lockedCount = [];
    foreach ($P['locked'] as $l) {
        $u = ['class' => $l['class'], 'subject' => $l['subject'], 'teacher' => $l['teacher'] ?? 0, 'len' => 1, 'locked' => true];
        if (!empty($S['cb'][$u['class']][$l['day']][$l['pi']]) || ($u['teacher'] && !empty($S['tb'][$u['teacher']][$l['day']][$l['pi']]))) {
            $diag[] = ['level' => 'error', 'msg' => t('Two locked entries clash; one was ignored.')];
            continue;
        }
        $place($u, $l['day'], $l['pi'], $l['room']);
        $lockedCount[$l['class'] . ':' . $l['subject']] = ($lockedCount[$l['class'] . ':' . $l['subject']] ?? 0) + 1;
    }
    // Lesson units
    $units = [];
    $maxPerDay = [];
    foreach ($P['lessons'] as $l) {
        $need = $l['ppw'] - ($lockedCount[$l['class'] . ':' . $l['subject']] ?? 0);
        $maxPerDay[$l['class'] . ':' . $l['subject']] = max(2, (int)ceil($l['ppw'] / max(1, count($days))));
        $doubles = min($l['doubles'], intdiv(max(0, $need), 2));
        for ($i = 0; $i < $doubles; $i++) $units[] = $l + ['len' => 2];
        for ($i = 0; $i < $need - 2 * $doubles; $i++) $units[] = $l + ['len' => 1];
    }
    // Most-constrained first: doubles, then busiest teachers, then busiest classes
    $tLoad = [];
    $cLoad = [];
    foreach ($units as $u) { $tLoad[$u['teacher']] = ($tLoad[$u['teacher']] ?? 0) + $u['len'] + count($P['teachers'][$u['teacher']]['unavailable'] ?? []) / 4; $cLoad[$u['class']] = ($cLoad[$u['class']] ?? 0) + $u['len']; }
    if (!empty($P['priority_daily'])) {
        // Clash rule for sheet imports: a teacher with more periods per available day is placed first, so when two
        // teachers compete for a day the busier one keeps it and the other is offered other days afterwards.
        $daily = [];
        foreach ($tLoad as $tid => $_) {
            $periods = 0;
            foreach ($units as $u) if ($u['teacher'] === $tid) $periods += $u['len'];
            $free = 0;
            foreach ($days as $d) for ($pi = 0; $pi < $nP; $pi++) if (empty($unavail[$tid][$d][$pi])) { $free++; break; }
            $daily[$tid] = $periods / max(1, $free);
        }
        usort($units, fn($a, $b) => [$b['len'], $daily[$b['teacher']], $tLoad[$b['teacher']], $cLoad[$b['class']], $a['subject']] <=> [$a['len'], $daily[$a['teacher']], $tLoad[$a['teacher']], $cLoad[$a['class']], $b['subject']]);
    } else {
        usort($units, fn($a, $b) => [$b['len'], $tLoad[$b['teacher']], $cLoad[$b['class']], $a['subject']] <=> [$a['len'], $tLoad[$a['teacher']], $cLoad[$a['class']], $b['subject']]);
    }

    $pickRoom = function (array $u, int $d, int $pi) use (&$S, $roomsByType, $classInfo) {
        $type = $u['room_type'] ?? 'classroom';
        $free = function ($rid) use (&$S, $d, $pi, $u) {
            for ($k = 0; $k < $u['len']; $k++) if (!empty($S['rb'][$rid][$d][$pi + $k])) return false;
            return true;
        };
        $home = $classInfo[$u['class']]['home_room'] ?? null;
        if ($type === 'classroom' && $home) return $free($home) ? $home : false;
        $cands = $roomsByType[$type] ?? ($type === 'classroom' ? [] : []);
        if (!$cands) return null; // no rooms of that type: unconstrained
        $size = $classInfo[$u['class']]['size'] ?? 0;
        foreach ($cands as $r) if ($r['capacity'] >= $size && $free($r['id'])) return $r['id'];
        return false;
    };
    $feasible = function (array $u, int $d, int $pi) use (&$S, $nP, $adj, $unavail, $P, $maxPerDay) {
        if ($u['len'] === 2 && (empty($adj[$pi]) || $pi + 1 >= $nP)) return false;
        $tmax = $P['teachers'][$u['teacher']]['max_day'] ?? 6;
        if (($S['tdc'][$u['teacher']][$d] ?? 0) + $u['len'] > $tmax) return false;
        if (($S['sdc'][$u['class']][$u['subject']][$d] ?? 0) + $u['len'] > $maxPerDay[$u['class'] . ':' . $u['subject']]) return false;
        for ($k = 0; $k < $u['len']; $k++) {
            if (!empty($S['cb'][$u['class']][$d][$pi + $k])) return false;
            if (!empty($S['tb'][$u['teacher']][$d][$pi + $k])) return false;
            if (!empty($unavail[$u['teacher']][$d][$pi + $k])) return false;
        }
        return true;
    };
    $score = function (array $u, int $d, int $pi) use (&$S, $preferMorning, $morningCut) {
        $s = ($S['sdc'][$u['class']][$u['subject']][$d] ?? 0) * 20;          // spread a subject across the week
        $s += ($S['tdc'][$u['teacher']][$d] ?? 0) * 2;                       // balance teacher workload
        if (isset($preferMorning[$u['subject']]) && $pi >= $morningCut) $s += 8 * $preferMorning[$u['subject']];
        // reduce teacher gaps: prefer slots adjacent to the teacher's other lessons that day
        $tb = $S['tb'][$u['teacher']][$d] ?? [];
        if ($tb && empty($tb[$pi - 1]) && empty($tb[$pi + $u['len']])) $s += 3;
        $s += $pi * 0.1;                                                     // mild preference for earlier periods
        return $s;
    };
    $nodes = 0;
    $n = count($units);
    // Dynamic most-constrained-variable search (MRV) with forward checking:
    // at each step, place the unit with the fewest feasible slots; fail fast if any unit has none.
    $candidates = function (array $u) use ($days, $nP, $feasible, $pickRoom, $score) {
        $c = [];
        foreach ($days as $d) for ($pi = 0; $pi < $nP; $pi++) if ($feasible($u, $d, $pi) && $pickRoom($u, $d, $pi) !== false) $c[] = [$score($u, $d, $pi), $d, $pi];
        return $c;
    };
    $solve = function (array $remaining) use (&$solve, &$nodes, $nodeLimit, $units, $candidates, $pickRoom, $place, $unplace) {
        if (!$remaining) return true;
        if (++$nodes > $nodeLimit) throw new OverflowException('node limit');
        $best = null; $bestC = null; $seen = [];
        foreach ($remaining as $idx) {
            $u = $units[$idx];
            $sig = $u['class'] . ':' . $u['subject'] . ':' . $u['len'];
            if (isset($seen[$sig])) continue; // identical units share the same domain
            $seen[$sig] = true;
            $c = $candidates($u);
            if (!$c) return false;
            if ($bestC === null || count($c) < count($bestC) || (count($c) === count($bestC) && $u['len'] > $units[$best]['len'])) { $best = $idx; $bestC = $c; }
            if (count($c) === 1) break;
        }
        usort($bestC, fn($a, $b) => $a[0] <=> $b[0]);
        $u = $units[$best];
        $rest = array_values(array_diff($remaining, [$best]));
        foreach (array_slice($bestC, 0, 12) as [, $d, $pi]) {
            $room = $pickRoom($u, $d, $pi);
            $place($u, $d, $pi, $room);
            if ($solve($rest)) return true;
            $unplace($u, $d, $pi, $room);
        }
        return false;
    };
    $status = 'ok';
    $unplaced = [];
    $unplacedUnits = [];
    $hardErrors = count(array_filter($diag, fn($x) => $x['level'] === 'error'));
    $ok = false;
    if ($n > 0) {
        try { $ok = $solve(array_keys($units)); } catch (OverflowException $e) { $ok = false; }
    } else $ok = true;
    if (!$ok) {
        // Greedy pass: place what fits without ever breaking a hard rule; report the rest.
        $entries = [];
        $S = ['cb' => [], 'tb' => [], 'rb' => [], 'tdc' => [], 'sdc' => []];
        foreach ($P['locked'] as $l) $place(['class' => $l['class'], 'subject' => $l['subject'], 'teacher' => $l['teacher'] ?? 0, 'len' => 1, 'locked' => true], $l['day'], $l['pi'], $l['room']);
        foreach ($units as $u) {
            $done = false;
            $cands = [];
            foreach ($days as $d) for ($pi = 0; $pi < $nP; $pi++) if ($feasible($u, $d, $pi)) $cands[] = [$score($u, $d, $pi), $d, $pi];
            usort($cands, fn($a, $b) => $a[0] <=> $b[0]);
            foreach ($cands as [, $d, $pi]) {
                $room = $pickRoom($u, $d, $pi);
                if ($room === false) continue;
                $place($u, $d, $pi, $room);
                $done = true;
                break;
            }
            if (!$done) {
                $unplaced[] = $u['label'] . ($u['len'] === 2 ? ' (' . t('double') . ')' : '');
                $unplacedUnits[] = ['class' => $u['class'], 'subject' => $u['subject'], 'teacher' => $u['teacher'], 'len' => $u['len']];
            }
        }
        if ($unplaced) {
            $status = 'infeasible';
            $counts = array_count_values($unplaced);
            foreach ($counts as $lbl => $c) $diag[] = ['level' => 'error', 'msg' => t('Could not place :n period(s) of :l without breaking a hard rule.', ['n' => $c, 'l' => $lbl])];
        }
    }
    if ($hardErrors > 0 && $status === 'ok' && array_filter($diag, fn($x) => $x['level'] === 'error' && !str_contains($x['msg'], 'locked'))) {
        // Missing assignments etc. mean the curriculum is not fully scheduled
        $status = 'infeasible';
    }
    // Soft score: teacher gaps
    $gaps = 0;
    foreach ($S['tb'] as $t => $byDay) foreach ($byDay as $d => $slots) {
        $ks = array_keys(array_filter($slots));
        if (count($ks) > 1) $gaps += (max($ks) - min($ks) + 1) - count($ks);
    }
    return [
        'status' => $status, 'entries' => $entries, 'unplaced' => $unplaced, 'unplaced_units' => $unplacedUnits, 'diagnostics' => $diag,
        'stats' => ['units' => $n, 'nodes' => $nodes, 'teacher_gaps' => $gaps, 'seconds' => round(microtime(true) - $t0, 3), 'engine' => 'php-csp'],
    ];
}

/** Call the Python OR-Tools CP-SAT service. */
function tt_solve_ortools(array $P): array
{
    $ch = curl_init(config('solver.url'));
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => (int)config('solver.time_limit', 20) + 10,
        CURLOPT_POSTFIELDS => json_encode(['problem' => $P, 'time_limit' => (int)config('solver.time_limit', 20)]),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . config('solver.token')]]);
    $res = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($res === false || $code !== 200) throw new RuntimeException('Solver service unavailable (HTTP ' . $code . ')');
    $r = json_decode($res, true);
    if (!is_array($r) || !isset($r['status'])) throw new RuntimeException('Invalid solver response');
    $r['diagnostics'] = array_merge(tt_precheck($P), $r['diagnostics'] ?? []);
    return $r;
}

/** Detect clashes in a stored version (SMS-FR-034). */
function tt_conflicts(int $versionId): array
{
    $sid = (int) val('SELECT school_id FROM timetable_versions WHERE id=?', [$versionId]);
    $out = [];
    $checks = [
        'teacher' => 'SELECT day, period_id, teacher_id AS k, GROUP_CONCAT(id) ids, COUNT(*) n FROM timetable_entries WHERE version_id=? AND teacher_id IS NOT NULL GROUP BY day, period_id, teacher_id HAVING n>1',
        'class' => 'SELECT day, period_id, class_id AS k, GROUP_CONCAT(id) ids, COUNT(*) n FROM timetable_entries WHERE version_id=? GROUP BY day, period_id, class_id HAVING n>1',
        'room' => 'SELECT day, period_id, room_id AS k, GROUP_CONCAT(id) ids, COUNT(*) n FROM timetable_entries WHERE version_id=? AND room_id IS NOT NULL GROUP BY day, period_id, room_id HAVING n>1',
    ];
    foreach ($checks as $type => $sql) {
        foreach (all($sql, [$versionId]) as $r) $out[] = ['type' => $type, 'day' => (int)$r['day'], 'period_id' => (int)$r['period_id'], 'key' => (int)$r['k'], 'entry_ids' => array_map('intval', explode(',', $r['ids']))];
    }
    foreach (all('SELECT e.id, e.day, e.period_id, e.teacher_id FROM timetable_entries e JOIN teacher_unavailability u ON u.teacher_id=e.teacher_id AND u.day=e.day AND u.period_id=e.period_id WHERE e.version_id=?', [$versionId]) as $r) {
        $out[] = ['type' => 'unavailable', 'day' => (int)$r['day'], 'period_id' => (int)$r['period_id'], 'key' => (int)$r['teacher_id'], 'entry_ids' => [(int)$r['id']]];
    }
    return $out;
}

/** Store a solver result as a new draft version. */
function tt_store_result(int $schoolId, array $P, array $res, string $name, ?int $termId, int $userId): int
{
    return tx(function () use ($schoolId, $P, $res, $name, $termId, $userId) {
        $vid = insert('timetable_versions', [
            'school_id' => $schoolId, 'term_id' => $termId, 'name' => $name, 'status' => 'draft', 'solver' => $res['stats']['engine'] ?? 'php-csp',
            'diagnostics' => json_encode(['diagnostics' => $res['diagnostics'], 'stats' => $res['stats'], 'unplaced' => $res['unplaced'] ?? [], 'source' => $P['source'] ?? 'builder'], JSON_UNESCAPED_UNICODE),
            'soft_score' => $res['stats']['teacher_gaps'] ?? null, 'created_by' => $userId,
        ]);
        foreach ($res['entries'] as $e) {
            insert('timetable_entries', ['school_id' => $schoolId, 'version_id' => $vid, 'class_id' => $e['class'], 'subject_id' => $e['subject'], 'teacher_id' => $e['teacher'] ?: null, 'room_id' => $e['room'] ?: null, 'day' => $e['day'], 'period_id' => $P['periods'][$e['pi']]['id'], 'locked' => !empty($e['locked']) ? 1 : 0]);
        }
        $hc = count(tt_conflicts($vid));
        update('timetable_versions', ['hard_conflicts' => $hc], 'id=?', [$vid]);
        insert('generation_runs', ['school_id' => $schoolId, 'version_id' => $vid, 'solver' => $res['stats']['engine'] ?? 'php-csp', 'status' => $res['status'] === 'ok' ? 'ok' : 'infeasible', 'stats' => json_encode($res['stats']), 'created_by' => $userId]);
        return $vid;
    });
}

/** Rank substitute teachers for an entry on a date (SMS-FR-038). */
function tt_substitutes(array $entry, string $date): array
{
    $sid = (int)$entry['school_id'];
    $busy = array_map('intval', array_column(all('SELECT teacher_id FROM timetable_entries WHERE version_id=? AND day=? AND period_id=? AND teacher_id IS NOT NULL', [$entry['version_id'], $entry['day'], $entry['period_id']]), 'teacher_id'));
    $unav = array_map('intval', array_column(all('SELECT teacher_id FROM teacher_unavailability WHERE school_id=? AND day=? AND period_id=?', [$sid, $entry['day'], $entry['period_id']]), 'teacher_id'));
    $leave = array_map('intval', array_column(all("SELECT user_id FROM leave_requests WHERE school_id=? AND status='approved' AND ? BETWEEN start_date AND end_date", [$sid, $date]), 'user_id'));
    $subName = (string) val('SELECT name FROM subjects WHERE id=?', [$entry['subject_id']]);
    $out = [];
    foreach (all("SELECT u.id, u.name, sp.specialties, sp.qualifications FROM users u JOIN user_roles r ON r.user_id=u.id AND r.role='teacher' LEFT JOIN staff_profiles sp ON sp.user_id=u.id WHERE u.school_id=? AND u.status='active'", [$sid]) as $t) {
        $id = (int)$t['id'];
        if ($id === (int)$entry['teacher_id'] || in_array($id, $busy, true) || in_array($id, $unav, true) || in_array($id, $leave, true)) continue;
        $score = 0;
        $why = [];
        if (val('SELECT 1 FROM teacher_assignments WHERE teacher_id=? AND subject_id=? LIMIT 1', [$id, $entry['subject_id']])) { $score += 5; $why[] = t('teaches this subject'); }
        if ($subName && stripos((string)$t['specialties'] . ' ' . (string)$t['qualifications'], $subName) !== false) { $score += 3; $why[] = t('qualified in subject'); }
        if (val('SELECT 1 FROM teacher_assignments WHERE teacher_id=? AND class_id=? LIMIT 1', [$id, $entry['class_id']])) { $score += 2; $why[] = t('knows the class'); }
        $load = (int) val('SELECT COUNT(*) FROM timetable_entries WHERE version_id=? AND day=? AND teacher_id=?', [$entry['version_id'], $entry['day'], $id]);
        $score -= $load * 0.5;
        $why[] = t(':n periods that day', ['n' => $load]);
        $out[] = ['id' => $id, 'name' => $t['name'], 'score' => $score, 'why' => implode(' · ', $why)];
    }
    usort($out, fn($a, $b) => $b['score'] <=> $a['score']);
    return array_slice($out, 0, 8);
}

/**
 * Natural-language preference -> proposed constraint (SMS-FR-037). Rule-based parser
 * (works offline); results are proposals that the administrator must accept.
 */
function tt_parse_preference(string $text, int $schoolId): array
{
    $txt = mb_strtolower($text);
    $days = ['monday' => 1, 'lundi' => 1, 'tuesday' => 2, 'mardi' => 2, 'wednesday' => 3, 'mercredi' => 3, 'thursday' => 4, 'jeudi' => 4, 'friday' => 5, 'vendredi' => 5, 'saturday' => 6, 'samedi' => 6];
    $teacher = null;
    foreach (all("SELECT u.id, u.name FROM users u JOIN user_roles r ON r.user_id=u.id AND r.role='teacher' WHERE u.school_id=?", [$schoolId]) as $t) {
        foreach (preg_split('/\s+/', mb_strtolower($t['name'])) as $part) {
            if (mb_strlen($part) > 2 && !in_array($part, ['mr', 'mrs', 'ms', 'dr', 'mme', 'm.'], true) && str_contains($txt, $part)) { $teacher = $t; break 2; }
        }
    }
    $subject = null;
    foreach (all('SELECT id, name FROM subjects WHERE school_id=?', [$schoolId]) as $s) {
        if (str_contains($txt, mb_strtolower($s['name']))) { $subject = $s; break; }
    }
    $day = 0;
    foreach ($days as $k => $v) if (str_contains($txt, $k)) { $day = $v; break; }
    $part = str_contains($txt, 'morning') || str_contains($txt, 'matin') ? 'morning' : (str_contains($txt, 'afternoon') || str_contains($txt, 'après-midi') || str_contains($txt, 'apres-midi') ? 'afternoon' : 'all');
    if ($teacher && $day && preg_match('/not available|unavailable|absent|indisponible|pas disponible|cannot|can\'t/', $txt)) {
        return ['kind' => 'teacher_unavailable', 'hard' => 1, 'params' => ['teacher_id' => (int)$teacher['id'], 'day' => $day, 'part' => $part], 'summary' => t(':t is unavailable on :d (:p).', ['t' => $teacher['name'], 'd' => day_name($day), 'p' => t($part)])];
    }
    if ($teacher && preg_match('/(\d+)\s*(periods|lessons|heures|périodes|periodes)/', $txt, $m)) {
        return ['kind' => 'teacher_max_day', 'hard' => 1, 'params' => ['teacher_id' => (int)$teacher['id'], 'max' => (int)$m[1]], 'summary' => t(':t teaches at most :n periods a day.', ['t' => $teacher['name'], 'n' => $m[1]])];
    }
    if ($subject && $part === 'morning') {
        return ['kind' => 'subject_morning', 'hard' => 0, 'params' => ['subject_id' => (int)$subject['id']], 'summary' => t('Prefer :s in the morning.', ['s' => $subject['name']])];
    }
    return [];
}
