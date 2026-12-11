<?php
/** Connect account settings: language, password, notifications, privacy, deactivation. */
$me = require_pu();
$uid = (int)$me['id'];
if (is_post()) {
    csrf_check();
    $form = post('form');
    if ($form === 'prefs') {
        update('platform_users', ['language' => post('language') === 'fr' ? 'fr' : 'en', 'phone' => post('phone')], 'id=?', [$uid]);
        q('INSERT INTO notification_preferences (user_kind, user_id, email, sms, push) VALUES ("platform",?,?,0,?) ON DUPLICATE KEY UPDATE email=VALUES(email), push=VALUES(push)', [$uid, post('n_email') ? 1 : 0, post('n_push') ? 1 : 0]);
        if ($me['type'] === 'teacher') {
            $v = json_decode((string)val('SELECT visibility FROM teacher_profiles WHERE user_id=?', [$uid]), true) ?: [];
            $v['_no_read_receipts'] = !post('read_receipts');
            q('UPDATE teacher_profiles SET visibility=? WHERE user_id=?', [json_encode($v), $uid]);
        }
        set_lang(post('language') === 'fr' ? 'fr' : 'en');
        flash('success', t('Preferences saved.'));
    } elseif ($form === 'password') {
        if (!password_verify((string)post('current'), $me['password_hash'])) { field_error('current', t('Current password is incorrect.')); back(); }
        if ($err = password_ok((string)post('new'))) { flash('error', $err); back(); }
        update('platform_users', ['password_hash' => hash_password((string)post('new')), 'session_epoch' => (int)$me['session_epoch'] + 1], 'id=?', [$uid]);
        $_SESSION['pu_epoch'] = (int)$me['session_epoch'] + 1;
        q("DELETE FROM remember_tokens WHERE kind='pu' AND user_id=?", [$uid]);
        audit('connect.password_changed', 'platform_user', $uid);
        flash('success', t('Password changed. Other sessions were signed out.'));
    } elseif ($form === '2fa_enable' && $me['type'] === 'admin') {
        $secret = (string)($_SESSION['tfa_setup'] ?? '');
        if ($secret === '' || !totp_verify($secret, (string)post('code'))) { flash('error', t('That code is not correct. Check the time on your phone and try again.')); redirect(url('connect/settings') . '#tfa'); }
        [$codes, $hashes] = totp_recovery_codes();
        update('platform_users', ['totp_secret' => $secret, 'totp_enabled' => 1, 'totp_recovery' => $hashes], 'id=?', [$uid]);
        unset($_SESSION['tfa_setup']);
        $_SESSION['tfa_codes'] = $codes;
        audit('connect.2fa_enabled', 'platform_user', $uid);
        flash('success', t('Two-step sign-in is on. Save your recovery codes now.'));
        redirect(url('connect/settings') . '#tfa');
    } elseif (in_array($form, ['2fa_disable', '2fa_codes'], true) && $me['type'] === 'admin') {
        if (!password_verify((string)post('current'), $me['password_hash'])) { flash('error', t('Current password is incorrect.')); redirect(url('connect/settings') . '#tfa'); }
        if ($form === '2fa_codes') { [$codes, $hashes] = totp_recovery_codes(); update('platform_users', ['totp_recovery' => $hashes], 'id=?', [$uid]); $_SESSION['tfa_codes'] = $codes; }
        else { update('platform_users', ['totp_secret' => null, 'totp_enabled' => 0, 'totp_recovery' => null], 'id=?', [$uid]); audit('connect.2fa_disabled', 'platform_user', $uid); flash('success', t('Two-step sign-in is off.')); }
        redirect(url('connect/settings') . '#tfa');
    } elseif ($form === 'deactivate') {
        if (!password_verify((string)post('current'), $me['password_hash'])) { field_error('current', t('Current password is incorrect.')); back(); }
        update('platform_users', ['status' => 'suspended'], 'id=?', [$uid]);
        q("UPDATE posts SET status='hidden' WHERE user_id=?", [$uid]);
        audit('connect.account_deactivated', 'platform_user', $uid);
        pu_logout();
        flash('success', t('Your account has been deactivated. Contact support to restore or permanently delete it.'));
        redirect(url('connect/auth'));
    }
    redirect(url('connect/settings'));
}
$pref = notification_prefs('platform', $uid);
$vis = json_decode((string)val('SELECT visibility FROM teacher_profiles WHERE user_id=?', [$uid]), true) ?: [];
$me = one('SELECT * FROM platform_users WHERE id=?', [$uid]);
if ($me['type'] === 'admin' && empty($me['totp_enabled']) && empty($_SESSION['tfa_setup'])) $_SESSION['tfa_setup'] = totp_new_secret();
$codes = $_SESSION['tfa_codes'] ?? null;
unset($_SESSION['tfa_codes']);
connect_layout_start(t('Settings'));
?>
<div class="row g-3"><div class="col-lg-6"><form method="post" class="card shadow-sm"><div class="card-body"><?= csrf_field() ?><input type="hidden" name="form" value="prefs">
  <h2 class="h6"><?= e(t('Preferences')) ?></h2>
  <label class="form-label"><?= e(t('Language')) ?></label><select class="form-select mb-2" name="language"><?= sel(['en' => 'English', 'fr' => 'Français'], $me['language'], false) ?></select>
  <label class="form-label"><?= e(t('Phone (Mobile Money)')) ?></label><input class="form-control mb-2" name="phone" value="<?= e($me['phone']) ?>">
  <div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" name="n_push" value="1" id="np"<?= $pref['push'] ? ' checked' : '' ?>><label class="form-check-label" for="np"><?= e(t('Notifications on my phone and browser (messages, jobs, mentions)')) ?></label></div>
  <div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" name="n_email" value="1" id="ne"<?= $pref['email'] ? ' checked' : '' ?>><label class="form-check-label" for="ne"><?= e(t('Email notifications (applications, events, messages)')) ?></label></div>
  <?php if ($me['type'] === 'teacher'): ?><div class="form-check"><input class="form-check-input" type="checkbox" name="read_receipts" value="1" id="rr"<?= empty($vis['_no_read_receipts']) ? ' checked' : '' ?>><label class="form-check-label" for="rr"><?= e(t('Send read receipts in messages')) ?></label></div><?php endif; ?>
  <button class="btn btn-primary mt-3"><?= e(t('Save')) ?></button>
  <div class="small mt-3"><a href="<?= e(url('connect/network', ['a' => 'blocked'])) ?>"><?= e(t('Blocked & muted accounts')) ?></a> · <a href="<?= e(url('connect/profile', ['a' => 'export'])) ?>"><?= e(t('Download my data')) ?></a></div>
