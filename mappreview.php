<?php
// A picture of a map, seen from above: mappreview.php?id=<map id> (the lobby shows it under the map list).
// Drawn from the map's own files the first time it is asked for, the way the in-game map screen draws
// it (port/platform/map_web.cpp gta2_port_map_render_rows): each block shows its topmost lid, rotated
// and flipped as the map says, and see-through "flat" lids (fences, rails) show the lid below.
// The pictures are kept in maps/.previews/ (a replaced map's files differ, so it is drawn again).
// From the command line: php mappreview.php [ids...] draws them all (or those) ahead of time.

const PREVIEW_MAX = 512; // the picture's longer side at most, in pixels
const PREVIEW_STOCK = [   // the original game's maps (web/net.js DISTRICTS)
    'downtown' => ['wil-multi.gmp', 'wil.sty'], 'residential' => ['ste.gmp', 'ste.sty'], 'industrial' => ['bil-multi.gmp', 'bil.sty'],
    'tinytown' => ['mp1-comp.gmp', 'bil.sty'], 'hiddensurprise' => ['mp2-comp.gmp', 'wil.sty'], 'faceoff' => ['mp5-comp.gmp', 'ste.sty'],
];

/** A data file, from its folder or the game's (either may be gzipped as <name>.gz); null when missing. */
function preview_file(array $dirs, string $name): ?string {
    if ($name === '' || strpos($name, '..') !== false) return null;
    foreach ($dirs as $d) {
        $f = "$d/$name";
        if (is_file("$f.gz")) return "$f.gz";
        if (is_file($f)) return $f;
    }
    return null;
}

function preview_read(string $path): string {
    $s = (string)file_get_contents($path);
    if (substr($s, 0, 2) === "\x1f\x8b") $s = (string)gzdecode($s);
    return $s;
}

/** [gmp path, sty path] for a map id, or null. */
function preview_sources(string $id): ?array {
    $data = __DIR__ . '/gamedata/data';
    if (isset(PREVIEW_STOCK[$id])) {
        [$gmp, $sty] = PREVIEW_STOCK[$id];
        $g = preview_file([$data], $gmp); $s = preview_file([$data], $sty);
        return $g && $s ? [$g, $s] : null;
    }
    $list = json_decode((string)@file_get_contents(__DIR__ . '/maps/maps.json'), true);
    foreach (($list['maps'] ?? []) as $m) {
        if (($m['id'] ?? null) !== $id || !is_string($m['dir'] ?? null) || strpos($m['dir'], '..') !== false) continue;
        $own = __DIR__ . '/maps/' . $m['dir'];
        $g = preview_file([$own, $data], strtolower((string)($m['gmp'] ?? '')));
        $s = preview_file([$own, $data], strtolower((string)($m['sty'] ?? '')));
        return $g && $s ? [$g, $s] : null;
    }
    return null;
}

/** The chunks of a GBMP/GBST file: type => [offset, size] (the first of each type). */
function preview_chunks(string $d): array {
    $out = [];
    for ($at = 6, $n = strlen($d); $at + 8 <= $n; ) {
        $type = substr($d, $at, 4);
        $size = unpack('V', $d, $at + 4)[1];
        if (!isset($out[$type])) $out[$type] = [$at + 8, $size];
        $at += 8 + $size;
    }
    return $out;
}

/**
 * Each column's lids, top down (lid words, 0 for none skipped): [y * 256 + x => [lid, ...]].
 * Reads the uncompressed (UMAP) and both compressed (DMAP 32-bit, CMAP 16-bit) layouts.
 */
