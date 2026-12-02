<?php
/** Groups (professional communities): public/private/invite-only, moderation, posts, files (EC-FR-080..083). */
require_once __DIR__ . '/_lib.php';
$me = require_pu();
$uid = (int)$me['id'];
$a = action();
$cats = ['subject' => 'Subject', 'level' => 'Level', 'region' => 'Region', 'interest' => 'Professional interest'];
$purposes = ['community' => 'Community', 'mentorship' => 'Mentoring circle'];

function membership(int $gid, int $uid): ?array
{
    return one('SELECT * FROM community_members WHERE community_id=? AND user_id=?', [$gid, $uid]);
}

function is_mod(int $gid, int $uid): bool
{
    $m = membership($gid, $uid);
    return $m && $m['status'] === 'active' && in_array($m['role'], ['owner', 'moderator'], true);
}

function privacy_label(string $p): string
{
    return ['public' => '<i class="bi bi-globe-americas"></i> ' . e(t('Public group')), 'private' => '<i class="bi bi-lock-fill"></i> ' . e(t('Private group')), 'invite' => '<i class="bi bi-envelope-fill"></i> ' . e(t('Invite-only group'))][$p] ?? '';
}

if (is_post()) {
    csrf_check();
    if ($a === 'create') {
        $name = mb_substr(trim((string)post('name')), 0, 160);
        if (mb_strlen($name) < 3) { flash('error', t('Give the group a name.')); back(); }
        $slug = slugify($name);
        while (val('SELECT 1 FROM communities WHERE slug=?', [$slug])) $slug .= '-' . random_int(10, 99);
        $purpose = in_array(post('purpose'), ['community', 'mentorship'], true) ? post('purpose') : 'community';
        $category = in_array(post('category'), ['subject', 'level', 'region', 'interest'], true) ? post('category') : 'interest';
        $tag = mb_substr(trim((string)post('tag')), 0, 80);
        if ($purpose === 'mentorship' && (!in_array($category, ['subject', 'level'], true) || $tag === '')) { flash('error', t('For a mentoring circle, choose a subject or level and add its label.')); back(); }
        $cover = null;
        try { $cover = handle_upload('cover', 'covers', ['jpg', 'jpeg', 'png', 'webp'])['path'] ?? null; } catch (RuntimeException $e) { flash('error', $e->getMessage()); back(); }
        $gid = insert('communities', ['name' => $name, 'slug' => $slug, 'description' => mb_substr((string)post('description'), 0, 2000), 'privacy' => in_array(post('privacy'), ['public', 'private', 'invite'], true) ? post('privacy') : 'public', 'purpose' => $purpose, 'category' => $category, 'tag' => $tag, 'cover' => $cover, 'owner_id' => $uid]);
        insert('community_members', ['community_id' => $gid, 'user_id' => $uid, 'role' => 'owner']);
        audit('connect.group_create', 'community', $gid);
        redirect(url('connect/groups', ['a' => 'view', 'id' => $gid]));
    }
    $g = one('SELECT * FROM communities WHERE id=?', [int_in('id')]);
    if (!$g) abort(404);
    $gid = (int)$g['id'];
    switch ($a) {
        case 'edit':
            if (!is_mod($gid, $uid)) abort(403);
            $d = ['name' => mb_substr(trim((string)post('name')), 0, 160) ?: $g['name'], 'description' => mb_substr((string)post('description'), 0, 2000), 'tag' => mb_substr((string)post('tag'), 0, 80)];
            if ((int)$g['owner_id'] === $uid && in_array(post('privacy'), ['public', 'private', 'invite'], true)) $d['privacy'] = post('privacy');
            if ((int)$g['owner_id'] === $uid && in_array(post('purpose'), ['community', 'mentorship'], true)) $d['purpose'] = post('purpose');
            if (in_array(post('category'), ['subject', 'level', 'region', 'interest'], true)) $d['category'] = post('category');
            $nextPurpose = $d['purpose'] ?? $g['purpose'];
            $nextCategory = $d['category'] ?? $g['category'];
            if ($nextPurpose === 'mentorship' && (!in_array($nextCategory, ['subject', 'level'], true) || trim((string)$d['tag']) === '')) { flash('error', t('For a mentoring circle, choose a subject or level and add its label.')); back(); }
            try { if ($up = handle_upload('cover', 'covers', ['jpg', 'jpeg', 'png', 'webp'])) $d['cover'] = $up['path']; } catch (RuntimeException $e) { flash('error', $e->getMessage()); back(); }
            update('communities', $d, 'id=?', [$gid]);
            audit('connect.group_edit', 'community', $gid);
            flash('success', t('Group updated.'));
            break;
        case 'join':
            $m = membership($gid, $uid);
            if ($m && $m['status'] === 'banned') abort(403);
            if ($m && $m['status'] === 'invited') { update('community_members', ['status' => 'active'], 'community_id=? AND user_id=?', [$gid, $uid]); break; }
            if ($m) break;
            if ($g['privacy'] === 'invite') { flash('error', t('This group is invite-only.')); back(); }
            insert('community_members', ['community_id' => $gid, 'user_id' => $uid, 'status' => $g['privacy'] === 'public' ? 'active' : 'pending']);
            if ($g['privacy'] === 'private') { notify('platform', (int)$g['owner_id'], t('Request to join :g', ['g' => $g['name']]), $me['name'], url('connect/groups', ['a' => 'view', 'id' => $gid, 'tab' => 'members'])); flash('success', t('Request sent to the admins.')); }
            break;
        case 'leave':
            if ((int)$g['owner_id'] === $uid) { flash('error', t('Transfer ownership before leaving.')); back(); }
            q('DELETE FROM community_members WHERE community_id=? AND user_id=?', [$gid, $uid]);
            break;
        case 'member':
            if (!is_mod($gid, $uid)) abort(403);
            $target = int_in('user');
            if ($target === (int)$g['owner_id']) abort(403);
            $op = post('op');
            if ($op === 'approve') update('community_members', ['status' => 'active'], 'community_id=? AND user_id=?', [$gid, $target]);
            elseif ($op === 'remove') q('DELETE FROM community_members WHERE community_id=? AND user_id=?', [$gid, $target]);
            elseif ($op === 'ban') update('community_members', ['status' => 'banned'], 'community_id=? AND user_id=?', [$gid, $target]);
            elseif ($op === 'promote' && (int)$g['owner_id'] === $uid) update('community_members', ['role' => 'moderator'], 'community_id=? AND user_id=?', [$gid, $target]);
            elseif ($op === 'demote' && (int)$g['owner_id'] === $uid) update('community_members', ['role' => 'member'], 'community_id=? AND user_id=?', [$gid, $target]);
            audit('connect.group_member_' . $op, 'community', $gid, 'success', ['user' => $target]);
            redirect(url('connect/groups', ['a' => 'view', 'id' => $gid, 'tab' => 'members']));
        case 'invite':
            if (!is_mod($gid, $uid)) abort(403);
            $u = one('SELECT id FROM platform_users WHERE email=?', [strtolower((string)post('email'))]);
            if (!$u) { flash('error', t('No CREDORA account with that email.')); back(); }
            q('INSERT IGNORE INTO community_members (community_id, user_id, status) VALUES (?,?, "invited")', [$gid, $u['id']]);
            notify('platform', (int)$u['id'], t('Invitation to :g', ['g' => $g['name']]), '', url('connect/groups', ['a' => 'view', 'id' => $gid]));
            flash('success', t('Invitation sent.'));
            redirect(url('connect/groups', ['a' => 'view', 'id' => $gid, 'tab' => 'members']));
        case 'hide_post':
            if (!is_mod($gid, $uid)) abort(403);
            q("UPDATE posts SET status='hidden' WHERE id=? AND group_id=?", [int_in('post'), $gid]);
            audit('connect.group_post_hidden', 'post', int_in('post'));
            break;
    }
    redirect(url('connect/groups', ['a' => 'view', 'id' => $gid]));
}

