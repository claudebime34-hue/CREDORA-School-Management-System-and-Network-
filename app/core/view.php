<?php
/** Layouts and UI components (SRS 16). Brand: royal blue #1F47C9, gold #FFB400, Poppins + Inter. */

function html_head(string $title, string $extraHead = ''): void
{
    ?><!doctype html>
<html lang="<?= e(lang()) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#1F47C9">
<?php if (sms_user() && array_intersect(sms_roles(), ['teacher', 'admin'])): ?><meta name="offline-token" content="<?= e(offline_token()) ?>"><?php endif; ?>
<title><?= e($title) ?> · CREDORA</title>
<script>document.documentElement.classList.add('js'<?= in_app() ? ", 'in-app'" : '' ?>)</script>
<link rel="manifest" href="manifest.webmanifest">
<link rel="icon" href="assets/img/favicon.png" type="image/png">
<link rel="apple-touch-icon" href="assets/img/logo-192.png">
<link href="<?= asset('vendor/fonts/fonts.css') ?>" rel="stylesheet">
<link href="<?= asset('vendor/bootstrap/bootstrap.min.css') ?>" rel="stylesheet">
<link href="<?= asset('vendor/bootstrap-icons/bootstrap-icons.min.css') ?>" rel="stylesheet">
<link href="<?= asset('css/app.css') ?>" rel="stylesheet">
<link href="<?= asset('css/site.css') ?>" rel="stylesheet">
<?= $extraHead ?>
</head>
<?php
}

function html_foot(): void
{
    echo app_update_banner();
    // A form that failed comes back filled in, with its wrong fields marked (assets/js/app.js reads this)
    $old = $_SESSION['_old_form'] ?? null;
    unset($_SESSION['_old_form']);
    if ($old && !is_post() && time() - (int)$old['at'] < 900) echo '<script type="application/json" id="edv-old-form">' . json_encode(['data' => $old['data'], 'fields' => $old['fields'], 'action' => $old['action'] ?? ''],JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) . '</script>';
    ?>
<script src="<?= asset('vendor/bootstrap/bootstrap.bundle.min.js') ?>"></script>
<script src="<?= asset('vendor/chartjs/chart.umd.min.js') ?>"></script>
<script src="<?= asset('js/app.js') ?>"></script>
</body></html><?php
}

function flash_html(): string
{
    $h = '';
    foreach (flashes() as [$type, $msg]) {
        $cls = ['success' => 'success', 'error' => 'danger', 'warning' => 'warning', 'info' => 'info'][$type] ?? 'info';
        $h .= '<div class="alert alert-' . $cls . ' alert-dismissible fade show" role="alert">' . e($msg) . '<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="' . e(t('Close')) . '"></button></div>';
    }
    return $h;
}

function lang_toggle(): string
{
    $other = lang() === 'en' ? 'fr' : 'en';
    return '<a class="btn btn-sm btn-outline-secondary lang-toggle" href="' . e(lang_switch_url($other)) . '" title="' . e(t('Switch language')) . '"><i class="bi bi-translate"></i> ' . strtoupper($other) . '</a>';
}

