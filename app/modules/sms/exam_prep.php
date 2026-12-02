<?php
/** Exam preparation resources, offline quizzes, paper practice and teacher review. */
require_sms();
$a = action();
$sid = sid();
$role = role();
$examTracks = ['gce_ol' => 'GCE O Level', 'gce_al' => 'GCE A Level', 'bepc' => 'BEPC', 'probatoire' => 'Probatoire', 'bac' => 'Baccalauréat', 'primary' => 'Primary / CEP', 'mock' => 'Mock exam'];

function ep_can_review(array $quiz): bool
{
    if (role() === 'admin') return true;
    return role() === 'teacher' && can('assignments.manage') && teacher_has((int)$quiz['class_id'], (int)$quiz['subject_id']);
}

function ep_can_edit(array $quiz): bool
{
    if (role() === 'admin') return true;
    return role() === 'teacher' && can('assignments.manage') && (int)$quiz['author_id'] === uid()
        && teacher_has((int)$quiz['class_id'], (int)$quiz['subject_id']);
}

function ep_safe_url(string $value): ?string
{
    $value = trim($value);
    if ($value === '') return null;
    if (strlen($value) > 500 || !filter_var($value, FILTER_VALIDATE_URL)) return null;
    $scheme = strtolower((string)parse_url($value, PHP_URL_SCHEME));
    return in_array($scheme, ['http', 'https'], true) ? $value : null;
}

function ep_sources_card(): string
{
    $minedub = 'https://www.minedub.cm/wp-content/uploads/2025/04/MANUELS-SCOLAIRE-2025-2026.pdf';
    $minesec = 'https://www.minesec.gov.cm/web/index.php/fr/systeme-educatif/offre-de-formation/sous-systeme-francophone';
    $minesecBooks = 'https://www.minesec.gov.cm/web/index.php/fr/systeme-educatif/manuels-scolaires';
    $gce = 'https://camgceb.org/examinations/';
    return '<div class="card shadow-sm mb-3"><div class="card-body"><h2 class="h6"><i class="bi bi-journal-bookmark text-primary"></i> ' . e(t('Official programmes and textbook references')) . '</h2><div class="row g-2 small">'
        . '<div class="col-lg-4"><strong>' . e(t('Nursery and primary')) . '</strong><div><a href="' . e($minedub) . '" target="_blank" rel="noopener">' . e(t('MINEDUB official textbooks list 2025–2026')) . '</a></div><span class="text-muted">' . e(t('This MINEDUB list applies to nursery and primary education.')) . '</span></div>'
        . '<div class="col-lg-4"><strong>' . e(t('Francophone secondary')) . '</strong><div><a href="' . e($minesec) . '" target="_blank" rel="noopener">' . e(t('MINESEC programmes and exam pathways')) . '</a></div><a href="' . e($minesecBooks) . '" target="_blank" rel="noopener">' . e(t('MINESEC textbook references')) . '</a></div>'
        . '<div class="col-lg-4"><strong>' . e(t('GCE')) . '</strong><div><a href="' . e($gce) . '" target="_blank" rel="noopener">' . e(t('Cameroon GCE Board syllabuses and exam information')) . '</a></div></div>'
        . '</div><div class="text-muted x-small mt-2">' . e(t('Teachers should check the linked issuing authority and select the edition currently in force before publishing a resource.')) . '</div></div></div>';
}

function ep_question_editor(array $q = []): string
{
    $choices = $q['choices'] ?? [];
    $letters = ['A', 'B', 'C', 'D'];
    $out = '<fieldset class="border rounded p-3 mb-2" data-question-row><div class="d-flex justify-content-between align-items-center mb-2"><strong>' . e(t('Question')) . '</strong><button type="button" class="btn btn-sm btn-outline-danger" data-remove-question>' . e(t('Remove')) . '</button></div>'
        . '<div class="row g-2"><div class="col-md-8"><label class="form-label small">' . e(t('Question text')) . '</label><textarea class="form-control" name="q_text[]" rows="2" required>' . e($q['prompt'] ?? '') . '</textarea></div>'
        . '<div class="col-md-4"><label class="form-label small">' . e(t('Topic / notion')) . '</label><input class="form-control" name="q_topic[]" value="' . e($q['topic'] ?? '') . '"><label class="form-label small mt-2">' . e(t('Question type')) . '</label><select class="form-select" name="q_type[]" data-question-type><option value="mcq"' . (($q['type'] ?? 'mcq') === 'mcq' ? ' selected' : '') . '>' . e(t('Multiple choice')) . '</option><option value="short"' . (($q['type'] ?? '') === 'short' ? ' selected' : '') . '>' . e(t('Written answer — teacher correction')) . '</option></select></div>'
        . '<div class="col-12' . (($q['type'] ?? 'mcq') === 'short' ? ' d-none' : '') . '" data-choices><div class="row g-2">';
    foreach ($letters as $letter) $out .= '<div class="col-md-3"><label class="form-label small">' . e(t('Choice :x', ['x' => $letter])) . '</label><input class="form-control" name="q_' . strtolower($letter) . '[]" value="' . e($choices[$letter] ?? '') . '"></div>';
    $out .= '<div class="col-md-3"><label class="form-label small">' . e(t('Correct choice')) . '</label><select class="form-select" name="q_correct[]">';
    foreach ($letters as $letter) $out .= '<option value="' . $letter . '"' . (($q['correct'] ?? 'A') === $letter ? ' selected' : '') . '>' . $letter . '</option>';
    $out .= '</select></div></div></div><div class="col-12"><label class="form-label small">' . e(t('Explanation / model answer')) . '</label><textarea class="form-control" name="q_model[]" rows="2">' . e($q['model'] ?? '') . '</textarea></div>'
        . '<div class="col-md-3"><label class="form-label small">' . e(t('Points')) . '</label><input class="form-control" type="number" name="q_points[]" min="0.5" max="20" step="0.5" value="' . e($q['points'] ?? 1) . '" required></div></div></fieldset>';
    return $out;
}

