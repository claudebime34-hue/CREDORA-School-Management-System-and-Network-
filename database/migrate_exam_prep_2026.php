<?php
/** One-time migration: parent exam preparation checklist and progress. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../app/bootstrap.php';

q("CREATE TABLE IF NOT EXISTS exam_prep_progress (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    school_id INT NOT NULL,
    off_exam_id INT NOT NULL,
    off_paper_id INT NOT NULL,
    student_id INT NOT NULL,
    step_key ENUM('review','practice','correct') NOT NULL,
    completed_by INT NOT NULL,
    completed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_exam_prep_step (student_id, off_paper_id, step_key),
    KEY ix_exam_prep_student (school_id, student_id, off_exam_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

q("CREATE TABLE IF NOT EXISTS exam_prep_quizzes (
    id INT AUTO_INCREMENT PRIMARY KEY,
    school_id INT NOT NULL,
    author_id INT NOT NULL,
    target_exam ENUM('gce_ol','gce_al','bepc','probatoire','bac','primary','mock') NOT NULL DEFAULT 'mock',
    class_id INT NOT NULL,
    subject_id INT NOT NULL,
    kind ENUM('quiz','paper') NOT NULL DEFAULT 'quiz',
    title VARCHAR(200) NOT NULL,
    topic VARCHAR(160) NOT NULL,
    instructions TEXT NULL,
    curriculum_ref VARCHAR(200) NULL,
    curriculum_url VARCHAR(500) NULL,
    textbook_ref VARCHAR(200) NULL,
    textbook_url VARCHAR(500) NULL,
    questions_json MEDIUMTEXT NULL,
    paper_content MEDIUMTEXT NULL,
    file_path VARCHAR(255) NULL,
    max_score DECIMAL(6,2) NOT NULL DEFAULT 20,
    status ENUM('draft','published') NOT NULL DEFAULT 'draft',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY ix_epq_public (school_id, status, class_id, target_exam),
    KEY ix_epq_author (school_id, author_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

q("CREATE TABLE IF NOT EXISTS exam_prep_attempts (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    school_id INT NOT NULL,
    quiz_id INT NOT NULL,
    student_id INT NOT NULL,
    submitted_by INT NOT NULL,
    attempt_key CHAR(32) NOT NULL,
    status ENUM('auto_graded','needs_review','reviewed') NOT NULL DEFAULT 'auto_graded',
    answers_json MEDIUMTEXT NOT NULL,
    resource_snapshot_json MEDIUMTEXT NULL,
    topic_summary_json MEDIUMTEXT NULL,
    auto_score DECIMAL(6,2) NOT NULL DEFAULT 0,
    review_score DECIMAL(6,2) NULL,
    review_max DECIMAL(6,2) NOT NULL DEFAULT 0,
    max_score DECIMAL(6,2) NOT NULL DEFAULT 0,
    teacher_feedback TEXT NULL,
    reviewed_by INT NULL,
    reviewed_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_epa_attempt (student_id, quiz_id, attempt_key),
    KEY ix_epa_review (school_id, status, quiz_id),
    KEY ix_epa_student (school_id, student_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$attemptCols = array_column(all('SHOW COLUMNS FROM exam_prep_attempts'), 'Field');
if (!in_array('resource_snapshot_json', $attemptCols, true)) q('ALTER TABLE exam_prep_attempts ADD COLUMN resource_snapshot_json MEDIUMTEXT NULL AFTER answers_json');

echo "Exam preparation tables ready.\n";
