<?php
/** Fee instalment plans and moratoriums: parents request, finance approves, the school issues a signed document. */
require_sms(['finance', 'owner', 'admin', 'parent']);
$a = action();
$sid = sid();
$isParent = role() === 'parent';
// Finance staff decide; in a school without a finance account the administrator does (they get the requests)
$noFinance = !val("SELECT 1 FROM users u JOIN user_roles r ON r.user_id=u.id AND r.role='finance' WHERE u.school_id=? AND u.status='active' LIMIT 1", [$sid]);
$canManage = can('finance.manage') || (role() === 'admin' && $noFinance);
$canView = $canManage || can('finance.view');
if (!$isParent && !$canView && $a !== 'doc') abort(403, t('Payment plans are managed by the finance office.'));

function plan_or_404(int $id): array
{
    $p = tfind('fee_plans', $id);
    if (role() === 'parent') guard_student((int)$p['student_id']);
    return $p;
}

/** Schedule editor: one row per instalment, with a live total. */
function plan_schedule_editor(array $rows, int $total): string
{
    $h = '<table class="table table-sm align-middle plan-editor" data-total="' . $total . '"><thead><tr><th>#</th><th>' . e(t('Due date')) . '</th><th>' . e(t('Amount (XAF)')) . '</th></tr></thead><tbody>';
    for ($i = 0; $i < max(count($rows), 2); $i++) {
        $r = $rows[$i] ?? ['due_date' => '', 'amount' => ''];
        $h .= '<tr><td>' . ($i + 1) . '</td><td><input class="form-control form-control-sm" type="date" name="due[]" value="' . e($r['due_date']) . '"></td><td><input class="form-control form-control-sm" type="number" min="0" step="500" name="amt[]" value="' . e((string)$r['amount']) . '"></td></tr>';
    }
    return $h . '</tbody><tfoot><tr><th></th><th class="text-end">' . e(t('Total of instalments')) . '</th><th><span class="plan-sum"></span> / ' . money($total) . '</th></tr></tfoot></table>'
        . '<script>document.querySelectorAll(".plan-editor").forEach(function(t){var f=function(){var s=0;t.querySelectorAll("[name=\'amt[]\']").forEach(function(i){s+=+i.value||0});var o=t.querySelector(".plan-sum");o.textContent=s.toLocaleString("fr-FR")+" FCFA";o.className="plan-sum "+(s===+t.dataset.total?"text-success":"text-danger")};t.addEventListener("input",f);f()});</script>';
}

function plan_state_badge(string $state): string
{
    $map = ['paid' => ['success', 'Paid'], 'partial' => ['info', 'Part paid'], 'due' => ['secondary', 'To pay'], 'late' => ['danger', 'Late']];
    [$c, $l] = $map[$state] ?? ['secondary', $state];
    return '<span class="badge text-bg-' . $c . '">' . e(t($l)) . '</span>';
}