if (is_post()) {
    csrf_check();
    if ($a === 'save') {
        if (!in_array($role, ['teacher', 'admin'], true) || !can('assignments.manage')) abort(403);
        $id = int_in('id');
        $old = $id ? tfind('exam_prep_quizzes', $id) : null;
        if ($old && !ep_can_edit($old)) abort(403);
        $classId = int_in('class_id');
        $subjectId = int_in('subject_id');
        $targetExam = (string)post('target_exam');
        $kind = (string)post('kind');
        if (!isset($examTracks[$targetExam]) || !in_array($kind, ['quiz', 'paper'], true)
            || !val('SELECT 1 FROM classes WHERE id=? AND school_id=?', [$classId, $sid])
            || !val('SELECT 1 FROM subjects WHERE id=? AND school_id=?', [$subjectId, $sid])) {
            flash('error', t('Choose a valid class, subject and exam track.'));
            back();
        }
        if ($role === 'teacher' && !teacher_has($classId, $subjectId)) { flash('error', t('Choose one of your assigned classes and subjects.')); back(); }
        $title = mb_substr(trim((string)post('title')), 0, 200);
        $topic = mb_substr(trim((string)post('topic')), 0, 160);
        if ($title === '' || $topic === '') { flash('error', t('Enter a title and a topic.')); back(); }
        $questions = [];
        $maxScore = 0.0;
        if ($kind === 'quiz') {
            $texts = $_POST['q_text'] ?? [];
            if (!is_array($texts) || count($texts) < 1 || count($texts) > 30) { flash('error', t('A quiz needs between 1 and 30 questions.')); back(); }
            foreach ($texts as $i => $text) {
                $prompt = mb_substr(trim((string)$text), 0, 2000);
                if ($prompt === '') { flash('error', t('Every question needs text.')); back(); }
                $qType = (string)(($_POST['q_type'][$i] ?? 'mcq'));
                if (!in_array($qType, ['mcq', 'short'], true)) $qType = 'mcq';
                $points = max(0.5, min(20, (float)($_POST['q_points'][$i] ?? 1)));
                $q = ['id' => 'q' . ($i + 1), 'type' => $qType, 'prompt' => $prompt,
                    'topic' => mb_substr(trim((string)($_POST['q_topic'][$i] ?? '')) ?: $topic, 0, 160), 'points' => $points,
                    'model' => mb_substr(trim((string)($_POST['q_model'][$i] ?? '')), 0, 2000)];
                if ($qType === 'mcq') {
                    $choices = [];
                    foreach (['A', 'B', 'C', 'D'] as $letter) {
                        $choice = mb_substr(trim((string)($_POST['q_' . strtolower($letter)][$i] ?? '')), 0, 500);
                        if ($choice !== '') $choices[$letter] = $choice;
                    }
                    $correct = strtoupper((string)($_POST['q_correct'][$i] ?? 'A'));
                    if (count($choices) < 2 || !isset($choices[$correct])) { flash('error', t('Each multiple-choice question needs at least two choices and a correct choice.')); back(); }
                    $q['choices'] = $choices;
                    $q['correct'] = $correct;
                }
                $questions[] = $q;
                $maxScore += $points;
            }
        } else {
            $maxScore = max(1, min(100, (float)post('max_score', 20)));
        }
        $filePath = $old['file_path'] ?? null;
        try {
            if ($upload = handle_upload('file', 'exam-prep', ['pdf'])) $filePath = $upload['path'];
        } catch (RuntimeException $e) { flash('error', $e->getMessage()); back(); }
        $paperContent = mb_substr(trim((string)post('paper_content')), 0, 30000);
        if ($kind === 'paper' && $paperContent === '' && !$filePath) { flash('error', t('Add the practice paper text or attach a PDF.')); back(); }
        $textbookRef = mb_substr(trim((string)post('textbook_ref')), 0, 200);
        $textbookUrl = ep_safe_url((string)post('textbook_url'));
        if ($targetExam === 'primary' && !$textbookRef) $textbookRef = 'MINEDUB official textbooks list 2025–2026 (nursery and primary)';
        if ($targetExam === 'primary' && !$textbookUrl) $textbookUrl = 'https://www.minedub.cm/wp-content/uploads/2025/04/MANUELS-SCOLAIRE-2025-2026.pdf';
        $data = ['target_exam' => $targetExam, 'class_id' => $classId, 'subject_id' => $subjectId, 'kind' => $kind,
            'title' => $title, 'topic' => $topic, 'instructions' => mb_substr((string)post('instructions'), 0, 4000),
            'curriculum_ref' => mb_substr(trim((string)post('curriculum_ref')), 0, 200), 'curriculum_url' => ep_safe_url((string)post('curriculum_url')),
            'textbook_ref' => $textbookRef, 'textbook_url' => $textbookUrl,
            'questions_json' => $kind === 'quiz' ? json_encode($questions, JSON_UNESCAPED_UNICODE) : null,
            'paper_content' => $kind === 'paper' ? $paperContent : null, 'file_path' => $filePath,
            'max_score' => $maxScore, 'status' => post('status') === 'published' ? 'published' : 'draft'];
        if ($id) update('exam_prep_quizzes', $data, 'id=? AND school_id=?', [$id, $sid]);
        else $id = insert('exam_prep_quizzes', $data + ['school_id' => $sid, 'author_id' => uid()]);
        audit('exam_prep.resource_saved', 'exam_prep_quiz', $id, 'success', ['kind' => $kind, 'status' => $data['status']]);
        flash('success', t('Exam preparation resource saved.'));
        redirect(url('sms/exam_prep', ['a' => 'view', 'id' => $id]));
    }

    if ($a === 'submit') {
        if ($role !== 'parent') abort(403);
        $student = guard_student(int_in('student'));
        $quiz = tfind('exam_prep_quizzes', int_in('quiz'));
        if ($quiz['status'] !== 'published' || (int)$quiz['class_id'] !== (int)$student['class_id']) abort(404);
        $rawAnswers = $_POST['answers'] ?? [];
        if (!is_array($rawAnswers)) $rawAnswers = [];
        $questions = json_decode((string)$quiz['questions_json'], true) ?: [];
        $answers = [];
        $objectiveScore = 0.0;
        $reviewMax = 0.0;
        $objectiveTopics = [];
        $teacherTopics = [];
        if ($quiz['kind'] === 'paper') {
            $response = mb_substr(trim((string)($rawAnswers['paper_response'] ?? '')), 0, 30000);
            if ($response === '') { flash('error', t('Write your answer before submitting the practice paper.')); back(); }
            $answers['paper_response'] = $response;
            $reviewMax = (float)$quiz['max_score'];
            $teacherTopics[] = $quiz['topic'];
        } else {
            foreach ($questions as $q) {
                $answer = trim((string)($rawAnswers[$q['id']] ?? ''));
                $answers[$q['id']] = mb_substr($answer, 0, 3000);
                if ($q['type'] === 'mcq') {
                    if (strtoupper($answer) === $q['correct']) $objectiveScore += (float)$q['points'];
                    else $objectiveTopics[] = $q['topic'];
                } else {
                    $reviewMax += (float)$q['points'];
                    $teacherTopics[] = $q['topic'];
                }
            }
            if (!array_filter($answers, fn($v) => trim((string)$v) !== '')) { flash('error', t('Answer at least one question before submitting.')); back(); }
        }
        $key = strtolower((string)post('attempt_key'));
        if (!preg_match('/^[a-f0-9]{32}$/', $key)) $key = bin2hex(random_bytes(16));
        $summary = ['objective' => array_values(array_unique($objectiveTopics)), 'teacher_review' => array_values(array_unique($teacherTopics))];
        $status = $reviewMax > 0 ? 'needs_review' : 'auto_graded';
        $attempt = one('SELECT id, status FROM exam_prep_attempts WHERE school_id=? AND quiz_id=? AND student_id=? AND attempt_key=?', [$sid, $quiz['id'], $student['id'], $key]);
        $attemptData = ['submitted_by' => uid(), 'status' => $status, 'answers_json' => json_encode($answers, JSON_UNESCAPED_UNICODE),
            'resource_snapshot_json' => json_encode(['questions' => $questions, 'paper_content' => $quiz['paper_content'], 'file_path' => $quiz['file_path'], 'title' => $quiz['title'], 'topic' => $quiz['topic']], JSON_UNESCAPED_UNICODE),
            'topic_summary_json' => json_encode($summary, JSON_UNESCAPED_UNICODE), 'auto_score' => $objectiveScore,
            'review_score' => null, 'review_max' => $reviewMax, 'max_score' => (float)$quiz['max_score']];
        if (!$attempt) {
            $attemptId = insert('exam_prep_attempts', $attemptData + ['school_id' => $sid, 'quiz_id' => $quiz['id'], 'student_id' => $student['id'], 'attempt_key' => $key]);
            if ($status === 'needs_review' && (int)$quiz['author_id'] !== uid()) notify('sms', (int)$quiz['author_id'], t('Exam practice needs correction'), $quiz['title'] . ' · ' . $student['first_name'] . ' ' . $student['last_name'], url('sms/exam_prep', ['a' => 'attempts']));
        } else {
            $attemptId = (int)$attempt['id'];
            if ($attempt['status'] !== 'reviewed') update('exam_prep_attempts', $attemptData, 'id=? AND school_id=?', [$attemptId, $sid]);
        }
        audit('exam_prep.attempt_submitted', 'exam_prep_attempt', $attemptId, 'success', ['quiz' => $quiz['id'], 'student' => $student['id'], 'offline_sync' => !empty($_SERVER['HTTP_X_OFFLINE_SYNC'])]);
        if (!empty($_SERVER['HTTP_X_OFFLINE_SYNC'])) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => true, 'message' => t('Quiz answers synced.')], JSON_UNESCAPED_UNICODE);
            exit;
        }
        flash('success', t('Your answers were saved.'));
        redirect(url('sms/exam_prep', ['a' => 'result', 'id' => $attemptId, 'student' => $student['id']]));
    }

    if ($a === 'grade') {
        $attempt = one('SELECT * FROM exam_prep_attempts WHERE id=? AND school_id=?', [int_in('id'), $sid]);
        if (!$attempt) abort(404);
        $quiz = tfind('exam_prep_quizzes', (int)$attempt['quiz_id']);
        if (!ep_can_review($quiz)) abort(403);
        $score = max(0, min((float)$attempt['review_max'], (float)post('review_score')));
        $feedback = mb_substr(trim((string)post('teacher_feedback')), 0, 4000);
        $summary = json_decode((string)$attempt['topic_summary_json'], true) ?: ['objective' => [], 'teacher_review' => []];
        if ((float)$attempt['review_max'] > 0 && $score >= (float)$attempt['review_max']) $summary['teacher_review'] = [];
        update('exam_prep_attempts', ['status' => 'reviewed', 'review_score' => $score, 'teacher_feedback' => $feedback,
            'topic_summary_json' => json_encode($summary, JSON_UNESCAPED_UNICODE), 'reviewed_by' => uid(), 'reviewed_at' => date('Y-m-d H:i:s')], 'id=? AND school_id=?', [$attempt['id'], $sid]);
        audit('exam_prep.attempt_reviewed', 'exam_prep_attempt', $attempt['id'], 'success', ['review_score' => $score]);
        flash('success', t('Teacher correction saved.'));
        redirect(url('sms/exam_prep', ['a' => 'result', 'id' => $attempt['id'], 'student' => $attempt['student_id']]));
    }
}

