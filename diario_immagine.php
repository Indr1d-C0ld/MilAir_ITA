<?php
/**
 * L'immagine del giorno (o della settimana), 1200×630: l'anteprima dei riepiloghi del
 * canale Telegram e dei link al Diario. A sinistra le rotte del periodo sull'Italia, i
 * militari in ambra e la watchlist nel colore del suo gruppo, gli schemi di volo; a
 * destra la data, i numeri, le ore (o i giorni) e i gruppi della watchlist per fascia.
 *
 *   diario_immagine.php/it/2026-12-13.png     un giorno
 *   diario_immagine.php/en/2026-12-07/7.png   la settimana che comincia quel lunedi'
 *
 * Solo periodi finiti. L'immagine si tiene in RAM 6 ore; le tile come in condividi_immagine.php.
 */
require_once __DIR__ . '/percorsi.php';
if (preg_match('#^/(it|en)/#', (string)($_SERVER['PATH_INFO'] ?? ''), $m)) define('MILAIR_LINGUA_FORZATA', $m[1]);
require_once __DIR__ . '/lingua_lib.php';
require_once __DIR__ . '/riepilogo_lib.php';
require_once __DIR__ . '/immagine_lib.php';

const DI_DURATA = 21600;                    // 6 ore: il periodo e' finito, i numeri non cambiano
const DI_CORNICE = [36.3, 47.2, 6.2, 19.0]; // l'Italia e i mari attorno: lat min, lat max, lon min, lon max

$parti = riepilogo_da_percorso();
if (!$parti || !function_exists('imagecreatetruecolor') || !function_exists('imagettftext')) ci_esci($parti ? 501 : 404);
[$lingua, $tipo, $dal] = $parti;
$cartella = MILAIR_RAM . '/cache/condividi';
@mkdir($cartella . '/tile', 0775, true);
$fileCache = "$cartella/diario-$lingua-$tipo-$dal.png";
if (is_file($fileCache) && time() - filemtime($fileCache) < DI_DURATA) ci_manda($fileCache, DI_DURATA);
// Prima si controlla che il periodo esista, poi si conta: 150 date inventate bloccavano le
// anteprime di tutti fino a fine ora
if (!riepilogo_periodo($tipo, $dal)) ci_esci(404);
if ($tipo === 'giorno' && !(int)(diary_get(riepilogo_db(), $dal)['published'] ?? 0)) ci_esci(404);
if (!ci_conta('nuove', CI_MAX_NUOVE_ORA)) ci_esci(429);
$r = riepilogo_dati($tipo, $dal);
if (!$r) ci_esci(404);
$d = $r['digest'];
$tot = $d['totals'] ?? [];
$stili = watchlist_stili(riepilogo_db());
$tracce = riepilogo_voli($r['dal'], $r['al']);
$schemi = riepilogo_schemi(riepilogo_db(), $r['dal'], $r['al']);

