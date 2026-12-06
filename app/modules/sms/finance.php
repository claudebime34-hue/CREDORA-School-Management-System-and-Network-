<?php
/** Finance: fees, invoices, payments, receipts, refunds, expenses, reconciliation, budgets (SMS-FR-070..081). */
require_sms();
$a = action();
$sid = sid();
$canManage = can('finance.manage');
$canView = can('finance.view') || $canManage;

$feeTypeCfg = ['table' => 'fee_types', 'title' => 'Fee types', 'singular' => 'Fee type', 'route' => 'sms/finance', 'params' => ['a' => 'fees', 'tab' => 'types'], 'order' => 'name', 'perm_view' => 'finance.view', 'perm_manage' => 'finance.manage',
    'fields' => ['name' => ['label' => 'Name', 'required' => true], 'category' => ['label' => 'Category', 'type' => 'select', 'required' => true, 'options' => ['tuition' => t('Tuition'), 'registration' => t('Registration'), 'exams' => t('Exams'), 'transport' => t('Transport'), 'boarding' => t('Boarding'), 'meals' => t('Meals'), 'uniforms' => t('Uniforms'), 'pta' => t('PTA'), 'other' => t('Other')]]],
    'list' => ['name', 'category']];
$feeStructCfg = ['table' => 'fee_structures', 'title' => 'Fee structure', 'singular' => 'Fee line', 'route' => 'sms/finance', 'params' => ['a' => 'fees', 'tab' => 'structures'], 'order' => 'term_id DESC, class_id', 'perm_view' => 'finance.view', 'perm_manage' => 'finance.manage',
    'fields' => ['fee_type_id' => ['label' => 'Fee type', 'type' => 'select', 'required' => true, 'options' => fn() => pairs('SELECT id, name FROM fee_types WHERE school_id=? ORDER BY name', [sid()])],
        'class_id' => ['label' => 'Class (empty = all classes)', 'type' => 'select', 'options' => fn() => classes_list()], 'term_id' => ['label' => 'Term (empty = every term)', 'type' => 'select', 'options' => fn() => terms_list()],
        'amount' => ['label' => 'Amount (XAF)', 'type' => 'number', 'required' => true, 'min' => 0, 'money' => true], 'due_date' => ['label' => 'Due date', 'type' => 'date'],
        'installments' => ['label' => 'Installments allowed', 'type' => 'number', 'default' => 1, 'min' => 1, 'max' => 12], 'optional' => ['label' => 'Optional (e.g. transport)', 'type' => 'checkbox']],
    'list' => ['fee_type_id', 'class_id', 'term_id', 'amount', 'due_date', 'installments', 'optional']];
$supCfg = ['table' => 'suppliers', 'title' => 'Suppliers', 'singular' => 'Supplier', 'route' => 'sms/finance', 'params' => ['a' => 'suppliers'], 'order' => 'name', 'search' => ['name'], 'perm_view' => 'finance.view', 'perm_manage' => 'finance.manage',
    'fields' => ['name' => ['label' => 'Name', 'required' => true], 'phone' => ['label' => 'Phone'], 'email' => ['label' => 'Email', 'type' => 'email'], 'address' => ['label' => 'Address']], 'list' => ['name', 'phone', 'email', 'address']];
$expCfg = ['table' => 'expenses', 'title' => 'Expenses', 'singular' => 'Expense', 'route' => 'sms/finance', 'params' => ['a' => 'expenses'], 'order' => 'expense_date DESC', 'search' => ['description', 'category'], 'perm_view' => 'finance.view', 'perm_manage' => 'finance.manage',
    'fields' => ['expense_date' => ['label' => 'Date', 'type' => 'date', 'required' => true], 'category' => ['label' => 'Budget category', 'required' => true, 'help' => 'e.g. Salaries, Utilities, Supplies, Maintenance'], 'description' => ['label' => 'Description', 'required' => true],
        'supplier_id' => ['label' => 'Supplier', 'type' => 'select', 'options' => fn() => pairs('SELECT id, name FROM suppliers WHERE school_id=? ORDER BY name', [sid()])], 'amount' => ['label' => 'Amount (XAF)', 'type' => 'number', 'required' => true, 'min' => 1, 'money' => true],
        'method' => ['label' => 'Method', 'type' => 'select', 'options' => ['cash' => t('Cash'), 'bank' => t('Bank'), 'mtn_momo' => 'MTN MoMo', 'orange_money' => 'Orange Money', 'cheque' => t('Cheque')]], 'reference' => ['label' => 'Reference']],
    'list' => ['expense_date', 'category', 'description', 'supplier_id', 'amount', 'method'],
    'before_save' => function (&$d, $id) { if (!$id) $d['recorded_by'] = uid(); }];
$budCfg = ['table' => 'budgets', 'title' => 'Budgets', 'singular' => 'Budget line', 'route' => 'sms/finance', 'params' => ['a' => 'budgets'], 'order' => 'category', 'perm_view' => 'budgets.manage', 'perm_manage' => 'budgets.manage',
    'fields' => ['academic_year_id' => ['label' => 'Academic year', 'type' => 'select', 'required' => true, 'options' => fn() => pairs('SELECT id, name FROM academic_years WHERE school_id=? ORDER BY start_date DESC', [sid()])], 'category' => ['label' => 'Category', 'required' => true], 'amount' => ['label' => 'Amount (XAF)', 'type' => 'number', 'required' => true, 'min' => 0, 'money' => true]],
    'list' => ['academic_year_id', 'category', 'amount'], 'display' => ['category' => fn($v, $r) => e($v) . ' ' . badge($r['status'])],
    'before_save' => function (&$d, $id) { $d['status'] = 'draft'; $d['approved_by'] = null; }];

$crudFor = ['fees' => get('tab', 'structures') === 'types' ? $feeTypeCfg : $feeStructCfg, 'suppliers' => $supCfg, 'expenses' => $expCfg, 'budgets' => $budCfg];
if (isset($crudFor[$a])) crud_post($crudFor[$a]);