/* ---------- Group page ---------- */
if ($a === 'view') {
    $g = one('SELECT * FROM communities WHERE id=?', [int_in('id')]);
    if (!$g) abort(404);
    $m = membership((int)$g['id'], $uid);
    $isMember = $m && $m['status'] === 'active';
    $canSee = $g['privacy'] === 'public' || $isMember;
    $mod = is_mod((int)$g['id'], $uid);
    $tab = in_array(get('tab'), ['posts', 'members', 'files', 'about'], true) ? get('tab') : 'posts';
    $n = (int) val("SELECT COUNT(*) FROM community_members WHERE community_id=? AND status='active'", [$g['id']]);
    $faces = all("SELECT u.id, u.name FROM community_members cm JOIN platform_users u ON u.id=cm.user_id WHERE cm.community_id=? AND cm.status='active' ORDER BY cm.joined_at DESC LIMIT 8", [$g['id']]);
    connect_layout_start($g['name']);
    ?>
    <div class="cx-card cx-hero">
      <div class="cx-hero-cover" style="<?= $g['cover'] ? 'background-image:url(' . e(file_url($g['cover'])) . ')' : 'background:linear-gradient(120deg,hsl(' . (crc32($g['name']) % 360) . ' 70% 42%),#1F47C9)' ?>"></div>
      <div class="cx-hero-body">
        <h1 class="cx-hero-title"><?= e($g['name']) ?></h1>
        <div class="cx-hero-meta"><?= privacy_label($g['privacy']) ?> · <strong><?= $n ?></strong> <?= e($n === 1 ? t('member') : t('members')) ?><?= $g['tag'] ? ' · ' . e($g['tag']) : '' ?></div>
        <div class="cx-hero-row">
          <div class="cx-faces"><?php foreach ($faces as $f): ?><a href="<?= e(url('connect/profile', ['id' => $f['id']])) ?>" title="<?= e($f['name']) ?>"><?= avatar(user_photo((int)$f['id']), $f['name'], 34) ?></a><?php endforeach; ?></div>
          <div class="cx-hero-actions">
            <?php if (!$m): ?><?= post_button(url('connect/groups', ['a' => 'join']), '<i class="bi bi-people-fill"></i> ' . e($g['privacy'] === 'public' ? t('Join group') : t('Request to join')), 'btn-primary', '', ['id' => $g['id']]) ?>
            <?php elseif ($m['status'] === 'pending'): ?><span class="btn cx-btn-grey disabled"><i class="bi bi-hourglass-split"></i> <?= e(t('Request pending')) ?></span>
            <?php elseif ($m['status'] === 'invited'): ?><?= post_button(url('connect/groups', ['a' => 'join']), e(t('Accept invitation')), 'btn-primary', '', ['id' => $g['id']]) ?>
            <?php elseif ($isMember): ?>
              <div class="dropdown"><button class="btn cx-btn-grey dropdown-toggle" data-bs-toggle="dropdown"><i class="bi bi-people-fill"></i> <?= e(t('Joined')) ?></button><ul class="dropdown-menu"><?php if ((int)$g['owner_id'] !== $uid): ?><li><?= post_button(url('connect/groups', ['a' => 'leave']), '<i class="bi bi-box-arrow-right me-2"></i>' . e(t('Leave group')), 'dropdown-item', t('Leave this group?'), ['id' => $g['id']]) ?></li><?php else: ?><li><span class="dropdown-item-text small text-muted"><?= e(t('You own this group')) ?></span></li><?php endif; ?></ul></div>
            <?php endif; ?>
            <?php if ($mod): ?><a class="btn cx-btn-grey" href="<?= e(url('connect/groups', ['a' => 'view', 'id' => $g['id'], 'tab' => 'members'])) ?>#invite"><i class="bi bi-person-plus-fill"></i> <?= e(t('Invite')) ?></a><button class="btn cx-btn-grey" data-bs-toggle="modal" data-bs-target="#gedit"><i class="bi bi-pencil-fill"></i> <span class="d-none d-sm-inline"><?= e(t('Edit')) ?></span></button><?php endif; ?>
          </div>
        </div>
      </div>
      <nav class="cx-hero-tabs"><?php foreach (['posts' => 'Discussion', 'members' => 'Members', 'files' => 'Files', 'about' => 'About'] as $k => $l): ?><a class="<?= $tab === $k ? 'active' : '' ?>" href="<?= e(url('connect/groups', ['a' => 'view', 'id' => $g['id'], 'tab' => $k])) ?>"><?= e(t($l)) ?></a><?php endforeach; ?></nav>
    </div>
    <?php
    if ($mod) {
        echo '<div class="modal fade cx-modal" id="gedit" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><form method="post" enctype="multipart/form-data" action="' . e(url('connect/groups', ['a' => 'edit'])) . '" class="modal-content">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$g['id'] . '"><div class="modal-header"><h2 class="modal-title h5">' . e(t('Edit group')) . '</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="' . e(t('Close')) . '"></button></div><div class="modal-body">'
            . '<label class="form-label">' . e(t('Name')) . '</label><input class="form-control mb-2" name="name" value="' . e($g['name']) . '" required>'
            . '<label class="form-label">' . e(t('Description')) . '</label><textarea class="form-control mb-2" name="description" rows="3">' . e($g['description']) . '</textarea>'
            . '<div class="row g-2 mb-2"><div class="col-6"><label class="form-label">' . e(t('Group purpose')) . '</label><select class="form-select" name="purpose">' . sel(array_map('t', $purposes), $g['purpose'], false) . '</select></div><div class="col-6"><label class="form-label">' . e(t('Category')) . '</label><select class="form-select" name="category">' . sel(array_map('t', $cats), $g['category'], false) . '</select></div><div class="col-12"><label class="form-label">' . e(t('Subject or level label')) . '</label><input class="form-control" name="tag" value="' . e($g['tag']) . '"></div></div>'
            . ((int)$g['owner_id'] === $uid ? '<label class="form-label">' . e(t('Privacy')) . '</label><select class="form-select mb-2" name="privacy">' . sel(['public' => t('Public'), 'private' => t('Private (approval)'), 'invite' => t('Invite-only')], $g['privacy'], false) . '</select>' : '')
            . '<label class="form-label">' . e(t('Cover photo')) . '</label><input class="form-control" type="file" name="cover" accept="image/*"></div><div class="modal-footer"><button class="btn btn-primary w-100">' . e(t('Save')) . '</button></div></form></div></div>';
    }
    if (!$canSee) { echo '<div class="cx-card p-4 text-center"><i class="bi bi-lock-fill fs-1 text-muted"></i><h2 class="h5 mt-2">' . e(t('This group is private')) . '</h2><p class="text-muted mb-0">' . e(t('Join this group to view or take part in the discussions.')) . '</p></div>'; connect_layout_end(); exit; }
    $about = '<div class="cx-card cx-side-card"><h2 class="h6 fw-bold">' . e(t('About')) . '</h2>' . ($g['description'] ? '<p class="small" style="white-space:pre-wrap">' . e($g['description']) . '</p>' : '') . ($g['purpose'] === 'mentorship' ? '<span class="chip mb-2"><i class="bi bi-mortarboard-fill me-1"></i>' . e(t('Mentoring circle')) . '</span>' : '') . '<div class="small mb-1">' . privacy_label($g['privacy']) . '</div><div class="small text-muted mb-1">' . e($g['privacy'] === 'public' ? t('Anyone can see who’s in the group and what they post.') : t('Only members can see who’s in the group and what they post.')) . '</div><div class="small"><i class="bi bi-tag-fill"></i> ' . e(t($cats[$g['category']] ?? '')) . ($g['tag'] ? ' · ' . e($g['tag']) : '') . '</div><div class="small text-muted mt-1"><i class="bi bi-clock-history"></i> ' . e(t('Created :d', ['d' => fdate($g['created_at'])])) . '</div></div>';
    if ($tab === 'about') { echo '<div class="cx-narrow">' . $about . '</div>'; connect_layout_end(); exit; }
    if ($tab === 'members') {
        $mem = all('SELECT cm.*, u.name FROM community_members cm JOIN platform_users u ON u.id=cm.user_id WHERE cm.community_id=? ORDER BY FIELD(cm.status,"pending","active","invited","banned"), FIELD(cm.role,"owner","moderator","member"), u.name', [$g['id']]);
        echo '<div class="cx-narrow"><div class="cx-card p-3"><h2 class="h6 fw-bold">' . e(t('Members')) . ' · ' . $n . '</h2>';
        foreach ($mem as $x) {
            if (!$mod && $x['status'] !== 'active') continue;
            echo '<div class="cx-rail-item"><a href="' . e(url('connect/profile', ['id' => $x['user_id']])) . '">' . avatar(user_photo((int)$x['user_id']), $x['name'], 44) . '</a><span><a class="text-reset fw-semibold" href="' . e(url('connect/profile', ['id' => $x['user_id']])) . '">' . e($x['name']) . '</a><small>' . e(t(['owner' => 'Admin', 'moderator' => 'Moderator', 'member' => 'Member'][$x['role']])) . ($x['status'] !== 'active' ? ' · ' . e(t(ucfirst($x['status']))) : '') . '</small></span>';
            if ($mod && (int)$x['user_id'] !== (int)$g['owner_id'] && (int)$x['user_id'] !== $uid) {
                echo '<form method="post" action="' . e(url('connect/groups', ['a' => 'member'])) . '" class="d-flex gap-1 ms-auto">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$g['id'] . '"><input type="hidden" name="user" value="' . (int)$x['user_id'] . '">';
                if ($x['status'] === 'pending') echo '<button class="btn btn-sm btn-primary" name="op" value="approve">' . e(t('Approve')) . '</button>';
                echo '<div class="dropdown"><button type="button" class="cx-round sm" data-bs-toggle="dropdown" aria-label="' . e(t('More')) . '"><i class="bi bi-three-dots"></i></button><ul class="dropdown-menu dropdown-menu-end">';
                if ((int)$g['owner_id'] === $uid && $x['status'] === 'active') echo '<li><button class="dropdown-item" name="op" value="' . ($x['role'] === 'moderator' ? 'demote' : 'promote') . '">' . e($x['role'] === 'moderator' ? t('Remove as moderator') : t('Make moderator')) . '</button></li>';
                echo '<li><button class="dropdown-item" name="op" value="remove">' . e(t('Remove from group')) . '</button></li><li><button class="dropdown-item text-danger" name="op" value="ban">' . e(t('Ban')) . '</button></li></ul></div></form>';
            }
            echo '</div>';
        }
        echo '</div>';
        if ($mod) echo '<form method="post" action="' . e(url('connect/groups', ['a' => 'invite'])) . '" class="cx-card p-3 d-flex gap-2" id="invite">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$g['id'] . '"><input class="form-control" type="email" name="email" placeholder="' . e(t('Invite a teacher by email')) . '" required><button class="btn btn-primary">' . e(t('Invite')) . '</button></form>';
        echo '</div>';
        connect_layout_end();
        exit;
    }
    echo '<div class="cx-feed-grid"><div class="cx-feed">';
    if ($isMember && $tab === 'posts') echo cx_composer($me, ['group' => $g['id']], t('Write something to the group…'));
    $where = $tab === 'files' ? " AND p.media_path IS NOT NULL" : '';
    $posts = all("SELECT p.* FROM posts p WHERE p.group_id=? AND p.status='active' $where ORDER BY p.kind='announcement' DESC, p.created_at DESC LIMIT 50", [$g['id']]);
    foreach ($posts as $p) {
        echo render_post($p);
        if ($mod) echo '<div class="text-end mt-n2 mb-2">' . post_button(url('connect/groups', ['a' => 'hide_post']), '<i class="bi bi-eye-slash"></i> ' . e(t('Hide from group')), 'btn-sm btn-link text-danger', t('Hide this post from the group?'), ['id' => $g['id'], 'post' => $p['id']]) . '</div>';
    }
    if (!$posts) echo '<div class="cx-card p-3">' . empty_state($tab === 'files' ? t('No files shared yet.') : t('No posts yet. Be the first to start a discussion!'), 'chat-square') . '</div>';
    echo '</div><aside class="cx-rail">' . $about . '</aside></div>';
    connect_layout_end();
    exit;
}

