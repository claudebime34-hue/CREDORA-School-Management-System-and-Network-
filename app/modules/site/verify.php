<?php
/**
 * Public document verification (QR codes on receipts, ID cards, report cards, transcripts and certificates).
 * The code is an HMAC of type + id with the installation key, so it cannot be guessed or forged.
 * Only the minimum needed to compare with the paper document is shown.
 */
$type = (string) get('t', '');
$id = (int) get('id', 0);
$code = strtoupper(trim((string) get('c', '')));
$labels = ['receipt' => t('Payment receipt'), 'student' => t('Student document (ID card or certificate)'), 'staff' => t('Staff ID card'), 'report_card' => t('Report card'), 'transcript' => t('Academic transcript'), 'ticket' => t('Exam hall ticket'), 'moratorium' => t('Moratorium (payment plan)')];
$result = null; $rows = [];

if ($type !== '' && isset($labels[$type]) && $id > 0 && strlen($code) === 10) {
    $valid = hash_equals(verify_code($type, $id), $code);
    if ($valid) {
        switch ($type) {
            case 'receipt':
                $p = one("SELECT p.*, s.first_name, s.last_name, s.admission_no, sc.name school FROM payments p JOIN students s ON s.id=p.student_id JOIN schools sc ON sc.id=p.school_id WHERE p.id=?", [$id]);
                if ($p) { $result = $p['status'] === 'verified' ? 'ok' : 'warn'; $school = $p['school'];
                    $rows = [[t('Receipt no.'), $p['receipt_no']], [t('Student'), mb_strtoupper($p['last_name']) . ' ' . $p['first_name'] . ' · ' . $p['admission_no']], [t('Amount'), money($p['amount'], 'XAF')], [t('Date'), date('d/m/Y H:i', strtotime($p['paid_at']))], [t('Status'), $p['status'] === 'verified' ? t('Valid payment') : t('This payment was :s', ['s' => t($p['status'])])]]; }
                break;
            case 'student':
            case 'transcript':
                $st = one('SELECT s.*, c.name cname, sc.name school FROM students s LEFT JOIN classes c ON c.id=s.class_id JOIN schools sc ON sc.id=s.school_id WHERE s.id=?', [$id]);
                if ($st) { $result = $st['status'] === 'active' || $type === 'transcript' ? 'ok' : 'warn'; $school = $st['school'];
                    $rows = [[t('Student'), mb_strtoupper($st['last_name']) . ' ' . $st['first_name']], [t('Matricule'), $st['admission_no']], [t('Date of birth'), $st['dob'] ? date('d/m/Y', strtotime($st['dob'])) : '—'], [t('Current class'), $st['cname'] ?: '—'], [t('Enrolment status'), t(ucfirst($st['status']))]];
                    if ($type === 'transcript') $rows[] = [t('Published terms on record'), (int) val("SELECT COUNT(*) FROM report_cards WHERE student_id=? AND status='published'", [$id])]; }
                break;
            case 'staff':
                $u = one('SELECT u.*, sp.position, sp.staff_no, sc.name school FROM users u LEFT JOIN staff_profiles sp ON sp.user_id=u.id JOIN schools sc ON sc.id=u.school_id WHERE u.id=?', [$id]);
                if ($u) { $result = $u['status'] === 'active' ? 'ok' : 'warn'; $school = $u['school'];
                    $rows = [[t('Name'), $u['name']], [t('Staff no.'), $u['staff_no'] ?: '—'], [t('Position'), $u['position'] ?: '—'], [t('Status'), $u['status'] === 'active' ? t('Currently employed') : t('No longer active')]]; }
                break;
            case 'ticket':
                $c = one('SELECT oc.*, s.first_name, s.last_name, s.status sstatus, x.name xname, x.centre_name, x.session_year, r.name room, sc.name school FROM off_candidates oc JOIN students s ON s.id=oc.student_id JOIN off_exams x ON x.id=oc.off_exam_id LEFT JOIN rooms r ON r.id=oc.room_id JOIN schools sc ON sc.id=oc.school_id WHERE oc.id=?', [$id]);
                if ($c) { $result = 'ok'; $school = $c['school'];
                    $rows = [[t('Candidate'), mb_strtoupper($c['last_name']) . ' ' . $c['first_name']], [t('Candidate no.'), $c['candidate_no'] ?: '—'], [t('Exam'), $c['xname']], [t('Centre'), $c['centre_name'] ?: $c['school']], [t('Room / seat'), $c['room'] ? $c['room'] . ' · ' . $c['seat_no'] : '—']]; }
                break;
            case 'report_card':
                $rc = one('SELECT rc.*, s.first_name, s.last_name, s.admission_no, t.name tname, c.name cname, sc.name school FROM report_cards rc JOIN students s ON s.id=rc.student_id JOIN terms t ON t.id=rc.term_id JOIN classes c ON c.id=rc.class_id JOIN schools sc ON sc.id=rc.school_id WHERE rc.id=?', [$id]);
                if ($rc) { $result = $rc['status'] === 'published' ? 'ok' : 'warn'; $school = $rc['school'];
                    $rows = [[t('Student'), mb_strtoupper($rc['last_name']) . ' ' . $rc['first_name'] . ' · ' . $rc['admission_no']], [t('Class'), $rc['cname']], [t('Term'), $rc['tname']], [t('Average'), fmark($rc['average'])], [t('Rank'), $rc['rank_pos'] ? $rc['rank_pos'] . '/' . $rc['class_size'] : '—'], [t('Status'), $rc['status'] === 'published' ? t('Official — published') : t('Withdrawn by the school')]]; }
                break;
            case 'moratorium':
                $fp = one('SELECT p.*, s.first_name, s.last_name, s.admission_no, sc.name school FROM fee_plans p JOIN students s ON s.id=p.student_id JOIN schools sc ON sc.id=p.school_id WHERE p.id=?', [$id]);
                if ($fp && in_array($fp['status'], ['active', 'completed', 'defaulted', 'cancelled'], true)) {
                    $result = in_array($fp['status'], ['active', 'completed'], true) ? 'ok' : 'warn'; $school = $fp['school'];
                    $g = feeplan_progress($fp);
                    $rows = [[t('Plan no.'), $fp['plan_no']], [t('Student'), mb_strtoupper($fp['last_name']) . ' ' . $fp['first_name'] . ' · ' . $fp['admission_no']], [t('Amount spread'), money($fp['total'], 'XAF')], [t('Instalments'), count($g['rows'])],
                        [t('Status'), ['active' => t('In force'), 'completed' => t('Fully paid'), 'defaulted' => t('Lapsed: an instalment was not paid'), 'cancelled' => t('Cancelled by the school')][$fp['status']]]];
                }
                break;
        }
    }
    if (!$result) $result = 'bad';
    audit('verify.' . $result, $type, $id, $result === 'bad' ? 'denied' : 'success');
}