// --- La cartina: sempre la stessa inquadratura, un giorno si confronta con l'altro --------
[$la1, $la2, $lo1, $lo2] = DI_CORNICE;
$z = 4;
for ($zz = 8; $zz >= 4; $zz--) {
    [$x1, $y1] = ci_px($la2, $lo1, $zz);
    [$x2, $y2] = ci_px($la1, $lo2, $zz);
    if ($x2 - $x1 <= CI_MAPPA && $y2 - $y1 <= CI_A - 40) { $z = $zz; break; }
}
[$x1, $y1] = ci_px($la2, $lo1, $z);
[$x2, $y2] = ci_px($la1, $lo2, $z);
$sx = ($x1 + $x2) / 2 - CI_MAPPA / 2; $sy = ($y1 + $y2) / 2 - CI_A / 2 + 18;
$mappa = ci_cartina($z, $sx, $sy, CI_MAPPA, CI_A);
$S = 2;
$g = imagescale($mappa, CI_MAPPA * $S, CI_A * $S, IMG_BILINEAR_FIXED);
imagedestroy($mappa);
imagealphablending($g, true);
$xy = function (float $lat, float $lon) use ($z, $sx, $sy, $S) { [$x, $y] = ci_px($lat, $lon, $z); return [(int)(($x - $sx) * $S), (int)(($y - $sy) * $S)]; };
foreach ($schemi as $s) {
    [$x, $y] = $xy((float)$s['lat'], (float)$s['lon']);
    [, $ys] = $xy((float)$s['lat'] + max(2, (float)$s['raggio_nm']) / 60, (float)$s['lon']);
    $raggio = max(8, abs($y - $ys));
    imagefilledellipse($g, $x, $y, 2 * $raggio, 2 * $raggio, ci_colore($g, '#f2a33a', 115));
    imagesetthickness($g, 2);
    imageellipse($g, $x, $y, 2 * $raggio, 2 * $raggio, ci_colore($g, '#f2a33a', 40));
}
// Prima i militari, sottili e trasparenti; poi la watchlist, dalla fascia piu' bassa: la piu' grave sta sopra
$ordinate = $tracce;
usort($ordinate, fn($a, $b) => ($a['lista'] === null ? 0 : watchlist_stile($stili, $a['lista'])['fascia']) <=> ($b['lista'] === null ? 0 : watchlist_stile($stili, $b['lista'])['fascia']));
$voli = ['mil' => 0, 'int' => 0];
foreach ($ordinate as ['lista' => $lista, 'tratti' => $tratti]) {
    $voli[$lista === null ? 'mil' : 'int']++;
    $colore = $lista === null ? ci_colore($g, '#f2a33a', 72) : ci_colore($g, watchlist_stile($stili, $lista)['colore'], 18);
    imagesetthickness($g, $lista === null ? 2 : 4);
    foreach ($tratti as $punti) {
        $passo = max(1, (int)floor(count($punti) / 400));       // una traccia di ore: non serve ogni minuto
        $prima = null;
        foreach ($punti as $i => [$lat, $lon]) {
            if ($i % $passo && $i !== count($punti) - 1) continue;
            $p = $xy($lat, $lon);
            if ($prima) imageline($g, $prima[0], $prima[1], $p[0], $p[1], $colore);
            $prima = $p;
        }
    }
}
$im = imagecreatetruecolor(CI_L, CI_A);
imagecopyresampled($im, $g, 0, 0, 0, 0, CI_MAPPA, CI_A, CI_MAPPA * $S, CI_A * $S);
imagedestroy($g);
imagealphablending($im, true);
imagefilledrectangle($im, 0, CI_A - 52, CI_MAPPA, CI_A, ci_colore($im, '#0a0f14', 30));
ci_testo($im, 'sansb', 13, 18, CI_A - 27, '#f2a33a', mb_strtoupper($r['giorni'] === 1 ? t('Le rotte del giorno') : t('Le rotte della settimana')), CI_MAPPA - 36);
ci_testo($im, 'sans', 9, 18, CI_A - 11, '#9aa9b7', t('%s voli militari, %s della watchlist', milair_nf($voli['mil']), milair_nf($voli['int']))
    . ($schemi ? ' · ' . t('%d schemi di volo', count($schemi)) : '') . ' · Tiles © Esri — Esri, HERE, Garmin, OpenStreetMap', CI_MAPPA - 36);

