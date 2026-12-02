<?php
// The site's own play counts (web/stats.js), kept on this server instead of (or as well as)
// GoatCounter, and the history of hosted co-op matches: when, which map, which mode, how many
// players and the host's country. No addresses or names are stored.
//
//   POST stats.php {"p": "play/solo"}                                  count one event
//   POST stats.php {"p": "map/<id>", "match": {"map", "mode", "players"}}  ... and record a match
//   GET  stats.php?ping                                                {"stats": true} (whether this site has it)
//   GET  stats.php?json                                                the counts and history as JSON
//   GET  stats.php                                                     the same as a page
//
// The host's country comes from the web server, never from a third party: Cloudflare's
// CF-IPCountry header, a GeoIP module (GEOIP_COUNTRY_CODE, MM_COUNTRY_CODE, X-Country-Code) or
// PHP's geoip extension. Without any of those, the browser's language region is used, marked
// as a guess. Everything lives in stats-data.php next to this file (it starts with an exit, so
// the web server never shows it).

declare(strict_types=1);

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

const DATA = __DIR__ . '/stats-data.php';
const GUARD = "<?php exit; ?>\n";
const PATH = '/^\/?[a-z0-9_.\/-]{1,80}$/';
const MAX_PATHS = 3000;
const MAX_HISTORY = 5000;
const DAYS = 90;
const MODES = ['roam', 'wars', 'ffa', 'points', 'tag'];

