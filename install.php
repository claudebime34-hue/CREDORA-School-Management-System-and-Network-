<?php
$cli = PHP_SAPI === 'cli';
$cfgPath = __DIR__ . '/config/config.php';

function edv_install(array $o, callable $say): void
{
    $sample = file_get_contents(__DIR__ . '/config/config.sample.php');
    $repl = [
        "'base_url'   => 'http://localhost/eduvora'" => "'base_url'   => " . var_export(rtrim($o['base'], '/'), true),
        "'app_key'    => 'CHANGE_ME_TO_A_LONG_RANDOM_STRING'" => "'app_key'    => " . var_export(bin2hex(random_bytes(32)), true),
        "'host' => '127.0.0.1'" => "'host' => " . var_export($o['db_host'], true),
        "'port' => 3306" => "'port' => " . (int)$o['db_port'],
        "'name' => 'eduvora'" => "'name' => " . var_export($o['db_name'], true),
        "'user' => 'root'" => "'user' => " . var_export($o['db_user'], true),
        "'pass' => ''" => "'pass' => " . var_export($o['db_pass'], true),
        "'webhook_secret' => 'CHANGE_ME_WEBHOOK_SECRET'" => "'webhook_secret' => " . var_export(bin2hex(random_bytes(24)), true),
        "'token'    => 'CHANGE_ME_SOLVER_TOKEN'" => "'token'    => " . var_export(bin2hex(random_bytes(16)), true),
    ];
    $cfg = strtr($sample, $repl);

    $pdo = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $o['db_host'], (int)$o['db_port']), $o['db_user'], $o['db_pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db = preg_replace('/[^A-Za-z0-9_]/', '', $o['db_name']);
    if (!empty($o['force'])) $pdo->exec("DROP DATABASE IF EXISTS `$db`");
    $pdo->exec("CREATE DATABASE IF NOT EXISTS `$db` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $pdo->exec("USE `$db`");
    if ($pdo->query("SHOW TABLES LIKE 'schools'")->fetch()) throw new RuntimeException('The database already contains CREDORA tables. Use another database name (or --force in CLI to recreate it).');
    $say('Creating tables…');
    foreach (array_filter(array_map('trim', preg_split('/;\s*\n/', preg_replace('/^--.*$/m', '', file_get_contents(__DIR__ . '/database/schema.sql'))))) as $stmt) $pdo->exec($stmt);
    if (!is_dir(__DIR__ . '/config')) mkdir(__DIR__ . '/config', 0775, true);
    file_put_contents(__DIR__ . '/config/config.php', $cfg);
    @chmod(__DIR__ . '/config/config.php', 0640);
    require_once __DIR__ . '/app/bootstrap.php';
    $GLOBALS['EDV_CONFIG'] = require __DIR__ . '/config/config.php';
    require_once __DIR__ . '/database/migrate_features_2026.php';
    edv_migrate_features();
    require_once __DIR__ . '/database/seed.php';
    $say('Seeding plans, AI prompts and the platform administrator…');
    edv_seed_reference($o['admin_email'], $o['admin_pass']);
    if (!empty($o['demo'])) {
        $say('Loading demo data (schools, timetable solver run, marks, finance, Connect & Careers)…');
        foreach (edv_seed_demo() as $l) $say($l);
    }
    foreach (['storage/uploads', 'storage/logs'] as $d) if (!is_dir(__DIR__ . '/' . $d)) mkdir(__DIR__ . '/' . $d, 0775, true);
}

if ($cli) {
    $o = ['base' => 'http://localhost/eduvora', 'db_host' => '127.0.0.1', 'db_port' => 3306, 'db_name' => 'eduvora', 'db_user' => 'root', 'db_pass' => '', 'admin_email' => 'admin@eduvora.cm', 'admin_pass' => 'Admin@2026', 'demo' => false, 'force' => false];
    foreach (array_slice($argv, 1) as $arg) {
        if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $arg, $m)) $o[str_replace('-', '_', $m[1])] = $m[2] ?? true;
    }
    if (is_file($cfgPath) && empty($o['force'])) { fwrite(STDERR, "config/config.php exists. Use --force to reinstall.\n"); exit(1); }
    try {
        edv_install($o, fn($m) => print("  · $m\n"));
        echo "\nCREDORA installed. Open {$o['base']}/index.php\nPlatform admin: {$o['admin_email']}\n" . (!empty($o['demo']) ? "Demo accounts use the password Demo@2026 (see README).\n" : '');
    } catch (Throwable $e) {
        fwrite(STDERR, 'Install failed: ' . $e->getMessage() . "\n");
        exit(1);
    }
    exit(0);
}

