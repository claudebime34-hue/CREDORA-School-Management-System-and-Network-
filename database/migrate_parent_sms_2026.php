<?php
/** One-time migration: parent SMS commands and webhook deduplication. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../app/bootstrap.php';

q("CREATE TABLE IF NOT EXISTS parent_sms_inbox (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    event_key CHAR(64) NOT NULL UNIQUE,
    sender_hash CHAR(64) NOT NULL,
    school_id INT NULL,
    command VARCHAR(30) NULL,
    status ENUM('processed','ignored','throttled') NOT NULL DEFAULT 'ignored',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY ix_parent_sms_rate (sender_hash, created_at),
    KEY ix_parent_sms_school (school_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

echo "Parent SMS commands ready.\n";
