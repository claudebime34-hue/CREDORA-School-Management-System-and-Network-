<?php
/** Self-paced teacher development modules, completion attestations and mentoring circles. */
require_once __DIR__ . '/_lib.php';
$me = require_pu();
$uid = (int)$me['id'];
$a = action();
$languages = ['fr' => 'French', 'en' => 'English', 'bilingual' => 'Bilingual'];

if (is_post()) {
    csrf_check();
    if ($a === 'create') {
        $title = trim((string)post('title'));
        $description = trim((string)post('description'));
        $subject = trim((string)post('subject'));
        $level = trim((string)post('level'));
        $duration = (int)post('duration_minutes');
        if (mb_strlen($title) < 4 || $description === '' || $subject === '' || $level === '' || $duration < 5 || $duration > 180) {
            flash('error', t('Complete the title, learning summary, subject, level and a duration between 5 and 180 minutes.'));
            back();
        }
        if (!post('rights')) { flash('error', t('Confirm you have the right to share this training file.')); back(); }
        try { $up = handle_upload('file', 'training', ['pdf']); }
        catch (RuntimeException $e) { flash('error', $e->getMessage()); back(); }
        if (!$up) { flash('error', t('Choose a PDF training module.')); back(); }
        $id = insert('training_modules', [
            'author_id' => $uid,
            'title' => mb_substr($title, 0, 200),
            'description' => mb_substr($description, 0, 5000),
            'subject' => mb_substr($subject, 0, 80),
            'level' => mb_substr($level, 0, 80),
            'duration_minutes' => $duration,
            'language' => array_key_exists(post('language'), $languages) ? post('language') : 'fr',
            'file_path' => $up['path'],
            'file_mime' => $up['mime'],
        ]);
        audit('connect.training_module_publish', 'training_module', $id);
        flash('success', t('Training module published.'));
        redirect(url('connect/training'));
    }

    if ($a === 'complete') {
        $module = one("SELECT * FROM training_modules WHERE id=? AND status='published'", [int_in('id')]);
        if (!$module) abort(404);
        $progress = one('SELECT * FROM training_module_progress WHERE module_id=? AND user_id=?', [$module['id'], $uid]);
        if (!$progress || !$progress['downloaded_at']) { flash('error', t('Download the module before recording completion.')); back(); }
        if (!$progress['completed_at']) {
            $number = 'CRD-TRN-' . (int)$module['id'] . '-' . strtoupper(substr(rand_token(8), 0, 10));
            update('training_module_progress', ['completed_at' => date('Y-m-d H:i:s'), 'certificate_no' => $number], 'id=? AND completed_at IS NULL', [$progress['id']]);
            audit('connect.training_module_completed', 'training_module', $module['id'], 'success', ['progress_id' => $progress['id']]);
            notify('platform', $uid, t('Training module completed'), $module['title'], url('connect/training'));
        }
        flash('success', t('Your training completion has been recorded.'));
        redirect(url('connect/training'));
    }
    abort(404);
}

if ($a === 'download') {
    $module = one('SELECT * FROM training_modules WHERE id=? AND (status=? OR author_id=?)', [int_in('id'), 'published', $uid]);
    if (!$module) abort(404);
    q('INSERT INTO training_module_progress (module_id, user_id, downloaded_at) VALUES (?,?,CURRENT_TIMESTAMP) ON DUPLICATE KEY UPDATE downloaded_at=COALESCE(downloaded_at,CURRENT_TIMESTAMP)', [$module['id'], $uid]);
    audit('connect.training_module_download', 'training_module', $module['id']);
    redirect(file_url($module['file_path'], 600, true));
}