// ------------------------------------------------------------------ POST workflows
if (is_post()) {
    csrf_check();
    if ($a === 'generate_invoices') {
        require_perm('finance.manage');
        $term = tfind('terms', int_in('term'));
        $classIds = int_in('class') ? [(int)tfind('classes', int_in('class'))['id']] : array_map('intval', array_keys(classes_list()));
        $made = 0;
        foreach ($classIds as $cid) {
            $lines = all('SELECT fs.*, ft.name ftname FROM fee_structures fs JOIN fee_types ft ON ft.id=fs.fee_type_id WHERE fs.school_id=? AND (fs.class_id=? OR fs.class_id IS NULL) AND (fs.term_id=? OR fs.term_id IS NULL) AND fs.optional=0', [$sid, $cid, $term['id']]);
            if (!$lines) continue;
            $due = min(array_map(fn($l) => $l['due_date'] ?: $term['end_date'], $lines));
            foreach (all("SELECT id FROM students WHERE school_id=? AND class_id=? AND status='active'", [$sid, $cid]) as $st) {
                if (val("SELECT 1 FROM invoices WHERE student_id=? AND term_id=? AND status<>'void'", [$st['id'], $term['id']])) continue;
                tx(function () use ($sid, $st, $term, $lines, $due, &$made) {
                    $no = next_number('invoice', $sid);
                    $iid = insert('invoices', ['school_id' => $sid, 'invoice_no' => $no, 'student_id' => $st['id'], 'term_id' => $term['id'], 'issue_date' => date('Y-m-d'), 'due_date' => $due, 'created_by' => uid()]);
                    foreach ($lines as $l) insert('invoice_items', ['school_id' => $sid, 'invoice_id' => $iid, 'fee_type_id' => $l['fee_type_id'], 'kind' => 'charge', 'description' => $l['ftname'], 'amount' => (int)$l['amount'], 'created_by' => uid()]);
                    invoice_recalc($iid);
                    $made++;
                });
            }
        }
        audit('finance.invoices_generated', 'term', $term['id'], 'success', ['count' => $made]);
        flash('success', t(':n invoices generated. Students who already had an invoice for this term were skipped.', ['n' => $made]));
        redirect(url('sms/finance', ['a' => 'invoices', 'term' => $term['id']]));
    }
    if ($a === 'invoice_new') {
        require_perm('finance.manage');
        $st = tfind('students', int_in('student'));
        $iid = tx(function () use ($sid, $st) {
            $iid = insert('invoices', ['school_id' => $sid, 'invoice_no' => next_number('invoice', $sid), 'student_id' => $st['id'], 'term_id' => int_in('term') ?: null, 'issue_date' => date('Y-m-d'), 'due_date' => post('due_date') ?: null, 'created_by' => uid()]);
            $ft = int_in('fee_type') ? tfind('fee_types', int_in('fee_type')) : null;
            insert('invoice_items', ['school_id' => $sid, 'invoice_id' => $iid, 'fee_type_id' => $ft['id'] ?? null, 'kind' => 'charge', 'description' => post('description') ?: ($ft['name'] ?? t('Charge')), 'amount' => max(0, (int)post('amount')), 'created_by' => uid()]);
            invoice_recalc($iid);
            return $iid;
        });
        audit('finance.invoice_created', 'invoice', $iid);
        redirect(url('sms/finance', ['a' => 'invoice', 'id' => $iid]));
    }
    if ($a === 'adjust') {
        require_perm('finance.manage');
        $inv = tfind('invoices', int_in('id'));
        if ($inv['status'] === 'void') abort(400);
        $kind = post('kind');
        if (!in_array($kind, ['charge', 'discount', 'scholarship', 'waiver', 'penalty', 'adjustment'], true)) abort(400);
        $amount = abs((int)post('amount'));
        $reason = trim((string)post('reason'));
        if (!$amount || $reason === '') { flash('error', t('Amount and reason are required.')); back(); }
        if (in_array($kind, ['discount', 'scholarship', 'waiver'], true) || ($kind === 'adjustment' && post('direction') === 'credit')) $amount = -$amount;
        $iid = insert('invoice_items', ['school_id' => $sid, 'invoice_id' => $inv['id'], 'kind' => $kind, 'description' => post('description') ?: t(ucfirst($kind)), 'amount' => $amount, 'reason' => mb_substr($reason, 0, 255), 'created_by' => uid()]);
        invoice_recalc((int)$inv['id']);
        audit('finance.invoice_adjusted', 'invoice', $inv['id'], 'success', ['item' => $iid, 'kind' => $kind, 'amount' => $amount, 'reason' => $reason]);
        flash('success', t('Adjustment recorded.'));
        back();
    }
    if ($a === 'void') {
        require_perm('finance.manage');
        $inv = tfind('invoices', int_in('id'));
        if ((int)$inv['paid'] !== 0) { flash('error', t('Invoices with payments cannot be voided. Use a refund or adjustment.')); back(); }
        if (trim((string)post('reason')) === '') { flash('error', t('A reason is required.')); back(); }
        update('invoices', ['status' => 'void'], 'id=?', [$inv['id']]);
        audit('finance.invoice_voided', 'invoice', $inv['id'], 'success', ['reason' => post('reason')]);
        flash('success', t('Invoice voided (kept for history).'));
        back();
    }
    if ($a === 'pay') {
        require_perm('finance.manage');
        $st = tfind('students', int_in('student'));
        $inv = int_in('invoice') ? tfind('invoices', int_in('invoice')) : null;
        if ($inv && (int)$inv['student_id'] !== (int)$st['id']) abort(400);
        $amount = (int)post('amount');
        $method = post('method');
        if ($amount <= 0 || !in_array($method, ['cash', 'bank', 'mtn_momo', 'orange_money', 'cheque'], true)) { flash('error', t('Enter a valid amount and method.')); back(); }
        if ($inv && $amount > ((int)$inv['total'] - (int)$inv['paid']) && !post('allow_over')) { flash('error', t('Amount exceeds the invoice balance of :b.', ['b' => money((int)$inv['total'] - (int)$inv['paid'])])); back(); }
        // Idempotency: a double-submitted form returns the receipt of the first submission (NFR-013)
        if ($dup = val('SELECT id FROM payments WHERE idempotency_key=?', ['MAN-' . (string)post('_idem')])) redirect(url('sms/finance', ['a' => 'receipt', 'id' => $dup]));
        $ref = trim((string)post('reference'));
        if ($ref !== '' && val("SELECT 1 FROM payments WHERE school_id=? AND reference=? AND method=? AND status<>'reversed'", [$sid, $ref, $method])) { flash('error', t('A payment with this reference already exists.')); back(); }
        $pid = record_payment(['school_id' => $sid, 'student_id' => $st['id'], 'invoice_id' => $inv['id'] ?? null, 'amount' => $amount, 'method' => $method, 'reference' => $ref ?: null, 'payer_name' => post('payer_name'), 'payer_phone' => post('payer_phone'), 'account' => post('account'),
            'paid_at' => (post('paid_at') ? date('Y-m-d H:i:s', strtotime((string)post('paid_at'))) : date('Y-m-d H:i:s')), 'status' => 'verified', 'recorded_by' => uid(), 'verified_by' => uid(), 'idempotency_key' => 'MAN-' . (string)post('_idem')]);
        notify_guardians((int)$st['id'], t('Payment received'), t('Receipt :r for :a.', ['r' => val('SELECT receipt_no FROM payments WHERE id=?', [$pid]), 'a' => money($amount)]), url('sms/finance', ['a' => 'receipt', 'id' => $pid]), ['email', 'sms']);
        flash('success', t('Payment recorded. Receipt issued.'));
        redirect(url('sms/finance', ['a' => 'receipt', 'id' => $pid]));
    }
    if ($a === 'verify_pending') {
        require_perm('finance.manage');
        $p = tfind('payments', int_in('id'));
        if ($p['status'] !== 'pending') back();
        if (post('decision') === 'verify') {
            tx(function () use ($p) {
                update('payments', ['status' => 'verified', 'receipt_no' => next_number('receipt', sid()), 'verified_by' => uid(), 'paid_at' => date('Y-m-d H:i:s')], 'id=?', [$p['id']]);
                if ($p['invoice_id']) invoice_recalc((int)$p['invoice_id']);
            });
            audit('finance.payment_manually_verified', 'payment', $p['id'], 'success', ['reason' => post('note')]);
        } else {
            update('payments', ['status' => 'failed'], 'id=?', [$p['id']]);
            audit('finance.payment_marked_failed', 'payment', $p['id']);
        }
        flash('success', t('Updated.'));
        back();
    }
    if ($a === 'refund_request') {
        require_perm('finance.manage');
        $p = tfind('payments', int_in('payment'));
        $kind = in_array(post('kind'), ['refund', 'reversal', 'write_off'], true) ? post('kind') : 'refund';
        $amount = abs((int)post('amount'));
        if ($p['status'] !== 'verified' || $amount <= 0 || $amount > (int)$p['amount'] || trim((string)post('reason')) === '') { flash('error', t('Check the amount and give a reason.')); back(); }
        $already = (int) val("SELECT COALESCE(SUM(amount),0) FROM refunds WHERE payment_id=? AND status IN ('requested','approved')", [$p['id']]);
        if ($already + $amount > (int)$p['amount']) { flash('error', t('Refunds would exceed the original payment.')); back(); }
        $rid = insert('refunds', ['school_id' => $sid, 'payment_id' => $p['id'], 'amount' => $amount, 'kind' => $kind, 'reason' => mb_substr((string)post('reason'), 0, 255), 'requested_by' => uid()]);
        audit('finance.refund_requested', 'refund', $rid, 'success', ['payment' => $p['id'], 'amount' => $amount, 'kind' => $kind]);
        $owners = array_column(all("SELECT u.id FROM users u JOIN user_roles r ON r.user_id=u.id AND r.role='owner' WHERE u.school_id=?", [$sid]), 'id');
        notify_many('sms', $owners, t('Refund approval needed'), money($amount) . ' — ' . post('reason'), url('sms/finance', ['a' => 'refunds']));
        flash('success', t('Request sent for approval.'));
        redirect(url('sms/finance', ['a' => 'refunds']));
    }
    if ($a === 'refund_decide') {
        require_perm('finance.approve');
        $r = tfind('refunds', int_in('id'));
        if ($r['status'] !== 'requested') back();
        if ((int)$r['requested_by'] === uid()) { flash('error', t('You cannot approve your own request.')); back(); }
        if (post('decision') === 'approve') {
            tx(function () use ($r, $sid) {
                $p = one('SELECT * FROM payments WHERE id=? FOR UPDATE', [$r['payment_id']]);
                update('refunds', ['status' => 'approved', 'approved_by' => uid()], 'id=?', [$r['id']]);
                if ($r['kind'] === 'write_off') {
                    if ($p['invoice_id']) {
                        insert('invoice_items', ['school_id' => $sid, 'invoice_id' => $p['invoice_id'], 'kind' => 'waiver', 'description' => t('Write-off'), 'amount' => -(int)$r['amount'], 'reason' => $r['reason'], 'created_by' => uid()]);
                        invoice_recalc((int)$p['invoice_id']);
                    }
                } else {
                    // Append-only reversal entry; the original transaction is preserved (SMS-FR-077, BR-05)
                    insert('payments', ['school_id' => $sid, 'student_id' => $p['student_id'], 'invoice_id' => $p['invoice_id'], 'amount' => -(int)$r['amount'], 'method' => $p['method'], 'reference' => 'REV-' . $p['receipt_no'], 'paid_at' => date('Y-m-d H:i:s'), 'status' => 'reversed', 'reverses_id' => $p['id'], 'recorded_by' => uid(), 'verified_by' => uid()]);
                    if ($p['invoice_id']) invoice_recalc((int)$p['invoice_id']);
                }
            });
            audit('finance.refund_approved', 'refund', $r['id'], 'success', ['amount' => $r['amount'], 'kind' => $r['kind']]);
        } else {
            update('refunds', ['status' => 'rejected', 'approved_by' => uid()], 'id=?', [$r['id']]);
            audit('finance.refund_rejected', 'refund', $r['id']);
        }
        flash('success', t('Decision recorded.'));
        back();
    }
    if ($a === 'reconcile_mark') {
        require_perm('finance.manage');
        $ids = array_map('intval', (array)($_POST['ids'] ?? []));
        if ($ids) q('UPDATE payments SET reconciled=1 WHERE school_id=? AND id IN (' . in_list($ids) . ')', array_merge([$sid], $ids));
        audit('finance.reconciled', 'payments', implode(',', array_slice($ids, 0, 50)), 'success', ['count' => count($ids)]);
        flash('success', t(':n payment(s) marked as reconciled.', ['n' => count($ids)]));
        back();
    }
    if ($a === 'budget_approve') {
        require_perm('budgets.approve');
        $b = tfind('budgets', int_in('id'));
        update('budgets', ['status' => 'approved', 'approved_by' => uid()], 'id=?', [$b['id']]);
        audit('finance.budget_approved', 'budget', $b['id']);
        back();
    }
    if ($a === 'reminders') {
        require_perm('finance.manage');
        $rows = all("SELECT i.student_id, SUM(i.total-i.paid) bal FROM invoices i WHERE i.school_id=? AND i.status IN ('unpaid','partial') AND i.due_date < CURDATE() GROUP BY i.student_id HAVING bal>0", [$sid]);
        // Families keeping to an approved payment plan get their own instalment reminders instead
        $rows = array_values(array_filter($rows, fn($r) => !feeplan_on_track((int)$r['student_id'])));
        foreach ($rows as $r) {
            $n = (string) val('SELECT CONCAT(first_name, " ", last_name) FROM students WHERE id=?', [$r['student_id']]);
            notify_guardians((int)$r['student_id'], t('School fees reminder'), t('Outstanding balance for :n: :b. Thank you for settling it.', ['n' => $n, 'b' => money($r['bal'])]), url('sms/parent', ['a' => 'fees', 'id' => $r['student_id']]), ['email', 'sms']);
        }
        audit('finance.reminders_sent', 'students', null, 'success', ['count' => count($rows)]);
        flash('success', t('Reminders sent for :n student(s).', ['n' => count($rows)]));
        redirect(url('sms/dashboard'));
    }
}

