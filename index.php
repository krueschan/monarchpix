<?php
/* ================================================================================================
 *  Simple image host - save into random directory of webhost, e.g. domain.com/images/ then
 *  domain.com/images/?show={guid}  -> serves the image (or "doesn't exist")
 *  domain.com/images/?admin=yes    -> password-protected admin area for uploading or deleting images
 * ================================================================================================ */

// ---------- Configuration ----------
$ADMIN_USER       = 'admin';
$ADMIN_PASS       = 'this-is-a-hard-to-guess-but-easy-to-remember-password';
$MAX_UPLOAD_BYTES = 10 * 1024 * 1024;   // 10 MB (importantly, the PHP server's own upload_max_filesize also applies)
// -----------------------------------

$DIR = __DIR__;
$EXT_BY_TYPE = [ IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG  => 'png', IMAGETYPE_GIF  => 'gif', IMAGETYPE_WEBP => 'webp'];
$MIME_BY_EXT = [ 'jpg'  => 'image/jpeg', 'png'  => 'image/png', 'gif'  => 'image/gif', 'webp' => 'image/webp'];

function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function valid_guid($g) { return is_string($g) && preg_match('/^[A-Za-z0-9]{16}$/', $g); }
function new_guid() {
    $chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
    do {
        $g = '';
        for ($i = 0; $i < 16; $i++) $g .= $chars[random_int(0, strlen($chars) - 1)];
    } while (find_image($g, true));
    return $g;
}

/** Active file:   {guid}.{ext}
 *  Inactive file: {guid}.{ext}.inactive  */
function find_image($guid, $includeInactive = false) {
    global $DIR, $MIME_BY_EXT;
    if (!valid_guid($guid)) return null;
    foreach ($MIME_BY_EXT as $ext => $mime) {
        $base = "$DIR/$guid.$ext";
        if (is_file($base)) {
            return ['guid' => $guid, 'ext' => $ext, 'mime' => $mime, 'base' => $base, 'path' => $base, 'active' => true];
        }
        if ($includeInactive && is_file("$base.inactive")) {
            return ['guid' => $guid, 'ext' => $ext, 'mime' => $mime, 'base' => $base, 'path' => "$base.inactive", 'active' => false];
        }
    }
    return null;
}

function list_images() {
    global $DIR;
    $out = [];
    foreach (scandir($DIR) as $f) {
        if (preg_match('/^([A-Za-z0-9]{16})\.(jpg|png|gif|webp)(\.inactive)?$/', $f, $m)) {
            $out[] = [
                'guid'   => $m[1],
                'active' => empty($m[3]),
                'mtime'  => filemtime("$DIR/$f"),
                'size'   => filesize("$DIR/$f"),
            ];
        }
    }
    usort($out, function ($a, $b) { return $b['mtime'] <=> $a['mtime']; });
    return $out;
}

function serve_image($img) {
    header('Content-Type: ' . $img['mime']);
    header('Content-Length: ' . filesize($img['path']));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    readfile($img['path']);
}

function self_url() { return strtok($_SERVER['REQUEST_URI'], '?'); }

function redirect_admin() {
    header('Location: ' . self_url() . '?admin=yes', true, 303);
    exit;
}

function flash($msg, $type = 'ok') { $_SESSION['flash'][] = [$type, $msg]; }

/* ---------- show images ---------- */

if (isset($_GET['show'])) {
    $img = find_image($_GET['show']);   // active images only
    if ($img && isset($_GET['raw'])) {  // return the raw bytes, used by the <img> below; since this php script serves both the html page and the img itself
        serve_image($img);
    } elseif ($img) {
        $src = h(self_url() . '?show=' . $img['guid'] . '&raw=1');
        echo '<!doctype html><html><head><meta charset="utf-8">'
           . '<meta name="viewport" content="width=device-width, initial-scale=1">'
           . '<title>' . h($img['guid']) . '</title>'
           . '<style>html,body{margin:0;height:100%;background:#111}'
           . 'body{display:flex;align-items:center;justify-content:center}'
           . 'img{display:block;max-width:100vw;max-height:100vh;width:auto;height:auto;object-fit:contain}</style>'
           . '</head><body><img src="' . $src . '" alt=""></body></html>';
    } else {
        http_response_code(404);
        echo '<!doctype html><meta charset="utf-8"><title>Not found</title>'
           . '<p style="font-family:sans-serif;margin:3em;text-align:center">Image doesn’t exist.</p>';
    }
    exit;
}

/* ---------- show nothing without 'show' or 'admin' URL params---------- */