// ------------------------------------------------------------------ POST
if (is_post()) {
    csrf_check();
    if ($a === 'request') {
        if (!$isParent) abort(403);
        $st = guard_student(int_in('student'));
        if (feeplan_open((int)$st['id'])) { flash('error', t('A payment plan is already open for this child.')); back(); }
        $bal = student_balance((int)$st['id']);
        if ($bal <= 0) { flash('error', t('There is no balance to spread.')); back(); }
        $n = max(2, min(6, int_in('n', 3)));
        $first = (string)post('first');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $first) || $first < date('Y-m-d')) { field_error('first', t('Choose a first payment date from today.')); back(); }
        $reason = trim((string)post('reason'));
        if (mb_strlen($reason) < 5) { flash('error', t('Please explain briefly why you need a payment plan.')); back(); }
        $pid = tx(function () use ($sid, $st, $bal, $reason, $n, $first) {
            $pid = insert('fee_plans', ['school_id' => $sid, 'plan_no' => feeplan_number($sid), 'student_id' => $st['id'], 'guardian_id' => uid(), 'total' => $bal, 'starts_at' => date('Y-m-d H:i:s'), 'reason' => mb_substr($reason, 0, 2000), 'status' => 'requested', 'requested_by' => uid()]);
            feeplan_save_rows($pid, $sid, feeplan_split($bal, $n, $first, post('every') === 'fortnight' ? 'fortnight' : 'month'));
            return $pid;
        });
        audit('feeplan.requested', 'fee_plan', $pid);
        notify_many('sms', feeplan_staff($sid), t('Payment plan request'), $st['first_name'] . ' ' . $st['last_name'] . ' · ' . money($bal) . ' · ' . t(':n instalments', ['n' => $n]), url('sms/plans', ['a' => 'view', 'id' => $pid]));
        flash('success', t('Your request was sent to the bursary. You will be notified of the decision.'));
        redirect(url('sms/parent', ['a' => 'fees', 'id' => $st['id']]));
    }
    if (!$canManage) abort(403);
    if ($a === 'create') {
        $st = tfind('students', int_in('student'));
        if (feeplan_open((int)$st['id'])) { flash('error', t('A payment plan is already open for this student.')); back(); }
        $bal = student_balance((int)$st['id']);
        [$rows, $err] = feeplan_rows_from_post($bal);
        if ($err) { flash('error', $err); back(); }
        $guardian = (int) val('SELECT user_id FROM student_guardians WHERE student_id=? AND verified=1 ORDER BY is_primary DESC LIMIT 1', [$st['id']]) ?: null;
        $pid = tx(function () use ($sid, $st, $bal, $rows, $guardian) {
            $pid = insert('fee_plans', ['school_id' => $sid, 'plan_no' => feeplan_number($sid), 'student_id' => $st['id'], 'guardian_id' => $guardian, 'total' => $bal, 'starts_at' => date('Y-m-d H:i:s'), 'reason' => mb_substr((string)post('reason'), 0, 2000), 'status' => 'active', 'created_by' => uid(), 'decided_by' => uid(), 'decided_at' => date('Y-m-d H:i:s')]);
            feeplan_save_rows($pid, $sid, $rows);
            return $pid;
        });
        audit('feeplan.created', 'fee_plan', $pid);
        notify_guardians((int)$st['id'], t('Payment plan agreed'), t('A payment plan was set up for :s. The first instalment is due on :d.', ['s' => $st['first_name'], 'd' => fdate($rows[0]['due_date'])]), url('sms/parent', ['a' => 'fees', 'id' => $st['id']]), ['sms']);
        flash('success', t('Payment plan created. Print the moratorium for the parent to sign.'));
        redirect(url('sms/plans', ['a' => 'view', 'id' => $pid]));
    }
    $p = plan_or_404(int_in('id'));
    if ($a === 'approve' || $a === 'decline') {
        if ($p['status'] !== 'requested') { flash('error', t('This request has already been decided.')); back(); }
        if ($a === 'approve') {
            [$rows, $err] = feeplan_rows_from_post((int)$p['total']);
            if ($err) { flash('error', $err); back(); }
            tx(function () use ($p, $rows, $sid) {
                feeplan_save_rows((int)$p['id'], $sid, $rows);
                update('fee_plans', ['status' => 'active', 'decided_by' => uid(), 'decided_at' => date('Y-m-d H:i:s'), 'decision_note' => mb_substr((string)post('note'), 0, 500) ?: null], 'id=?', [$p['id']]);
            });
            notify_guardians((int)$p['student_id'], t('Payment plan approved'), t('Your payment plan :n was approved. Download the moratorium from the Fees page; the first instalment is due on :d.', ['n' => $p['plan_no'], 'd' => fdate($rows[0]['due_date'])]), url('sms/parent', ['a' => 'fees', 'id' => $p['student_id']]), ['sms']);
        } else {
            $note = trim((string)post('note'));
            if ($note === '') { flash('error', t('Please give the parent a reason.')); back(); }
            update('fee_plans', ['status' => 'declined', 'decided_by' => uid(), 'decided_at' => date('Y-m-d H:i:s'), 'decision_note' => mb_substr($note, 0, 500)], 'id=?', [$p['id']]);
            notify_guardians((int)$p['student_id'], t('Payment plan not approved'), $note, url('sms/parent', ['a' => 'fees', 'id' => $p['student_id']]), ['sms']);
        }
        audit('feeplan.' . $a . 'd', 'fee_plan', $p['id']);
        flash('success', $a === 'approve' ? t('Plan approved. The parent has been notified.') : t('Request declined. The parent has been notified.'));
        redirect(url('sms/plans', ['a' => 'view', 'id' => $p['id']]));
    }
    if ($a === 'cancel') {
        if (!in_array($p['status'], ['requested', 'active', 'defaulted'], true)) back();
        update('fee_plans', ['status' => 'cancelled', 'decided_by' => uid(), 'decided_at' => date('Y-m-d H:i:s'), 'decision_note' => mb_substr((string)post('note'), 0, 500) ?: null], 'id=?', [$p['id']]);
        audit('feeplan.cancelled', 'fee_plan', $p['id']);
        flash('success', t('Plan cancelled.'));
        redirect(url('sms/plans', ['a' => 'view', 'id' => $p['id']]));
    }
    abort(404);
}