/** SMS navigation per role (SRS 16.1). */
function sms_nav(): array
{
    $r = role();
    $N = fn($label, $route, $icon, $params = []) => ['label' => t($label), 'url' => url($route, $params), 'route' => $route, 'icon' => $icon];
    switch ($r) {
        case 'admin':
            return [
                $N('Dashboard', 'sms/dashboard', 'speedometer2'), $N('Students', 'sms/students', 'people'), $N('Admissions', 'sms/admissions', 'person-plus'),
                $N('Staff', 'sms/staff', 'person-badge'), $N('Academic Setup', 'sms/academic', 'diagram-3'), $N('Timetable', 'sms/timetable', 'calendar3-week'),
                $N('Attendance', 'sms/attendance', 'check2-square'), $N('Lessons', 'sms/lessons', 'journal-text'), $N('Assignments', 'sms/assignments', 'clipboard-check'),
                $N('Exams', 'sms/exams', 'pencil-square'), $N('Results', 'sms/results', 'award'), $N('Calendar', 'sms/calendar', 'calendar-event'),
                $N('Communications', 'sms/comms', 'megaphone'), $N('Reports', 'sms/reports', 'bar-chart'), $N('Documents', 'sms/documents', 'folder2-open'),
                $N('Official exams', 'sms/official', 'journal-check'), $N('Conduct', 'sms/conduct', 'flag'), $N('Early warning', 'sms/risk', 'activity'), $N('Meetings', 'sms/meetings', 'calendar2-check'), $N('School operations', 'sms/operations', 'building-gear'),
                $N('Settings', 'sms/settings', 'gear'), $N('School setup', 'sms/setup', 'rocket-takeoff'),
            ];
        case 'owner':
            return [
                $N('Executive Dashboard', 'sms/dashboard', 'speedometer2'), $N('Enrollment', 'sms/students', 'people'), $N('Academic Performance', 'sms/results', 'award', ['a' => 'analytics']),
                $N('Staff Overview', 'sms/staff', 'person-badge'), $N('Finance Summary', 'sms/finance', 'cash-coin'), $N('Payment plans', 'sms/plans', 'calendar2-range'), $N('Budgets', 'sms/finance', 'pie-chart', ['a' => 'budgets']),
                $N('Reports', 'sms/reports', 'bar-chart'), $N('Documents', 'sms/documents', 'folder2-open'), $N('Audit', 'sms/audit', 'shield-check'), $N('Governance', 'sms/dashboard', 'bank', ['a' => 'governance']),
                $N('Communications', 'sms/comms', 'megaphone'), $N('Early warning', 'sms/risk', 'activity'), $N('Conduct', 'sms/conduct', 'flag'), $N('School operations', 'sms/operations', 'building-gear'),
            ];
        case 'finance':
            return [
                $N('Finance Dashboard', 'sms/dashboard', 'speedometer2'), $N('Fee Setup', 'sms/finance', 'sliders', ['a' => 'fees']), $N('Invoices', 'sms/finance', 'receipt', ['a' => 'invoices']),
                $N('Payments', 'sms/finance', 'credit-card', ['a' => 'payments']), $N('Payment plans', 'sms/plans', 'calendar2-range'), $N('Receipts', 'sms/finance', 'file-earmark-check', ['a' => 'receipts']), $N('Refunds', 'sms/finance', 'arrow-counterclockwise', ['a' => 'refunds']),
                $N('Expenses', 'sms/finance', 'wallet2', ['a' => 'expenses']), $N('Suppliers', 'sms/finance', 'truck', ['a' => 'suppliers']), $N('Reconciliation', 'sms/finance', 'check2-all', ['a' => 'reconcile']),
                $N('Payroll', 'sms/payroll', 'people-fill'), $N('Reports', 'sms/reports', 'bar-chart'), $N('Documents', 'sms/documents', 'folder2-open'), $N('Communications', 'sms/comms', 'megaphone'),
                $N('School operations', 'sms/operations', 'building-gear'),
            ];
        case 'parent':
            return [
                $N('My Children', 'sms/dashboard', 'people'), $N('Attendance', 'sms/parent', 'check2-square', ['a' => 'attendance']), $N('Timetable', 'sms/parent', 'calendar3-week', ['a' => 'timetable']),
                $N('Results', 'sms/parent', 'award', ['a' => 'results']), $N('Assignments', 'sms/parent', 'clipboard-check', ['a' => 'assignments']), $N('Fees', 'sms/parent', 'receipt', ['a' => 'fees']),
                $N('Payments', 'sms/parent', 'credit-card', ['a' => 'payments']), $N('Notices', 'sms/comms', 'megaphone'), $N('Calendar', 'sms/calendar', 'calendar-event'), $N('Messages', 'sms/messages', 'chat-dots'),
                $N('Meetings', 'sms/meetings', 'calendar2-check'), $N('Conduct', 'sms/conduct', 'flag'),
            ];
        case 'teacher':
            return [
                $N('Dashboard', 'sms/dashboard', 'speedometer2'), $N('My Classes', 'sms/teacher', 'easel'), $N('Timetable', 'sms/timetable', 'calendar3-week', ['a' => 'mine']),
                $N('Attendance', 'sms/attendance', 'check2-square'), $N('Lesson Plans', 'sms/lessons', 'journal-text'), $N('Resources', 'sms/lessons', 'folder2-open', ['kind' => 'resource']),
                $N('Assignments', 'sms/assignments', 'clipboard-check'), $N('Exams', 'sms/marks', 'pencil-square', ['a' => 'exams']), $N('Marks', 'sms/marks', '123'),
                $N('Parent Communication', 'sms/messages', 'chat-dots'), $N('Meetings', 'sms/meetings', 'calendar2-check'), $N('Conduct', 'sms/conduct', 'flag'), $N('Early warning', 'sms/risk', 'activity'),
                $N('Leave Requests', 'sms/teacher', 'calendar-x', ['a' => 'leave']),
            ];
    }
    return [];
}

