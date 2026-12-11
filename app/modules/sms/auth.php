<?php
/** SMS authentication: login, logout, password recovery, role switch (SMS-FR-001/002/006). */
$a = action();

if ($a === 'logout') {
    require_post();
    if (demo_active()) { q('UPDATE demo_sandboxes SET last_seen=NOW() - INTERVAL 1 DAY WHERE school_id=?', [demo_school_id()]); demo_end(); redirect(url('site/demo', ['done' => 1])); }
    sms_logout();
    flash('success', t('You have signed out.'));
    redirect(url('sms/auth'));
}

if ($a === 'switch_role') {
    require_post();
    require_sms();
    $r = post('role');
    if (in_array($r, sms_roles(), true)) {
        $_SESSION['sms_role'] = $r;
        session_regenerate_id(true);
        audit('auth.role_switch', 'user', uid(), 'success', ['role' => $r]);
    }
    redirect(url('sms/dashboard'));
}

if ($a === 'login' && is_post()) {
    csrf_check();
    [$ok, $msg] = sms_attempt_login((string)post('email'), (string)post('password'), (string)post('school_code', ''));
    if (!$ok) { flash('error', $msg); $_SESSION['_old_email'] = post('email'); redirect(url('sms/auth')); }
    if ($msg === '2fa') { $_SESSION['tfa_pending']['remember'] = (bool)post('remember'); redirect(url('sms/auth', ['a' => 'tfa'])); }
    if (post('remember')) remember_issue('sms', uid());
    $to = $_SESSION['after_login'] ?? null;
    unset($_SESSION['after_login']);
    redirect($to && str_contains($to, 'r=sms/') ? $to : url('sms/dashboard'));
}

// Second step: authenticator code (or a recovery code)
if ($a === 'tfa_verify' && is_post()) {
    csrf_check();
    $p = tfa_pending();
    if (!$p || $p['kind'] !== 'sms') { flash('error', t('Your sign-in expired. Please sign in again.')); redirect(url('sms/auth')); }
    $u = one('SELECT * FROM users WHERE id=?', [$p['id']]);
    if (++$_SESSION['tfa_pending']['tries'] > 5) { unset($_SESSION['tfa_pending']); audit('auth.2fa_locked', 'user', $p['id'], 'denied'); flash('error', t('Too many wrong codes. Please sign in again.')); redirect(url('sms/auth')); }
    if (!$u || !totp_check_account('users', $u, (string)post('code'))) { audit('auth.2fa_failed', 'user', $p['id'], 'failure'); flash('error', t('That code is not correct. Check the time on your phone and try again.')); redirect(url('sms/auth', ['a' => 'tfa'])); }
    unset($_SESSION['tfa_pending']);
    sms_start_session((int)$u['id'], false);
    if (!empty($p['remember'])) remember_issue('sms', (int)$u['id']);
    $to = $_SESSION['tfa_return'] ?? $_SESSION['after_login'] ?? null;
    unset($_SESSION['tfa_return'], $_SESSION['after_login']);
    redirect($to && preg_match('#r=(sms|oidc)/#', $to) ? $to : url('sms/dashboard'));
}
if ($a === 'tfa' && !tfa_pending()) redirect(url('sms/auth'));

if ($a === 'forgot' && is_post()) {
    csrf_check();
    $email = strtolower((string)post('email'));
    if (!too_many_attempts('reset:' . $email)) {
        foreach (all('SELECT id, email FROM users WHERE email=? AND status="active"', [$email]) as $u) create_reset('sms', (int)$u['id'], $u['email']);
        record_attempt('reset:' . $email, false);
        audit('auth.reset_requested', 'user', $email);
    }
    // Same answer whether or not the account exists (no account enumeration)
    flash('success', t('If an account exists for that email, a reset link has been sent.'));
    redirect(url('sms/auth'));
}

if ($a === 'reset') {
    $token = (string) input('token', '');
    $row = consume_reset('sms', $token);
    if (is_post()) {
        csrf_check();
        if (!$row) { flash('error', t('This reset link is invalid or has expired.')); redirect(url('sms/auth', ['a' => 'forgot_form'])); }
        $p = (string)post('password');
        if ($err = password_ok($p)) { flash('error', $err); redirect(url('sms/auth', ['a' => 'reset', 'token' => $token])); }
        if ($p !== post('password2')) { field_error('password2', t('Passwords do not match.')); redirect(url('sms/auth', ['a' => 'reset', 'token' => $token])); }
        tx(function () use ($row, $p) {
            update('users', ['password_hash' => hash_password($p), 'failed_logins' => 0, 'locked_until' => null], 'id=?', [$row['user_id']]);
            update('password_resets', ['used_at' => date('Y-m-d H:i:s')], 'id=?', [$row['id']]);
            bump_epoch((int)$row['user_id']);
        });
        audit('auth.password_reset', 'user', $row['user_id'], 'success', null, (int) val('SELECT school_id FROM users WHERE id=?', [$row['user_id']]));
        flash('success', t('Password updated. You can sign in now.'));
        redirect(url('sms/auth'));
    }
}

