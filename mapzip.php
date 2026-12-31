<?php
// All of a community map's files as a .zip, for anyone: mapzip.php?id=<map id>
// (the lobby and maps.php link to it), or every map's in one, a folder each: mapzip.php?all. It holds the files the game fetches to play the map, and what
// only this download has: the map's .txt and .mis files and its .mmp files (maps.json "docs"). A map
// listed without its .mmp files gets ones written here, so the zip works in the original game: it
// unpacks into GTA2's data folder. The game's own files that a map uses are not in it.
//
// The maps are kept gzipped, and a .zip holds the same compressed data: it is sent as it is, so no
// ZipArchive, temporary file or compressing is needed. The same maps give the same .zip, so a browser
// can go on with a download that was cut off (Range).

declare(strict_types=1);

function zip_fail(int $code, string $text): void {
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    echo $text;
    exit;
}

/** A file name inside a map's folder: no way out of it, and nothing hidden. */
function zip_name($name): ?string {
    if (!is_string($name) || $name === '' || strlen($name) > 200 || preg_match('/[\x00-\x1F\\\\:]/', $name)) return null;
    foreach (explode('/', $name) as $p) if ($p === '' || $p[0] === '.') return null;
    return $name;
}

/** The scripts of a listed map: player count => file (as web/net.js loadMaps reads them; 0: any count). */
function zip_scripts(array $m): array {
    if (isset($m['scrs']) && is_array($m['scrs'])) return $m['scrs'];
    $scr = (string)($m['scr'] ?? '');
    if (strpos($scr, '{n}') === false) return [(int)($m['players'] ?? 0) => $scr];
    $out = [];
    for ($n = 1; $n <= min(6, (int)($m['players'] ?? 6)); $n++) $out[$n] = str_replace('{n}', (string)$n, $scr);
    return $out;
}

/** What goes into the .zip for a file on disk: its data (from an offset), method, crc and sizes; null when missing. */
function zip_source(string $path): ?array {
    if (is_file("$path.gz")) {
        $path .= '.gz';
        $size = (int)filesize($path);
        $f = fopen($path, 'rb');
        $head = $f ? (string)fread($f, 10) : '';
        // a plain gzip header (no name or comment in it) is 10 bytes; the crc and size are the last 8
        if ($size >= 18 && substr($head, 0, 4) === "\x1f\x8b\x08\x00") {
            fseek($f, -8, SEEK_END);
            $end = unpack('Vcrc/Vsize', (string)fread($f, 8));
            fclose($f);
            return ['path' => $path, 'at' => 10, 'method' => 8, 'crc' => $end['crc'], 'packed' => $size - 18, 'size' => $end['size'], 'time' => (int)filemtime($path)];
        }
        if ($f) fclose($f);
        $data = @gzdecode((string)file_get_contents($path));
        return $data === false ? null : zip_text($data, (int)filemtime($path));
    }
    if (!is_file($path)) return null;
    $size = (int)filesize($path);
    return ['path' => $path, 'at' => 0, 'method' => 0, 'crc' => hexdec(hash_file('crc32b', $path)), 'packed' => $size, 'size' => $size, 'time' => (int)filemtime($path)];
}

function zip_text(string $data, int $time): array {
    return ['data' => $data, 'method' => 0, 'crc' => crc32($data), 'packed' => strlen($data), 'size' => strlen($data), 'time' => $time];
}

/** What the .zip of a listed map holds: name => source; none when its files are missing. */
function map_files(array $map): array {
    if (!preg_match('/^[A-Za-z0-9_-]+$/', (string)($map['dir'] ?? ''))) return [];
    $dir = __DIR__ . '/maps/' . $map['dir'];
    $own = array_flip(array_filter((array)($map['gameFiles'] ?? []), 'is_string'));   // the game's own files
    $scripts = zip_scripts($map);
    $names = array_merge([$map['gmp'] ?? '', $map['sty'] ?? '', $map['gxt'] ?? ''], array_values($scripts), (array)($map['extra'] ?? []));
    $files = [];
    $add = function (string $as, string $name) use (&$files, $dir) {
        if (isset($files[$as])) return;
        $source = zip_source("$dir/$name");
        if ($source) $files[$as] = $source;
    };
    foreach ($names as $n) if (($n = zip_name($n)) !== null && !isset($own[$n])) $add($n, $n);
    foreach ((array)($map['docs'] ?? []) as $n) if (($n = zip_name($n)) !== null) $add($n, "docs/$n");
    // (maps from before "docs": a readme put next to the map's files by hand)
    foreach (glob("$dir/*") ?: [] as $f) if (preg_match('/^([^\/]+\.(?:txt|mis|mmp))(?:\.gz)?$/', basename($f), $x)) $add($x[1], $x[1]);
    if (!$files || preg_grep('/\.mmp$/', array_keys($files))) return $files;
    // the .mmp files that tell the original game about the map, one for each player count
    $time = max(array_column($files, 'time'));
    $label = preg_replace('/[\x00-\x1F\x7F]/', '', (string)($map['label'] ?? $map['id']));
    foreach ($scripts as $n => $scr) {
        $n = (int)$n;
        if (zip_name($scr) === null) continue;
        $text = "[MapFiles]\r\nGMPFile = " . ($map['gmp'] ?? '') . "\r\nSTYFile = " . ($map['sty'] ?? '') . "\r\nSCRFile = $scr\r\n"
            . (!empty($map['gxt']) ? "GXTFile = {$map['gxt']}\r\n" : '') . (!empty($map['handling']) ? "GCIFile = {$map['handling']}\r\n" : '')
            . "Description = $label" . ($n ? " {$n}player" : '') . "\r\nPlayerCount = " . ($n ?: 6) . "\r\n";
        $files[$map['dir'] . ($n ? "-{$n}p" : '') . '.mmp'] = zip_text($text, $time);
    }
    return $files;
}