function preview_columns(string $gmp): array {
    if (substr($gmp, 0, 4) !== 'GBMP') throw new RuntimeException('not a GTA2 map');
    $c = preview_chunks($gmp);
    $cols = [];
    if (isset($c['DMAP']) || isset($c['CMAP'])) {
        $wide = isset($c['DMAP']);
        [$at] = $c[$wide ? 'DMAP' : 'CMAP'];
        $w = $wide ? 4 : 2; $fmt = $wide ? 'V' : 'v';
        $base = array_values(unpack("$fmt*", substr($gmp, $at, 65536 * $w)));
        $at += 65536 * $w;
        $words = unpack($fmt, $gmp, $at)[1];
        $colAt = $at + $w;
        $blocksAt = $colAt + $words * $w + $w; // (after the block count)
        $seen = [];
        foreach ($base as $i => $o) {
            if (!isset($seen[$o])) {
                $p = $colAt + $o * $w;
                $height = ord($gmp[$p]); $offset = ord($gmp[$p + 1]);
                $p += $wide ? 4 : 2;
                $lids = [];
                for ($z = $height - 1; $z >= $offset; $z--) {
                    $b = unpack($fmt, $gmp, $p + ($z - $offset) * $w)[1];
                    $lid = unpack('v', $gmp, $blocksAt + $b * 12 + 8)[1];
                    if ($z < 8 && ($lid & 0x3FF)) $lids[] = $lid;
                }
                $seen[$o] = $lids;
            }
            if ($seen[$o]) $cols[$i] = $seen[$o];
        }
    } elseif (isset($c['UMAP'])) {
        [$at] = $c['UMAP'];
        for ($i = 0; $i < 65536; $i++) {
            $lids = [];
            for ($z = 7; $z >= 0; $z--) {
                $lid = unpack('v', $gmp, $at + ($z * 65536 + $i) * 12 + 8)[1];
                if ($lid & 0x3FF) $lids[] = $lid;
            }
            if ($lids) $cols[$i] = $lids;
        }
    } else {
        throw new RuntimeException('no map data');
    }
    return $cols;
}

