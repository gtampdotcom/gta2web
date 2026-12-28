<?php
// Who a visitor is on the forum (the phpBB forum next to this site), for maps.php (who may change
// maps) and board.php (names in the lobby's chatroom). Included by those; nothing to see by itself.
// Settings: admin-config.php (see maps.php).

declare(strict_types=1);

/** The session of this site's own pages: a forum name and password typed on maps.php are remembered in it. */
function site_session(array $options = []): void {
    $secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    session_name('gta2webadmin');
    session_set_cookie_params(['lifetime' => 0, 'path' => dirname($_SERVER['SCRIPT_NAME']) ?: '/', 'secure' => $secure,
        'httponly' => true, 'samesite' => 'Strict']);
    session_start($options);
}

/** The forum's address, ending in a slash. */
function forum_url(): string {
    return rtrim((string)((forum_settings() ?? [])['url'] ?? '../forum/'), '/') . '/';
}

// ---------------------------------------------------------------- forum accounts (phpBB 3)

function forum_settings(): ?array {
    static $config = false;
    if ($config === false) $config = is_file(__DIR__ . '/admin-config.php') ? (include __DIR__ . '/admin-config.php') : null;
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
 * The forum clears away old sessions: a "Remember me" login then only has its key left, from which
 * the forum starts a new session at the next visit. That key counts here too (forum_key_row).
 */
function forum_cookie_user(): ?array {
    $db = forum_db();
    if (!$db) return null;
    [$pdo, $pre] = $db;
    try {
        $cfg = [];
        foreach ($pdo->query("SELECT config_name, config_value FROM {$pre}config WHERE config_name IN ('cookie_name', 'session_length', 'max_autologin_time', 'browser_check', 'allow_autologin')") as $r) {
            $cfg[$r['config_name']] = $r['config_value'];
        }
        $name = (string)($cfg['cookie_name'] ?? '');
        $sid = (string)($_COOKIE[$name . '_sid'] ?? '');
        $uid = (int)($_COOKIE[$name . '_u'] ?? 0);
        $key = (string)($_COOKIE[$name . '_k'] ?? '');
        if (!preg_match('/^[a-f0-9]{32}$/', $sid)) $sid = '';
        if (!preg_match('/^[A-Za-z0-9]{8,64}$/', $key) || ($cfg['allow_autologin'] ?? '1') === '0') $key = '';
        if ($name === '' || $uid <= 1 || ($sid === '' && $key === '')) return null;
        $cached = $_SESSION['forum'] ?? null;
        if (is_array($cached) && $cached['sid'] === $sid && ($cached['key'] ?? '') === md5($key) && $cached['uid'] === $uid && time() - $cached['at'] < 60) return $cached['user'];
        unset($_SESSION['forum']);
        $r = ($sid !== '' ? forum_session_row($pdo, $pre, $cfg, $sid, $uid) : null)
            ?? ($key !== '' ? forum_key_row($pdo, $pre, $cfg, $key, $uid) : null);
        $user = $r ? forum_member($pdo, $pre, $r) : null;
        if (!$user) return null;
        $_SESSION['forum'] = ['sid' => $sid, 'key' => md5($key), 'uid' => $uid, 'at' => time(), 'user' => $user];
        return $user;
    } catch (Throwable $e) {
        error_log('gta2web admin: forum login: ' . $e->getMessage());
        return null;
    }
}

/** The account of a forum session that is still good, or null. */
function forum_session_row($pdo, string $pre, array $cfg, string $sid, int $uid): ?array {
    $q = $pdo->prepare("SELECT s.session_time, s.session_autologin, s.session_browser, u.user_id, u.username, u.user_type
        FROM {$pre}sessions s JOIN {$pre}users u ON u.user_id = s.session_user_id WHERE s.session_id = ? AND s.session_user_id = ?");
    $q->execute([$sid, $uid]);
    $r = $q->fetch(PDO::FETCH_ASSOC);
    if (!$r) return null;
    $days = (int)($cfg['max_autologin_time'] ?? 0);
    $life = (int)$r['session_autologin'] ? ($days > 0 ? $days * 86400 : PHP_INT_MAX) : (int)($cfg['session_length'] ?? 3600) + 60;
    if ($life !== PHP_INT_MAX && (int)$r['session_time'] < time() - $life) return null;
    if (($cfg['browser_check'] ?? '1') !== '0'
        && strtolower(substr(trim((string)$r['session_browser']), 0, 149)) !== strtolower(substr(trim((string)($_SERVER['HTTP_USER_AGENT'] ?? '')), 0, 149))) return null;
    return $r;
}

/**
 * The account of a "Remember me" key (the forum keeps its MD5, and drops it on logging out), or null.
 * Only looked at: the forum renews the key itself at the next visit there.
 */
function forum_key_row($pdo, string $pre, array $cfg, string $key, int $uid): ?array {
    $q = $pdo->prepare("SELECT k.last_login, u.user_id, u.username, u.user_type
        FROM {$pre}sessions_keys k JOIN {$pre}users u ON u.user_id = k.user_id WHERE k.key_id = ? AND k.user_id = ?");
    $q->execute([md5($key), $uid]);
    $r = $q->fetch(PDO::FETCH_ASSOC);
    $days = (int)($cfg['max_autologin_time'] ?? 0);
    if (!$r || ($days > 0 && (int)$r['last_login'] < time() - $days * 86400)) return null;
    return $r;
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
