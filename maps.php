<?php
// Map management for the community maps (maps/maps.json, maps/<dir>/*.gz, maps/index.json):
// edit a map's name, authors and lobby settings, delete maps, and add new ones from uploaded files.
//
// Who can use it:
// - Forum members (the phpBB forum next to this site, ../forum): logged in on the forum, they are
//   logged in here. They add maps (and own the ones they add), and edit or replace their own. To
//   replace someone else's map they ask, and an admin or that map's owner grants it.
// - Admins: everything, the recycle bin included. An admin is a forum founder, or a forum member
//   listed in admin-config.php. (There is no separate admin password: without the forum, nobody can
//   log in, and the list is only there to look at.)
// - Anyone else: the list, to look at and test the maps.
//
// admin-config.php, next to this file (all of it optional when the forum is found):
//   <?php return [
//     'forum' => [
//       'path' => __DIR__ . '/../forum',      // the forum's folder on disk (its config.php is read)
//       'url' => '/forum/',                   // its address, for the login link
//       'admins' => ['SomeUser'],             // forum members who are admins here (names or ids)
//     ],                                      // 'forum' => false: no forum logins
//   ];
// PHP 7.3 or newer; ZipArchive for .zip uploads (a map's folder can be uploaded without it); PDO
// MySQL for the forum logins.
//
// It works on this server's copy of the maps. Download maps.json afterwards (a button below) and keep
// it with the site's source, or the next full upload of the site puts the old list back.

declare(strict_types=1);

header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; script-src 'self' 'unsafe-inline'; img-src 'self' data:; frame-ancestors 'none'");

$secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
session_name('gta2webadmin');
session_set_cookie_params(['lifetime' => 0, 'path' => dirname($_SERVER['SCRIPT_NAME']) ?: '/', 'secure' => $secure,
    'httponly' => true, 'samesite' => 'Strict']);
session_start();

const MAPS = __DIR__ . '/maps';
const STOCK_STY = ['bil.sty', 'ste.sty', 'wil.sty'];
const SOUND_BANKS = ['bil', 'ste', 'wil'];
const MAX_UPLOAD = 300 * 1024 * 1024;  // bytes per upload session
const MAX_FILES = 400;
const ALLOWED = ['mmp', 'gmp', 'sty', 'scr', 'gxt', 'gci', 'raw', 'sdt', 'wav', 'zip', 'txt', 'mis'];

$config = is_file(__DIR__ . '/admin-config.php') ? (include __DIR__ . '/admin-config.php') : null;

// ---------------------------------------------------------------- helpers

function json_out($data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function fail(string $text, int $code = 400): void {
    json_out(['error' => $text], $code);
}

function h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function clean_text($s, int $max): string {
    $s = preg_replace('/[\x00-\x1F\x7F]/u', '', (string)$s);
    $s = trim(preg_replace('/\s+/u', ' ', $s ?? ''));
    return function_exists('mb_substr') ? mb_substr($s, 0, $max) : substr($s, 0, $max);
}

/** A file name as the maps use it: lower case, spaces as underscores. */
function norm_name(string $name): string {
    return preg_replace('/\s+/', '_', strtolower(basename(str_replace('\\', '/', $name))));
}

function slug(string $s): string {
    $s = preg_replace('/[^a-z0-9]+/', '', strtolower($s));
    return substr($s !== '' ? $s : 'map', 0, 24);
}

/** Login attempts per address, kept for 15 minutes in the temp folder. */
function too_many_attempts(bool $failed = false, string $account = ''): bool {
    $file = sys_get_temp_dir() . '/gta2web-admin-logins.json';
    $fh = fopen($file, 'c+');
    if (!$fh) return false;
    flock($fh, LOCK_EX);
    $data = json_decode((string)stream_get_contents($fh), true) ?: [];
    $now = time();
    $data = array_filter($data, function ($e) use ($now) { return $now - $e['at'] < 900; });
    $ip = $_SERVER['REMOTE_ADDR'] ?? '?';
    // (and per forum account, whatever the address: 10 wrong passwords and that account waits too)
    $acct = $account !== '' ? 'u:' . md5(strtolower($account)) : '';
    if ($failed) {
        $data[$ip] = ['n' => ($data[$ip]['n'] ?? 0) + 1, 'at' => $now];
        if ($acct !== '') $data[$acct] = ['n' => ($data[$acct]['n'] ?? 0) + 1, 'at' => $now];
    }
    $blocked = ($data[$ip]['n'] ?? 0) >= 10 || ($acct !== '' && ($data[$acct]['n'] ?? 0) >= 10);
    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, json_encode($data));
    flock($fh, LOCK_UN);
    fclose($fh);
    return $blocked;
}

