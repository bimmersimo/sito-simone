<?php
/* Gestionale del sito — Simone Benetazzo
   Un solo file. Modifica data/site.js (letto dal sito) e carica i file in /uploads. */
declare(strict_types=1);

const SETUP_KEY = 'IMPOSTATA-SUL-SERVER';          // serve solo la prima volta per scegliere la password
$ROOT   = dirname(__DIR__);
$DATA   = $ROOT . '/data/site.js';
$UP_DIR = $ROOT . '/uploads';
$UP_URL = 'uploads/';
$AUTH   = __DIR__ . '/data/auth.php';
$TRIES  = __DIR__ . '/data/tries.json';
$MAX_UP = 600 * 1024 * 1024;               // limite di questo gestionale (il server può essere più basso)

$secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'httponly' => true, 'secure' => $secure, 'samesite' => 'Strict']);
session_name('sbadmin');
session_start();
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');

/* niente piu' schermata bianca: se PHP va in errore fatale o il file supera il limite del server, mostra un messaggio chiaro */
function ini_bytes(string $v): int { $v = trim($v); if ($v === '' || $v === '-1') return -1; $n = (int)$v; switch (strtolower(substr($v, -1))) { case 'g': $n *= 1024; case 'm': $n *= 1024; case 'k': $n *= 1024; } return $n; }
function err_page(string $msg): void {
    if (!headers_sent()) { http_response_code(200); header('Content-Type: text/html; charset=utf-8'); }
    echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><body style="font:16px/1.5 system-ui;background:#0b0b0c;color:#eee;padding:24px;max-width:640px;margin:auto"><h2>Qualcosa non è andato a buon fine</h2><p>' . h($msg) . '</p><p><a style="color:#9cc" href="./">← Torna al gestionale</a></p>';
}
register_shutdown_function(function () {
    $e = error_get_last();
    if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        @file_put_contents(__DIR__ . '/data/errori.log', date('c') . ' ' . $e['message'] . ' @' . basename($e['file']) . ':' . $e['line'] . "\n", FILE_APPEND);
        while (ob_get_level()) @ob_end_clean();
        err_page('Il server si è fermato durante l\'operazione (di solito: file troppo grande o poca memoria). Dettaglio: ' . $e['message'] . '. Se stavi caricando un video grande, caricalo via FTP nella cartella uploads e scegline il nome dall\'elenco.');
    }
});
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !$_POST && !$_FILES && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    err_page('Il file è più grande del limite del server (post_max_size ' . ini_get('post_max_size') . ', upload_max_filesize ' . ini_get('upload_max_filesize') . '). Caricalo via FTP nella cartella uploads e poi sceglilo dall\'elenco nel progetto, oppure usa un video più leggero.');
    exit;
}
function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function csrf(): string { if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16)); return $_SESSION['csrf']; }
function check_csrf(): void { if (!hash_equals($_SESSION['csrf'] ?? '', (string)($_POST['csrf'] ?? ''))) { http_response_code(400); exit('Sessione scaduta. Ricarica la pagina.'); } }
function flash(string $m, bool $err = false): void { $_SESSION['flash'] = [$m, $err]; }
function go(string $q = ''): void { header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?') . $q); exit; }

/* ---------- dati ---------- */
const MASTER = __DIR__ . '/data/site.full.json';      // elenco completo (anche i nascosti): privato, non raggiungibile dal web
function load_site(string $f): array {
    $d = ['texts' => [], 'services' => [], 'projects' => [], 'photos' => []];
    if (is_file(MASTER)) {
        $j = json_decode((string)file_get_contents(MASTER), true);
        if (is_array($j)) return array_merge($d, $j);
    }
    if (is_file($f)) {
        $raw = trim((string)file_get_contents($f));
        $raw = preg_replace('/^window\.SITE\s*=\s*/', '', $raw);
        $raw = rtrim($raw, "; \n\r\t");
        $j = json_decode($raw, true);
        if (is_array($j)) $d = array_merge($d, $j);
    }
    return $d;
}
function save_site(string $f, array $d): bool {
    $dir = dirname($f);
    if (is_file($f)) {                                     // copia di sicurezza, ne tengo 15
        @copy($f, $dir . '/backup-' . date('Ymd-His') . '.js.bak');
        $b = glob($dir . '/backup-*.js.bak') ?: []; sort($b);
        while (count($b) > 15) @unlink(array_shift($b));
    }
    $fl = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT;
    if (!is_dir(dirname(MASTER))) @mkdir(dirname(MASTER), 0755, true);
    $m = MASTER . '.tmp';
    if (file_put_contents($m, json_encode($d, $fl), LOCK_EX) === false || !rename($m, MASTER)) return false;
    $pub = $d;                                              // versione pubblica: senza i contenuti nascosti
    $pub['projects'] = array_values(array_filter((array)($d['projects'] ?? []), fn($x) => ($x['show'] ?? true) !== false));
    $pub['photos'] = array_values(array_filter((array)($d['photos'] ?? []), fn($x) => ($x['show'] ?? true) !== false));
    $pub['managed'] = true;
    $js = 'window.SITE=' . json_encode($pub, $fl) . ";\n";
    $tmp = $f . '.tmp';
    if (file_put_contents($tmp, $js, LOCK_EX) === false) return false;
    return rename($tmp, $f);
}
function parse_ext(string $u): array {   // link YouTube o Vimeo -> ['yt'=>id,'vimeo'=>id]
    $u = trim($u); $r = ['yt' => '', 'vimeo' => ''];
    if ($u === '') return $r;
    if (preg_match('#(?:youtu\.be/|youtube(?:-nocookie)?\.com/(?:watch\?(?:[^\s]*&)?v=|embed/|shorts/|live/|v/))([A-Za-z0-9_-]{11})#', $u, $m)) $r['yt'] = $m[1];
    elseif (preg_match('#vimeo\.com/(?:[^\s]*/)?(\d{6,})#', $u, $m)) $r['vimeo'] = $m[1];
    elseif (preg_match('#^[A-Za-z0-9_-]{11}$#', $u)) $r['yt'] = $u;
    elseif (preg_match('#^\d{6,}$#', $u)) $r['vimeo'] = $u;
    return $r;
}
const UPDATE_URL = 'https://raw.githubusercontent.com/bimmersimo/sito-simone/main/index.html';
const ADMIN_URL  = 'https://raw.githubusercontent.com/bimmersimo/sito-simone/main/admin/index.php';
function http_get(string $url): ?string {
    if (function_exists('curl_init')) {
        $c = curl_init($url); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 25, CURLOPT_MAXFILESIZE => 6000000, CURLOPT_USERAGENT => 'sito-simone-updater']);
        $r = curl_exec($c); $code = curl_getinfo($c, CURLINFO_HTTP_CODE); curl_close($c);
        return ($r !== false && $code === 200) ? (string)$r : null;
    }
    $r = @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 25, 'header' => "User-Agent: sito-simone-updater\r\n"]]));
    return $r === false ? null : $r;
}
function slug(string $s): string {
    $s = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s) ?: $s;
    $s = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '-', $s));
    return trim($s, '-') ?: 'file';
}

/* ---------- upload ---------- */
$EXT = [
    'video' => ['mp4' => ['video/mp4'], 'webm' => ['video/webm'], 'mov' => ['video/quicktime', 'video/mp4']],
    'image' => ['jpg' => ['image/jpeg'], 'jpeg' => ['image/jpeg'], 'png' => ['image/png'], 'webp' => ['image/webp']],
    'gif' => ['gif' => ['image/gif']],
];
function do_upload(string $field, string $kind, string $hint): array {   // [percorso|'' , errore|'']
    global $UP_DIR, $UP_URL, $EXT, $MAX_UP;
    if (empty($_FILES[$field]) || ($_FILES[$field]['error'] ?? 4) === UPLOAD_ERR_NO_FILE) return ['', ''];
    $f = $_FILES[$field];
    if ($f['error'] !== UPLOAD_ERR_OK) {
        $m = in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
            ? 'File troppo grande per il limite del server (' . ini_get('upload_max_filesize') . '). Caricalo via FTP nella cartella uploads e sceglilo dall\'elenco.'
            : 'Caricamento non riuscito (codice ' . $f['error'] . ').';
        return ['', $m];
    }
    if ($f['size'] > $MAX_UP) return ['', 'File troppo grande.'];
    $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
    if (!isset($EXT[$kind][$ext])) return ['', 'Formato ".' . $ext . '" non ammesso: usa ' . implode(', ', array_keys($EXT[$kind])) . '. (Per HEIC/AVIF: esporta la foto come JPG.)'];
    $mime = function_exists('finfo_open') ? (string)finfo_file(finfo_open(FILEINFO_MIME_TYPE), $f['tmp_name']) : $EXT[$kind][$ext][0];
    $ok = in_array($mime, $EXT[$kind][$ext], true)
        || ($kind === 'video' && (strpos($mime, 'video/') === 0 || in_array($mime, ['application/octet-stream', 'application/mp4'], true)))
        || ($kind !== 'video' && in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true));
    if (!$ok) return ['', 'Il contenuto del file non corrisponde al formato (estensione .' . $ext . ', tipo rilevato ' . ($mime ?: 'sconosciuto') . ').'];
    if ($kind !== 'video') { $map = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif']; if (isset($map[$mime]) && $kind === 'image' && $mime !== 'image/gif') $ext = $map[$mime]; }
    if (!is_dir($UP_DIR)) @mkdir($UP_DIR, 0755, true);
    $name = slug($hint) . '-' . substr(bin2hex(random_bytes(3)), 0, 6) . '.' . $ext;
    if (!move_uploaded_file($f['tmp_name'], $UP_DIR . '/' . $name)) return ['', 'Impossibile salvare il file sul server.'];
    if ($kind === 'image') { $r = shrink_img($UP_DIR . '/' . $name); if ($r !== '') $name = basename($r); }
    return [$UP_URL . $name, ''];
}