function sms_layout_start(string $title, string $subtitle = ''): void
{
    $u = sms_user();
    $s = school();
    $nav = sms_nav();
    if (!empty($s['group_id']) && in_array(role(), ['admin', 'owner'], true)) $nav[] = ['label' => t('Campuses'), 'url' => url('sms/campuses'), 'route' => 'sms/campuses', 'icon' => 'buildings'];
    $cur = get('r', '');
    $curA = get('a', '');
    html_head($title, school_theme_css());
    $unread = unread_count('sms', uid());
    ?>
<body class="app-sms">
<a class="visually-hidden-focusable skip-link" href="#main"><?= e(t('Skip to content')) ?></a>
<div class="d-flex">
  <nav class="sidebar d-none d-lg-flex flex-column" aria-label="<?= e(t('Main menu')) ?>">
    <a href="<?= e(url('sms/dashboard')) ?>" class="brand d-flex align-items-center gap-2 px-3 py-3 text-decoration-none">
      <?php if (!empty($s['logo'])): ?><img src="<?= e(file_url($s['logo'])) ?>" alt="" width="34" height="34" class="rounded bg-white p-1"><?php else: ?><span class="brand-mark">C</span><?php endif; ?>
      <span><span class="d-block fw-semibold text-white small lh-1"><?= e($s['name'] ?? 'CREDORA') ?></span><span class="text-white-50 x-small"><?= !empty($s['campus_name']) ? e($s['campus_name']) . ' · ' : 'CREDORA · ' ?><?= e(role_label(role() ?? '')) ?></span></span>
    </a>
    <div class="flex-grow-1 overflow-auto pb-3">
      <?php foreach ($nav as $n):
          parse_str((string)parse_url($n['url'], PHP_URL_QUERY), $qs);
          $active = ($qs['r'] ?? '') === $cur && (($qs['a'] ?? '') === $curA || (!isset($qs['a']) && $curA === '' ));
      ?>
        <a href="<?= e($n['url']) ?>" class="nav-item-link<?= $active ? ' active' : '' ?>"<?= $active ? ' aria-current="page"' : '' ?>><i class="bi bi-<?= e($n['icon']) ?>"></i><span><?= e($n['label']) ?></span></a>
      <?php endforeach; ?>
    </div>
    <div class="px-3 py-2 x-small text-white-50 border-top border-white border-opacity-10">CREDORA v<?= EDV_VERSION ?> · CodeRoot Technologies</div>
  </nav>
  <div class="flex-grow-1 min-vw-0">
    <header class="topbar d-flex align-items-center gap-2 px-3 py-2 sticky-top">
      <button class="btn btn-light d-lg-none" data-bs-toggle="offcanvas" data-bs-target="#mnav" aria-label="<?= e(t('Menu')) ?>"><i class="bi bi-list"></i></button>
      <div class="me-auto">
        <h1 class="h5 mb-0 page-title"><?= e($title) ?></h1>
        <?php if ($subtitle): ?><div class="small text-muted"><?= e($subtitle) ?></div><?php endif; ?>
      </div>
      <?php if (count(sms_roles()) > 1): ?>
        <form method="post" action="<?= e(url('sms/auth', ['a' => 'switch_role'])) ?>" class="d-none d-md-block">
          <?= csrf_field() ?>
          <select name="role" class="form-select form-select-sm" onchange="this.form.submit()" aria-label="<?= e(t('Switch role')) ?>">
            <?php foreach (sms_roles() as $r): ?><option value="<?= e($r) ?>"<?= $r === role() ? ' selected' : '' ?>><?= e(role_label($r)) ?></option><?php endforeach; ?>
          </select>
        </form>
      <?php endif; ?>
      <?= lang_toggle() ?>
      <a class="btn btn-sm btn-light position-relative" href="<?= e(url('sms/notifications')) ?>" aria-label="<?= e(t('Notifications')) ?>"><i class="bi bi-bell"></i><?php if ($unread): ?><span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger"><?= $unread ?></span><?php endif; ?></a>
      <div class="dropdown">
        <button class="btn btn-sm btn-light dropdown-toggle d-flex align-items-center gap-2" data-bs-toggle="dropdown"><?= avatar(null, $u['name'], 26) ?><span class="d-none d-md-inline"><?= e($u['name']) ?></span></button>
        <ul class="dropdown-menu dropdown-menu-end">
          <li><span class="dropdown-item-text small text-muted"><?= e($u['email']) ?></span></li>
          <?php if (!empty($_SESSION['sms_via_sso'])): ?><li><span class="dropdown-item-text small"><i class="bi bi-link-45deg"></i> <?= e(t('Opened via My School')) ?></span></li><?php endif; ?>
          <li><a class="dropdown-item" href="<?= e(url('sms/profile')) ?>"><i class="bi bi-person"></i> <?= e(t('My account')) ?></a></li>
          <li><a class="dropdown-item" href="<?= e(url('sms/messages')) ?>"><i class="bi bi-chat-dots"></i> <?= e(t('Messages')) ?></a></li>
          <?php if (!empty($_SESSION['pu_id'])): ?><li><a class="dropdown-item" href="<?= e(url('connect/myschool')) ?>"><i class="bi bi-arrow-left-right"></i> <?= e(t('Back to CREDORA Connect')) ?></a></li><?php endif; ?>
          <li><hr class="dropdown-divider"></li>
          <li><form method="post" action="<?= e(url('sms/auth', ['a' => 'logout'])) ?>"><?= csrf_field() ?><button class="dropdown-item text-danger"><i class="bi bi-box-arrow-right"></i> <?= e(t('Sign out')) ?></button></form></li>
        </ul>
      </div>
    </header>
    <div class="offcanvas offcanvas-start sidebar-mobile" tabindex="-1" id="mnav">
      <div class="offcanvas-header"><h2 class="offcanvas-title h6 text-white"><?= e($s['name'] ?? '') ?></h2><button class="btn-close btn-close-white" data-bs-dismiss="offcanvas" aria-label="<?= e(t('Close')) ?>"></button></div>
      <div class="offcanvas-body p-0">
        <?php foreach ($nav as $n): ?><a href="<?= e($n['url']) ?>" class="nav-item-link"><i class="bi bi-<?= e($n['icon']) ?>"></i><span><?= e($n['label']) ?></span></a><?php endforeach; ?>
      </div>
    </div>
    <main id="main" class="p-3 p-md-4">
      <?= flash_html() ?>
<?php
}