function json_out($data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** The maps a match can be on: the original game's and the community maps (maps/maps.json). */
function map_labels(): array {
    $labels = ['downtown' => 'Downtown', 'residential' => 'Residential', 'industrial' => 'Industrial',
        'tinytown' => 'Tiny Town', 'hiddensurprise' => 'Hidden Surprise', 'faceoff' => 'Face Off'];
    $list = json_decode((string)@file_get_contents(__DIR__ . '/maps/maps.json'), true);
    foreach (($list['maps'] ?? []) as $m) {
        if (is_string($m['id'] ?? null) && is_string($m['label'] ?? null)) $labels[$m['id']] = $m['label'];
    }
    return $labels;
}

/** [two-letter country code or '', true when it is only the browser's language region]. */
function host_country(): array {
    $server = [
        $_SERVER['HTTP_CF_IPCOUNTRY'] ?? '', $_SERVER['GEOIP_COUNTRY_CODE'] ?? '',
        $_SERVER['MM_COUNTRY_CODE'] ?? '', $_SERVER['HTTP_X_COUNTRY_CODE'] ?? '',
    ];
    if (function_exists('geoip_country_code_by_name') && !empty($_SERVER['REMOTE_ADDR'])) {
        $server[] = (string)@geoip_country_code_by_name($_SERVER['REMOTE_ADDR']);
    }
    foreach ($server as $c) {
        $c = strtoupper(trim((string)$c));
        if (preg_match('/^[A-Z]{2}$/', $c) && !in_array($c, ['XX', 'T1', 'ZZ'], true)) return [$c, false];
    }
    // e.g. "pt-BR,pt;q=0.9" -> BR
    if (preg_match('/^[a-z]{2,3}[-_]([A-Za-z]{2})\b/', (string)($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? ''), $m)) {
        return [strtoupper($m[1]), true];
    }
    return ['', false];
}

function flag(string $code): string {
    if (!preg_match('/^[A-Z]{2}$/', $code)) return '';
    return '<span class="flag">' . mb_chr(0x1F1E6 + ord($code[0]) - 65) . mb_chr(0x1F1E6 + ord($code[1]) - 65) . '</span>';
}

/** Opens the data file under a lock and returns [handle, data]. */
function open_data(): array {
    $fh = fopen(DATA, 'c+');
    if (!$fh || !flock($fh, LOCK_EX)) json_out(['error' => 'stats unavailable'], 500);
    $raw = (string)stream_get_contents($fh);
    $db = json_decode(substr($raw, strlen(GUARD)), true);
    if (!is_array($db)) $db = [];
    $db += ['since' => gmdate('c'), 'counts' => [], 'days' => [], 'history' => []];
    return [$fh, $db];
}

function close_data($fh, ?array $db): void {
    if ($db !== null) {
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, GUARD . json_encode($db, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        fflush($fh);
    }
    flock($fh, LOCK_UN);
    fclose($fh);
}

// ---------------------------------------------------------------- counting

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $in = json_decode((string)file_get_contents('php://input', false, null, 0, 4096), true);
    $path = is_array($in) && is_string($in['p'] ?? null) ? strtolower($in['p']) : '';
    if (!preg_match(PATH, $path)) json_out(['error' => 'bad path'], 400);
    $match = null;
    if (is_array($in['match'] ?? null)) {
        $labels = map_labels();
        $map = (string)($in['match']['map'] ?? '');
        $mode = (string)($in['match']['mode'] ?? '');
        $players = (int)($in['match']['players'] ?? 0);
        if (!isset($labels[$map]) || !in_array($mode, MODES, true) || $players < 1 || $players > 16) json_out(['error' => 'bad match'], 400);
        [$country, $guess] = host_country();
        $match = ['at' => gmdate('c'), 'map' => $map, 'label' => $labels[$map], 'mode' => $mode, 'players' => $players,
            'country' => $country] + ($guess ? ['guess' => true] : []);
    }
    [$fh, $db] = open_data();
    if (isset($db['counts'][$path]) || count($db['counts']) < MAX_PATHS) $db['counts'][$path] = ($db['counts'][$path] ?? 0) + 1;
    $day = gmdate('Y-m-d');
    $db['days'][$day] = ($db['days'][$day] ?? 0) + 1;
    ksort($db['days']);
    $db['days'] = array_slice($db['days'], -DAYS, null, true);
    if ($match) {
        $db['history'][] = $match;
        if (count($db['history']) > MAX_HISTORY) $db['history'] = array_slice($db['history'], -MAX_HISTORY);
    }
    close_data($fh, $db);
    json_out(['ok' => true]);
}

if (isset($_GET['ping'])) json_out(['stats' => true]);

[$fh, $db] = open_data();
close_data($fh, null);
arsort($db['counts']);

if (isset($_GET['json'])) json_out($db);

// ---------------------------------------------------------------- the page

$total = function (string $prefix) use ($db): int {
    $n = 0;
    foreach ($db['counts'] as $p => $c) if (strpos($p, $prefix) === 0) $n += $c;
    return $n;
};
$maps = [];
$countries = [];
foreach ($db['history'] as $m) {
    $maps[$m['label']] = ($maps[$m['label']] ?? 0) + 1;
    $key = $m['country'] !== '' ? $m['country'] : '?';
    $countries[$key] = ($countries[$key] ?? 0) + 1;
}
arsort($maps);
arsort($countries);
$modeName = ['roam' => 'Free Roam', 'wars' => 'Gang Wars', 'ffa' => 'Frag Game', 'points' => 'Points Game', 'tag' => 'Tag Game'];
$region = function_exists('locale_get_display_region');
// the match list, sorted here (it is in pages): ?sort=when|map|mode|players|country&dir=asc|desc
$history = array_reverse($db['history']);   // (newest first; ties keep that order)
$matchSorts = [
    'when' => [function ($m) { return (string)$m['at']; }, -1],
    'map' => [function ($m) { return strtolower((string)$m['label']); }, 1],
    'mode' => [function ($m) use ($modeName) { return $modeName[$m['mode']] ?? (string)$m['mode']; }, 1],
    'players' => [function ($m) { return (int)$m['players']; }, -1],
    'country' => [function ($m) use ($region) {
        $c = (string)$m['country'];
        return $c === '' ? "\u{FFFF}" : ($region ? (locale_get_display_region("-$c", 'en') ?: $c) : $c);   // (unknown last)
    }, 1],
];
$sort = isset($matchSorts[$_GET['sort'] ?? '']) ? $_GET['sort'] : 'when';
$dir = ($_GET['dir'] ?? '') === 'asc' ? 1 : (($_GET['dir'] ?? '') === 'desc' ? -1 : $matchSorts[$sort][1]);
if ($sort !== 'when' || $dir !== -1) {
    $key = $matchSorts[$sort][0];
    usort($history, function ($a, $b) use ($key, $dir) { return $dir * ($key($a) <=> $key($b)); });
}
$per = 100;
$pages = max(1, (int)ceil(count($history) / $per));
$page = min($pages, max(1, (int)($_GET['page'] ?? 1)));
$rows = array_slice($history, ($page - 1) * $per, $per);
/** A link to this page with the match list sorted, and its page. */
$link = function (array $set) use ($sort, $dir, $matchSorts): string {
    $q = array_merge(['sort' => $sort, 'dir' => $dir > 0 ? 'asc' : 'desc', 'page' => 1], $set);
    if ($q['sort'] === 'when' && $q['dir'] === 'desc') unset($q['sort'], $q['dir']);   // (the usual order: a plain address)
    if ((int)$q['page'] === 1) unset($q['page']);
    return '?' . http_build_query($q);
};
/** A column heading of the match list: sorts by it (its usual way first), the other way when it already does. */
$head = function (string $key, string $label, string $class = '') use ($sort, $dir, $matchSorts, $link): string {
    $on = $sort === $key;
    $next = $on ? -$dir : $matchSorts[$key][1];
    return '<th' . ($class ? " class=\"$class\"" : '') . ' aria-sort="' . ($on ? ($dir > 0 ? 'ascending' : 'descending') : 'none') . '">'
        . '<a class="sort" href="' . h($link(['sort' => $key, 'dir' => $next > 0 ? 'asc' : 'desc'])) . '">' . h($label)
        . ($on ? ($dir > 0 ? ' ▲' : ' ▼') : '') . '</a></th>';
};
$countryName = function (string $c) use ($region): string {
    if ($c === '' || $c === '?') return 'Unknown';
    $name = $region ? (locale_get_display_region("-$c", 'en') ?: $c) : $c;
    return '<span data-country="' . h($c) . '">' . h($name) . '</span>';
};

header('Content-Type: text/html; charset=utf-8');
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>GTA2 play stats</title>
<style>
:root{--bg:#0e0e12;--panel:#16161a;--line:#2a2a31;--text:#eee;--dim:#999;--accent:#d8452e}
/* country flags drawn by a font (Twemoji, vendor/twemoji-flags): Windows has none of its own, so
   Chrome there shows the two letters. unicode-range: only the flag symbols use it. */
@font-face{font-family:"Twemoji Country Flags";src:url("vendor/twemoji-flags/TwemojiCountryFlags.woff2") format("woff2");
  unicode-range:U+1F1E6-1F1FF,U+1F3F4,U+E0062-E0063,U+E0065,U+E0067,U+E006C,U+E006E,U+E0073-E0074,U+E0077,U+E007F;font-display:swap}
.flag{font-family:"Twemoji Country Flags","Apple Color Emoji","Segoe UI Emoji","Noto Color Emoji",sans-serif}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--text);font:15px/1.45 system-ui,sans-serif}
main{max-width:980px;margin:0 auto;padding:24px 16px 48px}h1{margin:0 0 4px}h2{margin:32px 0 10px;font-size:18px}
.dim{color:var(--dim)}a{color:#ff8a7a}
.tiles{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px;margin-top:18px}
.tile{background:var(--panel);border:1px solid var(--line);border-radius:8px;padding:12px}
.tile b{display:block;font-size:24px;font-variant-numeric:tabular-nums}.tile span{color:var(--dim);font-size:13px}
.tile small{display:block;color:var(--dim);font-size:11px;margin-top:2px}
.cols{display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:20px}
.scroll{overflow-x:auto}table{width:100%;border-collapse:collapse;font-variant-numeric:tabular-nums}
th,td{text-align:left;padding:6px 8px;border-bottom:1px solid var(--line);white-space:nowrap}th{color:var(--dim);font-weight:600;font-size:13px}
td.n{text-align:right}.bar{height:6px;background:var(--accent);border-radius:3px;min-width:2px}
.pager{display:flex;gap:12px;margin-top:12px}.back{margin:0 0 12px}
th .sort{all:unset;cursor:pointer;color:inherit}th .sort:hover,th .sort:focus-visible{color:var(--text);text-decoration:underline}
th[aria-sort=ascending],th[aria-sort=descending]{color:var(--text)}
</style></head><body><main>
<p class="back"><a href="./">← GTA2 Web</a></p>
<h1>GTA2 play stats</h1>
<p class="dim">Counted on this server since <time datetime="<?= h($db['since']) ?>"><?= h(substr($db['since'], 0, 10)) ?></time>. No addresses or names are kept.</p>
<div class="tiles">
  <?php // (the site opens on the lobby: "/" is only the landing page of a site set up with config.json) ?>
  <div class="tile"><b><?= number_format(($db['counts']['/coop'] ?? 0) + ($db['counts']['/'] ?? 0)) ?></b><span>lobby visits</span></div>
  <div class="tile"><b><?= number_format($total('play/')) ?></b><span>games started</span><small>each player counts once</small></div>
  <div class="tile"><b><?= number_format(count($db['history'])) ?></b><span>matches hosted</span></div>
  <div class="tile"><b><?= number_format(count(array_filter($db['history'], function ($m) { return (int)$m['players'] === 1; }))) ?></b><span>played alone</span><small>one-player matches, map tests too</small></div>
  <div class="tile"><b><?= number_format($db['counts']['download/gta2'] ?? 0) ?></b><span>game downloads</span></div>
</div>

<div class="cols">
<section><h2>Most hosted maps</h2>
<?php if (!$maps): ?><p class="dim">No matches hosted yet.</p><?php else: $top = max($maps); ?>
<table class="sortable"><tr><th data-type="text">Map</th><th></th><th class="n" data-type="num" data-first="desc">Matches</th></tr>
<?php foreach (array_slice($maps, 0, 20, true) as $label => $n): ?>
<tr><td><?= h((string)$label) ?></td><td style="width:40%"><div class="bar" style="width:<?= round($n / $top * 100) ?>%"></div></td><td class="n"><?= $n ?></td></tr>
<?php endforeach ?></table><?php endif ?>
</section>
<section><h2>Hosts by country</h2>
<?php if (!$countries): ?><p class="dim">No matches hosted yet.</p><?php else: $top = max($countries); ?>
<table class="sortable"><tr><th data-type="text">Country</th><th></th><th class="n" data-type="num" data-first="desc">Matches</th></tr>
<?php foreach (array_slice($countries, 0, 20, true) as $c => $n): ?>
<tr><td><?= flag((string)$c) ?> <?= $countryName((string)$c) ?></td><td style="width:40%"><div class="bar" style="width:<?= round($n / $top * 100) ?>%"></div></td><td class="n"><?= $n ?></td></tr>
<?php endforeach ?></table><?php endif ?>
</section>
</div>

<h2>Hosted matches</h2>
<?php if (!$rows): ?><p class="dim">No matches hosted yet.</p><?php else: ?>
<div class="scroll"><table>
<tr><?= $head('when', 'When') . $head('map', 'Map') . $head('mode', 'Mode') . $head('players', 'Players', 'n') . $head('country', 'Host country') ?></tr>
<?php foreach ($rows as $m): ?>
<tr><td><time datetime="<?= h($m['at']) ?>"><?= h(str_replace('T', ' ', substr($m['at'], 0, 16))) ?> UTC</time></td>
<td><?= h($m['label']) ?></td><td><?= h($modeName[$m['mode']] ?? $m['mode']) ?></td><td class="n"><?= (int)$m['players'] ?></td>
<td><?= flag($m['country']) ?> <?= $countryName($m['country']) ?><?= !empty($m['guess']) ? ' <span class="dim" title="From the browser language, not the address">(guess)</span>' : '' ?></td></tr>
<?php endforeach ?>
</table></div>
<?php if ($pages > 1): ?><p class="pager">
<?php $usual = $sort === 'when' && $dir === -1; ?>
<?php if ($page > 1): ?><a href="<?= h($link(['page' => $page - 1])) ?>"><?= $usual ? 'Newer' : 'Previous' ?></a><?php endif ?>
<span class="dim">Page <?= $page ?> of <?= $pages ?></span>
<?php if ($page < $pages): ?><a href="<?= h($link(['page' => $page + 1])) ?>"><?= $usual ? 'Older' : 'Next' ?></a><?php endif ?></p><?php endif ?>
<?php endif ?>

<h2>All counts</h2>
<div class="scroll"><table class="sortable"><tr><th data-type="text">What</th><th class="n" data-type="num" data-first="desc">Count</th></tr>
<?php foreach ($db['counts'] as $p => $n): ?><tr><td><?= h((string)$p) ?></td><td class="n"><?= number_format($n) ?></td></tr><?php endforeach ?>
</table></div>
</main>
<script>
// times in the viewer's own time zone
for (const t of document.querySelectorAll('td time')) {
  const d = new Date(t.getAttribute('datetime'));
  if (!isNaN(d)) t.textContent = d.toLocaleString([], { dateStyle: 'medium', timeStyle: 'short' });
}
// country names in English when PHP has no intl extension
try {
  const names = new Intl.DisplayNames(['en'], { type: 'region' });
  for (const el of document.querySelectorAll('[data-country]')) el.textContent = names.of(el.dataset.country) || el.dataset.country;
} catch { /* the codes stay */ }
// the smaller tables sort here (click a heading: its usual way, then the other, then back as listed)
for (const table of document.querySelectorAll('table.sortable')) {
  const rows = [...table.rows].slice(1);
  rows.forEach((r, i) => { r.dataset.at = i; });
  const heads = [...table.rows[0].cells];
  let state = { col: -1, dir: 1 };
  const value = (r, col, type) => {
    // (without the flag: those follow the country code, not the name)
    const text = [...r.cells[col].childNodes].filter((n) => !(n.classList && n.classList.contains('flag'))).map((n) => n.textContent).join('').trim();
    return type === 'num' ? Number(text.replace(/[^\d.-]/g, '')) || 0 : text;
  };
  heads.forEach((th, col) => {
    const type = th.dataset.type;
    if (!type) return;
    const first = th.dataset.first === 'desc' ? -1 : 1;
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'sort';
    button.textContent = th.textContent;
    th.replaceChildren(button);
    button.addEventListener('click', () => {
      state = state.col !== col ? { col, dir: first } : state.dir === first ? { col, dir: -first } : { col: -1, dir: 1 };
      const sorted = rows.slice().sort((a, b) => {
        if (state.col < 0) return a.dataset.at - b.dataset.at;
        const x = value(a, col, type), y = value(b, col, type);
        const c = type === 'num' ? x - y : x.localeCompare(y, undefined, { sensitivity: 'base', numeric: true });
        return state.dir * c || a.dataset.at - b.dataset.at;
      });
      table.rows[0].parentNode.append(...sorted);
      heads.forEach((h, i) => {
        const on = i === state.col;
        h.setAttribute('aria-sort', on ? (state.dir > 0 ? 'ascending' : 'descending') : 'none');
        const b = h.querySelector('button.sort');
        if (b) b.textContent = b.textContent.replace(/ [▲▼]$/, '') + (on ? (state.dir > 0 ? ' ▲' : ' ▼') : '');
      });
    });
  });
}
</script>
</body></html>
