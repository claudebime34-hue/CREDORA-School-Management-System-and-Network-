<?php
/**
 * Scheduled jobs: meeting reminders, overdue library books, low stock.
 * Run hourly by the background alert worker (no server cron needed) or by `php cron.php`.
 */

/** Run the jobs if they have not run in the last hour. */
function scheduled_jobs_maybe(): void
{
    $stamp = EDV_ROOT . '/storage/logs/.jobs_last_run';
    if (is_file($stamp) && filemtime($stamp) > time() - 3600) return;
    @touch($stamp);
    scheduled_jobs();
}

function scheduled_jobs(): array
{
    $done = [];
    // Parent–teacher meetings: remind both sides the day before
    foreach (all("SELECT b.*, s.starts_at, s.teacher_id, s.mode, s.location, s.school_id sid2, st.first_name, st.last_name, u.name tname
                  FROM meeting_bookings b JOIN meeting_slots s ON s.id=b.slot_id JOIN students st ON st.id=b.student_id JOIN users u ON u.id=s.teacher_id
                  WHERE b.status='booked' AND b.reminded=0 AND s.status='open' AND s.starts_at BETWEEN NOW() AND NOW() + INTERVAL 24 HOUR") as $b) {
        $when = fdate($b['starts_at'], true);
        $where = $b['mode'] === 'in_person' ? ($b['location'] ?: t('at school')) : t(ucfirst(str_replace('_', ' ', $b['mode'])));
        notify('sms', (int)$b['parent_id'], t('Reminder: meeting with :t', ['t' => $b['tname']]), $when . ' · ' . $where . ' · ' . $b['first_name'] . ' ' . $b['last_name'], url('sms/meetings'), ['sms']);
        notify('sms', (int)$b['teacher_id'], t('Reminder: parent meeting'), $when . ' · ' . $b['first_name'] . ' ' . $b['last_name'], url('sms/meetings'));
        update('meeting_bookings', ['reminded' => 1], 'id=?', [$b['id']]);
        $done[] = 'meeting ' . $b['id'];
    }
    // Library: tell parents once when a book is overdue
    foreach (all("SELECT l.*, b.title, st.first_name FROM library_loans l JOIN library_books b ON b.id=l.book_id LEFT JOIN students st ON st.id=l.student_id
                  WHERE l.returned_at IS NULL AND l.reminded=0 AND l.due_at < CURDATE()") as $l) {
        if ($l['student_id']) notify_guardians((int)$l['student_id'], t('Library book overdue'), t(':n has not returned “:b” (due :d).', ['n' => $l['first_name'], 'b' => $l['title'], 'd' => fdate($l['due_at'])]), url('sms/dashboard'), ['sms']);
        elseif ($l['user_id']) notify('sms', (int)$l['user_id'], t('Library book overdue'), t('“:b” was due :d.', ['b' => $l['title'], 'd' => fdate($l['due_at'])]), url('sms/operations', ['tab' => 'library']));
        update('library_loans', ['reminded' => 1], 'id=?', [$l['id']]);
        $done[] = 'loan ' . $l['id'];
    }
    // Inventory: one low-stock summary per school per day
    $flag = EDV_ROOT . '/storage/logs/.stock_' . date('Ymd');
    if (!is_file($flag)) {
        @touch($flag);
        foreach (all('SELECT school_id, COUNT(*) n, GROUP_CONCAT(name ORDER BY name SEPARATOR ", ") names FROM inventory_items WHERE min_quantity > 0 AND quantity <= min_quantity GROUP BY school_id') as $s) {
            $admins = array_column(all("SELECT u.id FROM users u JOIN user_roles r ON r.user_id=u.id AND r.role='admin' WHERE u.school_id=? AND u.status='active'", [$s['school_id']]), 'id');
            notify_many('sms', $admins, t('Low stock: :n item(s)', ['n' => $s['n']]), mb_strimwidth($s['names'], 0, 200, '…'), url('sms/operations', ['tab' => 'inventory']));
            $done[] = 'stock ' . $s['school_id'];
        }
    }
    // Fee instalment plans: reminders, late notices, completion, default
    $done = array_merge($done, feeplan_jobs());
    // Database backup: once a day, if enabled in config
    if (config('backup.enabled') && !is_file(EDV_ROOT . '/storage/backups/credora-' . date('Y-m-d') . '.sql.gz')) {
        $r = database_backup();
        $done[] = $r['ok'] ? 'backup ' . basename($r['file']) : 'backup failed: ' . $r['error'];
        if (!$r['ok']) log_line('error.log', 'Backup failed: ' . $r['error']);
    }
    return $done;
}

/**
 * Dump the database to storage/backups/credora-YYYY-MM-DD.sql.gz with mysqldump and keep the last N days.
 * The password goes in a temporary option file, never on the command line (where other users could see it).
 */
function database_backup(): array
{
    @set_time_limit(600);
    $dir = EDV_ROOT . '/storage/backups';
    if (!is_dir($dir)) @mkdir($dir, 0750, true);
    $db = (array) config('db');
    $cnf = tempnam(sys_get_temp_dir(), 'edvbk');
    file_put_contents($cnf, "[client]\nhost=" . ($db['host'] ?? '127.0.0.1') . "\nport=" . ($db['port'] ?? 3306) . "\nuser=" . ($db['user'] ?? '') . "\npassword=\"" . addcslashes((string)($db['pass'] ?? ''), '"\\') . "\"\n");
    @chmod($cnf, 0600);
    $sql = $dir . '/credora-' . date('Y-m-d') . '.sql';
    $cmd = [(string) config('backup.mysqldump', 'mysqldump'), '--defaults-extra-file=' . $cnf, '--single-transaction', '--routines', '--default-character-set=utf8mb4', '--result-file=' . $sql, (string)($db['name'] ?? '')];
    $p = @proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $err = '';
    $code = 1;
    if (is_resource($p)) { stream_get_contents($pipes[1]); $err = trim(stream_get_contents($pipes[2])); $code = proc_close($p); }
    @unlink($cnf);
    if ($code !== 0 || !is_file($sql) || filesize($sql) < 100) { @unlink($sql); return ['ok' => false, 'error' => $err ?: 'mysqldump could not run (check backup.mysqldump in config)']; }
    // Compress in chunks so large databases do not exhaust memory
    $in = fopen($sql, 'rb'); $out = gzopen($sql . '.gz', 'wb6');
    while (!feof($in)) gzwrite($out, fread($in, 1 << 20));
    fclose($in); gzclose($out); @unlink($sql);
    $keep = max(1, (int) config('backup.keep_days', 14));
    foreach (glob($dir . '/credora-*.sql.gz') ?: [] as $f) if (filemtime($f) < time() - $keep * 86400) @unlink($f);
    return ['ok' => true, 'file' => $sql . '.gz', 'size' => filesize($sql . '.gz')];
}
