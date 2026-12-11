<?php
/** CREDORA Connect accounts — independent of any school (EC-FR-001/002, AC-007).
 *  Sign-up is for teachers only; every new teacher completes the profile setup (connect/setup) first. */
$a = action();

if ($a === 'logout') { require_post(); pu_logout(); redirect(url('connect/auth')); }

if (is_post() && $a === 'login') {
    csrf_check();
    [$ok, $msg] = pu_attempt_login((string)post('email'), (string)post('password'));
    if (!$ok) { flash('error', $msg); $_SESSION['_old_pu_email'] = post('email'); redirect(url('connect/auth')); }
    if ($msg === '2fa') { $_SESSION['tfa_pending']['remember'] = (bool)post('remember'); redirect(url('connect/auth', ['a' => 'tfa'])); }
    if (post('remember')) remember_issue('pu', puid());
    $to = $_SESSION['after_login_pu'] ?? null;
    unset($_SESSION['after_login_pu'], $_SESSION['_old_pu_email']);
    redirect($to && preg_match('#r=(connect|careers|platform)/#', $to) ? $to : url(pu()['type'] === 'admin' ? 'platform/admin' : 'connect/feed'));
}

// Second step: authenticator code (or a recovery code)
if (is_post() && $a === 'tfa_verify') {
    csrf_check();
    $p = tfa_pending();
    if (!$p || $p['kind'] !== 'pu') { flash('error', t('Your sign-in expired. Please sign in again.')); redirect(url('connect/auth')); }
    $u = one('SELECT * FROM platform_users WHERE id=?', [$p['id']]);
    if (++$_SESSION['tfa_pending']['tries'] > 5) { unset($_SESSION['tfa_pending']); audit('connect.2fa_locked', 'platform_user', $p['id'], 'denied'); flash('error', t('Too many wrong codes. Please sign in again.')); redirect(url('connect/auth')); }
    if (!$u || !totp_check_account('platform_users', $u, (string)post('code'))) { audit('connect.2fa_failed', 'platform_user', $p['id'], 'failure'); flash('error', t('That code is not correct. Check the time on your phone and try again.')); redirect(url('connect/auth', ['a' => 'tfa'])); }
    unset($_SESSION['tfa_pending']);
    pu_start_session((int)$u['id']);
    if (!empty($p['remember'])) remember_issue('pu', (int)$u['id']);
    redirect(url($u['type'] === 'admin' ? 'platform/admin' : 'connect/feed'));
}
if ($a === 'tfa' && !tfa_pending()) redirect(url('connect/auth'));

if (is_post() && $a === 'register') {
    csrf_check();
    $email = strtolower(trim((string)post('email')));
    $name = trim(preg_replace('/\s+/', ' ', trim((string)post('first_name')) . ' ' . trim((string)post('last_name'))));
    if (too_many_attempts('register:' . client_ip())) { flash('error', t('Too many attempts. Try later.')); back(); }
    record_attempt('register:' . client_ip(), false);
    $_SESSION['_old_reg'] = ['first_name' => post('first_name'), 'last_name' => post('last_name'), 'email' => $email, 'phone' => post('phone')];
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($name) < 3) { flash('error', t('Enter your name and a valid email.')); redirect(url('connect/auth', ['a' => 'register_form'])); }
    if ($err = password_ok((string)post('password'))) { flash('error', $err); redirect(url('connect/auth', ['a' => 'register_form'])); }
    if (!post('terms')) { flash('error', t('Please accept the terms and privacy policy.')); redirect(url('connect/auth', ['a' => 'register_form'])); }
    if (val('SELECT 1 FROM platform_users WHERE email=?', [$email])) { field_error('email', t('An account with this email already exists. Sign in instead.')); redirect(url('connect/auth', ['a' => 'register_form'])); }
    $id = tx(function () use ($email, $name) {
        $id = insert('platform_users', ['type' => 'teacher', 'name' => mb_substr($name, 0, 160), 'email' => $email, 'phone' => post('phone'), 'password_hash' => hash_password((string)post('password')), 'language' => lang()]);
        insert('teacher_profiles', ['user_id' => $id, 'visibility' => json_encode(['public_email' => 'connections', 'public_phone' => 'private'])]);
        return $id;
    });
    unset($_SESSION['_old_reg']);
    audit('connect.register', 'platform_user', $id, 'success', ['type' => 'teacher']);
    send_email($email, t('Welcome to CREDORA Connect'), t('Confirm your email with this link:') . "\n" . base_url(url('connect/auth', ['a' => 'verify', 'u' => $id, 't' => hash_hmac('sha256', (string)$id, (string)config('app_key'))])));
    pu_start_session($id);
    remember_issue('pu', $id);
    redirect(url('connect/setup'));
}

if ($a === 'verify') {
    $id = int_in('u');
    if (hash_equals(hash_hmac('sha256', (string)$id, (string)config('app_key')), (string)get('t'))) {
        update('platform_users', ['email_verified' => 1], 'id=?', [$id]);
        flash('success', t('Email confirmed.'));
    }
    redirect(url('connect/feed'));
}

