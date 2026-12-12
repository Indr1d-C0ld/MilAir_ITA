<?php
/**
 * L'immagine da condividere di un contatto, 1200×630 (anteprima di X e Telegram):
 * a sinistra la cartina di «Dove ha volato» nel periodo scelto, inquadrata sulla
 * traccia; a destra identita', numeri e le immagini del modello (foto, sagoma,
 * disegno tecnico). Mai la foto reale dell'esemplare: vedi condividi_lib.php.
 *
 *   condividi_immagine.php/it/30/4d03c2.png
 *
 * Le tile della cartina (Esri, come sulla mappa del sito) e l'immagine finita
 * stanno in RAM (MILAIR_RAM/cache/condividi): la prima richiesta costa qualche
 * secondo, le altre niente. Tetti orari per tile e immagini nuove.
 */
require_once __DIR__ . '/percorsi.php';
$parti = null;
if (preg_match('#^/(it|en)/#', (string)($_SERVER['PATH_INFO'] ?? ''), $m)) define('MILAIR_LINGUA_FORZATA', $m[1]);
require_once __DIR__ . '/lingua_lib.php';
require_once __DIR__ . '/condividi_lib.php';
require_once __DIR__ . '/ps_lib.php';

const CI_L = 1200, CI_A = 630, CI_MAPPA = 700;       // larghezza della cartina
const CI_DURATA = 600;                                // l'immagine finita vale 10 minuti
const CI_MAX_NUOVE_ORA = 150;                         // immagini nuove all'ora, in tutto
const CI_MAX_TILE_ORA = 3000;                         // tile scaricate all'ora, in tutto
const CI_TILE = [
    'base' => 'https://server.arcgisonline.com/ArcGIS/rest/services/Canvas/World_Dark_Gray_Base/MapServer/tile/%d/%d/%d',
    'nomi' => 'https://server.arcgisonline.com/ArcGIS/rest/services/Canvas/World_Dark_Gray_Reference/MapServer/tile/%d/%d/%d',
];
const CI_CARATTERI = [
    'sans' => ['/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf'],
    'sansb' => ['/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf'],
    'mono' => ['/usr/share/fonts/truetype/dejavu/DejaVuSansMono.ttf'],
    'monob' => ['/usr/share/fonts/truetype/dejavu/DejaVuSansMono-Bold.ttf'],
];

function ci_esci(int $codice): never { http_response_code($codice); header('Cache-Control: no-store'); exit; }

$parti = condividi_percorso();
if (!$parti || !function_exists('imagecreatetruecolor') || !function_exists('imagettftext')) ci_esci($parti ? 501 : 404);
[$lingua, $giorni, $hex] = $parti;

$cartella = MILAIR_RAM . '/cache/condividi';
@mkdir($cartella . '/tile', 0775, true);
$fileCache = "$cartella/$lingua-$giorni-$hex.png";
if (is_file($fileCache) && time() - filemtime($fileCache) < CI_DURATA) ci_manda($fileCache);

/** Un contatore orario in RAM: false se il tetto e' raggiunto. */
function ci_conta(string $nome, int $max, int $quanti = 1): bool {
    $f = MILAIR_RAM . "/cache/condividi/.$nome-" . gmdate('YmdH');
    $n = (int)@file_get_contents($f);
    if ($n + $quanti > $max) return false;
    if ($n === 0) foreach (glob(MILAIR_RAM . "/cache/condividi/.$nome-*") ?: [] as $v) if ($v !== $f) @unlink($v);
    @file_put_contents($f, (string)($n + $quanti), LOCK_EX);
    return true;
}
function ci_manda(string $f): never {
    header('Content-Type: image/png');
    header('Cache-Control: public, max-age=' . CI_DURATA);
    header('X-Robots-Tag: noindex');
    header('Content-Length: ' . filesize($f));
    readfile($f);
    exit;
}