// ------------------------------------------------------------------ Documents viewable by parents
if ($a === 'receipt') {
    $p = tfind('payments', int_in('id'));
    if (!$canView) guard_student((int)$p['student_id']);
    if ($p['status'] !== 'verified') abort(404, t('No receipt for this payment.'));
    $st = one('SELECT s.*, c.name cname FROM students s LEFT JOIN classes c ON c.id=s.class_id WHERE s.id=?', [$p['student_id']]);
    $inv = $p['invoice_id'] ? one('SELECT i.*, y.name yname FROM invoices i LEFT JOIN terms t ON t.id=i.term_id LEFT JOIN academic_years y ON y.id=t.academic_year_id WHERE i.id=?', [$p['invoice_id']]) : null;
    $items = $inv ? all('SELECT description, kind, amount FROM invoice_items WHERE invoice_id=? ORDER BY id', [$inv['id']]) : [];
    $s = school();
    $guardian = (string) val('SELECT u.name FROM student_guardians g JOIN users u ON u.id=g.user_id WHERE g.student_id=? AND g.verified=1 ORDER BY g.is_primary DESC LIMIT 1', [$st['id']]);
    $year = $inv['yname'] ?? (string) val('SELECT y.name FROM academic_years y JOIN terms t ON t.academic_year_id=y.id WHERE t.school_id=? AND t.is_current=1 LIMIT 1', [$s['id']]);
    // Balances as they stood when this payment was made
    $paidBefore = $inv ? (int) val("SELECT COALESCE(SUM(amount),0) FROM payments WHERE invoice_id=? AND status IN ('verified','reversed') AND id<?", [$inv['id'], $p['id']]) : 0;
    $due = $inv ? (int)$inv['total'] : (int)$p['amount'];
    $prev = $due - $paidBefore;
    $remaining = max(0, $prev - (int)$p['amount']);
    $kinds = ['tuition' => 'Tuition fee / Frais de scolarité', 'fee' => 'School fees / Frais scolaires'];
    $category = $items ? ($kinds[$items[0]['kind']] ?? $items[0]['description']) : 'School fees / Frais scolaires';
    $L = fn(string $en, string $fr) => '<b>' . e($en) . '</b><i>' . e($fr) . '</i>';
    $row = fn(string $label, string $value) => '<div class="rc-row"><span>' . $label . '</span><strong>' . $value . '</strong></div>';
    $amt = (int)$p['amount'];
    require_doc('receipt');
    doc_layout_start(t('Receipt') . ' ' . $p['receipt_no']);
    echo doc_page_open('receipt') . ($remaining === 0 ? '<div class="rc-paid">' . e(t('PAID')) . '</div>' : '');
    echo '<div class="rc-head">' . doc_crest($s, 84) . '<div class="rc-school"><h2>' . e($s['name']) . ' <small>(' . e(school_initials($s['name'])) . ')</small></h2><div>' . e($s['address']) . '</div><div><b>Tel / Tél:</b> ' . e($s['phone']) . '</div><div><b>Email / E-mail:</b> ' . e($s['email']) . '</div></div>'
        . '<div class="rc-badge"><div class="t">RECEIPT / REÇU</div><div class="n">N° ' . e($p['receipt_no']) . '</div><div class="d"><i class="bi bi-calendar3"></i> ' . e(date('d/m/Y', strtotime($p['paid_at']))) . ' &nbsp; <i class="bi bi-clock"></i> ' . e(date('H:i', strtotime($p['paid_at']))) . '</div></div></div>';
    echo '<div class="rc-panel"><span class="tag">1. Student information / Informations sur l’élève</span><div class="rc-grid">'
        . $row($L('Student name', 'Nom de l’élève'), e(mb_strtoupper($st['last_name'] . ' ' . $st['first_name'])))
        . $row($L('Academic year', 'Année scolaire'), e($year ?: '—'))
        . $row($L('Matricule', 'Matricule'), e($st['admission_no']))
        . $row($L('Parent / guardian', 'Parent / tuteur'), e($guardian ?: ($p['payer_name'] ?: '—')))
        . $row($L('Class', 'Classe'), e($st['cname'] ?: '—'))
        . $row($L('Paid by', 'Payé par'), e(trim(($p['payer_name'] ?: '—') . ' ' . $p['payer_phone'])))
        . '</div></div>';
    echo '<div class="rc-panel teal"><span class="tag">2. Payment information / Informations sur le paiement</span><div class="rc-grid">'
        . $row($L('Payment category', 'Catégorie de paiement'), e($category))
        . $row($L('Reference', 'Référence'), e(trim(($p['reference'] ?: '') . ' ' . ($p['provider_ref'] ?: '')) ?: '—'))
        . $row($L('Payment method', 'Mode de paiement'), e(pay_method_label($p['method'])))
        . $row($L('Invoice', 'Facture'), e($inv['invoice_no'] ?? '—'))
        . '</div></div>';
    echo '<div class="rc-panel"><span class="tag">3. Fee breakdown / Détail des frais</span><table class="doc-table mb-0"><thead><tr><th class="l">Description</th><th class="r">Expected amount<small>Montant attendu</small></th></tr></thead><tbody>';
    foreach ($items as $it) echo '<tr><td class="l">' . e($it['description']) . ($st['cname'] && $it['kind'] === 'tuition' ? ' — ' . e($st['cname']) : '') . '</td><td class="r' . ((int)$it['amount'] < 0 ? ' pass' : '') . '">' . money($it['amount']) . '</td></tr>';
    if (!$items) echo '<tr><td class="l">' . e($category) . '</td><td class="r">' . money($amt) . '</td></tr>';
    echo '</tbody></table>';
    echo '<div class="rc-totals"><div><span>Total due / Total dû</span><b>' . money($due) . '</b></div><div><span>Previous balance / Solde précédent</span><b>' . money($prev) . '</b></div><div class="hl"><span>Paid in this transaction / Payé dans cette transaction</span><b>' . money($amt) . '</b></div><div class="big"><span>Remaining balance / Solde restant</span><b>' . money($remaining) . '</b></div></div></div>';
    echo '<div class="rc-words"><b>Amount in words / Montant en lettres:</b> ' . e(ucfirst(amount_words_en($amt))) . ' CFA francs only. / ' . e(ucfirst(amount_words_fr($amt))) . ' francs CFA seulement.</div>';
    echo '<div class="rc-sign3"><div class="doc-sign"><div class="line"></div><span>Cashier / Caissier</span><div class="x-small">' . e((string)val('SELECT name FROM users WHERE id=?', [$p['recorded_by']]) ?: t('Online payment')) . '</div></div><div class="doc-sign"><div class="line"></div><span>Parent / Student · Parent / Élève</span></div><div><div class="rc-stamp">School stamp / Cachet de l’établissement</div></div></div>';
    echo '<div class="rc-thanks">Thank you for your payment. / Merci pour votre paiement. — ' . e(t('Verify this receipt with the school using its number.')) . '</div>';
    echo doc_footer($p['receipt_no'], 'receipt', (int)$p['id']) . doc_page_close();
    doc_layout_end();
    exit;
}