if (is_post() && $a === 'forgot') {
    csrf_check();
    $email = strtolower((string)post('email'));
    if (!too_many_attempts('reset:' . $email)) {
        if ($u = one('SELECT id, email FROM platform_users WHERE email=? AND status="active"', [$email])) create_reset('platform', (int)$u['id'], $u['email']);
        record_attempt('reset:' . $email, false);
    }
    flash('success', t('If an account exists for that email, a reset link has been sent.'));
    redirect(url('connect/auth'));
}

$resetRow = null;
if ($a === 'reset') {
    $token = (string)input('token', '');
    $resetRow = consume_reset('platform', $token);
    if (is_post()) {
        csrf_check();
        if (!$resetRow) { flash('error', t('This reset link is invalid or has expired.')); redirect(url('connect/auth')); }
        if ($err = password_ok((string)post('password'))) { flash('error', $err); back(); }
        update('platform_users', ['password_hash' => hash_password((string)post('password'))], 'id=?', [$resetRow['user_id']]);
        q('UPDATE platform_users SET session_epoch=session_epoch+1 WHERE id=?', [$resetRow['user_id']]);
        q("DELETE FROM remember_tokens WHERE kind='pu' AND user_id=?", [$resetRow['user_id']]);
        update('password_resets', ['used_at' => date('Y-m-d H:i:s')], 'id=?', [$resetRow['id']]);
        audit('connect.password_reset', 'platform_user', $resetRow['user_id']);
        flash('success', t('Password updated. You can sign in now.'));
        redirect(url('connect/auth'));
    }
}