if ($a === 'certificate') {
    $certificate = one('SELECT p.*, m.title, m.subject, m.level, m.duration_minutes, m.language, u.name author_name
        FROM training_module_progress p
        JOIN training_modules m ON m.id=p.module_id
        JOIN platform_users u ON u.id=m.author_id
        WHERE p.id=? AND p.user_id=? AND p.completed_at IS NOT NULL AND p.certificate_no IS NOT NULL', [int_in('id'), $uid]);
    if (!$certificate) abort(404);
    connect_layout_start(t('Training completion attestation'));
    echo '<div class="text-end mb-2 no-print"><button class="btn btn-sm btn-primary" onclick="print()"><i class="bi bi-printer"></i> ' . e(t('Print / PDF')) . '</button></div>';
    echo '<article class="doc-sheet text-center px-4 py-5" style="border:8px double #1F47C9"><div class="brand-mark mx-auto mb-3">C</div><div class="text-uppercase small text-muted">CREDORA Connect · ' . e(t('Teacher development')) . '</div><h1 class="h2 my-3">' . e(t('Attestation of training completion')) . '</h1><p>' . e(t('This attests that')) . '</p><h2 class="display-6 my-3">' . e($me['name']) . '</h2><p>' . e(t('has declared completing the following self-paced module:')) . '</p><h3 class="h4 mt-3">' . e($certificate['title']) . '</h3><p class="text-muted">' . e($certificate['subject']) . ' · ' . e($certificate['level']) . ' · ' . (int)$certificate['duration_minutes'] . ' ' . e(t('minutes')) . '</p><p>' . e(t('Module shared by :name', ['name' => $certificate['author_name']])) . '</p><p class="small text-muted">' . e(t('Completed on')) . ' ' . e(fdate($certificate['completed_at'])) . '</p><div class="small text-muted mt-4">' . e(t('Attestation no.')) . ' ' . e($certificate['certificate_no']) . '</div>' . doc_qr('training', (int)$certificate['id'], 'mt-3') . '<p class="small text-muted mt-3 mb-0">' . e(t('This attestation records completion declared by the learner.')) . '</p></article>';
    connect_layout_end();
    exit;
}

$qText = trim((string)get('q', ''));
$subjectFilter = trim((string)get('subject', ''));
$levelFilter = trim((string)get('level', ''));
$languageFilter = array_key_exists((string)get('language'), $languages) ? (string)get('language') : '';
$where = '(m.status=\'published\' OR m.author_id=?)';
$args = [$uid];
if ($qText !== '') { $where .= ' AND (m.title LIKE ? OR m.description LIKE ?)'; array_push($args, '%' . $qText . '%', '%' . $qText . '%'); }
if ($subjectFilter !== '') { $where .= ' AND m.subject LIKE ?'; $args[] = '%' . $subjectFilter . '%'; }
if ($levelFilter !== '') { $where .= ' AND m.level LIKE ?'; $args[] = '%' . $levelFilter . '%'; }
if ($languageFilter !== '') { $where .= ' AND m.language=?'; $args[] = $languageFilter; }
$modules = all("SELECT m.*, u.name author_name, p.id progress_id, p.downloaded_at, p.completed_at, p.certificate_no
    FROM training_modules m
    JOIN platform_users u ON u.id=m.author_id
    LEFT JOIN training_module_progress p ON p.module_id=m.id AND p.user_id=?
    WHERE $where ORDER BY m.created_at DESC LIMIT 60", array_merge([$uid], $args));
$completedCount = (int)val('SELECT COUNT(*) FROM training_module_progress WHERE user_id=? AND completed_at IS NOT NULL', [$uid]);

connect_layout_start(t('Teacher training'));
echo '<div class="cx-section-head"><div><h1 class="cx-page-title mb-1">' . e(t('Teacher training')) . '</h1><p class="text-muted mb-0">' . e(t('Short, practical learning modules you can download and complete at your own pace.')) . '</p></div><span class="chip"><i class="bi bi-award me-1"></i>' . $completedCount . ' ' . e(t('completed')) . '</span></div>';
echo '<div class="cx-card p-3 mb-3 d-flex flex-wrap align-items-center gap-3"><span class="cx-ic" style="--c:#0891B2"><i class="bi bi-people-fill"></i></span><div class="flex-grow-1"><strong>' . e(t('Learn with a subject or level group')) . '</strong><div class="small text-muted">' . e(t('Join a mentoring circle to exchange classroom practices with other teachers.')) . '</div></div><a class="btn btn-primary" href="' . e(url('connect/groups', ['tab' => 'discover', 'purpose' => 'mentorship'])) . '">' . e(t('Explore mentoring circles')) . '</a></div>';
echo '<div class="row g-3"><div class="col-lg-8"><form class="cx-card p-3 mb-3" action="index.php"><input type="hidden" name="r" value="connect/training"><div class="row g-2"><div class="col-md-5"><label class="visually-hidden" for="tq">' . e(t('Search training modules')) . '</label><input id="tq" class="form-control" name="q" value="' . e($qText) . '" placeholder="' . e(t('Search training modules')) . '"></div><div class="col-md-3"><input class="form-control" name="subject" value="' . e($subjectFilter) . '" placeholder="' . e(t('Subject')) . '"></div><div class="col-md-2"><input class="form-control" name="level" value="' . e($levelFilter) . '" placeholder="' . e(t('Level')) . '"></div><div class="col-md-2"><button class="btn btn-primary w-100">' . e(t('Search')) . '</button></div><div class="col-12"><select class="form-select form-select-sm" name="language">' . sel(array_map('t', $languages), $languageFilter, true, t('Any language')) . '</select></div></div></form><div class="row g-3">';
foreach ($modules as $module) {
    echo '<div class="col-md-6"><article class="cx-card p-3 h-100 d-flex flex-column"><div class="d-flex flex-wrap gap-2 mb-2"><span class="chip">' . e($module['subject']) . '</span><span class="chip">' . e($module['level']) . '</span><span class="chip">' . (int)$module['duration_minutes'] . ' ' . e(t('minutes')) . '</span></div><h2 class="h5">' . e($module['title']) . '</h2><p class="small text-muted" style="white-space:pre-wrap">' . e(mb_strimwidth($module['description'], 0, 420, '…')) . '</p><div class="small text-muted mb-3">' . e(t('Shared by :name', ['name' => $module['author_name']])) . ' · ' . e(t($languages[$module['language']] ?? $module['language'])) . '</div><div class="mt-auto d-flex flex-wrap gap-2"><a class="btn btn-sm btn-primary" href="' . e(url('connect/training', ['a' => 'download', 'id' => $module['id']])) . '"><i class="bi bi-download me-1"></i>' . e(t('Download PDF')) . '</a>';
    if ($module['completed_at']) echo '<a class="btn btn-sm btn-outline-success" href="' . e(url('connect/training', ['a' => 'certificate', 'id' => $module['progress_id']])) . '"><i class="bi bi-award me-1"></i>' . e(t('My attestation')) . '</a>';
    elseif ($module['downloaded_at']) echo '<form method="post" action="' . e(url('connect/training', ['a' => 'complete'])) . '">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$module['id'] . '"><button class="btn btn-sm btn-outline-primary"><i class="bi bi-check2-circle me-1"></i>' . e(t('Mark as completed')) . '</button></form>';
    echo '</div></article></div>';
}
if (!$modules) echo '<div class="col-12"><div class="cx-card p-3">' . empty_state(t('No training modules match your search yet.'), 'journal-bookmark') . '</div></div>';
echo '</div></div><div class="col-lg-4"><form method="post" enctype="multipart/form-data" action="' . e(url('connect/training', ['a' => 'create'])) . '" class="cx-card p-3">' . csrf_field() . '<h2 class="h5">' . e(t('Share a short training module')) . '</h2><p class="small text-muted">' . e(t('Upload a practical PDF (5–180 minutes). Teachers can download it and record their completion.')) . '</p><input class="form-control mb-2" name="title" maxlength="200" required placeholder="' . e(t('Module title')) . '"><textarea class="form-control mb-2" name="description" rows="4" maxlength="5000" required placeholder="' . e(t('What will teachers learn or practise?')) . '"></textarea><div class="d-flex gap-2 mb-2"><input class="form-control" name="subject" maxlength="80" required placeholder="' . e(t('Subject')) . '"><input class="form-control" name="level" maxlength="80" required placeholder="' . e(t('Level')) . '"></div><div class="d-flex gap-2 mb-2"><input class="form-control" type="number" name="duration_minutes" min="5" max="180" value="20" required aria-label="' . e(t('Minutes')) . '"><select class="form-select" name="language">' . sel(array_map('t', $languages), 'fr', false) . '</select></div><label class="form-label small" for="tmfile">' . e(t('Downloadable PDF module')) . '</label><input class="form-control mb-2" type="file" id="tmfile" name="file" accept="application/pdf,.pdf" required><div class="form-check small mb-3"><input class="form-check-input" type="checkbox" name="rights" value="1" id="trights" required><label class="form-check-label" for="trights">' . e(t('I created this module or have permission to share it.')) . '</label></div><button class="btn btn-primary w-100"><i class="bi bi-cloud-arrow-up me-1"></i>' . e(t('Publish training module')) . '</button></form></div></div>';
connect_layout_end();