// ------------------------------------------------------------------ Moratorium document
if ($a === 'doc') {
    $p = plan_or_404(int_in('id'));
    if (!$isParent && !$canView) abort(403);
    if (!in_array($p['status'], ['active', 'completed', 'defaulted'], true)) abort(404, t('The moratorium is issued once the plan is approved.'));
    $st = one('SELECT s.*, c.name cname FROM students s LEFT JOIN classes c ON c.id=s.class_id WHERE s.id=?', [$p['student_id']]);
    $g = $p['guardian_id'] ? one('SELECT name, phone FROM users WHERE id=?', [$p['guardian_id']]) : null;
    $g ??= one('SELECT u.name, u.phone FROM student_guardians sg JOIN users u ON u.id=sg.user_id WHERE sg.student_id=? AND sg.verified=1 ORDER BY sg.is_primary DESC LIMIT 1', [$p['student_id']]) ?: ['name' => '', 'phone' => ''];
    $s = school();
    $prog = feeplan_progress($p);
    $who = $g['name'] ?: str_repeat('.', 40);
    require_doc('statement');
    doc_layout_start(t('Moratorium') . ' ' . $p['plan_no']);
    echo doc_page_open() . ($p['status'] === 'defaulted' ? doc_watermark('LAPSED · CADUC') : ($p['status'] === 'completed' ? doc_watermark('PAID · SOLDÉ') : ''));
    echo doc_header($s, 'MORATORIUM · MORATOIRE', 'Payment commitment / Engagement de paiement · N° ' . $p['plan_no']);
    echo doc_info([['Student / Élève', mb_strtoupper($st['last_name']) . ' ' . $st['first_name'], true], ['Matricule', $st['admission_no']], ['Class / Classe', $st['cname'] ?: '—'],
        ['Parent / Tuteur', $g['name'] ?: '—'], ['Phone / Téléphone', $g['phone'] ?: '—'], ['Date', fdate(substr($p['decided_at'] ?: $p['created_at'], 0, 10))]], 3);
    $words = fn(int $n) => ucfirst(amount_words_en($n)) . ' CFA francs / ' . amount_words_fr($n) . ' francs CFA';
    echo '<div class="doc-box"><p class="mb-2">I, the undersigned <b>' . e($who) . '</b>, parent or guardian of <b>' . e($st['first_name'] . ' ' . $st['last_name']) . '</b>, acknowledge an outstanding balance of <b>' . money($p['total']) . '</b> (' . e($words((int)$p['total'])) . ') owed to <b>' . e($s['name']) . '</b> for school fees, and undertake to pay it according to the schedule below.</p>'
        . '<p class="mb-0"><i>Je soussigné(e) <b>' . e($who) . '</b>, parent ou tuteur de <b>' . e($st['first_name'] . ' ' . $st['last_name']) . '</b>, reconnais devoir à <b>' . e($s['name']) . '</b> la somme de <b>' . money($p['total']) . '</b> au titre des frais de scolarité, et m’engage à la régler selon l’échéancier ci-dessous.</i></p></div>';
    echo '<table class="doc-table mt-2"><thead><tr><th style="width:40px">N°</th><th>Due date<small>Échéance</small></th><th class="r">Amount<small>Montant</small></th><th class="r">Paid<small>Payé</small></th><th>Status<small>Statut</small></th></tr></thead><tbody>';
    $label = ['paid' => 'Paid / Payé', 'partial' => 'Part paid / Partiel', 'due' => 'To pay / À payer', 'late' => 'Late / En retard'];
    foreach ($prog['rows'] as $r) echo '<tr><td>' . (int)$r['seq'] . '</td><td>' . e(fdate($r['due_date'])) . '</td><td class="r">' . money($r['amount']) . '</td><td class="r pass">' . ($r['paid'] ? money($r['paid']) : '') . '</td><td>' . e($label[$r['state']]) . '</td></tr>';
    echo '</tbody><tfoot><tr><td></td><td class="l">Total</td><td class="r">' . money($p['total']) . '</td><td class="r">' . money($prog['paid']) . '</td><td>' . e('Balance / Reste: ') . money($prog['remaining']) . '</td></tr></tfoot></table>';
    echo '<div class="doc-box mt-2"><h3>Conditions</h3><ol class="mb-0 small">'
        . '<li>Payments are made at the bursary or by Mobile Money from the parent portal, quoting the matricule. <i>Les paiements se font à l’économat ou par Mobile Money depuis l’espace parent, en indiquant le matricule.</i></li>'
        . '<li>If an instalment is more than ' . FEEPLAN_GRACE_DAYS . ' days late, this moratorium lapses and the whole remaining balance becomes payable at once. <i>Tout retard de plus de ' . FEEPLAN_GRACE_DAYS . ' jours sur une échéance rend ce moratoire caduc et le solde restant immédiatement exigible.</i></li>'
        . '<li>While the schedule is respected, the school takes no measure against the student for the balance covered by this moratorium. <i>Tant que l’échéancier est respecté, l’établissement ne prend aucune mesure contre l’élève pour le solde couvert par ce moratoire.</i></li>'
        . '<li>Paying earlier is always possible; the moratorium ends when the balance is paid. <i>Un paiement anticipé est toujours possible ; le moratoire prend fin au règlement du solde.</i></li>'
        . '</ol></div>';
    echo doc_signatures(['Parent / guardian · Parent / tuteur — “Read and approved / Lu et approuvé”', 'Bursar / Économe', 'Principal / Chef d’établissement']);
    echo doc_footer($p['plan_no'], 'moratorium', (int)$p['id']) . doc_page_close();
    doc_layout_end();
    exit;
}