/** The PNG of a map (RGBA, transparent where there is nothing), cropped to its blocks. */
function preview_render(string $gmp, string $sty, int $max = PREVIEW_MAX): string {
    if (substr($sty, 0, 4) !== 'GBST') throw new RuntimeException('not a GTA2 style');
    $cols = preview_columns($gmp);
    $sc = preview_chunks($sty);
    foreach (['TILE', 'PALX', 'PPAL'] as $need) if (!isset($sc[$need])) throw new RuntimeException("style has no $need");
    [$tileAt, $tileSize] = $sc['TILE'];
    [$palxAt] = $sc['PALX'];
    [$ppalAt, $ppalSize] = $sc['PPAL'];
    $tiles = intdiv($tileSize, 4096);
    // the columns: a tile the style has (the game ignores 993 and up), solid lids end a column
    $x0 = $y0 = 256; $x1 = $y1 = -1;
    foreach ($cols as $i => $lids) {
        $keep = [];
        foreach ($lids as $lid) {
            $t = $lid & 0x3FF;
            if ($t > 992 || $t >= $tiles) continue;
            $keep[] = $lid & 0xF3FF; // (not the lighting bits)
            if (!(($lid >> 12) & 1)) break;
        }
        if (!$keep) { unset($cols[$i]); continue; }
        $cols[$i] = $keep;
        $x = $i & 255; $y = $i >> 8;
        if ($x < $x0) $x0 = $x; if ($x > $x1) $x1 = $x;
        if ($y < $y0) $y0 = $y; if ($y > $y1) $y1 = $y;
    }
    if ($x1 < 0) throw new RuntimeException('the map is empty');
    // a map laid on a sea of one ground (or water) block: the picture keeps to the part that is not,
    // with a few blocks of it around
    $key = function (int $x, int $y) use (&$cols): string { $i = $y * 256 + $x; return isset($cols[$i]) ? implode(',', $cols[$i]) : ''; };
    $filler = $key($x0, $y0);
    $plainRow = function (int $y) use ($key, $filler, &$x0, &$x1): bool { for ($x = $x0; $x <= $x1; $x++) if ($key($x, $y) !== $filler) return false; return true; };
    $plainCol = function (int $x) use ($key, $filler, &$y0, &$y1): bool { for ($y = $y0; $y <= $y1; $y++) if ($key($x, $y) !== $filler) return false; return true; };
    [$a0, $b0, $a1, $b1] = [$x0, $y0, $x1, $y1];
    while ($y0 < $y1 && $plainRow($y0)) $y0++;
    while ($y1 > $y0 && $plainRow($y1)) $y1--;
    while ($x0 < $x1 && $plainCol($x0)) $x0++;
    while ($x1 > $x0 && $plainCol($x1)) $x1--;
    $x0 = max($a0, $x0 - 4); $y0 = max($b0, $y0 - 4); $x1 = min($a1, $x1 + 4); $y1 = min($b1, $y1 + 4);
    $span = max($x1 - $x0 + 1, $y1 - $y0 + 1);
    $px = 16;
    while ($px > 1 && $span * $px > $max) $px >>= 1;
    $step = intdiv(64, $px);
    $pal = []; // tile => [index => [r, g, b]]
    $palette = function (int $t) use (&$pal, $sty, $palxAt, $ppalAt, $ppalSize): array {
        if (isset($pal[$t])) return $pal[$t];
        $phys = unpack('v', $sty, $palxAt + $t * 2)[1];
        $base = $ppalAt + ($phys >> 6) * 65536 + ($phys & 63) * 4;
        $p = [];
        for ($i = 0; $i < 256; $i++) {
            $o = $base + $i * 256;
            $p[$i] = $o + 3 < $ppalAt + $ppalSize ? [ord($sty[$o + 2]), ord($sty[$o + 1]), ord($sty[$o])] : [0, 0, 0];
        }
        return $pal[$t] = $p;
    };
    // a column's picture (px rows of px RGBA pixels), the same for every column with the same lids
    $cache = [];
    $empty = str_repeat("\0", $px * 4);
    $block = function (array $lids) use (&$cache, $palette, $sty, $tileAt, $px, $step, $empty): array {
        $key = implode(',', $lids);
        if (isset($cache[$key])) return $cache[$key];
        $layers = [];
        foreach ($lids as $lid) {
            $t = $lid & 0x3FF;
            $layers[] = [$tileAt + ($t >> 4) * 65536 + (($t >> 2) & 3) * 64 * 256 + ($t & 3) * 64, $palette($t), ($lid >> 14) & 3, ($lid >> 13) & 1, ($lid >> 12) & 1];
        }
        $count = count($layers);
        $total = $step * $step;
        $rows = [];
        for ($y = 0; $y < $px; $y++) {
            $row = '';
            for ($x = 0; $x < $px; $x++) {
                $r = $g = $b = $n = 0;
                for ($sy = 0; $sy < $step; $sy++) {
                    $v = $y * $step + $sy;
                    for ($sx = 0; $sx < $step; $sx++) {
                        $u = $x * $step + $sx;
                        foreach ($layers as $l => [$at, $p, $rot, $flip, $flat]) {
                            // destination texel -> tile texel: undo the rotation, then the flip
                            switch ($rot) {
                                case 1: $tu = $v; $tv = 63 - $u; break;
                                case 2: $tu = 63 - $u; $tv = 63 - $v; break;
                                case 3: $tu = 63 - $v; $tv = $u; break;
                                default: $tu = $u; $tv = $v;
                            }
                            if ($flip) $tu = 63 - $tu;
                            $index = ord($sty[$at + $tv * 256 + $tu]);
                            if ($index === 0 && $flat) {
                                if ($l + 1 < $count) continue; // see-through: the lid below
                                break;                         // see-through, nothing below
                            }
                            [$cr, $cg, $cb] = $p[$index];
                            $r += $cr; $g += $cg; $b += $cb; $n++;
                            break;
                        }
                    }
                }
                $row .= $n ? chr(intdiv($r, $n)) . chr(intdiv($g, $n)) . chr(intdiv($b, $n)) . chr(intdiv($n * 255, $total)) : "\0\0\0\0";
            }
            $rows[] = $row;
        }
        return $cache[$key] = $rows;
    };
    $raw = '';
    for ($by = $y0; $by <= $y1; $by++) {
        $lines = array_fill(0, $px, '');
        for ($bx = $x0; $bx <= $x1; $bx++) {
            $i = $by * 256 + $bx;
            if (!isset($cols[$i])) {
                for ($y = 0; $y < $px; $y++) $lines[$y] .= $empty;
                continue;
            }
            $pic = $block($cols[$i]);
            for ($y = 0; $y < $px; $y++) $lines[$y] .= $pic[$y];
        }
        foreach ($lines as $line) $raw .= "\0" . $line; // (filter: none)
    }
    return preview_png(($x1 - $x0 + 1) * $px, ($y1 - $y0 + 1) * $px, $raw);
}

