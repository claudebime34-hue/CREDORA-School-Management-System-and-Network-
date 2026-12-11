<?php
/** General helpers: escaping, URLs, input, flash, CSRF, formatting, pagination. */

function e($v): string
{
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function base_url(string $path = ''): string
{
    $base = rtrim((string)config('base_url'), '/');
    // A local base_url (localhost) is useless to other devices: while it is set, links in e-mails and
    // share buttons use the address the visitor actually used (e.g. the PC's Wi-Fi IP). A real domain always wins.
    if (PHP_SAPI !== 'cli' && !empty($_SERVER['HTTP_HOST']) && in_array(parse_url($base, PHP_URL_HOST), ['localhost', '127.0.0.1'], true)) {
        $base = request_base_url();
    }
    return $base . '/' . ltrim($path, '/');
}

/** Build an app URL: url('sms/students', ['a'=>'view','id'=>3]) */
function url(string $route = '', array $params = []): string
{
    $q = http_build_query($params);
    if ($route !== '' && preg_match('#^[a-z/_]+$#', $route)) return 'index.php?r=' . $route . ($q ? '&' . $q : '');
    if ($route !== '') $q = http_build_query(['r' => $route] + $params);
    return 'index.php' . ($q ? '?' . $q : '');
}

function asset(string $p): string
{
    // Version by file time: an updated CSS/JS file gets a new URL, so browsers and the service worker fetch it
    $p = ltrim($p, '/');
    return 'assets/' . $p . '?v=' . (@filemtime(EDV_ROOT . '/assets/' . $p) ?: EDV_VERSION);
}

function redirect(string $to): never
{
    // A form that failed: keep what was typed (never passwords or codes) and which fields were wrong,
    // so the page that comes back refills the form and points at the mistakes instead of starting over.
    if (is_post() && !empty($GLOBALS['_post_failed'])) {
        $clean = function ($v, $k = '') use (&$clean) {
            if (preg_match('/pass|_csrf|token|secret|pin|otp|code$/i', (string)$k)) return null;
            if (is_array($v)) { $o = []; foreach (array_slice($v, 0, 200, true) as $kk => $vv) { $c = $clean($vv, $kk); if ($c !== null) $o[$kk] = $c; } return $o; }
            return mb_substr((string)$v, 0, 5000);
        };
        $data = [];
        foreach ($_POST as $k => $v) { $c = $clean($v, $k); if ($c !== null) $data[$k] = $c; }
        $_SESSION['_old_form'] = ['data' => $data, 'fields' => $GLOBALS['_field_errors'] ?? [], 'action' => (string)($_SERVER['REQUEST_URI'] ?? ''), 'at' => time()];
    }
    header('Location: ' . $to);
    exit;
}

/** Mark one form field as wrong; the form comes back filled in, with this message under the field. */
function field_error(string $name, string $msg): void
{
    $GLOBALS['_field_errors'][$name] = $msg;
    flash('error', $msg);
}

function back(): never
{
    $ref = $_SERVER['HTTP_REFERER'] ?? '';
    // Only follow same-host referrers (open-redirect safe)
    if ($ref && parse_url($ref, PHP_URL_HOST) === ($_SERVER['HTTP_HOST'] ?? '')) redirect($ref);
    redirect(url());
}

function is_post(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

function input(string $k, $default = null)
{
    $v = $_POST[$k] ?? $_GET[$k] ?? $default;
    return is_string($v) ? trim($v) : $v;
}

function post(string $k, $default = null)
{
    $v = $_POST[$k] ?? $default;
    return is_string($v) ? trim($v) : $v;
}

function get(string $k, $default = null)
{
    $v = $_GET[$k] ?? $default;
    return is_string($v) ? trim($v) : $v;
}

function int_in(string $k, int $default = 0): int
{
    $v = input($k);
    return is_numeric($v) ? (int)$v : $default;
}

function action(): string
{
    $a = (string) get('a', 'index');
    return preg_match('/^[a-z_]+$/', $a) ? $a : 'index';
}

function flash(string $type, string $msg): void
{
    if ($type === 'error') $GLOBALS['_post_failed'] = true;
    $_SESSION['_flash'][] = [$type, $msg];
}

function flashes(): array
{
    $f = $_SESSION['_flash'] ?? [];
    unset($_SESSION['_flash']);
    return $f;
}

function csrf_token(): string
{
    if (empty($_SESSION['_csrf'])) $_SESSION['_csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['_csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
}

/** Routes whose forms teachers can fill offline and send later (attendance, marks). */
const OFFLINE_SYNC_ROUTES = ['sms/attendance' => ['save'], 'sms/marks' => ['save']];

/** Per-user key for replaying forms saved offline (the session's CSRF token may have changed by then).
 *  Bound to the account and its session epoch (password change = invalid); valid this week and last week. */
function offline_token(?int $week = null): string
{
    $week ??= (int) date('oW');
    $u = sms_user();
    return $u ? hash_hmac('sha256', 'offline|' . $u['id'] . '|' . $u['session_epoch'] . '|' . $week, (string) config('app_key')) : '';
}

function offline_token_ok(string $t): bool
{
    $r = (string) get('r', '');
    if ($t === '' || !sms_user() || !in_array((string) get('a', ''), OFFLINE_SYNC_ROUTES[$r] ?? [], true)) return false;
    foreach ([(int) date('oW'), (int) date('oW', strtotime('-7 days'))] as $w) if (hash_equals(offline_token($w), $t)) return true;
    return false;
}

function csrf_check(): void
{
    if (!empty($_SERVER['HTTP_X_OFFLINE_TOKEN']) && offline_token_ok((string) $_SERVER['HTTP_X_OFFLINE_TOKEN'])) return;
    $t = $_POST['_csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!is_string($t) || !hash_equals(csrf_token(), $t)) {
        audit('security.csrf_failed', null, null, 'denied');
        http_response_code(403); // (419 is non-standard: Apache turned it into a 500)
        exit(t('Your session expired or the form was tampered with. Please go back and try again.'));
    }
}

/** Require a POST with valid CSRF token. */
function require_post(): void
{
    if (!is_post()) { http_response_code(405); exit('Method not allowed'); }
    csrf_check();
}

function abort(int $code, string $msg = ''): never
{
    http_response_code($code);
    $title = [403 => t('Access denied'), 404 => t('Not found'), 402 => t('Upgrade required')][$code] ?? t('Error');
    if (function_exists('render_error')) render_error($code, $title, $msg);
    exit($title . ' ' . e($msg));
}

function json_out($data, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function rand_token(int $bytes = 16): string
{
    return bin2hex(random_bytes($bytes));
}

function money($amount, ?string $cur = null): string
{
    $cur = $cur ?? (function_exists('school') && school() ? school()['currency'] : 'XAF');
    $n = number_format((float)$amount, 0, ',', ' ');
    return $cur === 'XAF' ? $n . ' FCFA' : $cur . ' ' . $n;
}

function fdate($d, bool $time = false): string
{
    if (!$d) return '—';
    $ts = is_numeric($d) ? (int)$d : strtotime((string)$d);
    if (!$ts) return '—';
    // Locale-aware: dd/mm/yyyy (Cameroon) in both languages
    return date($time ? 'd/m/Y H:i' : 'd/m/Y', $ts);
}

function ago($d): string
{
    $s = time() - strtotime((string)$d);
    if ($s < 60) return t('just now');
    if ($s < 3600) return floor($s / 60) . ' ' . t('min');
    if ($s < 86400) return floor($s / 3600) . ' h';
    if ($s < 604800) return floor($s / 86400) . ' ' . t('d');
    return fdate($d);
}

function slugify(string $s): string
{
    $s = strtolower(trim(preg_replace('/[^A-Za-z0-9]+/', '-', iconv('UTF-8', 'ASCII//TRANSLIT', $s) ?: $s), '-'));
    return $s ?: 'item';
}

function client_ip(): string
{
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 0, 45);
}

/** Simple paginator. Returns [offset, limit, page]. */
function pager(int $perPage = 25): array
{
    $page = max(1, int_in('p', 1));
    return [($page - 1) * $perPage, $perPage, $page];
}

function pager_links(int $total, int $perPage, int $page): string
{
    $pages = (int) ceil($total / max(1, $perPage));
    if ($pages <= 1) return '';
    $qs = $_GET;
    $h = '<nav><ul class="pagination pagination-sm">';
    for ($i = max(1, $page - 4); $i <= min($pages, $page + 4); $i++) {
        $qs['p'] = $i;
        $h .= '<li class="page-item' . ($i === $page ? ' active' : '') . '"><a class="page-link" href="index.php?' . e(http_build_query($qs)) . '">' . $i . '</a></li>';
    }
    return $h . '</ul></nav>';
}

function sel(array $options, $current, bool $blank = true, string $blankLabel = '—'): string
{
    $h = $blank ? '<option value="">' . e($blankLabel) . '</option>' : '';
    foreach ($options as $k => $v) {
        $h .= '<option value="' . e($k) . '"' . ((string)$k === (string)$current ? ' selected' : '') . '>' . e($v) . '</option>';
    }
    return $h;
}

function pairs(string $sql, array $params = []): array
{
    $out = [];
    foreach (q($sql, $params)->fetchAll(PDO::FETCH_NUM) as $r) $out[$r[0]] = $r[1];
    return $out;
}

function badge(string $status): string
{
    $map = [
        'active' => 'success', 'verified' => 'success', 'paid' => 'success', 'approved' => 'success', 'published' => 'success', 'accepted' => 'success', 'present' => 'success', 'graded' => 'success', 'ok' => 'success', 'enrolled' => 'success',
        'pending' => 'warning', 'partial' => 'warning', 'draft' => 'secondary', 'submitted' => 'info', 'under_review' => 'info', 'received' => 'info', 'late' => 'warning', 'shortlisted' => 'primary', 'interview' => 'primary', 'requested' => 'warning',
        'rejected' => 'danger', 'absent' => 'danger', 'revoked' => 'danger', 'failed' => 'danger', 'void' => 'dark', 'reversed' => 'dark', 'unpaid' => 'danger', 'returned' => 'warning', 'suspended' => 'danger', 'infeasible' => 'danger', 'missing' => 'danger', 'excused' => 'info', 'archived' => 'dark', 'closed' => 'dark', 'paused' => 'warning', 'withdrawn' => 'secondary',
    ];
    return '<span class="badge text-bg-' . ($map[$status] ?? 'secondary') . '">' . e(t(ucfirst(str_replace('_', ' ', $status)))) . '</span>';
}

function initials(string $name): string
{
    $p = preg_split('/\s+/', trim($name));
    return strtoupper(mb_substr($p[0] ?? '?', 0, 1) . mb_substr($p[count($p) - 1] ?? '', 0, 1));
}

function avatar(?string $photo, string $name, int $size = 40): string
{
    if ($photo) return '<img src="' . e(file_url($photo)) . '" class="rounded-circle object-fit-cover" width="' . $size . '" height="' . $size . '" alt="">';
    return '<span class="avatar-fallback" style="width:' . $size . 'px;height:' . $size . 'px;font-size:' . (int)($size / 2.6) . 'px">' . e(initials($name)) . '</span>';
}

function day_name(int $d): string
{
    return t([1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'][$d] ?? '?');
}

/** Stream a CSV download (Excel-compatible, UTF-8 BOM). */
function csv_download(string $filename, array $header, array $rows): never
{
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $filename) . '"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, $header);
    foreach ($rows as $r) {
        // Neutralise spreadsheet formula injection
        $r = array_map(fn($v) => is_string($v) && $v !== '' && in_array($v[0], ['=', '+', '-', '@'], true) && !is_numeric($v) ? "'" . $v : $v, array_values($r));
        fputcsv($out, $r);
    }
    fclose($out);
    exit;
}

function log_line(string $file, string $line): void
{
    @file_put_contents(EDV_ROOT . '/storage/logs/' . $file, '[' . date('Y-m-d H:i:s') . '] ' . $line . PHP_EOL, FILE_APPEND | LOCK_EX);
}