// ------------------------------------------------------------------ Plan detail
if ($a === 'view') {
    $p = plan_or_404(int_in('id'));
    if ($isParent) redirect(url('sms/parent', ['a' => 'fees', 'id' => $p['student_id']]));
    $st = one('SELECT s.*, c.name cname FROM students s LEFT JOIN classes c ON c.id=s.class_id WHERE s.id=?', [$p['student_id']]);
    $prog = feeplan_progress($p);
    $req = $p['requested_by'] ? (string) val('SELECT name FROM users WHERE id=?', [$p['requested_by']]) : '';
    sms_layout_start(t('Payment plan') . ' ' . $p['plan_no'], $st['first_name'] . ' ' . $st['last_name'] . ' · ' . ($st['cname'] ?? ''));
    echo '<div class="mb-2"><a class="small" href="' . e(url('sms/plans')) . '"><i class="bi bi-arrow-left"></i> ' . e(t('All payment plans')) . '</a></div><div class="row g-3"><div class="col-lg-8">';
    echo '<div class="row g-3 mb-3">' . stat_tile(t('Amount spread'), money($p['total']), 'cash-stack') . stat_tile(t('Paid since the plan started'), money($prog['paid']), 'check2-circle', 'success') . stat_tile(t('Still to pay'), money($prog['remaining']), 'hourglass-split', $prog['late'] ? 'danger' : 'warning') . '</div>';
    if ($p['status'] === 'requested' && $canManage) {
        echo '<div class="card shadow-sm mb-3 border-primary"><div class="card-body"><h2 class="h6">' . e(t('Request from :n', ['n' => $req])) . ' · ' . e(fdate($p['created_at'], true)) . '</h2><div class="small mb-3" style="white-space:pre-wrap">' . e($p['reason']) . '</div>';
        echo '<form method="post" action="' . e(url('sms/plans', ['a' => 'approve'])) . '">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$p['id'] . '"><div class="small text-muted mb-1">' . e(t('Schedule proposed by the parent. Adjust dates and amounts if needed, then approve.')) . '</div>' . plan_schedule_editor($prog['rows'], (int)$p['total'])
            . '<input class="form-control form-control-sm mb-2" name="note" maxlength="500" placeholder="' . e(t('Message to the parent (optional)')) . '"><button class="btn btn-success"><i class="bi bi-check2"></i> ' . e(t('Approve and issue the moratorium')) . '</button></form>';
        echo '<form method="post" action="' . e(url('sms/plans', ['a' => 'decline'])) . '" class="d-flex gap-2 mt-3">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$p['id'] . '"><input class="form-control form-control-sm" name="note" maxlength="500" required placeholder="' . e(t('Reason for declining (sent to the parent)')) . '"><button class="btn btn-sm btn-outline-danger text-nowrap">' . e(t('Decline')) . '</button></form></div></div>';
    }
    echo '<div class="card shadow-sm"><div class="card-body"><div class="d-flex justify-content-between align-items-center mb-2"><h2 class="h6 mb-0">' . e(t('Schedule')) . '</h2>' . badge($p['status']) . '</div>'
        . '<div class="progress mb-3" style="height:8px"><div class="progress-bar bg-success" style="width:' . $prog['pct'] . '%"></div></div><table class="table table-sm align-middle"><thead><tr><th>#</th><th>' . e(t('Due date')) . '</th><th class="text-end">' . e(t('Amount')) . '</th><th class="text-end">' . e(t('Paid')) . '</th><th></th></tr></thead><tbody>';
    foreach ($prog['rows'] as $r) echo '<tr><td>' . (int)$r['seq'] . '</td><td>' . e(fdate($r['due_date'])) . '</td><td class="text-end">' . money($r['amount']) . '</td><td class="text-end">' . money($r['paid']) . '</td><td>' . plan_state_badge($r['state']) . '</td></tr>';
    echo '</tbody></table><div class="small text-muted">' . e(t('Every verified payment for this student since the plan started counts towards the instalments, in order.')) . '</div></div></div></div><div class="col-lg-4">';
    if (in_array($p['status'], ['active', 'completed', 'defaulted'], true)) echo '<a class="btn btn-primary w-100 mb-2" target="_blank" href="' . e(url('sms/plans', ['a' => 'doc', 'id' => $p['id']])) . '"><i class="bi bi-printer"></i> ' . e(t('Print the moratorium')) . '</a>';
    echo '<a class="btn btn-light w-100 mb-2" target="_blank" href="' . e(url('sms/finance', ['a' => 'statement', 'student' => $st['id']])) . '"><i class="bi bi-journal-text"></i> ' . e(t('Statement of account')) . '</a>';
    echo '<div class="card shadow-sm mt-2"><div class="card-body small"><div><b>' . e(t('Plan no.')) . '</b> ' . e($p['plan_no']) . '</div><div><b>' . e(t('Started')) . '</b> ' . e(fdate($p['starts_at'], true)) . '</div>'
        . ($p['decided_at'] ? '<div><b>' . e(t('Decided')) . '</b> ' . e(fdate($p['decided_at'], true)) . ' · ' . e((string) val('SELECT name FROM users WHERE id=?', [$p['decided_by']])) . '</div>' : '')
        . ($p['decision_note'] ? '<div class="mt-1"><b>' . e(t('Note')) . '</b> ' . e($p['decision_note']) . '</div>' : '')
        . ($p['reason'] && $p['status'] !== 'requested' ? '<div class="mt-1"><b>' . e(t('Reason')) . '</b> ' . e($p['reason']) . '</div>' : '') . '</div></div>';
    if ($canManage && in_array($p['status'], ['active', 'defaulted'], true)) echo '<form method="post" action="' . e(url('sms/plans', ['a' => 'cancel'])) . '" class="mt-3">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$p['id'] . '"><input class="form-control form-control-sm mb-2" name="note" maxlength="500" placeholder="' . e(t('Why cancel?')) . '"><button class="btn btn-sm btn-outline-danger w-100" onclick="return confirm(\'' . e(t('Cancel this payment plan?')) . '\')">' . e(t('Cancel the plan')) . '</button></form>';
    echo '</div></div>';
    sms_layout_end();
    exit;
}

if ($isParent) redirect(url('sms/parent', ['a' => 'fees']));

// ------------------------------------------------------------------ New plan (finance)
if ($a === 'new') {
    if (!$canManage) abort(403);
    $stId = int_in('student');
    sms_layout_start(t('New payment plan'), t('Spread a student’s outstanding balance over several dated instalments.'));
    $cands = all("SELECT s.id, s.first_name, s.last_name, s.admission_no, c.name cname, SUM(i.total-i.paid) bal FROM students s JOIN invoices i ON i.student_id=s.id AND i.status IN ('unpaid','partial') LEFT JOIN classes c ON c.id=s.class_id WHERE s.school_id=? AND s.status='active' AND NOT EXISTS (SELECT 1 FROM fee_plans p WHERE p.student_id=s.id AND p.status IN ('requested','active')) GROUP BY s.id HAVING bal>0 ORDER BY s.last_name, s.first_name", [$sid]);
    $opts = [];
    foreach ($cands as $c) $opts[$c['id']] = $c['last_name'] . ' ' . $c['first_name'] . ' · ' . $c['cname'] . ' · ' . money($c['bal']);
    echo '<form class="card shadow-sm mb-3" action="index.php"><div class="card-body row g-2 align-items-end"><input type="hidden" name="r" value="sms/plans"><input type="hidden" name="a" value="new">'
        . '<div class="col-md-6"><label class="form-label small">' . e(t('Student with a balance')) . '</label><select class="form-select" name="student" required>' . sel($opts, $stId, true, t('Choose…')) . '</select></div>'
        . '<div class="col-6 col-md-2"><label class="form-label small">' . e(t('Instalments')) . '</label><input class="form-control" type="number" name="n" min="2" max="12" value="' . max(2, min(12, int_in('n', 3))) . '"></div>'
        . '<div class="col-6 col-md-2"><label class="form-label small">' . e(t('First payment')) . '</label><input class="form-control" type="date" name="first" value="' . e(get('first') ?: date('Y-m-d', strtotime('+7 days'))) . '"></div>'
        . '<div class="col-md-2"><label class="form-label small">' . e(t('Every')) . '</label><select class="form-select" name="every"><option value="month">' . e(t('month')) . '</option><option value="fortnight"' . (get('every') === 'fortnight' ? ' selected' : '') . '>' . e(t('2 weeks')) . '</option></select></div>'
        . '<div class="col-12"><button class="btn btn-outline-primary">' . e(t('Prepare the schedule')) . '</button></div></div></form>';
    if (!$cands) echo empty_state(t('No student has an outstanding balance without a plan.'), 'emoji-smile');
    if ($stId && isset($opts[$stId])) {
        $bal = student_balance($stId);
        $first = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)get('first')) ? get('first') : date('Y-m-d', strtotime('+7 days'));
        $rows = feeplan_split($bal, max(2, min(12, int_in('n', 3))), $first, get('every') === 'fortnight' ? 'fortnight' : 'month');
        echo '<form method="post" action="' . e(url('sms/plans', ['a' => 'create'])) . '" class="card shadow-sm"><div class="card-body">' . csrf_field() . '<input type="hidden" name="student" value="' . $stId . '"><h2 class="h6">' . e(t('Schedule')) . '</h2><div class="small text-muted mb-2">' . e(t('Change any date or amount. The instalments must add up to the balance.')) . '</div>'
            . plan_schedule_editor($rows, $bal) . '<input class="form-control mb-2" name="reason" maxlength="500" placeholder="' . e(t('Reason / agreement with the parent (internal)')) . '"><button class="btn btn-primary"><i class="bi bi-check2"></i> ' . e(t('Create the plan')) . '</button></div></form>';
    }
    sms_layout_end();
    exit;
}