if (sms_user() && $a === 'index') redirect(url('sms/dashboard'));

public_layout_start(t('School sign in'));
?>
<div class="auth-card px-3">
  <div class="text-center mb-4"><a href="index.php" class="text-decoration-none"><span class="brand-mark">C</span></a><h1 class="h4 mt-3 mb-1"><?= e(t('CREDORA School Management')) ?></h1><div class="text-muted small"><?= e(t('Administrators · Owners · Finance · Teachers · Parents')) ?></div></div>
  <?= flash_html() ?>
  <div class="card shadow-sm"><div class="card-body p-4">
  <?php if ($a === 'tfa'): ?>
    <div class="text-center mb-3"><i class="bi bi-shield-lock-fill text-primary" style="font-size:2.4rem"></i><h2 class="h5 mt-2 mb-1"><?= e(t('Two-step sign-in')) ?></h2><p class="small text-muted mb-0"><?= e(t('Open your authenticator app and enter the 6-digit code for CREDORA.')) ?></p></div>
    <form method="post" action="<?= e(url('sms/auth', ['a' => 'tfa_verify'])) ?>" autocomplete="off"><?= csrf_field() ?>
      <input class="form-control form-control-lg text-center mb-3" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="9" required autofocus placeholder="123 456" aria-label="<?= e(t('6-digit code')) ?>" style="letter-spacing:.3em">
      <button class="btn btn-primary w-100"><?= e(t('Verify')) ?></button>
    </form>
    <p class="small text-muted text-center mt-3 mb-0"><?= e(t('Lost your phone? Enter one of your recovery codes instead.')) ?></p>
    <div class="text-center mt-2 small"><a href="<?= e(url('sms/auth')) ?>"><?= e(t('Back to sign in')) ?></a></div>
  <?php elseif ($a === 'forgot_form'): ?>
    <h2 class="h6"><?= e(t('Reset your password')) ?></h2>
    <form method="post" action="<?= e(url('sms/auth', ['a' => 'forgot'])) ?>"><?= csrf_field() ?>
      <label class="form-label" for="em"><?= e(t('Email')) ?></label>
      <input class="form-control mb-3" type="email" name="email" id="em" required autocomplete="email">
      <button class="btn btn-primary w-100"><?= e(t('Send reset link')) ?></button>
    </form>
    <div class="text-center mt-3 small"><a href="<?= e(url('sms/auth')) ?>"><?= e(t('Back to sign in')) ?></a></div>
  <?php elseif ($a === 'reset'): ?>
    <h2 class="h6"><?= e(t('Choose a new password')) ?></h2>
    <?php if (!$row): ?><div class="alert alert-danger"><?= e(t('This reset link is invalid or has expired.')) ?></div><?php else: ?>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="token" value="<?= e($token) ?>">
      <label class="form-label" for="p1"><?= e(t('New password')) ?></label><input class="form-control mb-2" type="password" name="password" id="p1" required minlength="8" autocomplete="new-password">
      <label class="form-label" for="p2"><?= e(t('Confirm password')) ?></label><input class="form-control mb-3" type="password" name="password2" id="p2" required autocomplete="new-password">
      <button class="btn btn-primary w-100"><?= e(t('Update password')) ?></button>
    </form>
    <?php endif; ?>
  <?php else: ?>
    <form method="post" action="<?= e(url('sms/auth', ['a' => 'login'])) ?>"><?= csrf_field() ?>
      <label class="form-label" for="em"><?= e(t('Email')) ?></label>
      <input class="form-control mb-3" type="email" name="email" id="em" required autocomplete="username" value="<?= e($_SESSION['_old_email'] ?? '') ?>">
      <label class="form-label" for="pw"><?= e(t('Password')) ?></label>
      <input class="form-control mb-3" type="password" name="password" id="pw" required autocomplete="current-password">
      <details class="mb-3 small"><summary class="text-muted"><?= e(t('Account in several schools?')) ?></summary>
        <label class="form-label mt-2" for="sc"><?= e(t('School code')) ?></label><input class="form-control" name="school_code" id="sc" placeholder="DEMO">
      </details>
      <div class="form-check mb-3"><input class="form-check-input" type="checkbox" name="remember" value="1" id="rm" checked><label class="form-check-label" for="rm"><?= e(t('Keep me signed in')) ?></label></div>
      <button class="btn btn-primary w-100"><?= e(t('Sign in')) ?></button>
    </form>
    <div class="d-flex justify-content-between mt-3 small"><a href="<?= e(url('sms/auth', ['a' => 'forgot_form'])) ?>"><?= e(t('Forgot password?')) ?></a><a href="<?= e(url('connect/auth')) ?>"><?= e(t('Teacher? Use My School')) ?></a></div>
  <?php endif; unset($_SESSION['_old_email']); ?>
  </div></div>
  <a class="d-block text-center small mt-3" href="<?= e(url('site/demo')) ?>"><i class="bi bi-play-circle"></i> <?= e(t('No account yet? Explore the live demo school')) ?></a>
</div>
<?php public_layout_end();
