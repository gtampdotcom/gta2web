<?php
// A small message board for the lobby (web/board.js), so finding rooms needs no third-party server:
// - the public games list: "kept" messages, the latest per topic (rooms/<code>), for 30 seconds;
// - setting up connections between players (WebRTC signalling): short-lived messages on topics,
//   fetched by polling.
//
//   GET  board.php?since=-1                     -> {"last": <id>}  (where to start polling)
//   GET  board.php?t=<topic>,<topic>&since=<id> -> {"last": <id>, "msgs": [{"id", "t", "m"}]}
//   GET  board.php?kept=<prefix>                -> {"kept": [{"t", "m"}]}
//   POST board.php {"t": <topic>, "m": <text>, "keep": true|false}   (keep with m "" removes)
//
// Everything lives in one small file in the system's temporary folder, under a lock. Nothing is
// kept for long: messages for a minute, kept ones for 30 seconds after their last update.

header('Content-Type: application/json');
header('Cache-Control: no-store');

const MSG_TTL = 60;
const KEPT_TTL = 30;
const MAX_MSGS = 3000; // (each page in a room says it is there every 4 seconds: web/board.js)
const MAX_KEPT = 200;
const MAX_TEXT = 20000;
const TOPIC = '/^[A-Za-z0-9_.:\/-]{1,160}$/';

function fail($code, $text) {
    http_response_code($code);
    echo json_encode(['error' => $text]);
    exit;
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
const DISCORD_AFTER = 15;
const DISCORD_PER_HOUR = 10;
const DISCORD_PER_IP = 600;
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

function discordPost($room) {
    $c = discordConfig();
    $site = is_string($c['site'] ?? null) && preg_match('#^https?://#', $c['site']) ? $c['site'] : null;
    if (!$site) {
        $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
        $site = ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/') . '/';
    }
    $site = rtrim($site, '/') . '/';
    $mode = DISCORD_MODES[$room['mode'] ?? ''] ?? 'a game';
    $players = (int)($room['players'] ?? 1);
    $max = (int)($room['max'] ?? 6);
    $text = '**' . discordText($room['host'] ?? 'Player', 16) . '** is hosting a public **' . $mode . '** on **'
        . discordText($room['label'] ?? $room['map'] ?? '', 60) . "** ({$players}/{$max} players). Join: {$site}#{$room['code']}";
    $body = json_encode(['content' => $text, 'allowed_mentions' => ['parse' => []]]);
    $context = stream_context_create(['http' => [
        'method' => 'POST', 'header' => "Content-Type: application/json\r\n", 'content' => $body, 'timeout' => 5, 'ignore_errors' => true,
    ]]);
    $answer = @file_get_contents($c['webhook'], false, $context);
    $status = isset($http_response_header[0]) ? $http_response_header[0] : 'no answer';
    if (!preg_match('#^HTTP/\S+ 2\d\d#', $status)) error_log('gta2web board.php: Discord said ' . $status . ' ' . substr((string)$answer, 0, 200));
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
$changed = false;
$out = null;
$discord = null; // a room to announce on Discord, once this request has been answered

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $in = json_decode(file_get_contents('php://input', false, null, 0, MAX_TEXT + 1000), true);
    if (!is_array($in) || !is_string($in['t'] ?? null) || !is_string($in['m'] ?? null)) fail(400, 'bad message');
    if (!preg_match(TOPIC, $in['t']) || strlen($in['m']) > MAX_TEXT) fail(400, 'bad message');
    if (!empty($in['keep'])) {
        if ($in['m'] === '') unset($db['kept'][$in['t']]);
        elseif (count($db['kept']) < MAX_KEPT || isset($db['kept'][$in['t']])) {
            $db['kept'][$in['t']] = ['m' => $in['m'], 'at' => $now, 'since' => $db['kept'][$in['t']]['since'] ?? $now];
            $discord = discordDue($db, $in['t'], $now);
        }
    } else {
        $db['msgs'][] = ['id' => ++$db['last'], 't' => $in['t'], 'm' => $in['m'], 'at' => $now];
        if (count($db['msgs']) > MAX_MSGS) $db['msgs'] = array_slice($db['msgs'], -MAX_MSGS);
    }
    $changed = true;
    $out = ['ok' => true];
} elseif (isset($_GET['discord'])) {
    // whether rooms can be announced on Discord here (the lobby shows its checkbox only then)
    $out = ['discord' => discordConfig() !== null];
} elseif (isset($_GET['kept'])) {
    $prefix = (string)$_GET['kept'];
    $kept = [];
    foreach ($db['kept'] as $t => $k) if (strpos($t, $prefix) === 0) $kept[] = ['t' => $t, 'm' => $k['m']];
    $out = ['kept' => $kept];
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
if ($discord) {
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
    discordPost($discord);
}