// ------------------------------------------------------------------ List
$filter = in_array(get('f'), ['requested', 'active', 'late', 'completed', 'defaulted', 'all'], true) ? get('f') : 'open';
$plans = all('SELECT p.*, s.first_name, s.last_name, s.admission_no, c.name cname FROM fee_plans p JOIN students s ON s.id=p.student_id LEFT JOIN classes c ON c.id=s.class_id WHERE p.school_id=? ORDER BY FIELD(p.status, "requested", "active", "defaulted", "completed", "declined", "cancelled"), p.id DESC LIMIT 500', [$sid]);
foreach ($plans as &$p) $p['g'] = in_array($p['status'], ['active', 'defaulted', 'completed'], true) ? feeplan_progress($p) : null;
unset($p);
$count = fn(callable $f) => count(array_filter($plans, $f));
$isLate = fn($p) => $p['status'] === 'active' && $p['g']['late'] > 0;
sms_layout_start(t('Payment plans'), t('Instalments and moratoriums for families who cannot pay everything at once'));
echo '<div class="row g-3 mb-3">' . stat_tile(t('Requests waiting'), $count(fn($p) => $p['status'] === 'requested'), 'inbox', 'primary') . stat_tile(t('Active plans'), $count(fn($p) => $p['status'] === 'active'), 'calendar2-range', 'info')
    . stat_tile(t('Behind schedule'), $count($isLate), 'exclamation-triangle', 'danger') . stat_tile(t('Completed'), $count(fn($p) => $p['status'] === 'completed'), 'check2-circle', 'success') . '</div>';