if (($_GET['admin'] ?? '') !== 'yes') {
    exit;
}

/* ---------- admin page for upload, deletion, and de-activation ---------- */

$https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
session_name('imghost_admin');
session_set_cookie_params(['httponly' => true, 'samesite' => 'Strict', 'secure' => $https]);
session_start();
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
$authed = !empty($_SESSION['auth']);
$loginError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Upload larger than post_max_size arrives with an empty $_POST
    if (empty($_POST) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        if ($authed) { flash('Upload too large for the server’s limits.', 'err'); redirect_admin(); }
        exit;
    }

    $action = $_POST['action'] ?? '';

    if ($action === 'login') {
        $u = (string)($_POST['user'] ?? '');
        $p = (string)($_POST['pass'] ?? '');
        if (hash_equals($ADMIN_USER, $u) && hash_equals($ADMIN_PASS, $p)) {
            session_regenerate_id(true);
            $_SESSION['auth'] = true;
            redirect_admin();
        }
        sleep(1);   // slow down guessing
        $loginError = 'Wrong username or password.';
    } elseif ($authed) {
        if (!hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
            flash('Session expired, please try again.', 'err');
            redirect_admin();
        }

        switch ($action) {
            case 'logout':
                $_SESSION = [];
                session_destroy();
                redirect_admin();

            case 'upload':
                $f = $_FILES['image'] ?? null;
                if (!$f || $f['error'] !== UPLOAD_ERR_OK) {
                    $code = $f['error'] ?? UPLOAD_ERR_NO_FILE;
                    flash($code === UPLOAD_ERR_NO_FILE ? 'No file chosen.'
                        : (in_array($code, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE]) ? 'File too large.' : "Upload failed (error $code)."), 'err');
                    break;
                }
                if ($f['size'] > $MAX_UPLOAD_BYTES) { flash('File too large.', 'err'); break; }
                $info = @getimagesize($f['tmp_name']);
                if (!$info || !isset($EXT_BY_TYPE[$info[2]])) {
                    flash('Not a supported image (JPG, PNG, GIF, WebP).', 'err');
                    break;
                }
                $guid = new_guid();
                $dest = "$DIR/$guid." . $EXT_BY_TYPE[$info[2]];
                if (move_uploaded_file($f['tmp_name'], $dest)) {
                    @chmod($dest, 0644);
                    flash("Uploaded as $guid.");
                } else {
                    flash('Could not save the file. Is the folder writable?', 'err');
                }
                break;

            case 'deactivate':
            case 'activate':
            case 'delete':
                $img = find_image($_POST['guid'] ?? '', true);
                if (!$img) { flash('Image not found.', 'err'); break; }
                if ($action === 'delete') {
                    @unlink($img['path']) ? flash("Deleted {$img['guid']}.") : flash('Delete failed.', 'err');
                } elseif ($action === 'deactivate' && $img['active']) {
                    @rename($img['base'], $img['base'] . '.inactive') ? flash("Deactivated {$img['guid']}.") : flash('Deactivate failed.', 'err');
                } elseif ($action === 'activate' && !$img['active']) {
                    @rename($img['path'], $img['base']) ? flash("Reactivated {$img['guid']}.") : flash('Reactivate failed.', 'err');
                }
                break;
        }
        redirect_admin();
    }
}

// Admin-only preview (works for inactive images too)
if ($authed && isset($_GET['preview'])) {
    $img = find_image($_GET['preview'], true);
    if ($img) serve_image($img); else http_response_code(404);
    exit;
}

