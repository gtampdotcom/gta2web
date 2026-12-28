<?php
// A small message board for the lobby (web/board.js), so finding rooms needs no third-party server:
// - the public games list: "kept" messages, the latest per topic (rooms/<code>), for 30 seconds;
// - setting up connections between players (WebRTC signalling): short-lived messages on topics,
//   fetched by polling.
//
//   GET  board.php?since=-1                     -> {"last": <id>}  (where to start polling)
//   GET  board.php?t=<topic>,<topic>&since=<id> -> {"last": <id>, "msgs": [{"id", "t", "m"}]}
//   GET  board.php?kept=<prefix>                -> {"kept": [{"t", "m", "cc"}]}  (cc: the sender's country)
//   GET  board.php?kept=<prefix>&chat=<since>   -> also {"online", "playing", "chatLast", "chat": [{"id", "at", "name", "text"}],
//                                                  "gone": [ids an admin deleted, with maps.php?api=chat-delete]}
//   POST board.php {"here": <visitor id>, "playing": true|false}   (every 30 s from each open page)
//   POST board.php {"say": <text>, "visitor": <visitor id>}      (the lobby's chatroom)
//   POST board.php {"whoami": <visitor id>}   -> {"name", "member", "login"}  (the name they chat under)
//   POST board.php {"t": <topic>, "m": <text>, "keep": true|false}   (keep with m "" removes)
//
// Everything lives in one small file in the system's temporary folder, under a lock. Nothing is
// kept for long: messages for a minute, kept ones for 30 seconds after their last update, who is
// online for 90 seconds (a random number per browser, no address), the chatroom for a day.

header('Content-Type: application/json');
header('Cache-Control: no-store');

const MSG_TTL = 60;
const KEPT_TTL = 30;
const MAX_MSGS = 3000; // (each page in a room says it is there every 4 seconds: web/board.js)
const MAX_KEPT = 200;
const MAX_TEXT = 20000;
const HERE_TTL = 90;       // (pages say they are here every 30 s; a hidden tab's timers run once a minute)
const MAX_HERE = 5000;
const CHAT_TTL = 86400;
const CHAT_KEEP = 100;     // messages
const CHAT_TEXT = 200;     // characters
const CHAT_PER_MINUTE = 8; // messages from one address
const TOPIC = '/^[A-Za-z0-9_.:\/-]{1,160}$/';

function fail($code, $text) {
    http_response_code($code);
    echo json_encode(['error' => $text]);
    exit;
}

/** One line of a visitor's text: no control characters or text-direction tricks, not too long. */
function cleanLine($v, $max) {
    $s = preg_replace('/[\p{Cc}\x{200E}\x{200F}\x{2028}-\x{202E}\x{2066}-\x{2069}]+/u', ' ', is_string($v) ? $v : '');
    $s = preg_replace('/(\p{M}{3})\p{M}+/u', '$1', $s); // (piled-up accents)
    return trim(mb_substr(trim(preg_replace('/\s+/u', ' ', $s)), 0, $max));
}

/**
 * The visitor's two-letter country code or '', from the web server as stats.php has it: Cloudflare's
 * CF-IPCountry header, a GeoIP module or PHP's geoip extension. (Never the browser's language: that
 * is only a guess.)
 */
function visitorCountry() {
    $found = [
        $_SERVER['HTTP_CF_IPCOUNTRY'] ?? '', $_SERVER['GEOIP_COUNTRY_CODE'] ?? '',
        $_SERVER['MM_COUNTRY_CODE'] ?? '', $_SERVER['HTTP_X_COUNTRY_CODE'] ?? '',
    ];
    if (function_exists('geoip_country_code_by_name') && !empty($_SERVER['REMOTE_ADDR'])) {
        $found[] = (string)@geoip_country_code_by_name($_SERVER['REMOTE_ADDR']);
    }
    foreach ($found as $c) {
        $c = strtoupper(trim((string)$c));
        if (preg_match('/^[A-Z]{2}$/', $c) && !in_array($c, ['XX', 'T1', 'ZZ', 'EU', 'AP'], true)) return $c;
    }
    return '';
}

