<?php
/**
 * One-time migration: feature pack (Nov 2026).
 * Push + SMS/WhatsApp alerts, two-step sign-in, official exams, conduct, meetings,
 * school operations (library, transport, canteen, inventory), Connect live chat/endorsements/mentoring.
 * Usage: php database/migrate_features_2026.php   (safe to run more than once)
 */
if (!function_exists('edv_migrate_features')) {
function edv_migrate_features(): void
{
$cols = fn(string $t) => array_column(all("SHOW COLUMNS FROM $t"), 'Field');
$add = function (string $table, string $col, string $def) use ($cols) { if (!in_array($col, $cols($table), true)) q("ALTER TABLE $table ADD COLUMN $col $def"); };
$T = fn(string $sql) => q($sql . ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

// ---- Alerts: push devices, WhatsApp channel, delivery details, school switches
$T("CREATE TABLE IF NOT EXISTS push_subscriptions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_kind ENUM('sms','platform') NULL,
    user_id INT NULL,
    kind ENUM('web','fcm') NOT NULL,
    endpoint TEXT NOT NULL,
    endpoint_hash CHAR(64) NOT NULL UNIQUE,
    p256dh VARCHAR(255) NULL,
    auth VARCHAR(255) NULL,
    app VARCHAR(20) NULL,
    user_agent VARCHAR(255) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_used_at DATETIME NULL,
    KEY ix_push_user (user_kind, user_id)
)");
$add('notification_preferences', 'whatsapp', 'TINYINT(1) NOT NULL DEFAULT 0 AFTER sms');
q("ALTER TABLE notification_outbox MODIFY channel ENUM('email','sms','whatsapp','push') NOT NULL");
q("ALTER TABLE notification_outbox MODIFY status ENUM('queued','sending','sent','failed','logged') NOT NULL DEFAULT 'queued'");
$add('notification_outbox', 'provider_ref', 'VARCHAR(120) NULL');
$add('notification_outbox', 'error', 'VARCHAR(255) NULL');
$add('notification_outbox', 'user_kind', "ENUM('sms','platform') NULL");
$add('notification_outbox', 'user_id', 'INT NULL');
$add('notification_outbox', 'link', 'VARCHAR(255) NULL');
$add('notification_outbox', 'attempts', 'TINYINT NOT NULL DEFAULT 0');
$add('notification_outbox', 'sent_at', 'DATETIME NULL');
if (!array_filter(all('SHOW INDEX FROM notification_outbox'), fn($i) => $i['Key_name'] === 'ix_outbox_status')) q('ALTER TABLE notification_outbox ADD KEY ix_outbox_status (status, id)');
$add('schools', 'alert_sms', 'TINYINT(1) NOT NULL DEFAULT 0');
$add('schools', 'alert_whatsapp', 'TINYINT(1) NOT NULL DEFAULT 0');

// ---- Two-step sign-in (TOTP authenticator apps)
$add('schools', 'require_2fa', 'TINYINT(1) NOT NULL DEFAULT 0');
foreach (['users', 'platform_users'] as $t) {
    $add($t, 'totp_secret', 'VARCHAR(64) NULL');
    $add($t, 'totp_enabled', 'TINYINT(1) NOT NULL DEFAULT 0');
    $add($t, 'totp_recovery', 'TEXT NULL');
}

// ---- Official exams (GCE, BEPC, Probatoire, BAC…)
$T("CREATE TABLE IF NOT EXISTS off_exams (
    id INT AUTO_INCREMENT PRIMARY KEY, school_id INT NOT NULL,
    name VARCHAR(160) NOT NULL, board VARCHAR(30) NOT NULL DEFAULT 'gce_ol', session_year SMALLINT NOT NULL,
    centre_name VARCHAR(160) NULL, centre_no VARCHAR(40) NULL, instructions TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY ix_offx (school_id)
)");
$T("CREATE TABLE IF NOT EXISTS off_candidates (
    id INT AUTO_INCREMENT PRIMARY KEY, school_id INT NOT NULL, off_exam_id INT NOT NULL, student_id INT NOT NULL,
    candidate_no VARCHAR(40) NULL, subjects TEXT NULL, room_id INT NULL, seat_no INT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_offc (off_exam_id, student_id), KEY ix_offc (school_id)
)");
$T("CREATE TABLE IF NOT EXISTS off_papers (
    id INT AUTO_INCREMENT PRIMARY KEY, school_id INT NOT NULL, off_exam_id INT NOT NULL, subject_id INT NULL,
    paper VARCHAR(160) NOT NULL, date DATE NOT NULL, start_time TIME NOT NULL, end_time TIME NOT NULL,
    KEY ix_offp (off_exam_id, date)
)");

// ---- Conduct and discipline
$T("CREATE TABLE IF NOT EXISTS conduct_incidents (
    id INT AUTO_INCREMENT PRIMARY KEY, school_id INT NOT NULL, student_id INT NOT NULL, date DATE NOT NULL,
    category VARCHAR(40) NOT NULL, severity ENUM('minor','moderate','serious') NOT NULL DEFAULT 'minor', points INT NOT NULL DEFAULT 1,
    description TEXT NULL, action_taken VARCHAR(255) NULL, reported_by INT NOT NULL, parent_notified TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY ix_ci (school_id, student_id, date)
)");

// ---- Parent–teacher meetings
$T("CREATE TABLE IF NOT EXISTS meeting_slots (
    id INT AUTO_INCREMENT PRIMARY KEY, school_id INT NOT NULL, teacher_id INT NOT NULL, starts_at DATETIME NOT NULL,
    duration_min SMALLINT NOT NULL DEFAULT 15, mode ENUM('in_person','online','phone') NOT NULL DEFAULT 'in_person',
    location VARCHAR(160) NULL, status ENUM('open','cancelled') NOT NULL DEFAULT 'open',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY ix_ms (school_id, teacher_id, starts_at)
)");
$T("CREATE TABLE IF NOT EXISTS meeting_bookings (
    id INT AUTO_INCREMENT PRIMARY KEY, school_id INT NOT NULL, slot_id INT NOT NULL, parent_id INT NOT NULL, student_id INT NOT NULL,
    note VARCHAR(500) NULL, status ENUM('booked','cancelled','done') NOT NULL DEFAULT 'booked', reminded TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY ix_mb (slot_id), KEY ix_mbp (school_id, parent_id)
)");

// ---- School operations
$T("CREATE TABLE IF NOT EXISTS library_books (
    id INT AUTO_INCREMENT PRIMARY KEY, school_id INT NOT NULL, title VARCHAR(200) NOT NULL, author VARCHAR(160) NULL, isbn VARCHAR(30) NULL,
    category VARCHAR(80) NULL, copies INT NOT NULL DEFAULT 1, shelf VARCHAR(40) NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY ix_lb (school_id, title)
)");
$T("CREATE TABLE IF NOT EXISTS library_loans (
    id INT AUTO_INCREMENT PRIMARY KEY, school_id INT NOT NULL, book_id INT NOT NULL, student_id INT NULL, user_id INT NULL,
    issued_at DATE NOT NULL, due_at DATE NOT NULL, returned_at DATE NULL, issued_by INT NOT NULL, reminded TINYINT(1) NOT NULL DEFAULT 0,
    KEY ix_ll (school_id, returned_at, due_at), KEY ix_llb (book_id)
)");
$T("CREATE TABLE IF NOT EXISTS transport_routes (
    id INT AUTO_INCREMENT PRIMARY KEY, school_id INT NOT NULL, name VARCHAR(120) NOT NULL, vehicle VARCHAR(80) NULL, driver_name VARCHAR(120) NULL,
    driver_phone VARCHAR(40) NULL, capacity INT NOT NULL DEFAULT 30, fee DECIMAL(12,2) NOT NULL DEFAULT 0, notes VARCHAR(255) NULL, KEY ix_tr (school_id)
)");
$T("CREATE TABLE IF NOT EXISTS transport_stops (
    id INT AUTO_INCREMENT PRIMARY KEY, school_id INT NOT NULL, route_id INT NOT NULL, name VARCHAR(120) NOT NULL,
    pickup_time TIME NULL, dropoff_time TIME NULL, sort INT NOT NULL DEFAULT 0, KEY ix_ts (route_id, sort)
)");
$T("CREATE TABLE IF NOT EXISTS transport_assignments (
    id INT AUTO_INCREMENT PRIMARY KEY, school_id INT NOT NULL, student_id INT NOT NULL, route_id INT NOT NULL, stop_id INT NULL,
    UNIQUE KEY uq_ta (school_id, student_id), KEY ix_ta (route_id)
)");
$T("CREATE TABLE IF NOT EXISTS canteen_menus (
    id INT AUTO_INCREMENT PRIMARY KEY, school_id INT NOT NULL, date DATE NOT NULL, meal ENUM('breakfast','lunch','snack') NOT NULL DEFAULT 'lunch',
    description VARCHAR(255) NOT NULL, price DECIMAL(12,2) NOT NULL DEFAULT 0, KEY ix_cm (school_id, date)
)");
$T("CREATE TABLE IF NOT EXISTS canteen_subscriptions (
    id INT AUTO_INCREMENT PRIMARY KEY, school_id INT NOT NULL, student_id INT NOT NULL, plan VARCHAR(80) NOT NULL,
    start_date DATE NOT NULL, end_date DATE NOT NULL, fee DECIMAL(12,2) NOT NULL DEFAULT 0, notes VARCHAR(255) NULL, KEY ix_cs (school_id, student_id)
)");
$T("CREATE TABLE IF NOT EXISTS inventory_items (
    id INT AUTO_INCREMENT PRIMARY KEY, school_id INT NOT NULL, name VARCHAR(160) NOT NULL, category VARCHAR(80) NULL, unit VARCHAR(20) NOT NULL DEFAULT 'pcs',
    quantity DECIMAL(12,2) NOT NULL DEFAULT 0, min_quantity DECIMAL(12,2) NOT NULL DEFAULT 0, location VARCHAR(120) NULL, notes VARCHAR(255) NULL, KEY ix_ii (school_id)
)");
$T("CREATE TABLE IF NOT EXISTS inventory_movements (
    id INT AUTO_INCREMENT PRIMARY KEY, school_id INT NOT NULL, item_id INT NOT NULL, type ENUM('in','out','adjust') NOT NULL,
    quantity DECIMAL(12,2) NOT NULL, note VARCHAR(255) NULL, user_id INT NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY ix_im (item_id, created_at)
)");

// ---- Connect: presence, endorsements, mentoring, job alerts
$add('platform_users', 'last_seen_at', 'DATETIME NULL');
$add('p_conversation_members', 'typing_at', 'DATETIME NULL');
$add('teacher_profiles', 'is_mentor', 'TINYINT(1) NOT NULL DEFAULT 0');
$add('teacher_profiles', 'mentor_topics', 'VARCHAR(255) NULL');
$T("CREATE TABLE IF NOT EXISTS skill_endorsements (
    item_id INT NOT NULL, endorser_id INT NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (item_id, endorser_id)
)");
$T("CREATE TABLE IF NOT EXISTS mentorships (
    id INT AUTO_INCREMENT PRIMARY KEY, mentor_id INT NOT NULL, mentee_id INT NOT NULL, message VARCHAR(500) NULL,
    status ENUM('pending','accepted','declined','ended') NOT NULL DEFAULT 'pending', created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    responded_at DATETIME NULL, UNIQUE KEY uq_mm (mentor_id, mentee_id)
)");

// ---- Fee instalment plans and moratoriums (signed payment commitments)
$T("CREATE TABLE IF NOT EXISTS fee_plans (
    id INT AUTO_INCREMENT PRIMARY KEY, school_id INT NOT NULL, plan_no VARCHAR(40) NOT NULL, student_id INT NOT NULL, guardian_id INT NULL,
    total INT NOT NULL, starts_at DATETIME NOT NULL, reason TEXT NULL,
    status ENUM('requested','active','completed','defaulted','declined','cancelled') NOT NULL DEFAULT 'requested',
    requested_by INT NULL, created_by INT NULL, decided_by INT NULL, decided_at DATETIME NULL, decision_note VARCHAR(500) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY ix_fp_student (student_id, status), UNIQUE KEY uq_fp_no (school_id, plan_no)
)");
$T("CREATE TABLE IF NOT EXISTS fee_plan_installments (
    id INT AUTO_INCREMENT PRIMARY KEY, school_id INT NOT NULL, plan_id INT NOT NULL, seq TINYINT NOT NULL, due_date DATE NOT NULL, amount INT NOT NULL,
    reminded_before TINYINT(1) NOT NULL DEFAULT 0, reminded_late TINYINT(1) NOT NULL DEFAULT 0, KEY ix_fpi_plan (plan_id, seq), KEY ix_fpi_due (due_date)
)");

// ---- Teachers: lesson swap requests (availability itself uses teacher_unavailability)
$T("CREATE TABLE IF NOT EXISTS lesson_swaps (
    id INT AUTO_INCREMENT PRIMARY KEY, school_id INT NOT NULL, date DATE NOT NULL, requester_id INT NOT NULL, entry_a INT NOT NULL,
    target_id INT NOT NULL, entry_b INT NOT NULL, note VARCHAR(500) NULL,
    status ENUM('pending','accepted','declined','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
    decided_by INT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NULL, KEY ix_ls_date (school_id, date)
)");
$add('schools', 'availability_self', 'TINYINT(1) NOT NULL DEFAULT 1');

// ---- Timetable from a teachers' sheet: lessons that lost a clash wait for the teacher to pick a proposed time
$T("CREATE TABLE IF NOT EXISTS tt_proposals (
    id INT AUTO_INCREMENT PRIMARY KEY, school_id INT NOT NULL, version_id INT NOT NULL, teacher_id INT NOT NULL, class_id INT NOT NULL, subject_id INT NOT NULL,
    len TINYINT NOT NULL DEFAULT 1, options TEXT NOT NULL, status ENUM('pending','accepted','declined') NOT NULL DEFAULT 'pending',
    chosen TEXT NULL, decided_by INT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, decided_at DATETIME NULL,
    KEY ix_ttp_version (version_id, status), KEY ix_ttp_teacher (teacher_id, status)
)");

// ---- USSD access for parents without smartphones
$add('users', 'ussd_pin', 'VARCHAR(255) NULL');
$add('users', 'ussd_fails', 'TINYINT NOT NULL DEFAULT 0');
$add('users', 'ussd_locked_until', 'DATETIME NULL');

// ---- Timetable realism: subject streams, streamed classes, Saturday classes, shared subjects
// Each sensible default is applied once, when its column is created, so a school's own later choices are never overwritten.
$fresh = fn(string $t, string $c) => !in_array($c, $cols($t), true);
if ($fresh('subjects', 'stream')) {
    $add('subjects', 'stream', "ENUM('general','arts','science','commercial','technical') NOT NULL DEFAULT 'general'");
    $byName = [
        'science' => ['biology', 'chemistry', 'physics', 'further mathematics', 'further maths', 'computer science', 'human biology', 'geology', 'biologie', 'chimie', 'physique', 'svt', 'informatique'],
        'arts' => ['literature in english', 'literature', 'history', 'geography', 'philosophy', 'religious studies', 'french literature', 'histoire', 'geographie', 'philosophie', 'litterature'],
        'commercial' => ['accounting', 'commerce', 'economics', 'business studies', 'book keeping', 'marketing', 'comptabilite', 'economie'],
        'technical' => ['technical drawing', 'woodwork', 'metalwork', 'electricity', 'building construction', 'food and nutrition', 'dessin technique'],
    ];
    foreach ($byName as $stream => $names) q('UPDATE subjects SET stream=? WHERE LOWER(name) IN (' . implode(',', array_fill(0, count($names), '?')) . ')', array_merge([$stream], $names));
}
if ($fresh('classes', 'split_streams')) {
    // Students choose arts, science (or commercial/technical) subjects from Form 4: those lessons run side by side
    $add('classes', 'split_streams', 'TINYINT(1) NOT NULL DEFAULT 0');
    q("UPDATE classes c LEFT JOIN levels l ON l.id=c.level_id SET c.split_streams=1 WHERE (l.name IN ('Form 4','Form 5') OR c.name LIKE 'Form 4%' OR c.name LIKE 'Form 5%') AND (c.stream IS NULL OR c.stream='')");
}
if ($fresh('classes', 'saturday')) {
    // Examination classes (Form 5, Upper Sixth) also have lessons on Saturday
    $add('classes', 'saturday', 'TINYINT(1) NOT NULL DEFAULT 0');
    q("UPDATE classes c LEFT JOIN levels l ON l.id=c.level_id SET c.saturday=1 WHERE l.name IN ('Form 5','Upper Sixth') OR c.name LIKE 'Form 5%' OR c.name LIKE 'Upper Sixth%' OR c.name LIKE 'Upper 6%' OR c.name LIKE 'U6%' OR c.name LIKE 'Terminale%'");
}
// Several teachers may share one subject in one class, each with their own number of periods and part
$add('teacher_assignments', 'periods', 'INT NULL');
$add('teacher_assignments', 'part', 'VARCHAR(80) NULL');

}
}

// Run directly: php database/migrate_features_2026.php   (the installer calls edv_migrate_features() itself)
if (PHP_SAPI === 'cli' && realpath($_SERVER['argv'][0] ?? '') === __FILE__) {
    require_once __DIR__ . '/../app/bootstrap.php';
    edv_migrate_features();
    echo "Feature pack ready.\n";
}