</div></form>
<?php if (!in_app()): ?>
<div class="card shadow-sm mt-3"><div class="card-body"><h2 class="h6"><i class="bi bi-bell-fill text-primary"></i> <?= e(t('This device')) ?></h2>
  <p class="small text-muted"><?= e(t('Get alerts on this phone or computer even when CREDORA is closed.')) ?></p>
  <button type="button" class="btn btn-outline-primary btn-sm" data-push-enable data-key="<?= e(vapid_keys()['public'] ?? '') ?>" data-url="<?= e(url('api/v1', ['endpoint' => 'push_subscribe'])) ?>"><i class="bi bi-bell"></i> <?= e(t('Allow notifications on this device')) ?></button> <span class="small ms-2" data-push-status></span>
</div></div>
<?php endif; ?>
<?php if ($me['type'] === 'admin'): ?>
<div class="card shadow-sm mt-3" id="tfa"><div class="card-body"><h2 class="h6"><i class="bi bi-shield-lock-fill text-primary"></i> <?= e(t('Two-step sign-in')) ?> <?= !empty($me['totp_enabled']) ? '<span class="badge text-bg-success">' . e(t('On')) . '</span>' : '<span class="badge text-bg-secondary">' . e(t('Off')) . '</span>' ?></h2>
  <?php if ($codes) echo totp_codes_html($codes); ?>
  <?php if (!empty($me['totp_enabled'])): ?>
    <form method="post" class="d-flex flex-wrap gap-2"><?= csrf_field() ?><input class="form-control form-control-sm w-auto" type="password" name="current" placeholder="<?= e(t('Current password')) ?>" required><button class="btn btn-sm btn-light" name="form" value="2fa_codes"><?= e(t('New recovery codes')) ?></button><button class="btn btn-sm btn-outline-danger" name="form" value="2fa_disable"><?= e(t('Turn off')) ?></button></form>
  <?php else: ?>
    <p class="small"><?= e(t('Strongly recommended for the platform administrator account.')) ?></p>
    <?= totp_enrol_html(url('connect/settings'), (string)$_SESSION['tfa_setup'], $me['email']) ?>
  <?php endif; ?>
</div></div>
<?php endif; ?>
</div>
<div class="col-lg-6"><form method="post" class="card shadow-sm mb-3"><div class="card-body"><?= csrf_field() ?><input type="hidden" name="form" value="password">
  <h2 class="h6"><?= e(t('Change password')) ?></h2>
  <input class="form-control mb-2" type="password" name="current" placeholder="<?= e(t('Current password')) ?>" required autocomplete="current-password">
  <input class="form-control mb-2" type="password" name="new" placeholder="<?= e(t('New password')) ?>" required autocomplete="new-password">
  <button class="btn btn-primary"><?= e(t('Change password')) ?></button></div></form>
<form method="post" class="card shadow-sm border-danger" onsubmit="return confirm('<?= e(t('Deactivate your account?')) ?>')"><div class="card-body"><?= csrf_field() ?><input type="hidden" name="form" value="deactivate">
  <h2 class="h6 text-danger"><?= e(t('Deactivate account')) ?></h2><p class="small text-muted"><?= e(t('Your profile and posts are hidden. School accounts linked through My School are not affected.')) ?></p>
  <input class="form-control mb-2" type="password" name="current" placeholder="<?= e(t('Current password')) ?>" required><button class="btn btn-outline-danger"><?= e(t('Deactivate')) ?></button></div></form></div></div>
<?php connect_layout_end();