if (in_array($a, ['quiz', 'paper', 'edit', 'view', 'result', 'review'], true)) {
    if (in_array($a, ['quiz', 'paper', 'edit', 'view'], true)) {
        $quiz = tfind('exam_prep_quizzes', int_in('id'));
        if (in_array($a, ['edit'], true) && !ep_can_edit($quiz)) abort(403);
        $student = null;
        if ($role === 'parent') {
            $student = guard_student(int_in('student') ?: (parent_child_ids()[0] ?? 0));
            if ($quiz['status'] !== 'published' || (int)$quiz['class_id'] !== (int)$student['class_id']) abort(404);
        } elseif (!in_array($role, ['teacher', 'admin'], true) || !ep_can_review($quiz)) abort(403);
        $questions = json_decode((string)$quiz['questions_json'], true) ?: [];
        if ($a === 'edit') {
            if ($quiz['kind'] === 'paper') $a = 'form';
            else $a = 'form';
        } elseif ($a === 'view' && $role !== 'parent') {
            $attempts = all('SELECT a.*, st.first_name, st.last_name FROM exam_prep_attempts a JOIN students st ON st.id=a.student_id WHERE a.quiz_id=? AND a.school_id=? ORDER BY a.created_at DESC LIMIT 100', [$quiz['id'], $sid]);
            sms_layout_start(t($quiz['kind'] === 'paper' ? 'Practice paper' : 'Quiz'), $quiz['title']);
            echo '<div class="card shadow-sm mb-3"><div class="card-body"><div class="small text-muted">' . e(t($examTracks[$quiz['target_exam']] ?? $quiz['target_exam'])) . ' · ' . e(t($quiz['topic'])) . '</div><p class="mb-2">' . e($quiz['instructions']) . '</p>' . ep_source_refs($quiz) . '<a class="btn btn-sm btn-outline-primary" href="' . e(url('sms/exam_prep', ['a' => 'edit', 'id' => $quiz['id']])) . '">' . e(t('Edit resource')) . '</a></div></div>';
            echo '<h2 class="h6">' . e(t('Learner attempts and corrections')) . '</h2><div class="list-group mb-3">';
            foreach ($attempts as $attempt) echo '<a class="list-group-item list-group-item-action d-flex justify-content-between" href="' . e(url('sms/exam_prep', ['a' => 'review', 'id' => $attempt['id']])) . '"><span>' . e($attempt['last_name'] . ' ' . $attempt['first_name']) . ' · ' . e(fdate($attempt['created_at'], true)) . '</span>' . badge($attempt['status']) . '</a>';
            if (!$attempts) echo '<div class="list-group-item text-muted">' . e(t('No attempts yet.')) . '</div>';
            echo '</div>';
            if ($quiz['kind'] === 'quiz') {
                echo '<div class="card shadow-sm"><div class="card-body">';
                foreach ($questions as $q) echo '<div class="border-bottom py-2"><strong>' . e($q['prompt']) . '</strong><div class="small text-muted">' . e($q['topic']) . ' · ' . e((string)$q['points']) . ' ' . e(t('points')) . '</div></div>';
                echo '</div></div>';
            } elseif ($quiz['paper_content']) echo '<div class="card shadow-sm"><div class="card-body" style="white-space:pre-wrap">' . e($quiz['paper_content']) . '</div></div>';
            sms_layout_end();
            exit;
        }
        if ($a === 'form') {
            $formQuiz = $quiz;
        } else {
            $formQuiz = $quiz;
            $isPaper = $quiz['kind'] === 'paper';
            sms_layout_start(t($isPaper ? 'Practice paper' : 'Exam preparation quiz'), $quiz['title']);
            echo '<div class="card shadow-sm mb-3"><div class="card-body"><div class="d-flex flex-wrap justify-content-between gap-2"><span class="chip">' . e(t($examTracks[$quiz['target_exam']] ?? $quiz['target_exam'])) . '</span><span class="small text-muted">' . e(t('Topic')) . ': ' . e(t($quiz['topic'])) . '</span></div>';
            if ($quiz['instructions']) echo '<p class="mt-2 mb-2">' . nl2br(e($quiz['instructions'])) . '</p>';
            echo ep_source_refs($quiz) . '</div></div>';
            if ($quiz['file_path']) echo '<div class="alert alert-info"><a href="' . e(file_url($quiz['file_path'])) . '"><i class="bi bi-download"></i> ' . e(t('Download practice paper (PDF)')) . '</a></div>';
            $attemptKey = bin2hex(random_bytes(16));
            $draftKey = 'exam-prep-' . ($isPaper ? 'paper' : 'quiz') . '-' . (int)$quiz['id'] . '-' . (int)$student['id'] . '-' . $attemptKey;
            echo '<form method="post" action="' . e(url('sms/exam_prep', ['a' => 'submit'])) . '" class="card shadow-sm" data-draft="' . e($draftKey) . '" data-offline-label="' . e($quiz['title']) . '" data-offline-msg="' . e(t('Saved on this device. Your answers will sync when the connection returns.')) . '">' . csrf_field() . '<input type="hidden" name="quiz" value="' . (int)$quiz['id'] . '"><input type="hidden" name="student" value="' . (int)$student['id'] . '"><input type="hidden" name="attempt_key" value="' . e($attemptKey) . '"><div class="card-body">';
            if ($isPaper) {
                if ($quiz['paper_content']) echo '<div class="border rounded bg-light p-3 mb-3" style="white-space:pre-wrap">' . e($quiz['paper_content']) . '</div>';
                echo '<label class="form-label" for="paper-answer">' . e(t('Write your solution for teacher correction')) . '</label><textarea id="paper-answer" class="form-control" name="answers[paper_response]" rows="10" required></textarea>';
            } else {
                foreach ($questions as $index => $q) {
                    echo '<fieldset class="border rounded p-3 mb-3"><legend class="float-none w-auto px-2 h6">' . e(t('Question :n', ['n' => $index + 1])) . ' · ' . e((string)$q['points']) . ' ' . e(t('points')) . '</legend><p class="mb-2">' . nl2br(e($q['prompt'])) . '</p><div class="small text-muted mb-2">' . e(t($q['topic'])) . '</div>';
                    if ($q['type'] === 'mcq') {
                        foreach ($q['choices'] as $letter => $choice) echo '<label class="d-flex gap-2 align-items-start border rounded p-2 mb-2"><input class="form-check-input mt-1" type="radio" name="answers[' . e($q['id']) . ']" value="' . e($letter) . '"><span><strong>' . e($letter) . '.</strong> ' . e($choice) . '</span></label>';
                    } else echo '<textarea class="form-control" name="answers[' . e($q['id']) . ']" rows="3" placeholder="' . e(t('Your answer')) . '"></textarea>';
                    echo '</fieldset>';
                }
            }
            echo '<button class="btn btn-primary"><i class="bi bi-send"></i> ' . e(t('Submit answers')) . '</button></div></form>';
            sms_layout_end();
            exit;
        }
    }
}

