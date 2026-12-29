<?php
/**
 * Gli strumenti comuni delle immagini 1200×630 di MilAir (anteprime di X e Telegram):
 * caratteri, colori, testo che si accorcia, sagome BMP, proiezione e tile Esri in RAM
 * (MILAIR_RAM/cache/condividi), tetti orari per immagini nuove e tile. Li usano
 * condividi_immagine.php (la scheda di un velivolo) e diario_immagine.php (il giorno).
 */
const CI_L = 1200, CI_A = 630, CI_MAPPA = 700;       // larghezza della cartina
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

const CI_MAX_NUOVE_IP = 40;                           // ... e per visitatore: uno solo non esaurisce il tetto comune

/** Un contatore orario in RAM: false se il tetto comune, o quello del visitatore, e' raggiunto. */
function ci_conta(string $nome, int $max, int $quanti = 1): bool {
    $dir = MILAIR_RAM . '/cache/condividi';
    $ora = gmdate('YmdH');
    if (random_int(1, 50) === 1) foreach (glob("$dir/.*-20*") ?: [] as $v) if (!str_contains($v, "-$ora")) @unlink($v);
    // dal web, senza un conto non si disegna; da riga di comando (il canale Telegram) i contatori
    // possono essere di Apache e non scrivibili, e li' chi chiede siamo noi
    $chiuso = PHP_SAPI !== 'cli';
    if ($nome === 'nuove' && !contatore_sotto("$dir/.nuove-ip-$ora-" . chiave_visitatore(), CI_MAX_NUOVE_IP, 1, $chiuso)) return false;
    return contatore_sotto("$dir/.$nome-$ora", $max, $quanti, $chiuso);
}

const CI_TETTO = 20 * 1048576;                        // byte in RAM per le immagini finite di ogni cartella
const CI_TETTO_TILE = 16 * 1048576;                   // ... e per le tile del fondo

/**
 * Le immagini finite entro il loro tetto, a ogni immagine nuova: al ritmo consentito (150
 * all'ora, circa 300 KB l'una) in 6 ore, la durata più lunga, sarebbero più della RAM che c'è.
 */
function ci_pulisci(string $cartella, int $eta = 21600): void {
    cache_contieni($cartella, CI_TETTO, $eta, false);
}

