<?php
/**
 * L'immagine della scheda tecnica di un passaggio sul campo osservato, 1200×1194:
 *
 *   campo_scheda.php?v=33ffea-1797070094        (&l=en per l'inglese)
 *
 * Gli stessi passaggi di campo.php, militari e velivoli seguiti: dei privati non esiste.
 * Le immagini finite stanno in RAM (MILAIR_RAM/cache/campo), non sul disco.
 */
require_once __DIR__ . '/percorsi.php';
define('MILAIR_LINGUA_FORZATA', ($_GET['l'] ?? 'it') === 'en' ? 'en' : 'it');
require_once __DIR__ . '/lingua_lib.php';
require_once __DIR__ . '/campo_scheda_lib.php';

$id = campo_scheda_id(is_string($_GET['v'] ?? null) ? $_GET['v'] : '');
if (!$id || !($campo = campo_conf())) ci_esci(404);
if (!function_exists('imagecreatetruecolor') || !function_exists('imagettftext')) ci_esci(501);
if (!($p = campo_passaggio($campo, ...$id))) ci_esci(404);

$cartella = MILAIR_RAM . '/cache/campo';
@mkdir($cartella, 0775, true);
@mkdir(MILAIR_RAM . '/cache/condividi/tile', 0775, true);
// finche' il passaggio e' in corso l'immagine cambia a ogni punto nuovo
$durata = $p['stato'] === 'corso' ? 30 : 3600;
$f = "$cartella/{$p['id']}-" . milair_lingua() . "-{$p['stato']}-" . count($p['punti']) . '.png';
if (!is_file($f) || time() - filemtime($f) > $durata) {
    if (!ci_conta('nuove', CI_MAX_NUOVE_ORA)) ci_esci(429);
    file_put_contents("$f.tmp", campo_scheda_png($campo, $p));
    rename("$f.tmp", $f);
    ci_pulisci($cartella);
}
ci_manda($f, $durata);