if (in_array($a, ['result', 'review'], true)) {
    $attempt = one('SELECT a.*, q.title, q.kind, q.topic, q.questions_json, q.paper_content, q.file_path, q.max_score quiz_max, q.class_id, q.subject_id, q.author_id, q.target_exam FROM exam_prep_attempts a JOIN exam_prep_quizzes q ON q.id=a.quiz_id AND q.school_id=a.school_id WHERE a.id=? AND a.school_id=?', [int_in('id'), $sid]);
    if (!$attempt) abort(404);
    $quiz = ['class_id' => $attempt['class_id'], 'subject_id' => $attempt['subject_id'], 'author_id' => $attempt['author_id']];
    if ($role === 'parent') {
        $student = guard_student(int_in('student'));
        if ((int)$attempt['student_id'] !== (int)$student['id']) abort(403);
        if ($a === 'review') abort(403);
    } elseif (!ep_can_review($quiz)) abort(403);
    $answers = json_decode((string)$attempt['answers_json'], true) ?: [];
    $summary = json_decode((string)$attempt['topic_summary_json'], true) ?: ['objective' => [], 'teacher_review' => []];
    $snapshot = json_decode((string)$attempt['resource_snapshot_json'], true) ?: [];
    $questions = $snapshot['questions'] ?? (json_decode((string)$attempt['questions_json'], true) ?: []);
    $attempt['paper_content'] = $snapshot['paper_content'] ?? $attempt['paper_content'];
    $attempt['file_path'] = $snapshot['file_path'] ?? $attempt['file_path'];
    $attempt['title'] = $snapshot['title'] ?? $attempt['title'];
    if ($a === 'review') {
        $student = one('SELECT first_name, last_name, class_id FROM students WHERE id=? AND school_id=?', [$attempt['student_id'], $sid]);
        sms_layout_start(t('Teacher correction'), $attempt['title'] . ' · ' . ($student['first_name'] ?? ''));
        echo '<div class="card shadow-sm mb-3"><div class="card-body"><div class="small text-muted">' . e(t('Automatic score')) . ': ' . e((string)$attempt['auto_score']) . ' / ' . e((string)$attempt['max_score']) . '</div>';
        if ($attempt['kind'] === 'paper') echo '<div class="border rounded bg-light p-3 mt-2" style="white-space:pre-wrap">' . e($attempt['paper_content']) . '</div><h3 class="h6 mt-3">' . e(t('Learner answer')) . '</h3><div style="white-space:pre-wrap">' . e($answers['paper_response'] ?? '') . '</div>';
        else foreach ($questions as $q) if ($q['type'] === 'short') echo '<div class="border rounded p-3 mb-2"><strong>' . e($q['prompt']) . '</strong><div class="small text-muted">' . e(t($q['topic'])) . ' · ' . e((string)$q['points']) . ' ' . e(t('points')) . '</div><div class="mt-2"><strong>' . e(t('Learner answer')) . ':</strong><div style="white-space:pre-wrap">' . e($answers[$q['id']] ?? '') . '</div></div>' . ($q['model'] ? '<div class="small mt-2"><strong>' . e(t('Model answer')) . ':</strong> ' . e($q['model']) . '</div>' : '') . '</div>';
        echo '</div></div><form method="post" action="' . e(url('sms/exam_prep', ['a' => 'grade'])) . '" class="card shadow-sm"><div class="card-body">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$attempt['id'] . '"><label class="form-label">' . e(t('Score for written answers')) . ' (' . e((string)$attempt['review_max']) . ' ' . e(t('points')) . ')</label><input class="form-control mb-3" type="number" step="0.5" min="0" max="' . e($attempt['review_max']) . '" name="review_score" value="' . e($attempt['review_score'] ?? '') . '" required><label class="form-label">' . e(t('Teacher correction and advice')) . '</label><textarea class="form-control mb-3" rows="5" name="teacher_feedback">' . e($attempt['teacher_feedback']) . '</textarea><button class="btn btn-primary">' . e(t('Save teacher correction')) . '</button></div></form>';
        sms_layout_end();
        exit;
    }
    sms_layout_start(t('Exam practice results'), $attempt['title']);
    if ($attempt['status'] === 'reviewed') $scoreText = ((float)$attempt['auto_score'] + (float)$attempt['review_score']) . ' / ' . $attempt['max_score'];
    else $scoreText = $attempt['auto_score'] . ' / ' . $attempt['max_score'] . ($attempt['status'] === 'needs_review' ? ' · ' . t('Written answers awaiting teacher correction') : '');
    echo '<div class="card shadow-sm mb-3"><div class="card-body"><div class="d-flex justify-content-between"><h2 class="h5">' . e(t('Score')) . '</h2><strong class="fs-5">' . e($scoreText) . '</strong></div>';
    if (in_array($attempt['status'], ['needs_review', 'reviewed'], true) && $attempt['review_max'] > 0) echo '<div class="small text-muted">' . e(t('Written part')) . ': ' . ($attempt['status'] === 'reviewed' ? e((string)$attempt['review_score']) : e(t('Awaiting correction'))) . ' / ' . e((string)$attempt['review_max']) . '</div>';
    if ($attempt['teacher_feedback']) echo '<div class="alert alert-info mt-3 mb-0"><strong>' . e(t('Teacher correction and advice')) . '</strong><div class="mt-1">' . nl2br(e($attempt['teacher_feedback'])) . '</div></div>';
    echo '</div></div>';
    $topics = array_values(array_unique(array_merge($summary['objective'] ?? [], $summary['teacher_review'] ?? [])));
    if ($topics) { echo '<div class="alert alert-warning"><strong>' . e(t('Notions to review')) . '</strong><div class="d-flex flex-wrap gap-2 mt-2">'; foreach ($topics as $topic) echo '<span class="badge text-bg-warning">' . e(t($topic)) . '</span>'; echo '</div></div>'; }
    if ($attempt['kind'] === 'paper') {
        echo '<div class="card shadow-sm mb-3"><div class="card-body"><h2 class="h6">' . e(t('Learner answer')) . '</h2>' . ($attempt['paper_content'] ? '<div class="border rounded bg-light p-3 mb-3" style="white-space:pre-wrap">' . e($attempt['paper_content']) . '</div>' : '') . ($attempt['file_path'] ? '<a href="' . e(file_url($attempt['file_path'])) . '">' . e(t('Download practice paper (PDF)')) . '</a>' : '') . '<div class="mt-2" style="white-space:pre-wrap">' . e($answers['paper_response'] ?? '') . '</div></div></div>';
    }
    if ($attempt['kind'] === 'quiz') foreach ($questions as $q) {
        $answer = (string)($answers[$q['id']] ?? '');
        echo '<div class="card shadow-sm mb-2"><div class="card-body"><strong>' . e($q['prompt']) . '</strong>';
        if ($q['type'] === 'mcq') echo '<div class="small mt-2">' . e(t('Your answer')) . ': ' . e($answer ?: '—') . ' · ' . ($answer === $q['correct'] ? '<span class="text-success">' . e(t('Correct')) . '</span>' : '<span class="text-danger">' . e(t('Review this answer')) . '</span>') . '</div><div class="small mt-1">' . e(t('Correct choice')) . ': ' . e($q['correct']) . '. ' . e($q['choices'][$q['correct']] ?? '') . '</div>';
        else echo '<div class="small mt-2" style="white-space:pre-wrap">' . e($answer ?: '—') . '</div>' . ($attempt['status'] === 'reviewed' && !empty($q['model']) ? '<div class="small mt-2"><strong>' . e(t('Model answer')) . ':</strong> ' . e($q['model']) . '</div>' : '');
        if (!empty($q['model']) && $q['type'] === 'mcq') echo '<div class="small text-muted mt-2">' . e($q['model']) . '</div>';
        echo '</div></div>';
    }
    echo '<a class="btn btn-sm btn-outline-primary mt-2" href="' . e(url('sms/exam_prep', ['student' => $attempt['student_id']])) . '">' . e(t('Back to exam preparation')) . '</a>';
    sms_layout_end();
    exit;
}

