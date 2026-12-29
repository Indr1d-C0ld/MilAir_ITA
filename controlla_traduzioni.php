#!/usr/bin/env php
<?php
// controlla_traduzioni.php - Le frasi dentro t('...') hanno tutte la versione inglese?
//
//   php controlla_traduzioni.php            riepilogo, frasi mancanti e frasi inutili
//   php controlla_traduzioni.php --elenco   in piu', tutte le frasi usate
//
// Legge i file .php della cartella: le frasi sono il primo argomento, scritto
// per esteso, di t(), e gli elementi degli elenchi passati a lingua_script() e
// t_js(). Le frasi che arrivano da una variabile (i significati degli squawk di
// emergenza) si dichiarano in FRASI_DINAMICHE qui sotto; i motivi delle anomalie sono in anomalie_lib.php.
if (php_sapi_name() !== 'cli') { http_response_code(403); exit; }

const FRASI_DINAMICHE = [
    'Interferenza illecita (dirottamento)',
    'Guasto radio / perdita comunicazioni',
    'Emergenza generale',
];

/** Il valore di una stringa PHP letterale ('...' o "..." senza variabili). */
function valore(string $lett): string {
    $q = $lett[0];
    $s = substr($lett, 1, -1);
    return $q === "'" ? str_replace(["\\'", '\\\\'], ["'", '\\'], $s) : stripcslashes($s);
}

$usate = [];
foreach (glob(__DIR__ . '/*.php') as $file) {
    if (in_array(basename($file), ['lingua_en.php', 'controlla_traduzioni.php'], true)) continue;
    $src = file_get_contents($file);
    $str = '\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\$]|\\\\.)*"';
    preg_match_all('/(?<![A-Za-z0-9_>$])t\(\s*(' . $str . ')/', $src, $m);
    foreach ($m[1] as $l) $usate[valore($l)][basename($file)] = true;
    // lingua_script([...]) e t_js([...]): tutti gli elementi dell'elenco
    preg_match_all('/(?:lingua_script|t_js)\(\s*\[(.*?)\]\s*\)/s', $src, $e);
    foreach ($e[1] as $elenco) {
        preg_match_all('/' . $str . '/', $elenco, $v);
        foreach ($v[0] as $l) $usate[valore($l)][basename($file)] = true;
    }
}
require_once __DIR__ . '/anomalie_lib.php';
foreach ([...FRASI_DINAMICHE, ...ANOMALIE_MOTIVI, ...array_values(ANOMALIE_TIPI)] as $f) $usate[$f]['(dinamica)'] = true;

$en = (array)(require __DIR__ . '/lingua_en.php');
$mancanti = array_diff_key($usate, $en);
$inutili = array_diff_key($en, $usate);
ksort($mancanti);

if (in_array('--elenco', $argv, true)) {
    foreach ($usate as $f => $dove) echo json_encode($f, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
}
foreach ($mancanti as $f => $dove) echo 'MANCA    ', json_encode($f, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), '   [', implode(', ', array_keys($dove)), "]\n";
foreach ($inutili as $f => $v) echo 'INUTILE  ', json_encode($f, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
printf("%d frasi usate, %d tradotte, %d mancanti, %d inutili\n", count($usate), count($usate) - count($mancanti), count($mancanti), count($inutili));
exit($mancanti ? 1 : 0);