if ($a === 'statement') {
    $st = guard_student(int_in('student'));
    if (!$canView && role() !== 'parent') abort(403);
    $lines = [];
    foreach (all("SELECT * FROM invoices WHERE student_id=? AND status<>'void' ORDER BY issue_date", [$st['id']]) as $i) $lines[] = ['date' => $i['issue_date'], 'desc' => t('Invoice') . ' ' . $i['invoice_no'], 'debit' => (int)$i['total'], 'credit' => 0, 'link' => url('sms/finance', ['a' => 'invoice', 'id' => $i['id']])];
    foreach (all("SELECT * FROM payments WHERE student_id=? AND status IN ('verified','reversed') ORDER BY paid_at", [$st['id']]) as $p) $lines[] = ['date' => substr($p['paid_at'], 0, 10), 'desc' => ($p['amount'] < 0 ? t('Reversal') . ' ' . $p['reference'] : t('Payment') . ' ' . $p['receipt_no'] . ' · ' . pay_method_label($p['method'])), 'debit' => $p['amount'] < 0 ? -(int)$p['amount'] : 0, 'credit' => max(0, (int)$p['amount']), 'link' => $p['amount'] > 0 ? url('sms/finance', ['a' => 'receipt', 'id' => $p['id']]) : null];
    usort($lines, fn($x, $y) => strcmp($x['date'], $y['date']));
    $cname = (string) val('SELECT name FROM classes WHERE id=?', [$st['class_id']]);
    require_doc('statement');
    doc_layout_start(t('Statement of account') . ' — ' . $st['last_name'] . ' ' . $st['first_name']);
    echo doc_page_open() . doc_header(school(), t('Statement of account'), t('As at') . ' ' . fdate(date('Y-m-d')));
    echo doc_info([[t('Student'), mb_strtoupper($st['last_name']) . ' ' . $st['first_name'], true], [t('Matricule'), $st['admission_no']], [t('Class'), $cname ?: '—']], 3);
    echo '<table class="doc-table"><thead><tr><th>' . e(t('Date')) . '</th><th class="l">' . e(t('Description')) . '</th><th class="r">' . e(t('Debit')) . '</th><th class="r">' . e(t('Credit')) . '</th><th class="r">' . e(t('Balance')) . '</th></tr></thead><tbody>';
    $bal = 0; $deb = 0; $cred = 0;
    foreach ($lines as $l) { $bal += $l['debit'] - $l['credit']; $deb += $l['debit']; $cred += $l['credit']; echo '<tr><td>' . e(fdate($l['date'])) . '</td><td class="l">' . ($l['link'] && ($canView || role() === 'parent') ? '<a href="' . e($l['link']) . '">' . e($l['desc']) . '</a>' : e($l['desc'])) . '</td><td class="r">' . ($l['debit'] ? money($l['debit']) : '') . '</td><td class="r pass">' . ($l['credit'] ? money($l['credit']) : '') . '</td><td class="r strong">' . money($bal) . '</td></tr>'; }
    if (!$lines) echo '<tr><td colspan="5">' . e(t('No transactions yet.')) . '</td></tr>';
    echo '</tbody><tfoot><tr><td></td><td class="l">' . e(t('Totals')) . '</td><td class="r">' . money($deb) . '</td><td class="r">' . money($cred) . '</td><td class="r">' . money($bal) . '</td></tr></tfoot></table>';
    echo '<div class="doc-verdict ' . ($bal > 0 ? 'ko' : 'ok') . '">' . e(t('Balance due')) . ': ' . money($bal) . '</div>';
    echo doc_signatures([t('Bursar'), t('Principal')]) . doc_footer('STMT-' . $st['admission_no']) . doc_page_close();
    doc_layout_end();
    exit;
}

if ($a === 'invoice_print') {
    $inv = tfind('invoices', int_in('id'));
    if (!$canView) guard_student((int)$inv['student_id']);
    $st = one('SELECT s.*, c.name cname FROM students s LEFT JOIN classes c ON c.id=s.class_id WHERE s.id=?', [$inv['student_id']]);
    $items = all('SELECT * FROM invoice_items WHERE invoice_id=? ORDER BY id', [$inv['id']]);
    $bal = (int)$inv['total'] - (int)$inv['paid'];
    require_doc('invoice');
    doc_layout_start(t('Invoice') . ' ' . $inv['invoice_no']);
    echo doc_page_open() . ($inv['status'] === 'void' ? doc_watermark(t('VOID')) : '') . doc_header(school(), t('Invoice') . ' / Facture', $inv['invoice_no']);
    echo doc_info([[t('Student'), mb_strtoupper($st['last_name']) . ' ' . $st['first_name'], true], [t('Matricule'), $st['admission_no']], [t('Class'), $st['cname'] ?: '—'], [t('Issued'), fdate($inv['issue_date'])], [t('Due date'), fdate($inv['due_date'])]], 3);
    echo '<table class="doc-table"><thead><tr><th style="width:34px">#</th><th class="l">' . e(t('Description')) . '</th><th>' . e(t('Type')) . '</th><th class="r">' . e(t('Amount')) . '</th></tr></thead><tbody>';
    foreach ($items as $i => $it) echo '<tr><td>' . ($i + 1) . '</td><td class="l">' . e($it['description']) . ($it['reason'] ? '<div class="x-small text-muted">' . e($it['reason']) . '</div>' : '') . '</td><td>' . e(t(ucfirst($it['kind']))) . '</td><td class="r' . ($it['amount'] < 0 ? ' pass' : '') . '">' . money($it['amount']) . '</td></tr>';
    echo '</tbody></table><div class="rc-totals"><div><span>' . e(t('Total')) . ' / Total</span><b>' . money($inv['total']) . '</b></div><div class="hl"><span>' . e(t('Paid')) . ' / Payé</span><b>' . money($inv['paid']) . '</b></div><div class="big"><span>' . e(t('Balance due')) . ' / Solde dû</span><b>' . money($bal) . '</b></div></div>';
    echo '<div class="rc-words"><b>' . e(t('Amount in words')) . ':</b> ' . e(ucfirst(amount_words_en(max(0, (int)$inv['total'])))) . ' CFA francs / ' . e(ucfirst(amount_words_fr(max(0, (int)$inv['total'])))) . ' francs CFA</div>';
    echo '<div class="doc-box mt-2"><h3>' . e(t('How to pay')) . '</h3>' . e(t('Pay at the bursary or by MTN Mobile Money / Orange Money from the parent portal. Quote the invoice number as reference.')) . '</div>';
    echo doc_signatures([t('Bursar'), t('Principal')]) . doc_footer($inv['invoice_no']) . doc_page_close();
    doc_layout_end();
    exit;
}