if (in_array($a, ['form', 'new'], true)) {
    if (!in_array($role, ['teacher', 'admin'], true) || !can('assignments.manage')) abort(403);
    $id = int_in('id');
    $quiz = $id ? tfind('exam_prep_quizzes', $id) : ['target_exam' => 'gce_ol', 'kind' => 'quiz', 'status' => 'draft', 'max_score' => 20];
    if ($id && !ep_can_edit($quiz)) abort(403);
    $classes = [];
    $subjects = [];
    if ($role === 'teacher') foreach (teacher_assignments() as $assignment) { $classes[$assignment['class_id']] = $assignment['class_name']; $subjects[$assignment['subject_id']] = $assignment['subject_name']; }
    else { $classes = pairs('SELECT id,name FROM classes WHERE school_id=? ORDER BY name', [$sid]); $subjects = pairs('SELECT id,name FROM subjects WHERE school_id=? ORDER BY name', [$sid]); }
    $questions = json_decode((string)($quiz['questions_json'] ?? ''), true) ?: [[]];
    $questionRows = '';
    foreach ($questions as $question) $questionRows .= ep_question_editor($question);
    sms_layout_start(t($id ? 'Edit exam preparation resource' : 'Create exam preparation resource'));
    ?>
    <form method="post" enctype="multipart/form-data" action="<?= e(url('sms/exam_prep', ['a' => 'save'])) ?>" class="card shadow-sm"><div class="card-body row g-3">
      <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$id ?>">
      <div class="col-md-3"><label class="form-label"><?= e(t('Exam track')) ?></label><select class="form-select" name="target_exam" id="target-exam"><?php foreach ($examTracks as $key => $label): ?><option value="<?= e($key) ?>"<?= ($quiz['target_exam'] ?? '') === $key ? ' selected' : '' ?>><?= e(t($label)) ?></option><?php endforeach; ?></select></div>
      <div class="col-md-3"><label class="form-label"><?= e(t('Class')) ?></label><select class="form-select" name="class_id" required><?= sel($classes, $quiz['class_id'] ?? '') ?></select></div>
      <div class="col-md-3"><label class="form-label"><?= e(t('Subject')) ?></label><select class="form-select" name="subject_id" required><?= sel($subjects, $quiz['subject_id'] ?? '') ?></select></div>
      <div class="col-md-3"><label class="form-label"><?= e(t('Resource type')) ?></label><select class="form-select" name="kind" id="resource-kind"><option value="quiz"<?= ($quiz['kind'] ?? 'quiz') === 'quiz' ? ' selected' : '' ?>><?= e(t('Quiz with answer key')) ?></option><option value="paper"<?= ($quiz['kind'] ?? '') === 'paper' ? ' selected' : '' ?>><?= e(t('Practice paper')) ?></option></select></div>
      <div class="col-md-8"><label class="form-label"><?= e(t('Title')) ?></label><input class="form-control" name="title" value="<?= e($quiz['title'] ?? '') ?>" required></div>
      <div class="col-md-4"><label class="form-label"><?= e(t('Topic / notion')) ?></label><input class="form-control" name="topic" value="<?= e($quiz['topic'] ?? '') ?>" required></div>
      <div class="col-12"><label class="form-label"><?= e(t('Instructions')) ?></label><textarea class="form-control" name="instructions" rows="2"><?= e($quiz['instructions'] ?? '') ?></textarea></div>
      <div class="col-12" id="quiz-builder"><div class="d-flex flex-wrap justify-content-between align-items-center mb-2"><h2 class="h6 mb-0"><?= e(t('Quiz questions')) ?></h2><button type="button" class="btn btn-sm btn-outline-primary" id="add-question"><i class="bi bi-plus-lg"></i> <?= e(t('Add a question')) ?></button></div><div id="question-list"><?= $questionRows ?></div></div>
      <div class="col-12" id="paper-builder"><label class="form-label"><?= e(t('Practice paper text')) ?></label><textarea class="form-control" name="paper_content" rows="10"><?= e($quiz['paper_content'] ?? '') ?></textarea><div class="small text-muted mt-1"><?= e(t('Or attach a PDF. Learners submit written solutions for teacher correction.')) ?></div><input class="form-control mt-2" type="file" name="file" accept="application/pdf,.pdf"><label class="form-label mt-2"><?= e(t('Maximum score')) ?></label><input class="form-control" style="max-width:180px" name="max_score" type="number" min="1" max="100" step="0.5" value="<?= e($quiz['max_score'] ?? 20) ?>"></div>
      <div class="col-md-6"><label class="form-label"><?= e(t('Curriculum / syllabus reference')) ?></label><input class="form-control" name="curriculum_ref" value="<?= e($quiz['curriculum_ref'] ?? '') ?>" placeholder="<?= e(t('Enter the programme title or section')) ?>"></div>
      <div class="col-md-6"><label class="form-label"><?= e(t('Curriculum source link')) ?></label><input class="form-control" type="url" name="curriculum_url" value="<?= e($quiz['curriculum_url'] ?? '') ?>" placeholder="https://"></div>
      <div class="col-md-6"><label class="form-label"><?= e(t('Textbook reference')) ?></label><input class="form-control" name="textbook_ref" id="textbook-ref" value="<?= e($quiz['textbook_ref'] ?? '') ?>"></div>
      <div class="col-md-6"><label class="form-label"><?= e(t('Textbook source link')) ?></label><input class="form-control" type="url" name="textbook_url" id="textbook-url" value="<?= e($quiz['textbook_url'] ?? '') ?>" placeholder="https://"></div>
      <div class="col-12 d-flex flex-wrap gap-3 align-items-center"><div class="form-check"><input class="form-check-input" type="checkbox" name="status" value="published" id="publish-resource"<?= ($quiz['status'] ?? '') === 'published' ? ' checked' : '' ?>><label class="form-check-label" for="publish-resource"><?= e(t('Publish for linked parents')) ?></label></div><button class="btn btn-primary"><?= e(t('Save resource')) ?></button></div>
    </div></form>
    <template id="question-template"><?= ep_question_editor([]) ?></template>
    <script>
    (function(){
      const kind=document.getElementById('resource-kind'), quiz=document.getElementById('quiz-builder'), paper=document.getElementById('paper-builder');
      function syncKind(){const isQuiz=kind.value==='quiz';quiz.classList.toggle('d-none',!isQuiz);paper.classList.toggle('d-none',isQuiz);}
      kind.addEventListener('change',syncKind);syncKind();
      document.getElementById('question-list').addEventListener('change',function(ev){if(ev.target.matches('[data-question-type]'))ev.target.closest('[data-question-row]').querySelector('[data-choices]').classList.toggle('d-none',ev.target.value!=='mcq');});
      document.getElementById('add-question').addEventListener('click',function(){const t=document.getElementById('question-template');document.getElementById('question-list').appendChild(t.content.cloneNode(true));});
      document.getElementById('question-list').addEventListener('click',function(ev){if(ev.target.closest('[data-remove-question]')){const rows=document.querySelectorAll('[data-question-row]');if(rows.length>1)ev.target.closest('[data-question-row]').remove();}});
      const track=document.getElementById('target-exam'), title=document.getElementById('textbook-ref'), link=document.getElementById('textbook-url');
      track.addEventListener('change',function(){if(track.value==='primary'&&!title.value){title.value='MINEDUB official textbooks list 2025–2026 (nursery and primary)';link.value='https://www.minedub.cm/wp-content/uploads/2025/04/MANUELS-SCOLAIRE-2025-2026.pdf';}});
    })();
    </script>
    <?php
    sms_layout_end();
    exit;
}