if (is_file($cfgPath)) { header('Location: index.php'); exit; }
session_start();
$msgs = [];
$error = null;
$guessBase = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $o = ['base' => trim($_POST['base'] ?? $guessBase), 'db_host' => trim($_POST['db_host'] ?? '127.0.0.1'), 'db_port' => (int)($_POST['db_port'] ?? 3306), 'db_name' => trim($_POST['db_name'] ?? 'eduvora'), 'db_user' => trim($_POST['db_user'] ?? 'root'), 'db_pass' => (string)($_POST['db_pass'] ?? ''), 'admin_email' => trim($_POST['admin_email'] ?? ''), 'admin_pass' => (string)($_POST['admin_pass'] ?? ''), 'demo' => !empty($_POST['demo'])];
    if (!filter_var($o['admin_email'], FILTER_VALIDATE_EMAIL) || strlen($o['admin_pass']) < 8) $error = 'Enter a valid administrator email and a password of at least 8 characters.';
    else {
        try { edv_install($o, function ($m) use (&$msgs) { $msgs[] = $m; }); }
        catch (Throwable $e) { $error = $e->getMessage(); @unlink($cfgPath); }
    }
}
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Install CREDORA</title>
<link href="assets/vendor/bootstrap/bootstrap.min.css" rel="stylesheet"><link href="assets/css/app.css" rel="stylesheet"></head>
<body class="app-public"><div class="container py-5" style="max-width:720px">
<div class="d-flex align-items-center gap-2 mb-3"><span class="brand-mark">C</span><h1 class="h4 mb-0">Install CREDORA</h1></div>
<?php if ($msgs && !$error): ?>
  <div class="alert alert-success"><strong>Installation complete.</strong><ul class="mb-0 small"><?php foreach ($msgs as $m) echo '<li>' . htmlspecialchars($m) . '</li>'; ?></ul></div>
  <a class="btn btn-primary" href="index.php">Open CREDORA</a> <span class="small text-muted ms-2">For security, delete install.php from production servers.</span>
<?php else: ?>
  <?php if ($error): ?><div class="alert alert-danger"><?= htmlspecialchars($error) ?></div><?php endif; ?>
  <form method="post" class="card shadow-sm"><div class="card-body row g-3">
    <div class="col-12"><label class="form-label">Application URL (no trailing slash)</label><input class="form-control" name="base" value="<?= htmlspecialchars($_POST['base'] ?? $guessBase) ?>" required></div>
    <div class="col-md-8"><label class="form-label">MySQL host</label><input class="form-control" name="db_host" value="<?= htmlspecialchars($_POST['db_host'] ?? '127.0.0.1') ?>"></div>
    <div class="col-md-4"><label class="form-label">Port</label><input class="form-control" name="db_port" value="<?= htmlspecialchars($_POST['db_port'] ?? '3306') ?>"></div>
    <div class="col-md-4"><label class="form-label">Database name</label><input class="form-control" name="db_name" value="<?= htmlspecialchars($_POST['db_name'] ?? 'eduvora') ?>"></div>
    <div class="col-md-4"><label class="form-label">Database user</label><input class="form-control" name="db_user" value="<?= htmlspecialchars($_POST['db_user'] ?? 'root') ?>"></div>
    <div class="col-md-4"><label class="form-label">Database password</label><input class="form-control" type="password" name="db_pass"></div>
    <div class="col-md-6"><label class="form-label">Platform administrator email</label><input class="form-control" type="email" name="admin_email" value="<?= htmlspecialchars($_POST['admin_email'] ?? 'admin@eduvora.cm') ?>" required></div>
    <div class="col-md-6"><label class="form-label">Administrator password</label><input class="form-control" type="password" name="admin_pass" minlength="8" required></div>
    <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" name="demo" value="1" id="demo" checked><label class="form-check-label" for="demo">Load demo data (2 schools, 50 students, generated timetable, marks, fees, Connect & Careers). Demo password: <code>Demo@2026</code></label></div></div>
    <div class="col-12"><button class="btn btn-primary">Install</button></div>
  </div></form>
<?php endif; ?>
<p class="small text-muted mt-4">CREDORA — A CodeRoot Technologies product · Engineered by Bime Claude &amp; 3T Tech</p>
</div>
<script>
// Show/hide button on each password field, so the installer can check what was typed
document.querySelectorAll('input[type=password]').forEach(function (i) {
  var g = document.createElement('div'); g.className = 'input-group'; i.parentNode.insertBefore(g, i); g.appendChild(i);
  var b = document.createElement('button'); b.type = 'button'; b.className = 'btn btn-outline-secondary'; b.textContent = 'Show';
  b.addEventListener('click', function () { var s = i.type === 'password'; i.type = s ? 'text' : 'password'; b.textContent = s ? 'Hide' : 'Show'; });
  g.appendChild(b);
});
</script>
</body></html>