if ($a === 'invoice') {
    $inv = tfind('invoices', int_in('id'));
    if (!$canView) guard_student((int)$inv['student_id']);
    $st = one('SELECT s.*, c.name cname FROM students s LEFT JOIN classes c ON c.id=s.class_id WHERE s.id=?', [$inv['student_id']]);
    $items = all('SELECT ii.*, u.name by_name FROM invoice_items ii LEFT JOIN users u ON u.id=ii.created_by WHERE ii.invoice_id=? ORDER BY ii.id', [$inv['id']]);
    $pays = all("SELECT * FROM payments WHERE invoice_id=? AND status IN ('verified','reversed','pending') ORDER BY paid_at", [$inv['id']]);
    sms_layout_start(t('Invoice') . ' ' . $inv['invoice_no'], $st['last_name'] . ' ' . $st['first_name']);
    echo '<div class="row g-3"><div class="col-lg-8"><div class="doc-sheet"><div class="d-flex justify-content-between"><div><h1>' . e(school()['name']) . '</h1><div class="small">' . e($st['last_name'] . ' ' . $st['first_name']) . ' · ' . e($st['admission_no']) . ' · ' . e($st['cname']) . '</div></div><div class="text-end"><strong>' . e(t('INVOICE')) . '</strong><br>' . e($inv['invoice_no']) . '<br>' . badge($inv['status']) . '<div class="small">' . e(t('Due')) . ' ' . e(fdate($inv['due_date'])) . '</div></div></div>';
    echo '<table class="table table-sm mt-3"><thead><tr><th>' . e(t('Description')) . '</th><th>' . e(t('Type')) . '</th><th class="text-end">' . e(t('Amount')) . '</th></tr></thead><tbody>';
    foreach ($items as $i) echo '<tr><td>' . e($i['description']) . ($i['reason'] ? '<div class="x-small text-muted">' . e($i['reason']) . ' · ' . e($i['by_name']) . '</div>' : '') . '</td><td>' . e(t(ucfirst($i['kind']))) . '</td><td class="text-end' . ($i['amount'] < 0 ? ' text-success' : '') . '">' . money($i['amount']) . '</td></tr>';
    echo '</tbody><tfoot><tr><th colspan="2">' . e(t('Total')) . '</th><th class="text-end">' . money($inv['total']) . '</th></tr><tr><th colspan="2">' . e(t('Paid')) . '</th><th class="text-end">' . money($inv['paid']) . '</th></tr><tr><th colspan="2">' . e(t('Balance')) . '</th><th class="text-end text-danger">' . money((int)$inv['total'] - (int)$inv['paid']) . '</th></tr></tfoot></table>';
    echo '<h2 class="h6">' . e(t('Payments')) . '</h2>';
    foreach ($pays as $p) echo '<div class="d-flex justify-content-between small border-bottom py-1"><span>' . e(fdate($p['paid_at'], true)) . ' · ' . e(pay_method_label($p['method'])) . ' ' . badge($p['status']) . '</span><span>' . ($p['status'] === 'verified' ? '<a href="' . e(url('sms/finance', ['a' => 'receipt', 'id' => $p['id']])) . '">' . e($p['receipt_no']) . '</a> · ' : '') . money($p['amount']) . '</span></div>';
    echo '</div></div><div class="col-lg-4 no-print"><a class="btn btn-light w-100 mb-2" target="_blank" href="' . e(url('sms/finance', ['a' => 'invoice_print', 'id' => $inv['id']])) . '"><i class="bi bi-printer"></i> ' . e(t('Print invoice')) . '</a>' . ($canView || role() === 'parent' ? '<a class="btn btn-light w-100 mb-3" target="_blank" href="' . e(url('sms/finance', ['a' => 'statement', 'student' => $st['id']])) . '"><i class="bi bi-journal-text"></i> ' . e(t('Statement of account')) . '</a>' : '<div class="mb-3"></div>');
    if ($canManage && $inv['status'] !== 'void') {
        echo '<a class="btn btn-primary w-100 mb-3" href="' . e(url('sms/finance', ['a' => 'payments', 'do' => 'new', 'student' => $st['id'], 'invoice' => $inv['id']])) . '"><i class="bi bi-plus"></i> ' . e(t('Record payment')) . '</a>';
        echo '<form method="post" action="' . e(url('sms/finance', ['a' => 'adjust'])) . '" class="card shadow-sm mb-3"><div class="card-body">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$inv['id'] . '"><h2 class="h6">' . e(t('Discount, scholarship, waiver or penalty')) . '</h2><select class="form-select form-select-sm mb-2" name="kind">' . sel(['discount' => t('Discount'), 'scholarship' => t('Scholarship'), 'waiver' => t('Waiver'), 'penalty' => t('Penalty'), 'charge' => t('Extra charge'), 'adjustment' => t('Adjustment')], 'discount', false) . '</select><select class="form-select form-select-sm mb-2" name="direction"><option value="credit">' . e(t('Reduces balance')) . '</option><option value="debit">' . e(t('Increases balance')) . '</option></select><input class="form-control form-control-sm mb-2" name="description" placeholder="' . e(t('Description')) . '"><input class="form-control form-control-sm mb-2" type="number" name="amount" placeholder="' . e(t('Amount')) . '" required><input class="form-control form-control-sm mb-2" name="reason" placeholder="' . e(t('Reason (required)')) . '" required><button class="btn btn-sm btn-outline-primary w-100">' . e(t('Apply')) . '</button></div></form>';
        if (!(int)$inv['paid']) echo '<form method="post" action="' . e(url('sms/finance', ['a' => 'void'])) . '" class="card shadow-sm"><div class="card-body">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$inv['id'] . '"><input class="form-control form-control-sm mb-2" name="reason" placeholder="' . e(t('Reason to void')) . '" required><button class="btn btn-sm btn-outline-danger w-100">' . e(t('Void invoice')) . '</button></div></form>';
    }
    echo '<a class="btn btn-light w-100 mt-2" href="' . e(url('sms/finance', ['a' => 'statement', 'student' => $st['id']])) . '">' . e(t('Full statement')) . '</a></div></div>';
    sms_layout_end();
    exit;
}

// ------------------------------------------------------------------ Lists & pages (finance staff / owner)
if (in_array($a, ['budgets'], true)) { if (!can('budgets.manage')) abort(403); }
elseif ($a === 'index') { if (!can('finance.oversight')) abort(403); }
elseif (!$canView) { audit('security.finance_denied', 'route', $a, 'denied', ['role' => role()]); abort(403, t('Finance records are restricted to the Finance role and authorised owners.')); }

$titles = ['index' => 'Finance Summary', 'fees' => 'Fee Setup', 'invoices' => 'Invoices', 'payments' => 'Payments', 'receipts' => 'Receipts', 'refunds' => 'Refunds', 'expenses' => 'Expenses', 'suppliers' => 'Suppliers', 'reconcile' => 'Reconciliation', 'budgets' => 'Budgets'];
if (!isset($titles[$a])) abort(404);
sms_layout_start(t($titles[$a]));

if ($a === 'index') {
    $term = current_term();
    $billed = (int) val("SELECT COALESCE(SUM(total),0) FROM invoices WHERE school_id=? AND status<>'void'" . ($term ? ' AND term_id=' . (int)$term['id'] : ''), [$sid]);
    $coll = (int) val("SELECT COALESCE(SUM(p.amount),0) FROM payments p JOIN invoices i ON i.id=p.invoice_id WHERE p.school_id=? AND p.status IN ('verified','reversed')" . ($term ? ' AND i.term_id=' . (int)$term['id'] : ''), [$sid]);
    $exp = (int) val('SELECT COALESCE(SUM(amount),0) FROM expenses WHERE school_id=?' . ($term ? " AND expense_date BETWEEN '" . $term['start_date'] . "' AND '" . $term['end_date'] . "'" : ''), [$sid]);
    echo '<div class="row g-3 mb-3">' . stat_tile(t('Billed this term'), money($billed), 'receipt') . stat_tile(t('Collected'), money($coll), 'cash-coin', 'success') . stat_tile(t('Outstanding'), money($billed - $coll), 'exclamation-triangle', 'danger') . stat_tile(t('Expenses this term'), money($exp), 'wallet2', 'warning') . '</div>';
    $byClass = all("SELECT c.name, SUM(i.total) billed, SUM(i.paid) paid FROM invoices i JOIN students s ON s.id=i.student_id JOIN classes c ON c.id=s.class_id WHERE i.school_id=? AND i.status<>'void'" . ($term ? ' AND i.term_id=' . (int)$term['id'] : '') . ' GROUP BY c.id ORDER BY c.name', [$sid]);
    echo '<div class="card shadow-sm"><div class="card-body"><h2 class="h6">' . e(t('Collection by class')) . '</h2><table class="table table-sm"><thead><tr><th>' . e(t('Class')) . '</th><th class="text-end">' . e(t('Billed')) . '</th><th class="text-end">' . e(t('Collected')) . '</th><th class="text-end">%</th></tr></thead><tbody>';
    foreach ($byClass as $r) echo '<tr><td>' . e($r['name']) . '</td><td class="text-end">' . money($r['billed']) . '</td><td class="text-end">' . money($r['paid']) . '</td><td class="text-end">' . ($r['billed'] ? round($r['paid'] * 100 / $r['billed']) : 0) . '%</td></tr>';
    echo '</tbody></table>' . (role() === 'admin' ? '<div class="small text-muted"><i class="bi bi-lock"></i> ' . e(t('Administrators see summaries only; detailed finance records belong to the Finance role.')) . '</div>' : '') . '</div></div>';
}