$db = new SQLite3(EVENTS_DB_PATH, SQLITE3_OPEN_READONLY);
$db->busyTimeout(5000);
$c = condividi_contatto($db, $hex);
if (!$c) ci_esci(404);
if (!ci_conta('nuove', CI_MAX_NUOVE_ORA)) ci_esci(429);
$punti = array_values(traccia_punti($db, $hex, $giorni > 0 ? time() - $giorni * 86400 : 0));
$schemi = [];
if ($db->querySingle("SELECT 1 FROM main.sqlite_master WHERE type='table' AND name='schemi'")) {
    $st = $db->prepare("SELECT tipo, lat, lon, raggio_nm FROM main.schemi WHERE hex = :h AND lat IS NOT NULL AND rilevato_utc >= :da");
    $st->bindValue(':h', $hex);
    $st->bindValue(':da', $giorni > 0 ? gmdate('Y-m-d H:i:s', time() - $giorni * 86400) . ' UTC' : '0');
    $r = $st->execute();
    while ($s = $r->fetchArray(SQLITE3_ASSOC)) $schemi[] = $s;
}

function ci_font(string $k): ?string {
    foreach (CI_CARATTERI[$k] as $f) if (is_file($f)) return $f;
    return null;
}
function ci_colore($im, string $hex, int $alfa = 0): int {
    $h = ltrim($hex, '#');
    return imagecolorallocatealpha($im, hexdec(substr($h, 0, 2)), hexdec(substr($h, 2, 2)), hexdec(substr($h, 4, 2)), $alfa);
}
/** Testo; se non sta in $max pixel, si accorcia con «…». Restituisce la larghezza. */
function ci_testo($im, string $font, float $corpo, int $x, int $y, string $colore, string $s, int $max = 0): int {
    $f = ci_font($font);
    if (!$f) { imagestring($im, 3, $x, $y - 12, $s, ci_colore($im, $colore)); return strlen($s) * 7; }
    $largo = fn($t) => (int)(imagettfbbox($corpo, 0, $f, $t)[2] ?? 0);
    if ($max > 0 && $largo($s) > $max) {
        while (mb_strlen($s) > 1 && $largo($s . '…') > $max) $s = mb_substr($s, 0, -1);
        $s = rtrim($s) . '…';
    }
    imagettftext($im, $corpo, 0, $x, $y, ci_colore($im, $colore), $f, $s);
    return $largo($s);
}

/**
 * Le sagome sono BMP a 32 bit (intestazione V5), che GD non legge: si leggono a mano.
 * Pixel BGRA, righe dal basso salvo altezza negativa.
 */
function ci_bmp(string $f) {
    $d = (string)@file_get_contents($f);
    if (strlen($d) < 54 || substr($d, 0, 2) !== 'BM') return false;
    $h = unpack('Voff', substr($d, 10, 4)) + unpack('Vw/lh/vpiani/vbpp', substr($d, 18, 12));
    if (!in_array($h['bpp'], [24, 32], true) || $h['w'] < 1 || $h['w'] > 4000 || abs($h['h']) > 4000) return @imagecreatefrombmp($f);
    $w = $h['w']; $alto = abs($h['h']); $b = $h['bpp'] / 8; $riga = (int)(ceil($w * $b / 4) * 4);
    if (strlen($d) < $h['off'] + $riga * $alto) return false;
    $im = imagecreatetruecolor($w, $alto);
    imagefill($im, 0, 0, imagecolorallocate($im, 255, 255, 255));
    for ($y = 0; $y < $alto; $y++) {
        $o = $h['off'] + ($h['h'] > 0 ? $alto - 1 - $y : $y) * $riga;
        for ($x = 0; $x < $w; $x++) {
            $p = $o + $x * $b;
            $a = $b === 4 ? ord($d[$p + 3]) : 255;
            if ($a === 0) continue;                                     // trasparente: resta il bianco
            $k = $a / 255;                                              // sul bianco
            imagesetpixel($im, $x, $y, imagecolorallocate($im, (int)(255 - (255 - ord($d[$p + 2])) * $k), (int)(255 - (255 - ord($d[$p + 1])) * $k), (int)(255 - (255 - ord($d[$p])) * $k)));
        }
    }
    return $im;
}

