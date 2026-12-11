<?php
/** My account: contact, language, notification channels, two-step sign-in, password. */
$u = require_sms();
if (is_post()) {
    csrf_check();
    $form = post('form');
    if ($form === 'password') {
        demo_block(t('changing passwords'));
        if (!password_verify((string)post('current'), $u['password_hash'])) { field_error('current', t('Current password is incorrect.')); back(); }
        if ($err = password_ok((string)post('new'))) { flash('error', $err); back(); }
        if (post('new') !== post('new2')) { field_error('new2', t('Passwords do not match.')); back(); }
        update('users', ['password_hash' => hash_password((string)post('new'))], 'id=?', [$u['id']]);
        bump_epoch((int)$u['id']);
        $_SESSION['sms_epoch'] = (int)$u['session_epoch'] + 1; // keep this session, sign out others
        q("DELETE FROM remember_tokens WHERE kind='sms' AND user_id=?", [$u['id']]);
        audit('auth.password_changed', 'user', $u['id']);
        flash('success', t('Password changed. Other sessions were signed out.'));
    } elseif ($form === '2fa_enable') {
        demo_block(t('changing sign-in settings'));
        $secret = (string)($_SESSION['tfa_setup'] ?? '');
        if ($secret === '' || !totp_verify($secret, (string)post('code'))) { flash('error', t('That code is not correct. Check the time on your phone and try again.')); redirect(url('sms/profile') . '#tfa'); }
        [$codes, $hashes] = totp_recovery_codes();
        update('users', ['totp_secret' => $secret, 'totp_enabled' => 1, 'totp_recovery' => $hashes], 'id=?', [$u['id']]);
        unset($_SESSION['tfa_setup']);
        $_SESSION['tfa_codes'] = $codes;
        audit('auth.2fa_enabled', 'user', $u['id']);
        flash('success', t('Two-step sign-in is on. Save your recovery codes now.'));
        redirect(url('sms/profile') . '#tfa');
    } elseif ($form === '2fa_disable' || $form === '2fa_codes') {
        demo_block(t('changing sign-in settings'));
        if (!password_verify((string)post('current'), $u['password_hash'])) { flash('error', t('Current password is incorrect.')); redirect(url('sms/profile') . '#tfa'); }
        if ($form === '2fa_codes') {
            [$codes, $hashes] = totp_recovery_codes();
            update('users', ['totp_recovery' => $hashes], 'id=?', [$u['id']]);
            $_SESSION['tfa_codes'] = $codes;
            audit('auth.2fa_codes_regenerated', 'user', $u['id']);
        } else {
            if (totp_required_sms((int)$u['id'])) { flash('error', t('Your school requires two-step sign-in for your role.')); redirect(url('sms/profile') . '#tfa'); }
            update('users', ['totp_secret' => null, 'totp_enabled' => 0, 'totp_recovery' => null], 'id=?', [$u['id']]);
            audit('auth.2fa_disabled', 'user', $u['id']);
            flash('success', t('Two-step sign-in is off.'));
        }
        redirect(url('sms/profile') . '#tfa');
    } elseif ($form === 'ussd_reset') {
        update('users', ['ussd_pin' => null, 'ussd_fails' => 0, 'ussd_locked_until' => null], 'id=?', [$u['id']]);
        audit('ussd.pin_reset', 'user', $u['id']);
        flash('success', t('Phone PIN removed. Dial the school code again to create a new one.'));
        redirect(url('sms/profile') . '#ussd');
    } else {
        update('users', ['phone' => mb_substr((string)post('phone'), 0, 40), 'language' => post('language') === 'fr' ? 'fr' : 'en'], 'id=?', [$u['id']]);
        q('INSERT INTO notification_preferences (user_kind, user_id, email, sms, whatsapp, push) VALUES ("sms",?,?,?,?,?) ON DUPLICATE KEY UPDATE email=VALUES(email), sms=VALUES(sms), whatsapp=VALUES(whatsapp), push=VALUES(push)', [$u['id'], post('n_email') ? 1 : 0, post('n_text') === 'sms' ? 1 : 0, post('n_text') === 'whatsapp' ? 1 : 0, post('n_push') ? 1 : 0]);
        set_lang(post('language') === 'fr' ? 'fr' : 'en');
        flash('success', t('Preferences saved.'));
    }
    redirect(url('sms/profile'));
}
$u = one('SELECT * FROM users WHERE id=?', [$u['id']]);
$pref = notification_prefs('sms', (int)$u['id']);
$school = school();
$text = !empty($pref['whatsapp']) ? 'whatsapp' : (!empty($pref['sms']) ? 'sms' : 'none');
$devices = all('SELECT kind, app, user_agent, created_at FROM push_subscriptions WHERE user_kind="sms" AND user_id=? ORDER BY created_at DESC', [$u['id']]);
$staff = (bool) array_intersect(sms_roles(), ['admin', 'owner', 'finance', 'teacher']);
if (empty($u['totp_enabled']) && empty($_SESSION['tfa_setup'])) $_SESSION['tfa_setup'] = totp_new_secret();
$codes = $_SESSION['tfa_codes'] ?? null;
unset($_SESSION['tfa_codes']);
sms_layout_start(t('My account'));
?>
<div class="row g-3">
  <div class="col-lg-6">
    <form method="post" class="card shadow-sm mb-3"><div class="card-body"><?= csrf_field() ?><input type="hidden" name="form" value="prefs">
      <h2 class="h6"><?= e($u['name']) ?> <span class="small text-muted"><?= e($u['email']) ?></span></h2>
      <label class="form-label" for="ph"><?= e(t('Mobile number')) ?></label><input class="form-control mb-1" id="ph" name="phone" type="tel" value="<?= e($u['phone']) ?>" placeholder="6 77 00 00 00">
      <div class="form-text mb-2"><?= e(t('Used for SMS and WhatsApp alerts from the school.')) ?></div>
      <label class="form-label" for="lg"><?= e(t('Language')) ?></label><select class="form-select mb-3" id="lg" name="language"><?= sel(['en' => 'English', 'fr' => 'Français'], $u['language'] ?: lang(), false) ?></select>
      <h3 class="h6 mt-2"><?= e(t('How should we reach you?')) ?></h3>
      <div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" name="n_push" value="1" id="np"<?= $pref['push'] ? ' checked' : '' ?>><label class="form-check-label" for="np"><?= e(t('Notifications on my phone and browser')) ?></label></div>
      <div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" name="n_email" value="1" id="ne"<?= $pref['email'] ? ' checked' : '' ?>><label class="form-check-label" for="ne"><?= e(t('Email')) ?></label></div>
      <label class="form-label small fw-semibold mt-2"><?= e(t('Text messages for important alerts (absences, payments, report cards)')) ?></label>
      <div class="btn-group w-100 mb-1" role="group">
        <?php foreach (['none' => t('None'), 'sms' => 'SMS', 'whatsapp' => 'WhatsApp'] as $k => $l): ?><input type="radio" class="btn-check" name="n_text" id="nt-<?= $k ?>" value="<?= $k ?>"<?= $text === $k ? ' checked' : '' ?>><label class="btn btn-outline-primary" for="nt-<?= $k ?>"><?= e($l) ?></label><?php endforeach; ?>
      </div>
      <?php if (empty($school['alert_sms']) && empty($school['alert_whatsapp'])): ?><div class="form-text"><?= e(t('Your school has not switched on text alerts yet.')) ?></div>
      <?php elseif (empty($school['alert_whatsapp'])): ?><div class="form-text"><?= e(t('Your school sends text alerts by SMS.')) ?></div><?php endif; ?>
      <button class="btn btn-primary mt-3"><?= e(t('Save')) ?></button>
    </div></form>

    <div class="card shadow-sm mb-3"><div class="card-body">
      <h2 class="h6"><i class="bi bi-bell-fill text-primary"></i> <?= e(t('This device')) ?></h2>
      <?php if (in_app()): ?>
        <p class="small mb-0"><?= e(t('The CREDORA app shows notifications on this phone automatically once you allow them when Android asks.')) ?></p>
      <?php else: ?>
        <p class="small text-muted"><?= e(t('Get alerts on this phone or computer even when CREDORA is closed.')) ?></p>
        <button type="button" class="btn btn-outline-primary btn-sm" data-push-enable data-key="<?= e(vapid_keys()['public'] ?? '') ?>" data-url="<?= e(url('api/v1', ['endpoint' => 'push_subscribe'])) ?>"><i class="bi bi-bell"></i> <?= e(t('Allow notifications on this device')) ?></button>
        <span class="small ms-2" data-push-status></span>
      <?php endif; ?>
      <?php if ($devices): ?><div class="small text-muted mt-2"><?= e(t(':n device(s) receive your notifications.', ['n' => count($devices)])) ?></div><?php endif; ?>
    </div></div>
  </div>

  <div class="col-lg-6">
    <?php if ($staff): ?>
    <div class="card shadow-sm mb-3" id="tfa"><div class="card-body">
      <h2 class="h6"><i class="bi bi-shield-lock-fill text-primary"></i> <?= e(t('Two-step sign-in')) ?>
        <?= !empty($u['totp_enabled']) ? '<span class="badge text-bg-success ms-1">' . e(t('On')) . '</span>' : '<span class="badge text-bg-secondary ms-1">' . e(t('Off')) . '</span>' ?></h2>
      <?php if ($codes) echo totp_codes_html($codes); ?>
      <?php if (!empty($u['totp_enabled'])): ?>
        <p class="small text-muted"><?= e(t('After your password, CREDORA asks for a code from your authenticator app. This protects school fees and student records even if your password is stolen.')) ?></p>
        <form method="post" class="d-flex flex-wrap gap-2"><?= csrf_field() ?>
          <input class="form-control form-control-sm w-auto" type="password" name="current" placeholder="<?= e(t('Current password')) ?>" required autocomplete="current-password">
          <button class="btn btn-sm btn-light" name="form" value="2fa_codes"><?= e(t('New recovery codes')) ?></button>
          <?php if (!totp_required_sms((int)$u['id'])): ?><button class="btn btn-sm btn-outline-danger" name="form" value="2fa_disable" onclick="return confirm('<?= e(t('Turn off two-step sign-in?')) ?>')"><?= e(t('Turn off')) ?></button><?php endif; ?>
        </form>
      <?php else: ?>
        <p class="small"><?= e(t('Add a second step to your sign-in: a 6-digit code from an app on your phone.')) ?><?= totp_required_sms((int)$u['id']) ? ' <strong>' . e(t('Required by your school for your role.')) . '</strong>' : '' ?></p>
        <?= totp_enrol_html(url('sms/profile'), (string)$_SESSION['tfa_setup'], $u['email']) ?>
      <?php endif; ?>
    </div></div>
    <?php endif; ?>

    <?php if (role() === 'parent' && config('ussd.enabled')): ?>
    <div class="card shadow-sm mb-3" id="ussd"><div class="card-body">
      <h2 class="h6"><i class="bi bi-telephone"></i> <?= e(t('Phone access (USSD)')) ?></h2>
      <p class="small mb-2"><?= e(t('Check fees, results and attendance from any phone, even without internet, by dialling the school’s USSD code from the number saved in your account.')) ?></p>
      <?php if ($u['ussd_pin']): ?>
        <div class="small mb-2 text-success"><i class="bi bi-check-circle"></i> <?= e(t('Your phone PIN is set.')) ?></div>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="form" value="ussd_reset"><button class="btn btn-sm btn-outline-secondary" onclick="return confirm('<?= e(t('Remove your phone PIN? You will create a new one on your next call.')) ?>')"><?= e(t('Forgot your PIN? Reset it')) ?></button></form>
      <?php else: ?>
        <div class="small text-muted"><?= e(t('On your first call you create a 4-digit PIN, using one of your children’s dates of birth to confirm it is you.')) ?></div>
      <?php endif; ?>
    </div></div>
    <?php endif; ?>

    <form method="post" class="card shadow-sm"><div class="card-body"><?= csrf_field() ?><input type="hidden" name="form" value="password">
      <h2 class="h6"><?= e(t('Change password')) ?></h2>
      <?php if (!empty($_SESSION['sms_via_sso'])): ?><div class="alert alert-info small"><?= e(t('You opened this school through My School. Your school password is managed here, separately from CREDORA Connect.')) ?></div><?php endif; ?>
      <input class="form-control mb-2" type="password" name="current" placeholder="<?= e(t('Current password')) ?>" required autocomplete="current-password">
      <input class="form-control mb-2" type="password" name="new" placeholder="<?= e(t('New password')) ?>" required autocomplete="new-password">
      <input class="form-control mb-3" type="password" name="new2" placeholder="<?= e(t('Confirm password')) ?>" required autocomplete="new-password">
      <button class="btn btn-primary"><?= e(t('Change password')) ?></button>
    </div></form>
  </div>
</div>
<?php sms_layout_end();