public_layout_start(t('Verify a document'));
?>
<section class="section">
  <div class="container-xl" style="max-width:760px">
    <div class="text-center mb-4"><span class="eyebrow light"><i class="bi bi-qr-code-scan"></i> <?= e(t('Document verification')) ?></span>
      <h1 class="section-title mt-3"><?= e(t('Is this document authentic?')) ?></h1></div>
    <?php if ($result === 'ok' || $result === 'warn'): ?>
      <div class="glass p-4 p-lg-5 verify-card <?= $result ?>">
        <div class="d-flex align-items-center gap-3 mb-3"><span class="verify-icon"><i class="bi bi-<?= $result === 'ok' ? 'patch-check-fill' : 'exclamation-triangle-fill' ?>"></i></span>
          <div><h2 class="h4 mb-0"><?= e($result === 'ok' ? t('Authentic document') : t('Genuine, but check its status')) ?></h2><div class="text-muted"><?= e($labels[$type]) ?> · <?= e(t('issued by')) ?> <strong><?= e($school) ?></strong></div></div></div>
        <table class="table mb-0"><tbody><?php foreach ($rows as [$l, $v]): ?><tr><th class="text-muted fw-normal" style="width:40%"><?= e($l) ?></th><td class="fw-semibold"><?= e((string)$v) ?></td></tr><?php endforeach; ?></tbody></table>
        <p class="small text-muted mt-3 mb-0"><?= e(t('Compare these details with the paper document. If anything differs, the document may have been altered — contact the school.')) ?> · <?= e(t('Code')) ?> <code><?= e($code) ?></code></p>
      </div>
    <?php elseif ($result === 'bad'): ?>
      <div class="glass p-4 p-lg-5 verify-card bad"><div class="d-flex align-items-center gap-3"><span class="verify-icon"><i class="bi bi-x-octagon-fill"></i></span><div><h2 class="h4 mb-0"><?= e(t('Not verified')) ?></h2><div class="text-muted"><?= e(t('This code does not match any document issued with CREDORA. The document may be forged or the code mistyped.')) ?></div></div></div></div>
    <?php endif; ?>
    <form class="glass p-4 mt-4 row g-2 align-items-end" action="index.php"><input type="hidden" name="r" value="site/verify">
      <div class="col-md-4"><label class="form-label small"><?= e(t('Document type')) ?></label><select class="form-select" name="t"><?= sel($labels, $type, false) ?></select></div>
      <div class="col-md-3"><label class="form-label small"><?= e(t('Document number')) ?></label><input class="form-control" name="id" value="<?= $id ?: '' ?>" inputmode="numeric" required></div>
      <div class="col-md-3"><label class="form-label small"><?= e(t('Verification code')) ?></label><input class="form-control text-uppercase" name="c" value="<?= e($code) ?>" maxlength="10" required></div>
      <div class="col-md-2"><button class="btn btn-gradient w-100"><?= e(t('Check')) ?></button></div>
      <div class="col-12 small text-muted"><?= e(t('Tip: scanning the QR code on the document fills this in automatically.')) ?></div>
    </form>
  </div>
</section>
<?php public_layout_end();
