<?php
/** Add Connect self-paced teacher training and mentorship-circle metadata. */
require_once __DIR__ . '/../app/bootstrap.php';

$communityCols = array_column(all('SHOW COLUMNS FROM communities'), 'Field');
if (!in_array('purpose', $communityCols, true)) {
    q("ALTER TABLE communities ADD COLUMN purpose ENUM('community','mentorship') NOT NULL DEFAULT 'community' AFTER privacy");
}

q("CREATE TABLE IF NOT EXISTS training_modules (
    id INT AUTO_INCREMENT PRIMARY KEY,
    author_id INT NOT NULL,
    title VARCHAR(200) NOT NULL,
    description TEXT NOT NULL,
    subject VARCHAR(80) NOT NULL,
    level VARCHAR(80) NOT NULL,
    duration_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 20,
    language ENUM('fr','en','bilingual') NOT NULL DEFAULT 'fr',
    file_path VARCHAR(255) NOT NULL,
    file_mime VARCHAR(100) NULL,
    status ENUM('published','archived') NOT NULL DEFAULT 'published',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY ix_tm_status_subject (status, subject),
    KEY ix_tm_author (author_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

q("CREATE TABLE IF NOT EXISTS training_module_progress (
    id INT AUTO_INCREMENT PRIMARY KEY,
    module_id INT NOT NULL,
    user_id INT NOT NULL,
    downloaded_at DATETIME NULL,
    completed_at DATETIME NULL,
    certificate_no VARCHAR(60) NULL,
    UNIQUE KEY uq_tmp_module_user (module_id, user_id),
    KEY ix_tmp_user (user_id, completed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

echo "Teacher training ready.\n";