$self    = self_url();
$baseUrl = ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? '') . $self;
$flashes = $_SESSION['flash'] ?? [];
unset($_SESSION['flash']);
$csrf = $_SESSION['csrf'];
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Image admin</title>
<style>
  * { box-sizing: border-box; }
  body { font-family: system-ui, sans-serif; margin: 0; background: #f4f5f7; color: #222; }
  .wrap { max-width: 1000px; margin: 0 auto; padding: 24px 16px; }
  header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 16px; }
  h1 { font-size: 1.4rem; margin: 0; }
  .box { background: #fff; border-radius: 8px; padding: 16px; box-shadow: 0 1px 3px rgba(0,0,0,.08); margin-bottom: 16px; }
  .login { max-width: 340px; margin: 10vh auto; }
  label { display: block; font-size: .9rem; margin: 10px 0 4px; }
  input[type=text], input[type=password] { width: 100%; padding: 8px; border: 1px solid #ccc; border-radius: 4px; }
  button { padding: 7px 14px; border: 0; border-radius: 4px; background: #2d6cdf; color: #fff; cursor: pointer; font-size: .9rem; }
  button.grey { background: #6b7280; } button.red { background: #c62828; } button.green { background: #2e7d32; }
  .msg { padding: 10px 12px; border-radius: 4px; margin-bottom: 10px; }
  .ok { background: #e6f4ea; } .err { background: #fdecea; }
  .grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 16px; }
  .card { background: #fff; border-radius: 8px; overflow: hidden; box-shadow: 0 1px 3px rgba(0,0,0,.08); }
  .card.inactive img { opacity: .35; }
  .thumb { height: 160px; background: #eee; display: flex; align-items: center; justify-content: center; }
  .thumb img { max-width: 100%; max-height: 160px; }
  .meta { padding: 10px; font-size: .82rem; }
  .meta code { font-size: .9rem; }
  .meta input { width: 100%; font-size: .75rem; padding: 4px; margin: 6px 0; border: 1px solid #ddd; border-radius: 3px; }
  .actions { display: flex; gap: 6px; } .actions form { margin: 0; }
  .badge { display: inline-block; font-size: .7rem; padding: 1px 6px; border-radius: 10px; background: #e6f4ea; color: #2e7d32; }
  .badge.off { background: #eee; color: #777; }
</style>
</head>
<body>
<div class="wrap">

<?php if (!$authed): ?>
  <div class="box login">
    <h1>Admin login</h1>
    <?php if ($loginError): ?><div class="msg err" style="margin-top:12px"><?= h($loginError) ?></div><?php endif; ?>
    <form method="post" action="<?= h($self) ?>?admin=yes">
      <input type="hidden" name="action" value="login">
      <label>Username</label><input type="text" name="user" autocomplete="username" required autofocus>
      <label>Password</label><input type="password" name="pass" autocomplete="current-password" required>
      <p><button type="submit">Log in</button></p>
    </form>
  </div>

<?php else: $images = list_images(); ?>
  <header>
    <h1>Images (<?= count($images) ?>)</h1>
    <form method="post" action="<?= h($self) ?>?admin=yes">
      <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
      <input type="hidden" name="action" value="logout">
      <button class="grey">Log out</button>
    </form>
  </header>

  <?php foreach ($flashes as [$type, $msg]): ?>
    <div class="msg <?= h($type) ?>"><?= h($msg) ?></div>
  <?php endforeach; ?>

  <div class="box">
    <form method="post" action="<?= h($self) ?>?admin=yes" enctype="multipart/form-data">
      <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
      <input type="hidden" name="action" value="upload">
      <input type="file" name="image" accept="image/jpeg,image/png,image/gif,image/webp" required>
      <button type="submit">Upload</button>
    </form>
  </div>

  <?php if (!$images): ?>
    <p>No images yet.</p>
  <?php endif; ?>

  <div class="grid">
  <?php foreach ($images as $img): $g = $img['guid']; $url = "$baseUrl?show=$g"; ?>
    <div class="card <?= $img['active'] ? '' : 'inactive' ?>">
      <div class="thumb"><img src="<?= h($self) ?>?admin=yes&amp;preview=<?= h($g) ?>" alt="" loading="lazy"></div>
      <div class="meta">
        <code><?= h($g) ?></code>
        <span class="badge <?= $img['active'] ? '' : 'off' ?>"><?= $img['active'] ? 'active' : 'inactive' ?></span><br>
        <?= date('Y-m-d H:i', $img['mtime']) ?> · <?= number_format($img['size'] / 1024, 0) ?> KB
        <input type="text" value="<?= h($url) ?>" readonly onclick="this.select()">
        <div class="actions">
          <form method="post" action="<?= h($self) ?>?admin=yes">
            <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
            <input type="hidden" name="guid" value="<?= h($g) ?>">
            <?php if ($img['active']): ?>
              <input type="hidden" name="action" value="deactivate"><button class="grey">Deactivate</button>
            <?php else: ?>
              <input type="hidden" name="action" value="activate"><button class="green">Reactivate</button>
            <?php endif; ?>
          </form>
          <form method="post" action="<?= h($self) ?>?admin=yes"
                onsubmit="return confirm('Permanently delete image <?= h($g) ?>? This cannot be undone.');">
            <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
            <input type="hidden" name="guid" value="<?= h($g) ?>">
            <input type="hidden" name="action" value="delete">
            <button class="red">Delete</button>
          </form>
        </div>
      </div>
    </div>
  <?php endforeach; ?>
  </div>
<?php endif; ?>

</div>
</body>
</html>