if ($a === 'fees') {
    $tab = get('tab', 'structures');
    echo '<ul class="nav nav-tabs mb-3"><li class="nav-item"><a class="nav-link' . ($tab === 'structures' ? ' active' : '') . '" href="' . e(url('sms/finance', ['a' => 'fees', 'tab' => 'structures'])) . '">' . e(t('Fee structure')) . '</a></li><li class="nav-item"><a class="nav-link' . ($tab === 'types' ? ' active' : '') . '" href="' . e(url('sms/finance', ['a' => 'fees', 'tab' => 'types'])) . '">' . e(t('Fee types')) . '</a></li></ul>';
    if ($tab === 'structures' && $canManage && !get('do')) {
        echo '<form method="post" action="' . e(url('sms/finance', ['a' => 'generate_invoices'])) . '" class="card shadow-sm mb-3"><div class="card-body d-flex flex-wrap gap-2 align-items-center">' . csrf_field() . '<strong class="me-2">' . e(t('Generate term invoices')) . '</strong><select class="form-select form-select-sm w-auto" name="term" required>' . sel(terms_list(), current_term()['id'] ?? '', false) . '</select><select class="form-select form-select-sm w-auto" name="class">' . sel(classes_list(), '', true, t('All classes')) . '</select><button class="btn btn-sm btn-primary">' . e(t('Generate')) . '</button><span class="small text-muted">' . e(t('Uses all non-optional fee lines matching the class and term.')) . '</span></div></form>';
    }
    crud_render($crudFor['fees']);
}

if ($a === 'suppliers') crud_render($supCfg);

if ($a === 'expenses') {
    crud_render($expCfg);
}

if ($a === 'budgets') {
    $year = current_year();
    $rows = $year ? all("SELECT b.*, (SELECT COALESCE(SUM(amount),0) FROM expenses e WHERE e.school_id=b.school_id AND e.category=b.category AND e.expense_date BETWEEN ? AND ?) spent FROM budgets b WHERE b.school_id=? AND b.academic_year_id=?", [$year['start_date'], $year['end_date'], $sid, $year['id']]) : [];
    if ($rows && !get('do')) {
        echo '<div class="card shadow-sm mb-3"><div class="card-body"><h2 class="h6">' . e(t('Budget vs actual')) . ' — ' . e($year['name']) . '</h2><table class="table table-sm"><thead><tr><th>' . e(t('Category')) . '</th><th class="text-end">' . e(t('Budget')) . '</th><th class="text-end">' . e(t('Spent')) . '</th><th>' . e(t('Used')) . '</th><th></th></tr></thead><tbody>';
        foreach ($rows as $r) { $pct = $r['amount'] ? min(100, round($r['spent'] * 100 / $r['amount'])) : 0; echo '<tr><td>' . e($r['category']) . ' ' . badge($r['status']) . '</td><td class="text-end">' . money($r['amount']) . '</td><td class="text-end">' . money($r['spent']) . '</td><td style="width:30%"><div class="progress" role="progressbar" aria-valuenow="' . $pct . '" aria-valuemin="0" aria-valuemax="100"><div class="progress-bar ' . ($pct >= 90 ? 'bg-danger' : '') . '" style="width:' . $pct . '%">' . $pct . '%</div></div></td><td>' . ($r['status'] === 'draft' && can('budgets.approve') ? post_button(url('sms/finance', ['a' => 'budget_approve']), e(t('Approve')), 'btn-sm btn-success', '', ['id' => $r['id']]) : '') . '</td></tr>'; }
        echo '</tbody></table></div></div>';
    }
    crud_render($budCfg);
}

if ($a === 'invoices') {
    $term = int_in('term');
    $status = get('status', '');
    $cls = int_in('class');
    $where = 'i.school_id=?';
    $args = [$sid];
    if ($term) { $where .= ' AND i.term_id=?'; $args[] = $term; }
    if (in_array($status, ['unpaid', 'partial', 'paid', 'void'], true)) { $where .= ' AND i.status=?'; $args[] = $status; }
    if ($cls) { $where .= ' AND s.class_id=?'; $args[] = $cls; }
    if ($qv = get('q')) { $where .= ' AND (s.last_name LIKE ? OR s.first_name LIKE ? OR i.invoice_no LIKE ? OR s.admission_no LIKE ?)'; array_push($args, "%$qv%", "%$qv%", "%$qv%", "%$qv%"); }
    [$off, $lim, $page] = pager(40);
    $total = (int) val("SELECT COUNT(*) FROM invoices i JOIN students s ON s.id=i.student_id WHERE $where", $args);
    $rows = all("SELECT i.*, s.first_name, s.last_name, s.admission_no, c.name cname FROM invoices i JOIN students s ON s.id=i.student_id LEFT JOIN classes c ON c.id=s.class_id WHERE $where ORDER BY i.created_at DESC LIMIT $lim OFFSET $off", $args);
    if (get('export')) { audit('export.invoices', 'invoices', null); csv_download('invoices.csv', [t('Invoice'), t('Student'), t('Class'), t('Total'), t('Paid'), t('Balance'), t('Status'), t('Due')], array_map(fn($r) => [$r['invoice_no'], $r['last_name'] . ' ' . $r['first_name'], $r['cname'], $r['total'], $r['paid'], $r['total'] - $r['paid'], $r['status'], $r['due_date']], all("SELECT i.*, s.first_name, s.last_name, c.name cname FROM invoices i JOIN students s ON s.id=i.student_id LEFT JOIN classes c ON c.id=s.class_id WHERE $where ORDER BY i.invoice_no", $args))); }
    echo '<form class="d-flex flex-wrap gap-2 mb-3" action="index.php"><input type="hidden" name="r" value="sms/finance"><input type="hidden" name="a" value="invoices"><input class="form-control form-control-sm w-auto" name="q" value="' . e(get('q', '')) . '" placeholder="' . e(t('Search')) . '"><select class="form-select form-select-sm w-auto" name="term">' . sel(terms_list(), $term, true, t('All terms')) . '</select><select class="form-select form-select-sm w-auto" name="class">' . sel(classes_list(), $cls, true, t('All classes')) . '</select><select class="form-select form-select-sm w-auto" name="status">' . sel(['unpaid' => t('Unpaid'), 'partial' => t('Partial'), 'paid' => t('Paid'), 'void' => t('Void')], $status, true, t('Any status')) . '</select><button class="btn btn-sm btn-outline-primary">' . e(t('Filter')) . '</button><button class="btn btn-sm btn-light" name="export" value="1"><i class="bi bi-download"></i> CSV</button>' . ($canManage ? '<button type="button" class="btn btn-sm btn-primary ms-auto" data-bs-toggle="collapse" data-bs-target="#newinv"><i class="bi bi-plus"></i> ' . e(t('Single invoice')) . '</button>' : '') . '</form>';
    if ($canManage) echo '<form method="post" action="' . e(url('sms/finance', ['a' => 'invoice_new'])) . '" class="collapse card shadow-sm mb-3" id="newinv"><div class="card-body row g-2">' . csrf_field() . '<div class="col-md-3"><select class="form-select form-select-sm" name="student" required>' . sel(pairs("SELECT id, CONCAT(last_name, ' ', first_name, ' · ', admission_no) FROM students WHERE school_id=? AND status='active' ORDER BY last_name", [$sid]), '', true, t('Student')) . '</select></div><div class="col-md-2"><select class="form-select form-select-sm" name="fee_type">' . sel(pairs('SELECT id, name FROM fee_types WHERE school_id=?', [$sid]), '', true, t('Fee type')) . '</select></div><div class="col-md-2"><input class="form-control form-control-sm" name="description" placeholder="' . e(t('Description')) . '"></div><div class="col-md-2"><input class="form-control form-control-sm" type="number" name="amount" placeholder="' . e(t('Amount')) . '" required></div><div class="col-md-2"><input class="form-control form-control-sm" type="date" name="due_date"></div><input type="hidden" name="term" value="' . (int)(current_term()['id'] ?? 0) . '"><div class="col-md-1"><button class="btn btn-sm btn-primary w-100">' . e(t('Create')) . '</button></div></div></form>';
    echo '<div class="card shadow-sm"><div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>' . e(t('Invoice')) . '</th><th>' . e(t('Student')) . '</th><th>' . e(t('Class')) . '</th><th class="text-end">' . e(t('Total')) . '</th><th class="text-end">' . e(t('Paid')) . '</th><th class="text-end">' . e(t('Balance')) . '</th><th>' . e(t('Due')) . '</th><th>' . e(t('Status')) . '</th></tr></thead><tbody>';
    foreach ($rows as $r) echo '<tr><td><a href="' . e(url('sms/finance', ['a' => 'invoice', 'id' => $r['id']])) . '">' . e($r['invoice_no']) . '</a></td><td>' . e($r['last_name'] . ' ' . $r['first_name']) . '</td><td>' . e($r['cname']) . '</td><td class="text-end">' . money($r['total']) . '</td><td class="text-end">' . money($r['paid']) . '</td><td class="text-end' . ($r['total'] - $r['paid'] > 0 ? ' text-danger' : '') . '">' . money($r['total'] - $r['paid']) . '</td><td class="' . ($r['due_date'] < date('Y-m-d') && in_array($r['status'], ['unpaid', 'partial'], true) ? 'text-danger' : '') . '">' . e(fdate($r['due_date'])) . '</td><td>' . badge($r['status']) . '</td></tr>';
    if (!$rows) echo '<tr><td colspan="8">' . empty_state(t('No invoices.')) . '</td></tr>';
    echo '</tbody></table></div></div>' . pager_links($total, $lim, $page);
}

