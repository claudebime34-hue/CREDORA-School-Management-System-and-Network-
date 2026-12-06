<?php
/**
 * Fee instalment plans and moratoriums.
 * A plan spreads a student's outstanding balance over dated instalments. Payments made after the plan
 * starts are applied to the instalments in order, so instalment status is always computed from real
 * payments (nothing to keep in sync). An approved plan produces a signed moratorium document.
 */

const FEEPLAN_GRACE_DAYS = 15;   // an instalment this many days late ends the moratorium (status "defaulted")

/** Open plan for a student (requested or active), if any. */
function feeplan_open(int $studentId): ?array
{
    return one("SELECT * FROM fee_plans WHERE student_id=? AND status IN ('requested','active') ORDER BY id DESC LIMIT 1", [$studentId]);
}

/** Schedule with what has been paid against each instalment. */
function feeplan_progress(array $plan): array
{
    $rows = all('SELECT * FROM fee_plan_installments WHERE plan_id=? ORDER BY seq', [$plan['id']]);
    $paid = max(0, (int) val("SELECT COALESCE(SUM(amount),0) FROM payments WHERE student_id=? AND status IN ('verified','reversed') AND paid_at >= ?", [$plan['student_id'], $plan['starts_at']]));
    $left = $paid;
    $today = date('Y-m-d');
    $next = null; $late = 0; $lateDays = 0;
    foreach ($rows as &$r) {
        $r['paid'] = min((int)$r['amount'], $left);
        $left -= $r['paid'];
        $r['remaining'] = (int)$r['amount'] - $r['paid'];
        $r['state'] = $r['remaining'] <= 0 ? 'paid' : ($r['due_date'] < $today ? 'late' : ($r['paid'] > 0 ? 'partial' : 'due'));
        if ($r['state'] === 'late') { $late++; $lateDays = max($lateDays, (int) floor((strtotime($today) - strtotime($r['due_date'])) / 86400)); }
        if ($r['remaining'] > 0 && !$next) $next = $r;
    }
    unset($r);
    $total = (int)$plan['total'];
    return ['rows' => $rows, 'paid' => min($paid, $total), 'remaining' => max(0, $total - $paid), 'next' => $next, 'late' => $late, 'late_days' => $lateDays, 'pct' => $total ? (int) min(100, round($paid * 100 / $total)) : 100];
}

/** True when a student is on an active plan and not behind: overdue invoices should not trigger alarms. */
function feeplan_on_track(int $studentId): bool
{
    $p = one("SELECT * FROM fee_plans WHERE student_id=? AND status='active' ORDER BY id DESC LIMIT 1", [$studentId]);
    return $p && feeplan_progress($p)['late'] === 0;
}

/** Equal instalments (rounded to 500 XAF, the last one absorbs the difference). */
function feeplan_split(int $total, int $n, string $first, string $every = 'month'): array
{
    $n = max(1, min(12, $n));
    $base = (int) (floor($total / $n / 500) * 500) ?: (int) floor($total / $n);
    $rows = [];
    $d = new DateTime($first);
    for ($i = 1; $i <= $n; $i++) {
        $rows[] = ['due_date' => $d->format('Y-m-d'), 'amount' => $i === $n ? $total - $base * ($n - 1) : $base];
        $d->modify($every === 'fortnight' ? '+14 days' : ($every === 'week' ? '+7 days' : '+1 month'));
    }
    return $rows;
}

/** Read schedule rows from a form (due[] and amt[]), check them, return [rows, error]. */
function feeplan_rows_from_post(int $total): array
{
    $rows = [];
    foreach ((array)($_POST['due'] ?? []) as $i => $d) {
        $amt = (int) preg_replace('/\D/', '', (string)($_POST['amt'][$i] ?? ''));
        if ($d === '' && !$amt) continue;
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$d) || $amt <= 0) return [[], t('Each instalment needs a date and an amount.')];
        $rows[] = ['due_date' => $d, 'amount' => $amt];
    }
    if (count($rows) < 2 || count($rows) > 12) return [[], t('A plan has between 2 and 12 instalments.')];
    usort($rows, fn($a, $b) => strcmp($a['due_date'], $b['due_date']));
    if ($rows[0]['due_date'] < date('Y-m-d')) return [[], t('The first instalment cannot be in the past.')];
    $sum = array_sum(array_column($rows, 'amount'));
    if ($sum !== $total) return [[], t('The instalments add up to :s but the balance is :t.', ['s' => money($sum), 't' => money($total)])];
    return [$rows, null];
}

