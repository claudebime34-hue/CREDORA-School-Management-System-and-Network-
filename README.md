<p align="center">
  <img src="docs/screenshots/banner.jpg" alt="CREDORA: Smarter Schools. Better Management." width="100%">
</p>

<h1 align="center">CREDORA: School Management System &amp; Educators’ Network</h1>

<p align="center">
  <b>One platform that runs the whole school and connects every teacher.</b><br>
  Attendance, marks, report cards, fees with Mobile Money, parent alerts by app, SMS and WhatsApp, official exams, and a professional network for educators, in English and French, on the web and on Android.
</p>

<p align="center">
  <img alt="Version" src="https://img.shields.io/badge/version-2.7.0-1E4FD8">
  <img alt="PHP" src="https://img.shields.io/badge/PHP-8.1%2B-777BB4?logo=php&logoColor=white">
  <img alt="MySQL" src="https://img.shields.io/badge/MySQL-8%20%7C%20MariaDB%2010.6%2B-4479A1?logo=mysql&logoColor=white">
  <img alt="Bootstrap" src="https://img.shields.io/badge/Bootstrap-5.3-7952B3?logo=bootstrap&logoColor=white">
  <img alt="Android" src="https://img.shields.io/badge/Android-Capacitor%208-3DDC84?logo=android&logoColor=white">
  <img alt="Languages" src="https://img.shields.io/badge/languages-English%20%7C%20Fran%C3%A7ais-F5B800">
</p>

---

## Why CREDORA

In many schools, attendance is still taken on paper, marks live in notebooks, report cards arrive weeks late, fees mean long queues, and parents find out about a problem when it is already too late. Teachers spend hours on paperwork instead of teaching.

**CREDORA** replaces that with one connected system, built for the realities of Cameroonian and African schools:

- **Works on any phone.** Mobile-first design, Android apps, and an installable web app for iPhone users.
- **Works without internet.** Teachers take registers and enter marks offline; everything syncs when the connection returns.
- **Bilingual.** Full English and French interface (3,300+ translated strings), switchable at any time.
- **Local payments.** MTN Mobile Money and Orange Money through Campay, with instant receipts.
- **Reaches every parent.** App notifications, SMS (including through a school’s own Android phone and SIM) and WhatsApp.
- **Cameroon’s exam system built in.** GCE O/A Level, BEPC, Probatoire and BAC registration, seating plans and hall tickets.

CREDORA has three connected parts:

| | Part | For |
|---|---|---|
| 🏫 | **School Management (SMS)** | Administrators, school owners (promoteurs), finance staff, teachers and parents, each with their own workspace |
| 🌍 | **CREDORA Connect** | A free professional network where every teacher builds a profile, shares, learns, finds mentors and gets hired |
| 💼 | **CREDORA Careers** | Verified school vacancies, an applications pipeline, job alerts and a professional CV builder |

The three are linked by **My School**, a single sign-on gateway (OpenID Connect + PKCE) from a teacher’s Connect account into every school they work for. The school stays the authority, and passwords are never shared.

---

## Screenshots

<p align="center">
  <img src="docs/screenshots/teacher-register.jpg" width="19%" alt="Teacher taking the register">
  <img src="docs/screenshots/parent-home.jpg" width="19%" alt="Parent home">
  <img src="docs/screenshots/parent-report-card.jpg" width="19%" alt="Report card">
  <img src="docs/screenshots/parent-fees.jpg" width="19%" alt="Fees and Mobile Money">
  <img src="docs/screenshots/connect-feed.jpg" width="19%" alt="CREDORA Connect feed">
</p>
<p align="center"><sub>Teacher register · Parent home · Report card · Fees with Mobile Money · Connect feed</sub></p>

<p align="center">
  <img src="docs/screenshots/admin-dash.jpg" width="49%" alt="Administrator dashboard">
  <img src="docs/screenshots/admin-risk.jpg" width="49%" alt="Early-warning dashboard">
  <img src="docs/screenshots/admin-official-exams.jpg" width="49%" alt="Official exams documents">
  <img src="docs/screenshots/admin-finance.jpg" width="49%" alt="Finance summary">
</p>
<p align="center"><sub>Administrator dashboard · Early warning · Official exams · Finance</sub></p>

