<?php
/**
 * Declarative, tenant-scoped CRUD for configuration entities.
 * Enforces permissions server-side, scopes every query to the tenant, validates, audits.
 */

function crud_options(array $f): array
{
    if (isset($f['options'])) return is_callable($f['options']) ? ($f['options'])() : $f['options'];
    return [];
}

function crud_post(array $c): void
{
    if (!is_post() || !isset($_POST['_crud']) || $_POST['_crud'] !== $c['table']) return;
    csrf_check();
    require_perm($c['perm_manage']);
    $base = url($c['route'], $c['params'] ?? []);
    $id = int_in('id');
    if (post('_do') === 'delete') {
        $row = tfind($c['table'], $id);
        if (!empty($c['can_delete']) && ($err = ($c['can_delete'])($row))) { flash('error', $err); redirect($base); }
        q('DELETE FROM ' . qi($c['table']) . ' WHERE id=? AND school_id=?', [$id, sid()]);
        audit($c['table'] . '.delete', $c['table'], $id, 'success', $row);
        flash('success', t('Deleted.'));
        redirect($base);
    }
    $data = [];
    $errors = [];
    foreach ($c['fields'] as $name => $f) {
        $type = $f['type'] ?? 'text';
        if (!empty($f['readonly'])) continue;
        $v = $_POST[$name] ?? null;
        if ($type === 'checkbox') { $data[$name] = $v ? 1 : 0; continue; }
        $v = is_string($v) ? trim($v) : $v;
        $bad = function (string $msg) use (&$errors, $name) { $errors[] = $msg; $GLOBALS['_field_errors'][$name] = $msg; };
        if (($v === '' || $v === null)) {
            if (!empty($f['required'])) $bad(t(':f is required.', ['f' => t($f['label'])]));
            $data[$name] = $f['default'] ?? null;
            continue;
        }
        if ($type === 'number' && !is_numeric($v)) { $bad(t(':f must be a number.', ['f' => t($f['label'])])); continue; }
        if ($type === 'number' && isset($f['min']) && $v < $f['min']) $bad(t(':f must be at least :m.', ['f' => t($f['label']), 'm' => $f['min']]));
        if ($type === 'number' && isset($f['max']) && $v > $f['max']) $bad(t(':f must be at most :m.', ['f' => t($f['label']), 'm' => $f['max']]));
        if ($type === 'email' && !filter_var($v, FILTER_VALIDATE_EMAIL)) $bad(t(':f is not a valid email.', ['f' => t($f['label'])]));
        if ($type === 'date' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) $bad(t(':f is not a valid date.', ['f' => t($f['label'])]));
        if ($type === 'select') {
            $opts = crud_options($f);
            if (!array_key_exists($v, $opts)) { $bad(t(':f has an invalid value.', ['f' => t($f['label'])])); continue; }
        }
        $data[$name] = is_string($v) ? mb_substr($v, 0, $f['maxlen'] ?? 5000) : $v;
    }
    if (!empty($c['validate']) && ($err = ($c['validate'])($data, $id))) $errors[] = $err;
    if ($errors) {
        foreach ($errors as $er) flash('error', $er);
        $_SESSION['_old'] = $_POST;
        redirect(url($c['route'], ($c['params'] ?? []) + ['do' => $id ? 'edit' : 'new', 'id' => $id ?: null]));
    }
    if (!empty($c['before_save'])) ($c['before_save'])($data, $id);
    if ($id) {
        $old = tfind($c['table'], $id);
        update($c['table'], $data, 'id=? AND school_id=?', [$id, sid()]);
        audit($c['table'] . '.update', $c['table'], $id, 'success', ['before' => array_intersect_key($old, $data), 'after' => $data]);
    } else {
        $data['school_id'] = sid();
        $id = insert($c['table'], $data);
        audit($c['table'] . '.create', $c['table'], $id, 'success', $data);
    }
    if (!empty($c['after_save'])) ($c['after_save'])($id, $data);
    flash('success', t('Saved.'));
    redirect($base);
}