// ---------------------------------------------------------------- names in the chatroom
// Nobody types one: a forum member chats under their forum name (forum-login.php), everyone else as
// "Anon" and a number of their own, which this file gives out and keeps for ANON_TTL after its last use.
const ANON_TTL = 7 * 86400;
const MAX_ANON = 5000;

/** The visitor's forum name, or null. (Asks the forum's database: not under the board's lock.) */
function memberName() {
    $file = __DIR__ . '/forum-login.php';
    $forum = false; // (a forum's cookies: <name>_u above 1, guests being 1)
    foreach ($_COOKIE as $k => $v) if (is_string($v) && substr((string)$k, -2) === '_u' && (int)$v > 1) $forum = true;
    $here = isset($_COOKIE['gta2webadmin']);
    if ((!$forum && !$here) || !is_file($file)) return null;
    require_once $file;
    if ($here) {
        session_cache_limiter('');
        site_session(['read_and_close' => true]);
    }
    $user = forum_user();
    $name = $user ? cleanLine($user['name'], 40) : '';
    return $name === '' ? null : $name;
}

/** The anonymous name of a visitor id: the same one each time, and nobody else's. */
function anonName(&$db, $visitor, $now) {
    $key = 'a' . md5($visitor);
    $all = array_filter($db['anon'] ?? [], function ($a) use ($now) { return $now - $a['at'] < ANON_TTL; });
    if (!isset($all[$key])) {
        if (count($all) >= MAX_ANON) {
            uasort($all, function ($a, $b) { return $b['at'] - $a['at']; });
            $all = array_slice($all, 0, MAX_ANON - 1, true);
        }
        $used = array_flip(array_column($all, 'n'));
        do { $n = random_int(1000, 9999); } while (isset($used[$n]));
        $all[$key] = ['n' => $n];
    }
    $all[$key]['at'] = $now;
    $db['anon'] = $all;
    return 'Anon ' . $all[$key]['n'];
}

// ---------------------------------------------------------------- Discord
// A public room whose host ticked "Announce on Discord" is posted once to a Discord channel, through
// a webhook. Configure it with discord-config.php next to this file (keep it out of the site's
// source: anyone with the webhook's address can post to that channel):
//
//   <?php return [
//       'webhook' => 'https://discord.com/api/webhooks/…',   // the channel's webhook (Integrations > Webhooks)
//       'site' => 'https://gtamp.com/gta2web/',             // optional: the game's address (default: this folder's)
//   ];
//
// A room is announced once it has been listed for DISCORD_AFTER seconds (the host refreshes it
// every 10 s), once per room code, and at most DISCORD_PER_HOUR times an hour, and once every
// DISCORD_PER_IP seconds from one address, so the channel cannot be flooded.
//
// The post then follows the room: edited when its players, map or game change (at most once every
// DISCORD_EDIT_EVERY seconds), and when it leaves the list, to say its match started (the page
// says so as it takes the room off: "why": "started") or that it closed (the host cancelled, or
// stopped refreshing it). Its message id is kept here, in $db['discordMsgs'] by room code.
const DISCORD_AFTER = 15;
const DISCORD_PER_HOUR = 10;
const DISCORD_PER_IP = 600;
const DISCORD_EDIT_EVERY = 30;
const DISCORD_MODES = ['roam' => 'Free Roam', 'wars' => 'Gang Wars', 'ffa' => 'Frag Game', 'teamffa' => 'Frag-Game Teams', 'points' => 'Points Game', 'tag' => 'Tag Game'];