function sms_layout_end(): void
{
    echo '</main>' . (in_app() ? '' : '<footer class="px-4 py-3 small text-muted border-top">© ' . date('Y') . ' CREDORA — ' . e(t('Smarter Schools. Better Management')) . ' · ' . e(t('Developed by CodeRoot Technologies')) . '</footer>') . '</div></div>' . sms_app_tabbar() . demo_banner() . support_banner();
    html_foot();
}

/** Platform administration console: its own layout (no Connect bar). */
function platform_layout_start(string $title, string $active, string $subtitle = ''): void
{
    $me = pu();
    html_head($title . ' · ' . t('Platform'));
    $groups = [
        'Overview' => [['overview', 'speedometer2', 'Dashboard'], ['analytics', 'graph-up-arrow', 'Schools analytics'], ['reports', 'file-earmark-pdf', 'Reports (PDF)']],
        'Schools' => [['schools', 'building', 'Schools'], ['groups', 'buildings', 'Groups & campuses'], ['verify', 'patch-check', 'Verification']],
        'CREDORA Connect' => [['users', 'people', 'Members'], ['profiles', 'trophy', 'Best profiles'], ['content', 'chat-square-text', 'Posts'], ['jobs', 'briefcase', 'Jobs'], ['moderation', 'flag', 'Reports & moderation']],
        'Revenue & plans' => [['plans', 'tags', 'Plans & prices']],
        'System' => [['audit', 'shield-check', 'Audit log'], ['ai', 'stars', 'AI governance'], ['integration', 'diagram-3', 'Integration']],
    ];
    $badge = ['moderation' => (int) val("SELECT COUNT(*) FROM content_reports WHERE status='open'"), 'verify' => (int) val("SELECT COUNT(*) FROM verification_cases WHERE status='pending'")];
    ?>
<body class="app-platform">
<a class="visually-hidden-focusable skip-link" href="#main"><?= e(t('Skip to content')) ?></a>
<div class="d-flex">
  <nav class="pf-sidebar d-none d-lg-flex flex-column" aria-label="<?= e(t('Platform menu')) ?>">
    <a class="pf-brand" href="<?= e(url('platform/admin')) ?>"><span class="brand-mark">C</span><span><b>CREDORA</b><small><?= e(t('Platform console')) ?></small></span></a>
    <div class="flex-grow-1 overflow-auto pb-3">
      <?php foreach ($groups as $g => $items): ?><div class="pf-group"><?= e(t($g)) ?></div>
        <?php foreach ($items as [$k, $ic, $l]): ?><a class="pf-link<?= $active === $k ? ' active' : '' ?>" href="<?= e(url('platform/admin', ['tab' => $k])) ?>"><i class="bi bi-<?= $ic ?>"></i><span><?= e(t($l)) ?></span><?php if (!empty($badge[$k])): ?><em><?= (int)$badge[$k] ?></em><?php endif; ?></a><?php endforeach; ?>
      <?php endforeach; ?>
    </div>
    <div class="pf-foot">CREDORA v<?= e(EDV_VERSION) ?></div>
  </nav>
  <div class="flex-grow-1 min-vw-0">
    <header class="pf-top d-flex align-items-center gap-2 px-3 py-2 sticky-top">
      <div class="dropdown d-lg-none"><button class="btn btn-light" data-bs-toggle="dropdown" aria-label="<?= e(t('Menu')) ?>"><i class="bi bi-list"></i></button><ul class="dropdown-menu"><?php foreach ($groups as $items) foreach ($items as [$k, $ic, $l]): ?><li><a class="dropdown-item" href="<?= e(url('platform/admin', ['tab' => $k])) ?>"><i class="bi bi-<?= $ic ?> me-2"></i><?= e(t($l)) ?></a></li><?php endforeach; ?></ul></div>
      <div class="me-auto min-vw-0"><h1 class="h5 mb-0 page-title"><?= e($title) ?></h1><?php if ($subtitle): ?><div class="small text-muted"><?= e($subtitle) ?></div><?php endif; ?></div>
      <?= lang_toggle() ?>
      <a class="btn btn-sm btn-light" href="<?= e(url('connect/feed')) ?>" title="<?= e(t('Open CREDORA Connect')) ?>"><i class="bi bi-box-arrow-up-right"></i><span class="d-none d-md-inline"> Connect</span></a>
      <div class="dropdown"><button class="btn btn-sm btn-light dropdown-toggle" data-bs-toggle="dropdown"><i class="bi bi-shield-lock"></i> <span class="d-none d-md-inline"><?= e($me['name'] ?? '') ?></span></button>
        <ul class="dropdown-menu dropdown-menu-end"><li><span class="dropdown-item-text small text-muted"><?= e($me['email'] ?? '') ?></span></li><li><hr class="dropdown-divider"></li><li><form method="post" action="<?= e(url('connect/auth', ['a' => 'logout'])) ?>"><?= csrf_field() ?><button class="dropdown-item text-danger"><?= e(t('Sign out')) ?></button></form></li></ul></div>
    </header>
    <main id="main" class="p-3 p-md-4">
      <?= flash_html() ?>
<?php
}