if ($a === 'payments' || $a === 'receipts') {
    if ($a === 'payments' && get('do') === 'new' && $canManage) {
        $stu = int_in('student');
        $invs = $stu ? pairs("SELECT id, CONCAT(invoice_no, ' — ', ?, ' ', FORMAT(total-paid, 0)) FROM invoices WHERE student_id=? AND school_id=? AND status IN ('unpaid','partial')", [t('balance'), $stu, $sid]) : [];
        echo '<form class="card shadow-sm mb-3" action="index.php"><div class="card-body d-flex gap-2"><input type="hidden" name="r" value="sms/finance"><input type="hidden" name="a" value="payments"><input type="hidden" name="do" value="new"><select class="form-select" name="student" onchange="this.form.submit()">' . sel(pairs("SELECT id, CONCAT(last_name, ' ', first_name, ' · ', admission_no) FROM students WHERE school_id=? AND status<>'withdrawn' ORDER BY last_name", [$sid]), $stu, true, t('Choose student')) . '</select></div></form>';
        if ($stu) {
            $st = tfind('students', $stu);
            $inv1 = int_in('invoice') ?: (int) array_key_first($invs);
            echo '<form method="post" action="' . e(url('sms/finance', ['a' => 'pay'])) . '" class="card shadow-sm" style="max-width:760px"><div class="card-body row g-3">' . csrf_field() . '<input type="hidden" name="_idem" value="' . e(rand_token(8)) . '"><input type="hidden" name="student" value="' . (int)$st['id'] . '">';
            echo '<div class="col-12"><div class="alert alert-light border mb-0">' . e($st['last_name'] . ' ' . $st['first_name']) . ' — ' . e(t('balance')) . ': <strong>' . money(student_balance((int)$st['id'])) . '</strong></div></div>';
            echo '<div class="col-md-6"><label class="form-label">' . e(t('Invoice')) . '</label><select class="form-select" name="invoice">' . sel($invs, $inv1, true, t('No invoice (advance)')) . '</select></div>';
            echo '<div class="col-md-6"><label class="form-label">' . e(t('Amount (XAF)')) . '</label><input class="form-control" type="number" name="amount" min="1" required></div>';
            echo '<div class="col-md-4"><label class="form-label">' . e(t('Method')) . '</label><select class="form-select" name="method">' . sel(['cash' => t('Cash'), 'mtn_momo' => 'MTN MoMo', 'orange_money' => 'Orange Money', 'bank' => t('Bank deposit'), 'cheque' => t('Cheque')], 'cash', false) . '</select></div>';
            echo '<div class="col-md-4"><label class="form-label">' . e(t('Reference')) . '</label><input class="form-control" name="reference" placeholder="' . e(t('Transaction / slip no.')) . '"></div>';
            echo '<div class="col-md-4"><label class="form-label">' . e(t('Date & time')) . '</label><input class="form-control" type="datetime-local" name="paid_at" value="' . date('Y-m-d\TH:i') . '"></div>';
            echo '<div class="col-md-4"><label class="form-label">' . e(t('Payer name')) . '</label><input class="form-control" name="payer_name"></div><div class="col-md-4"><label class="form-label">' . e(t('Payer phone')) . '</label><input class="form-control" name="payer_phone"></div><div class="col-md-4"><label class="form-label">' . e(t('Account')) . '</label><input class="form-control" name="account" placeholder="' . e(t('e.g. Cash box, Afriland')) . '"></div>';
            echo '<div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" name="allow_over" value="1" id="ao"><label class="form-check-label small" for="ao">' . e(t('Allow overpayment (credit carried forward)')) . '</label></div></div><div class="col-12"><button class="btn btn-primary">' . e(t('Record payment & issue receipt')) . '</button></div></div></form>';
        }
    } else {
        $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)get('from')) ? get('from') : date('Y-m-01');
        $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)get('to')) ? get('to') : date('Y-m-d');
        $st = $a === 'receipts' ? "p.status='verified'" : "p.status IN ('verified','pending','reversed','failed')";
        $rows = all("SELECT p.*, s.first_name, s.last_name, s.admission_no FROM payments p JOIN students s ON s.id=p.student_id WHERE p.school_id=? AND $st AND DATE(p.paid_at) BETWEEN ? AND ? ORDER BY p.paid_at DESC LIMIT 500", [$sid, $from, $to]);
        if (get('export')) { audit('export.payments', 'payments', null); csv_download('payments.csv', [t('Date'), t('Receipt'), t('Student'), t('Amount'), t('Method'), t('Reference'), t('Status')], array_map(fn($r) => [$r['paid_at'], $r['receipt_no'], $r['last_name'] . ' ' . $r['first_name'], $r['amount'], $r['method'], $r['reference'], $r['status']], $rows)); }
        echo '<form class="d-flex flex-wrap gap-2 mb-3" action="index.php"><input type="hidden" name="r" value="sms/finance"><input type="hidden" name="a" value="' . e($a) . '"><input class="form-control form-control-sm w-auto" type="date" name="from" value="' . e($from) . '"><input class="form-control form-control-sm w-auto" type="date" name="to" value="' . e($to) . '"><button class="btn btn-sm btn-outline-primary">' . e(t('Filter')) . '</button><button class="btn btn-sm btn-light" name="export" value="1"><i class="bi bi-download"></i> CSV</button>' . ($canManage && $a === 'payments' ? '<a class="btn btn-sm btn-primary ms-auto" href="' . e(url('sms/finance', ['a' => 'payments', 'do' => 'new'])) . '"><i class="bi bi-plus"></i> ' . e(t('Record payment')) . '</a>' : '') . '</form>';
        $sum = array_sum(array_map(fn($r) => in_array($r['status'], ['verified', 'reversed'], true) ? (int)$r['amount'] : 0, $rows));
        echo '<div class="card shadow-sm"><div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>' . e(t('Date')) . '</th><th>' . e(t('Receipt')) . '</th><th>' . e(t('Student')) . '</th><th>' . e(t('Method')) . '</th><th>' . e(t('Reference')) . '</th><th class="text-end">' . e(t('Amount')) . '</th><th>' . e(t('Status')) . '</th><th></th></tr></thead><tbody>';
        foreach ($rows as $r) {
            echo '<tr><td class="small">' . e(fdate($r['paid_at'], true)) . '</td><td>' . ($r['receipt_no'] ? '<a href="' . e(url('sms/finance', ['a' => 'receipt', 'id' => $r['id']])) . '">' . e($r['receipt_no']) . '</a>' : '—') . '</td><td>' . e($r['last_name'] . ' ' . $r['first_name']) . '</td><td>' . e(t(ucwords(str_replace('_', ' ', $r['method'])))) . '</td><td class="small">' . e($r['reference'] ?: $r['provider_ref']) . '</td><td class="text-end">' . money($r['amount']) . '</td><td>' . badge($r['status']) . ($r['reconciled'] ? ' <i class="bi bi-check2-all text-success" title="' . e(t('Reconciled')) . '"></i>' : '') . '</td><td class="text-end text-nowrap">';
            if ($canManage && $r['status'] === 'verified' && $r['amount'] > 0) echo '<button class="btn btn-sm btn-light" data-bs-toggle="collapse" data-bs-target="#rf' . (int)$r['id'] . '" title="' . e(t('Refund / reverse')) . '"><i class="bi bi-arrow-counterclockwise"></i></button>';
            if ($canManage && $r['status'] === 'pending') echo '<form method="post" action="' . e(url('sms/finance', ['a' => 'verify_pending'])) . '" class="d-inline">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$r['id'] . '"><button class="btn btn-sm btn-success" name="decision" value="verify" onclick="return confirm(\'' . e(t('Only verify after confirming the money was received.')) . '\')">' . e(t('Verify')) . '</button> <button class="btn btn-sm btn-outline-danger" name="decision" value="fail">' . e(t('Failed')) . '</button></form>';
            echo '</td></tr>';
            if ($canManage && $r['status'] === 'verified' && $r['amount'] > 0) echo '<tr class="collapse" id="rf' . (int)$r['id'] . '"><td colspan="8"><form method="post" action="' . e(url('sms/finance', ['a' => 'refund_request'])) . '" class="d-flex flex-wrap gap-2">' . csrf_field() . '<input type="hidden" name="payment" value="' . (int)$r['id'] . '"><select class="form-select form-select-sm w-auto" name="kind">' . sel(['refund' => t('Refund'), 'reversal' => t('Reversal (error)'), 'write_off' => t('Write-off')], 'refund', false) . '</select><input class="form-control form-control-sm w-auto" type="number" name="amount" value="' . (int)$r['amount'] . '" max="' . (int)$r['amount'] . '"><input class="form-control form-control-sm" name="reason" placeholder="' . e(t('Reason (required)')) . '" required><button class="btn btn-sm btn-outline-danger">' . e(t('Request approval')) . '</button></form></td></tr>';
        }
        if (!$rows) echo '<tr><td colspan="8">' . empty_state(t('No payments in this period.')) . '</td></tr>';
        echo '</tbody><tfoot><tr><th colspan="5">' . e(t('Net total')) . '</th><th class="text-end">' . money($sum) . '</th><th colspan="2"></th></tr></tfoot></table></div></div>';
    }
}

