-- =====================================================================
-- CREDORA — Smarter Schools. Better Management
-- Full database schema (MySQL 8 / MariaDB 10.6+)
-- A CodeRoot Technologies product · Engineered by Bime Claude & 3T Tech
-- Requirement references: SRS v2.0 Section 11 (data domains)
-- =====================================================================
SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ---------------------------------------------------------------------
-- Commercial plans (Section 17)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS plans (
  id INT AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(40) NOT NULL UNIQUE,
  name VARCHAR(80) NOT NULL,
  kind ENUM('school','teacher') NOT NULL,
  price INT NOT NULL DEFAULT 0,            -- school: XAF/student/yr; teacher: XAF/month
  price_year INT NOT NULL DEFAULT 0,       -- teacher yearly price
  min_annual INT NOT NULL DEFAULT 0,
  onboarding_fee INT NOT NULL DEFAULT 0,
  ai_credits INT NOT NULL DEFAULT 0,       -- school: per year; teacher: per month (-1 = fair-use unlimited)
  features TEXT,                            -- comma separated feature flags
  sort INT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Tenant / identity (SMS)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS schools (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(160) NOT NULL,
  code VARCHAR(30) NOT NULL UNIQUE,
  logo VARCHAR(255) NULL,
  motto VARCHAR(200) NULL,
  address VARCHAR(255) NULL,
  city VARCHAR(80) NULL,
  phone VARCHAR(40) NULL,
  email VARCHAR(120) NULL,
  website VARCHAR(160) NULL,
  currency VARCHAR(8) NOT NULL DEFAULT 'XAF',
  language ENUM('en','fr') NOT NULL DEFAULT 'en',
  timezone VARCHAR(60) NOT NULL DEFAULT 'Africa/Douala',
  subsystem ENUM('anglophone','francophone','bilingual') NOT NULL DEFAULT 'anglophone',
  mark_max DECIMAL(6,2) NOT NULL DEFAULT 20,
  pass_mark DECIMAL(6,2) NOT NULL DEFAULT 10,
  school_days VARCHAR(20) NOT NULL DEFAULT '1,2,3,4,5',
  admission_format VARCHAR(60) NOT NULL DEFAULT '{CODE}/{YEAR}/{SEQ}',
  receipt_prefix VARCHAR(12) NOT NULL DEFAULT 'RCP',
  invoice_prefix VARCHAR(12) NOT NULL DEFAULT 'INV',
  primary_color VARCHAR(10) NOT NULL DEFAULT '#3B3FD8',
  plan_code VARCHAR(40) NOT NULL DEFAULT 'essential',
  payroll_enabled TINYINT(1) NOT NULL DEFAULT 0,
  sso_enabled TINYINT(1) NOT NULL DEFAULT 1,
  sso_secret VARCHAR(128) NULL,
  ai_credits_used INT NOT NULL DEFAULT 0,
  status ENUM('active','suspended','trial') NOT NULL DEFAULT 'active',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS users (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NOT NULL,
  name VARCHAR(160) NOT NULL,
  email VARCHAR(160) NOT NULL,
  phone VARCHAR(40) NULL,
  password_hash VARCHAR(255) NOT NULL,
  language ENUM('en','fr') NULL,
  status ENUM('active','suspended') NOT NULL DEFAULT 'active',
  session_epoch INT NOT NULL DEFAULT 0,
  failed_logins INT NOT NULL DEFAULT 0,
  locked_until DATETIME NULL,
  last_login DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_user_school_email (school_id, email),
  KEY idx_users_email (email),
  CONSTRAINT fk_users_school FOREIGN KEY (school_id) REFERENCES schools(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS user_roles (
  user_id INT NOT NULL,
  role ENUM('admin','owner','finance','parent','teacher') NOT NULL,
  PRIMARY KEY (user_id, role),
  CONSTRAINT fk_ur_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS user_permissions (
  user_id INT NOT NULL,
  perm VARCHAR(60) NOT NULL,
  granted_by INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, perm),
  CONSTRAINT fk_up_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS password_resets (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_kind ENUM('sms','platform') NOT NULL,
  user_id INT NOT NULL,
  token_hash CHAR(64) NOT NULL,
  expires_at DATETIME NOT NULL,
  used_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_pr_token (token_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS login_attempts (
  id INT AUTO_INCREMENT PRIMARY KEY,
  ident VARCHAR(160) NOT NULL,
  ip VARCHAR(45) NOT NULL,
  success TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_la (ident, created_at),
  KEY idx_la_ip (ip, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS audit_logs (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NULL,
  actor_kind ENUM('sms','platform','system','guest') NOT NULL DEFAULT 'sms',
  actor_id INT NULL,
  action VARCHAR(80) NOT NULL,
  target_type VARCHAR(60) NULL,
  target_id VARCHAR(60) NULL,
  outcome ENUM('success','denied','failure') NOT NULL DEFAULT 'success',
  details TEXT NULL,
  ip VARCHAR(45) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_audit_school (school_id, created_at),
  KEY idx_audit_action (action)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Academic structure
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS academic_years (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NOT NULL,
  name VARCHAR(40) NOT NULL,
  start_date DATE NOT NULL,
  end_date DATE NOT NULL,
  is_current TINYINT(1) NOT NULL DEFAULT 0,
  KEY idx_ay_school (school_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS terms (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NOT NULL,
  academic_year_id INT NOT NULL,
  name VARCHAR(40) NOT NULL,
  start_date DATE NOT NULL,
  end_date DATE NOT NULL,
  is_current TINYINT(1) NOT NULL DEFAULT 0,
  KEY idx_terms_school (school_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS levels (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NOT NULL,
  name VARCHAR(60) NOT NULL,
  sort INT NOT NULL DEFAULT 0,
  KEY idx_levels_school (school_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS rooms (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NOT NULL,
  name VARCHAR(60) NOT NULL,
  capacity INT NOT NULL DEFAULT 40,
  room_type VARCHAR(40) NOT NULL DEFAULT 'classroom',
  KEY idx_rooms_school (school_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS classes (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NOT NULL,
  level_id INT NULL,
  name VARCHAR(60) NOT NULL,
  stream VARCHAR(40) NULL,
  capacity INT NOT NULL DEFAULT 50,
  home_room_id INT NULL,
  class_master_id INT NULL,
  KEY idx_classes_school (school_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS subjects (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NOT NULL,
  name VARCHAR(80) NOT NULL,
  code VARCHAR(20) NULL,
  coefficient DECIMAL(4,1) NOT NULL DEFAULT 1,
  room_type VARCHAR(40) NOT NULL DEFAULT 'classroom',
  KEY idx_subjects_school (school_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS class_subjects (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NOT NULL,
  class_id INT NOT NULL,
  subject_id INT NOT NULL,
  periods_per_week INT NOT NULL DEFAULT 4,
  double_periods INT NOT NULL DEFAULT 0,
  coefficient DECIMAL(4,1) NULL,
  UNIQUE KEY uq_cs (class_id, subject_id),
  KEY idx_cs_school (school_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS periods (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NOT NULL,
  name VARCHAR(40) NOT NULL,
  start_time TIME NOT NULL,
  end_time TIME NOT NULL,
  sort INT NOT NULL DEFAULT 0,
  is_break TINYINT(1) NOT NULL DEFAULT 0,
  KEY idx_periods_school (school_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS calendar_events (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NOT NULL,
  title VARCHAR(160) NOT NULL,
  type ENUM('holiday','event','exam','meeting','notice') NOT NULL DEFAULT 'event',
  start_date DATE NOT NULL,
  end_date DATE NULL,
  audience ENUM('all','staff','parents','teachers') NOT NULL DEFAULT 'all',
  description TEXT NULL,
  created_by INT NULL,
  KEY idx_cal_school (school_id, start_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Students / guardians / admissions
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS students (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NOT NULL,
  admission_no VARCHAR(40) NOT NULL,
  first_name VARCHAR(80) NOT NULL,
  last_name VARCHAR(80) NOT NULL,
  gender ENUM('M','F') NULL,
  dob DATE NULL,
  place_of_birth VARCHAR(80) NULL,
  nationality VARCHAR(60) NULL,
  address VARCHAR(255) NULL,
  phone VARCHAR(40) NULL,
  class_id INT NULL,
  status ENUM('active','withdrawn','transferred','graduated','suspended') NOT NULL DEFAULT 'active',
  photo VARCHAR(255) NULL,
  emergency_contact VARCHAR(120) NULL,
  emergency_phone VARCHAR(40) NULL,
  medical_notes TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_adm (school_id, admission_no),
  KEY idx_students_class (school_id, class_id),
  KEY idx_students_name (school_id, last_name, first_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS student_guardians (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NOT NULL,
  student_id INT NOT NULL,
  user_id INT NOT NULL,
  relationship VARCHAR(40) NOT NULL DEFAULT 'Parent',
  is_primary TINYINT(1) NOT NULL DEFAULT 0,
  verified TINYINT(1) NOT NULL DEFAULT 0,
  verified_by INT NULL,
  verified_at DATETIME NULL,
  UNIQUE KEY uq_sg (student_id, user_id),
  KEY idx_sg_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS admissions (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NOT NULL,
  first_name VARCHAR(80) NOT NULL,
  last_name VARCHAR(80) NOT NULL,
  gender ENUM('M','F') NULL,
  dob DATE NULL,
  class_applied_id INT NULL,
  previous_school VARCHAR(160) NULL,
  guardian_name VARCHAR(160) NULL,
  guardian_phone VARCHAR(40) NULL,
  guardian_email VARCHAR(160) NULL,
  status ENUM('pending','under_review','approved','rejected','enrolled') NOT NULL DEFAULT 'pending',
  notes TEXT NULL,
  reviewed_by INT NULL,
  reviewed_at DATETIME NULL,
  student_id INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_adm_school (school_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS enrolments (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NOT NULL,
  student_id INT NOT NULL,
  academic_year_id INT NULL,
  from_class_id INT NULL,
  class_id INT NULL,
  action ENUM('enrol','promote','repeat','transfer','withdraw','graduate','reinstate','class_change') NOT NULL,
  notes VARCHAR(255) NULL,
  created_by INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_enr_student (student_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS documents (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NOT NULL,
  owner_type ENUM('student','staff','admission') NOT NULL,
  owner_id INT NOT NULL,
  title VARCHAR(160) NOT NULL,
  file_path VARCHAR(255) NOT NULL,
  mime VARCHAR(100) NULL,
  size INT NULL,
  uploaded_by INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_docs_owner (school_id, owner_type, owner_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Staff
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS staff_profiles (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NOT NULL,
  user_id INT NOT NULL,
  staff_no VARCHAR(30) NULL,
  position VARCHAR(80) NULL,
  department VARCHAR(80) NULL,
  qualifications TEXT NULL,
  specialties VARCHAR(255) NULL,
  employment_status ENUM('permanent','contract','part_time','volunteer','left') NOT NULL DEFAULT 'permanent',
  hire_date DATE NULL,
  base_salary INT NOT NULL DEFAULT 0,
  max_periods_day INT NOT NULL DEFAULT 6,
  address VARCHAR(255) NULL,
  UNIQUE KEY uq_staff_user (user_id),
  KEY idx_staff_school (school_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS teacher_assignments (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NOT NULL,
  teacher_id INT NOT NULL,
  class_id INT NOT NULL,
  subject_id INT NOT NULL,
  start_date DATE NOT NULL,
  end_date DATE NULL,
  created_by INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_ta (school_id, teacher_id),
  KEY idx_ta_class (school_id, class_id, subject_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS teacher_unavailability (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NOT NULL,
  teacher_id INT NOT NULL,
  day TINYINT NOT NULL,
  period_id INT NOT NULL,
  UNIQUE KEY uq_tu (teacher_id, day, period_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS leave_requests (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NOT NULL,
  user_id INT NOT NULL,
  start_date DATE NOT NULL,
  end_date DATE NOT NULL,
  reason VARCHAR(255) NOT NULL,
  status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  reviewed_by INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_lr (school_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS substitute_assignments (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NOT NULL,
  entry_id INT NOT NULL,
  date DATE NOT NULL,
  original_teacher_id INT NOT NULL,
  substitute_id INT NOT NULL,
  created_by INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Timetable (SMS-FR-030..038)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS timetable_versions (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NOT NULL,
  term_id INT NULL,
  name VARCHAR(120) NOT NULL,
  status ENUM('draft','published','archived') NOT NULL DEFAULT 'draft',
  solver VARCHAR(40) NULL,
  diagnostics MEDIUMTEXT NULL,
  hard_conflicts INT NOT NULL DEFAULT 0,
  soft_score INT NULL,
  created_by INT NULL,
  published_by INT NULL,
  published_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_tv (school_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS timetable_entries (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NOT NULL,
  version_id INT NOT NULL,
  class_id INT NOT NULL,
  subject_id INT NOT NULL,
  teacher_id INT NULL,
  room_id INT NULL,
  day TINYINT NOT NULL,
  period_id INT NOT NULL,
  locked TINYINT(1) NOT NULL DEFAULT 0,
  KEY idx_te (version_id, day, period_id),
  KEY idx_te_class (version_id, class_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS timetable_constraints (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NOT NULL,
  kind VARCHAR(40) NOT NULL,      -- teacher_max_day, subject_not_after, avoid_gaps, preferred_period ...
  params TEXT NOT NULL,           -- JSON
  hard TINYINT(1) NOT NULL DEFAULT 0,
  weight INT NOT NULL DEFAULT 1,
  note VARCHAR(255) NULL,
  source ENUM('admin','ai') NOT NULL DEFAULT 'admin',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS generation_runs (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NOT NULL,
  version_id INT NULL,
  solver VARCHAR(40) NOT NULL,
  status ENUM('ok','infeasible','error') NOT NULL,
  stats TEXT NULL,
  created_by INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Attendance
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS attendance_sessions (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NOT NULL,
  class_id INT NOT NULL,
  date DATE NOT NULL,
  period_id INT NOT NULL DEFAULT 0,
  subject_id INT NULL,
  taken_by INT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_as (school_id, class_id, date, period_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS attendance_records (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NOT NULL,
  session_id INT NOT NULL,
  student_id INT NOT NULL,
  status ENUM('present','absent','late','excused') NOT NULL DEFAULT 'present',
  note VARCHAR(255) NULL,
  updated_by INT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_ar (session_id, student_id),
  KEY idx_ar_student (student_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS absence_justifications (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NOT NULL,
  student_id INT NOT NULL,
  parent_id INT NOT NULL,
  date_from DATE NOT NULL,
  date_to DATE NOT NULL,
  reason TEXT NOT NULL,
  file_path VARCHAR(255) NULL,
  status ENUM('pending','accepted','rejected') NOT NULL DEFAULT 'pending',
  reviewed_by INT NULL,
  review_note VARCHAR(255) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_aj (school_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Learning
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS lesson_plans (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NOT NULL,
  teacher_id INT NOT NULL,
  class_id INT NULL,
  subject_id INT NULL,
  kind ENUM('lesson_plan','scheme_of_work','note','resource') NOT NULL DEFAULT 'lesson_plan',
  title VARCHAR(200) NOT NULL,
  week VARCHAR(30) NULL,
  objectives TEXT NULL,
  content MEDIUMTEXT NULL,
  file_path VARCHAR(255) NULL,
  share_with_parents TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_lp (school_id, teacher_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS assignments (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NOT NULL,
  teacher_id INT NOT NULL,
  class_id INT NOT NULL,
  subject_id INT NOT NULL,
  title VARCHAR(200) NOT NULL,
  instructions TEXT NULL,
  due_at DATETIME NOT NULL,
  max_score DECIMAL(6,2) NOT NULL DEFAULT 20,
  allow_late TINYINT(1) NOT NULL DEFAULT 1,
  file_path VARCHAR(255) NULL,
  visible_to_parents TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_asg (school_id, class_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS submissions (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NOT NULL,
  assignment_id INT NOT NULL,
  student_id INT NOT NULL,
  status ENUM('pending','submitted','late','graded','missing') NOT NULL DEFAULT 'pending',
  submitted_at DATETIME NULL,
  score DECIMAL(6,2) NULL,
  feedback TEXT NULL,
  graded_by INT NULL,
  graded_at DATETIME NULL,
  UNIQUE KEY uq_sub (assignment_id, student_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Assessment
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS assessment_types (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NOT NULL,
  name VARCHAR(80) NOT NULL,
  weight DECIMAL(5,2) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS grading_scales (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NOT NULL,
  min_score DECIMAL(6,2) NOT NULL,
  max_score DECIMAL(6,2) NOT NULL,
  grade VARCHAR(10) NOT NULL,
  remark VARCHAR(80) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS exams (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NOT NULL,
  term_id INT NOT NULL,
  assessment_type_id INT NULL,
  name VARCHAR(120) NOT NULL,
  max_mark DECIMAL(6,2) NOT NULL DEFAULT 20,
  weight DECIMAL(5,2) NOT NULL DEFAULT 1,
  start_date DATE NULL,
  end_date DATE NULL,
  KEY idx_exams (school_id, term_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS marks (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NOT NULL,
  exam_id INT NOT NULL,
  student_id INT NOT NULL,
  subject_id INT NOT NULL,
  score DECIMAL(6,2) NULL,
  comment VARCHAR(255) NULL,
  entered_by INT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_marks (exam_id, student_id, subject_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS exam_prep_progress (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS exam_prep_quizzes (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS exam_prep_attempts (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS result_submissions (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NOT NULL,
  exam_id INT NOT NULL,
  class_id INT NOT NULL,
  subject_id INT NOT NULL,
  status ENUM('draft','submitted','returned','approved','published') NOT NULL DEFAULT 'draft',
  submitted_by INT NULL,
  submitted_at DATETIME NULL,
  reviewed_by INT NULL,
  reviewed_at DATETIME NULL,
  note VARCHAR(255) NULL,
  UNIQUE KEY uq_rs (exam_id, class_id, subject_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS report_cards (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NOT NULL,
  term_id INT NOT NULL,
  student_id INT NOT NULL,
  class_id INT NOT NULL,
  average DECIMAL(6,2) NULL,
  rank_pos INT NULL,
  class_size INT NULL,
  data MEDIUMTEXT NULL,
  teacher_remark VARCHAR(255) NULL,
  principal_remark VARCHAR(255) NULL,
  status ENUM('draft','published') NOT NULL DEFAULT 'draft',
  generated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_rc (term_id, student_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Finance (SMS-FR-070..081)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS fee_types (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NOT NULL,
  name VARCHAR(80) NOT NULL,
  category ENUM('tuition','registration','exams','transport','boarding','meals','uniforms','pta','other') NOT NULL DEFAULT 'other'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fee_structures (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NOT NULL,
  fee_type_id INT NOT NULL,
  class_id INT NULL,
  term_id INT NULL,
  amount INT NOT NULL,
  due_date DATE NULL,
  installments INT NOT NULL DEFAULT 1,
  optional TINYINT(1) NOT NULL DEFAULT 0,
  KEY idx_fs (school_id, term_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS invoices (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NOT NULL,
  invoice_no VARCHAR(40) NOT NULL,
  student_id INT NOT NULL,
  term_id INT NULL,
  issue_date DATE NOT NULL,
  due_date DATE NULL,
  total INT NOT NULL DEFAULT 0,
  paid INT NOT NULL DEFAULT 0,
  status ENUM('unpaid','partial','paid','void') NOT NULL DEFAULT 'unpaid',
  created_by INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_inv (school_id, invoice_no),
  KEY idx_inv_student (school_id, student_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS invoice_items (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NOT NULL,
  invoice_id INT NOT NULL,
  fee_type_id INT NULL,
  kind ENUM('charge','discount','scholarship','waiver','penalty','adjustment') NOT NULL DEFAULT 'charge',
  description VARCHAR(160) NOT NULL,
  amount INT NOT NULL,           -- positive for charges/penalties, negative for discounts/waivers
  reason VARCHAR(255) NULL,
  created_by INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_ii (invoice_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS payments (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NOT NULL,
  student_id INT NOT NULL,
  invoice_id INT NULL,
  amount INT NOT NULL,
  method ENUM('cash','bank','mtn_momo','orange_money','cheque','online') NOT NULL DEFAULT 'cash',
  reference VARCHAR(100) NULL,
  payer_name VARCHAR(160) NULL,
  payer_phone VARCHAR(40) NULL,
  account VARCHAR(80) NULL,
  paid_at DATETIME NOT NULL,
  status ENUM('pending','verified','failed','reversed') NOT NULL DEFAULT 'verified',
  provider VARCHAR(40) NULL,
  provider_ref VARCHAR(120) NULL,
  idempotency_key VARCHAR(80) NULL,
  receipt_no VARCHAR(40) NULL,
  reverses_id INT NULL,
  recorded_by INT NULL,
  verified_by INT NULL,
  reconciled TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_receipt (school_id, receipt_no),
  UNIQUE KEY uq_idem (idempotency_key),
  UNIQUE KEY uq_provider_ref (provider, provider_ref),
  KEY idx_pay_student (school_id, student_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS refunds (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NOT NULL,
  payment_id INT NOT NULL,
  amount INT NOT NULL,
  kind ENUM('refund','reversal','write_off') NOT NULL DEFAULT 'refund',
  reason VARCHAR(255) NOT NULL,
  status ENUM('requested','approved','rejected') NOT NULL DEFAULT 'requested',
  requested_by INT NULL,
  approved_by INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS suppliers (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NOT NULL,
  name VARCHAR(160) NOT NULL,
  phone VARCHAR(40) NULL,
  email VARCHAR(160) NULL,
  address VARCHAR(255) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS expenses (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NOT NULL,
  supplier_id INT NULL,
  category VARCHAR(80) NOT NULL,
  description VARCHAR(255) NOT NULL,
  amount INT NOT NULL,
  expense_date DATE NOT NULL,
  method VARCHAR(40) NULL,
  reference VARCHAR(100) NULL,
  recorded_by INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_exp (school_id, expense_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS budgets (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NOT NULL,
  academic_year_id INT NULL,
  category VARCHAR(80) NOT NULL,
  amount INT NOT NULL,
  status ENUM('draft','approved') NOT NULL DEFAULT 'draft',
  approved_by INT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS payroll_runs (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NOT NULL,
  month CHAR(7) NOT NULL,
  status ENUM('draft','approved','paid') NOT NULL DEFAULT 'draft',
  created_by INT NULL,
  approved_by INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_pr (school_id, month)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS payslips (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NOT NULL,
  run_id INT NOT NULL,
  user_id INT NOT NULL,
  basic INT NOT NULL DEFAULT 0,
  allowances INT NOT NULL DEFAULT 0,
  deductions INT NOT NULL DEFAULT 0,
  net INT NOT NULL DEFAULT 0,
  items TEXT NULL,
  status ENUM('unpaid','paid') NOT NULL DEFAULT 'unpaid',
  UNIQUE KEY uq_ps (run_id, user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS webhook_events (
  id INT AUTO_INCREMENT PRIMARY KEY,
  provider VARCHAR(40) NOT NULL,
  event_id VARCHAR(160) NOT NULL,
  payload MEDIUMTEXT NULL,
  result VARCHAR(80) NULL,
  received_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_wh (provider, event_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Communications
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS announcements (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NOT NULL,
  title VARCHAR(200) NOT NULL,
  body TEXT NOT NULL,
  audience ENUM('all','staff','teachers','parents','finance','class') NOT NULL DEFAULT 'all',
  class_id INT NULL,
  created_by INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_ann (school_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS conversations (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NOT NULL,
  subject VARCHAR(200) NULL,
  is_group TINYINT(1) NOT NULL DEFAULT 0,
  student_id INT NULL,
  created_by INT NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS conversation_members (
  conversation_id INT NOT NULL,
  user_id INT NOT NULL,
  last_read_at DATETIME NULL,
  PRIMARY KEY (conversation_id, user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS messages (
  id INT AUTO_INCREMENT PRIMARY KEY,
  conversation_id INT NOT NULL,
  user_id INT NOT NULL,
  body TEXT NOT NULL,
  file_path VARCHAR(255) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_msg (conversation_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS notifications (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  user_kind ENUM('sms','platform') NOT NULL,
  user_id INT NOT NULL,
  school_id INT NULL,
  title VARCHAR(200) NOT NULL,
  body VARCHAR(500) NULL,
  link VARCHAR(255) NULL,
  read_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_notif (user_kind, user_id, read_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS notification_outbox (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  channel ENUM('email','sms','push') NOT NULL,
  recipient VARCHAR(160) NOT NULL,
  subject VARCHAR(200) NULL,
  body TEXT NOT NULL,
  status ENUM('queued','sent','failed','logged') NOT NULL DEFAULT 'queued',
  school_id INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS parent_sms_inbox (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  event_key CHAR(64) NOT NULL UNIQUE,
  sender_hash CHAR(64) NOT NULL,
  school_id INT NULL,
  command VARCHAR(30) NULL,
  status ENUM('processed','ignored','throttled') NOT NULL DEFAULT 'ignored',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_parent_sms_rate (sender_hash, created_at),
  KEY ix_parent_sms_school (school_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS notification_preferences (
  user_kind ENUM('sms','platform') NOT NULL,
  user_id INT NOT NULL,
  email TINYINT(1) NOT NULL DEFAULT 1,
  sms TINYINT(1) NOT NULL DEFAULT 0,
  push TINYINT(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (user_kind, user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- My School: school-side authority (Section 9)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS sso_grants (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NOT NULL,
  user_id INT NOT NULL,                 -- school-side teacher account
  platform_user_id INT NOT NULL,        -- CREDORA Connect account
  status ENUM('active','suspended','revoked') NOT NULL DEFAULT 'active',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  revoked_at DATETIME NULL,
  revoked_by INT NULL,
  UNIQUE KEY uq_grant (school_id, platform_user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS oidc_codes (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NOT NULL,
  code_hash CHAR(64) NOT NULL UNIQUE,
  user_id INT NOT NULL,
  client_id VARCHAR(80) NOT NULL,
  redirect_uri VARCHAR(255) NOT NULL,
  code_challenge VARCHAR(128) NOT NULL,
  nonce VARCHAR(128) NOT NULL,
  scope VARCHAR(160) NOT NULL,
  expires_at DATETIME NOT NULL,
  used TINYINT(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS oidc_jti (
  jti CHAR(32) PRIMARY KEY,
  expires_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- CREDORA Connect — identity & profile
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS platform_users (
  id INT AUTO_INCREMENT PRIMARY KEY,
  type ENUM('teacher','institution','admin') NOT NULL DEFAULT 'teacher',
  name VARCHAR(160) NOT NULL,
  email VARCHAR(160) NOT NULL UNIQUE,
  phone VARCHAR(40) NULL,
  password_hash VARCHAR(255) NOT NULL,
  language ENUM('en','fr') NOT NULL DEFAULT 'en',
  status ENUM('active','suspended') NOT NULL DEFAULT 'active',
  email_verified TINYINT(1) NOT NULL DEFAULT 0,
  plan_code VARCHAR(40) NOT NULL DEFAULT 'free',
  plan_expires DATE NULL,
  ai_credits_used INT NOT NULL DEFAULT 0,
  ai_credits_bonus INT NOT NULL DEFAULT 0,
  ai_period CHAR(7) NULL,
  session_epoch INT NOT NULL DEFAULT 0,
  failed_logins INT NOT NULL DEFAULT 0,
  locked_until DATETIME NULL,
  last_login DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS teacher_profiles (
  user_id INT PRIMARY KEY,
  headline VARCHAR(200) NULL,
  bio TEXT NULL,
  city VARCHAR(80) NULL,
  country VARCHAR(80) NULL DEFAULT 'Cameroon',
  subjects VARCHAR(255) NULL,
  levels VARCHAR(255) NULL,
  experience_years INT NULL,
  employment_status ENUM('employed','seeking','freelance','student','retired') NULL,
  open_to_work TINYINT(1) NOT NULL DEFAULT 0,
  photo VARCHAR(255) NULL,
  cover VARCHAR(255) NULL,
  website VARCHAR(160) NULL,
  public_email VARCHAR(160) NULL,
  public_phone VARCHAR(40) NULL,
  visibility TEXT NULL,             -- JSON: field => public|connections|private
  profile_views INT NOT NULL DEFAULT 0,
  setup_completed_at DATETIME NULL,  -- first-run profile setup done (Connect is gated until then)
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS profile_items (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  section ENUM('education','experience','certification','workshop','achievement','reference','publication','project','skill','language','portfolio') NOT NULL,
  title VARCHAR(200) NOT NULL,
  organization VARCHAR(200) NULL,
  location VARCHAR(120) NULL,
  start_date DATE NULL,
  end_date DATE NULL,
  is_current TINYINT(1) NOT NULL DEFAULT 0,
  description TEXT NULL,
  file_path VARCHAR(255) NULL,
  verified TINYINT(1) NOT NULL DEFAULT 0,
  verified_school_id INT NULL,
  sort INT NOT NULL DEFAULT 0,
  KEY idx_pi (user_id, section)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS profile_view_log (
  id INT AUTO_INCREMENT PRIMARY KEY,
  profile_id INT NOT NULL,
  viewer_id INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_pvl (profile_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Institutions
CREATE TABLE IF NOT EXISTS institution_pages (
  id INT AUTO_INCREMENT PRIMARY KEY,
  owner_id INT NOT NULL,
  school_id INT NULL,                   -- linked SMS tenant if the school is an CREDORA customer
  name VARCHAR(160) NOT NULL,
  slug VARCHAR(160) NOT NULL UNIQUE,
  logo VARCHAR(255) NULL,
  cover VARCHAR(255) NULL,
  description TEXT NULL,
  type VARCHAR(60) NULL,
  levels VARCHAR(255) NULL,
  subjects VARCHAR(255) NULL,
  city VARCHAR(80) NULL,
  address VARCHAR(255) NULL,
  website VARCHAR(160) NULL,
  email VARCHAR(160) NULL,
  phone VARCHAR(40) NULL,
  verification ENUM('unverified','pending','verified','rejected') NOT NULL DEFAULT 'unverified',
  plan_code VARCHAR(40) NULL,
  plan_expires DATE NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS institution_managers (
  page_id INT NOT NULL,
  user_id INT NOT NULL,
  role ENUM('owner','manager','recruiter') NOT NULL DEFAULT 'manager',
  PRIMARY KEY (page_id, user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS institution_followers (
  page_id INT NOT NULL,
  user_id INT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (page_id, user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS verification_cases (
  id INT AUTO_INCREMENT PRIMARY KEY,
  page_id INT NOT NULL,
  submitted_by INT NOT NULL,
  evidence TEXT NOT NULL,
  file_path VARCHAR(255) NULL,
  status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  reviewed_by INT NULL,
  review_note VARCHAR(255) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Social
CREATE TABLE IF NOT EXISTS posts (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  page_id INT NULL,
  group_id INT NULL,
  kind ENUM('text','photo','video','document','link','poll','achievement','discussion','announcement') NOT NULL DEFAULT 'text',
  body TEXT NULL,
  media_path VARCHAR(255) NULL,
  media_mime VARCHAR(100) NULL,
  link_url VARCHAR(500) NULL,
  repost_of INT NULL,
  visibility ENUM('public','connections') NOT NULL DEFAULT 'public',
  views INT NOT NULL DEFAULT 0,
  status ENUM('active','hidden','deleted') NOT NULL DEFAULT 'active',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL,
  KEY idx_posts_created (status, created_at),
  KEY idx_posts_user (user_id),
  KEY idx_posts_group (group_id),
  KEY idx_posts_page (page_id),
  FULLTEXT KEY ft_posts (body)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS poll_options (
  id INT AUTO_INCREMENT PRIMARY KEY,
  post_id INT NOT NULL,
  label VARCHAR(160) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS poll_votes (
  post_id INT NOT NULL,
  user_id INT NOT NULL,
  option_id INT NOT NULL,
  PRIMARY KEY (post_id, user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS reactions (
  post_id INT NOT NULL,
  user_id INT NOT NULL,
  type ENUM('like','insightful','celebrate','support') NOT NULL DEFAULT 'like',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (post_id, user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS comments (
  id INT AUTO_INCREMENT PRIMARY KEY,
  post_id INT NOT NULL,
  user_id INT NOT NULL,
  parent_id INT NULL,
  body TEXT NOT NULL,
  status ENUM('active','hidden','deleted') NOT NULL DEFAULT 'active',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_comments_post (post_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS bookmarks (
  post_id INT NOT NULL,
  user_id INT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (post_id, user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS hashtags (
  id INT AUTO_INCREMENT PRIMARY KEY,
  tag VARCHAR(80) NOT NULL UNIQUE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS post_hashtags (
  post_id INT NOT NULL,
  hashtag_id INT NOT NULL,
  PRIMARY KEY (post_id, hashtag_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS stories (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  kind ENUM('text','photo','video') NOT NULL DEFAULT 'text',
  media_path VARCHAR(255) NULL,
  caption VARCHAR(300) NULL,
  bg_color VARCHAR(10) NULL,
  audience ENUM('public','connections','close') NOT NULL DEFAULT 'public',
  allow_replies TINYINT(1) NOT NULL DEFAULT 1,
  is_highlight TINYINT(1) NOT NULL DEFAULT 0,
  expires_at DATETIME NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_stories (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS story_views (
  story_id INT NOT NULL,
  user_id INT NOT NULL,
  reaction VARCHAR(10) NULL,
  viewed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (story_id, user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Network
CREATE TABLE IF NOT EXISTS follows (
  follower_id INT NOT NULL,
  followee_id INT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (follower_id, followee_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS connection_requests (
  id INT AUTO_INCREMENT PRIMARY KEY,
  from_id INT NOT NULL,
  to_id INT NOT NULL,
  message VARCHAR(300) NULL,
  status ENUM('pending','accepted','rejected','removed') NOT NULL DEFAULT 'pending',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  responded_at DATETIME NULL,
  UNIQUE KEY uq_cr (from_id, to_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS blocks (
  blocker_id INT NOT NULL,
  blocked_id INT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (blocker_id, blocked_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS mutes (
  muter_id INT NOT NULL,
  muted_id INT NOT NULL,
  PRIMARY KEY (muter_id, muted_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Platform messaging
CREATE TABLE IF NOT EXISTS p_conversations (
  id INT AUTO_INCREMENT PRIMARY KEY,
  title VARCHAR(160) NULL,
  is_group TINYINT(1) NOT NULL DEFAULT 0,
  context ENUM('direct','recruitment','group') NOT NULL DEFAULT 'direct',
  application_id INT NULL,
  created_by INT NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS p_conversation_members (
  conversation_id INT NOT NULL,
  user_id INT NOT NULL,
  status ENUM('active','request','declined','left') NOT NULL DEFAULT 'active',
  last_read_at DATETIME NULL,
  PRIMARY KEY (conversation_id, user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS p_messages (
  id INT AUTO_INCREMENT PRIMARY KEY,
  conversation_id INT NOT NULL,
  user_id INT NOT NULL,
  body TEXT NOT NULL,
  reply_to INT NULL,
  file_path VARCHAR(255) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_pm (conversation_id, created_at),
  FULLTEXT KEY ft_pm (body)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Groups
CREATE TABLE IF NOT EXISTS communities (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(160) NOT NULL,
  slug VARCHAR(160) NOT NULL UNIQUE,
  description TEXT NULL,
  privacy ENUM('public','private','invite') NOT NULL DEFAULT 'public',
  purpose ENUM('community','mentorship') NOT NULL DEFAULT 'community',
  category ENUM('subject','level','region','interest') NOT NULL DEFAULT 'interest',
  tag VARCHAR(80) NULL,
  cover VARCHAR(255) NULL,
  owner_id INT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Pages (tutoring centres, clubs, blogs, associations); posts.page_id = posted as the page
CREATE TABLE IF NOT EXISTS pages (
  id INT AUTO_INCREMENT PRIMARY KEY,
  owner_id INT NOT NULL,
  name VARCHAR(160) NOT NULL,
  slug VARCHAR(160) NOT NULL UNIQUE,
  category VARCHAR(40) NOT NULL DEFAULT 'education',
  about TEXT NULL,
  avatar VARCHAR(255) NULL,
  cover VARCHAR(255) NULL,
  city VARCHAR(80) NULL,
  website VARCHAR(160) NULL,
  email VARCHAR(160) NULL,
  phone VARCHAR(40) NULL,
  status ENUM('active','hidden') NOT NULL DEFAULT 'active',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_pages_owner (owner_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS page_followers (
  page_id INT NOT NULL,
  user_id INT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (page_id, user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- "Keep me signed in": hashed, rotating tokens for Connect (pu) and school (sms) accounts
CREATE TABLE IF NOT EXISTS remember_tokens (
  id INT AUTO_INCREMENT PRIMARY KEY,
  kind ENUM('pu','sms') NOT NULL,
  user_id INT NOT NULL,
  selector CHAR(24) NOT NULL UNIQUE,
  validator_hash CHAR(64) NOT NULL,
  epoch INT NOT NULL DEFAULT 0,
  user_agent VARCHAR(255) NULL,
  expires_at DATETIME NOT NULL,
  last_used_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_rt_user (kind, user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS community_members (
  community_id INT NOT NULL,
  user_id INT NOT NULL,
  role ENUM('owner','moderator','member') NOT NULL DEFAULT 'member',
  status ENUM('active','pending','invited','banned') NOT NULL DEFAULT 'active',
  joined_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (community_id, user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Resources & events
CREATE TABLE IF NOT EXISTS educational_resources (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  title VARCHAR(200) NOT NULL,
  description TEXT NULL,
  type ENUM('lesson_plan','notes','scheme_of_work','exam','marking_guide','worksheet','presentation','video','other') NOT NULL DEFAULT 'notes',
  subject VARCHAR(80) NULL,
  level VARCHAR(80) NULL,
  language ENUM('en','fr','bilingual') NOT NULL DEFAULT 'en',
  curriculum VARCHAR(80) NULL,
  license ENUM('all_rights','cc_by','cc_by_sa','cc_by_nc','public_domain') NOT NULL DEFAULT 'cc_by',
  price INT NOT NULL DEFAULT 0,
  file_path VARCHAR(255) NOT NULL,
  file_mime VARCHAR(100) NULL,
  downloads INT NOT NULL DEFAULT 0,
  status ENUM('active','under_review','taken_down') NOT NULL DEFAULT 'active',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_res (status, subject)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS resource_ratings (
  resource_id INT NOT NULL,
  user_id INT NOT NULL,
  rating TINYINT NOT NULL,
  comment VARCHAR(500) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (resource_id, user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS resource_saves (
  resource_id INT NOT NULL,
  user_id INT NOT NULL,
  PRIMARY KEY (resource_id, user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS resource_purchases (
  id INT AUTO_INCREMENT PRIMARY KEY,
  resource_id INT NOT NULL,
  user_id INT NOT NULL,
  amount INT NOT NULL,
  creator_share INT NOT NULL,
  status ENUM('pending','paid','refunded') NOT NULL DEFAULT 'pending',
  reference VARCHAR(120) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_rp (resource_id, user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS events (
  id INT AUTO_INCREMENT PRIMARY KEY,
  organizer_id INT NOT NULL,
  page_id INT NULL,
  title VARCHAR(200) NOT NULL,
  kind ENUM('workshop','webinar','seminar','conference','training','competition','school_event') NOT NULL DEFAULT 'workshop',
  description TEXT NULL,
  starts_at DATETIME NOT NULL,
  ends_at DATETIME NULL,
  timezone VARCHAR(60) NOT NULL DEFAULT 'Africa/Douala',
  venue VARCHAR(200) NULL,
  meeting_link VARCHAR(300) NULL,
  eligibility VARCHAR(255) NULL,
  capacity INT NULL,
  allow_cancel TINYINT(1) NOT NULL DEFAULT 1,
  sponsored TINYINT(1) NOT NULL DEFAULT 0,
  status ENUM('published','cancelled') NOT NULL DEFAULT 'published',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS event_registrations (
  event_id INT NOT NULL,
  user_id INT NOT NULL,
  status ENUM('registered','cancelled') NOT NULL DEFAULT 'registered',
  attended TINYINT(1) NOT NULL DEFAULT 0,
  certificate_no VARCHAR(40) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (event_id, user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Short self-paced teacher development modules and completion attestations
CREATE TABLE IF NOT EXISTS training_modules (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS training_module_progress (
  id INT AUTO_INCREMENT PRIMARY KEY,
  module_id INT NOT NULL,
  user_id INT NOT NULL,
  downloaded_at DATETIME NULL,
  completed_at DATETIME NULL,
  certificate_no VARCHAR(60) NULL,
  UNIQUE KEY uq_tmp_module_user (module_id, user_id),
  KEY ix_tmp_user (user_id, completed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Careers (Section 7)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS jobs (
  id INT AUTO_INCREMENT PRIMARY KEY,
  page_id INT NOT NULL,
  posted_by INT NOT NULL,
  title VARCHAR(200) NOT NULL,
  city VARCHAR(80) NULL,
  subject VARCHAR(80) NULL,
  level VARCHAR(80) NULL,
  employment_type ENUM('full_time','part_time','contract','temporary','internship') NOT NULL DEFAULT 'full_time',
  qualifications TEXT NULL,
  experience_years INT NOT NULL DEFAULT 0,
  skills VARCHAR(255) NULL,
  responsibilities TEXT NULL,
  description TEXT NULL,
  instructions TEXT NULL,
  deadline DATE NULL,
  salary_min INT NULL,
  salary_max INT NULL,
  status ENUM('draft','published','paused','closed','archived') NOT NULL DEFAULT 'published',
  allow_resubmission TINYINT(1) NOT NULL DEFAULT 0,
  featured_until DATE NULL,
  views INT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL,
  KEY idx_jobs (status, created_at),
  FULLTEXT KEY ft_jobs (title, description, skills)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS applications (
  id INT AUTO_INCREMENT PRIMARY KEY,
  job_id INT NOT NULL,
  user_id INT NOT NULL,
  cv_kind ENUM('profile','upload','generated') NOT NULL DEFAULT 'profile',
  cv_file VARCHAR(255) NULL,
  cv_document_id INT NULL,
  cover_letter TEXT NULL,
  extra_docs TEXT NULL,
  stage ENUM('submitted','received','under_review','shortlisted','interview','rejected','accepted','withdrawn') NOT NULL DEFAULT 'submitted',
  ai_summary TEXT NULL,
  attempt INT NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL,
  UNIQUE KEY uq_app (job_id, user_id, attempt)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS application_stage_history (
  id INT AUTO_INCREMENT PRIMARY KEY,
  application_id INT NOT NULL,
  from_stage VARCHAR(30) NULL,
  to_stage VARCHAR(30) NOT NULL,
  note VARCHAR(500) NULL,
  changed_by INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_ash (application_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS interviews (
  id INT AUTO_INCREMENT PRIMARY KEY,
  application_id INT NOT NULL,
  scheduled_at DATETIME NOT NULL,
  timezone VARCHAR(60) NOT NULL DEFAULT 'Africa/Douala',
  mode ENUM('in_person','video','phone') NOT NULL DEFAULT 'in_person',
  location VARCHAR(300) NULL,
  notes TEXT NULL,
  created_by INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS saved_jobs (
  user_id INT NOT NULL,
  job_id INT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, job_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS job_alerts (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  keywords VARCHAR(160) NULL,
  subject VARCHAR(80) NULL,
  city VARCHAR(80) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- AI CV
CREATE TABLE IF NOT EXISTS cv_documents (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  title VARCHAR(160) NOT NULL,
  doc_type ENUM('cv','cover_letter') NOT NULL DEFAULT 'cv',
  template ENUM('modern','classic','academic','ats','executive') NOT NULL DEFAULT 'modern',
  job_id INT NULL,
  content MEDIUMTEXT NOT NULL,       -- JSON for CV, text for letters
  reviewed TINYINT(1) NOT NULL DEFAULT 0,
  share_token CHAR(32) NULL,
  share_revoked TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL,
  KEY idx_cv (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS cv_versions (
  id INT AUTO_INCREMENT PRIMARY KEY,
  cv_id INT NOT NULL,
  content MEDIUMTEXT NOT NULL,
  note VARCHAR(160) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_cvv (cv_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- AI governance (Section 8.3)
CREATE TABLE IF NOT EXISTS ai_prompts (
  id INT AUTO_INCREMENT PRIMARY KEY,
  prompt_key VARCHAR(60) NOT NULL,
  version INT NOT NULL,
  template TEXT NOT NULL,
  active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_prompt (prompt_key, version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ai_usage_records (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  user_kind ENUM('sms','platform') NOT NULL,
  user_id INT NOT NULL,
  school_id INT NULL,
  feature VARCHAR(60) NOT NULL,
  prompt_key VARCHAR(60) NULL,
  prompt_version INT NULL,
  provider VARCHAR(40) NULL,
  tokens_in INT NOT NULL DEFAULT 0,
  tokens_out INT NOT NULL DEFAULT 0,
  credits INT NOT NULL DEFAULT 1,
  cost_usd DECIMAL(10,5) NOT NULL DEFAULT 0,
  status ENUM('ok','fallback','error','quota') NOT NULL DEFAULT 'ok',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_ai (user_kind, user_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ai_feedback (
  id INT AUTO_INCREMENT PRIMARY KEY,
  usage_id BIGINT NULL,
  user_kind ENUM('sms','platform') NOT NULL,
  user_id INT NOT NULL,
  feature VARCHAR(60) NOT NULL,
  note TEXT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Governance
CREATE TABLE IF NOT EXISTS content_reports (
  id INT AUTO_INCREMENT PRIMARY KEY,
  reporter_id INT NOT NULL,
  target_type ENUM('post','comment','user','resource','message','job','group','story') NOT NULL,
  target_id INT NOT NULL,
  reason ENUM('spam','harassment','inappropriate','misinformation','copyright','fake','other') NOT NULL DEFAULT 'other',
  details TEXT NULL,
  source ENUM('user','ai') NOT NULL DEFAULT 'user',
  status ENUM('open','actioned','dismissed','appealed') NOT NULL DEFAULT 'open',
  handled_by INT NULL,
  resolution VARCHAR(255) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_reports (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS subscriptions (
  id INT AUTO_INCREMENT PRIMARY KEY,
  subject_kind ENUM('school','teacher','institution') NOT NULL,
  subject_id INT NOT NULL,
  plan_code VARCHAR(40) NOT NULL,
  billing ENUM('monthly','termly','annual') NOT NULL DEFAULT 'annual',
  starts_at DATE NOT NULL,
  ends_at DATE NOT NULL,
  amount INT NOT NULL DEFAULT 0,
  status ENUM('active','grace','expired','cancelled') NOT NULL DEFAULT 'active',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS platform_payments (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  purpose VARCHAR(60) NOT NULL,        -- plan:connect_pro_month, ai_pack_100, featured_job:ID, resource:ID
  amount INT NOT NULL,
  phone VARCHAR(40) NULL,
  status ENUM('pending','paid','failed') NOT NULL DEFAULT 'pending',
  provider VARCHAR(40) NULL,
  provider_ref VARCHAR(120) NULL,
  idempotency_key VARCHAR(80) NOT NULL UNIQUE,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Integration entities (Section 11.4) — CREDORA side
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS school_identity_providers (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id INT NULL,                  -- CREDORA-native tenant (NULL for external IdPs)
  name VARCHAR(160) NOT NULL,
  city VARCHAR(80) NULL,
  issuer VARCHAR(255) NOT NULL,
  client_id VARCHAR(80) NOT NULL,
  client_secret VARCHAR(128) NOT NULL,
  authorize_url VARCHAR(255) NOT NULL,
  token_url VARCHAR(255) NOT NULL,
  launch_url VARCHAR(255) NOT NULL,
  redirect_uri VARCHAR(255) NOT NULL,
  status ENUM('active','disabled') NOT NULL DEFAULT 'active',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS teacher_school_links (
  id INT AUTO_INCREMENT PRIMARY KEY,
  platform_user_id INT NOT NULL,
  idp_id INT NOT NULL,
  school_subject VARCHAR(80) NOT NULL,   -- 'sub' from the school id_token
  school_role VARCHAR(40) NULL,
  status ENUM('active','suspended','revoked','unlinked') NOT NULL DEFAULT 'active',
  linked_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  status_changed_at DATETIME NULL,
  last_launch_at DATETIME NULL,
  UNIQUE KEY uq_link (platform_user_id, idp_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS federated_session_metadata (
  id INT AUTO_INCREMENT PRIMARY KEY,
  link_id INT NOT NULL,
  jti CHAR(32) NOT NULL,
  issued_at DATETIME NOT NULL,
  expires_at DATETIME NOT NULL,
  outcome ENUM('issued','consumed','rejected') NOT NULL DEFAULT 'issued'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS integration_events (
  id INT AUTO_INCREMENT PRIMARY KEY,
  link_id INT NULL,
  idp_id INT NULL,
  platform_user_id INT NULL,
  event ENUM('link','unlink','launch','launch_denied','revoked','suspended','reactivated','role_change','handoff_failed') NOT NULL,
  detail VARCHAR(500) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_ie (platform_user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

SET FOREIGN_KEY_CHECKS = 1;

-- Public "Try the demo": pool of private sandbox schools (app/core/demo.php)
CREATE TABLE IF NOT EXISTS demo_sandboxes (
  school_id INT NOT NULL PRIMARY KEY,
  status ENUM('building','ready','claimed') NOT NULL DEFAULT 'building',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  claimed_at DATETIME NULL,
  last_seen DATETIME NULL,
  claim_key VARCHAR(64) NULL,
  KEY ix_status (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Multi-campus schools: each campus is its own school (own administration); campuses of one group are linked
CREATE TABLE IF NOT EXISTS school_groups (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(160) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
ALTER TABLE schools ADD COLUMN group_id INT NULL AFTER code, ADD COLUMN campus_name VARCHAR(120) NULL AFTER group_id, ADD KEY ix_group (group_id);