function discordConfig() {
    static $config = false;
    if ($config === false) {
        // (anything the file prints is dropped: a file without <?php would otherwise show the webhook to everyone)
        ob_start();
        $c = is_file(__DIR__ . '/discord-config.php') ? (include __DIR__ . '/discord-config.php') : null;
        ob_end_clean();
        $ok = is_array($c) && is_string($c['webhook'] ?? null)
            && preg_match('#^https://(discord\.com|discordapp\.com|ptb\.discord\.com|canary\.discord\.com)/api/webhooks/\d+/[\w-]+$#', $c['webhook']);
        $config = $ok ? $c : null;
    }
    return $config;
}

/** The room to announce now, if this refresh of a kept message makes one due (and marks it done). */
function discordDue(&$db, $topic, $now) {
    if (!preg_match('#^rooms/([A-Z0-9]{1,8})$#', $topic, $match) || !discordConfig()) return null;
    $code = $match[1];
    $kept = $db['kept'][$topic];
    $room = json_decode($kept['m'], true);
    if (!is_array($room) || ($room['discord'] ?? false) !== true || ($room['code'] ?? '') !== $code) return null;
    if (!empty($room['live'])) return null; // (a game under way is not news)
    $sent = array_filter($db['discord'] ?? [], function ($at) use ($now) { return $now - $at < 6 * 3600; });
    $log = array_values(array_filter($db['discordLog'] ?? [], function ($at) use ($now) { return $now - $at < 3600; }));
    $ips = array_filter($db['discordIp'] ?? [], function ($at) use ($now) { return $now - $at < DISCORD_PER_IP; });
    $ip = md5((string)($_SERVER['REMOTE_ADDR'] ?? ''));
    $due = !isset($sent[$code]) && $now - $kept['since'] >= DISCORD_AFTER && count($log) < DISCORD_PER_HOUR && !isset($ips[$ip]);
    if ($due) {
        $sent[$code] = $now;
        $log[] = $now;
        $ips[$ip] = $now;
        // (its id arrives once Discord has answered: discordRemember)
        $flag = discordFlag();
        $db['discordMsgs'][$code] = ['id' => null, 'at' => $now, 'room' => $room, 'flag' => $flag, 'text' => discordMessage($room, 'open', $flag)];
    }
    $db['discord'] = $sent;
    $db['discordLog'] = $log;
    $db['discordIp'] = $ips;
    return $due ? $room : null;
}

/** Text for Discord from a player: plain, short, nothing that formats or mentions. */
function discordText($v, $max) {
    $s = preg_replace('/[^\p{L}\p{N} .,\'!?&+()-]/u', '', is_string($v) ? $v : '');
    $s = trim(preg_replace('/\s+/', ' ', $s));
    return mb_substr($s === '' ? '?' : $s, 0, $max);
}

/**
 * The host's country as a flag emoji (two regional indicator letters, which Discord shows as the
 * country's flag). The board is told of a room by its host's page, so this request's address is
 * the host's.
 */
function discordFlag() {
    $c = visitorCountry();
    return $c === '' ? '' : mb_chr(0x1F1E6 + ord($c[0]) - 65) . mb_chr(0x1F1E6 + ord($c[1]) - 65);
}

/** The post's text for a room: 'open' (listed), 'started' (its match began) or 'closed'; $flag, the host's country. */
function discordMessage($room, $state, $flag = '') {
    $c = discordConfig();
    $site = is_string($c['site'] ?? null) && preg_match('#^https?://#', $c['site']) ? $c['site'] : null;
    if (!$site) {
        $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
        $site = ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/') . '/';
    }
    $site = rtrim($site, '/') . '/';
    $host = ($flag !== '' ? $flag . ' ' : '') . '**' . discordText($room['host'] ?? 'Player', 16) . '**';
    $game = '**' . (DISCORD_MODES[$room['mode'] ?? ''] ?? 'game') . '** on **' . discordText($room['label'] ?? $room['map'] ?? '', 60) . '**';
    $players = (int)($room['players'] ?? 1);
    $max = (int)($room['max'] ?? 6);
    if ($state === 'started') return "{$host}'s public {$game} has started with {$players} player" . ($players === 1 ? '' : 's') . '.';
    if ($state === 'closed') return "{$host}'s public {$game} has closed.";
    return "{$host} is hosting a public {$game} ({$players}/{$max} players)." . (!empty($room['live']) ? ' Under way, still open to join.' : '')
        . " Join: {$site}#{$room['code']}";
}