<p align="center">
  <img src="docs/screenshots/parents-notified.jpg" width="80%" alt="Parents notified instantly by app, SMS and WhatsApp">
</p>

---

## Features

### 🏫 School management
- **Five roles with a permission matrix:** Administrator, School Owner (promoteur), Finance, Teacher and Parent, plus per-user grants. Owners are read-only on finance unless granted.
- **Multi-school and multi-campus:** every query is scoped to its school (tenant isolation, with audited denial of cross-school access).
- **Admissions and records:** applications, enrolment, student and staff records, guardians with verified parent links, documents.
- **Academic setup:** classes, subjects, coefficients, rooms, academic years and terms.
- **Timetables:** a built-in constraint solver, with an optional Google OR-Tools CP-SAT service for large schools.
- **Lessons and assignments:** lesson plans, teaching resources, homework with online submissions and grading.
- **Calendar, notices and messaging** between school, teachers and parents.
- **Reports and audit log** for every sensitive action.

### 📝 Attendance, marks and results
- **Daily and per-lesson registers** (present / absent / late / excused), absence justifications from parents, attendance reports and CSV export.
- **Marks workflow:** teachers enter marks, then the administration reviews, approves and publishes them.
- **Report cards** in the official bilingual Cameroonian format (republic header, coefficients, averages, rank, class statistics, teacher remarks, conduct), as PDF with a verification QR code.

### 🎓 Official exams (GCE, BEPC, Probatoire, BAC)
- Exam sessions per board, with centre name and number.
- Register whole classes in one click, with automatic **candidate numbering**.
- Subjects per candidate, the **paper timetable**, and **automatic seating** across rooms (alphabetical, by number, or mixing classes so neighbours are from different classes).
- PDFs: **registration list**, **exam timetable**, **seating plan per room**, and **hall tickets** with photo, seat and a verification link (plus a CSV export for board systems).
- **Exam preparation workspace:** teachers publish original quizzes and practice papers linked to an exam track, subject, class, topic and the syllabus/textbook reference they use. QCM answers are auto-corrected; written answers and paper solutions go to a teacher correction queue; missed topics are shown to the learner’s parent.
- **Works with weak or absent internet:** parents can cache each quiz or paper page and any attached PDF on the device, answer offline, then sync the attempt when the connection returns.

### 🧭 Student welfare
- **Conduct and discipline:** incident records with categories, severity and points, parent alerts, and a conduct grade on the report card.
- **Early-warning dashboard:** flags students whose attendance is falling, whose average is below the pass mark or dropping, who have repeated conduct incidents, or whose fees are overdue. One click alerts the parents.
- **Parent–teacher meetings:** teachers publish time slots, parents book online (double booking is impossible), and both get a reminder the day before.

### 💰 Finance
- Fee structures, invoices, discounts, and **receipts with verification codes**.
- **Mobile Money (MTN MoMo and Orange Money) through Campay:** the parent pays from the phone; callbacks are signature-checked and idempotent (a duplicate callback never creates a second payment); the receipt is issued and the balance updated instantly.
- Cash and bank payments, reconciliation, **refunds and reversals with owner approval** (originals are never edited), expenses and **payroll**.

### 🏢 School operations
- **Library:** catalogue, loans and returns, overdue reminders.
- **Transport:** bus routes, stops, pick-up times, riders and capacity.
- **Canteen:** weekly menus and meal plans; parents can see the upcoming menu, their child’s active plan and dietary notes.
- **Inventory:** stock in and out, counts, and low-stock alerts.

