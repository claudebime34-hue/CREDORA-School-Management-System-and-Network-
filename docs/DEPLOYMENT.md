# Deploying CREDORA to production

A checklist for putting CREDORA on a real server with a domain name. Work through it in order; every item matters for security or for messages reaching parents.

## 1. Server

| Need | Recommended |
|---|---|
| Hosting | A VPS (2 vCPU, 4 GB RAM to start) or cPanel hosting with PHP 8.2+ and SSH |
| PHP | 8.2 or 8.3 with `pdo_mysql`, `mbstring`, `openssl`, `fileinfo`, `curl`, `gd`, `zip` |
| Database | MySQL 8 or MariaDB 10.6+, utf8mb4 |
| Web server | Apache with `mod_rewrite`, `mod_headers`, `mod_deflate`, `mod_expires` |
| Domain + HTTPS | A domain (e.g. `credora.cm`) and a free Let’s Encrypt certificate |

PHP settings (`php.ini`): `opcache.enable=1`, `display_errors=Off`, `upload_max_filesize=20M`, `post_max_size=25M`, `memory_limit=256M`, `max_execution_time=120`.

## 2. Install

1. Upload the code (or `git clone` it) into the web root.
2. Create an empty database and a **dedicated database user** with a strong password (never `root`).
3. Open `https://your-domain/install.php` and install **without demo data**.
4. Delete `install.php`.
5. Make `storage/` writable by the web server, and nothing else.

## 3. `config/config.php`

| Setting | Production value |
|---|---|
| `base_url` | `https://your-domain` (no trailing slash) |
| `env` | `production`: hides errors from visitors and logs them to `storage/logs/` |
| `security_https` | `true`, once the certificate works: forces HTTPS, secure cookies, HSTS |
| `trust_proxy` | `true` only if the site sits behind Cloudflare or a proxy |
| `mail.driver` | `smtp`, with a real mailbox in `mail.smtp` (Gmail/Google Workspace app password, Zoho, Brevo, or your host’s mail server) |
| `payments.mode` | `live`, with Campay credentials and webhook secret |
| `sms.driver` / `whatsapp.driver` | Your provider (see `mobile/README.md`) |
| `push.fcm_service_account` | Path to the Firebase key, **outside** the web root |
| `backup.enabled` | `true`, with `backup.mysqldump` pointing to the mysqldump program |

Test each channel from the server:
```bash
php alerts_test.php email you@example.com
php alerts_test.php sms 6XXXXXXXX
```

### Updating an existing installation

After pulling new code, run the migration once (safe to repeat):
```bash
php database/migrate_features_2026.php
```

### USSD for parents (optional)

1. At Africa’s Talking: **USSD → Create channel**, choose a service code (shared codes like `*384*123#` are quickest; a dedicated short code needs operator approval).
2. Pick a long random key and set `'ussd' => ['enabled' => true, 'key' => '<your key>']` in `config/config.php`.
3. Set the channel’s callback URL to `https://your-domain/index.php?r=api/ussd&key=<your key>`.
4. Make sure each parent’s account has the phone number they will dial from.
5. Test from your own phone: the first call asks for a child’s date of birth (DDMMYYYY) and creates a 4-digit PIN.

## 4. Scheduled jobs

Run every 5 minutes (cron on Linux, Task Scheduler on Windows):
```bash
php /path/to/credora/cron.php
```
This sends queued SMS, WhatsApp and push messages, meeting and library reminders, **instalment reminders and late notices**, low-stock alerts, and the **daily database backup** (kept for 14 days in `storage/backups/`).

Copy `storage/backups/` and `storage/uploads/` to another place (another server, Google Drive, an external disk) at least weekly. A backup on the same server does not survive a server failure.

## 5. Mobile apps

Edit `mobile/apps.json`: set `server` to `https://your-domain`, raise `version`/`build`, then `node build.mjs`. The apps currently point to a LAN test address and allow plain HTTP; the rebuild switches them to HTTPS.

## 6. Before opening to schools

- [ ] Sign in as the platform administrator and **change the password**; turn on two-step sign-in.
- [ ] In each school’s Settings, turn on “Require two-step sign-in” for administrators and finance.
- [ ] Make one small real Mobile Money payment and check that the receipt is issued.
- [ ] Send yourself a test SMS, WhatsApp message and email.
- [ ] Check `https://your-domain/.git/config` and `https://your-domain/config/config.php` return **403**.
- [ ] Run the tests against a staging copy: `php tests/smoke.php https://staging-domain`.

## 7. Watching it

- Errors: `storage/logs/error.log` and `storage/logs/php-error.log` (each visitor-facing error shows a reference code that appears in the log).
- Messages: Communication → Delivery log, in each school.
- Rotate or empty `storage/logs/*.log` monthly.