/** A request to Discord: [whether it went through, its answer]. */
function discordSend($method, $url, $text) {
    $body = json_encode(['content' => $text, 'allowed_mentions' => ['parse' => []]]);
    $context = stream_context_create(['http' => [
        'method' => $method, 'header' => "Content-Type: application/json\r\n", 'content' => $body, 'timeout' => 5, 'ignore_errors' => true,
    ]]);
    $answer = @file_get_contents($url, false, $context);
    $status = isset($http_response_header[0]) ? $http_response_header[0] : 'no answer';
    $ok = (bool)preg_match('#^HTTP/\S+ 2\d\d#', $status);
    if (!$ok) error_log("gta2web board.php: Discord said {$status} " . substr((string)$answer, 0, 200));
    return [$ok, $answer];
}

/** Posts a room's announcement and keeps its message id (or forgets the room if the post failed). */
function discordPost($file, $code, $text) {
    [$ok, $answer] = discordSend('POST', discordConfig()['webhook'] . '?wait=true', $text);
    $data = $ok ? json_decode((string)$answer, true) : null;
    $id = is_array($data) && preg_match('/^\d+$/', (string)($data['id'] ?? '')) ? (string)$data['id'] : null;
    // (back under the board's lock: the room may have changed or gone meanwhile)
    $closing = null;
    boardUpdate($file, function (&$db) use ($code, $id, &$closing) {
        $msg = $db['discordMsgs'][$code] ?? null;
        if (!$msg) return;
        if (!$id || isset($msg['closing'])) {
            unset($db['discordMsgs'][$code]);
            if ($id) $closing = $msg['closing'];
            return;
        }
        $db['discordMsgs'][$code]['id'] = $id;
    });
    if ($closing) discordEdit($id, $closing);
}

function discordEdit($id, $text) {
    discordSend('PATCH', discordConfig()['webhook'] . '/messages/' . $id, $text);
}

/**
 * Edits owed to Discord by the rooms on the list now ([id, text] each), marking them made: a
 * posted room whose text changed (every DISCORD_EDIT_EVERY seconds at most), and a posted room no
 * longer on the list (started when $started is its code, closed otherwise).
 */
function discordFollow(&$db, $now, $started = null) {
    $edits = [];
    foreach ($db['discordMsgs'] ?? [] as $code => $msg) {
        $kept = $db['kept']["rooms/{$code}"] ?? null;
        $room = $kept ? json_decode($kept['m'], true) : null;
        if (is_array($room) && ($room['code'] ?? '') === $code && ($room['discord'] ?? false) === true) {
            $msg['room'] = $room;
            $text = discordMessage($room, 'open', $msg['flag'] ?? '');
            if ($msg['id'] && $text !== $msg['text'] && $now - $msg['at'] >= DISCORD_EDIT_EVERY) {
                $edits[] = [$msg['id'], $text];
                $msg['text'] = $text;
                $msg['at'] = $now;
            }
            $db['discordMsgs'][$code] = $msg;
            continue;
        }
        // off the list (or no longer to be announced): the post says how it ended, once
        if (isset($msg['closing'])) {
            if ($now - $msg['at'] > 120) unset($db['discordMsgs'][$code]); // (its post never came back)
            continue;
        }
        $text = discordMessage($msg['room'], $code === $started ? 'started' : 'closed', $msg['flag'] ?? '');
        if ($msg['id']) {
            $edits[] = [$msg['id'], $text];
            unset($db['discordMsgs'][$code]);
        } else {
            $db['discordMsgs'][$code]['closing'] = $text; // (posted, not answered yet: discordPost edits it)
        }
    }
    return $edits;
}