// --- La cartina -------------------------------------------------------------
function ci_px(float $lat, float $lon, int $z): array {
    $n = 256 * (2 ** $z);
    $lat = max(-85.0, min(85.0, $lat));
    $s = sin(deg2rad($lat));
    return [($lon + 180) / 360 * $n, (0.5 - log((1 + $s) / (1 - $s)) / (4 * M_PI)) * $n];
}

$pos = array_values(array_filter($punti, fn($p) => is_numeric($p['lat']) && is_numeric($p['lon'])));
$lats = array_map(fn($p) => (float)$p['lat'], $pos);
$lons = array_map(fn($p) => (float)$p['lon'], $pos);
foreach ($schemi as $s) { $lats[] = (float)$s['lat']; $lons[] = (float)$s['lon']; }
$margine = 46;
if ($lats) {
    $z = 3;
    for ($zz = 10; $zz >= 3; $zz--) {
        [$x1, $y1] = ci_px(max($lats), min($lons), $zz);
        [$x2, $y2] = ci_px(min($lats), max($lons), $zz);
        if ($x2 - $x1 <= CI_MAPPA - 2 * $margine && $y2 - $y1 <= CI_A - 2 * $margine - 40) { $z = $zz; break; }
    }
    if (count($pos) <= 1 && !$schemi) $z = 8;
    [$x1, $y1] = ci_px(max($lats), min($lons), $z);
    [$x2, $y2] = ci_px(min($lats), max($lons), $z);
    $cx = ($x1 + $x2) / 2; $cy = ($y1 + $y2) / 2 + 14;
} else {
    $z = is_numeric($c['lat']) ? 7 : 5;
    [$cx, $cy] = ci_px(is_numeric($c['lat']) ? (float)$c['lat'] : 42.5, is_numeric($c['lon']) ? (float)$c['lon'] : 12.5, $z);
}
$sx = $cx - CI_MAPPA / 2; $sy = $cy - CI_A / 2;

/** Le tile che servono, scaricate insieme (curl_multi) se non sono gia' in RAM. */
function ci_tile(array $chiavi): array {
    $out = []; $mancano = [];
    foreach ($chiavi as $k) {
        [$strato, $z, $x, $y] = $k;
        $f = MILAIR_RAM . "/cache/condividi/tile/$strato-$z-$x-$y";
        if (is_file($f) && time() - filemtime($f) < 7 * 86400) $out[implode('/', $k)] = $f;
        else $mancano[implode('/', $k)] = [$f, sprintf(CI_TILE[$strato], $z, $y, $x)];
    }
    if ($mancano && ci_conta('tile', CI_MAX_TILE_ORA, count($mancano))) {
        $mh = curl_multi_init(); $ch = [];
        foreach ($mancano as $k => [$f, $u]) {
            $h = curl_init($u);
            curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 12, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_USERAGENT => 'MilAirITA/1.4']);
            curl_multi_add_handle($mh, $h); $ch[$k] = $h;
        }
        do { $st = curl_multi_exec($mh, $attive); if ($attive) curl_multi_select($mh, 1.0); } while ($attive && $st === CURLM_OK);
        foreach ($ch as $k => $h) {
            $dati = curl_multi_getcontent($h);
            if (curl_getinfo($h, CURLINFO_HTTP_CODE) === 200 && $dati && @imagecreatefromstring($dati)) {
                @file_put_contents($mancano[$k][0], $dati);
                $out[$k] = $mancano[$k][0];
            }
            curl_multi_remove_handle($mh, $h); curl_close($h);
        }
        curl_multi_close($mh);
    }
    return $out;
}