/** Runs $fn with maps.json and index.json loaded and locked; $fn changes them in place. */
function with_maps(callable $fn) {
    $lock = fopen(MAPS . '/.admin.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX)) fail('Could not lock the map list.', 500);
    $list = json_decode((string)@file_get_contents(MAPS . '/maps.json'), true);
    if (!is_array($list) || !isset($list['maps'])) $list = ['maps' => []];
    $index = json_decode((string)@file_get_contents(MAPS . '/index.json'), true);
    if (!is_array($index)) $index = [];
    $before = json_encode($list);
    $indexBefore = json_encode($index);
    $result = $fn($list, $index);
    if (json_encode($list) !== $before) {
        backup_list();
        write_atomic(MAPS . '/maps.json', json_encode($list, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
    }
    if (json_encode($index) !== $indexBefore) {
        ksort($index);
        write_atomic(MAPS . '/index.json', json_encode($index, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    }
    flock($lock, LOCK_UN);
    fclose($lock);
    return $result;
}

function write_atomic(string $path, string $text): void {
    $tmp = $path . '.tmp' . bin2hex(random_bytes(4));
    if (file_put_contents($tmp, $text) === false || !rename($tmp, $path)) {
        @unlink($tmp);
        fail('Could not write ' . basename($path) . ' (check the folder permissions).', 500);
    }
}

/** A copy of maps.json before each change (the last 30 are kept) in maps/.backups/. */
function backup_list(): void {
    $dir = MAPS . '/.backups';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    if (is_file(MAPS . '/maps.json')) @copy(MAPS . '/maps.json', $dir . '/maps-' . date('Ymd-His') . '-' . bin2hex(random_bytes(2)) . '.json');
    $old = glob($dir . '/maps-*.json') ?: [];
    sort($old);
    foreach (array_slice($old, 0, max(0, count($old) - 30)) as $f) @unlink($f);
}

function rmtree(string $dir): void {
    if (!is_dir($dir)) return;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($dir);
}

// ---------------------------------------------------------------- forum accounts (phpBB 3)

function forum_settings(): ?array {
    global $config;
    $f = is_array($config) && array_key_exists('forum', $config) ? $config['forum'] : [];
    if ($f === false) return null;
    return (is_array($f) ? $f : []) + ['path' => __DIR__ . '/../forum', 'url' => '../forum/', 'admins' => []];
}

/** The forum's database, from its own config.php: [PDO, table prefix], or null when there is no forum here. */
function forum_db(): ?array {
    static $db = false;
    if ($db !== false) return $db;
    $db = null;
    $f = forum_settings();
    if (!$f || !class_exists('PDO')) return null;
    try {
        if (isset($f['db']) && is_object($f['db'])) {   // (a connection given outright: tests)
            return $db = [$f['db'], (string)($f['prefix'] ?? 'phpbb_')];
        }
        if (!empty($f['dsn'])) {   // (another database)
            $pdo = new PDO($f['dsn'], $f['user'] ?? null, $f['password'] ?? null);
            $prefix = (string)($f['prefix'] ?? 'phpbb_');
        } else {
            $file = rtrim((string)$f['path'], '/\\') . '/config.php';
            if (!is_file($file)) return null;
            $c = (function (string $file): array { include $file; return get_defined_vars(); })($file);
            if (empty($c['dbname']) || stripos((string)($c['dbms'] ?? ''), 'mysql') === false) return null;
            $host = (string)($c['dbhost'] ?? '');
            $dsn = 'mysql:dbname=' . $c['dbname'] . ';charset=utf8mb4'
                . ($host !== '' && $host[0] === '/' ? ';unix_socket=' . $host : ';host=' . ($host !== '' ? $host : 'localhost'))
                . (!empty($c['dbport']) ? ';port=' . (int)$c['dbport'] : '');
            $pdo = new PDO($dsn, (string)($c['dbuser'] ?? ''), (string)($c['dbpasswd'] ?? ''));
            $prefix = (string)($c['table_prefix'] ?? 'phpbb_');
        }
        if (!preg_match('/^[A-Za-z0-9_]*$/', $prefix)) return null;
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db = [$pdo, $prefix];
    } catch (Throwable $e) {
        error_log('gta2web admin: forum database: ' . $e->getMessage());
    }
    return $db;
}

/**
 * The forum member this visitor is logged in as: by the forum's own session (logged in on the forum),
 * or by their forum name and password typed on this page. ['id', 'name', 'admin'], or null.
 */
function forum_user(): ?array {
    return forum_cookie_user() ?? forum_page_user();
}

/** A member who can log in (not inactive, not a bot, not banned) as ['id', 'name', 'admin'], or null. */
function forum_member($pdo, string $pre, array $r): ?array {   // ($pdo: the forum's PDO)
    if (!in_array((int)$r['user_type'], [0, 3], true)) return null;   // (0 normal, 3 founder; not inactive, not a bot)
    try {
        $ban = $pdo->prepare("SELECT 1 FROM {$pre}banlist WHERE ban_userid = ? AND ban_exclude = 0 AND (ban_end = 0 OR ban_end > ?)");
        $ban->execute([(int)$r['user_id'], time()]);
        if ($ban->fetch()) return null;
    } catch (Throwable $e) { /* a forum version without that table: the forum's own pages still refuse them */ }
    $admins = array_map(function ($a) { return strtolower((string)$a); }, (array)(forum_settings()['admins'] ?? []));
    return ['id' => (int)$r['user_id'], 'name' => (string)$r['username'],
        'admin' => (int)$r['user_type'] === 3 || in_array(strtolower((string)$r['username']), $admins, true) || in_array((string)$r['user_id'], $admins, true)];
}

/** The member logged in with their forum password on this page (checked again every minute: a ban logs them out). */
function forum_page_user(): ?array {
    $login = $_SESSION['forum_login'] ?? null;
    $db = forum_db();
    if (!is_array($login) || !$db) return null;
    if (time() - (int)$login['at'] < 60) return $login['user'];
    [$pdo, $pre] = $db;
    try {
        $q = $pdo->prepare("SELECT user_id, username, user_type FROM {$pre}users WHERE user_id = ?");
        $q->execute([(int)$login['user']['id']]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        $user = $r ? forum_member($pdo, $pre, $r) : null;
    } catch (Throwable $e) {
        error_log('gta2web admin: forum login: ' . $e->getMessage());
        return $login['user']; // (the forum's database is down for a moment: still them)
    }
    if (!$user) { unset($_SESSION['forum_login']); return null; }
    $_SESSION['forum_login'] = ['user' => $user, 'at' => time()];
    return $user;
}

/**
 * Whether a password matches a phpBB password hash: bcrypt or argon2 (phpBB 3.1 and later), the
 * older salted MD5 ($H$, phpBB 3.0) and plain MD5 (boards converted from phpBB 2).
 */
function forum_password_ok(string $password, string $hash): bool {
    if (preg_match('/^\$(2[axy]|argon2i|argon2id)\$/', $hash)) return password_verify($password, $hash);
    if (preg_match('/^\$[HP]\$/', $hash) && strlen($hash) === 34) {
        $itoa = './0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';
        $log2 = strpos($itoa, $hash[3]);
        if ($log2 === false || $log2 < 7 || $log2 > 30) return false;
        $h = md5(substr($hash, 4, 8) . $password, true);
        for ($n = 1 << $log2; $n > 0; $n--) $h = md5($h . $password, true);
        $out = '';
        for ($i = 0; $i < 16; ) {   // (phpass's own base64)
            $v = ord($h[$i++]);
            $out .= $itoa[$v & 0x3f];
            if ($i < 16) $v |= ord($h[$i]) << 8;
            $out .= $itoa[($v >> 6) & 0x3f];
            if ($i++ >= 16) break;
            if ($i < 16) $v |= ord($h[$i]) << 16;
            $out .= $itoa[($v >> 12) & 0x3f];
            if ($i++ >= 16) break;
            $out .= $itoa[($v >> 18) & 0x3f];
        }
        return hash_equals($hash, substr($hash, 0, 12) . $out);
    }
    if (preg_match('/^[a-f0-9]{32}$/', $hash)) return hash_equals($hash, md5($password));
    return false;
}

/** Logs in with a forum name (or e-mail address) and password: the member, or an error message. */
function forum_password_login(string $name, string $password) {
    $db = forum_db();
    if (!$db) return 'The forum is not available.';
    [$pdo, $pre] = $db;
    $name = trim($name);
    if ($name === '' || $password === '') return 'Type your forum name and password.';
    try {
        $low = function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);
        $q = $pdo->prepare("SELECT user_id, username, user_type, user_password FROM {$pre}users
            WHERE username_clean = ? OR LOWER(user_email) = ? ORDER BY user_id LIMIT 2");
        $q->execute([$low, $low]);
        $rows = [];
        while ($r = $q->fetch(PDO::FETCH_ASSOC)) $rows[] = $r;
    } catch (Throwable $e) {
        error_log('gta2web admin: forum login: ' . $e->getMessage());
        return 'The forum is not available: try again later.';
    }
    foreach ($rows as $r) {
        if (!forum_password_ok($password, (string)$r['user_password'])) continue;
        $user = forum_member($pdo, $pre, $r);
        if (!$user) return (int)$r['user_type'] === 1 ? 'Your forum account is not active yet.' : 'That forum account cannot log in.';
        return $user;
    }
    return 'Wrong forum name or password.';
}

/**
 * The forum member this visitor is logged in as on the forum (its session cookies, checked against
 * its sessions table as phpBB does), or null. Guests, inactive and banned accounts are nobody.
 * Checked again every minute, so logging out of the forum logs out here.
 */
function forum_cookie_user(): ?array {
    $db = forum_db();
    if (!$db) return null;
    [$pdo, $pre] = $db;
    try {
        $cfg = [];
        foreach ($pdo->query("SELECT config_name, config_value FROM {$pre}config WHERE config_name IN ('cookie_name', 'session_length', 'max_autologin_time', 'browser_check')") as $r) {
            $cfg[$r['config_name']] = $r['config_value'];
        }
        $name = (string)($cfg['cookie_name'] ?? '');
        $sid = (string)($_COOKIE[$name . '_sid'] ?? '');
        $uid = (int)($_COOKIE[$name . '_u'] ?? 0);
        if ($name === '' || $uid <= 1 || !preg_match('/^[a-f0-9]{32}$/', $sid)) return null;
        $cached = $_SESSION['forum'] ?? null;
        if (is_array($cached) && $cached['sid'] === $sid && $cached['uid'] === $uid && time() - $cached['at'] < 60) return $cached['user'];
        unset($_SESSION['forum']);
        $q = $pdo->prepare("SELECT s.session_time, s.session_autologin, s.session_browser, u.user_id, u.username, u.user_type
            FROM {$pre}sessions s JOIN {$pre}users u ON u.user_id = s.session_user_id WHERE s.session_id = ? AND s.session_user_id = ?");
        $q->execute([$sid, $uid]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        if (!$r) return null;
        $now = time();
        $days = (int)($cfg['max_autologin_time'] ?? 0);
        $life = (int)$r['session_autologin'] ? ($days > 0 ? $days * 86400 : PHP_INT_MAX) : (int)($cfg['session_length'] ?? 3600) + 60;
        if ($life !== PHP_INT_MAX && (int)$r['session_time'] < $now - $life) return null;
        if (($cfg['browser_check'] ?? '1') !== '0'
            && strtolower(substr(trim((string)$r['session_browser']), 0, 149)) !== strtolower(substr(trim((string)($_SERVER['HTTP_USER_AGENT'] ?? '')), 0, 149))) return null;
        $user = forum_member($pdo, $pre, $r);
        if (!$user) return null;
        $_SESSION['forum'] = ['sid' => $sid, 'uid' => $uid, 'at' => $now, 'user' => $user];
        return $user;
    } catch (Throwable $e) {
        error_log('gta2web admin: forum login: ' . $e->getMessage());
        return null;
    }
}

/**
 * Forum accounts by id, as they are now: {id: ['name', 'state']}, state being ok, inactive (not
 * activated, or a bot) or banned; an id with no account (deleted) is left out. Null when the forum's
 * database cannot be asked.
 */
function forum_lookup(array $ids): ?array {
    $db = forum_db();
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), function ($i) { return $i > 1; })));
    if (!$db) return null;
    [$pdo, $pre] = $db;
    $out = [];
    try {
        foreach (array_chunk($ids, 500) as $part) {
            $marks = implode(',', array_fill(0, count($part), '?'));
            $q = $pdo->prepare("SELECT user_id, username, user_type FROM {$pre}users WHERE user_id IN ($marks)");
            $q->execute($part);
            while ($r = $q->fetch(PDO::FETCH_ASSOC)) {
                $out[(int)$r['user_id']] = ['name' => (string)$r['username'], 'state' => in_array((int)$r['user_type'], [0, 3], true) ? 'ok' : 'inactive'];
            }
            try {
                $ban = $pdo->prepare("SELECT ban_userid FROM {$pre}banlist WHERE ban_userid IN ($marks) AND ban_exclude = 0 AND (ban_end = 0 OR ban_end > ?)");
                $ban->execute(array_merge($part, [time()]));
                while ($r = $ban->fetch(PDO::FETCH_NUM)) if (isset($out[(int)$r[0]])) $out[(int)$r[0]]['state'] = 'banned';
            } catch (Throwable $e) { /* (no banlist table in that forum version) */ }
        }
    } catch (Throwable $e) {
        error_log('gta2web admin: forum lookup: ' . $e->getMessage());
        return null;
    }
    return $out;
}

/**
 * {user id: name as saved} as [{id, name, state}] for the page: the forum's name now and the account's
 * state (ok, inactive, banned, gone: no such account any more; unknown: the forum could not be asked).
 */
function forum_people(array $saved, ?array $accounts): array {
    $out = [];
    foreach ($saved as $id => $name) {
        $a = $accounts === null ? null : ($accounts[(int)$id] ?? false);
        $out[] = ['id' => (int)$id, 'name' => $a ? $a['name'] : (string)$name, 'state' => $a === null ? 'unknown' : ($a ? $a['state'] : 'gone')];
    }
    return $out;
}

/** A forum member by name: ['id', 'name'], or null. */
function forum_find(string $name): ?array {
    $db = forum_db();
    if (!$db) return null;
    try {
        $q = $db[0]->prepare("SELECT user_id, username FROM {$db[1]}users WHERE LOWER(username) = LOWER(?) AND user_type IN (0, 3)");
        $q->execute([$name]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        return $r ? ['id' => (int)$r['user_id'], 'name' => (string)$r['username']] : null;
    } catch (Throwable $e) {
        return null;
    }
}

// ---------------------------------------------------------------- who owns which map (maps/.admin/owners.json)

/**
 * Runs $fn with the owners file loaded and locked; $fn changes it in place.
 * maps: {map id: {owner: forum user id, ownerName, coowners: {user id: name}, editors: {user id: name}}}
 * (owner and coowners are all owners alike, owner being the first; editors may only replace the map);
 * requests: [{map, user, name, at, note}] (members asking to replace a map).
 * It is kept apart from maps.json, which the game reads and the site's source keeps a copy of.
 */
function with_owners(callable $fn) {
    $dir = MAPS . '/.admin';
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
        @file_put_contents("$dir/.htaccess", "Require all denied\n");
    }
    $lock = fopen("$dir/owners.lock", 'c');
    if (!$lock || !flock($lock, LOCK_EX)) fail('Could not lock the owners list.', 500);
    $own = json_decode((string)@file_get_contents("$dir/owners.json"), true);
    if (!is_array($own)) $own = [];
    $own += ['maps' => [], 'requests' => []];
    $before = json_encode($own);
    $result = $fn($own);
    if (json_encode($own) !== $before) {
        write_atomic("$dir/owners.json", json_encode($own, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n");
    }
    flock($lock, LOCK_UN);
    fclose($lock);
    return $result;
}

/** A map's owners, {user id: name}, the first one first. */
function map_owners(array $o): array {
    $out = [];
    if (!empty($o['owner'])) $out[(string)(int)$o['owner']] = (string)($o['ownerName'] ?? '');
    foreach ($o['coowners'] ?? [] as $user => $name) $out[(string)$user] = (string)$name;
    return $out;
}

/** Is this forum user one of the map's owners? */
function is_owner(array $o, int $user): bool {
    return $user > 0 && isset(map_owners($o)[(string)$user]);
}

/** May this visitor replace the map without asking? (An admin, an owner, or someone they let.) */
function can_replace(array $own, string $id): bool {
    global $isAdmin, $uid;
    $o = $own['maps'][$id] ?? [];
    return $isAdmin || ($uid && (is_owner($o, (int)$uid) || isset($o['editors'][(string)$uid])));
}

/** May this visitor change the map's details, delete it and let others replace it? (An admin, or an owner.) */
function can_grant(array $own, string $id): bool {
    global $isAdmin, $uid;
    return $isAdmin || ($uid && is_owner($own['maps'][$id] ?? [], (int)$uid));
}

// ---------------------------------------------------------------- the recycle bin (maps/.trash)

/** Deleted maps wait here (one folder each: entry.json and their files) until restored or emptied. */
function trash_dir(): string {
    $dir = MAPS . '/.trash';
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
        // not for visitors (Apache); the files are only map data either way
        @file_put_contents("$dir/.htaccess", "Require all denied\n");
    }
    return $dir;
}

function trash_key(string $key): string {
    if (!preg_match('/^\d{8}-\d{6}-[a-f0-9]{6}$/', $key)) fail('No such item in the recycle bin.', 404);
    return $key;
}

/** What is in the recycle bin, newest first. */
function trash_items(): array {
    $out = [];
    foreach (glob(trash_dir() . '/*/entry.json') ?: [] as $f) {
        $saved = json_decode((string)file_get_contents($f), true);
        if (!is_array($saved) || empty($saved['map'])) continue;
        $out[] = ['key' => basename(dirname($f)), 'label' => (string)($saved['map']['label'] ?? ''),
            'author' => (string)($saved['map']['author'] ?? ''), 'id' => (string)($saved['map']['id'] ?? ''),
            'deletedAt' => (int)($saved['deletedAt'] ?? 0), 'folder' => !empty($saved['folder']), 'replaced' => !empty($saved['replaced'])];
    }
    usort($out, function ($a, $b) { return $b['deletedAt'] <=> $a['deletedAt']; });
    return $out;
}

/** The game's own data file of that name (gamedata/data), which a map can use without shipping it. */
function game_file(string $name): bool {
    $base = __DIR__ . '/gamedata/data/';
    return is_file($base . $name) || is_file($base . $name . '.gz');
}

function game_egxt(): ?string {
    $f = __DIR__ . '/gamedata/data/e.gxt';
    if (is_file($f . '.gz')) return gzdecode((string)file_get_contents($f . '.gz')) ?: null;
    return is_file($f) ? (string)file_get_contents($f) : null;
}

// ---------------------------------------------------------------- uploads (staging)

function staging(): string {
    if (empty($_SESSION['staging']) || !preg_match('/^[a-f0-9]{24}$/', $_SESSION['staging'])) {
        $_SESSION['staging'] = bin2hex(random_bytes(12));
    }
    return sys_get_temp_dir() . '/gta2web-admin-' . $_SESSION['staging'];
}

function safe_rel(string $path): string {
    $path = str_replace('\\', '/', $path);
    $parts = [];
    foreach (explode('/', $path) as $p) {
        if ($p === '' || $p === '.') continue;
        if ($p === '..' || preg_match('/[\x00-\x1F:*?"<>|]/', $p)) fail('Bad file name: ' . $path);
        $parts[] = $p;
    }
    if (!$parts || count($parts) > 6) fail('Bad file name: ' . $path);
    $ext = strtolower(pathinfo(end($parts), PATHINFO_EXTENSION));
    if (!in_array($ext, ALLOWED, true)) fail('Not a map file: ' . $path);
    return implode('/', $parts);
}

/** Every staged file, by lower-case name: [[relative path, absolute path], ...]. */
function staged_files(string $root): array {
    $out = [];
    if (!is_dir($root)) return $out;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $f) {
        if ($f->isFile()) {
            $rel = ltrim(str_replace('\\', '/', substr($f->getPathname(), strlen($root))), '/');
            $out[strtolower($f->getFilename())][] = [$rel, $f->getPathname()];
        }
    }
    return $out;
}

function unzip_all(string $root): array {
    $notes = [];
    foreach (staged_files($root) as $lname => $hits) {
        if (substr($lname, -4) !== '.zip') continue;
        foreach ($hits as [$rel, $abs]) {
            if (!class_exists('ZipArchive')) { $notes[] = "$rel: this server's PHP cannot open .zip files; upload the map's folder instead."; continue; }
            $zip = new ZipArchive();
            if ($zip->open($abs) !== true) { $notes[] = "$rel: not a readable .zip."; continue; }
            $dest = $root . '/' . pathinfo($rel, PATHINFO_FILENAME) . '_zip';
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if (substr($name, -1) === '/') continue;
                $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
                if (!in_array($ext, ALLOWED, true) || $ext === 'zip') continue;
                $clean = str_replace('\\', '/', $name);
                if (strpos($clean, '..') !== false) continue;
                $target = $dest . '/' . ltrim($clean, '/');
                @mkdir(dirname($target), 0700, true);
                $stream = $zip->getStream($name);
                if ($stream) { file_put_contents($target, $stream); fclose($stream); }
            }
            $zip->close();
            @unlink($abs);
        }
    }
    return $notes;
}

/** Where a map's .wav goes in the game's data folder, by name (null: the game has no such file). */
function wav_target(string $name): ?string {
    if (preg_match('/^(?:(?:[1-9]|1[01]|101)a?|12|[dma])\.wav$/', $name)) return "gtaudio/$name";  // stations, city sounds on foot (12), other music
    return game_file("audio/vocals/$name") ? "audio/vocals/$name" : null;
}

/** Whether web/audio.js can play this .wav: 16-bit PCM or 4-bit IMA ADPCM. */
function wav_playable(string $path): bool {
    $f = fopen($path, 'rb');
    if (!$f) return false;
    $head = fread($f, 12);
    $ok = false;
    if (strlen($head) === 12 && substr($head, 0, 4) === 'RIFF' && substr($head, 8, 4) === 'WAVE') {
        while (strlen($chunk = (string)fread($f, 8)) === 8) {
            $size = unpack('V', substr($chunk, 4))[1];
            if (substr($chunk, 0, 4) === 'fmt ') {
                $fmt = (string)fread($f, min($size, 16));
                if (strlen($fmt) === 16) {
                    $v = unpack('vtag/vchannels/Vrate/Vbytes/vblock/vbits', $fmt);
                    $ok = ($v['tag'] === 1 && $v['bits'] === 16) || ($v['tag'] === 0x11 && $v['bits'] === 4);
                }
                break;
            }
            if (fseek($f, $size + ($size & 1), SEEK_CUR) !== 0) break;
        }
    }
    fclose($f);
    return $ok;
}

// ---------------------------------------------------------------- reading .mmp files

function parse_mmp(string $text): array {
    $out = ['authors' => [], 'tags' => []];
    $section = '';
    foreach (preg_split('/\r\n|\r|\n/', $text) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === ';') continue;
        if (preg_match('/^\[(.+)\]$/', $line, $m)) { $section = strtolower($m[1]); continue; }
        if (strpos($line, '=') === false) continue;
        [$k, $v] = array_map('trim', explode('=', $line, 2));
        $k = strtolower($k);
        $v = trim($v, "\" \t");
        if ($k === 'author' || $k === 'author[]') { if ($v !== '') $out['authors'][] = $v; }
        elseif ($k === 'tags[]' || $k === 'tags') $out['tags'][] = strtolower($v);
        // Lighting = noon or dusk, in any section (the first valid one); anything else: the host picks
        elseif ($k === 'lighting') { $l = strtolower(trim(preg_replace('/\s*[;#].*$/', '', $v), "\" \t")); if (!isset($out['lighting']) && in_array($l, ['dusk', 'noon'], true)) $out['lighting'] = $l; }
        elseif (!isset($out[$k])) $out[$k] = $v;
    }
    return $out;
}

const COUNT_RE = '/[\s_\-]*\(?\b(?:(\d)\s*-?\s*(?:p|plyr|players?)\b|p(\d))\)?/i';

function count_in(string $s): ?int {
    if (!preg_match(COUNT_RE, $s, $m)) return null;
    $n = (int)($m[1] !== '' ? $m[1] : ($m[2] ?? 0));
    return $n >= 1 && $n <= 6 ? $n : null;
}

function clean_author(string $a): string {
    $a = preg_replace('#\s*https?://\S+#i', '', $a);
    $a = preg_replace('/\s*[\w.+-]+@[\w.-]+/', '', $a);
    $a = preg_replace('/\s*!?\s*all rights? reserved.*$/i', '', $a);
    return clean_text($a, 60);
}

/** Proposed maps from the staged files: one per map (player-count variants grouped). */
function analyse(string $root): array {
    $files = staged_files($root);
    $find = function (string $name, string $nearDir) use ($files) {
        $l = strtolower(basename(str_replace('\\', '/', $name)));
        if (!isset($files[$l])) return null;
        foreach ($files[$l] as $hit) if (dirname($hit[0]) === $nearDir) return $hit;
        return $files[$l][0];
    };
    $stockEgxt = null;
    $groups = [];
    foreach ($files as $lname => $hits) {
        if (substr($lname, -4) !== '.mmp') continue;
        foreach ($hits as [$rel, $abs]) {
            $mmp = parse_mmp((string)file_get_contents($abs));
            $dir = dirname($rel);
            $gmpName = $mmp['gmpfile'] ?? '';
            $scrName = $mmp['scrfile'] ?? '';
            $styName = strtolower(basename(str_replace('\\', '/', $mmp['styfile'] ?? '')));
            $problems = [];
            $gmp = $gmpName !== '' ? $find($gmpName, $dir) : null;
            $gmpGame = !$gmp && $gmpName !== '' && game_file(norm_name($gmpName));
            if (!$gmp && !$gmpGame) $problems[] = 'map file ' . ($gmpName ?: '(none named)') . ' is missing';
            $scr = $scrName !== '' ? $find($scrName, $dir) : null;
            if (!$scr) $problems[] = 'script ' . ($scrName ?: '(none named)') . ' is missing';
            $stock = in_array($styName, STOCK_STY, true);
            $sty = !$stock && $styName !== '' ? $find($styName, $dir) : null;
            if (!$stock && !$sty) $problems[] = 'style ' . ($styName ?: '(none named)') . ' is missing';
            $desc = (string)($mmp['description'] ?? pathinfo($rel, PATHINFO_FILENAME));
            $count = isset($mmp['playercount']) && ctype_digit((string)$mmp['playercount']) ? (int)$mmp['playercount'] : (count_in($desc) ?? ($scr ? count_in(pathinfo($scr[0], PATHINFO_FILENAME)) : null));
            $label = trim(preg_replace(COUNT_RE, '', $desc), " -_#") ?: $desc;
            $key = md5(strtolower(($gmp[0] ?? $gmpName) . '|' . $styName . '|' . preg_replace('/[^a-z0-9]/', '', strtolower($label))));
            if (!isset($groups[$key])) {
                $gxt = !empty($mmp['gxtfile']) ? $find($mmp['gxtfile'], $dir) : null;
                if (!$gxt && ($e = $find('e.gxt', $dir))) {
                    $stockEgxt = $stockEgxt ?? (game_egxt() ?? '');
                    if ($stockEgxt === '' || file_get_contents($e[1]) !== $stockEgxt) $gxt = $e;
                }
                $gci = !empty($mmp['gcifile']) ? $find($mmp['gcifile'], $dir) : null;
                $sounds = [];
                if ($sty) {
                    $base = pathinfo(norm_name($styName), PATHINFO_FILENAME);
                    foreach (['raw', 'sdt'] as $ext) foreach ($files as $ln => $hs) if (norm_name($ln) === "$base.$ext") { $sounds[] = $hs[0][0]; break; }
                }
                $lighting = in_array($mmp['lighting'] ?? '', ['dusk', 'noon'], true) ? $mmp['lighting'] : (strtolower((string)($mmp['dusksupport'] ?? '')) === 'false' ? 'noon' : '');
                $authors = array_values(array_unique(array_filter(array_map('clean_author', $mmp['authors']))));
                $groups[$key] = [
                    'key' => $key, 'label' => clean_text($label, 80), 'author' => implode(' & ', $authors),
                    'gmp' => $gmp ? $gmp[0] : '', 'gmpName' => norm_name($gmpName), 'gmpGame' => $gmpGame,
                    'sty' => $stock ? $styName : ($sty ? $sty[0] : ''), 'styStock' => $stock,
                    'scrs' => [], 'gxt' => $gxt ? $gxt[0] : '', 'gci' => $gci ? $gci[0] : '', 'sounds' => $sounds,
                    'lighting' => $lighting, 'version' => preg_replace('/[^0-9.]/', '', (string)($mmp['gta2version'] ?? '')),
                    'racing' => (bool)preg_match('/\b(race|racing|lap)\b/i', $label) || (bool)array_intersect($mmp['tags'], ['race', 'racing']),
                    'problems' => $problems, 'from' => $rel, 'top' => strtolower(basename($dir)) === 'data' ? dirname($dir) : $dir,
                ];
            }
            if ($scr) $groups[$key]['scrs'][(string)($count ?? 0)] = $scr[0];
            $groups[$key]['problems'] = array_values(array_unique(array_merge($groups[$key]['problems'], $problems)));
        }
    }
    // mission scripts: a folder named like a map's script (data/<script>/NAME.SCR)
    foreach ($groups as &$g) {
        $g['missions'] = [];
        foreach ($g['scrs'] as $scrRel) {
            $stem = strtolower(pathinfo($scrRel, PATHINFO_FILENAME));
            foreach ($files as $ln => $hs) foreach ($hs as [$rel]) {
                $parts = explode('/', strtolower($rel));
                if (count($parts) >= 2 && $parts[count($parts) - 2] === $stem && substr($ln, -4) === '.scr' && !in_array($rel, $g['scrs'], true)) $g['missions'][] = $rel;
            }
        }
        $g['missions'] = array_values(array_unique($g['missions']));
        // vocals and music: the map's folder, by the game's file names; what is left out stays the game's own
        $g['audio'] = [];
        $g['skipped'] = [];
        foreach ($files as $ln => $hs) {
            if (substr($ln, -4) !== '.wav') continue;
            foreach ($hs as [$rel, $abs]) {
                if ($g['top'] !== '.' && strpos($rel, $g['top'] . '/') !== 0) continue;
                $target = wav_target(norm_name($rel));
                if ($target === null) $g['skipped'][] = basename($rel) . ' (the game has no sound of this name)';
                elseif (!wav_playable($abs)) $g['skipped'][] = basename($rel) . ' (needs 16-bit PCM or IMA ADPCM)';
                else $g['audio'][$target] = $g['audio'][$target] ?? $rel;
            }
        }
        if (!$g['scrs']) $g['problems'][] = 'no script';
    }
    unset($g);
    return array_values($groups);
}

/**
 * Writes one proposed map: its files (gzip) into maps/<dir>/, its entry into the list.
 * With $edit['replace'] (a listed map's id) it is a new version of that map instead: same id, folder
 * and place in the list. The old version goes to the recycle bin, and the new files are written next
 * to it first, so the old one stays whole until the new one is.
 */
function add_map(array $g, array $edit, array &$list, array &$index, string $root): array {
    $ids = array_column($list['maps'], 'id');
    $dirs = array_column($list['maps'], 'dir');
    $label = clean_text($edit['label'] ?? $g['label'], 80) ?: $g['label'];
    $replace = (string)($edit['replace'] ?? '');
    $at = null;
    $oldIndex = [];
    if ($replace !== '') {
        $at = array_search($replace, $ids, true);
        if ($at === false) fail("No such map to replace: $replace", 404);
        $old = $list['maps'][$at];
        $id = $old['id'];
        $dir = (string)$old['dir'];
        $shared = count(array_keys($dirs, $dir, true)) > 1 || !preg_match('/^[a-z0-9_-]+$/', $dir);
        if ($shared) {
            // its folder is another map's too: the new version gets a folder of its own
            $dir = $base = $id;
            for ($i = 2; in_array($dir, $dirs, true) || is_dir(MAPS . "/$dir"); $i++) $dir = $base . $i;
            $path = $dir;
        } else {
            foreach (array_keys($index) as $k) if (strpos($k, "$dir/") === 0) { $oldIndex[$k] = $index[$k]; unset($index[$k]); }
            $path = ".new-$dir-" . bin2hex(random_bytes(3));
        }
    } else {
        $id = $base = slug($label);
        for ($i = 2; in_array($id, $ids, true) || in_array($id, $dirs, true) || is_dir(MAPS . "/$id"); $i++) $id = $base . $i;
        $dir = $path = $id;
    }
    if (!@mkdir(MAPS . "/$path", 0755, true) && !is_dir(MAPS . "/$path")) fail('Could not create the map folder (check permissions).', 500);
    // a new version that fails half way: its files go, the old version stays as it was
    if ($path !== $dir) register_shutdown_function(function () use ($path) { if (is_dir(MAPS . "/$path")) rmtree(MAPS . "/$path"); });
    $put = function (string $rel, ?string $as = null) use ($root, $dir, $path, &$index): string {
        $src = $root . '/' . $rel;
        $name = $as ?? norm_name($rel);
        $target = MAPS . "/$path/$name.gz";
        @mkdir(dirname($target), 0755, true);
        // a piece at a time: a station is larger than PHP's usual memory limit
        $in = fopen($src, 'rb');
        $out = gzopen($target, 'wb9');
        if (!$in || !$out) fail("Could not write $name.", 500);
        while (!feof($in)) {
            if (gzwrite($out, (string)fread($in, 1048576)) === false) fail("Could not write $name.", 500);
        }
        fclose($in);
        if (!gzclose($out)) fail("Could not write $name.", 500);
        $index["$dir/$name"] = substr((string)hash_file('sha256', $src), 0, 16);
        return $name;
    };
    $entry = ['id' => $id, 'label' => $label];
    // the author: as typed; else the .mmp's Author=; else, for a new version, the listed map's author;
    // else the uploader's forum name (the author can be someone else than the map's owner)
    global $forum;
    $author = clean_text($edit['author'] ?? '', 120);
    if ($author === '') $author = clean_text($g['author'], 120);
    if ($author === '' && $at !== null) $author = clean_text($old['author'] ?? '', 120);
    if ($author === '' && $forum) $author = clean_text($forum['name'], 120);
    if ($author !== '') $entry['author'] = $author;
    $entry['dir'] = $dir;
    if ($g['gmp'] !== '') $entry['gmp'] = $put($g['gmp']);
    else { $entry['gmp'] = $g['gmpName']; $entry['gameFiles'] = [$g['gmpName']]; }
    $soundsFrom = null;
    if ($g['styStock']) $entry['sty'] = $g['sty'];
    else $entry['sty'] = $put($g['sty']);
    $scrs = $g['scrs'];
    if (count($scrs) > 1 && isset($scrs['0'])) {   // one for "any" and some per count: fill the gaps with it
        $zero = $scrs['0'];
        unset($scrs['0']);
        for ($n = 1; $n <= 6; $n++) if (!isset($scrs[(string)$n])) $scrs[(string)$n] = $zero;
    }
    if (count($scrs) === 1) {
        $n = (int)array_key_first($scrs);
        $entry['scr'] = $put(reset($scrs));
        if ($n >= 1 && $n <= 5) $entry['players'] = $n;
    } else {
        ksort($scrs, SORT_NUMERIC);
        $entry['scrs'] = [];
        foreach ($scrs as $n => $rel) $entry['scrs'][(string)$n] = $put($rel);
    }
    $extra = [];
    if ($g['gxt'] !== '') $entry['gxt'] = $put($g['gxt'], strtolower(basename($g['gxt'])) === 'e.gxt' ? "$id.gxt" : null);
    foreach ($g['sounds'] as $rel) $extra[] = $put($rel, 'audio/' . norm_name($rel));
    foreach ($g['audio'] as $target => $rel) $extra[] = $put($rel, $target);
    if ($g['gci'] !== '') { $entry['handling'] = $put($g['gci']); $extra[] = $entry['handling']; }
    foreach ($g['missions'] as $rel) {
        $parts = explode('/', $rel);
        $folder = norm_name($parts[count($parts) - 2]);
        $extra[] = $put($rel, $folder . '/' . norm_name($rel));
    }
    if ($extra) $entry['extra'] = array_values(array_unique($extra));
    $lighting = $edit['lighting'] ?? $g['lighting'];
    if (in_array($lighting, ['dusk', 'noon'], true)) $entry['lighting'] = $lighting;
    if (!empty($edit['racing'])) $entry['category'] = 'racing';
    if ($g['version'] !== '') $entry['gta2Version'] = $g['version'];
    if ($at === null) {
        $list['maps'][] = $entry;
        return $entry;
    }
    // the old version into the recycle bin (with its folder unless that is shared), the new one in its place
    $item = trash_dir() . '/' . date('Ymd-His') . '-' . bin2hex(random_bytes(3));
    if (!@mkdir($item, 0755, true)) fail('Could not use the recycle bin (check permissions).', 500);
    $saved = ['map' => $old, 'deletedAt' => time(), 'folder' => false, 'index' => [], 'replaced' => true];
    if ($path !== $dir) {
        if (is_dir(MAPS . "/$dir") && !@rename(MAPS . "/$dir", "$item/files")) { rmtree($item); fail('Could not move the old version to the recycle bin.', 500); }
        if (!@rename(MAPS . "/$path", MAPS . "/$dir")) {
            if (is_dir("$item/files")) @rename("$item/files", MAPS . "/$dir");
            rmtree($item);
            fail('Could not put the new version in place.', 500);
        }
        $saved['folder'] = is_dir("$item/files");
        $saved['index'] = $oldIndex;
    }
    file_put_contents("$item/entry.json", json_encode($saved, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $list['maps'][$at] = $entry;
    return $entry + ['replaced' => true];
}

// ---------------------------------------------------------------- requests

$csrf = $_SESSION['csrf'] ?? ($_SESSION['csrf'] = bin2hex(random_bytes(16)));
$forum = forum_user();
$uid = $forum ? $forum['id'] : 0;
$isAdmin = $forum && $forum['admin'];
$loggedIn = $isAdmin || $forum;
$api = $_GET['api'] ?? '';

if ($api !== '') {
    // (anyone may see the list; everything else needs a login)
    if (!$loggedIn && !($api === 'list' && $_SERVER['REQUEST_METHOD'] === 'GET')) fail('Not logged in.', 401);
    if (!$isAdmin && in_array($api, ['trash', 'restore', 'purge', 'empty', 'owner'], true)) fail('That is for admins.', 403);
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && !hash_equals($csrf, (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) fail('Session expired: reload the page.', 403);
    $in = $_SERVER['REQUEST_METHOD'] === 'POST' && strpos((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') === 0
        ? (json_decode((string)file_get_contents('php://input'), true) ?: []) : $_POST;
    switch ($api) {
        case 'list':
            $list = json_decode((string)@file_get_contents(MAPS . '/maps.json'), true);
            $own = with_owners(function (&$own) { return $own; });
            // everyone named in the owners list, checked against the forum's accounts in one go
            $ids = [];
            foreach ($own['maps'] as $o) $ids = array_merge($ids, array_keys(map_owners($o)), array_keys($o['editors'] ?? []));
            $accounts = forum_lookup($ids);
            // (the _ fields are for this page only: who owns the map, and what this visitor may do with it)
            $maps = array_map(function ($m) use ($own, $uid, $accounts) {
                $o = $own['maps'][$m['id']] ?? [];
                $asked = false;
                foreach ($own['requests'] as $r) if ($r['map'] === $m['id'] && (int)$r['user'] === $uid) $asked = true;
                // when its files last came: as recorded, else (maps from before that) when its folder was written
                $up = (int)($o['uploaded'] ?? 0);
                if (!$up && !empty($m['dir']) && is_dir(MAPS . '/' . $m['dir'])) $up = (int)@filemtime(MAPS . '/' . $m['dir']);
                return $m + ['_uploaded' => $up, '_uploadedBy' => (string)($o['uploadedBy'] ?? ''), '_owners' => forum_people(map_owners($o), $accounts), '_editors' => forum_people($o['editors'] ?? [], $accounts), '_mine' => $uid && is_owner($o, (int)$uid),
                    '_can' => can_replace($own, (string)$m['id']), '_edit' => can_grant($own, (string)$m['id']), '_asked' => $asked];
            }, $list['maps'] ?? []);
            json_out(['maps' => $maps, 'zip' => class_exists('ZipArchive'),
                'me' => ['name' => $forum ? $forum['name'] : '', 'admin' => $isAdmin, 'member' => (bool)$forum]]);
        case 'download':
            header('Content-Type: application/json');
            header('Content-Disposition: attachment; filename="maps.json"');
            readfile(MAPS . '/maps.json');
            exit;
        case 'update':
            $id = (string)($in['id'] ?? '');
            if (!can_grant(with_owners(function (&$own) { return $own; }), $id)) fail('That map is not yours to change.', 403);
            $entry = with_maps(function (&$list) use ($id, $in, $isAdmin) {
                foreach ($list['maps'] as &$m) {
                    if ($m['id'] !== $id) continue;
                    $label = clean_text($in['label'] ?? $m['label'], 80);
                    if ($label === '') fail('A map needs a name.');
                    $m['label'] = $label;
                    $author = clean_text($in['author'] ?? '', 120);
                    if ($author === '') unset($m['author']); else $m['author'] = $author;
                    if (($in['category'] ?? '') === 'racing') $m['category'] = 'racing'; else unset($m['category']);
                    if (in_array($in['lighting'] ?? '', ['dusk', 'noon'], true)) $m['lighting'] = $in['lighting']; else unset($m['lighting']);
                    // (incompatible, the admins' note, is no longer on the page: kept unless an admin sends one)
                    if ($isAdmin && array_key_exists('incompatible', $in)) {
                        $inc = clean_text((string)$in['incompatible'], 60);
                        if ($inc === '') unset($m['incompatible']); else $m['incompatible'] = $inc;
                    }
                    // keep id, label and author first, as the rest of the list does
                    $m = array_merge(array_intersect_key($m, array_flip(['id', 'label', 'author'])), $m);
                    return $m;
                }
                fail('No such map: ' . $id, 404);
            });
            json_out(['ok' => true, 'map' => $entry]);
        case 'delete':
            $id = (string)($in['id'] ?? '');
            $owned = with_owners(function (&$own) use ($id) {
                if (!can_grant($own, $id)) fail('That map is not yours to delete.', 403);
                $o = $own['maps'][$id] ?? null;
                unset($own['maps'][$id]);
                $own['requests'] = array_values(array_filter($own['requests'], function ($r) use ($id) { return $r['map'] !== $id; }));
                return $o;
            });
            $removed = with_maps(function (&$list, &$index) use ($id, $owned) {
                $gone = null;
                $list['maps'] = array_values(array_filter($list['maps'], function ($m) use ($id, &$gone) {
                    if ($m['id'] === $id) { $gone = $m; return false; }
                    return true;
                }));
                if (!$gone) fail('No such map: ' . $id, 404);
                // into the recycle bin: the entry, and its folder when no other map uses it
                $dir = (string)$gone['dir'];
                $item = trash_dir() . '/' . date('Ymd-His') . '-' . bin2hex(random_bytes(3));
                if (!@mkdir($item, 0755, true)) fail('Could not use the recycle bin (check permissions).', 500);
                $saved = ['map' => $gone, 'deletedAt' => time(), 'folder' => false, 'index' => [], 'owner' => $owned];
                if (preg_match('/^[a-z0-9_-]+$/', $dir) && !in_array($dir, array_column($list['maps'], 'dir'), true) && is_dir(MAPS . "/$dir")) {
                    if (!@rename(MAPS . "/$dir", "$item/files")) { rmtree($item); fail('Could not move the map\'s folder to the recycle bin.', 500); }
                    foreach (array_keys($index) as $k) if (strpos($k, "$dir/") === 0) { $saved['index'][$k] = $index[$k]; unset($index[$k]); }
                    $saved['folder'] = true;
                }
                file_put_contents("$item/entry.json", json_encode($saved, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                return ['label' => $gone['label'], 'folder' => $saved['folder'] ? $dir : null];
            });
            json_out(['ok' => true] + $removed);
        case 'trash':
            json_out(['items' => trash_items()]);
        case 'restore':
            $key = trash_key((string)($in['key'] ?? ''));
            $restored = with_maps(function (&$list, &$index) use ($key) {
                $item = trash_dir() . "/$key";
                $saved = json_decode((string)@file_get_contents("$item/entry.json"), true);
                if (!is_array($saved) || empty($saved['map'])) fail('That map is no longer in the recycle bin.', 404);
                $m = $saved['map'];
                $ids = array_column($list['maps'], 'id');
                $dirs = array_column($list['maps'], 'dir');
                // a new map may have taken its id or folder name meanwhile: then it gets the next free one
                $id = $base = (string)$m['id'];
                for ($i = 2; in_array($id, $ids, true); $i++) $id = $base . $i;
                $m['id'] = $id;
                if ($saved['folder']) {
                    $dir = $baseDir = (string)$m['dir'];
                    for ($i = 2; in_array($dir, $dirs, true) || file_exists(MAPS . "/$dir"); $i++) $dir = $baseDir . $i;
                    if (!@rename("$item/files", MAPS . "/$dir")) fail('Could not move the map\'s folder back.', 500);
                    foreach ($saved['index'] as $k => $v) $index[$dir . substr($k, strlen($baseDir))] = $v;
                    $m['dir'] = $dir;
                } elseif (!is_dir(MAPS . '/' . $m['dir'])) {
                    fail('Its files were in a folder shared with another map, and that map has since been deleted too: restore that one first.');
                }
                $list['maps'][] = $m;
                rmtree($item);
                // its owner again (not for a replaced map's old version: the map itself kept them)
                if (!empty($saved['owner']) && empty($saved['replaced'])) {
                    with_owners(function (&$own) use ($m, $saved) { $own['maps'][$m['id']] = $saved['owner']; });
                }
                return $m;
            });
            json_out(['ok' => true, 'map' => $restored]);
        case 'purge':
            $key = trash_key((string)($in['key'] ?? ''));
            rmtree(trash_dir() . "/$key");
            json_out(['ok' => true]);
        case 'empty':
            foreach (trash_items() as $t) rmtree(trash_dir() . '/' . $t['key']);
            json_out(['ok' => true]);
        case 'upload-start':
            rmtree(staging());
            unset($_SESSION['analysis']);
            @mkdir(staging(), 0700, true);
            json_out(['ok' => true]);
        case 'chunk':
            $root = staging();
            if (!is_dir($root)) fail('Start the upload again.');
            $rel = safe_rel((string)($_POST['path'] ?? ''));
            $offset = (int)($_POST['offset'] ?? -1);
            if (empty($_FILES['data']) || $_FILES['data']['error'] !== UPLOAD_ERR_OK) fail('A piece of ' . $rel . ' did not arrive.');
            $target = $root . '/' . $rel;
            @mkdir(dirname($target), 0700, true);
            $size = is_file($target) ? filesize($target) : 0;
            if ($offset !== $size) fail("$rel: pieces out of order (have $size bytes, got one for $offset).");
            $total = 0;
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $f) $total += $f->getSize();
            if ($total + $_FILES['data']['size'] > MAX_UPLOAD) fail('Too much at once: upload fewer maps.');
            if ($size === 0 && count(iterator_to_array(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)), false)) >= MAX_FILES) fail('Too many files at once.');
            file_put_contents($target, (string)file_get_contents($_FILES['data']['tmp_name']), FILE_APPEND);
            json_out(['ok' => true]);
        case 'analyse':
            $root = staging();
            $notes = unzip_all($root);
            $maps = analyse($root);
            $_SESSION['analysis'] = $maps;
            json_out(['maps' => $maps, 'notes' => $notes]);
        case 'add':
            $root = staging();
            $byKey = [];
            foreach ($_SESSION['analysis'] ?? [] as $g) $byKey[$g['key']] = $g;
            $added = with_owners(function (&$own) use ($in, $byKey, $root, $forum) {
                return with_maps(function (&$list, &$index) use ($in, $byKey, $root, $forum, &$own) {
                    $out = [];
                    // everything is checked before anything is written
                    foreach ((array)($in['maps'] ?? []) as $edit) {
                        $g = $byKey[(string)($edit['key'] ?? '')] ?? null;
                        if (!$g) fail('Analyse the upload again.');
                        if ($g['problems']) fail($g['label'] . ': ' . implode(', ', $g['problems']));
                        $replace = (string)($edit['replace'] ?? '');
                        if ($replace !== '' && !can_replace($own, $replace)) fail("You need permission to replace $replace: ask for it in the list of maps.", 403);
                    }
                    foreach ((array)($in['maps'] ?? []) as $edit) {
                        $entry = add_map($byKey[(string)$edit['key']], $edit, $list, $index, $root);
                        // a new map is its uploader's (an admin without a forum account leaves it unowned)
                        if (empty($entry['replaced']) && $forum) $own['maps'][$entry['id']] = ['owner' => $forum['id'], 'ownerName' => $forum['name'], 'editors' => []];
                        // when, and by whom, its files last came (new or replaced: the list shows the newest)
                        $own['maps'][$entry['id']] = ($own['maps'][$entry['id']] ?? []) + ['editors' => []];
                        $own['maps'][$entry['id']]['uploaded'] = time();
                        $own['maps'][$entry['id']]['uploadedBy'] = $forum ? $forum['name'] : '';
                        $out[] = $entry;
                    }
                    return $out;
                });
            });
            rmtree($root);
            unset($_SESSION['analysis']);
            json_out(['ok' => true, 'added' => $added]);
        case 'ask':   // a member asks to replace a map that is not theirs
            if (!$forum) fail('Log in on the forum to ask.', 403);
            $id = (string)($in['id'] ?? '');
            $list = json_decode((string)@file_get_contents(MAPS . '/maps.json'), true);
            if (!in_array($id, array_column($list['maps'] ?? [], 'id'), true)) fail('No such map: ' . $id, 404);
            with_owners(function (&$own) use ($id, $forum, $in) {
                if (can_replace($own, $id)) fail('You can already replace that map.');
                $mine = 0;
                foreach ($own['requests'] as $r) {
                    if ((int)$r['user'] !== $forum['id']) continue;
                    if ($r['map'] === $id) fail('You have already asked.');
                    $mine++;
                }
                if ($mine >= 10) fail('You have 10 requests waiting: let those be answered first.');
                $own['requests'][] = ['map' => $id, 'user' => $forum['id'], 'name' => $forum['name'], 'at' => time(), 'note' => clean_text($in['note'] ?? '', 200)];
            });
            json_out(['ok' => true]);
        case 'requests':   // what this visitor can answer, what they asked, and who may replace their maps
            $list = json_decode((string)@file_get_contents(MAPS . '/maps.json'), true);
            $labels = array_column($list['maps'] ?? [], 'label', 'id');
            $own = with_owners(function (&$own) use ($labels) {
                // (a map deleted for good takes its records along)
                $own['requests'] = array_values(array_filter($own['requests'], function ($r) use ($labels) { return isset($labels[$r['map']]); }));
                return $own;
            });
            $out = ['incoming' => [], 'mine' => [], 'editors' => []];
            foreach ($own['requests'] as $r) {
                $r['label'] = (string)$labels[$r['map']];
                if (can_grant($own, $r['map'])) $out['incoming'][] = $r;
                elseif ((int)$r['user'] === $uid) $out['mine'][] = $r;
            }
            foreach ($own['maps'] as $id => $o) {
                if (!isset($labels[$id]) || !can_grant($own, (string)$id)) continue;
                foreach ($o['editors'] ?? [] as $user => $name) $out['editors'][] = ['map' => (string)$id, 'label' => (string)$labels[$id], 'user' => (int)$user, 'name' => (string)$name];
            }
            json_out($out);
        case 'decide':   // an admin or the map's owner answers a request
            $id = (string)($in['map'] ?? '');
            $user = (int)($in['user'] ?? 0);
            $grant = !empty($in['grant']);
            with_owners(function (&$own) use ($id, $user, $grant) {
                if (!can_grant($own, $id)) fail('That map is not yours to give out.', 403);
                $found = null;
                foreach ($own['requests'] as $i => $r) if ($r['map'] === $id && (int)$r['user'] === $user) $found = $i;
                if ($found === null) fail('That request is gone.', 404);
                $name = (string)$own['requests'][$found]['name'];
                array_splice($own['requests'], $found, 1);
                if ($grant) {
                    $own['maps'][$id] = ($own['maps'][$id] ?? []) + ['editors' => []];
                    $own['maps'][$id]['editors'][(string)$user] = $name;
                }
            });
            json_out(['ok' => true]);
        case 'revoke':   // ... or takes the permission back
            $id = (string)($in['map'] ?? '');
            $user = (string)(int)($in['user'] ?? 0);
            with_owners(function (&$own) use ($id, $user) {
                if (!can_grant($own, $id)) fail('That map is not yours to give out.', 403);
                unset($own['maps'][$id]['editors'][$user]);
            });
            json_out(['ok' => true]);
        case 'owner':   // an admin names a map's owners (forum members, comma-separated, the first one first), or nobody
            $id = (string)($in['id'] ?? '');
            $names = array_values(array_unique(array_filter(array_map(function ($n) { return clean_text($n, 60); }, explode(',', (string)($in['name'] ?? ''))), 'strlen')));
            if (count($names) > 10) fail('Up to 10 owners.');
            $members = [];
            foreach ($names as $name) {
                $member = forum_find($name);
                if (!$member) fail("There is no forum member called $name.", 404);
                $members[(string)$member['id']] = $member['name'];
            }
            with_owners(function (&$own) use ($id, $members) {
                $o = ($own['maps'][$id] ?? []) + ['editors' => []];
                unset($o['owner'], $o['ownerName'], $o['coowners']);
                foreach ($members as $user => $name) {
                    if (empty($o['owner'])) { $o['owner'] = (int)$user; $o['ownerName'] = $name; }
                    else $o['coowners'][$user] = $name;
                    unset($o['editors'][$user]);   // (an owner may replace it anyway)
                }
                $own['maps'][$id] = $o;
            });
            json_out(['ok' => true, 'owners' => forum_people($members, forum_lookup(array_keys($members)))]);
        default:
            fail('Unknown request.', 404);
    }
}

// ---------------------------------------------------------------- login and the page

$message = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
        $message = 'The form expired: try again.';
    } elseif (isset($_POST['logout'])) {
        $_SESSION = [];
        session_regenerate_id(true);
        header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
        exit;
    } elseif (isset($_POST['forum_login'])) {
        // a forum member's name and password, checked against the forum's own accounts: logged in here
        // (on this page only: the forum keeps its own login)
        $name = clean_text($_POST['username'] ?? '', 255);
        if (too_many_attempts(false, $name)) {
            $message = 'Too many tries: wait 15 minutes.';
        } else {
            $r = forum_password_login($name, (string)($_POST['password'] ?? ''));
            if (is_array($r)) {
                session_regenerate_id(true);
                unset($_SESSION['forum']);
                $_SESSION['forum_login'] = ['user' => $r, 'at' => time()];
                $_SESSION['csrf'] = $csrf = bin2hex(random_bytes(16));
                header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
                exit;
            }
            too_many_attempts(true, $name);
            sleep(1);
            $message = $r;
        }
    }
}
?><!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex">
  <title>GTA2 Web Maps Admin</title>
  <style>
    :root { color-scheme: dark; --bg: #0b0b0d; --panel: #141418; --line: #2a2a31; --fg: #e8e6e3; --muted: #9a978f; --accent: #e63946; --gold: #f5c518; }
    html, body { margin: 0; background: var(--bg); color: var(--fg); font: 14px/1.5 system-ui, -apple-system, "Segoe UI", sans-serif; }
    main { max-width: 72rem; margin: 0 auto; padding: 1.5rem 16px 3rem; box-sizing: border-box; }
    h1 { margin: 0 0 1rem; font-size: 1.5rem; }
    h2 { margin: 2rem 0 .6rem; font-size: 1.1rem; color: var(--gold); }
    a { color: var(--gold); }
    a.button { display: inline-block; padding: .45rem .9rem; border-radius: 6px; background: var(--accent); color: #fff; font-weight: 600; text-decoration: none; }
    .tag { font-size: .8rem; color: var(--muted); border: 1px solid var(--line); border-radius: 999px; padding: .05rem .5rem; white-space: nowrap; }
    .tag.new { color: var(--gold); border-color: var(--gold); }
    td.when { font-size: .8rem; color: var(--muted); white-space: nowrap; }
    td .owner { display: block; color: var(--muted); font-size: .75rem; }
    td .flag { color: #e0605a; font-size: .8em; }
    form.login { display: grid; grid-template-columns: 1fr 1fr auto; gap: .5rem; margin: 1rem 0; }
    @media (max-width: 34rem) { form.login { grid-template-columns: 1fr; } }
    td.id .pic { display: block; width: 72px; height: 72px; object-fit: contain; background: #000; border-radius: 3px; margin-bottom: .3rem; }
    #requests .req { display: flex; flex-wrap: wrap; gap: .5rem; align-items: center; padding: .35rem 0; border-bottom: 1px solid var(--line); }
    #requests .req:last-child { border-bottom: 0; }
    .muted { color: var(--muted); }
    .bar { display: flex; flex-wrap: wrap; gap: .5rem; align-items: center; }
    input, select, button, textarea { font: inherit; color: var(--fg); background: #16161a; border: 1px solid #444; border-radius: 6px; padding: .35rem .55rem; box-sizing: border-box; }
    button { cursor: pointer; border-color: #3a3a42; background: #2a2a31; }
    button.primary { background: var(--accent); border-color: var(--accent); color: #fff; font-weight: 600; }
    button.danger { border-color: #7a2a30; color: #ff9aa2; }
    button:disabled { opacity: .5; cursor: default; }
    .card { background: var(--panel); border: 1px solid var(--line); border-radius: 10px; padding: 1rem; }
    .msg { padding: .6rem .8rem; border-radius: 8px; background: #1d2027; border-left: 4px solid var(--gold); margin: .8rem 0; white-space: pre-wrap; }
    .msg.err { border-left-color: var(--accent); }
    table { width: 100%; border-collapse: collapse; }
    th, td { text-align: left; padding: .35rem .4rem; border-bottom: 1px solid var(--line); vertical-align: middle; }
    th { color: var(--muted); font-weight: 600; font-size: .85rem; }
    th button.sort { all: unset; cursor: pointer; color: inherit; font: inherit; }
    th button.sort:hover, th button.sort:focus-visible { color: var(--fg); text-decoration: underline; }
    th[aria-sort="ascending"], th[aria-sort="descending"] { color: var(--fg); }
    td input[type=text] { width: 100%; }
    td.id { color: var(--muted); font-size: .8rem; max-width: 9rem; overflow-wrap: anywhere; }
    tr.dirty td { background: #1b1a12; }
    td:last-child .bar { flex-wrap: nowrap; }
    .proposal { border: 1px solid var(--line); border-radius: 8px; padding: .7rem; margin: .5rem 0; display: grid; gap: .4rem; }
    .proposal .files { color: var(--muted); font-size: .85rem; overflow-wrap: anywhere; }
    .proposal .bad { color: #ff9aa2; }
    .grid2 { display: grid; grid-template-columns: 1fr 1fr; gap: .5rem; }
    progress { width: 100%; }
    @media (max-width: 760px) {
      table, thead, tbody, tr, th, td { display: block; }
      thead { display: none; }
      tr { border: 1px solid var(--line); border-radius: 8px; margin: .5rem 0; padding: .4rem; }
      td { border: 0; padding: .2rem; }
      .grid2 { grid-template-columns: 1fr; }
    }
  </style>
</head>
<body>
<main>
  <h1>GTA2 Web maps</h1>
<?php
$forumOn = forum_db() !== null;
$forumUrl = rtrim((string)((forum_settings() ?? [])['url'] ?? '../forum/'), '/') . '/';
if (!$loggedIn): ?>
  <div class="bar"><a href="./">← GTA2 Web</a></div>
  <?php if ($forumOn): ?>
  <div class="card" style="max-width: 34rem">
    <p style="margin-top: 0">Add your maps to GTA2 Web, and update the ones you have added, with your forum account.
      Anyone can look through the maps below and test them.</p>
    <form method="post" class="login">
      <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
      <input type="text" name="username" placeholder="Forum name" aria-label="Forum name" autocomplete="username" required
        value="<?= h(clean_text($_POST['username'] ?? '', 255)) ?>">
      <input type="password" name="password" placeholder="Forum password" aria-label="Forum password" autocomplete="current-password" required>
      <button type="submit" name="forum_login" value="1" class="primary">Log in</button>
    </form>
    <p class="muted" style="margin-bottom: 0">Already logged in on the forum? <a href="">Reload this page</a>.
      Or <a href="<?= h($forumUrl . 'ucp.php?mode=login') ?>" target="_blank" rel="noopener">log in on the forum</a> (a new tab), then reload this page.
      No account yet? <a href="<?= h($forumUrl . 'ucp.php?mode=register') ?>" target="_blank" rel="noopener">Register on the forum</a>.</p>
  </div>
  <?php else: ?>
  <p class="muted">Logging in needs the forum, and it can't be reached just now: the maps below can still be looked at and tested.</p>
  <?php endif; ?>
  <?php if ($message): ?><p class="msg err"><?= h($message) ?></p><?php endif; ?>
  <?php if (!$secure && $forumOn): ?><p class="msg">This page is not on https: the password travels unencrypted.</p><?php endif; ?>
<?php else: ?>
  <div class="bar">
    <a href="./">← GTA2 Web</a>
    <span style="flex: 1"></span>
    <span class="muted">Logged in as <?= h($forum['name']) . ($isAdmin ? ' (admin)' : '') ?></span>
    <?php if ($isAdmin): ?><a href="?api=download">Download maps.json</a><?php endif; ?>
    <?php if (!empty($_SESSION['forum_login'])): ?>
    <form method="post"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><button name="logout" value="1">Log out</button></form>
    <?php elseif ($forum): ?><a href="<?= h($forumUrl) ?>">Forum</a><?php endif; ?>
  </div>
  <?php if ($isAdmin): ?>
  <p class="muted">Changes go live at once. Keep a copy of maps.json with the site's source (Download, above),
    or the next full upload of the site puts the old list back. Each change saves a backup in maps/.backups/,
    and deleted maps go to the recycle bin.</p>
  <?php else: ?>
  <p class="muted">Add your maps here: they go live at once, and they are yours to edit, replace with a new version or
    delete. To replace a map someone else added, ask for it in the list below: an admin or one of the map's owners answers.</p>
  <?php endif; ?>
<?php endif; ?>
  <div id="msg"></div>

  <div<?= $loggedIn ? '' : ' hidden' ?>>
  <h2>Add maps</h2>
  <div class="card">
    <p>Choose a map's folder (with its .mmp, .gmp, .scr and so on, sub-folders included), or the files
      themselves, or a .zip<span id="nozip" hidden> (this server's PHP can't open .zip files: unpack it first)</span>,
      .7z, .rar or .tar (unpacked in your browser; password-protected ones can't be opened).
      A map can bring its own vocals and music: .wav files (16-bit PCM or IMA ADPCM) named like the game's,
      such as wasted.wav or 1.wav. Any it leaves out stay the game's own.
      To update a listed map<?= $isAdmin ? '' : ' of yours' ?>, upload its new files and pick "Replace" for it: it keeps its id, so links and
      favourites still find it<?= $isAdmin ? ', and the old version goes to the recycle bin' : '' ?>.</p>
    <div class="bar">
      <label><button type="button" id="pick-folder">Choose a folder…</button></label>
      <label><button type="button" id="pick-files">Choose files or an archive…</button></label>
      <input type="file" id="folder" webkitdirectory multiple hidden>
      <input type="file" id="files" multiple accept=".zip,.7z,.rar,.tar,.tgz,.gz,.mmp,.gmp,.sty,.scr,.gxt,.gci,.raw,.sdt,.wav" hidden>
    </div>
    <p id="upload-state" class="muted"></p>
    <progress id="upload-progress" value="0" max="1" hidden></progress>
    <div id="proposals"></div>
    <div class="bar"><button type="button" id="add" class="primary" hidden>Add or replace the ticked maps</button></div>
  </div>
  </div>

  <div id="requests-box" hidden>
    <h2>Requests and permissions</h2>
    <div class="card" id="requests"></div>
  </div>

  <div<?= $isAdmin ? '' : ' hidden' ?>>
  <h2>Recycle bin <span id="trash-count" class="muted"></span></h2>
  <div class="card">
    <p class="muted" style="margin-top: 0">Deleted maps wait here with their files until you restore them or empty the bin.</p>
    <table>
      <thead><tr><th>Name</th><th>Authors</th><th>Deleted</th><th></th></tr></thead>
      <tbody id="trash-rows"></tbody>
    </table>
    <div class="bar" style="margin-top: .6rem"><button type="button" id="empty-trash" class="danger" hidden>Empty the recycle bin</button></div>
  </div>
  </div>

  <h2>Maps <span id="count" class="muted"></span></h2>
  <div class="bar" style="margin-bottom: .6rem">
    <input type="search" id="filter" placeholder="Search names, authors, ids" style="flex: 1; min-width: 12rem">
  </div>
  <table>
    <thead><tr><th data-sort="id">Id</th><th data-sort="label">Name</th><th data-sort="author">Authors</th><th data-sort="category">Group</th><th>Lighting</th><th data-sort="owners">Owners</th><th data-sort="uploaded">Updated</th><th></th></tr></thead>
    <tbody id="rows"></tbody>
  </table>
<script>
const CSRF = <?= json_encode($csrf) ?>;
const FORUM = <?= json_encode($forumUrl) ?>;
const $ = (id) => document.getElementById(id);
const el = (tag, props = {}, ...kids) => { const e = Object.assign(document.createElement(tag), props); e.append(...kids); return e; };
const say = (text, err = false) => { $('msg').replaceChildren(el('p', { className: 'msg' + (err ? ' err' : ''), textContent: text })); };

async function api(name, body, isForm = false) {
  const opts = body === undefined ? {} : { method: 'POST', headers: { 'X-CSRF-Token': CSRF }, body };
  if (body !== undefined && !isForm) { opts.headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify(body); }
  const res = await fetch('?api=' + name, opts);
  let data = {};
  try { data = await res.json(); } catch { data = { error: 'The server answered ' + res.status + '.' }; }
  if (!res.ok || data.error) throw new Error(data.error || ('The server answered ' + res.status + '.'));
  return data;
}

// ---- the list
// owners and the people they let replace a map: [{id, name, state}], each linked to their forum profile
const names = (list) => (list || []).map((p) => p.name);
const STATE = {
  inactive: ['not active', 'This forum account is not activated (or is a bot)'],
  banned: ['banned', 'This forum account is banned'],
  gone: ['not on the forum', 'There is no forum account with this id any more'],
  unknown: ['', 'The forum could not be checked just now'],
};
function people(list, what = '') {
  const out = [];
  list.forEach((p, i) => {
    if (i) out.push(', ');
    const [flag, why] = STATE[p.state] || ['', ''];
    const link = el('a', { href: `${FORUM}memberlist.php?mode=viewprofile&u=${p.id}`, target: '_blank', rel: 'noopener', textContent: p.name || `#${p.id}`,
      title: [what, why || 'On the forum: open their profile'].filter(Boolean).join('. ') });
    out.push(link);
    if (flag) out.push(el('span', { className: 'flag', textContent: ` (${flag})`, title: why }));
  });
  return out;
}
let maps = [];
let me = { name: '', admin: false, member: false };
// this browser's last visit (the New tags count from it; saved anew each visit)
let lastVisit = 0;
try { lastVisit = Number(localStorage.getItem('gta2web-maps-visit')) || 0; localStorage.setItem('gta2web-maps-visit', String(Math.floor(Date.now() / 1000))); } catch { /* (no storage: no New tags) */ }
/** "5 minutes ago", "3 days ago", or the date for anything older than a month. */
function ago(t) {
  const s = Date.now() / 1000 - t;
  if (s < 60) return 'just now';
  for (const [n, unit] of [[3600, 'minute'], [86400, 'hour'], [86400 * 31, 'day']]) {
    if (s < n) { const v = Math.floor(s / (n === 3600 ? 60 : n === 86400 ? 3600 : 86400)); return `${v} ${unit}${v === 1 ? '' : 's'} ago`; }
  }
  return new Date(t * 1000).toLocaleDateString();
}
function row(m) {
  // the map on its own, in a new tab (the main page's ?testmap)
  const test = el('a', { href: './?testmap=' + encodeURIComponent(m.id), target: '_blank', rel: 'noopener', textContent: 'Test', title: 'Play this map alone in a new tab' });
  // the map seen from above (mappreview.php), drawn when its row first scrolls into view; the full size in a new tab
  const pic = el('img', { className: 'pic', src: 'mappreview.php?id=' + encodeURIComponent(m.id), alt: '', loading: 'lazy', width: 72, height: 72 });
  const picLink = el('a', { href: pic.src, target: '_blank', rel: 'noopener', title: 'The map seen from above' }, pic);
  pic.addEventListener('error', () => picLink.remove());
  const idCell = el('td', { className: 'id' }, picLink, document.createTextNode(m.id));
  // the owner column: who the map belongs to, and who else may replace it
  const ownerCell = el('td', {});
  const showOwner = () => {
    const owners = m._owners || [], editors = m._editors || [];
    ownerCell.replaceChildren(...(owners.length ? people(owners) : [el('span', { className: 'muted', textContent: '—', title: 'Nobody owns this map: only admins can change it' })]));
    if (editors.length) ownerCell.append(el('span', { className: 'owner' }, 'also: ', ...people(editors, 'May also replace it')));
  };
  showOwner();
  // (with the flags: search "not on the forum" or "banned" to find those)
  const who = (list) => (list || []).map((p) => `${p.name} ${(STATE[p.state] || [''])[0]}`).join(' ');
  // when its files last came, marked New when that was after this browser's last visit (and not by this visitor)
  const fresh = m._uploaded > lastVisit && lastVisit > 0 && (!m._uploadedBy || m._uploadedBy !== me.name);
  const when = m._uploaded ? new Date(m._uploaded * 1000) : null;
  const updatedCell = el('td', { className: 'when', title: when ? when.toLocaleString() + (m._uploadedBy ? ` by ${m._uploadedBy}` : '') : '' },
    when ? ago(m._uploaded) : el('span', { className: 'muted', textContent: '—' }),
    ...(fresh ? [' ', el('span', { className: 'tag new', textContent: 'New', title: 'Uploaded since your last visit' })] : []));
  const search = () => `${m.id} ${m.label} ${m.author || ''} ${who(m._owners)} ${who(m._editors)}${fresh ? ' new' : ''}`.toLowerCase();
  if (!m._edit) {
    // someone else's map: as it is, and a way to ask for it
    const actions = el('div', { className: 'bar' }, test);
    if (m._can) actions.append(el('span', { className: 'tag', textContent: 'You can replace it', title: 'Upload its new files above and pick Replace' }));
    else if (m._asked) actions.append(el('span', { className: 'tag', textContent: 'Asked' }));
    else if (me.member) {
      const ask = el('button', { type: 'button', textContent: 'Ask to replace', title: 'An admin or one of the map\'s owners answers' });
      ask.addEventListener('click', async () => {
        const note = prompt(`Ask to replace "${m.label}"? You can add a note for the admins and its owners:`, '');
        if (note === null) return;
        ask.disabled = true;
        try {
          await api('ask', { id: m.id, note });
          m._asked = true;
          ask.replaceWith(el('span', { className: 'tag', textContent: 'Asked' }));
          say(`Asked to replace ${m.label}. You can replace it once an admin or one of its owners agrees.`);
          loadRequests();
        } catch (e) { ask.disabled = false; say(e.message, true); }
      });
      actions.append(ask);
    }
    const tr = el('tr', {}, idCell, el('td', { textContent: m.label || '' }), el('td', { textContent: m.author || '' }),
      el('td', { textContent: m.category === 'racing' ? 'Racing' : 'Maps' }), el('td', { textContent: m.lighting ? m.lighting[0].toUpperCase() + m.lighting.slice(1) : 'Host picks' }),
      ownerCell, updatedCell, el('td', {}, actions));
    tr.dataset.search = search();
    return tr;
  }
  const label = el('input', { type: 'text', value: m.label || '', maxLength: 80 });
  const author = el('input', { type: 'text', value: m.author || '', maxLength: 120, placeholder: 'unknown' });
  const group = el('select', {}, el('option', { value: '', textContent: 'Maps' }), el('option', { value: 'racing', textContent: 'Racing' }));
  group.value = m.category === 'racing' ? 'racing' : '';
  const light = el('select', {}, el('option', { value: '', textContent: 'Host picks' }), el('option', { value: 'dusk', textContent: 'Dusk' }), el('option', { value: 'noon', textContent: 'Noon' }));
  light.value = m.lighting || '';
  const save = el('button', { type: 'button', textContent: 'Save', disabled: true });
  const del = el('button', { type: 'button', textContent: 'Delete', className: 'danger' });
  const actions = el('div', { className: 'bar' }, test, save, del);
  if (me.admin) {
    const owner = el('button', { type: 'button', textContent: 'Owners…', title: 'The forum members this map belongs to' });
    owner.addEventListener('click', async () => {
      const name = prompt(`The forum members who own "${m.label}", separated by commas (empty for nobody):`, names(m._owners).join(', '));
      if (name === null) return;
      try {
        const r = await api('owner', { id: m.id, name });
        m._owners = r.owners;
        m._editors = (m._editors || []).filter((e) => !r.owners.some((o) => o.id === e.id));
        showOwner();
        tr.dataset.search = search();
        say(r.owners.length ? `${m.label} now belongs to ${names(r.owners).join(', ')}.` : `${m.label} has no owner now.`);
        loadRequests();
      } catch (e) { say(e.message, true); }
    });
    actions.append(owner);
  }
  const tr = el('tr', {}, idCell, el('td', {}, label), el('td', {}, author), el('td', {}, group), el('td', {}, light), ownerCell, updatedCell, el('td', {}, actions));
  tr.dataset.search = search();
  const dirty = () => { tr.classList.add('dirty'); save.disabled = false; };
  for (const i of [label, author]) i.addEventListener('input', dirty);
  for (const s of [group, light]) s.addEventListener('change', dirty);
  save.addEventListener('click', async () => {
    save.disabled = true;
    try {
      const r = await api('update', { id: m.id, label: label.value, author: author.value, category: group.value, lighting: light.value });
      for (const k of ['label', 'author', 'category', 'lighting']) { if (k in r.map) m[k] = r.map[k]; else delete m[k]; }
      tr.classList.remove('dirty');
      tr.dataset.search = search();
      say(`Saved ${m.label}.`);
    } catch (e) { save.disabled = false; say(e.message, true); }
  });
  del.addEventListener('click', async () => {
    if (!confirm(me.admin ? `Delete "${m.label}"? It goes to the recycle bin, where you can restore it.` : `Delete "${m.label}"? Only an admin can bring it back.`)) return;
    try {
      const r = await api('delete', { id: m.id });
      tr.remove();
      maps = maps.filter((x) => x !== m);
      $('count').textContent = `(${maps.length})`;
      say(me.admin ? `Moved ${r.label} to the recycle bin` + (r.folder ? ', with its files.' : ' (its folder is shared with another map, so it stays where it is).') : `Deleted ${r.label}.`);
      if (me.admin) loadTrash();
      loadRequests();
    } catch (e) { say(e.message, true); }
  });
  return tr;
}
async function loadList() {
  const data = await api('list');
  me = data.me;
  // this visitor's own maps first
  maps = [...data.maps.filter((m) => m._mine), ...data.maps.filter((m) => !m._mine)];
  $('nozip').hidden = data.zip;
  $('rows').replaceChildren(...maps.map((m, i) => Object.assign(row(m), { _m: m, _at: i })));
  $('count').textContent = `(${maps.length})`;
  sortRows();
  filter();
}

// ---- sorting: click Name, Authors, Group or Owners (again for the other way, a third time for the usual order)
const SORTS = {
  id: (m) => m.id || '',
  uploaded: (m) => m._uploaded || 0,   // (newest first on the first click)
  label: (m) => m.label || '',
  author: (m) => m.author || '',
  category: (m) => (m.category === 'racing' ? 'Racing' : 'Maps'),
  owners: (m) => names(m._owners).join(', '),
};
let sort = { key: '', dir: 1 };
try { const s = JSON.parse(localStorage.getItem('gta2web-maps-sort') || 'null'); if (s && SORTS[s.key]) sort = s; } catch { /* (no storage: the usual order) */ }
function sortRows() {
  const rows = [...$('rows').children];
  const get = SORTS[sort.key];
  rows.sort((a, b) => {
    if (!get) return a._at - b._at;   // the usual order: this visitor's maps first, then as listed
    const x = get(a._m), y = get(b._m);
    if (!x !== !y) return x ? -1 : 1;   // (empty ones last, either way)
    const c = typeof x === 'number' ? x - y : x.localeCompare(y, undefined, { sensitivity: 'base', numeric: true });
    return sort.dir * c || a._at - b._at;
  });
  $('rows').append(...rows);
  for (const th of document.querySelectorAll('th[data-sort]')) {
    const on = th.dataset.sort === sort.key;
    th.setAttribute('aria-sort', on ? (sort.dir > 0 ? 'ascending' : 'descending') : 'none');
    th.querySelector('.arrow').textContent = on ? (sort.dir > 0 ? ' ▲' : ' ▼') : '';
  }
}
for (const th of document.querySelectorAll('th[data-sort]')) {
  const button = el('button', { type: 'button', className: 'sort', title: 'Sort by this' }, th.textContent, el('span', { className: 'arrow' }));
  th.replaceChildren(button);
  button.addEventListener('click', () => {
    const key = th.dataset.sort;
    const first = key === 'uploaded' ? -1 : 1;   // (dates: newest first)
    sort = sort.key !== key ? { key, dir: first } : sort.dir === first ? { key, dir: -first } : { key: '', dir: 1 };
    try { localStorage.setItem('gta2web-maps-sort', JSON.stringify(sort)); } catch { /* (fine without) */ }
    sortRows();
  });
}
function filter() {
  const words = $('filter').value.toLowerCase().split(/\s+/).filter(Boolean);
  for (const tr of $('rows').children) tr.hidden = !words.every((w) => tr.dataset.search.includes(w));
}
$('filter').addEventListener('input', filter);

// ---- adding maps
$('pick-folder').addEventListener('click', () => $('folder').click());
$('pick-files').addEventListener('click', () => $('files').click());
$('folder').addEventListener('change', () => upload([...$('folder').files]));
$('files').addEventListener('change', () => upload([...$('files').files]));
const WANTED = /\.(mmp|gmp|sty|scr|gxt|gci|raw|sdt|wav|zip)$/i;
// archives the server can't open, unpacked here (vendor/libarchive: loaded the first time one is picked)
const ARCHIVE = /\.(7z|rar|tar|tgz|tar\.gz|tar\.bz2|tbz2?|tar\.xz|txz)$/i;
const CHUNK = 1024 * 1024;
let proposals = [];
let libarchive = null;

/** The map files in a .7z, .rar or .tar: [{file, path}] under "<archive name>_7z/" (like the server's _zip folders). */
async function unpack(archive, base) {
  libarchive = libarchive || import('./vendor/libarchive/libarchive.js');
  const { Archive } = await libarchive;
  $('upload-state').textContent = `Unpacking ${archive.name}…`;
  const a = await Archive.open(archive);
  try {
    if (await a.hasEncryptedData()) throw new Error(`${archive.name} is password-protected: unpack it yourself first.`);
    const folder = `${base}${archive.name.replace(ARCHIVE, '')}_${archive.name.match(ARCHIVE)[1].split('.')[0].toLowerCase()}/`;
    // (extractFiles's callback never runs in this version: the list afterwards holds the unpacked files)
    await a.extractFiles();
    return (await a.getFilesArray()).filter((e) => e.file instanceof File && WANTED.test(e.file.name))
      .map((e) => ({ file: e.file, path: folder + e.path + e.file.name }));
  } catch (e) {
    throw new Error(/password|encrypt/i.test(e.message) ? e.message : `Could not unpack ${archive.name}: ${e.message || 'not a readable archive'}.`);
  } finally {
    try { await a.close(); } catch { /* (gone already) */ }
  }
}

async function upload(list) {
  $('upload-progress').hidden = true;
  $('proposals').replaceChildren();
  $('add').hidden = true;
  let files = [];
  const empty = [];   // (archives with no map files in them)
  try {
    for (const f of list) {
      const path = f.webkitRelativePath || f.name;
      if (ARCHIVE.test(f.name)) {
        const inside = await unpack(f, path.slice(0, path.length - f.name.length));
        if (!inside.length) empty.push(f.name);
        files.push(...inside);
      } else if (WANTED.test(f.name)) files.push({ file: f, path });
    }
  } catch (e) {
    say(e.message, true);
    $('upload-state').textContent = '';
    return;
  }
  if (!files.length) {
    say(empty.length ? `No map files in ${empty.join(', ')} (or ${empty.length === 1 ? 'it is not an archive' : 'those are not archives'} this page can read).` : 'None of those are map files.', true);
    $('upload-state').textContent = '';
    return;
  }
  const total = files.reduce((n, x) => n + x.file.size, 0);
  let sent = 0;
  $('upload-progress').hidden = false;
  try {
    await api('upload-start', {});
    for (const { file: f, path } of files) {
      for (let at = 0; at < f.size || (at === 0 && f.size === 0); at += CHUNK) {
        const form = new FormData();
        form.append('path', path);
        form.append('offset', String(at));
        form.append('data', f.slice(at, at + CHUNK), 'piece');
        await api('chunk', form, true);
        sent += Math.min(CHUNK, f.size - at);
        $('upload-state').textContent = `Uploading ${path}… ${Math.round(sent / 1048576 * 10) / 10} of ${Math.round(total / 1048576 * 10) / 10} MB`;
        $('upload-progress').value = total ? sent / total : 1;
        if (f.size === 0) break;
      }
    }
    $('upload-state').textContent = 'Reading the maps…';
    const r = await api('analyse', {});
    proposals = r.maps;
    showProposals(r.notes);
  } catch (e) {
    say(e.message, true);
    $('upload-state').textContent = '';
  }
  $('upload-progress').hidden = true;
}

function showProposals(notes) {
  $('upload-state').textContent = proposals.length ? `Found ${proposals.length} map${proposals.length === 1 ? '' : 's'}. Check the details, then add them.` : 'No maps found: a map needs its .mmp file.';
  // a map of the same name: a new version of it, unless the admin picks otherwise
  const byName = new Map(maps.map((m) => [m.label.toLowerCase(), m]));
  const sorted = maps.filter((m) => m._can).sort((a, b) => a.label.localeCompare(b.label, undefined, { sensitivity: 'base', numeric: true }));
  $('proposals').replaceChildren(...notes.map((n) => el('p', { className: 'msg err', textContent: n })), ...proposals.map((p) => {
    const same = byName.get(p.label.toLowerCase());
    const tick = el('input', { type: 'checkbox', checked: !p.problems.length && (!same || same._can), disabled: !!p.problems.length });
    const replace = el('select', { title: 'Replace: the listed map gets these files and keeps its id and place; its old version goes to the recycle bin.' },
      el('option', { value: '', textContent: 'Add as a new map' }),
      ...sorted.map((m) => el('option', { value: m.id, textContent: `Replace ${m.label}${m.author ? ` (${m.author})` : ''}` })));
    replace.value = same && same._can ? same.id : '';
    const label = el('input', { type: 'text', value: p.label, maxLength: 80 });
    // the author: the .mmp's Author=, else the author of the map it replaces, else this account's name
    // (until typed over here; the author can be someone else than the map's owner)
    const author = el('input', { type: 'text', maxLength: 120, placeholder: 'unknown' });
    let authorTyped = false;
    const fillAuthor = () => {
      if (authorTyped) return;
      const target = maps.find((x) => x.id === replace.value);
      author.value = p.author || (target && target.author) || me.name || '';
    };
    author.addEventListener('input', () => { authorTyped = true; });
    fillAuthor();
    const light = el('select', {}, el('option', { value: '', textContent: 'Host picks' }), el('option', { value: 'dusk', textContent: 'Dusk' }), el('option', { value: 'noon', textContent: 'Noon' }));
    light.value = p.lighting;
    const racing = el('input', { type: 'checkbox', checked: p.racing });
    const counts = Object.keys(p.scrs).filter((k) => k !== '0');
    const files = [p.gmp || `${p.gmpName} (the game's own)`, p.styStock ? `${p.sty} (the game's own)` : p.sty, ...Object.values(p.scrs), p.gxt, p.gci, ...p.sounds, ...Object.keys(p.audio), ...(p.missions.length ? [`${p.missions.length} mission scripts`] : [])].filter(Boolean);
    const box = el('div', { className: 'proposal' },
      el('label', { className: 'bar' }, tick, el('strong', { textContent: p.label }),
        el('span', { className: 'muted', textContent: (counts.length ? ` · ${counts.join(', ')} players` : '') + (p.version ? ` · made for GTA2 ${p.version}` : '') + (same ? (same._can ? ' · a map of this name is already listed' : ' · a map of this name is already listed, and it is not yours: it will be added as a new map (ask in the list below to replace that one)') : '') })),
      el('div', { className: 'grid2' }, label, author),
      el('div', { className: 'bar' }, replace),
      el('div', { className: 'bar' }, el('span', { className: 'muted', textContent: 'Lighting' }), light, el('label', { className: 'bar' }, racing, el('span', { textContent: 'Racing' }))),
      el('div', { className: 'files', textContent: 'Files: ' + files.join(', ') }),
      ...(p.skipped.length ? [el('div', { className: 'muted', textContent: 'Left out: ' + p.skipped.join(', ') })] : []),
      ...(p.problems.length ? [el('div', { className: 'bad', textContent: 'Can\'t be added: ' + p.problems.join('; ') })] : []));
    // replacing: the listed map's own group comes along unless changed here
    replace.addEventListener('change', () => { const m = maps.find((x) => x.id === replace.value); if (m) racing.checked = m.category === 'racing'; fillAuthor(); });
    if (same && same._can) racing.checked = racing.checked || same.category === 'racing';
    box.read = () => (tick.checked ? { key: p.key, label: label.value, author: author.value, lighting: light.value, racing: racing.checked, replace: replace.value } : null);
    return box;
  }));
  $('add').hidden = !proposals.some((p) => !p.problems.length);
}

$('add').addEventListener('click', async () => {
  const chosen = [...$('proposals').querySelectorAll('.proposal')].map((b) => b.read()).filter(Boolean);
  if (!chosen.length) { say('Tick at least one map.', true); return; }
  const twice = chosen.map((c) => c.replace).filter((r, i, all) => r && all.indexOf(r) !== i);
  if (twice.length) { say('Two of the ticked maps would replace the same listed map: pick one.', true); return; }
  const replacing = chosen.filter((c) => c.replace).map((c) => (maps.find((m) => m.id === c.replace) || {}).label);
  if (replacing.length && !confirm(`Replace ${replacing.join(', ')}?` + (me.admin ? ` The old version${replacing.length === 1 ? ' goes' : 's go'} to the recycle bin.` : ' Only an admin can bring the old version back.'))) return;
  $('add').disabled = true;
  $('upload-state').textContent = 'Adding…';
  try {
    const r = await api('add', { maps: chosen });
    const added = r.added.filter((m) => !m.replaced).map((m) => m.label);
    const replaced = r.added.filter((m) => m.replaced).map((m) => m.label);
    say([added.length ? `Added ${added.join(', ')}.` : '', replaced.length ? `Replaced ${replaced.join(', ')}` + (me.admin ? ` (the old version${replaced.length === 1 ? ' is' : 's are'} in the recycle bin).` : '.') : ''].filter(Boolean).join(' '));
    if (me.admin) loadTrash();
    $('proposals').replaceChildren();
    $('add').hidden = true;
    $('upload-state').textContent = '';
    await loadList();
  } catch (e) { say(e.message, true); $('upload-state').textContent = ''; }
  $('add').disabled = false;
});

// ---- the recycle bin
async function loadTrash() {
  const { items } = await api('trash');
  $('trash-count').textContent = `(${items.length})`;
  $('empty-trash').hidden = !items.length;
  $('trash-rows').replaceChildren(...(items.length ? items.map((t) => {
    const restore = el('button', { type: 'button', textContent: 'Restore', className: 'primary' });
    const purge = el('button', { type: 'button', textContent: 'Delete forever', className: 'danger' });
    restore.addEventListener('click', async () => {
      restore.disabled = true;
      try {
        const r = await api('restore', { key: t.key });
        say(`Restored ${r.map.label}` + (r.map.id !== t.id ? ` (as ${r.map.id}: its old id is taken now).` : '.'));
        await Promise.all([loadList(), loadTrash()]);
      } catch (e) { restore.disabled = false; say(e.message, true); }
    });
    purge.addEventListener('click', async () => {
      if (!confirm(`Delete "${t.label}" for good? This can't be undone.`)) return;
      try { await api('purge', { key: t.key }); say(`Deleted ${t.label} for good.`); loadTrash(); } catch (e) { say(e.message, true); }
    });
    return el('tr', {}, el('td', { textContent: t.label + (t.replaced ? ' (old version)' : '') }), el('td', { textContent: t.author || '—' }),
      el('td', { textContent: new Date(t.deletedAt * 1000).toLocaleString() }), el('td', {}, el('div', { className: 'bar' }, restore, purge)));
  }) : [el('tr', {}, el('td', { colSpan: 4, className: 'muted', textContent: 'Empty.' }))]));
}
$('empty-trash').addEventListener('click', async () => {
  if (!confirm('Delete everything in the recycle bin for good? This can\'t be undone.')) return;
  try { await api('empty', {}); say('Emptied the recycle bin.'); loadTrash(); } catch (e) { say(e.message, true); }
});

// ---- requests to replace maps, and who has been let
async function loadRequests() {
  const r = await api('requests');
  const when = (at) => new Date(at * 1000).toLocaleDateString();
  const line = (text, ...buttons) => el('div', { className: 'req' }, el('span', { style: 'flex: 1; min-width: 12rem', textContent: text }), ...buttons);
  const act = (label, cls, fn) => {
    const b = el('button', { type: 'button', textContent: label, className: cls });
    b.addEventListener('click', async () => {
      b.disabled = true;
      try { await fn(); await Promise.all([loadRequests(), loadList()]); } catch (e) { b.disabled = false; say(e.message, true); }
    });
    return b;
  };
  const rows = [
    ...r.incoming.map((q) => line(`${q.name} asks to replace ${q.label}` + (q.note ? `: “${q.note}”` : '') + ` (${when(q.at)})`,
      act('Allow', 'primary', async () => { await api('decide', { map: q.map, user: q.user, grant: true }); say(`${q.name} can now replace ${q.label}.`); }),
      act('Refuse', '', async () => { await api('decide', { map: q.map, user: q.user, grant: false }); say(`Refused ${q.name}'s request for ${q.label}.`); }))),
    ...r.editors.map((q) => line(`${q.name} can replace ${q.label}`,
      act('Take back', 'danger', async () => { await api('revoke', { map: q.map, user: q.user }); say(`${q.name} can no longer replace ${q.label}.`); }))),
    ...r.mine.map((q) => line(`You asked to replace ${q.label} (${when(q.at)}): waiting for an answer`)),
  ];
  $('requests').replaceChildren(...rows);
  $('requests-box').hidden = !rows.length;
}

loadList().catch((e) => say(e.message, true));
if (<?= json_encode((bool)$loggedIn) ?>) loadRequests().catch((e) => say(e.message, true));
if (<?= json_encode($isAdmin) ?>) loadTrash().catch((e) => say(e.message, true));
</script>
</main>
</body>
</html>