function feeplan_save_rows(int $planId, int $schoolId, array $rows): void
{
    q('DELETE FROM fee_plan_installments WHERE plan_id=?', [$planId]);
    foreach (array_values($rows) as $i => $r) insert('fee_plan_installments', ['school_id' => $schoolId, 'plan_id' => $planId, 'seq' => $i + 1, 'due_date' => $r['due_date'], 'amount' => (int)$r['amount']]);
}

function feeplan_number(int $schoolId): string
{
    $like = 'MOR-' . date('Y') . '-%';
    $last = (string) val('SELECT plan_no FROM fee_plans WHERE school_id=? AND plan_no LIKE ? ORDER BY id DESC LIMIT 1', [$schoolId, $like]);
    return 'MOR-' . date('Y') . '-' . str_pad((string)((int) substr($last, -4) + 1), 4, '0', STR_PAD_LEFT);
}

/** Finance staff of a school (they decide on plans); the administrators if the school has no finance account. */
function feeplan_staff(int $schoolId): array
{
    $ids = fn(string $role) => array_map('intval', array_column(all("SELECT DISTINCT u.id FROM users u JOIN user_roles r ON r.user_id=u.id AND r.role=? WHERE u.school_id=? AND u.status='active'", [$role, $schoolId]), 'id'));
    return $ids('finance') ?: $ids('admin');
}

/** Scheduled job: reminders before each instalment, late notices, completion and default. */
function feeplan_jobs(): array
{
    $done = [];
    foreach (all("SELECT p.*, s.first_name, s.last_name FROM fee_plans p JOIN students s ON s.id=p.student_id WHERE p.status='active'") as $p) {
        $g = feeplan_progress($p);
        $name = $p['first_name'] . ' ' . $p['last_name'];
        $link = url('sms/parent', ['a' => 'fees', 'id' => $p['student_id']]);
        if ($g['remaining'] <= 0) {
            update('fee_plans', ['status' => 'completed'], 'id=?', [$p['id']]);
            notify_guardians((int)$p['student_id'], t('Payment plan completed'), t('Thank you! The payment plan :n for :s is fully paid.', ['n' => $p['plan_no'], 's' => $name]), $link);
            $done[] = 'plan completed ' . $p['id'];
            continue;
        }
        foreach ($g['rows'] as $r) {
            if ($r['state'] === 'paid') continue;
            $days = (int) floor((strtotime($r['due_date']) - strtotime(date('Y-m-d'))) / 86400);
            if ($days >= 0 && $days <= 3 && !$r['reminded_before']) {
                notify_guardians((int)$p['student_id'], t('Instalment due soon'), t('Instalment :i of :n for :s: :a due on :d.', ['i' => $r['seq'], 'n' => count($g['rows']), 's' => $name, 'a' => money($r['remaining']), 'd' => fdate($r['due_date'])]), $link, ['sms']);
                update('fee_plan_installments', ['reminded_before' => 1], 'id=?', [$r['id']]);
                $done[] = 'instalment reminder ' . $r['id'];
            }
            if ($days < 0 && !$r['reminded_late']) {
                notify_guardians((int)$p['student_id'], t('Instalment overdue'), t('Instalment :i for :s (:a) was due on :d. Please pay as soon as possible to keep your payment plan.', ['i' => $r['seq'], 's' => $name, 'a' => money($r['remaining']), 'd' => fdate($r['due_date'])]), $link, ['sms']);
                update('fee_plan_installments', ['reminded_late' => 1], 'id=?', [$r['id']]);
                $done[] = 'late notice ' . $r['id'];
            }
        }
        if ($g['late_days'] > FEEPLAN_GRACE_DAYS) {
            update('fee_plans', ['status' => 'defaulted'], 'id=?', [$p['id']]);
            notify_many('sms', feeplan_staff((int)$p['school_id']), t('Payment plan not respected'), t(':n · :s is more than :d days late.', ['n' => $p['plan_no'], 's' => $name, 'd' => FEEPLAN_GRACE_DAYS]), url('sms/plans', ['a' => 'view', 'id' => $p['id']]));
            notify_guardians((int)$p['student_id'], t('Payment plan ended'), t('The payment plan :n has ended because an instalment is more than :d days late. Please contact the bursary.', ['n' => $p['plan_no'], 'd' => FEEPLAN_GRACE_DAYS]), $link, ['sms']);
            $done[] = 'plan defaulted ' . $p['id'];
        }
    }
    return $done;
}