function platform_layout_end(): void
{
    echo '</main></div></div>';
    html_foot();
}

/** Banner shown while a platform administrator uses support access inside a school. */
function support_banner(): string
{
    $sp = $_SESSION['support'] ?? null;
    if (!$sp || (int)($_SESSION['sms_school'] ?? 0) !== (int)$sp['school']) return '';
    return '<div class="demo-bar support-bar no-print" role="region"><span class="demo-pill"><i class="bi bi-life-preserver"></i> ' . e(t('SUPPORT')) . '</span><span class="demo-text">' . e(t('Support session by :n — :r. Recorded in the audit log.', ['n' => $sp['name'], 'r' => $sp['reason']])) . '</span><form method="post" action="' . e(url('platform/admin', ['a' => 'support_exit'])) . '">' . csrf_field() . '<button class="demo-btn gold">' . e(t('End support session')) . '</button></form></div>';
}

/** Public website pages (marketing site, auth, public careers). $hero=true when the page opens on a dark photo header. */
function public_layout_start(string $title, bool $hero = false): void
{
    html_head($title);
    $cur = (string) get('r', '');
    $links = [['Home', ''], ['Features', 'site/features'], ['Solutions', 'site/solutions'], ['Pricing', 'site/pricing'], ['Careers', 'careers/jobs'], ['About', 'site/about'], ['Contact', 'site/contact']];
    ?>
<body class="app-public<?= $hero && !in_app() ? ' has-hero' : '' ?>">
<a class="visually-hidden-focusable skip-link" href="#main"><?= e(t('Skip to content')) ?></a>
<div class="site-bg" aria-hidden="true"><span class="blob b1"></span><span class="blob b2"></span><span class="blob b3"></span></div>
<?php if (in_app()): // Inside the mobile apps: brand and language only, no marketing navigation ?>
<nav class="navbar site-nav app-nav fixed-top no-print" aria-label="<?= e(t('Main navigation')) ?>">
  <div class="container-xl">
    <span class="navbar-brand d-flex align-items-center gap-2"><span class="brand-mark">C</span><span class="fw-bold">CREDORA</span></span>
    <?= lang_toggle() ?>
  </div>
</nav>
<div id="main" class="site-main">
<?php return; endif; ?>
<?= app_smart_banner() ?>
<nav class="navbar navbar-expand-lg site-nav fixed-top no-print<?= $hero ? ' on-hero' : '' ?>" aria-label="<?= e(t('Main navigation')) ?>">
  <div class="container-xl">
    <a class="navbar-brand d-flex align-items-center gap-2" href="index.php"><span class="brand-mark">C</span><span class="fw-bold">CREDORA</span></a>
    <button class="navbar-toggler border-0" type="button" data-bs-toggle="collapse" data-bs-target="#sitenav" aria-controls="sitenav" aria-expanded="false" aria-label="<?= e(t('Menu')) ?>"><i class="bi bi-list fs-3"></i></button>
    <div class="collapse navbar-collapse" id="sitenav">
      <ul class="navbar-nav mx-auto">
        <?php foreach ($links as [$l, $r]): ?><li class="nav-item"><a class="nav-link<?= $cur === $r ? ' active' : '' ?>" href="<?= e($r === '' ? 'index.php' : url($r)) ?>"><?= e(t($l)) ?></a></li><?php endforeach; ?>
      </ul>
      <div class="d-flex align-items-center gap-2 py-2 py-lg-0">
        <?= lang_toggle() ?>
        <div class="dropdown">
          <button class="btn btn-sm btn-glass dropdown-toggle" data-bs-toggle="dropdown"><i class="bi bi-person-plus"></i> <?= e(t('Sign up')) ?></button>
          <ul class="dropdown-menu dropdown-menu-end glass-menu">
            <li><a class="dropdown-item" href="<?= e(url('connect/auth', ['a' => 'register_form'])) ?>"><i class="bi bi-person-vcard me-2"></i><?= e(t('Teacher — CREDORA Connect')) ?></a></li>
            <li><a class="dropdown-item" href="<?= e(url('site/signup', ['a' => 'school'])) ?>"><i class="bi bi-building-add me-2"></i><?= e(t('Register your school (free)')) ?></a></li>
          </ul>
        </div>
        <div class="dropdown">
          <button class="btn btn-sm btn-glass dropdown-toggle" data-bs-toggle="dropdown"><i class="bi bi-box-arrow-in-right"></i> <?= e(t('Sign in')) ?></button>
          <ul class="dropdown-menu dropdown-menu-end glass-menu">
            <li><a class="dropdown-item" href="<?= e(url('sms/auth')) ?>"><i class="bi bi-building me-2"></i><?= e(t('School staff & parents')) ?></a></li>
            <li><a class="dropdown-item" href="<?= e(url('connect/auth')) ?>"><i class="bi bi-person-vcard me-2"></i><?= e(t('CREDORA Connect')) ?></a></li>
          </ul>
        </div>
        <a class="btn btn-sm btn-gradient" href="<?= e(url('site/demo')) ?>"><i class="bi bi-play-circle"></i> <?= e(t('Try the demo')) ?></a>
      </div>
    </div>
  </div>
</nav>
<div id="main" class="site-main">
<?php
}