$mappa = imagecreatetruecolor(CI_MAPPA, CI_A);
imagefill($mappa, 0, 0, ci_colore($mappa, '#262626'));
$n = 2 ** $z;
$tx0 = (int)floor($sx / 256); $tx1 = (int)floor(($sx + CI_MAPPA - 1) / 256);
$ty0 = max(0, (int)floor($sy / 256)); $ty1 = min($n - 1, (int)floor(($sy + CI_A - 1) / 256));
$chiavi = [];
foreach (['base', 'nomi'] as $strato) for ($tx = $tx0; $tx <= $tx1; $tx++) for ($ty = $ty0; $ty <= $ty1; $ty++) $chiavi[] = [$strato, $z, (($tx % $n) + $n) % $n, $ty];
$tile = ci_tile($chiavi);
foreach (['base', 'nomi'] as $strato) {
    for ($tx = $tx0; $tx <= $tx1; $tx++) for ($ty = $ty0; $ty <= $ty1; $ty++) {
        $k = "$strato/$z/" . ((($tx % $n) + $n) % $n) . "/$ty";
        if (!isset($tile[$k]) || !($t = @imagecreatefromstring((string)file_get_contents($tile[$k])))) continue;
        imagecopy($mappa, $t, (int)round($tx * 256 - $sx), (int)round($ty * 256 - $sy), 0, 0, 256, 256);
        imagedestroy($t);
    }
}

// Traccia, schemi e ultima posizione si disegnano al doppio e si riducono: linee morbide
$S = 2;
$g = imagescale($mappa, CI_MAPPA * $S, CI_A * $S, IMG_BILINEAR_FIXED);
imagedestroy($mappa);
imagealphablending($g, true);
$xy = function (float $lat, float $lon) use ($z, $sx, $sy, $S) { [$x, $y] = ci_px($lat, $lon, $z); return [($x - $sx) * $S, ($y - $sy) * $S]; };
foreach ($schemi as $s) {
    [$x, $y] = $xy((float)$s['lat'], (float)$s['lon']);
    [, $ys] = $xy((float)$s['lat'] + max(2, (float)$s['raggio_nm']) / 60, (float)$s['lon']);
    $r = max(10, (int)abs($y - $ys));
    imagefilledellipse($g, (int)$x, (int)$y, 2 * $r, 2 * $r, ci_colore($g, '#f2a33a', 112));
    imagesetthickness($g, 3);
    imageellipse($g, (int)$x, (int)$y, 2 * $r, 2 * $r, ci_colore($g, '#f2a33a', 20));
}
$arancio = ci_colore($g, '#ff6600', 10);
imagesetthickness($g, 5);
for ($i = 1; $i < count($pos); $i++) {
    if ($pos[$i]['t'] - $pos[$i - 1]['t'] > 2700) continue;   // oltre 45 minuti il contatto non era in vista: un altro volo
    [$a1, $b1] = $xy((float)$pos[$i - 1]['lat'], (float)$pos[$i - 1]['lon']);
    [$a2, $b2] = $xy((float)$pos[$i]['lat'], (float)$pos[$i]['lon']);
    imageline($g, (int)$a1, (int)$b1, (int)$a2, (int)$b2, $arancio);
}
$passo = max(1, (int)ceil(count($pos) / 250));
foreach ($pos as $i => $p) {
    if ($i % $passo) continue;
    [$x, $y] = $xy((float)$p['lat'], (float)$p['lon']);
    imagefilledellipse($g, (int)$x, (int)$y, 7, 7, $arancio);
}
// L'ultima posizione: una freccia ambra nella direzione della prua
if ($pos || is_numeric($c['lat'])) {
    $u = $pos ? end($pos) : ['lat' => $c['lat'], 'lon' => $c['lon'], 'track' => null];
    [$x, $y] = $xy((float)$u['lat'], (float)$u['lon']);
    $a = deg2rad((float)($u['track'] ?? 0));
    $forma = [[0, -26], [17, 20], [0, 10], [-17, 20]];
    $pt = [];
    foreach ($forma as [$px, $py]) { $pt[] = (int)($x + $px * cos($a) - $py * sin($a)); $pt[] = (int)($y + $px * sin($a) + $py * cos($a)); }
    imagefilledpolygon($g, $pt, ci_colore($g, '#f2a33a'));
    imagesetthickness($g, 3);
    imagepolygon($g, $pt, ci_colore($g, '#0a0f14'));
}
$im = imagecreatetruecolor(CI_L, CI_A);
imagecopyresampled($im, $g, 0, 0, 0, 0, CI_MAPPA, CI_A, CI_MAPPA * $S, CI_A * $S);
imagedestroy($g);
imagealphablending($im, true);