if ($role === 'parent') {
    $kids = parent_child_ids();
    $studentId = int_in('student') ?: ($kids[0] ?? 0);
    if (!$studentId) { sms_layout_start(t('Exam preparation')); echo empty_state(t('No verified children are linked to your account yet. Please contact the school.'), 'people'); sms_layout_end(); exit; }
    $student = guard_student($studentId);
    $student['class_name'] = (string)val('SELECT name FROM classes WHERE id=? AND school_id=?', [$student['class_id'], $sid]);
    $quizzes = all('SELECT q.*, c.name class_name, s.name subject_name, u.name teacher_name FROM exam_prep_quizzes q JOIN classes c ON c.id=q.class_id JOIN subjects s ON s.id=q.subject_id JOIN users u ON u.id=q.author_id WHERE q.school_id=? AND q.class_id=? AND q.status=? ORDER BY q.target_exam, s.name, q.topic, q.kind, q.title', [$sid, $student['class_id'], 'published']);
    $attemptRows = all('SELECT a.*, q.title, q.kind, q.topic, q.target_exam FROM exam_prep_attempts a JOIN exam_prep_quizzes q ON q.id=a.quiz_id WHERE a.school_id=? AND a.student_id=? ORDER BY a.created_at DESC LIMIT 40', [$sid, $student['id']]);
    $latest = [];
    foreach ($attemptRows as $attempt) if (!isset($latest[$attempt['quiz_id']])) $latest[$attempt['quiz_id']] = $attempt;
    sms_layout_start(t('Exam preparation'), $student['first_name'] . ' ' . $student['last_name'] . ' · ' . $student['class_name']);
    if (count($kids) > 1) {
        echo '<div class="btn-group btn-group-sm mb-3">';
        foreach ($kids as $kid) { $child = one('SELECT first_name FROM students WHERE id=? AND school_id=?', [$kid, $sid]); echo '<a class="btn ' . ($kid === $studentId ? 'btn-primary' : 'btn-light') . '" href="' . e(url('sms/exam_prep', ['student' => $kid])) . '">' . e($child['first_name'] ?? '') . '</a>'; }
        echo '</div>';
    }
    echo ep_sources_card();
    echo '<div class="d-flex justify-content-between align-items-center mb-2"><h2 class="h5 mb-0">' . e(t('Quizzes and practice papers')) . '</h2><span class="small text-muted">' . e(t('Resources for :class', ['class' => $student['class_name']])) . '</span></div>';
    if (!$quizzes) echo empty_state(t('No exam preparation resources have been published for this class yet.'), 'journal');
    foreach ($quizzes as $resource) {
        $last = $latest[$resource['id']] ?? null;
        $openUrl = url('sms/exam_prep', ['a' => $resource['kind'] === 'paper' ? 'paper' : 'quiz', 'id' => $resource['id'], 'student' => $student['id']]);
        echo '<article class="card shadow-sm mb-2"><div class="card-body"><div class="d-flex flex-wrap justify-content-between gap-2"><div><span class="chip">' . e(t($examTracks[$resource['target_exam']] ?? $resource['target_exam'])) . '</span> <span class="chip">' . e(t($resource['kind'] === 'paper' ? 'Practice paper' : 'Quiz')) . '</span><h3 class="h6 mt-2 mb-1">' . e($resource['title']) . '</h3><div class="small text-muted">' . e(t($resource['subject_name'])) . ' · ' . e(t($resource['topic'])) . ' · ' . e($resource['teacher_name']) . '</div></div>';
        if ($last) echo '<div class="small text-end">' . e(t($last['status'] === 'needs_review' ? 'Awaiting teacher correction' : ($last['status'] === 'reviewed' ? 'Teacher corrected' : 'Latest attempt'))) . '<div>' . e($last['status'] === 'reviewed' ? (string)((float)$last['auto_score'] + (float)$last['review_score']) : (string)$last['auto_score']) . ' / ' . e((string)$last['max_score']) . '</div></div>';
        echo '</div>';
        if (!empty($resource['curriculum_ref'])) echo '<div class="small mt-2">' . e(t('Programme')) . ': ' . e($resource['curriculum_ref']) . (!empty($resource['curriculum_url']) ? ' · <a href="' . e($resource['curriculum_url']) . '" target="_blank" rel="noopener">' . e(t('Open source')) . '</a>' : '') . '</div>';
        if (!empty($resource['textbook_ref'])) echo '<div class="small">' . e(t('Textbook')) . ': ' . e($resource['textbook_ref']) . (!empty($resource['textbook_url']) ? ' · <a href="' . e($resource['textbook_url']) . '" target="_blank" rel="noopener">' . e(t('Open source')) . '</a>' : '') . '</div>';
        $topics = $last ? json_decode((string)$last['topic_summary_json'], true) : null;
        $needs = $topics ? array_values(array_unique(array_merge($topics['objective'] ?? [], $topics['teacher_review'] ?? []))) : [];
        if ($needs) echo '<div class="small text-warning-emphasis mt-2"><strong>' . e(t('Notions to review')) . ':</strong> ' . e(implode(', ', array_map('t', $needs))) . '</div>';
        $offlineUrls = [$openUrl];
        if ($resource['file_path']) $offlineUrls[] = file_url($resource['file_path']);
        echo '<div class="d-flex flex-wrap gap-2 mt-3"><a class="btn btn-sm btn-primary" href="' . e($openUrl) . '">' . e(t($resource['kind'] === 'paper' ? 'Open practice paper' : 'Start quiz')) . '</a><button type="button" class="btn btn-sm btn-outline-primary" data-prefetch-offline="' . e(json_encode($offlineUrls)) . '" data-done="' . e(t('Ready offline')) . '"><i class="bi bi-cloud-download"></i> ' . e(t('Prepare for offline')) . '</button>';
        if ($last) echo '<a class="btn btn-sm btn-outline-secondary" href="' . e(url('sms/exam_prep', ['a' => 'result', 'id' => $last['id'], 'student' => $student['id']])) . '">' . e(t('View correction and progress')) . '</a>';
        echo '</div></div></article>';
    }
    echo '<div class="card shadow-sm mt-3"><div class="card-body"><h2 class="h6">' . e(t('Upcoming official exam papers')) . '</h2>';
    $papers = all('SELECT oc.subjects, x.name exam_name, x.board, x.session_year, p.subject_id, p.paper, p.date, p.start_time, p.end_time, s.name subject_name FROM off_candidates oc JOIN off_exams x ON x.id=oc.off_exam_id AND x.school_id=oc.school_id JOIN off_papers p ON p.off_exam_id=x.id AND p.school_id=x.school_id LEFT JOIN subjects s ON s.id=p.subject_id AND s.school_id=p.school_id WHERE oc.student_id=? AND oc.school_id=? AND p.date>=CURDATE() ORDER BY p.date, p.start_time LIMIT 20', [$student['id'], $sid]);
    $papers = array_values(array_filter($papers, function ($paper) {
        if (!$paper['subject_id']) return true;
        $mine = array_map('intval', json_decode((string)$paper['subjects'], true) ?: []);
        return in_array((int)$paper['subject_id'], $mine, true);
    }));
    if (!$papers) echo '<div class="small text-muted">' . e(t('No future exam timetable has been entered yet.')) . '</div>';
    foreach ($papers as $paper) echo '<div class="small border-top py-2"><strong>' . e($paper['exam_name']) . '</strong> · ' . e(t($paper['subject_name'] ?: $paper['paper'])) . ' · ' . e(fdate($paper['date'])) . ' · ' . e(substr($paper['start_time'], 0, 5) . '–' . substr($paper['end_time'], 0, 5)) . '</div>';
    echo '</div></div>';
    sms_layout_end();
    exit;
}