function public_layout_end(): void
{
    if (in_app()) { echo '</div>'; html_foot(); return; }
    $col = fn(string $h, array $ls) => '<div class="col-6 col-md-3 col-lg-2"><h2 class="footer-h">' . e(t($h)) . '</h2><ul class="list-unstyled">' . implode('', array_map(fn($l) => '<li><a href="' . e($l[1]) . '">' . e(t($l[0])) . '</a></li>', $ls)) . '</ul></div>';
    ?>
</div>
<footer class="site-footer no-print">
  <div class="container-xl">
    <div class="row g-4">
      <div class="col-lg-4">
        <a class="d-inline-flex align-items-center gap-2 text-decoration-none text-white" href="index.php"><span class="brand-mark">C</span><span class="fw-bold fs-5">CREDORA</span></a>
        <p class="mt-3 small footer-muted"><?= e(t('Smarter Schools. Better Management. School management for secondary schools, a professional network for teachers, careers and AI — one bilingual platform built in Cameroon.')) ?></p>
        <div class="d-flex gap-2 mt-3"><span class="footer-chip"><i class="bi bi-translate"></i> EN · FR</span><span class="footer-chip"><i class="bi bi-phone"></i> MTN MoMo · Orange Money</span></div>
      </div>
      <?= $col('Product', [['Features', url('site/features')], ['Solutions', url('site/solutions')], ['Pricing', url('site/pricing')], ['Mobile apps', url('site/apps')], ['Jobs board', url('careers/jobs')]]) ?>
      <?= $col('Sign in', [['School sign in', url('sms/auth')], ['CREDORA Connect', url('connect/auth')], ['Create a free account', url('connect/auth', ['a' => 'register_form'])]]) ?>
      <?= $col('Company', [['About us', url('site/about')], ['Contact', url('site/contact')], ['Try the live demo', url('site/demo')], ['Book a guided demo', url('site/contact', ['topic' => 'demo'])]]) ?>
    </div>
    <div class="footer-bottom d-flex flex-wrap justify-content-between gap-2">
      <span>© <?= date('Y') ?> CREDORA — <?= e(t('A CodeRoot Technologies product · Engineered by Bime Claude & 3T Tech · Yaoundé, Cameroon')) ?></span>
    </div>
  </div>
</footer>
<script src="<?= asset('js/site.js') ?>" defer></script>
<?php
    html_foot();
}