function crud_render(array $c): void
{
    $do = get('do', 'list');
    $manage = can($c['perm_manage']);
    $route = $c['route'];
    $params = $c['params'] ?? [];
    if (in_array($do, ['new', 'edit'], true) && $manage) {
        $row = $do === 'edit' ? tfind($c['table'], int_in('id')) : ($c['defaults'] ?? []);
        $old = $_SESSION['_old'] ?? null;
        unset($_SESSION['_old']);
        if ($old) $row = array_merge($row, $old);
        echo '<div class="card shadow-sm"><div class="card-body"><h2 class="h6 mb-3">' . e($do === 'edit' ? t('Edit') : t('New')) . ' — ' . e(t($c['singular'] ?? $c['title'])) . '</h2>';
        echo '<form method="post" action="' . e(url($route, $params)) . '" class="row g-3">' . csrf_field() . '<input type="hidden" name="_crud" value="' . e($c['table']) . '"><input type="hidden" name="id" value="' . (int)($row['id'] ?? 0) . '">';
        foreach ($c['fields'] as $name => $f) {
            $type = $f['type'] ?? 'text';
            $val = $row[$name] ?? ($f['default'] ?? '');
            $col = $f['col'] ?? ($type === 'textarea' ? 12 : 6);
            $req = !empty($f['required']) ? ' required' : '';
            $id = 'f_' . $name;
            echo '<div class="col-md-' . (int)$col . '">';
            if ($type === 'checkbox') {
                echo '<div class="form-check mt-4"><input class="form-check-input" type="checkbox" name="' . e($name) . '" id="' . $id . '" value="1"' . ($val ? ' checked' : '') . '><label class="form-check-label" for="' . $id . '">' . e(t($f['label'])) . '</label></div></div>';
                continue;
            }
            echo '<label class="form-label" for="' . $id . '">' . e(t($f['label'])) . (!empty($f['required']) ? ' <span class="text-danger">*</span>' : '') . '</label>';
            if ($type === 'select') echo '<select class="form-select" name="' . e($name) . '" id="' . $id . '"' . $req . '>' . sel(crud_options($f), $val, empty($f['required'])) . '</select>';
            elseif ($type === 'textarea') echo '<textarea class="form-control" rows="3" name="' . e($name) . '" id="' . $id . '"' . $req . '>' . e($val) . '</textarea>';
            else echo '<input class="form-control" type="' . e($type === 'number' ? 'number' : $type) . '"' . ($type === 'number' ? ' step="' . e($f['step'] ?? 'any') . '"' : '') . ' name="' . e($name) . '" id="' . $id . '" value="' . e($val) . '"' . $req . '>';
            if (!empty($f['help'])) echo '<div class="form-text">' . e(t($f['help'])) . '</div>';
            echo '</div>';
        }
        echo '<div class="col-12 d-flex gap-2"><button class="btn btn-primary">' . e(t('Save')) . '</button><a class="btn btn-light" href="' . e(url($route, $params)) . '">' . e(t('Cancel')) . '</a></div></form></div></div>';
        return;
    }
    // List
    $where = 'school_id=?';
    $args = [sid()];
    $qv = (string) get('q', '');
    if ($qv !== '' && !empty($c['search'])) {
        $where .= ' AND (' . implode(' OR ', array_map(fn($s) => qi($s) . ' LIKE ?', $c['search'])) . ')';
        foreach ($c['search'] as $s) $args[] = '%' . $qv . '%';
    }
    if (!empty($c['where'])) { $where .= ' AND ' . $c['where'][0]; $args = array_merge($args, $c['where'][1]); }
    [$off, $lim, $page] = pager(30);
    $total = (int) val('SELECT COUNT(*) FROM ' . qi($c['table']) . ' WHERE ' . $where, $args);
    $rows = all('SELECT * FROM ' . qi($c['table']) . ' WHERE ' . $where . ' ORDER BY ' . ($c['order'] ?? 'id DESC') . " LIMIT $lim OFFSET $off", $args);
    echo '<div class="card shadow-sm"><div class="card-body">';
    echo '<div class="d-flex flex-wrap gap-2 align-items-center mb-3"><h2 class="h6 mb-0 me-auto">' . e(t($c['title'])) . ' <span class="text-muted">(' . $total . ')</span></h2>';
    if (!empty($c['search'])) {
        echo '<form class="d-flex gap-1" action="index.php"><input type="hidden" name="r" value="' . e($route) . '">';
        foreach ($params as $k => $v) echo '<input type="hidden" name="' . e($k) . '" value="' . e($v) . '">';
        echo '<input class="form-control form-control-sm" name="q" value="' . e($qv) . '" placeholder="' . e(t('Search')) . '"></form>';
    }
    if ($manage) echo '<a class="btn btn-sm btn-primary" href="' . e(url($route, $params + ['do' => 'new'])) . '"><i class="bi bi-plus-lg"></i> ' . e(t('Add')) . '</a>';
    echo '</div>';
    if (!$rows) { echo empty_state(t('Nothing here yet.')) . '</div></div>'; return; }
    echo '<div class="table-responsive"><table class="table table-sm table-hover align-middle"><thead><tr>';
    foreach ($c['list'] as $col) echo '<th>' . e(t($c['fields'][$col]['label'] ?? ucfirst($col))) . '</th>';
    if ($manage) echo '<th class="text-end">' . e(t('Actions')) . '</th>';
    echo '</tr></thead><tbody>';
    $optCache = [];
    foreach ($rows as $r) {
        echo '<tr>';
        foreach ($c['list'] as $col) {
            $f = $c['fields'][$col] ?? [];
            $v = $r[$col] ?? '';
            if (isset($c['display'][$col])) { echo '<td>' . ($c['display'][$col])($v, $r) . '</td>'; continue; }
            if (($f['type'] ?? '') === 'select') { $optCache[$col] ??= crud_options($f); $v = $optCache[$col][$v] ?? $v; }
            if (($f['type'] ?? '') === 'checkbox') $v = $v ? '✓' : '—';
            if (($f['type'] ?? '') === 'date') $v = fdate($v);
            if (!empty($f['money'])) $v = money($v);
            echo '<td>' . e(t((string)$v)) . '</td>';
        }
        if ($manage) {
            echo '<td class="text-end text-nowrap"><a class="btn btn-sm btn-light" href="' . e(url($route, $params + ['do' => 'edit', 'id' => $r['id']])) . '" aria-label="' . e(t('Edit')) . '"><i class="bi bi-pencil"></i></a> ';
            echo '<form method="post" action="' . e(url($route, $params)) . '" class="d-inline" onsubmit="return confirm(\'' . e(t('Delete this record?')) . '\')">' . csrf_field() . '<input type="hidden" name="_crud" value="' . e($c['table']) . '"><input type="hidden" name="_do" value="delete"><input type="hidden" name="id" value="' . (int)$r['id'] . '"><button class="btn btn-sm btn-light text-danger" aria-label="' . e(t('Delete')) . '"><i class="bi bi-trash"></i></button></form></td>';
        }
        echo '</tr>';
    }
    echo '</tbody></table></div>' . pager_links($total, $lim, $page) . '</div></div>';
}