if (!in_array($role, ['teacher', 'admin'], true)) abort(403);
$resources = all('SELECT q.*, c.name class_name, s.name subject_name, (SELECT COUNT(*) FROM exam_prep_attempts a WHERE a.quiz_id=q.id AND a.school_id=q.school_id AND a.status=?) pending_reviews FROM exam_prep_quizzes q JOIN classes c ON c.id=q.class_id JOIN subjects s ON s.id=q.subject_id WHERE q.school_id=? ORDER BY q.created_at DESC LIMIT 200', ['needs_review', $sid]);
$resources = array_values(array_filter($resources, fn($q) => ep_can_review($q)));
$pendingAttempts = all('SELECT a.id attempt_id, a.created_at, a.auto_score, a.max_score, a.status, q.title, q.class_id, q.subject_id, s.first_name, s.last_name FROM exam_prep_attempts a JOIN exam_prep_quizzes q ON q.id=a.quiz_id JOIN students s ON s.id=a.student_id WHERE a.school_id=? AND a.status=? ORDER BY a.created_at DESC LIMIT 100', [$sid, 'needs_review']);
$pendingAttempts = array_values(array_filter($pendingAttempts, function ($a) use ($role) { return $role === 'admin' || teacher_has((int)$a['class_id'], (int)$a['subject_id']); }));
sms_layout_start(t('Exam preparation workspace'));
echo ep_sources_card();
if (can('assignments.manage')) echo '<div class="d-flex justify-content-end mb-3"><a class="btn btn-primary" href="' . e(url('sms/exam_prep', ['a' => 'new'])) . '"><i class="bi bi-plus-lg"></i> ' . e(t('Create quiz or practice paper')) . '</a></div>';
echo '<div class="row g-3"><div class="col-lg-7"><h2 class="h5">' . e(t('My preparation resources')) . '</h2><div class="list-group">';
foreach ($resources as $resource) echo '<a class="list-group-item list-group-item-action d-flex justify-content-between" href="' . e(url('sms/exam_prep', ['a' => 'view', 'id' => $resource['id']])) . '"><span><strong>' . e($resource['title']) . '</strong><div class="small text-muted">' . e(t($examTracks[$resource['target_exam']] ?? $resource['target_exam'])) . ' · ' . e($resource['class_name']) . ' · ' . e(t($resource['subject_name'])) . ' · ' . e(t($resource['topic'])) . '</div></span><span>' . badge($resource['status']) . ($resource['pending_reviews'] ? ' <span class="badge text-bg-warning">' . (int)$resource['pending_reviews'] . ' ' . e(t('To correct')) . '</span>' : '') . '</span></a>';
if (!$resources) echo '<div class="list-group-item">' . empty_state(t('Create a quiz or paper, link it to a topic and publish it for parents.')) . '</div>';
echo '</div></div><div class="col-lg-5"><h2 class="h5">' . e(t('Waiting for teacher correction')) . '</h2><div class="list-group">';
foreach ($pendingAttempts as $attempt) echo '<a class="list-group-item list-group-item-action d-flex justify-content-between" href="' . e(url('sms/exam_prep', ['a' => 'review', 'id' => $attempt['attempt_id']])) . '"><span><strong>' . e($attempt['last_name'] . ' ' . $attempt['first_name']) . '</strong><div class="small text-muted">' . e($attempt['title']) . ' · ' . e(fdate($attempt['created_at'], true)) . '</div></span><span class="badge text-bg-warning">' . e(t('To correct')) . '</span></a>';
if (!$pendingAttempts) echo '<div class="list-group-item small text-muted">' . e(t('No learner answers are waiting for correction.')) . '</div>';
echo '</div></div></div>';
sms_layout_end();

function ep_source_refs(array $quiz): string
{
    $html = '';
    foreach ([['curriculum_ref', 'curriculum_url', 'Programme'], ['textbook_ref', 'textbook_url', 'Textbook']] as [$label, $urlField, $heading]) {
        if (!empty($quiz[$label])) $html .= '<div class="small">' . e(t($heading)) . ': ' . e($quiz[$label]) . (!empty($quiz[$urlField]) ? ' · <a href="' . e($quiz[$urlField]) . '" target="_blank" rel="noopener">' . e(t('Open source')) . '</a>' : '') . '</div>';
    }
    return $html;
}