// Didascalia della cartina e attribuzione delle tile
imagefilledrectangle($im, 0, CI_A - 52, CI_MAPPA, CI_A, ci_colore($im, '#0a0f14', 30));
ci_testo($im, 'sansb', 13, 18, CI_A - 27, '#f2a33a', mb_strtoupper(t('Dove ha volato')) . ' · ' . condividi_periodo($giorni), CI_MAPPA - 36);
ci_testo($im, 'sans', 10.5, 18, CI_A - 10, '#9aa9b7', ($pos ? t('%s posizioni', milair_nf(count($pos))) : t('Nessun volo nel periodo: la freccia è l\'ultima posizione nota')) . ($schemi ? ' · ' . t('%d schemi di volo', count($schemi)) : '') . ' · Tiles © Esri — Esri, HERE, Garmin, OpenStreetMap', CI_MAPPA - 36);

// --- Il pannello ------------------------------------------------------------
$X = CI_MAPPA; $W = CI_L - CI_MAPPA; $L = $X + 30; $max = $W - 60;
imagefilledrectangle($im, $X, 0, CI_L, CI_A, ci_colore($im, '#0d141b'));
imagefilledrectangle($im, $X, 0, $X + 3, CI_A, ci_colore($im, '#f2a33a'));
ci_testo($im, 'monob', 12, $L, 38, '#f2a33a', 'MILAIR ITA');
ci_testo($im, 'mono', 11, $L + 105, 38, '#5b6b7a', t('scheda del contatto'));
$w = ci_testo($im, 'monob', 30, $L, 90, '#e8eef3', $c['nome'], $max - 110);
// hex in una cornice
$hx = strtoupper($hex); $xh = $L + $w + 16;
imagerectangle($im, $xh, 64, $xh + 92, 94, ci_colore($im, '#f2a33a'));
ci_testo($im, 'monob', 13, $xh + 12, 86, '#f2a33a', $hx);
ci_testo($im, 'mono', 13, $L, 124, '#cdd7e0', implode(' · ', array_filter([$c['reg'] ? 'Reg ' . $c['reg'] : '', $c['modello'] ? t('Modello') . ' ' . $c['modello'] : ''])), $max);
$riga = trim($c['paese_nome'] . ($c['operatore'] ? ' · ' . t('operatore %s', $c['operatore']) . ($c['operatore_dedotto'] ? ' ≈' : '') : ''));
ci_testo($im, 'sans', 13, $L, 151, '#cdd7e0', $riga, $max - 120);
$colRar = ['Mythic' => '#ff4d6d', 'Legendary' => '#ff9f1c', 'Epic' => '#b48cff', 'Rare' => '#5cc8ff', 'Uncommon' => '#3ddc97', 'Common' => '#9aa9b7'][$c['rarita']] ?? '#9aa9b7';
ci_testo($im, 'monob', 13, CI_L - 30 - 110, 144, $colRar, mb_strtoupper($c['rarita']));
ci_testo($im, 'sans', 8, CI_L - 30 - 110, 158, '#7d8c99', t('rarità %s nell\'archivio', rarita_grado($c['rarita'])), 120);
$y = 178;
if ($c['lista']) {
    $col = $c['lista_colore'] ?: WATCHLIST_COLORE;
    $t = ($c['militare'] ? '◈ ' : '◆ ') . mb_strtoupper($c['lista_nome']);
    $wt = ci_testo($im, 'monob', 11, $L + 10, $y + 21, $col, $t, $max - 20);
    $cornice = ci_colore($im, $col);
    if ($c['militare']) { imagesetstyle($im, [$cornice, $cornice, $cornice, $cornice, IMG_COLOR_TRANSPARENT, IMG_COLOR_TRANSPARENT]); imagerectangle($im, $L, $y + 4, $L + $wt + 20, $y + 29, IMG_COLOR_STYLED); }
    else imagerectangle($im, $L, $y + 4, $L + $wt + 20, $y + 29, $cornice);
    $y += 40;
}
// Numeri, due colonne
$numeri = [
    [t('Primo avvistamento'), condividi_data($c['primo'], 'd/m/Y')],
    [t('Ultimo avvistamento'), condividi_data($c['ultimo'])],
    [t('Giorni distinti'), milair_nf($c['giorni'])],
    [t('Registrazioni'), milair_nf($c['registrazioni'])],
    [t('Quota massima'), $c['quota_max'] ? milair_nf($c['quota_max']) . ' ft' : '—'],
    [t('Velocità massima'), $c['vel_max'] ? $c['vel_max'] . ' kt' : '—'],
];
$riquadro = ci_colore($im, '#1c2733');
foreach ($numeri as $i => [$et, $val]) {
    $cx0 = $L + ($i % 2) * (int)($max / 2 + 6); $cy0 = $y + intdiv($i, 2) * 52;
    imagerectangle($im, $cx0, $cy0, $cx0 + (int)($max / 2) - 6, $cy0 + 45, $riquadro);
    ci_testo($im, 'monob', 14, $cx0 + 12, $cy0 + 22, '#e8eef3', $val, (int)($max / 2) - 30);
    ci_testo($im, 'sans', 9, $cx0 + 12, $cy0 + 38, '#7d8c99', mb_strtoupper($et), (int)($max / 2) - 30);
}
$y += 3 * 52 + 6;