$list = json_decode((string)@file_get_contents(__DIR__ . '/maps/maps.json'), true);
$maps = array_filter((array)($list['maps'] ?? []), function ($m) { return is_array($m) && preg_match('/^[A-Za-z0-9_-]+$/', (string)($m['id'] ?? '')); });
@set_time_limit(0);
$files = [];
if (isset($_GET['all'])) {
    $title = 'gta2web-maps';
    foreach ($maps as $m) foreach (map_files($m) as $name => $s) $files[$m['id'] . '/' . $name] = $s;
    if (!$files) zip_fail(404, 'There are no maps on this site.');
    if (count($files) > 65535) zip_fail(500, 'Too many files for one .zip.');
} else {
    $title = (string)($_GET['id'] ?? '');
    $map = null;
    foreach ($maps as $m) if ($m['id'] === $title) { $map = $m; break; }
    if (!$map) zip_fail(404, 'No such map.');
    $files = map_files($map);
    if (!$files) zip_fail(404, 'The files of this map are missing on this site.');
}

// the .zip: each file after its header, then the list of them all
$parts = [];   // [text] or [a source's data], in order
$central = '';
$at = 0;
foreach ($files as $name => $s) {
    $name = (string)$name;
    $t = getdate(max($s['time'], 315619200));   // (a .zip's dates start in 1980)
    $dos = pack('vv', ($t['hours'] << 11) | ($t['minutes'] << 5) | ($t['seconds'] >> 1), (($t['year'] - 1980) << 9) | ($t['mon'] << 5) | $t['mday']);
    // needs version 2.0; flag 0x800: the name is UTF-8
    $common = pack('vvv', 20, 0x800, $s['method']) . $dos . pack('VVVvv', $s['crc'], $s['packed'], $s['size'], strlen($name), 0);
    $head = "PK\x03\x04" . $common . $name;
    $central .= "PK\x01\x02" . pack('v', 20) . $common . pack('vvvVV', 0, 0, 0, 0, $at) . $name;
    $parts[] = zip_text($head, 0);
    $parts[] = $s;
    $at += strlen($head) + $s['packed'];
}
if ($at + strlen($central) > 0xFFFFFFFF - 22) zip_fail(500, 'Too large for one .zip.');   // (4 GB)
$end = $central . "PK\x05\x06" . pack('vvvvVVv', 0, 0, count($files), count($files), strlen($central), $at, 0);
$parts[] = zip_text($end, 0);
$total = $at + strlen($end);
$tag = '"' . md5($end) . '"';   // (every name, size and checksum is in there)

// the part asked for: all of it, or from where a download was cut off
$from = 0;
$to = $total - 1;
$range = (string)($_SERVER['HTTP_RANGE'] ?? '');
if ($range !== '' && preg_match('/^bytes=(\d*)-(\d*)$/', $range, $r) && $r[1] . $r[2] !== '' && ($_SERVER['HTTP_IF_RANGE'] ?? $tag) === $tag) {
    if ($r[1] === '') $from = max(0, $total - (int)$r[2]);
    else {
        $from = (int)$r[1];
        if ($r[2] !== '') $to = min($to, (int)$r[2]);
    }
    if ($from > $to) {
        header("Content-Range: bytes */$total");
        zip_fail(416, 'Not in this file.');
    }
    http_response_code(206);
    header("Content-Range: bytes $from-$to/$total");
}

@ini_set('zlib.output_compression', '0');
while (ob_get_level()) ob_end_clean();
header('Content-Type: application/zip');
header('Content-Disposition: attachment; filename="' . $title . '.zip"');
header('Content-Length: ' . ($to - $from + 1));
header('Accept-Ranges: bytes');
header('ETag: ' . $tag);
header('Cache-Control: no-cache');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') exit;
$at = 0;
foreach ($parts as $s) {
    $skip = max(0, $from - $at);                      // of this part, before what was asked for
    $left = min($s['packed'], $to - $at + 1) - $skip; // and how much of it to send
    $at += $s['packed'];
    if ($left <= 0) continue;
    if (isset($s['data'])) { echo substr($s['data'], $skip, $left); continue; }
    $f = fopen($s['path'], 'rb');
    if (!$f) exit;   // (cut short: the browser sees that from the length)
    fseek($f, $s['at'] + $skip);
    for (; $left > 0 && !connection_aborted(); $left -= strlen($piece)) {
        $piece = fread($f, min($left, 262144));
        if ($piece === false || $piece === '') exit;
        echo $piece;
        flush();
    }
    fclose($f);
    if (connection_aborted()) exit;
}