/** Dark photo page header used by the marketing pages. */
function site_page_hero(string $img, string $eyebrow, string $title, string $lead): string
{
    return '<header class="page-hero" style="--hero-img:url(\'assets/img/site/' . e($img) . '.jpg\')"><div class="container-xl position-relative">'
        . '<span class="eyebrow anim-up">' . e($eyebrow) . '</span><h1 class="display-4 fw-bold mt-3 anim-up" style="--d:1">' . e($title) . '</h1>'
        . '<p class="lead hero-lead anim-up" style="--d:2">' . e($lead) . '</p></div></header>';
}

function render_error(int $code, string $title, string $msg): void
{
    $inSms = sms_user() && str_starts_with((string)get('r', ''), 'sms/');
    $inConnect = !$inSms && pu();
    if ($inSms) sms_layout_start($title);
    elseif ($inConnect) connect_layout_start($title);
    else public_layout_start($title);
    echo '<div class="text-center py-5"><div class="display-4 fw-bold text-primary">' . $code . '</div><h2 class="h4">' . e($title) . '</h2><p class="text-muted">' . e($msg) . '</p><a class="btn btn-primary" href="' . e($inSms ? url('sms/dashboard') : ($inConnect ? url('connect/feed') : url())) . '">' . e(t('Go back home')) . '</a></div>';
    if ($inSms) sms_layout_end(); elseif ($inConnect) connect_layout_end(); else public_layout_end();
}