// --- Il pannello ---------------------------------------------------------------------------
$X = CI_MAPPA; $W = CI_L - CI_MAPPA; $L = $X + 30; $max = $W - 60;
imagefilledrectangle($im, $X, 0, CI_L, CI_A, ci_colore($im, '#0d141b'));
imagefilledrectangle($im, $X, 0, $X + 3, CI_A, ci_colore($im, '#f2a33a'));
ci_testo($im, 'monob', 12, $L, 38, '#f2a33a', 'MILAIR ITA');
ci_testo($im, 'mono', 11, $L + 105, 38, '#5b6b7a', $r['giorni'] === 1 ? t('diario del giorno') : t('la settimana'));
if ($r['giorni'] === 1) {
    ci_testo($im, 'sans', 13, $L, 70, '#9aa9b7', riepilogo_data($r['dal'], 'EEEE'), $max);
    ci_testo($im, 'monob', 25, $L, 104, '#e8eef3', riepilogo_data($r['dal'], 'd MMMM y'), $max);
} else {
    ci_testo($im, 'sans', 13, $L, 70, '#9aa9b7', t('da lunedì a domenica'), $max);
    ci_testo($im, 'monob', 22, $L, 104, '#e8eef3', riepilogo_titolo_periodo($r), $max);
}
// Numeri, due colonne
$c = $r['confronto'];
$conf = $c ? ($r['giorni'] === 1 ? t('media 7 giorni') : t('settimana prima')) : '';
$numeri = [
    [t('Velivoli militari'), milair_nf($tot['distinct_hex'] ?? 0), $c ? riepilogo_variazione($tot['distinct_hex'] ?? 0, $c['distinct_hex']) . ' ' . $conf : ''],
    [t('Contatti'), milair_nf($tot['events'] ?? 0), $c ? riepilogo_variazione($tot['events'] ?? 0, $c['events']) . ' ' . $conf : ''],
    [t('Watchlist'), milair_nf(($d['interest']['distinct_hex'] ?? 0) + count($d['watchlist'] ?? [])), t('velivoli')],
    [t('Schemi di volo'), milair_nf($tot['patterns'] ?? 0), ''],
    [t('Contatti rari'), milair_nf($tot['rare'] ?? 0), ''],
    [t('Emergenze'), milair_nf($tot['emergencies'] ?? 0), ''],
];
$y = 124;
$riquadro = ci_colore($im, '#1c2733');
$mezzo = (int)($max / 2);
foreach ($numeri as $i => [$et, $val, $nota]) {
    $cx0 = $L + ($i % 2) * ($mezzo + 6); $cy0 = $y + intdiv($i, 2) * 50;
    imagerectangle($im, $cx0, $cy0, $cx0 + $mezzo - 6, $cy0 + 43, $riquadro);
    $wv = ci_testo($im, 'monob', 15, $cx0 + 12, $cy0 + 22, $i === 5 && ($tot['emergencies'] ?? 0) ? '#ff5b6e' : '#e8eef3', $val, $mezzo - 30);
    if ($nota !== '') ci_testo($im, 'mono', 8.5, $cx0 + 20 + $wv, $cy0 + 21, '#7d8c99', trim($nota), $mezzo - 40 - $wv);
    ci_testo($im, 'sans', 8.5, $cx0 + 12, $cy0 + 37, '#7d8c99', mb_strtoupper($et), $mezzo - 30);
}
$y += 3 * 50 + 14;
// Le ore del giorno (ora italiana), o i giorni della settimana
if ($r['giorni'] === 1) {
    $serie = array_map('intval', $d['by_hour'] ?? array_fill(0, 24, 0));
    $etichette = ['0', '6', '12', '18', '23'];
    $titolo = t('Contatti per ora');
} else {
    $serie = array_map(fn($x) => (int)($x['distinct_hex'] ?? 0), array_values($r['per_giorno']));
    $etichette = array_map(fn($g) => mb_substr(riepilogo_data($g, 'EEE'), 0, 3), array_keys($r['per_giorno']));
    $titolo = t('Velivoli militari per giorno');
}
ci_testo($im, 'sansb', 9, $L, $y, '#9aa9b7', mb_strtoupper($titolo), $max);
$altezza = 70; $base = $y + 12 + $altezza;
$n = max(1, count($serie)); $passo = $max / $n; $picco = max(1, max($serie ?: [0]));
foreach ($serie as $i => $v) {
    $h = (int)round($v / $picco * $altezza);
    $x0 = (int)($L + $i * $passo + 1);
    imagefilledrectangle($im, $x0, $base - max(1, $h), (int)($x0 + $passo - 3), $base, ci_colore($im, $v === $picco ? '#f2a33a' : '#3a5068'));
}
if ($r['giorni'] === 1) {
    foreach ([0, 6, 12, 18, 23] as $k => $ora) ci_testo($im, 'mono', 8, (int)($L + $ora * $passo), $base + 13, '#5b6b7a', $etichette[$k]);
} else {
    foreach ($etichette as $i => $e) ci_testo($im, 'mono', 8, (int)($L + $i * $passo + 2), $base + 13, '#5b6b7a', $e);
}
$y = $base + 34;
// La watchlist del periodo, per fascia: un quadratino nel colore del gruppo
$wl = riepilogo_watchlist($d, $stili);
if ($wl) {
    ci_testo($im, 'sansb', 9, $L, $y, '#9aa9b7', mb_strtoupper(t('Watchlist, dalla fascia più grave')), $max);
    $y += 8;
    $col = 0;
    foreach (array_slice($wl, 0, 8, true) as $lista => $w) {
        $x0 = $L + $col * ($mezzo + 6);
        imagefilledrectangle($im, $x0, $y + 5, $x0 + 9, $y + 14, ci_colore($im, $w['colore']));
        $quanti = $w['int'] + $w['mil'];
        ci_testo($im, 'sans', 9.5, $x0 + 15, $y + 14, '#cdd7e0', watchlist_etichetta($lista) . ' ' . $quanti, $mezzo - 24);
        if (++$col === 2) { $col = 0; $y += 19; }
    }
}
$host = preg_replace('#^https?://#', '', rtrim(base_pubblica(), '/'));
ci_testo($im, 'mono', 10.5, $L, CI_A - 16, '#5b6b7a', $host . ' · ' . t('dati ADS-B pubblici'), $max);

imagepng($im, $fileCache . '.tmp', 6);
imagedestroy($im);
rename($fileCache . '.tmp', $fileCache);
ci_pulisci($cartella);
ci_manda($fileCache, DI_DURATA);