/* ---------- ottimizzazione immagini: max 1600px, JPEG q80 (le foto originali da 5-7 MB rendono il sito lentissimo da telefono) ---------- */
function shrink_img(string $path, int $max = 1600): string {
    try { return shrink_img_do($path, $max); } catch (\Throwable $e) { return ''; }   /* un errore qui non deve mai bloccare il caricamento */
}
function shrink_img_do(string $path, int $max = 1600): string {
    /* ritorna il percorso del file risultante ('' se non toccato / impossibile) */
    if (!function_exists('imagecreatefromjpeg')) return '';
    @ini_set('memory_limit', '768M');
    $info = @getimagesize($path); if (!$info) return '';
    [$w, $h, $t] = $info;
    $lim = ini_bytes((string)ini_get('memory_limit'));
    if ($lim > 0 && $w * $h * 5 > $lim - memory_get_usage(true)) return ''; /* troppo grande da elaborare qui: lascia l'originale */
    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    if ($t === IMAGETYPE_GIF) return '';
    $small = filesize($path) <= 350 * 1024 && max($w, $h) <= $max;
    if ($small && $t === IMAGETYPE_JPEG) return '';
    $im = $t === IMAGETYPE_JPEG ? @imagecreatefromjpeg($path) : ($t === IMAGETYPE_PNG ? @imagecreatefrompng($path) : ($t === IMAGETYPE_WEBP && function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : false));
    if (!$im) return '';
    if ($t === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
        $ex = @exif_read_data($path); $o = (int)($ex['Orientation'] ?? 1);
        $rot = [3 => 180, 6 => -90, 8 => 90][$o] ?? 0; if ($rot) { $r = imagerotate($im, $rot, 0); if ($r) { imagedestroy($im); $im = $r; } }
    }
    $w = imagesx($im); $h = imagesy($im); $k = min(1, $max / max($w, $h));
    $nw = max(1, (int)round($w * $k)); $nh = max(1, (int)round($h * $k));
    $out = imagecreatetruecolor($nw, $nh);
    imagefill($out, 0, 0, imagecolorallocate($out, 12, 12, 13));
    imagecopyresampled($out, $im, 0, 0, 0, 0, $nw, $nh, $w, $h);
    imagedestroy($im);
    imageinterlace($out, 1);
    $dst = preg_replace('/\.(png|webp|jpeg)$/i', '.jpg', $path);
    $tmp = $dst . '.tmp';
    $ok = imagejpeg($out, $tmp, 80); imagedestroy($out);
    if (!$ok || !is_file($tmp)) { @unlink($tmp); return ''; }
    if (is_file($path) && filesize($tmp) >= filesize($path) && $dst === $path) { @unlink($tmp); return ''; }
    rename($tmp, $dst);
    if ($dst !== $path) @unlink($path);
    return $dst;
}
function list_uploads(string $kind): array {
    global $UP_DIR, $EXT; $o = [];
    foreach (glob($UP_DIR . '/*') ?: [] as $p) { $e = strtolower(pathinfo($p, PATHINFO_EXTENSION)); if (is_file($p) && isset($EXT[$kind][$e])) $o[] = basename($p); }
    sort($o); return $o;
}
function own_upload(string $v): bool { return (bool)preg_match('#^uploads/[A-Za-z0-9._-]+$#', $v); }
function safe_url(string $u): string { $u = trim($u); return (preg_match('#^(https?://|uploads/)#i', $u) ? $u : ''); }

/* ---------- login ---------- */
$setup = !is_file($AUTH);
$ip = $_SERVER['REMOTE_ADDR'] ?? '0';
function tries_get(string $f, string $ip): int { $t = is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : []; $n = 0; foreach (($t[$ip] ?? []) as $ts) if ($ts > time() - 900) $n++; return $n; }
function tries_add(string $f, string $ip): void { $t = is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : []; $t[$ip][] = time(); foreach ($t as $k => $v) $t[$k] = array_values(array_filter($v, fn($x) => $x > time() - 900)); file_put_contents($f, json_encode($t), LOCK_EX); }

if (isset($_GET['logout'])) { $_SESSION = []; session_destroy(); header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?')); exit; }

if ($setup) {
    $err = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_csrf();
        if (!hash_equals(SETUP_KEY, trim((string)($_POST['key'] ?? '')))) $err = 'Chiave di configurazione errata.';
        elseif (strlen((string)$_POST['pw']) < 10) $err = 'La password deve avere almeno 10 caratteri.';
        elseif ($_POST['pw'] !== $_POST['pw2']) $err = 'Le password non coincidono.';
        else {
            file_put_contents($AUTH, "<?php exit; ?>\n" . json_encode(['hash' => password_hash((string)$_POST['pw'], PASSWORD_DEFAULT)]), LOCK_EX);
            flash('Password impostata. Ora puoi accedere.'); go();
        }
    }
    page_head('Primo accesso');
    echo '<form class="card" method="post"><h1>Primo accesso</h1><p>Scegli la password del gestionale. Serve la chiave di configurazione che ti ho dato.</p>';
    if ($err) echo '<p class="err">' . h($err) . '</p>';
    echo '<input type="hidden" name="csrf" value="' . csrf() . '"><label>Chiave di configurazione<input name="key" autocomplete="off" required></label>
    <label>Nuova password (min. 10 caratteri)<input type="password" name="pw" autocomplete="new-password" required></label>
    <label>Ripeti password<input type="password" name="pw2" autocomplete="new-password" required></label>
    <button class="primary">Imposta password</button></form>';
    page_foot(); exit;
}
$auth = json_decode(substr((string)file_get_contents($AUTH), strlen("<?php exit; ?>\n")), true) ?: [];

if (empty($_SESSION['in'])) {
    $err = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_csrf();
        if (tries_get($TRIES, $ip) >= 5) $err = 'Troppi tentativi. Riprova tra 15 minuti.';
        elseif (password_verify((string)($_POST['pw'] ?? ''), $auth['hash'] ?? '')) { session_regenerate_id(true); $_SESSION['in'] = 1; go(); }
        else { tries_add($TRIES, $ip); usleep(400000); $err = 'Password errata.'; }
    }
    page_head('Accesso');
    echo '<form class="card" method="post"><h1>Gestionale</h1>';
    if (!empty($_SESSION['flash'])) { echo '<p class="ok">' . h($_SESSION['flash'][0]) . '</p>'; unset($_SESSION['flash']); }
    if ($err) echo '<p class="err">' . h($err) . '</p>';
    echo '<input type="hidden" name="csrf" value="' . csrf() . '"><label>Password<input type="password" name="pw" autocomplete="current-password" autofocus required></label><button class="primary">Entra</button></form>';
    page_foot(); exit;
}

/* ---------- azioni (loggato) ---------- */