### 🔔 Notifications: app, SMS, WhatsApp, email
- **Push notifications** to the Android apps (Firebase Cloud Messaging) and to browsers (Web Push with VAPID), even when the app is closed.
- **SMS** through [httpSMS](https://httpsms.com) (the school’s own Android phone and SIM, cheapest locally), Africa’s Talking or Twilio.
- **Parent SMS self-service** through httpSMS: `AIDE` / `HELP`, `FRAIS` / `FEES`, `PAIEMENT` / `PAYMENT` for the latest transaction, `ABSENCE` / `ATTENDANCE`, and `NOTES` / `GRADES` for the latest published report card. Parents can send `STOP` / `ARRET` to pause automatic SMS alerts and `START` / `REPRENDRE` to resume them; requested replies such as `FRAIS` remain available. Replies are limited to the registered phone numbers of active parent accounts with a confirmed child link. If a number is linked to more than one school, include the school code (for example, `CODE FRAIS`).
- **WhatsApp** through the Meta WhatsApp Cloud API (approved template) or Twilio.
- Each parent chooses their channels. Messages go through a **background queue with retries** and a **delivery log** the school can check.

### 🌍 CREDORA Connect: the educators’ network
- Mandatory **profile setup** on sign-up, then a Facebook-style **feed** with posts, polls, achievements, reactions, comments and shares.
- WhatsApp-style **stories**, **groups**, **pages**, **events and training**, and a **resource library** (free or paid).
- **Live chat** with typing indicator, online presence and read receipts.
- **Skill endorsements** from connections, and **mentoring**: experienced teachers offer to mentor, and newcomers request it.
- **Continuing professional development:** teachers share short downloadable PDF modules by subject and level, join dedicated mentoring circles, and print a QR-verifiable attestation after recording module completion.
- **Connect Pro** plans and billing, and a full **notification centre**.

### 💼 CREDORA Careers
- **Verified institution pages** and vacancies, an applications pipeline (kanban), and **job alerts** by subject and city.
- A **CV builder** with photo and several professional designs, downloadable as PDF and built only from the teacher’s real profile facts.

### 🤖 CREDORA AI (optional)
- Metered credits, a versioned prompt registry, **pseudonymisation** of personal data before it leaves the server, an offline template fallback, and **mandatory human review** of every draft.
- Providers: OpenAI-compatible endpoints or Anthropic, or none (templates only).

### 📱 Mobile apps and offline use
- Three Android apps built with Capacitor: **CREDORA Parent**, **CREDORA Teacher** and **CREDORA Connect**, with a five-screen onboarding, a native bottom navigation bar, file downloads, push notifications, and **in-app update notices** when a new version is published.
- A public **download page** on the website; iPhone users install the web app (PWA) from Safari.
- A **service worker** caches the teacher’s registers and mark sheets. Work saved offline is queued on the phone and replayed securely when the connection returns.

### 🔐 Security
- **Two-step sign-in (TOTP)** with authenticator apps and recovery codes. A school can make it mandatory for administrators, owners and finance staff.
- Argon2id password hashing, session ID rotation, session epochs (a password or role change signs out other sessions), “keep me signed in” tokens that are revoked on sign-out, CSRF protection on every form, login rate-limiting and lockout.
- Private uploads served only through **signed, expiring URLs**, with MIME sniffing.
- Security headers and an **audit log** for every sensitive action.

---

## Tech stack

| Layer | Technology |
|---|---|
| Backend | PHP 8.1+ (8.2/8.3 recommended), no framework: a small, fast front controller with whitelisted routes |
| Database | MySQL 8 or MariaDB 10.6+ (139 tables) |
| Frontend | Bootstrap 5.3, Bootstrap Icons, Chart.js, Inter and Poppins, all **vendored** so the app runs fully offline on a LAN |
| PDF | Dompdf (vendored in `app/vendor/`) |
| Mobile | Capacitor 8 (Android), Firebase Cloud Messaging |
| Optional services | Google OR-Tools (Python) timetable solver, Campay payments, SMS/WhatsApp providers, AI providers |

No Composer step and no Node build are needed to run the web platform. Node is only used to build the Android apps.

---

## Getting started

### Requirements
- PHP **8.1+** with `pdo_mysql`, `mbstring`, `openssl`, `fileinfo`, `json` and `curl`
- MySQL **8** or MariaDB **10.6+**
- Apache with `mod_rewrite` (XAMPP, WAMP, LAMP), or any server that can serve `index.php`

### Install with the web installer (XAMPP)
1. Clone the repository into your web root:
   ```bash
   cd C:\xampp\htdocs        # or /opt/lampp/htdocs
   git clone https://github.com/claudebime34-hue/CREDORA-School-Management-System-and-Network-.git eduvora
   ```
2. Start Apache and MySQL, and create an empty `eduvora` database (utf8mb4).
3. Open **http://localhost/eduvora/install.php**, enter the base URL, the database credentials and the platform administrator account, and tick **Load demo data** if you want the demo schools.
4. The installer writes `config/config.php` with random secrets, creates the tables and seeds reference data.
5. **Delete `install.php`** in production.

### Install from the command line
```bash
php install.php --base=http://localhost/eduvora \
  --db-host=127.0.0.1 --db-user=root --db-pass= --db-name=eduvora \
  --admin-email=admin@eduvora.cm --admin-pass='Admin@2026' --demo
# add --force to drop and re-create an existing install
```

### Quick local run without Apache
```bash
php -S 127.0.0.1:8080 -t .
# then open http://127.0.0.1:8080/index.php
```

### Background jobs
Messages are sent right after each page view. To also send reminders (meetings, overdue library books, low stock) when nobody is using the site, schedule this every 5 minutes (Windows Task Scheduler or cron):
```bash
php cron.php
```

---

## Configuration (`config/config.php`)

`config/config.php` holds your secrets and is **not** in this repository. The installer creates it; `config/config.sample.php` documents every key.

| Key | Purpose |
|---|---|
| `base_url` | Public URL without a trailing slash |
| `app_key` | Secret used to sign links and tokens. Never share it; rotating it invalidates signed links |
| `default_language` | `en` or `fr` |
| `mail.driver` | `log` (writes `storage/logs/mail.log`) or `mail` |
| `sms.driver` | `log` (test) · `httpsms` (your Android phone + SIM) · `africastalking` · `twilio` |
| `sms.httpsms.webhook_secret` | httpSMS webhook signing key used to verify incoming SMS requests (at least 32 characters) |
| `whatsapp.driver` | `log` · `meta` (WhatsApp Cloud API, approved template) · `twilio` |
| `push.fcm_service_account` | Path to the Firebase service-account JSON, for push to the Android apps. Keep it outside the web root |
| `payments.mode` | `simulate` (full offline flow, no money moves) · `sandbox` · `live` (Campay) |
| `payments.campay_user/pass`, `payments.webhook_secret` | Campay credentials. Set the callback URL to `BASE_URL/index.php?r=api/payment_webhook` |
| `ai.provider` | `none` · `openai` (any compatible endpoint) · `anthropic` |
| `solver.engine` | `php` (built-in) or `ortools`, with automatic fall-back to `php` |
| `security.*` | Login lockout, idle timeout, My School launch-token lifetime |

To enable parent SMS self-service, set `sms.driver` to `httpsms`, configure `sms.httpsms.api_key`, `sms.httpsms.from`, and `sms.httpsms.webhook_secret`, then register the callback `BASE_URL/index.php?r=api/parent_sms_webhook` in httpSMS for the `message.phone.received` event and the school phone. Use the same signing key in both places, and enable **Send SMS alerts** in the school settings. For existing databases, run `php database/migrate_parent_sms_2026.php` once (and `php database/migrate_features_2026.php` first if the notification feature migration has not been applied). httpSMS sends a signed Bearer JWT and a CloudEvent JSON payload; CREDORA validates the signature and deduplicates each message before replying. ([httpSMS webhook setup](https://docs.httpsms.com/webhooks/introduction), [event payload](https://docs.httpsms.com/webhooks/events))

For existing databases that already use official exams, create the exam-preparation progress, quiz and correction tables with `php database/migrate_exam_prep_2026.php`. New installs also create these tables from `database/schema.sql`.

For existing databases, enable Connect teacher-development modules and mentoring-circle labels with `php database/migrate_teacher_training_2026.php`. New installs create these tables and fields from `database/schema.sql`.

To test SMS or WhatsApp delivery after entering your provider keys:
```bash
php alerts_test.php sms 6XXXXXXXX
php alerts_test.php whatsapp 6XXXXXXXX
```

### OR-Tools timetable service (optional)
```bash
pip install ortools
EDV_SOLVER_TOKEN=your-token python3 solver/solver.py --port 8765
```
Then set `solver.engine = 'ortools'`, `solver.url = 'http://127.0.0.1:8765/solve'` and `solver.token`.

---

## Android apps

The apps are thin, fast shells around the platform, with a native onboarding, push notifications and update checks. Their sources are in `mobile/`; see **[mobile/README.md](mobile/README.md)** for the full guide, including Firebase and SMS/WhatsApp provider setup.

```bash
cd mobile
npm install
node build.mjs            # builds all three apps → downloads/credora-*.apk
node build.mjs parent     # or just one
```

The release signing key (`mobile/keystore/`) and the Firebase files are deliberately **not** in this repository. Keep your own copies safe: Android only accepts updates signed with the same key.

---

## Demo accounts (password `Demo@2026`)

| Area | Email | Role |
|---|---|---|
| Platform | `admin@eduvora.cm` | Platform administrator (the password given to the installer) |
| CREDORA Demo College (code `DEMO`) | `admin@demo.cm` | Administrator |
| | `owner@demo.cm` | School owner (promoteur) |
| | `finance@demo.cm` | Finance |
| | `tabi@demo.cm`, `ngwa@demo.cm` … | Teachers |
| | `parent@demo.cm` | Parent of two children |
| | `parent2@demo.cm` | Parent with a pending (unverified) link |
| Collège Saint Michel (code `CSM`) | `admin@csm.cm` | Administrator (tenant-isolation demo) |
| Connect | `tabi@connect.cm` | Teacher linked to the demo school through My School |
| | `grace@`, `amina@`, `eric@`, `sonia@`, `paul@connect.cm` | Teachers |
| Careers | `recruit@demo.cm`, `hr@brightfuture.cm` | Verified institutions |
| | `admin@horizon.cm` | Institution pending verification |

School staff and parents sign in at **School sign in**; teachers and institutions at **CREDORA Connect**.

---

## Project structure

```
index.php              Front controller: index.php?r=<area>/<page>&a=<action>
install.php, cron.php  Installer · scheduled jobs (reminders, message queue)
app/bootstrap.php      Loads config, session and core libraries
app/core/              Database, auth, RBAC, i18n, audit, CSRF, views, uploads, JWT, payments,
                       notifications (push/SMS/WhatsApp), TOTP, offline sync, AI, solver
app/modules/sms/       School management (33 pages)
app/modules/connect/   CREDORA Connect           app/modules/careers/  CREDORA Careers
app/modules/oidc/      My School single sign-on  app/modules/api/      REST v1, webhooks, dispatcher
app/modules/site/      Public website            app/modules/platform/ Platform administration
app/vendor/            Dompdf
assets/                CSS, JS, images, vendored libraries
database/              Schema, seed data and migrations
lang/                  French dictionary
mobile/                Android apps (Capacitor): launcher, build script, tools
solver/                OR-Tools CP-SAT timetable service (Python)
tests/                 Smoke crawler and acceptance tests
docs/                  OpenAPI spec, requirements traceability, screenshots
```

Routes are whitelisted by regex, and files starting with `_` are libraries that cannot be routed to.

---

## Testing

```bash
php tests/smoke.php http://localhost/eduvora        # signs in as every demo role and crawls every page
php tests/acceptance.php http://localhost/eduvora   # acceptance criteria from the specification
```

The smoke crawler visits about 950 pages across every role and reports HTTP errors and PHP warnings. The acceptance suite checks the key business rules end to end: tenant isolation, the marks workflow, duplicate payment callbacks, My School revocation, AI fallback, “keep me signed in” and more.

See [`docs/TRACEABILITY.md`](docs/TRACEABILITY.md) for the requirement-to-code map and [`docs/openapi.yaml`](docs/openapi.yaml) for the REST API.

---

## Production checklist

- HTTPS only, and `env = production`
- Remove `install.php`
- Protect `config/` and `storage/` (the shipped `.htaccess` files do this on Apache; deny them explicitly on Nginx)
- Real Campay credentials and webhook secret, and real SMS/WhatsApp providers
- Schedule `php cron.php` every 5 minutes
- Nightly `mysqldump` and a backup of `storage/uploads`
- PHP-FPM with `opcache`

---

<p align="center">
  Developed by <b>CodeRoot Technologies</b> with Bime Claude &amp; 3T Tech<br>
  © CodeRoot Technologies. All rights reserved.
</p>