function preview_png(int $w, int $h, string $raw): string {
    $chunk = function (string $type, string $data): string {
        return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    };
    return "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', $w, $h, 8, 6, 0, 0, 0))
        . $chunk('IDAT', (string)gzcompress($raw, 9)) . $chunk('IEND', '');
}

/** The kept picture for a map id (drawn now if there is none for its current files), or null. */
function map_preview(string $id): ?string {
    if (!preg_match('/^[a-z0-9_-]{1,64}$/', $id)) return null;
    $src = preview_sources($id);
    if (!$src) return null;
    // a replaced map has other files: its picture is drawn again
    $stamp = substr(md5(implode('|', array_map(function ($f) { return basename($f) . ':' . filesize($f) . ':' . filemtime($f); }, $src))), 0, 10);
    $dir = __DIR__ . '/maps/.previews';
    $file = "$dir/$id-$stamp.png";
    if (is_file($file)) return $file;
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $lock = @fopen("$dir/.lock", 'c');
    if ($lock) flock($lock, LOCK_EX); // one drawing at a time
    try {
        if (is_file($file)) return $file;
        @ini_set('memory_limit', '512M');
        @set_time_limit(120);
        $png = preview_render(preview_read($src[0]), preview_read($src[1]));
        foreach (glob("$dir/$id-*.png") ?: [] as $old) @unlink($old); // the previous version's
        $tmp = "$file.tmp" . getmypid();
        if (@file_put_contents($tmp, $png) === false || !@rename($tmp, $file)) return null;
        return $file;
    } finally {
        if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
    }
}

if (PHP_SAPI === 'cli' && realpath($argv[0] ?? '') === __FILE__) {
    $ids = array_slice($argv, 1);
    if (!$ids) {
        $ids = array_keys(PREVIEW_STOCK);
        $list = json_decode((string)@file_get_contents(__DIR__ . '/maps/maps.json'), true);
        foreach (($list['maps'] ?? []) as $m) if (is_string($m['id'] ?? null)) $ids[] = $m['id'];
    }
    $failed = 0;
    foreach ($ids as $id) {
        $t = microtime(true);
        try {
            $f = map_preview($id);
            if (!$f) throw new RuntimeException('no such map, or its files are missing');
            [$w, $h] = array_values(unpack('N2', (string)file_get_contents($f, false, null, 16, 8)));
            printf("%-32s %4dx%-4d %6.1f KB %5.2f s\n", $id, $w, $h, filesize($f) / 1024, microtime(true) - $t);
        } catch (Throwable $e) {
            $failed++;
            printf("%-32s FAILED: %s\n", $id, $e->getMessage());
        }
    }
    exit($failed ? 1 : 0);
}
if (PHP_SAPI === 'cli') return; // (included)

$file = map_preview((string)($_GET['id'] ?? ''));
if (!$file) {
    http_response_code(404);
    header('Cache-Control: public, max-age=300');
    exit;
}
header('Content-Type: image/png');
header('Content-Length: ' . filesize($file));
header('Cache-Control: public, max-age=86400');
header('ETag: "' . basename($file, '.png') . '"');
readfile($file);