/* ripara i riferimenti a immagini convertite (es. thumb .png -> .jpg dopo "Ottimizza immagini"): vale per site.js e per l'elenco completo */
function repair_refs(): int {
    global $DATA, $UP_DIR; $tot = 0;
    foreach ([$DATA, MASTER] as $file) {
        if (!is_file($file)) continue;
        $raw = (string)file_get_contents($file); $map = [];
        if (preg_match_all('#uploads/([^"\\\\\s]+)\.(png|webp|jpeg)#i', $raw, $m, PREG_SET_ORDER)) {
            foreach ($m as $x) { $old = $x[1] . '.' . $x[2]; if (!is_file($UP_DIR . '/' . $old) && is_file($UP_DIR . '/' . $x[1] . '.jpg')) $map['uploads/' . $old] = 'uploads/' . $x[1] . '.jpg'; }
        }
        if ($map) { file_put_contents($file, strtr($raw, $map), LOCK_EX); $tot += count($map); }
    }
    return $tot;
}
$S = (function () { global $DATA; repair_refs(); return load_site($DATA); })();
$act = $_POST['action'] ?? '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();

    if ($act === 'save_project') {
        $id = (string)($_POST['id'] ?? '');
        $title = trim((string)($_POST['t'] ?? ''));
        if ($title === '') { flash('Scrivi il titolo.', true); go('?p=' . urlencode($id ?: 'new')); }
        $idx = null; foreach ($S['projects'] as $i => $p) if ($p['id'] === $id) $idx = $i;
        $old = $idx !== null ? $S['projects'][$idx] : ['file' => '', 'video' => '', 'thumb' => '', 'hue' => random_int(0, 359)];
        $slugBase = slug($title);
        $newId = $idx !== null ? $id : $slugBase; $n = 2;
        while ($idx === null && in_array($newId, array_column($S['projects'], 'id'), true)) $newId = $slugBase . '-' . $n++;

        $errs = [];
        $file = $old['file'] ?? '';  $video = $old['video'] ?? ''; $thumb = $old['thumb'] ?? '';
        foreach ([['file', 'video', 'file_pick', 'file_up'], ['video', 'video', 'video_pick', 'video_up'], ['thumb', 'image', 'thumb_pick', 'thumb_url']] as [$k, $kind, $pick, $up]) {
            $cur = $$k; $newUp = '';
            if (!empty($_POST['clear_' . $k])) $cur = '';
            if ($k !== 'thumb' || !empty($_FILES['thumb_up']['name'])) {
                [$path, $e] = do_upload($k === 'thumb' ? 'thumb_up' : $up, $kind, $newId . '-' . $k);
                if ($e) $errs[] = $e; elseif ($path) $newUp = $path;
            }
            if (!empty($_POST[$pick]) && own_upload('uploads/' . basename((string)$_POST[$pick])) && is_file($UP_DIR . '/' . basename((string)$_POST[$pick]))) $cur = 'uploads/' . basename((string)$_POST[$pick]);
            if ($k === 'thumb' && !empty($_POST['thumb_url'])) $cur = safe_url((string)$_POST['thumb_url']) ?: $cur;
            if ($newUp !== '') $cur = $newUp;          /* il file appena caricato vince sempre sul menu (che è preselezionato sul file attuale) */
            $$k = $cur;
        }
        $crew = [];
        foreach ((array)($_POST['crew_r'] ?? []) as $i => $r) { $r = trim((string)$r); $nm = trim((string)($_POST['crew_n'][$i] ?? '')); if ($r !== '' || $nm !== '') $crew[] = [$r, $nm ?: '—']; }
        $gifs = array_values(array_filter((array)($old['gifs'] ?? []), fn($g) => own_upload((string)$g)));
        foreach ((array)($_POST['clear_gif'] ?? []) as $cg) { $gifs = array_values(array_filter($gifs, fn($g) => $g !== (string)$cg)); if (own_upload((string)$cg) && is_file($ROOT . '/' . $cg)) @unlink($ROOT . '/' . $cg); }
        if (!empty($_FILES['gif_up']['name']) && is_array($_FILES['gif_up']['name'])) {
            foreach ($_FILES['gif_up']['name'] as $gi => $gn) {
                if ($gn === '') continue;
                $_FILES['_g'] = ['name' => $gn, 'type' => $_FILES['gif_up']['type'][$gi], 'tmp_name' => $_FILES['gif_up']['tmp_name'][$gi], 'error' => $_FILES['gif_up']['error'][$gi], 'size' => $_FILES['gif_up']['size'][$gi]];
                [$gp, $ge] = do_upload('_g', 'gif', $newId . '-gif');
                if ($ge) $errs[] = $gn . ': ' . $ge; elseif ($gp) $gifs[] = $gp;
            }
        }
        $stills = []; $oldSt = array_values(array_filter((array)($old['stills'] ?? []), 'own_upload'));
        foreach ((array)($_POST['still'] ?? []) as $sv) {
            $sv = (string)$sv;
            if (own_upload($sv) && in_array($sv, $oldSt, true)) { $stills[] = $sv; continue; }
            if (preg_match('#^data:image/jpeg;base64,([A-Za-z0-9+/=]+)$#', $sv, $m) && strlen($sv) < 6 * 1024 * 1024) {
                $raw = base64_decode($m[1], true);
                if ($raw !== false && substr($raw, 0, 2) === "\xFF\xD8") {
                    $dest = 'uploads/' . $newId . '-still-' . bin2hex(random_bytes(3)) . '.jpg';
                    if (file_put_contents($ROOT . '/' . $dest, $raw) !== false) $stills[] = $dest;
                }
            }
        }
        if (isset($_POST['still_form'])) { foreach ($oldSt as $os) if (!in_array($os, $stills, true) && is_file($ROOT . '/' . $os)) @unlink($ROOT . '/' . $os); }
        else $stills = $oldSt;
        $ext = parse_ext((string)($_POST['ext'] ?? ''));
        if (trim((string)($_POST['ext'] ?? '')) !== '' && !$ext['yt'] && !$ext['vimeo']) $errs[] = 'Il link YouTube/Vimeo non è valido.';
        $proj = ['id' => $newId, 't' => $title, 'd' => trim((string)($_POST['d'] ?? '')), 'file' => $file, 'video' => $video, 'thumb' => $thumb, 'yt' => $ext['yt'], 'vimeo' => $ext['vimeo'], 'gifs' => $gifs, 'stills' => $stills, 'show' => !empty($_POST['show']),
                 'c' => in_array((string)($_POST['c'] ?? ''), ['Commercial', 'Narrative', 'TVC'], true) ? (string)$_POST['c'] : '', 'y' => (preg_match('/^(19|20)\d\d$/', trim((string)($_POST['y'] ?? ''))) ? trim((string)$_POST['y']) : ''), 'hero' => !empty($_POST['hero']), 'hue' => (int)($old['hue'] ?? 200), 'crew' => $crew];
        if ($idx === null) array_unshift($S['projects'], $proj); else $S['projects'][$idx] = $proj;
        save_site($DATA, $S) ? flash('Progetto salvato.' . ($errs ? ' Attenzione: ' . implode(' ', $errs) : ''), (bool)$errs) : flash('Non riesco a scrivere data/site.js: controlla i permessi della cartella data.', true);
        $gt = (string)($_POST['goto'] ?? '');
        if ($gt !== '' && in_array($gt, array_column($S['projects'], 'id'), true)) go('?p=' . urlencode($gt));
        go('?p=' . urlencode($newId));
    }

    if ($act === 'delete_project') {
        $id = (string)($_POST['id'] ?? '');
        foreach ($S['projects'] as $i => $p) if ($p['id'] === $id) {
            foreach ((array)($p['gifs'] ?? []) as $dg) if (own_upload((string)$dg)) @unlink($ROOT . '/' . $dg);
            foreach (['file', 'video', 'thumb'] as $k) { $used = 0; foreach ($S['projects'] as $j => $q) if ($j !== $i && ($q[$k] ?? '') === ($p[$k] ?? '')) $used++; if (own_upload((string)($p[$k] ?? '')) && !$used) @unlink($ROOT . '/' . $p[$k]); }
            array_splice($S['projects'], $i, 1); break;
        }
        save_site($DATA, $S); flash('Progetto eliminato.'); go();
    }

    if ($act === 'move') {
        $id = (string)($_POST['id'] ?? ''); $dir = (int)($_POST['dir'] ?? 0);
        foreach ($S['projects'] as $i => $p) if ($p['id'] === $id) { $j = $i + $dir; if ($j >= 0 && $j < count($S['projects'])) { [$S['projects'][$i], $S['projects'][$j]] = [$S['projects'][$j], $S['projects'][$i]]; save_site($DATA, $S); } break; }
        go();
    }

    if ($act === 'save_texts') {
        $keys = ['about_title', 'about_p1', 'about_p2', 'clients_label', 'clients', 'light_title', 'light_p1', 'light_p2', 'email', 'phone', 'instagram', 'vimeo_profile'];
        foreach ($keys as $k) $S['texts'][$k] = trim((string)($_POST['x_' . $k] ?? ''));
        $S['texts']['instagram'] = safe_url($S['texts']['instagram']); $S['texts']['vimeo_profile'] = safe_url($S['texts']['vimeo_profile']);
        $sv = [];
        foreach ((array)($_POST['sv_t'] ?? []) as $i => $t) { $t = trim((string)$t); if ($t !== '') $sv[] = ['t' => $t, 'd' => trim((string)($_POST['sv_d'][$i] ?? ''))]; }
        $S['services'] = $sv;
        save_site($DATA, $S) ? flash('Testi salvati.') : flash('Non riesco a scrivere data/site.js.', true); go('?tab=texts');
    }

    if ($act === 'about_photos') {                          /* le 3 foto della sezione About */
        $errs = []; $n = 0;
        for ($k = 1; $k <= 3; $k++) {
            $key = 'about_img' . $k; $old = (string)($S['texts'][$key] ?? '');
            $new = null;
            if (!empty($_POST['about_reset_' . $k])) $new = '';
            [$path, $e] = do_upload('about_up_' . $k, 'image', 'about-' . $k);
            if ($e) $errs[] = 'Foto ' . $k . ': ' . $e; elseif ($path) $new = $path;
            /* mappa di profondità per l'effetto 3D (calcolata nel browser): PNG in base64 */
            $dk = 'about_depth' . $k; $oldD = (string)($S['texts'][$dk] ?? ''); $newD = null;
            $dv = (string)($_POST['about_depth_' . $k] ?? '');
            if ($dv !== '' && preg_match('#^data:image/png;base64,([A-Za-z0-9+/=]+)$#', $dv, $dm) && strlen($dv) < 4 * 1024 * 1024) {
                $raw = base64_decode($dm[1], true);
                if ($raw !== false && substr($raw, 0, 8) === "\x89PNG\r\n\x1a\n") { $dest = 'uploads/about-depth-' . $k . '-' . bin2hex(random_bytes(3)) . '.png'; if (file_put_contents($ROOT . '/' . $dest, $raw) !== false) $newD = $dest; }
            }
            if ($newD === null && ($new !== null || !empty($_POST['about_nodepth_' . $k]))) $newD = '';   /* foto cambiata senza profondità, o effetto tolto */
            if ($newD !== null) {
                if ($oldD !== '' && $oldD !== $newD && own_upload($oldD) && is_file($ROOT . '/' . $oldD)) @unlink($ROOT . '/' . $oldD);
                $S['texts'][$dk] = $newD; $n++;
            }
            if ($new === null) continue;
            if ($old !== '' && $old !== $new && own_upload($old) && !preg_match('#^uploads/about-[123]\.jpg$#', $old) && is_file($ROOT . '/' . $old)) @unlink($ROOT . '/' . $old);
            $S['texts'][$key] = $new; $n++;
        }
        if ($n) { save_site($DATA, $S) ? flash('Foto About aggiornate.' . ($errs ? ' ' . implode(' ', $errs) : ''), (bool)$errs) : flash('Non riesco a scrivere data/site.js.', true); }
        else flash($errs ? implode(' ', $errs) : 'Nessuna foto scelta.', (bool)$errs);
        go('?tab=texts');
    }

    if ($act === 'add_photos') {
        $n = 0; $errs = [];
        if (!empty($_FILES['ph']['name'][0])) foreach ($_FILES['ph']['name'] as $i => $nm) {
            $_FILES['one'] = ['name' => $nm, 'type' => $_FILES['ph']['type'][$i], 'tmp_name' => $_FILES['ph']['tmp_name'][$i], 'error' => $_FILES['ph']['error'][$i], 'size' => $_FILES['ph']['size'][$i]];
            [$path, $e] = do_upload('one', 'image', 'foto');
            if ($e) $errs[] = $nm . ': ' . $e; elseif ($path) { $ar = 1.5; if ($sz = @getimagesize($UP_DIR . '/' . basename($path))) $ar = round($sz[0] / max(1, $sz[1]), 3); $S['photos'][] = ['src' => $path, 'ar' => $ar]; $n++; }
        }
        foreach ((array)($_POST['ph_pick'] ?? []) as $pk) { $pk = basename((string)$pk); if (is_file($UP_DIR . '/' . $pk) && !in_array('uploads/' . $pk, array_column($S['photos'], 'src'), true)) { $ar = 1.5; if ($sz = @getimagesize($UP_DIR . '/' . $pk)) $ar = round($sz[0] / max(1, $sz[1]), 3); $S['photos'][] = ['src' => 'uploads/' . $pk, 'ar' => $ar]; $n++; } }
        if ($n) save_site($DATA, $S);
        flash($n . ' foto aggiunte.' . ($errs ? ' ' . implode(' ', $errs) : ''), (bool)$errs && !$n); go('?tab=photos');
    }
    if ($act === 'import_zip') {
        $zf = $_FILES['zip'] ?? null;
        if (!$zf || ($zf['error'] ?? 4) !== UPLOAD_ERR_OK) { flash('Caricamento dello zip non riuscito. Se è molto grande, caricalo in più zip più piccoli.', true); go(); }
        if (!class_exists('ZipArchive')) { flash('Questo server non può aprire gli zip.', true); go(); }
        $z = new ZipArchive();
        if ($z->open($zf['tmp_name']) !== true) { flash('Non riesco ad aprire lo zip.', true); go(); }
        $ids = array_map(fn($q) => (string)$q['id'], $S['projects']);
        usort($ids, fn($x, $y) => strlen($y) <=> strlen($x));
        $nv = $ng = 0; $skip = [];
        for ($i = 0; $i < $z->numFiles; $i++) {
            $nm = basename((string)$z->getNameIndex($i));
            if ($nm === '' || $nm[0] === '.' || substr($nm, -1) === '/') continue;
            $ex = strtolower(pathinfo($nm, PATHINFO_EXTENSION));
            if (!in_array($ex, ['mp4', 'gif'], true)) continue;
            $base = strtolower(pathinfo($nm, PATHINFO_FILENAME)); $pid = null;
            foreach ($ids as $cid) if ($base === $cid || strpos($base, $cid . '-') === 0 || strpos($base, $cid . '_') === 0) { $pid = $cid; break; }
            if ($pid === null) { $skip[] = $nm; continue; }
            $data = $z->getFromIndex($i);
            if ($data === false || strlen($data) > 60 * 1024 * 1024) { $skip[] = $nm; continue; }
            $ok = ($ex === 'gif') ? (substr($data, 0, 3) === 'GIF') : (substr($data, 4, 4) === 'ftyp');
            if (!$ok) { $skip[] = $nm . ' (formato non valido)'; continue; }
            $dest = 'uploads/' . $pid . ($ex === 'gif' ? '-gif-' : '-video-') . bin2hex(random_bytes(3)) . '.' . $ex;
            if (file_put_contents($ROOT . '/' . $dest, $data) === false) { $skip[] = $nm; continue; }
            foreach ($S['projects'] as $pi => $pp) if ((string)$pp['id'] === $pid) {
                if ($ex === 'gif') { $S['projects'][$pi]['gifs'] = array_values(array_merge((array)($pp['gifs'] ?? []), [$dest])); $ng++; }
                else {
                    $o = (string)($pp['video'] ?? ''); if ($o !== '' && own_upload($o) && is_file($ROOT . '/' . $o)) @unlink($ROOT . '/' . $o);
                    $S['projects'][$pi]['video'] = $dest; $nv++;
                }
            }
        }
        $z->close();
        save_site($DATA, $S);
        flash('Importati ' . $nv . ' spezzoni e ' . $ng . ' GIF.' . ($skip ? ' Non riconosciuti: ' . implode(', ', array_slice($skip, 0, 12)) : ''), (bool)$skip && !($nv + $ng));
        go('?tab=projects');
    }
    if ($act === 'vis') {
        $kind = ($_POST['kind'] ?? '') === 'photo' ? 'photos' : 'projects';
        foreach ($S[$kind] as $vi => $vx) {
            if (($kind === 'photos' && (string)$vi === (string)($_POST['i'] ?? '')) || ($kind === 'projects' && ($vx['id'] ?? '') === (string)($_POST['id'] ?? ''))) {
                $S[$kind][$vi]['show'] = !(($vx['show'] ?? true) !== false);
                save_site($DATA, $S) ? flash(($S[$kind][$vi]['show'] ? 'Pubblicato: ora è visibile sul sito.' : 'Nascosto: non è più visibile sul sito.')) : flash('Non riesco a salvare.', true);
                break;
            }
        }
        go($kind === 'photos' ? '?tab=photos' : '?tab=projects');
    }
    if ($act === 'photo_edit') {
        $i = (int)($_POST['i'] ?? -1);
        if (isset($S['photos'][$i])) {
            $S['photos'][$i]['title'] = trim((string)($_POST['title'] ?? ''));
            $cr = [];
            foreach (preg_split('/\R/', (string)($_POST['credits'] ?? '')) as $ln) { $ln = trim($ln); if ($ln === '') continue; $pp = explode(':', $ln, 2); $cr[] = count($pp) === 2 ? [trim($pp[0]), trim($pp[1])] : ['', $ln]; }
            $S['photos'][$i]['credits'] = $cr;
            save_site($DATA, $S) ? flash('Didascalia salvata.') : flash('Non riesco a scrivere data/site.js.', true);
        }
        go('?tab=photos');
    }
    if ($act === 'photo_move' || $act === 'photo_del') {
        $i = (int)($_POST['i'] ?? -1);
        if (isset($S['photos'][$i])) {
            if ($act === 'photo_del') { $src = $S['photos'][$i]['src']; array_splice($S['photos'], $i, 1); if (own_upload($src) && !in_array($src, array_column($S['photos'], 'src'), true)) @unlink($ROOT . '/' . $src); }
            else { $j = $i + (int)($_POST['dir'] ?? 0); if (isset($S['photos'][$j])) [$S['photos'][$i], $S['photos'][$j]] = [$S['photos'][$j], $S['photos'][$i]]; }
            save_site($DATA, $S);
        }
        go('?tab=photos');
    }

    if ($act === 'optimize') {
        @set_time_limit(150); $t0 = time(); $n = 0; $saved = 0; $left = 0; $map = [];
        foreach (glob($UP_DIR . '/*') ?: [] as $pth) {
            if (!is_file($pth) || !preg_match('/\.(jpe?g|png|webp)$/i', $pth)) continue;
            if (time() - $t0 > 100) { $left++; continue; }
            $b = filesize($pth); $r = shrink_img($pth);
            if ($r !== '') { $n++; $saved += $b - filesize($r); if ($r !== $pth) $map[$UP_URL . basename($pth)] = $UP_URL . basename($r); }
            elseif (preg_match('/\.(png|webp)$/i', $pth)) { /* non convertibile: lascia */ }
        }
        foreach ([$DATA, MASTER] as $__f) if ($map && is_file($__f)) { $raw = (string)file_get_contents($__f); file_put_contents($__f, strtr($raw, $map), LOCK_EX); }
        flash($n . ' immagini ottimizzate, risparmiati ' . round($saved / 1048576, 1) . ' MB.' . ($left ? ' Ne restano ' . $left . ': premi di nuovo "Ottimizza immagini".' : ''));
        go();
    }
    if ($act === 'update_site') {
        $DDIR = $ROOT . '/data';
        foreach (['favicon.ico', 'favicon.png', 'apple-touch-icon.png'] as $ic) {   /* icone della scheda */
            $d = http_get(dirname(UPDATE_URL) . '/icons/' . $ic . '?t=' . time());
            if ($d !== null && strlen($d) > 100 && strlen($d) < 200000) @file_put_contents($ROOT . '/' . $ic, $d, LOCK_EX);
        }
        $new = http_get(UPDATE_URL . '?t=' . time());
        $cur = $ROOT . '/index.html';
        if ($new === null || strlen($new) < 20000 || stripos($new, '<!doctype html') === false || stripos($new, '</html>') === false || strpos($new, 'window.SITE') === false && strpos($new, 'data/site.js') === false) {
            flash('Non riesco a scaricare l\'aggiornamento. Riprova tra un minuto.', true);
        } elseif (is_file($cur) && hash('sha256', (string)file_get_contents($cur)) === hash('sha256', $new)) {
            flash('Il sito è già aggiornato all\'ultima versione.');
        } else {
            if (is_file($cur)) { @copy($cur, $DDIR . '/index-backup-' . date('Ymd-His') . '.html'); $b = glob($DDIR . '/index-backup-*.html') ?: []; sort($b); while (count($b) > 3) @unlink(array_shift($b)); }
            $tmp = $cur . '.tmp';
            if (file_put_contents($tmp, $new, LOCK_EX) !== false && rename($tmp, $cur)) flash('Sito aggiornato all\'ultima versione. Ricarica la pagina del sito (Cmd+Maiusc+R) per vederla.');
            else flash('Non riesco a scrivere index.html: controlla i permessi della cartella principale.', true);
        }
        /* aggiorna anche il gestionale stesso da GitHub (tiene la chiave di configurazione di questo server) */
        $na = http_get(ADMIN_URL . '?t=' . time());
        $me = (string)file_get_contents(__FILE__);
        if ($na !== null && strncmp($na, '<?php', 5) === 0 && strlen($na) > 20000 && strpos($na, 'Gestionale del sito') !== false && strpos($na, "'update_site'") !== false && preg_match('/page_foot\(\);\s*$/', $na)) {
            if (preg_match("/^const SETUP_KEY = '[^']*';/m", $me, $km)) $na = preg_replace("/^const SETUP_KEY = '[^']*';/m", str_replace(['\\', '$'], ['\\\\', '\\$'], $km[0]), $na, 1);
            if (hash('sha256', $na) !== hash('sha256', $me)) {
                $bd = __DIR__ . '/data'; @copy(__FILE__, $bd . '/admin-backup-' . date('Ymd-His') . '.php.bak');
                $b = glob($bd . '/admin-backup-*.php.bak') ?: []; sort($b); while (count($b) > 3) @unlink(array_shift($b));
                $tmp = __FILE__ . '.tmp';
                if (file_put_contents($tmp, $na, LOCK_EX) !== false && rename($tmp, __FILE__)) {
                    if (function_exists('opcache_invalidate')) @opcache_invalidate(__FILE__, true);
                    $fl = $_SESSION['flash'] ?? ['', false]; $_SESSION['flash'] = [trim($fl[0] . ' Anche il gestionale è stato aggiornato.'), $fl[1]];
                }
            }
        }
        go();
    }
    if ($act === 'password') {
        if (!password_verify((string)($_POST['cur'] ?? ''), $auth['hash'] ?? '')) flash('Password attuale errata.', true);
        elseif (strlen((string)$_POST['pw']) < 10 || $_POST['pw'] !== $_POST['pw2']) flash('La nuova password deve avere almeno 10 caratteri e coincidere nei due campi.', true);
        else { file_put_contents($AUTH, "<?php exit; ?>\n" . json_encode(['hash' => password_hash((string)$_POST['pw'], PASSWORD_DEFAULT)]), LOCK_EX); flash('Password cambiata.'); }
        go('?tab=account');
    }
    go();
}

