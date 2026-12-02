<?php
/** CREDORA Connect layout (SRS 16.2): social top bar with tabs, shortcut sidebar, main column. */

/** Shortcuts for the signed-in account: [label, route, icon, colour, params]. */
function connect_menu_items(?array $u): array
{
    $I = fn($l, $r, $ic, $c, $p = []) => [$l, $r, $ic, $c, $p];
    $items = [
        $I('Network', 'connect/network', 'people-fill', '#1F6FEB'),
        $I('Groups', 'connect/groups', 'collection-fill', '#0EA5E9'),
        $I('Pages', 'connect/pages', 'flag-fill', '#F97316'),
        $I('Stories', 'connect/stories', 'record-circle-fill', '#A855F7'),
        $I('Messages', 'connect/messages', 'chat-dots-fill', '#2563EB'),
        $I('Jobs', 'careers/jobs', 'briefcase-fill', '#B45309'),
        $I('My Applications', 'careers/applications', 'send-check-fill', '#0D9488'),
        $I('CV Builder', 'careers/cv', 'file-earmark-person-fill', '#16A34A'),
        $I('Mentoring', 'connect/mentoring', 'mortarboard-fill', '#0891B2'),
        $I('Teacher training', 'connect/training', 'journal-bookmark-fill', '#0F766E'),
        $I('Events & Training', 'connect/events', 'calendar-event-fill', '#E11D48'),
        $I('Resources', 'connect/resources', 'folder-fill', '#CA8A04'),
        $I('Saved', 'connect/feed', 'bookmark-fill', '#7C3AED', ['view' => 'saved']),
        $I('My School', 'connect/myschool', 'building-check', '#1F47C9'),
        $I('AI Assistant', 'connect/ai', 'stars', '#DB2777'),
        $I('Settings', 'connect/settings', 'gear-fill', '#64748B'),
    ];
    if ($u && $u['type'] === 'institution') {
        $items = array_values(array_filter($items, fn($i) => !in_array($i[1], ['careers/cv', 'connect/myschool', 'careers/applications'], true)));
        array_unshift($items, $I('Recruitment', 'careers/manage', 'kanban-fill', '#1F47C9'), $I('Institution Page', 'careers/institution', 'building-fill', '#0F766E', ['a' => 'edit']));
    }
    if ($u && $u['type'] === 'admin') $items[] = $I('Platform Admin', 'platform/admin', 'shield-lock-fill', '#0F172A');
    return $items;
}

function cx_icon(string $icon, string $color, int $size = 36): string
{
    return '<span class="cx-ic" style="--c:' . e($color) . ';width:' . $size . 'px;height:' . $size . 'px"><i class="bi bi-' . e($icon) . '"></i></span>';
}

/** Stylesheet and script for Connect pages (passed to html_head). */
function cx_head(): string
{
    return '<link href="' . asset('css/connect.css') . '" rel="stylesheet"><script src="' . asset('js/connect.js') . '" defer></script>';
}