if (pu() && in_array($a, ['index', 'register_form'], true)) redirect(url('connect/feed'));
$old = $_SESSION['_old_reg'] ?? [];
public_layout_start(t('CREDORA Connect'));
?>
<div class="cx-auth">
 <div class="container-xl">
  <div class="row align-items-center g-5 justify-content-center">
   <div class="col-lg-6 text-center text-lg-start cx-auth-brand<?= $a === 'index' ? '' : ' d-none d-lg-block' ?>">
     <div class="cx-auth-logo"><span class="brand-mark"></span><span>CREDORA <b>Connect</b></span></div>
     <h1 class="cx-auth-title"><?= e(t('Connect with teachers across Cameroon and Africa, share what works in class and grow your career.')) ?></h1>
     <div class="cx-auth-points d-none d-lg-flex">
       <span><i class="bi bi-person-vcard"></i> <?= e(t('Professional profile')) ?></span>
       <span><i class="bi bi-people"></i> <?= e(t('Groups & pages')) ?></span>
       <span><i class="bi bi-file-earmark-person"></i> <?= e(t('CV builder')) ?></span>
       <span><i class="bi bi-briefcase"></i> <?= e(t('Verified jobs')) ?></span>
     </div>
   </div>
   <div class="col-lg-5 col-xl-4">
    <?= flash_html() ?>
    <div class="cx-auth-card">
    <?php if ($a === 'register_form'): ?>
      <h2 class="h4 mb-0"><?= e(t('Create a new account')) ?></h2>
      <p class="text-muted small mb-3"><?= e(t('Free for teachers. It’s quick and easy.')) ?></p>
      <form method="post" action="<?= e(url('connect/auth', ['a' => 'register'])) ?>"><?= csrf_field() ?>
        <div class="row g-2 mb-2">
          <div class="col-6"><input class="form-control" name="first_name" placeholder="<?= e(t('First name')) ?>" required autocomplete="given-name" value="<?= e($old['first_name'] ?? '') ?>"></div>
          <div class="col-6"><input class="form-control" name="last_name" placeholder="<?= e(t('Surname')) ?>" required autocomplete="family-name" value="<?= e($old['last_name'] ?? '') ?>"></div>
        </div>
        <input class="form-control mb-2" type="email" name="email" placeholder="<?= e(t('Email')) ?>" required autocomplete="email" value="<?= e($old['email'] ?? '') ?>">
        <input class="form-control mb-2" type="tel" name="phone" placeholder="<?= e(t('Phone (optional)')) ?>" autocomplete="tel" value="<?= e($old['phone'] ?? '') ?>">
        <div class="cx-pass mb-2"><input class="form-control" type="password" name="password" placeholder="<?= e(t('New password (8+ characters, letters and numbers)')) ?>" required minlength="8" autocomplete="new-password"><button type="button" class="cx-eye" data-toggle-pass aria-label="<?= e(t('Show password')) ?>"><i class="bi bi-eye"></i></button></div>
        <div class="form-check small mb-3"><input class="form-check-input" type="checkbox" name="terms" value="1" id="tm" required><label class="form-check-label" for="tm"><?= e(t('I accept the terms of use and the privacy policy.')) ?></label></div>
        <button class="btn btn-cx-green w-100 btn-lg"><?= e(t('Sign up')) ?></button>
      </form>
      <p class="x-small text-muted text-center mt-3 mb-0"><i class="bi bi-building"></i> <?= e(t('Schools register on the CREDORA website and post jobs from their school account.')) ?></p>
      <div class="text-center mt-3"><a href="<?= e(url('connect/auth')) ?>" class="fw-semibold"><?= e(t('Already have an account?')) ?></a></div>
    <?php elseif ($a === 'tfa'): ?>
      <div class="text-center mb-3"><i class="bi bi-shield-lock-fill text-primary" style="font-size:2.4rem"></i><h2 class="h5 mt-2 mb-1"><?= e(t('Two-step sign-in')) ?></h2><p class="small text-muted mb-0"><?= e(t('Open your authenticator app and enter the 6-digit code for CREDORA.')) ?></p></div>
      <form method="post" action="<?= e(url('connect/auth', ['a' => 'tfa_verify'])) ?>" autocomplete="off"><?= csrf_field() ?>
        <input class="form-control form-control-lg text-center mb-3" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="9" required autofocus placeholder="123 456" aria-label="<?= e(t('6-digit code')) ?>" style="letter-spacing:.3em">
        <button class="btn btn-primary btn-lg w-100"><?= e(t('Verify')) ?></button>
      </form>
      <p class="small text-muted text-center mt-3 mb-0"><?= e(t('Lost your phone? Enter one of your recovery codes instead.')) ?></p>
    <?php elseif ($a === 'forgot_form'): ?>
      <h2 class="h5"><?= e(t('Find your account')) ?></h2>
      <p class="small text-muted"><?= e(t('Enter your email and we’ll send you a link to choose a new password.')) ?></p>
      <form method="post" action="<?= e(url('connect/auth', ['a' => 'forgot'])) ?>"><?= csrf_field() ?><input class="form-control mb-3" type="email" name="email" required placeholder="<?= e(t('Email')) ?>"><button class="btn btn-primary w-100"><?= e(t('Send reset link')) ?></button></form>
      <div class="text-center mt-3"><a href="<?= e(url('connect/auth')) ?>"><?= e(t('Back to sign in')) ?></a></div>
    <?php elseif ($a === 'reset'): ?>
      <h2 class="h5"><?= e(t('Choose a new password')) ?></h2>
      <?php if (!$resetRow): ?><div class="alert alert-danger"><?= e(t('This reset link is invalid or has expired.')) ?></div><?php else: ?>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="token" value="<?= e(get('token')) ?>"><input class="form-control mb-3" type="password" name="password" required minlength="8" autocomplete="new-password"><button class="btn btn-primary w-100"><?= e(t('Update password')) ?></button></form><?php endif; ?>
    <?php else: ?>
      <form method="post" action="<?= e(url('connect/auth', ['a' => 'login'])) ?>"><?= csrf_field() ?>
        <input class="form-control form-control-lg mb-2" type="email" name="email" placeholder="<?= e(t('Email')) ?>" required autocomplete="username" value="<?= e($_SESSION['_old_pu_email'] ?? '') ?>">
        <div class="cx-pass mb-2"><input class="form-control form-control-lg" type="password" name="password" placeholder="<?= e(t('Password')) ?>" required autocomplete="current-password"><button type="button" class="cx-eye" data-toggle-pass aria-label="<?= e(t('Show password')) ?>"><i class="bi bi-eye"></i></button></div>
        <div class="form-check mb-3 text-start"><input class="form-check-input" type="checkbox" name="remember" value="1" id="rm" checked><label class="form-check-label" for="rm"><?= e(t('Keep me signed in')) ?></label></div>
        <button class="btn btn-primary btn-lg w-100 fw-semibold"><?= e(t('Sign in')) ?></button>
      </form>
      <div class="text-center mt-3"><a href="<?= e(url('connect/auth', ['a' => 'forgot_form'])) ?>"><?= e(t('Forgotten password?')) ?></a></div>
      <hr class="my-3">
      <div class="text-center"><a class="btn btn-cx-green btn-lg px-4" href="<?= e(url('connect/auth', ['a' => 'register_form'])) ?>"><?= e(t('Create new account')) ?></a></div>
    <?php endif; ?>
    </div>
    <?php if (!in_array($a, ['register_form', 'forgot_form', 'reset'], true)): ?>
      <p class="text-center small mt-3"><a href="<?= e(url('sms/auth')) ?>"><i class="bi bi-building"></i> <?= e(t('School staff & parents sign in here')) ?></a></p>
    <?php endif; ?>
   </div>
  </div>
 </div>
</div>
<script>document.querySelectorAll('[data-toggle-pass]').forEach(function (b) { b.addEventListener('click', function () { var i = b.previousElementSibling; var show = i.type === 'password'; i.type = show ? 'text' : 'password'; b.innerHTML = '<i class="bi bi-eye' + (show ? '-slash' : '') + '"></i>'; }); });</script>
<?php public_layout_end();