/* ---------- Groups home ---------- */
$tab = in_array(get('tab'), ['feed', 'discover', 'mine'], true) ? get('tab') : 'feed';
$cat = array_key_exists((string)get('cat'), $cats) ? get('cat') : '';
$purpose = in_array((string)get('purpose'), ['community', 'mentorship'], true) ? (string)get('purpose') : '';
$q = trim((string)get('q', ''));
$mine = all("SELECT g.*, (SELECT COUNT(*) FROM community_members m2 WHERE m2.community_id=g.id AND m2.status='active') n FROM communities g JOIN community_members m ON m.community_id=g.id AND m.user_id=? AND m.status='active' ORDER BY g.name", [$uid]);
connect_layout_start(t('Groups'));
echo '<div class="cx-section-head"><h1 class="cx-page-title mb-0">' . e(t('Groups')) . '</h1><button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#gnew"><i class="bi bi-plus-lg"></i> ' . e(t('Create group')) . '</button></div>';
echo '<nav class="cx-chips">';
foreach (['feed' => 'Your feed', 'discover' => 'Discover', 'mine' => 'Your groups'] as $k => $l) echo '<a class="cx-chip' . ($tab === $k ? ' active' : '') . '" href="' . e(url('connect/groups', ['tab' => $k])) . '">' . e(t($l)) . '</a>';
echo '</nav>';
$card = function (array $g) use ($uid, $cats): string {
    $m = membership((int)$g['id'], $uid);
    $btn = $m && $m['status'] === 'active' ? '<a class="btn cx-btn-grey w-100" href="' . e(url('connect/groups', ['a' => 'view', 'id' => $g['id']])) . '">' . e(t('View group')) . '</a>'
        : ($m && $m['status'] === 'pending' ? '<span class="btn cx-btn-grey w-100 disabled">' . e(t('Request pending')) . '</span>'
        : post_button(url('connect/groups', ['a' => 'join']), e($g['privacy'] === 'public' ? t('Join group') : t('Request to join')), 'btn-primary-soft w-100', '', ['id' => $g['id']]));
    return '<div class="cx-card cx-gcard"><a class="cx-gcard-cover" href="' . e(url('connect/groups', ['a' => 'view', 'id' => $g['id']])) . '" style="' . ($g['cover'] ? 'background-image:url(' . e(file_url($g['cover'])) . ')' : 'background:linear-gradient(120deg,hsl(' . (crc32($g['name']) % 360) . ' 70% 42%),#1F47C9)') . '"></a><div class="cx-gcard-body">' . ($g['purpose'] === 'mentorship' ? '<span class="chip mb-2"><i class="bi bi-mortarboard-fill me-1"></i>' . e(t('Mentoring circle')) . '</span>' : '') . '<a class="fw-bold text-reset" href="' . e(url('connect/groups', ['a' => 'view', 'id' => $g['id']])) . '">' . e($g['name']) . '</a><div class="small text-muted">' . e(t($cats[$g['category']] ?? '')) . ($g['tag'] ? ' · ' . e($g['tag']) : '') . ' · ' . (int)$g['n'] . ' ' . e(t('members')) . '</div>' . ($g['description'] ? '<div class="small mt-1 cx-clamp2">' . e($g['description']) . '</div>' : '') . '<div class="mt-auto pt-2">' . str_replace('d-inline', 'd-block', $btn) . '</div></div></div>';
};
if ($tab === 'feed') {
    echo '<div class="cx-feed-grid"><div class="cx-feed">';
    $ids = array_map('intval', array_column($mine, 'id'));
    $posts = $ids ? all("SELECT p.* FROM posts p WHERE p.group_id IN (" . in_list($ids) . ") AND p.status='active' ORDER BY p.created_at DESC LIMIT 30", $ids) : [];
    foreach ($posts as $p) echo render_post($p);
    if (!$posts) echo '<div class="cx-card p-4 text-center">' . empty_state($ids ? t('No new posts in your groups.') : t('Join groups to see their discussions here.'), 'collection') . '<a class="btn btn-primary" href="' . e(url('connect/groups', ['tab' => 'discover'])) . '">' . e(t('Discover groups')) . '</a></div>';
    echo '</div><aside class="cx-rail"><div class="cx-rail-block"><div class="cx-rail-h">' . e(t('Your groups')) . '</div>';
    foreach ($mine as $g) echo '<a class="cx-rail-item" href="' . e(url('connect/groups', ['a' => 'view', 'id' => $g['id']])) . '">' . group_thumb($g, 40) . '<span><strong>' . e($g['name']) . '</strong><small>' . (int)$g['n'] . ' ' . e(t('members')) . '</small></span></a>';
    if (!$mine) echo '<span class="small text-muted">' . e(t('You have not joined any group yet.')) . '</span>';
    echo '</div></aside></div>';
} elseif ($tab === 'mine') {
    echo '<div class="cx-grid3">';
    foreach ($mine as $g) echo $card($g);
    echo '</div>';
    if (!$mine) echo '<div class="cx-card p-3">' . empty_state(t('You have not joined any group yet.'), 'collection') . '</div>';
} else {
    $where = "g.privacy<>'invite'";
    $args = [];
    if ($purpose !== '') { $where .= ' AND g.purpose=?'; $args[] = $purpose; }
    if ($cat) { $where .= ' AND g.category=?'; $args[] = $cat; }
    if ($q !== '') { $where .= ' AND (g.name LIKE ? OR g.description LIKE ? OR g.tag LIKE ?)'; array_push($args, "%$q%", "%$q%", "%$q%"); }
    $all = all("SELECT g.*, (SELECT COUNT(*) FROM community_members m WHERE m.community_id=g.id AND m.status='active') n FROM communities g WHERE $where ORDER BY n DESC LIMIT 60", $args);
    echo '<form class="cx-filter" action="index.php"><input type="hidden" name="r" value="connect/groups"><input type="hidden" name="tab" value="discover"><div class="cx-search wide"><i class="bi bi-search"></i><input name="q" value="' . e($q) . '" placeholder="' . e(t('Search groups')) . '"></div><select class="form-select" name="purpose" onchange="this.form.submit()">' . sel(array_map('t', $purposes), $purpose, true, t('All group types')) . '</select><select class="form-select" name="cat" onchange="this.form.submit()">' . sel(array_map('t', $cats), $cat, true, t('All categories')) . '</select></form><div class="cx-grid3">';
    foreach ($all as $g) echo $card($g);
    echo '</div>';
    if (!$all) echo '<div class="cx-card p-3">' . empty_state(t('No groups found.'), 'collection') . '</div>';
}
echo '<div class="modal fade cx-modal" id="gnew" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-fullscreen-sm-down"><form method="post" enctype="multipart/form-data" action="' . e(url('connect/groups', ['a' => 'create'])) . '" class="modal-content">' . csrf_field() . '<div class="modal-header"><h2 class="modal-title h5 w-100 text-center">' . e(t('Create group')) . '</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="' . e(t('Close')) . '"></button></div><div class="modal-body">'
    . '<input class="form-control form-control-lg mb-2" name="name" placeholder="' . e(t('Group name')) . '" required>'
    . '<select class="form-select mb-2" name="privacy">' . sel(['public' => '🌐 ' . t('Public — anyone can see posts'), 'private' => '🔒 ' . t('Private — members approved by admins'), 'invite' => '✉️ ' . t('Invite-only')], 'public', false) . '</select>'
    . '<select class="form-select mb-2" name="purpose">' . sel(array_map('t', $purposes), 'community', false) . '</select>'
    . '<div class="small text-muted mb-2">' . e(t('Mentoring circles are grouped by subject or level. Add a matching topic label.')) . '</div>'
    . '<textarea class="form-control mb-2" name="description" rows="3" placeholder="' . e(t('What is this group about?')) . '"></textarea>'
    . '<div class="row g-2 mb-2"><div class="col-6"><select class="form-select" name="category">' . sel(array_map('t', $cats), 'subject', false) . '</select></div><div class="col-6"><input class="form-control" name="tag" placeholder="' . e(t('e.g. Mathematics or Primary')) . '"></div></div>'
    . '<label class="form-label small">' . e(t('Cover photo (optional)')) . '</label><input class="form-control" type="file" name="cover" accept="image/*"></div><div class="modal-footer"><button class="btn btn-primary w-100">' . e(t('Create')) . '</button></div></form></div></div>';
connect_layout_end();