if ($a === 'refunds') {
    $rows = all('SELECT r.*, p.receipt_no, p.amount pamount, s.first_name, s.last_name, u.name req, u2.name appr FROM refunds r JOIN payments p ON p.id=r.payment_id JOIN students s ON s.id=p.student_id LEFT JOIN users u ON u.id=r.requested_by LEFT JOIN users u2 ON u2.id=r.approved_by WHERE r.school_id=? ORDER BY r.status="requested" DESC, r.created_at DESC', [$sid]);
    echo '<div class="alert alert-light border small">' . e(t('Refunds, reversals and write-offs require owner approval. Approved reversals add a negative entry; the original payment is never edited.')) . '</div>';
    echo '<div class="card shadow-sm"><div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>' . e(t('Date')) . '</th><th>' . e(t('Receipt')) . '</th><th>' . e(t('Student')) . '</th><th>' . e(t('Type')) . '</th><th class="text-end">' . e(t('Amount')) . '</th><th>' . e(t('Reason')) . '</th><th>' . e(t('Status')) . '</th><th></th></tr></thead><tbody>';
    foreach ($rows as $r) {
        echo '<tr><td class="small">' . e(fdate($r['created_at'])) . '<br>' . e($r['req']) . '</td><td>' . e($r['receipt_no']) . '</td><td>' . e($r['last_name'] . ' ' . $r['first_name']) . '</td><td>' . e(t(ucfirst(str_replace('_', ' ', $r['kind'])))) . '</td><td class="text-end">' . money($r['amount']) . '</td><td class="small">' . e($r['reason']) . '</td><td>' . badge($r['status']) . ($r['appr'] ? '<div class="x-small">' . e($r['appr']) . '</div>' : '') . '</td><td>';
        if ($r['status'] === 'requested' && can('finance.approve')) echo '<form method="post" action="' . e(url('sms/finance', ['a' => 'refund_decide'])) . '" class="d-flex gap-1">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$r['id'] . '"><button class="btn btn-sm btn-success" name="decision" value="approve">' . e(t('Approve')) . '</button><button class="btn btn-sm btn-outline-danger" name="decision" value="reject">' . e(t('Reject')) . '</button></form>';
        echo '</td></tr>';
    }
    if (!$rows) echo '<tr><td colspan="8">' . empty_state(t('No refund requests.')) . '</td></tr>';
    echo '</tbody></table></div></div>';
}

if ($a === 'reconcile') {
    $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)get('from')) ? get('from') : date('Y-m-01');
    $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)get('to')) ? get('to') : date('Y-m-d');
    $byMethod = all("SELECT method, SUM(amount) total, SUM(reconciled=0) open_n, COUNT(*) n FROM payments WHERE school_id=? AND status IN ('verified','reversed') AND DATE(paid_at) BETWEEN ? AND ? GROUP BY method", [$sid, $from, $to]);
    $income = (int) array_sum(array_column($byMethod, 'total'));
    $expByCat = all('SELECT category, SUM(amount) total FROM expenses WHERE school_id=? AND expense_date BETWEEN ? AND ? GROUP BY category ORDER BY total DESC', [$sid, $from, $to]);
    $expense = (int) array_sum(array_column($expByCat, 'total'));
    $open = all("SELECT p.*, s.first_name, s.last_name FROM payments p JOIN students s ON s.id=p.student_id WHERE p.school_id=? AND p.status='verified' AND p.reconciled=0 AND DATE(p.paid_at) BETWEEN ? AND ? ORDER BY p.method, p.paid_at", [$sid, $from, $to]);
    if (get('export')) csv_download('financial_statement.csv', [t('Line'), t('Amount')], array_merge([[t('Income — fees collected'), $income]], array_map(fn($r) => [t('Expense') . ': ' . $r['category'], -$r['total']], $expByCat), [[t('Net'), $income - $expense]]));
    echo '<form class="d-flex flex-wrap gap-2 mb-3" action="index.php"><input type="hidden" name="r" value="sms/finance"><input type="hidden" name="a" value="reconcile"><input class="form-control form-control-sm w-auto" type="date" name="from" value="' . e($from) . '"><input class="form-control form-control-sm w-auto" type="date" name="to" value="' . e($to) . '"><button class="btn btn-sm btn-outline-primary">' . e(t('Show')) . '</button><button class="btn btn-sm btn-light" name="export" value="1"><i class="bi bi-download"></i> ' . e(t('Statement CSV')) . '</button></form>';
    echo '<div class="row g-3"><div class="col-lg-5"><div class="card shadow-sm"><div class="card-body"><h2 class="h6">' . e(t('Period statement')) . '</h2><table class="table table-sm"><tbody><tr class="table-light"><th>' . e(t('Income — fees collected')) . '</th><td class="text-end">' . money($income) . '</td></tr>';
    foreach ($byMethod as $m) echo '<tr><td class="ps-4 small">' . e(t(ucwords(str_replace('_', ' ', $m['method'])))) . ' (' . (int)$m['n'] . ', ' . (int)$m['open_n'] . ' ' . e(t('open')) . ')</td><td class="text-end small">' . money($m['total']) . '</td></tr>';
    echo '<tr class="table-light"><th>' . e(t('Expenses')) . '</th><td class="text-end">' . money(-$expense) . '</td></tr>';
    foreach ($expByCat as $x) echo '<tr><td class="ps-4 small">' . e($x['category']) . '</td><td class="text-end small">' . money(-$x['total']) . '</td></tr>';
    echo '<tr class="fw-bold"><th>' . e(t('Net')) . '</th><td class="text-end">' . money($income - $expense) . '</td></tr></tbody></table></div></div></div>';
    echo '<div class="col-lg-7"><form method="post" action="' . e(url('sms/finance', ['a' => 'reconcile_mark'])) . '" class="card shadow-sm"><div class="card-body">' . csrf_field() . '<h2 class="h6">' . e(t('Unreconciled payments')) . '</h2><p class="small text-muted">' . e(t('Tick payments you have matched against the cash book, bank statement or Mobile Money statement.')) . '</p><div class="table-responsive" style="max-height:420px"><table class="table table-sm"><tbody>';
    foreach ($open as $p) echo '<tr><td><input type="checkbox" class="form-check-input" name="ids[]" value="' . (int)$p['id'] . '"' . ($canManage ? '' : ' disabled') . '></td><td class="small">' . e(fdate($p['paid_at'], true)) . '</td><td>' . e($p['receipt_no']) . '</td><td class="small">' . e(pay_method_label($p['method'])) . ' ' . e($p['reference'] ?: $p['provider_ref']) . '</td><td class="text-end">' . money($p['amount']) . '</td></tr>';
    if (!$open) echo '<tr><td>' . empty_state(t('Everything in this period is reconciled.'), 'check2-all') . '</td></tr>';
    echo '</tbody></table></div>' . ($canManage && $open ? '<button class="btn btn-sm btn-primary">' . e(t('Mark selected as reconciled')) . '</button>' : '') . '</div></form></div></div>';
}

sms_layout_end();