/** Stat tile */
function stat_tile(string $label, $value, string $icon = 'graph-up', string $tone = 'primary', string $hint = ''): string
{
    return '<div class="col-6 col-xl-3"><div class="card stat-card h-100"><div class="card-body d-flex gap-3 align-items-center"><div class="stat-icon bg-' . $tone . '-subtle text-' . $tone . '"><i class="bi bi-' . e($icon) . '"></i></div><div><div class="stat-value">' . e((string)$value) . '</div><div class="small text-muted">' . e($label) . '</div>' . ($hint ? '<div class="x-small text-muted">' . e($hint) . '</div>' : '') . '</div></div></div></div>';
}

function empty_state(string $msg, string $icon = 'inbox'): string
{
    return '<div class="text-center text-muted py-5"><i class="bi bi-' . e($icon) . ' display-6 d-block mb-2"></i>' . e($msg) . '</div>';
}

function ai_note(array $r): string
{
    $cls = $r['source'] === 'ai' ? 'info' : 'warning';
    return '<div class="alert alert-' . $cls . ' small py-2"><i class="bi bi-stars"></i> ' . e($r['note']) . '</div>';
}

function post_button(string $url, string $label, string $cls = 'btn-sm btn-outline-primary', string $confirm = '', array $hidden = []): string
{
    $h = '<form method="post" action="' . e($url) . '" class="d-inline"' . ($confirm ? ' onsubmit="return confirm(\'' . e(addslashes($confirm)) . '\')"' : '') . '>' . csrf_field();
    foreach ($hidden as $k => $v) $h .= '<input type="hidden" name="' . e($k) . '" value="' . e($v) . '">';
    return $h . '<button class="btn ' . e($cls) . '">' . $label . '</button></form>';
}