function connect_layout_start(string $title): void
{
    $u = pu();
    html_head($title, cx_head());
    $uid = (int)($u['id'] ?? 0);
    $unread = $u ? unread_count('platform', $uid) : 0;
    $msgs = $u ? (int) val("SELECT COUNT(DISTINCT m.conversation_id) FROM p_messages m JOIN p_conversation_members cm ON cm.conversation_id=m.conversation_id AND cm.user_id=? WHERE m.user_id<>? AND (cm.last_read_at IS NULL OR m.created_at > cm.last_read_at)", [$uid, $uid]) : 0;
    $cur = (string) get('r', '');
    $photo = $u ? user_photo_of($uid) : null;
    $teacherApp = (app_client()['app'] ?? '') === 'teacher';
    $tabs = [
        ['Home', 'connect/feed', 'house-door', 'house-door-fill'],
        ['Network', 'connect/network', 'people', 'people-fill'],
        ['Groups', 'connect/groups', 'collection', 'collection-fill'],
        ['Pages', 'connect/pages', 'flag', 'flag-fill'],
        ['Jobs', 'careers/jobs', 'briefcase', 'briefcase-fill'],
    ];
    // Teachers using the Teacher app reach their school from the same bar
    if ($teacherApp) $tabs[3] = ['My School', sms_user() ? 'sms/dashboard' : 'connect/myschool', 'building', 'building-fill'];
    $isTab = fn($r) => $cur === $r && !($r === 'connect/feed' && get('view') === 'saved');
    ?>
<body class="app-connect cx">
<a class="visually-hidden-focusable skip-link" href="#main"><?= e(t('Skip to content')) ?></a>
<header class="cx-top">
  <div class="cx-top-left">
    <a class="cx-logo" href="<?= e(url('connect/feed')) ?>" aria-label="CREDORA Connect"><span class="brand-mark"></span></a>
    <form class="cx-search" action="index.php" role="search">
      <input type="hidden" name="r" value="connect/search">
      <i class="bi bi-search"></i>
      <input name="q" placeholder="<?= e(t('Search CREDORA')) ?>" aria-label="<?= e(t('Search')) ?>" value="<?= e(get('q', '')) ?>">
    </form>
  </div>
  <?php if ($u): ?>
  <nav class="cx-tabs" aria-label="<?= e(t('Main navigation')) ?>">
    <?php foreach ($tabs as [$l, $r, $ic, $icOn]): $on = $isTab($r); ?>
      <a href="<?= e(url($r)) ?>" class="cx-tab<?= $on ? ' active' : '' ?>"<?= $on ? ' aria-current="page"' : '' ?> title="<?= e(t($l)) ?>"><i class="bi bi-<?= $on ? $icOn : $ic ?>"></i><span class="cx-tab-label"><?= e(t($l)) ?></span></a>
    <?php endforeach; ?>
    <a href="<?= e(url('connect/menu')) ?>" class="cx-tab cx-tab-menu<?= $cur === 'connect/menu' ? ' active' : '' ?>" title="<?= e(t('Menu')) ?>"><i class="bi bi-list"></i><span class="cx-tab-label"><?= e(t('Menu')) ?></span></a>
  </nav>
  <div class="cx-top-right">
    <?= lang_toggle() ?>
    <a class="cx-round d-md-none" href="<?= e(url('connect/search')) ?>" aria-label="<?= e(t('Search')) ?>"><i class="bi bi-search"></i></a>
    <a class="cx-round d-none d-md-grid" href="<?= e(url('connect/menu')) ?>" aria-label="<?= e(t('Menu')) ?>"><i class="bi bi-grid-3x3-gap-fill"></i></a>
    <a class="cx-round" href="<?= e(url('connect/messages')) ?>" aria-label="<?= e(t('Messages')) ?>"><i class="bi bi-chat-dots-fill"></i><?php if ($msgs): ?><b class="cx-badge"><?= $msgs > 9 ? '9+' : $msgs ?></b><?php endif; ?></a>
    <a class="cx-round" href="<?= e(url('connect/notifications')) ?>" aria-label="<?= e(t('Notifications')) ?>"><i class="bi bi-bell-fill"></i><?php if ($unread): ?><b class="cx-badge"><?= $unread > 9 ? '9+' : $unread ?></b><?php endif; ?></a>
    <div class="dropdown">
      <button class="cx-me-btn" data-bs-toggle="dropdown" aria-label="<?= e(t('Account')) ?>"><?= avatar($photo, $u['name'], 40) ?></button>
      <div class="dropdown-menu dropdown-menu-end cx-account">
        <a class="cx-account-me" href="<?= e(url('connect/profile', ['id' => $uid])) ?>"><?= avatar($photo, $u['name'], 44) ?><span><strong><?= e($u['name']) ?></strong><small><?= e(t('See your profile')) ?></small></span></a>
        <hr class="dropdown-divider">
        <a class="dropdown-item" href="<?= e(url('connect/profile', ['a' => 'edit'])) ?>"><?= cx_icon('pencil-fill', '#64748B', 32) ?> <?= e(t('Edit profile')) ?></a>
        <a class="dropdown-item" href="<?= e(url('connect/billing')) ?>"><?= cx_icon('gem', '#64748B', 32) ?> <?= e(t('Plans & billing')) ?></a>
        <a class="dropdown-item" href="<?= e(url('connect/settings')) ?>"><?= cx_icon('gear-fill', '#64748B', 32) ?> <?= e(t('Settings & privacy')) ?></a>
        <form method="post" action="<?= e(url('connect/auth', ['a' => 'logout'])) ?>"><?= csrf_field() ?><button class="dropdown-item"><?= cx_icon('box-arrow-right', '#64748B', 32) ?> <?= e(t('Sign out')) ?></button></form>
      </div>
    </div>
  </div>
  <?php else: ?>
  <div class="cx-top-right"><?= lang_toggle() ?><a class="btn btn-primary btn-sm" href="<?= e(url('connect/auth')) ?>"><?= e(t('Sign in')) ?></a></div>
  <?php endif; ?>
</header>
<div class="cx-body<?= $u ? '' : ' no-side' ?>">
  <?php if ($u): ?>
  <aside class="cx-side" aria-label="<?= e(t('Shortcuts')) ?>">
    <a class="cx-side-link" href="<?= e(url('connect/profile', ['id' => $uid])) ?>"><?= avatar($photo, $u['name'], 36) ?><span><?= e($u['name']) ?></span></a>
    <?php foreach (connect_menu_items($u) as [$l, $r, $ic, $c, $p]): $on = $cur === $r && (get('view', '') === ($p['view'] ?? '')) && (get('a', '') === ($p['a'] ?? get('a', ''))); ?>
      <a class="cx-side-link<?= $on ? ' active' : '' ?>" href="<?= e(url($r, $p)) ?>"><?= cx_icon($ic, $c) ?><span><?= e(t($l)) ?></span></a>
    <?php endforeach; ?>
    <?php $groups = all("SELECT g.id, g.name, g.cover FROM communities g JOIN community_members m ON m.community_id=g.id AND m.user_id=? AND m.status='active' ORDER BY m.joined_at DESC LIMIT 6", [$uid]); if ($groups): ?>
      <div class="cx-side-h"><?= e(t('Your groups')) ?></div>
      <?php foreach ($groups as $g): ?><a class="cx-side-link" href="<?= e(url('connect/groups', ['a' => 'view', 'id' => $g['id']])) ?>"><?= group_thumb($g, 36) ?><span><?= e($g['name']) ?></span></a><?php endforeach; ?>
    <?php endif; ?>
    <div class="cx-side-foot">CREDORA Connect · <?= e(t('Developed by CodeRoot Technologies')) ?></div>
  </aside>
  <?php endif; ?>
  <main id="main" class="cx-main">
    <?php
    $own = ['connect/feed' => true, 'connect/profile' => get('a', '') !== 'edit', 'connect/post' => true, 'careers/institution' => get('a', '') !== 'edit', 'careers/jobs' => get('a', '') === 'view', 'connect/stories' => true, 'connect/groups' => true, 'connect/pages' => true, 'careers/cv' => get('a', '') !== 'letter', 'connect/events' => get('a', '') === 'view', 'connect/resources' => get('a', '') === 'view', 'connect/training' => true, 'connect/menu' => true];
    if (empty($own[$cur])) echo '<h1 class="cx-page-title">' . e($title) . '</h1>';
    echo flash_html();
}

function connect_layout_end(): void
{
    echo '</main></div>';
    html_foot();
}

/** Profile photo of a Connect account (teacher photo, else institution logo). */
function user_photo_of(int $uid): ?string
{
    static $c = [];
    return $c[$uid] ??= (val('SELECT photo FROM teacher_profiles WHERE user_id=?', [$uid]) ?: (val('SELECT logo FROM institution_pages WHERE owner_id=? LIMIT 1', [$uid]) ?: null));
}

/** Square group thumbnail: cover photo, or coloured initials. */
function group_thumb(array $g, int $size = 40): string
{
    if (!empty($g['cover'])) return '<img src="' . e(file_url($g['cover'])) . '" class="cx-thumb" width="' . $size . '" height="' . $size . '" alt="">';
    $hue = crc32((string)$g['name']) % 360;
    return '<span class="cx-thumb cx-thumb-txt" style="width:' . $size . 'px;height:' . $size . 'px;background:hsl(' . $hue . ' 70% 45%)">' . e(initials((string)$g['name'])) . '</span>';
}