function ci_manda(string $f, int $durata = 600): never {
    header('Content-Type: image/png');
    header('Cache-Control: public, max-age=' . $durata);
    header('X-Robots-Tag: noindex');
    header('Content-Length: ' . filesize($f));
    readfile($f);
    exit;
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
    if ($max > 0 && (mb_strlen($s) > 400 || $largo($s) > $max)) {
        // ricerca binaria: un carattere alla volta, 8.000 caratteri costavano 118 secondi
        $a = 0; $b = min(400, mb_strlen($s));
        while ($a < $b) {
            $m = intdiv($a + $b + 1, 2);
            if ($largo(mb_substr($s, 0, $m) . '…') <= $max) $a = $m; else $b = $m - 1;
        }
        $s = rtrim(mb_substr($s, 0, max(1, $a))) . '…';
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

function ci_px(float $lat, float $lon, int $z): array {
    $n = 256 * (2 ** $z);
    $lat = max(-85.0, min(85.0, $lat));
    $s = sin(deg2rad($lat));
    return [($lon + 180) / 360 * $n, (0.5 - log((1 + $s) / (1 - $s)) / (4 * M_PI)) * $n];
}

/**
 * Scarica piu' immagini insieme: $url e' chiave => indirizzo, $fatto(chiave, dati) per ognuna buona.
 * Su poche connessioni: aprirne 24 nello stesso istante, con piu' cartine disegnate insieme, le faceva
 * scadere tutte, e l'immagine usciva senza fondo.
 */
function ci_scarica(array $url, callable $fatto): void {
    $mh = curl_multi_init(); $ch = [];
    curl_multi_setopt($mh, CURLMOPT_MAX_HOST_CONNECTIONS, 4);
    foreach ($url as $k => $u) {
        $h = curl_init($u);
        curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 12, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_USERAGENT => 'MilAirITA/1.4',
                               CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_2TLS, CURLOPT_PIPEWAIT => true]);
        curl_multi_add_handle($mh, $h); $ch[$k] = $h;
    }
    do { $st = curl_multi_exec($mh, $attive); if ($attive) curl_multi_select($mh, 1.0); } while ($attive && $st === CURLM_OK);
    foreach ($ch as $k => $h) {
        $dati = curl_multi_getcontent($h);
        if (curl_getinfo($h, CURLINFO_HTTP_CODE) === 200 && $dati && @imagecreatefromstring($dati)) $fatto($k, $dati);
        curl_multi_remove_handle($mh, $h); curl_close($h);
    }
    curl_multi_close($mh);
}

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
        // la cache e' di Apache: uno script lanciato da un altro utente usa la tile senza tenerla.
        // Si scrive in un colpo solo: chi disegna nello stesso momento leggerebbe una tile a meta'
        $tieni = function (string $k, string $dati) use (&$out, $mancano): void {
            [$f, $tmp] = [$mancano[$k][0], $mancano[$k][0] . '.' . getmypid()];
            $out[$k] = @file_put_contents($tmp, $dati) === strlen($dati) && @rename($tmp, $f) ? $f : 'data://image/png;base64,' . base64_encode($dati);
        };
        ci_scarica(array_map(fn($x) => $x[1], $mancano), $tieni);
        cache_contieni(MILAIR_RAM . '/cache/condividi/tile', CI_TETTO_TILE, 7 * 86400);
        // una seconda volta, solo se la fonte risponde: ferma del tutto, si resta senza fondo
        if ($restano = array_diff_key($mancano, $out)) if (count($restano) < count($mancano)) ci_scarica(array_map(fn($x) => $x[1], $restano), $tieni);
    }
    return $out;
}

/** Quante tile del fondo sono mancate finora alle cartine di questo processo. */
function ci_mancate(int $altre = 0): int {
    static $n = 0;
    return $n += $altre;
}

/**
 * La cartina di fondo, $largo×$alto pixel: tile Esri al livello $z, con l'angolo in alto a
 * sinistra nel punto ($sx, $sy) delle coordinate di ci_px(). Senza tile resta il grigio.
 */
function ci_cartina(int $z, float $sx, float $sy, int $largo, int $alto) {
    $mappa = imagecreatetruecolor($largo, $alto);
    imagefill($mappa, 0, 0, ci_colore($mappa, '#262626'));
    $n = 2 ** $z;
    $tx0 = (int)floor($sx / 256); $tx1 = (int)floor(($sx + $largo - 1) / 256);
    $ty0 = max(0, (int)floor($sy / 256)); $ty1 = min($n - 1, (int)floor(($sy + $alto - 1) / 256));
    $chiavi = [];
    foreach (['base', 'nomi'] as $strato) for ($tx = $tx0; $tx <= $tx1; $tx++) for ($ty = $ty0; $ty <= $ty1; $ty++) $chiavi[] = [$strato, $z, (($tx % $n) + $n) % $n, $ty];
    $tile = ci_tile($chiavi);
    foreach (['base', 'nomi'] as $strato) {
        for ($tx = $tx0; $tx <= $tx1; $tx++) for ($ty = $ty0; $ty <= $ty1; $ty++) {
            $k = "$strato/$z/" . ((($tx % $n) + $n) % $n) . "/$ty";
            if (!isset($tile[$k]) || !($t = @imagecreatefromstring((string)file_get_contents($tile[$k])))) { ci_mancate($strato === 'base' ? 1 : 0); continue; }
            imagecopy($mappa, $t, (int)round($tx * 256 - $sx), (int)round($ty * 256 - $sy), 0, 0, 256, 256);
            imagedestroy($t);
        }
    }
    return $mappa;
}
