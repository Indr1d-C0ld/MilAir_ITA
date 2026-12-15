<?php
/**
 * Il link di un riepilogo del Diario: diario_condividi.php/it/2026-12-13 (un giorno) o
 * /it/2026-12-07/7 (la settimana da quel lunedi'). Ai lettori di anteprime (Telegram,
 * X…) da' titolo, descrizione e l'immagine di diario_immagine.php; chi lo apre in un
 * browser finisce sul Diario di quel giorno (della domenica, per la settimana).
 * Niente parametri e niente <meta refresh>: vedi condividi_lib.php e condividi.php.
 */
require_once __DIR__ . '/percorsi.php';
require_once __DIR__ . '/escape_lib.php';
if (preg_match('#^/(it|en)/#', (string)($_SERVER['PATH_INFO'] ?? ''), $m)) define('MILAIR_LINGUA_FORZATA', $m[1]);
require_once __DIR__ . '/lingua_lib.php';
require_once __DIR__ . '/riepilogo_lib.php';
require_once __DIR__ . '/condividi_lib.php';

$parti = riepilogo_da_percorso();
$r = $parti ? riepilogo_dati($parti[1], $parti[2]) : null;
if (!$r) {
    http_response_code(404);
    header('Location: ' . condividi_base() . 'diary.php');
    exit;
}
$lingua = $parti[0];
$d = $r['digest'];
$tot = $d['totals'] ?? [];
$e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES);
$diario = condividi_base() . 'diary.php?day=' . $r['al'];
$titolo = 'MilAir ITA · ' . ($r['giorni'] === 1 ? t('Il diario di %s', riepilogo_titolo_periodo($r)) : t('La settimana %s', riepilogo_titolo_periodo($r)));
$descr = implode(' · ', array_filter([
    t('%s velivoli militari, %s contatti', milair_nf($tot['distinct_hex'] ?? 0), milair_nf($tot['events'] ?? 0)),
    ($n = ($d['interest']['distinct_hex'] ?? 0) + count($d['watchlist'] ?? [])) ? t('%s in watchlist', milair_nf($n)) : '',
    ($tot['patterns'] ?? 0) ? ($tot['patterns'] === 1 ? t('1 schema di volo') : t('%d schemi di volo', $tot['patterns'])) : '',
    ($tot['rare'] ?? 0) ? ($tot['rare'] === 1 ? t('1 contatto raro') : t('%d contatti rari', $tot['rare'])) : '',
]));
$img = condividi_base() . 'diario_immagine.php/' . riepilogo_percorso($lingua, $r) . '.png';
$url = condividi_base() . 'diario_condividi.php/' . riepilogo_percorso($lingua, $r);
header('X-Robots-Tag: noindex');
?><!DOCTYPE html>
<html lang="<?= $e($lingua) ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $e($titolo) ?></title>
    <meta name="description" content="<?= $e($descr) ?>">
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="MilAir ITA">
    <meta property="og:title" content="<?= $e($titolo) ?>">
    <meta property="og:description" content="<?= $e($descr) ?>">
    <meta property="og:url" content="<?= $e($url) ?>">
    <meta property="og:image" content="<?= $e($img) ?>">
    <meta property="og:image:type" content="image/png">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">
    <meta property="og:image:alt" content="<?= $e($titolo) ?>">
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="<?= $e($titolo) ?>">
    <meta name="twitter:description" content="<?= $e($descr) ?>">
    <meta name="twitter:image" content="<?= $e($img) ?>">
    <?php /* Niente <meta http-equiv="refresh">: TelegramBot lo segue (vedi condividi.php) */ ?>
    <style>body{background:#0a0f14;color:#cdd7e0;font:15px/1.5 system-ui,sans-serif;padding:24px}a{color:#5cc8ff}img{max-width:100%;height:auto;border:1px solid #1c2733}</style>
</head>
<body>
    <p><a href="<?= $e($diario) ?>"><?= $e(t('Apri il Diario')) ?> →</a></p>
    <img src="<?= $e($img) ?>" width="1200" height="630" alt="<?= $e($titolo) ?>">
    <script>location.replace(<?= json_script($diario) ?>);</script>
</body>
</html>