/* ---------- pagine ---------- */
function page_head(string $t): void {
    echo '<!doctype html><html lang="it"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>' . h($t) . ' — Gestionale</title><style>
:root{--bg:#0d0d0d;--card:#161616;--line:#2a2a2a;--fg:#ece7de;--mut:#9a958c;--acc:#5B7083;--err:#e0766a;--ok:#7fc69a}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--fg);font:15px/1.5 system-ui,-apple-system,Segoe UI,Roboto,sans-serif}
a{color:inherit}h1{font-size:22px;margin:0 0 14px}h2{font-size:16px;margin:26px 0 10px}
.wrap{max-width:980px;margin:0 auto;padding:22px 20px 80px}
.top{display:flex;gap:6px;align-items:center;flex-wrap:wrap;border-bottom:1px solid var(--line);padding-bottom:14px;margin-bottom:22px}
.top b{margin-right:auto;font-size:15px;letter-spacing:.02em}
.top a{padding:8px 13px;border-radius:99px;text-decoration:none;color:var(--mut)}.top a.on,.top a:hover{background:#242424;color:var(--fg)}
.card{max-width:420px;margin:12vh auto;background:var(--card);border:1px solid var(--line);border-radius:14px;padding:26px}
label{display:block;margin:0 0 14px;color:var(--mut);font-size:13px}
input,textarea,select{display:block;width:100%;margin-top:6px;padding:10px 12px;background:#0f0f0f;color:var(--fg);border:1px solid var(--line);border-radius:9px;font:inherit}
input[type=checkbox]{display:inline;width:auto;margin:0 8px 0 0}input[type=file]{padding:8px}
textarea{min-height:90px;resize:vertical}input:focus,textarea:focus,select:focus{outline:2px solid var(--acc);outline-offset:1px}
button,.btn{display:inline-block;padding:10px 16px;border-radius:99px;border:1px solid var(--line);background:#222;color:var(--fg);font:inherit;cursor:pointer;text-decoration:none}
button:hover,.btn:hover{background:#2c2c2c}.primary{background:var(--fg);color:#111;border-color:var(--fg)}.primary:hover{background:#fff}
.danger{color:var(--err);border-color:#4a2a26}
.err{color:var(--err)}.ok{color:var(--ok)}
.msg{padding:11px 14px;border-radius:10px;margin-bottom:18px;background:#1c2a21;border:1px solid #2c4a37}.msg.e{background:#2a1c1a;border-color:#4a2a26}
.row{display:flex;align-items:center;gap:12px;padding:10px 0;border-bottom:1px solid var(--line)}
.row .th{width:84px;height:48px;border-radius:6px;background:#222 center/cover;flex:none}
.row .nm{flex:1;min-width:0}.row .nm small{display:block;color:var(--mut)}
.row form{margin:0}.row button,.row .btn{padding:7px 11px;font-size:13px}
.grid2{display:grid;grid-template-columns:1fr 1fr;gap:0 16px}@media(max-width:700px){.grid2{grid-template-columns:1fr}.row{flex-wrap:wrap}}
.crew{display:grid;grid-template-columns:1fr 1.4fr auto;gap:8px;margin-bottom:8px}.crew input{margin:0}.cb{display:flex;gap:4px}.cb button{padding:8px 10px}
.hint{color:var(--mut);font-size:12.5px;margin:-8px 0 14px}
.cur{font-size:13px;color:var(--mut);margin:6px 0 0}
.ph{display:grid;grid-template-columns:repeat(auto-fill,minmax(210px,1fr));gap:12px}.ph>div{background:var(--card);border:1px solid var(--line);border-radius:10px;overflow:hidden}.ph img{display:block;width:100%;height:110px;object-fit:cover}.ph .b{display:flex;gap:6px;padding:8px}.ph button{padding:5px 9px;font-size:12px}
</style></head><body>';
}
function page_foot(): void { echo '</body></html>'; }

$tab = $_GET['tab'] ?? 'projects';
$edit = $_GET['p'] ?? null;
page_head('Gestionale');
echo '<div class="wrap"><div class="top"><b>Gestionale · Simone Benetazzo</b>
<a href="?tab=projects" class="' . ($tab === 'projects' && $edit === null ? 'on' : '') . '">Video</a>
<a href="?tab=texts" class="' . ($tab === 'texts' ? 'on' : '') . '">Testi</a>
<a href="?tab=photos" class="' . ($tab === 'photos' ? 'on' : '') . '">Foto Light Tech</a>
<a href="?tab=account" class="' . ($tab === 'account' ? 'on' : '') . '">Password</a>
<form method="post" style="margin:0"><input type="hidden" name="csrf" value="' . csrf() . '"><input type="hidden" name="action" value="optimize"><button style="padding:8px 13px" title="Riduce le foto pesanti: il sito si carica molto più veloce">Ottimizza immagini</button></form><form method="post" style="margin:0"><input type="hidden" name="csrf" value="' . csrf() . '"><input type="hidden" name="action" value="update_site"><button style="padding:8px 13px">Aggiorna il sito</button></form><a href="../" target="_blank" rel="noopener">Vedi il sito ↗</a><a href="?logout=1">Esci</a></div>';
if (!empty($_SESSION['flash'])) { [$m, $e] = $_SESSION['flash']; unset($_SESSION['flash']); echo '<div class="msg' . ($e ? ' e' : '') . '">' . h($m) . '</div>'; }
$tok = '<input type="hidden" name="csrf" value="' . csrf() . '">';

if ($edit !== null) {                                  /* ----- scheda progetto ----- */
    $p = ['id' => '', 't' => '', 'd' => '', 'file' => '', 'video' => '', 'thumb' => '', 'yt' => '', 'vimeo' => '', 'gifs' => [], 'show' => false, 'hero' => true, 'crew' => [['Director', ''], ['Director of Photography', ''], ['Production', ''], ['Editing', '']]];
    if ($edit !== 'new') { $f = null; foreach ($S['projects'] as $q) if ($q['id'] === $edit) $f = $q; if (!$f) { echo '<p>Progetto non trovato.</p></div>'; page_foot(); exit; } $p = $f; }
    $vids = list_uploads('video'); $imgs = list_uploads('image');
    $opt = fn(array $l, string $cur) => '<option value="">— scegli un file già caricato —</option>' . implode('', array_map(fn($x) => '<option value="' . h($x) . '"' . ('uploads/' . $x === $cur ? ' selected' : '') . '>' . h($x) . '</option>', $l));
    $pn = '';
    if ($edit !== 'new') {
        $ids = array_column($S['projects'], 'id'); $ix = array_search($edit, $ids, true);
        if ($ix !== false) {
            $pv = $ix > 0 ? $ids[$ix - 1] : null; $nx = $ix < count($ids) - 1 ? $ids[$ix + 1] : null;
            $bs = 'display:inline-flex;align-items:center;justify-content:center;width:44px;height:44px;border:1px solid var(--line,#333);border-radius:50%;text-decoration:none;color:inherit;font-size:20px';
            $pn = '<div style="display:flex;align-items:center;gap:12px;margin:0 0 14px">'
                . ($pv ? '<a class="vn" href="?p=' . urlencode($pv) . '" style="' . $bs . '" title="Video precedente">←</a>' : '<span style="' . $bs . ';opacity:.25">←</span>')
                . '<span style="opacity:.7;font-size:13px">' . ($ix + 1) . ' / ' . count($ids) . '</span>'
                . ($nx ? '<a class="vn" href="?p=' . urlencode($nx) . '" style="' . $bs . '" title="Video successivo">→</a>' : '<span style="' . $bs . ';opacity:.25">→</span>')
                . '</div>';
        }
    }
    echo $pn . '<h1>' . ($edit === 'new' ? 'Nuovo video' : 'Modifica video') . '</h1><form method="post" enctype="multipart/form-data" id="pf">' . $tok . '<input type="hidden" name="action" value="save_project"><input type="hidden" name="id" value="' . h($p['id']) . '">
    <label>Titolo (Cliente – Progetto)<input name="t" value="' . h($p['t']) . '" required placeholder="Roberto Coin – The Bow Affair"></label>
    <p class="hint">Il trattino separa il cliente (in grande) dal progetto (sotto).</p>
    <label>Tipologia<select name="c" required><option value="">— scegli —</option>' . implode('', array_map(fn($x) => '<option' . (($p['c'] ?? '') === $x ? ' selected' : '') . '>' . $x . '</option>', ['Commercial', 'Narrative', 'TVC'])) . '</select></label>
    <label>Anno<input type="text" name="y" inputmode="numeric" maxlength="4" pattern="(19|20)[0-9]{2}" placeholder="es. 2025" value="' . h($p['y'] ?? '') . '"></label>
    <label>Descrizione<textarea name="d">' . h($p['d']) . '</textarea></label>
    <h2>Video completo</h2>
    <div class="grid2"><label>Carica un file (mp4, webm)<input type="file" name="file_up" accept="video/mp4,video/webm,video/quicktime"></label>
    <label>…oppure uno già caricato via FTP<select name="file_pick">' . $opt($vids, $p['file']) . '</select></label></div>';
    if ($p['file']) echo '<p class="cur">Attuale: ' . h($p['file']) . ' · <label style="display:inline"><input type="checkbox" name="clear_file" value="1">togli</label></p>';
    $extCur = ($p['yt'] ?? '') ? 'https://youtu.be/' . $p['yt'] : (($p['vimeo'] ?? '') ? 'https://vimeo.com/' . $p['vimeo'] : '');
    $showCur = ($p['show'] ?? true) !== false;
    echo '<label class="chk" style="display:flex;gap:10px;align-items:center;margin:6px 0 4px;padding:12px 14px;border:1px solid var(--line,#333);border-radius:10px"><input type="checkbox" name="show" value="1"' . ($showCur ? ' checked' : '') . ' style="width:auto"> <span><b>Visibile sul sito</b><br><small>Se tolgo la spunta il video resta salvato qui ma non compare sul sito.</small></span></label>';
    echo '<h2>Link YouTube o Vimeo</h2><p class="hint">Se il video non è caricato qui, incolla il link YouTube o Vimeo: sul sito appare un player con la tua copertina. Se carichi anche un file, vince il file.</p>
    <label>Link<input name="ext" value="' . h($extCur) . '" placeholder="https://youtu.be/…  oppure  https://vimeo.com/…"></label>';
    echo '<h2>Spezzone breve (hero e anteprima al passaggio del mouse)</h2><p class="hint">È l\'unico filmato che entra nell\'hero: mp4 di 4-8 secondi, senza audio, pochi MB. Scegli un tratto <b>senza titoli, loghi o scritte a schermo</b>, soprattutto al centro dove sta il tuo nome. Senza spezzone il progetto non compare nell\'hero.</p>
    <div class="grid2"><label>Carica uno spezzone<input type="file" name="video_up" accept="video/mp4,video/webm"></label>
    <label>…oppure uno già caricato<select name="video_pick">' . $opt($vids, $p['video']) . '</select></label></div>';
    if ($p['video']) echo '<p class="cur">Attuale: ' . h($p['video']) . ' · <label style="display:inline"><input type="checkbox" name="clear_video" value="1">togli</label></p>';
    echo '<label style="margin-top:14px"><input type="checkbox" name="hero" value="1"' . ($p['hero'] ? ' checked' : '') . '> Usa lo spezzone di questo video nell\'hero</label>
    <h2>Copertina</h2><div class="grid2"><label>Carica un\'immagine (jpg, png, webp)<input type="file" name="thumb_up" accept="image/jpeg,image/png,image/webp"></label>
    <label>…oppure già caricata<select name="thumb_pick">' . $opt($imgs, $p['thumb']) . '</select></label></div>';
    if ($p['thumb']) echo '<p class="cur">Attuale: ' . h(strlen($p['thumb']) > 70 ? substr($p['thumb'], 0, 70) . '…' : $p['thumb']) . ' · <label style="display:inline"><input type="checkbox" name="clear_thumb" value="1">togli</label></p>';
    echo '<h2>GIF animate (sotto i fotogrammi)</h2><p class="hint">Facoltative: GIF molto corte, una scena sola e senza scritte a schermo. Appaiono nella pagina del progetto sotto i fotogrammi. Meglio sotto 1,5 MB l\'una.</p>
    <label>Carica una o più GIF<input type="file" name="gif_up[]" multiple accept="image/gif"></label>';
    foreach ((array)($p['gifs'] ?? []) as $g) echo '<p class="cur"><img src="../' . h($g) . '" alt="" style="height:54px;border-radius:6px;vertical-align:middle;margin-right:10px">' . h(basename($g)) . ' · <label style="display:inline"><input type="checkbox" name="clear_gif[]" value="' . h($g) . '">togli</label></p>';
    $stSrc = ($p['file'] ?? '') ?: (($p['video'] ?? '') ?: '');
    echo '<h2>Fotogrammi sotto il video</h2><p class="hint">Scorri il video e premi "Prendi fotogramma" sui momenti che vuoi mostrare. Puoi sceglierne anche uno solo, fino a un massimo di 12. Se non ne scegli nessuno, il sito ne prende 6 da solo.</p><input type="hidden" name="still_form" value="1">';
    if ($stSrc !== '') {
        echo '<div id="stp" style="margin:8px 0"><video id="stv" src="../' . h($stSrc) . '" controls playsinline preload="metadata" style="width:100%;max-height:420px;background:#000;border-radius:8px"></video>
        <p style="display:flex;gap:8px;flex-wrap:wrap;margin:8px 0"><button type="button" onclick="stStep(-1)">◀ 1 fotogramma</button><button type="button" onclick="stStep(1)">1 fotogramma ▶</button><button type="button" class="primary" onclick="stGrab()">📷 Prendi fotogramma</button><span id="stn" class="hint" style="align-self:center"></span></p></div>';
    } else echo '<p class="hint"><b>Per scegliere i fotogrammi serve il video caricato qui</b> (file completo o spezzone). Con YouTube/Vimeo non è possibile: carica il file, salva e poi torna qui.</p>';
    echo '<div id="stl" style="display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:10px;margin:8px 0 6px">';
    foreach ((array)($p['stills'] ?? []) as $sx) if (own_upload((string)$sx)) echo '<div class="stc" style="position:relative"><img src="../' . h($sx) . '" style="width:100%;border-radius:6px;display:block"><input type="hidden" name="still[]" value="' . h($sx) . '"><span class="cb" style="position:absolute;left:4px;bottom:4px"><button type="button" onclick="stMv(this,-1)">←</button><button type="button" onclick="stMv(this,1)">→</button><button type="button" class="danger" onclick="stRm(this)">✕</button></span></div>';
    echo '</div>
    <script>
    function stCount(){var n=document.querySelectorAll("#stl .stc").length,e=document.getElementById("stn");if(e)e.textContent=n+" scelti"+""}
    function stMv(b,k){var r=b.closest(".stc"),c=r.parentNode;if(k<0&&r.previousElementSibling)c.insertBefore(r,r.previousElementSibling);if(k>0&&r.nextElementSibling)c.insertBefore(r.nextElementSibling,r)}
    function stRm(b){b.closest(".stc").remove();stCount()}
    function stStep(k){var v=document.getElementById("stv");if(!v)return;v.pause();v.currentTime=Math.max(0,v.currentTime+k/25)}
    function stGrab(){var v=document.getElementById("stv");if(!v)return;if(document.querySelectorAll("#stl .stc").length>=12){alert("Massimo 12 fotogrammi.");return}
      if(!v.videoWidth){alert("Il video non si riesce a leggere in questo browser (prova Safari o Chrome).");return}
      var w=Math.min(1280,v.videoWidth),c=document.createElement("canvas");c.width=w;c.height=Math.round(w*v.videoHeight/v.videoWidth);
      try{c.getContext("2d").drawImage(v,0,0,c.width,c.height);var d=c.toDataURL("image/jpeg",.86)}catch(e){alert("Non riesco a catturare il fotogramma.");return}
      var x=document.createElement("div");x.className="stc";x.style.position="relative";
      x.innerHTML=\'<img style="width:100%;border-radius:6px;display:block"><input type="hidden" name="still[]"><span class="cb" style="position:absolute;left:4px;bottom:4px"><button type="button" onclick="stMv(this,-1)">←</button><button type="button" onclick="stMv(this,1)">→</button><button type="button" class="danger" onclick="stRm(this)">✕</button></span>\';
      x.querySelector("img").src=d;x.querySelector("input").value=d;document.getElementById("stl").appendChild(x);stCount()}
    stCount();
    </script>';
    echo '<h2>Crediti</h2><div id="crew">';
    foreach ($p['crew'] as [$r, $n]) echo '<div class="crew"><input name="crew_r[]" value="' . h($r) . '" placeholder="Ruolo" list="dl_r" autocomplete="off"><input name="crew_n[]" value="' . h($n === '—' ? '' : $n) . '" placeholder="Nome" list="dl_n" autocomplete="off"><span class="cb"><button type="button" onclick="mv(this,-1)" title="Su">↑</button><button type="button" onclick="mv(this,1)" title="Giù">↓</button><button type="button" class="danger" onclick="this.parentNode.parentNode.remove()">✕</button></span></div>';
    $dr = $dn = [];
    foreach ($S['projects'] as $pp) foreach ((array)($pp['crew'] ?? []) as [$r2, $n2]) { if ($r2 !== '') $dr[$r2] = ($dr[$r2] ?? 0) + 1; if ($n2 !== '' && $n2 !== '—') $dn[$n2] = ($dn[$n2] ?? 0) + 1; }
    arsort($dr); arsort($dn);
    echo '</div><datalist id="dl_r">'; foreach (array_keys($dr) as $x) echo '<option value="' . h($x) . '">'; echo '</datalist><datalist id="dl_n">'; foreach (array_keys($dn) as $x) echo '<option value="' . h($x) . '">'; echo '</datalist>';
    echo '<button type="button" onclick="addCrew()">+ Aggiungi riga</button>
    <p style="margin-top:26px"><button class="primary">Salva</button> <a class="btn" href="?">Annulla</a></p></form>';
    if ($edit !== 'new') echo '<form method="post" onsubmit="return confirm(\'Eliminare questo video dal sito? I file caricati vengono cancellati.\')" style="margin-top:30px">' . $tok . '<input type="hidden" name="action" value="delete_project"><input type="hidden" name="id" value="' . h($p['id']) . '"><button class="danger">Elimina video</button></form>';
    echo '<div id="dlg" hidden style="position:fixed;inset:0;z-index:99;background:rgba(0,0,0,.7);display:none;align-items:center;justify-content:center;padding:20px"><div style="background:#151517;border:1px solid #333;border-radius:14px;padding:22px;max-width:420px;width:100%"><p style="margin:0 0 16px;font-size:17px"><b>Hai modifiche non salvate.</b><br>Vuoi salvarle prima di cambiare video?</p><div style="display:flex;flex-direction:column;gap:8px"><button type="button" class="primary" id="dS">Salva e passa</button><button type="button" id="dN">Passa senza salvare</button><button type="button" id="dC">Annulla</button></div></div></div>
<script>(function(){var f=document.getElementById("pf");if(!f)return;var dirty=false,go="",dlg=document.getElementById("dlg");
f.addEventListener("input",function(){dirty=true});f.addEventListener("change",function(){dirty=true});f.addEventListener("submit",function(){dirty=false});
document.querySelectorAll("a.vn").forEach(function(a){a.addEventListener("click",function(e){if(!dirty)return;e.preventDefault();go=a.getAttribute("href");dlg.style.display="flex"})});
document.getElementById("dC").onclick=function(){dlg.style.display="none"};
document.getElementById("dN").onclick=function(){dirty=false;location.href=go};
document.getElementById("dS").onclick=function(){var id=new URLSearchParams(go.split("?")[1]).get("p");var i=document.createElement("input");i.type="hidden";i.name="goto";i.value=id;f.appendChild(i);dlg.style.display="none";f.requestSubmit?f.requestSubmit():f.submit()};
addEventListener("keydown",function(e){if(e.key==="Escape")dlg.style.display="none"});})();</script>
';
    echo '<script>function addCrew(){var d=document.createElement("div");d.className="crew";d.innerHTML=\'<input name="crew_r[]" placeholder="Ruolo" list="dl_r" autocomplete="off"><input name="crew_n[]" placeholder="Nome" list="dl_n" autocomplete="off"><span class="cb"><button type="button" onclick="mv(this,-1)" title="Su">↑</button><button type="button" onclick="mv(this,1)" title="Giù">↓</button><button type="button" class="danger" onclick="this.parentNode.parentNode.remove()">✕</button></span>\';document.getElementById("crew").appendChild(d)}function mv(b,k){var r=b.parentNode.parentNode,c=r.parentNode;if(k<0&&r.previousElementSibling)c.insertBefore(r,r.previousElementSibling);if(k>0&&r.nextElementSibling)c.insertBefore(r.nextElementSibling,r)}</script>';

} elseif ($tab === 'texts') {                          /* ----- testi ----- */
    $T = $S['texts'];
    $f = fn(string $k, string $l, bool $area = false) => '<label>' . h($l) . ($area ? '<textarea name="x_' . $k . '">' . h($T[$k] ?? '') . '</textarea>' : '<input name="x_' . $k . '" value="' . h($T[$k] ?? '') . '">') . '</label>';
    echo '<h1>Testi del sito</h1>';
    echo '<h2>Foto About</h2><p class="hint">Le tre foto della sezione About: la 1 è quella grande a sinistra, la 2 e la 3 sono le due a destra. Scegli una nuova foto e premi "Salva foto". Le foto pesanti vengono ridotte da sole.</p><form method="post" enctype="multipart/form-data">' . $tok . '<input type="hidden" name="action" value="about_photos"><div class="ph">';
    for ($k = 1; $k <= 3; $k++) {
        $cur = (string)($T['about_img' . $k] ?? ''); $src = $cur !== '' ? $cur : 'uploads/about-' . $k . '.jpg';
        echo '<div><img src="' . (preg_match('#^uploads/#', $src) ? '../' : '') . h($src) . '" alt="" style="height:160px"><div style="padding:8px"><b style="font-size:13px">Foto ' . $k . ($k === 1 ? ' (grande)' : '') . '</b><label style="margin:6px 0 4px">Sostituisci<input type="file" name="about_up_' . $k . '" accept="image/jpeg,image/png,image/webp"></label>' . ($cur !== '' ? '<label style="display:flex;align-items:center;margin:0;font-size:12.5px"><input type="checkbox" name="about_reset_' . $k . '" value="1">rimetti la foto originale</label>' : '') . '<input type="hidden" name="about_depth_' . $k . '" id="ad' . $k . '"><div style="margin-top:8px;font-size:12.5px;color:var(--mut)">Effetto 3D: <b id="as' . $k . '">' . (!empty($T['about_depth' . $k]) ? 'attivo' : 'non attivo') . '</b></div><p style="display:flex;gap:6px;flex-wrap:wrap;margin:6px 0 0"><button type="button" style="padding:5px 9px;font-size:12px" onclick="d3cur(' . $k . ',\'' . h((preg_match('#^uploads/#', $src) ? '../' : '') . $src) . '\')">Crea effetto 3D</button></p>' . (!empty($T['about_depth' . $k]) ? '<label style="display:flex;align-items:center;margin:6px 0 0;font-size:12.5px"><input type="checkbox" name="about_nodepth_' . $k . '" value="1">togli effetto 3D</label>' : '') . '</div></div>';
    }
    echo '</div><p class="hint" style="margin-top:10px">Effetto 3D: quando scegli una nuova foto il gestionale calcola da solo la profondità (la prima volta scarica un modello di circa 30 MB, poi è veloce). Per una foto già caricata premi "Crea effetto 3D". Poi premi "Salva foto".</p><p style="margin-top:12px"><button class="primary" id="abSave">Salva foto</button></p></form>
    <script>
    var D3P=null,D3M=null,d3busy=0;
    function d3state(k,t){var e=document.getElementById("as"+k);if(e)e.textContent=t}
    function d3btn(){var b=document.getElementById("abSave");if(b){b.disabled=d3busy>0;b.textContent=d3busy>0?"Calcolo effetto 3D…":"Salva foto"}}
    function d3load(u){return new Promise(function(ok,ko){var i=new Image();i.onload=function(){ok(i)};i.onerror=ko;i.src=u})}
    async function d3make(k,url){d3busy++;d3btn();d3state(k,"calcolo in corso…");
      try{
        if(!D3P){d3state(k,"scarico il modello (solo la prima volta)…");D3M=await import("https://cdn.jsdelivr.net/npm/@huggingface/transformers@3.8.1/dist/transformers.min.js");D3P=await D3M.pipeline("depth-estimation","onnx-community/depth-anything-v2-small");d3state(k,"calcolo in corso…")}
        var im=await d3load(url),s=Math.min(1,1024/Math.max(im.naturalWidth,im.naturalHeight)),c=document.createElement("canvas");
        c.width=Math.round(im.naturalWidth*s);c.height=Math.round(im.naturalHeight*s);c.getContext("2d").drawImage(im,0,0,c.width,c.height);
        var out=await D3P(D3M.RawImage.fromCanvas(c));out=Array.isArray(out)?out[0]:out;var dc=out.depth.toCanvas();
        var o=document.createElement("canvas"),q=Math.min(1,640/Math.max(dc.width,dc.height));o.width=Math.round(dc.width*q);o.height=Math.round(dc.height*q);
        var x=o.getContext("2d");x.filter="blur(1.5px)";x.drawImage(dc,0,0,o.width,o.height);
        document.getElementById("ad"+k).value=o.toDataURL("image/png");d3state(k,"pronto: premi Salva foto");
      }catch(e){console.error(e);d3state(k,"non riuscito ("+(e&&e.message?e.message:e)+")")}
      d3busy--;d3btn()}
    function d3cur(k,u){d3make(k,u)}
    [1,2,3].forEach(function(k){var f=document.querySelector("input[name=about_up_"+k+"]");if(f)f.addEventListener("change",function(){if(f.files&&f.files[0]){document.getElementById("ad"+k).value="";d3make(k,URL.createObjectURL(f.files[0]))}})});
    </script>';
    echo '<form method="post">' . $tok . '<input type="hidden" name="action" value="save_texts">
    <h2>About</h2>' . $f('about_title', 'Titolo') . $f('about_p1', 'Paragrafo 1', true) . $f('about_p2', 'Paragrafo 2', true) . $f('clients_label', 'Frase sopra i clienti') . $f('clients', 'Elenco clienti', true) . '
    <h2>Light Tech</h2>' . $f('light_title', 'Titolo') . $f('light_p1', 'Paragrafo 1', true) . $f('light_p2', 'Paragrafo 2', true) . '<div id="sv">';
    foreach (array_pad($S['services'], 3, ['t' => '', 'd' => '']) as $sv) echo '<div class="crew"><input name="sv_t[]" value="' . h($sv['t']) . '" placeholder="Servizio"><input name="sv_d[]" value="' . h($sv['d']) . '" placeholder="Descrizione breve"><span></span></div>';
    echo '</div><p class="hint">Lascia vuoto il servizio per toglierlo.</p>
    <h2>Contatti</h2>' . $f('email', 'Email') . $f('phone', 'Telefono') . $f('instagram', 'Link Instagram') . '
    <p><button class="primary">Salva testi</button></p></form>';

} elseif ($tab === 'photos') {                         /* ----- foto striscia ----- */
    $imgs = list_uploads('image'); $used = array_column($S['photos'], 'src');
    echo '<h1>Foto Light Tech</h1><p class="hint">Scorrono in orizzontale sotto la sezione Light Tech. Se non ne aggiungi, il sito mostra i riquadri neri.</p><div class="ph">';
    foreach ($S['photos'] as $i => $ph) { $crTxt = implode("\n", array_map(fn($c) => ($c[0] !== '' ? $c[0] . ': ' : '') . $c[1], $ph['credits'] ?? [])); echo '<div><img src="../' . h($ph['src']) . '" alt=""><div class="b">
      <form method="post">' . $tok . '<input type="hidden" name="action" value="photo_move"><input type="hidden" name="i" value="' . $i . '"><button name="dir" value="-1" title="Sposta indietro">←</button> <button name="dir" value="1" title="Sposta avanti">→</button></form>
      <form method="post">' . $tok . '<input type="hidden" name="action" value="vis"><input type="hidden" name="kind" value="photo"><input type="hidden" name="i" value="' . $i . '"><button title="Mostra o nascondi sul sito">' . ((($ph['show'] ?? true) === false) ? 'NASCOSTA · Pubblica' : 'Nascondi') . '</button></form>
      <form method="post" onsubmit="return confirm(\'Eliminare la foto?\')">' . $tok . '<input type="hidden" name="action" value="photo_del"><input type="hidden" name="i" value="' . $i . '"><button class="danger">✕</button></form></div>
      <details style="padding:0 8px 8px"><summary style="cursor:pointer;color:var(--mut);font-size:12.5px">Didascalia</summary><form method="post" style="margin-top:8px">' . $tok . '<input type="hidden" name="action" value="photo_edit"><input type="hidden" name="i" value="' . $i . '">
      <input name="title" value="' . h($ph['title'] ?? '') . '" placeholder="Cliente · Anno"><textarea name="credits" style="min-height:120px;font-size:12px" placeholder="Photographer: Nome">' . h($crTxt) . '</textarea><button style="margin-top:6px">Salva</button></form></details></div>'; }
    echo '</div><h2>Aggiungi foto</h2><form method="post" enctype="multipart/form-data">' . $tok . '<input type="hidden" name="action" value="add_photos">
    <label>Scegli una o più foto (jpg, png, webp)<input type="file" name="ph[]" multiple accept="image/jpeg,image/png,image/webp"></label>';
    $free = array_diff($imgs, array_map('basename', $used));
    if ($free) { echo '<label>…oppure già caricate via FTP<select name="ph_pick[]" multiple size="' . min(6, count($free)) . '">'; foreach ($free as $x) echo '<option>' . h($x) . '</option>'; echo '</select></label>'; }
    echo '<button class="primary">Aggiungi</button></form>';

} elseif ($tab === 'account') {                        /* ----- password ----- */
    echo '<h1>Cambia password</h1><form method="post" style="max-width:420px">' . $tok . '<input type="hidden" name="action" value="password">
    <label>Password attuale<input type="password" name="cur" autocomplete="current-password" required></label>
    <label>Nuova password (min. 10 caratteri)<input type="password" name="pw" autocomplete="new-password" required></label>
    <label>Ripeti<input type="password" name="pw2" autocomplete="new-password" required></label><button class="primary">Cambia</button></form>';

} else {                                               /* ----- elenco video ----- */
    echo '<div style="display:flex;align-items:center;gap:12px"><h1 style="margin:0;flex:1">Video (' . count($S['projects']) . ')</h1><a class="btn primary" href="?p=new">+ Nuovo video</a></div><p class="hint" style="margin-top:8px">L\'ordine qui è l\'ordine nel sito: il primo è il più grande nel mosaico.</p>';
    echo '<details style="margin:14px 0 18px;padding:12px 14px;border:1px solid var(--line,#333);border-radius:10px"><summary style="cursor:pointer"><b>Importa spezzoni e GIF da uno zip</b></summary><p class="hint">Carica uno zip con i file che si chiamano come l\'ID del progetto: <code>id-progetto.mp4</code> è lo spezzone per hero e anteprima, <code>id-progetto-gif-1.gif</code>, <code>id-progetto-gif-2.gif</code> sono le GIF. Ognuno finisce da solo nel progetto giusto.</p><form method="post" enctype="multipart/form-data">' . $tok . '<input type="hidden" name="action" value="import_zip"><input type="file" name="zip" accept=".zip" required> <button class="primary">Importa</button></form></details>';
    foreach ($S['projects'] as $i => $p) {
        $th = $p['thumb'] ?? ''; $thsrc = preg_match('#^uploads/#', $th) ? '../' . $th : $th;
        $st = ($p['file'] ?? '') ? 'video sul sito' : ((($p['yt'] ?? '') || ($p['vimeo'] ?? '')) ? (($p['yt'] ?? '') ? 'link YouTube' : 'link Vimeo') : 'senza video');
        echo '<div class="row"><div class="th" style="' . ($thsrc ? 'background-image:url(' . h($thsrc) . ')' : '') . '"></div><div class="nm"><b>' . h($p['t']) . '</b><small>' . $st . (($p['video'] ?? '') ? ' · spezzone' : '') . (empty($p['hero']) ? ' · fuori dall\'hero' : '') . ((($p['show'] ?? true) === false) ? ' · <b style="color:#e0a458">NASCOSTO</b>' : '') . '</small></div>
        <form method="post">' . $tok . '<input type="hidden" name="action" value="vis"><input type="hidden" name="kind" value="project"><input type="hidden" name="id" value="' . h($p['id']) . '"><button>' . ((($p['show'] ?? true) === false) ? 'Pubblica' : 'Nascondi') . '</button></form>
        <form method="post">' . $tok . '<input type="hidden" name="action" value="move"><input type="hidden" name="id" value="' . h($p['id']) . '"><button name="dir" value="-1"' . ($i === 0 ? ' disabled' : '') . ' title="Su">↑</button> <button name="dir" value="1"' . ($i === count($S['projects']) - 1 ? ' disabled' : '') . ' title="Giù">↓</button></form>
        <a class="btn" href="?p=' . urlencode($p['id']) . '">Modifica</a></div>';
    }
}
echo '</div>';
page_foot();