$tabs = ['open' => t('Open'), 'requested' => t('Requests'), 'late' => t('Behind schedule'), 'completed' => t('Completed'), 'defaulted' => t('Lapsed'), 'all' => t('All')];
echo '<div class="d-flex flex-wrap gap-2 align-items-center mb-3"><div class="btn-group btn-group-sm flex-wrap">';
foreach ($tabs as $k => $l) echo '<a class="btn ' . ($filter === $k ? 'btn-primary' : 'btn-light') . '" href="' . e(url('sms/plans', ['f' => $k])) . '">' . e($l) . '</a>';
echo '</div>' . ($canManage ? '<a class="btn btn-sm btn-primary ms-auto" href="' . e(url('sms/plans', ['a' => 'new'])) . '"><i class="bi bi-plus-lg"></i> ' . e(t('New payment plan')) . '</a>' : '') . '</div>';
$shown = array_filter($plans, fn($p) => match ($filter) { 'open' => in_array($p['status'], ['requested', 'active'], true), 'late' => $isLate($p), 'all' => true, default => $p['status'] === $filter });
echo '<div class="card shadow-sm"><div class="table-responsive"><table class="table align-middle mb-0"><thead><tr><th>' . e(t('Plan')) . '</th><th>' . e(t('Student')) . '</th><th class="text-end">' . e(t('Amount')) . '</th><th>' . e(t('Progress')) . '</th><th>' . e(t('Next instalment')) . '</th><th>' . e(t('Status')) . '</th></tr></thead><tbody>';
foreach ($shown as $p) {
    $g = $p['g'];
    echo '<tr><td><a href="' . e(url('sms/plans', ['a' => 'view', 'id' => $p['id']])) . '">' . e($p['plan_no']) . '</a></td><td>' . e($p['last_name'] . ' ' . $p['first_name']) . '<div class="small text-muted">' . e($p['cname']) . ' · ' . e($p['admission_no']) . '</div></td><td class="text-end">' . money($p['total']) . '</td>'
        . '<td style="min-width:140px">' . ($g ? '<div class="progress" style="height:6px"><div class="progress-bar bg-success" style="width:' . $g['pct'] . '%"></div></div><div class="small text-muted">' . $g['pct'] . '%</div>' : '—') . '</td>'
        . '<td class="small">' . ($g && $g['next'] ? e(fdate($g['next']['due_date'])) . ' · ' . money($g['next']['remaining']) . ($g['late'] ? ' <span class="badge text-bg-danger">' . e(t('Late')) . '</span>' : '') : '—') . '</td><td>' . badge($p['status']) . '</td></tr>';
}
if (!$shown) echo '<tr><td colspan="6">' . empty_state(t('No payment plans here.'), 'calendar2-range') . '</td></tr>';
echo '</tbody></table></div></div>';
sms_layout_end();