/** Changes the board under its lock (for after the answer, once Discord has replied). */
function boardUpdate($file, $change) {
    $fh = fopen($file, 'c+');
    if (!$fh || !flock($fh, LOCK_EX)) return;
    $db = json_decode((string)stream_get_contents($fh), true);
    if (is_array($db)) {
        $change($db);
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, json_encode($db));
        fflush($fh);
    }
    flock($fh, LOCK_UN);
    fclose($fh);
}

$in = null;
$member = null; // the forum name of someone in the chatroom
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $in = json_decode(file_get_contents('php://input', false, null, 0, MAX_TEXT + 1000), true);
    if (is_array($in) && (isset($in['say']) || isset($in['whoami']))) {
        // (JSON only, which another site's page cannot send in a member's name)
        if (strpos((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') !== 0) fail(400, 'bad message');
        $visitor = $in['whoami'] ?? $in['visitor'] ?? null;
        if (!is_string($visitor) || !preg_match('/^[a-z0-9]{8,32}$/', $visitor)) fail(400, 'Reload the page to chat.');
        $member = memberName();
    }
}

$file = sys_get_temp_dir() . '/gta2web-board-' . md5(__DIR__) . '.json';
$fh = fopen($file, 'c+');
if (!$fh || !flock($fh, LOCK_EX)) fail(500, 'board unavailable');
$raw = stream_get_contents($fh);
$db = $raw ? json_decode($raw, true) : null;
if (!is_array($db)) $db = ['last' => 0, 'msgs' => [], 'kept' => []];

$now = time();
$db['msgs'] = array_values(array_filter($db['msgs'], function ($m) use ($now) { return $now - $m['at'] < MSG_TTL; }));
$db['kept'] = array_filter($db['kept'], function ($k) use ($now) { return $now - $k['at'] < KEPT_TTL; });
$db['here'] = array_filter($db['here'] ?? [], function ($h) use ($now) { return $now - $h['at'] < HERE_TTL; });
$db['chat'] = array_values(array_filter($db['chat'] ?? [], function ($c) use ($now) { return $now - $c['at'] < CHAT_TTL; }));
$changed = false;
$out = null;
$discord = null; // a room to announce on Discord, once this request has been answered
$started = null; // a room taken off the list as its match started

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $out = ['ok' => true];
    if (is_array($in) && isset($in['whoami'])) {
        $out = ['name' => $member ?? anonName($db, $visitor, $now), 'member' => $member !== null,
            'login' => is_file(__DIR__ . '/forum-login.php') ? 'maps.php' : ''];
    } elseif (is_array($in) && isset($in['here'])) {
        // a page is open; playing is remembered apart, so a second tab in the lobby does not hide it
        if (!is_string($in['here']) || !preg_match('/^[a-z0-9]{8,32}$/', $in['here'])) fail(400, 'bad message');
        $id = 'v' . $in['here'];
        if (isset($db['here'][$id]) || count($db['here']) < MAX_HERE) {
            $db['here'][$id] = ['at' => $now, 'play' => !empty($in['playing']) ? $now : ($db['here'][$id]['play'] ?? 0)];
        }
    } elseif (is_array($in) && isset($in['say'])) {
        $text = cleanLine($in['say'], CHAT_TEXT);
        if ($text === '') fail(400, 'Type a message first.');
        $ip = md5((string)($_SERVER['REMOTE_ADDR'] ?? ''));
        $said = array_filter($db['chatIp'] ?? [], function ($s) use ($now) { return $now - $s[1] < 60; });
        if (count(array_filter($said, function ($s) use ($ip) { return $s[0] === $ip; })) >= CHAT_PER_MINUTE) {
            fail(429, 'Too many messages: wait a moment.');
        }
        $said[] = [$ip, $now];
        $db['chatIp'] = array_values($said);
        $name = $member ?? anonName($db, $visitor, $now);
        $db['chatLast'] = ($db['chatLast'] ?? 0) + 1;
        $db['chat'][] = ['id' => $db['chatLast'], 'at' => $now, 'name' => $name, 'member' => $member !== null, 'text' => $text];
        $db['chat'] = array_slice($db['chat'], -CHAT_KEEP);
    } elseif (!is_array($in) || !is_string($in['t'] ?? null) || !is_string($in['m'] ?? null)) {
        fail(400, 'bad message');
    } elseif (!preg_match(TOPIC, $in['t']) || strlen($in['m']) > MAX_TEXT) {
        fail(400, 'bad message');
    } elseif (!empty($in['keep'])) {
        if ($in['m'] === '') {
            unset($db['kept'][$in['t']]);
            if (($in['why'] ?? '') === 'started' && preg_match('#^rooms/([A-Z0-9]{1,8})$#', $in['t'], $match)) $started = $match[1];
        }
        elseif (count($db['kept']) < MAX_KEPT || isset($db['kept'][$in['t']])) {
            $db['kept'][$in['t']] = ['m' => $in['m'], 'at' => $now, 'since' => $db['kept'][$in['t']]['since'] ?? $now, 'cc' => visitorCountry()];
            $discord = discordDue($db, $in['t'], $now);
        }
    } else {
        $db['msgs'][] = ['id' => ++$db['last'], 't' => $in['t'], 'm' => $in['m'], 'at' => $now];
        if (count($db['msgs']) > MAX_MSGS) $db['msgs'] = array_slice($db['msgs'], -MAX_MSGS);
    }
    $changed = true;
} elseif (isset($_GET['discord'])) {
    // whether rooms can be announced on Discord here (the lobby shows its checkbox only then)
    $out = ['discord' => discordConfig() !== null];
} elseif (isset($_GET['kept'])) {
    $prefix = (string)$_GET['kept'];
    $kept = [];
    foreach ($db['kept'] as $t => $k) if (strpos($t, $prefix) === 0) $kept[] = ['t' => $t, 'm' => $k['m'], 'cc' => $k['cc'] ?? ''];
    $out = ['kept' => $kept];
    if (isset($_GET['chat'])) {
        $since = (int)$_GET['chat'];
        $out['online'] = count($db['here']);
        $out['playing'] = count(array_filter($db['here'], function ($h) use ($now) { return $now - $h['play'] < HERE_TTL; }));
        $out['chatLast'] = $db['chatLast'] ?? 0;
        $out['chat'] = array_values(array_filter($db['chat'], function ($c) use ($since) { return $c['id'] > $since; }));
        $out['gone'] = $db['chatGone'] ?? [];
    }
} else {
    $since = (int)($_GET['since'] ?? -1);
    $out = ['last' => $db['last']];
    if ($since >= 0) {
        $topics = array_slice(array_filter(explode(',', (string)($_GET['t'] ?? '')), function ($t) { return preg_match(TOPIC, $t); }), 0, 40);
        $want = array_flip($topics);
        $msgs = [];
        foreach ($db['msgs'] as $m) if ($m['id'] > $since && isset($want[$m['t']])) $msgs[] = ['id' => $m['id'], 't' => $m['t'], 'm' => $m['m']];
        $out['msgs'] = $msgs;
    }
}

// the rooms' Discord posts follow them (edits made once this request has been answered)
$edits = [];
if (!empty($db['discordMsgs']) && discordConfig()) {
    $before = json_encode($db['discordMsgs']);
    $edits = discordFollow($db, $now, $started);
    if (json_encode($db['discordMsgs']) !== $before) $changed = true;
}

if ($changed || $raw === '' || $raw === false) {
    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, json_encode($db));
    fflush($fh);
}
flock($fh, LOCK_UN);
fclose($fh);
echo json_encode($out);
// (after the answer, outside the lock: Discord may take a moment)
if ($discord || $edits) {
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
    if ($discord) discordPost($file, $discord['code'], discordMessage($discord, 'open', $db['discordMsgs'][$discord['code']]['flag'] ?? ''));
    foreach ($edits as [$id, $text]) discordEdit($id, $text);
}
