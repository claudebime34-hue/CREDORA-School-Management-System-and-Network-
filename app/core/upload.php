<?php
/**
 * Private file storage (SRS 11.1, 14.3): files live outside the web root's public path
 * (storage/uploads, denied by .htaccess) and are served through an access-checked route
 * using signed, expiring links.
 */

function handle_upload(string $field, string $folder, array $allowed = []): ?array
{
    if (empty($_FILES[$field]) || ($_FILES[$field]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return null;
    if (demo_active()) throw new RuntimeException(t('File uploads are disabled in the demo.'));
    $f = $_FILES[$field];
    if ($f['error'] !== UPLOAD_ERR_OK) throw new RuntimeException(t('Upload failed.'));
    if ($f['size'] > (int)config('uploads.max_bytes')) throw new RuntimeException(t('File is too large.'));
    $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
    $allowed = $allowed ?: config('uploads.allowed');
    if (!in_array($ext, $allowed, true)) throw new RuntimeException(t('File type not allowed.'));
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']) ?: 'application/octet-stream';
    // Content validation: extension must match detected type family
    $families = [
        'jpg' => 'image/', 'jpeg' => 'image/', 'png' => 'image/', 'gif' => 'image/', 'webp' => 'image/',
        'pdf' => 'application/pdf', 'mp4' => 'video/', 'webm' => 'video/', 'mp3' => 'audio/', 'm4a' => 'audio/',
    ];
    if (isset($families[$ext]) && !str_starts_with($mime, $families[$ext])) throw new RuntimeException(t('File content does not match its type.'));
    if (preg_match('/php|phtml|x-sh|x-executable/i', $mime)) throw new RuntimeException(t('File type not allowed.'));
    // Hook point for malware scanning (e.g. ClamAV): scan_file($f['tmp_name'])
    $folder = preg_replace('/[^a-z0-9_]/', '', $folder);
    $dir = EDV_ROOT . '/storage/uploads/' . $folder . '/' . date('Y/m');
    if (!is_dir($dir)) mkdir($dir, 0775, true);
    $name = rand_token(12) . '.' . $ext;
    if (!move_uploaded_file($f['tmp_name'], $dir . '/' . $name)) {
        if (!rename($f['tmp_name'], $dir . '/' . $name)) throw new RuntimeException(t('Could not store file.'));
    }
    return ['path' => $folder . '/' . date('Y/m') . '/' . $name, 'mime' => $mime, 'size' => (int)$f['size'], 'name' => $f['name']];
}

/** Signed, expiring URL for a stored file. */
function file_url(?string $path, int $ttl = 3600, bool $download = false): string
{
    if (!$path) return '';
    $exp = time() + $ttl;
    $exp -= $exp % 600; // stable within 10 min windows so browsers can cache
    $exp += 600;
    $sig = hash_hmac('sha256', $path . '|' . $exp, (string)config('app_key'));
    $params = ['f' => $path, 'e' => $exp, 's' => substr($sig, 0, 32)];
    if ($download) $params['download'] = 1;
    return url('file', $params);
}

function serve_file(): never
{
    $path = (string) get('f', '');
    $exp = (int) get('e', 0);
    $sig = (string) get('s', '');
    $good = substr(hash_hmac('sha256', $path . '|' . $exp, (string)config('app_key')), 0, 32);
    if (!hash_equals($good, $sig) || $exp < time() || str_contains($path, '..')) abort(403, t('Link expired.'));
    $full = realpath(EDV_ROOT . '/storage/uploads/' . $path);
    $base = realpath(EDV_ROOT . '/storage/uploads');
    if (!$full || !str_starts_with($full, $base) || !is_file($full)) abort(404);
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($full) ?: 'application/octet-stream';
    $inline = get('download') !== '1' && preg_match('#^(image|video|audio)/|application/pdf#', $mime);
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . filesize($full));
    header('Cache-Control: private, max-age=600');
    header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . basename($full) . '"');
    header("Content-Security-Policy: default-src 'none'; img-src 'self'; media-src 'self'; style-src 'unsafe-inline'");
    readfile($full);
    exit;
}