// Le immagini del modello (quelle che il sito tiene in copia; mai la foto reale)
$modello = preg_replace('/[^A-Za-z0-9_\-]/', '', strtoupper($c['modello']));
$imm = [];
foreach ([['photos', ['jpg'], false, t('Foto del modello')], ['silhouettes', ['png', 'gif', 'bmp'], true, t('Silhouette')], ['drawings', ['jpg'], true, t('Disegno tecnico')]] as [$dir, $est, $inverti, $didascalia]) {
    if ($modello === '') break;
    foreach ($est as $e) {
        $f = __DIR__ . "/$dir/$modello.$e";
        if (!is_file($f) || !filesize($f)) continue;
        $src = $e === 'bmp' ? ci_bmp($f) : @imagecreatefromstring((string)file_get_contents($f));
        if (!$src) continue;
        if ($inverti) {                                     // sagome e disegni sono scuri su chiaro: sul pannello scuro si invertono, come sul sito
            $t = imagecreatetruecolor(imagesx($src), imagesy($src)); imagefill($t, 0, 0, imagecolorallocate($t, 255, 255, 255));
            imagecopy($t, $src, 0, 0, 0, 0, imagesx($src), imagesy($src)); imagedestroy($src); $src = $t;
            imagefilter($src, IMG_FILTER_NEGATE); imagefilter($src, IMG_FILTER_BRIGHTNESS, -18);
        }
        $imm[] = [$src, $didascalia];
        break;
    }
}
// Una fila di caselle uguali: prima «Questo esemplare», con fotografo e indirizzo della
// foto reale (la foto non si copia: condizioni delle fonti), poi le immagini di
// riferimento del modello. Sotto, una riga dice che sono del modello, non del mezzo.
$foto = ps_foto($hex);
$caselle = [];
// la casella dell'esemplare c'e' sempre: senza foto nelle fonti, lo dice
if ($foto || ps_attivo()) $caselle[] = ['esemplare', $foto];
foreach ($imm as $x) $caselle[] = ['modello', $x];
if ($caselle) {
    // due colonne: caselle tutte uguali e abbastanza larghe da leggersi
    $n = count($caselle);
    $col = $n === 1 ? 1 : 2; $righeCaselle = (int)ceil($n / $col);
    $cella = (int)(($max - ($col - 1) * 10) / $col);
    $box = (int)min(round($cella * 0.42), floor((CI_A - $y - 58 - ($imm ? 16 : 0)) / $righeCaselle) - 20);
    $y0 = $y;
    foreach ($caselle as $i => [$tipo, $dato]) {
        $x0 = $L + ($i % $col) * ($cella + 10);
        $y = $y0 + intdiv($i, $col) * ($box + 22);
        if ($tipo === 'esemplare') {
            imagefilledrectangle($im, $x0, $y, $x0 + $cella, $y + $box, ci_colore($im, '#111c26'));
            imagerectangle($im, $x0, $y, $x0 + $cella, $y + $box, ci_colore($im, '#5cc8ff'));
            // una piccola fotocamera disegnata: niente emoji, i caratteri non le hanno
            $cx = $x0 + 14; $cy = $y + 12;
            imagerectangle($im, $cx, $cy + 3, $cx + 18, $cy + 14, ci_colore($im, '#5cc8ff'));
            imagerectangle($im, $cx + 5, $cy, $cx + 11, $cy + 3, ci_colore($im, '#5cc8ff'));
            imageellipse($im, $cx + 9, $cy + 9, 7, 7, ci_colore($im, '#5cc8ff'));
            ci_testo($im, 'sans', 9.5, $x0 + 40, $y + 24, '#cdd7e0', t('Foto reale'), $cella - 48);
            if ($dato) {
                $dove = preg_match('#^https://(?:www\.)?([^/?]+)(/[^?]*)#', $dato['link'], $u) ? [$u[1], preg_replace('#^(/photo/\d+).*#', '$1', $u[2])] : [$dato['fonte'], ''];
                ci_testo($im, 'mono', 7.8, $x0 + 10, $y + (int)($box / 2) + 13, '#5cc8ff', $dove[0] . $dove[1], $cella - 16);
                ci_testo($im, 'sans', 8.5, $x0 + 10, $y + $box - 7, '#9aa9b7', '© ' . ($dato['fotografo'] ?: $dato['fonte']), $cella - 16);
            } else {
                ci_testo($im, 'sans', 8.5, $x0 + 10, $y + (int)($box / 2) + 13, '#9aa9b7', t('Nessuna foto pubblicata'), $cella - 16);
                ci_testo($im, 'sans', 8, $x0 + 10, $y + $box - 7, '#5b6b7a', 'Planespotters · Airport-Data', $cella - 16);
            }
            ci_testo($im, 'sansb', 9, $x0, $y + $box + 15, '#5cc8ff', t('Questo esemplare'), $cella);
        } else {
            [$src, $didascalia] = $dato;
            $k = min($cella / imagesx($src), $box / imagesy($src));
            $w2 = (int)(imagesx($src) * $k); $h2 = (int)(imagesy($src) * $k);
            imagecopyresampled($im, $src, $x0 + intdiv($cella - $w2, 2), $y + intdiv($box - $h2, 2), 0, 0, $w2, $h2, imagesx($src), imagesy($src));
            ci_testo($im, 'sans', 9, $x0, $y + $box + 15, '#7d8c99', $didascalia . ' · ' . t('riferimento'), $cella);
            imagedestroy($src);
        }
    }
    if ($imm) ci_testo($im, 'sans', 9, $L, $y + $box + 36, '#7d8c99', t('Immagini del modello %s: solo di riferimento', $c['modello']), $max);
}
// Piede: dove si trova la scheda
$host = preg_replace('#^https?://#', '', rtrim(condividi_base(), '/'));
ci_testo($im, 'mono', 10.5, $L, CI_A - 16, '#5b6b7a', $host . ' · ' . t('dati ADS-B pubblici'), $max);

imagepng($im, $fileCache . '.tmp', 6);
imagedestroy($im);
rename($fileCache . '.tmp', $fileCache);
ci_manda($fileCache);
