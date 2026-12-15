<?php
/**
 * Il link da condividere di un contatto: condividi.php/it/30/4d03c2.
 *
 * Ai lettori di anteprime (X, Telegram, WhatsApp…) da' titolo, descrizione e
 * immagine (condividi_immagine.php); chi lo apre in un browser finisce subito
 * sulla scheda, nella propria lingua. Niente parametri nell'indirizzo: vedi
 * condividi_lib.php.
 */
require_once __DIR__ . '/percorsi.php';
require_once __DIR__ . '/escape_lib.php';
if (preg_match('#^/(it|en)/#', (string)($_SERVER['PATH_INFO'] ?? ''), $m)) define('MILAIR_LINGUA_FORZATA', $m[1]);
require_once __DIR__ . '/lingua_lib.php';
require_once __DIR__ . '/condividi_lib.php';

$parti = condividi_percorso();
$db = new SQLite3(EVENTS_DB_PATH, SQLITE3_OPEN_READONLY);
$db->busyTimeout(5000);
$c = $parti ? condividi_contatto($db, $parti[2], $parti[3]) : null;
if (!$c) {
    http_response_code(404);
    header('Location: ' . condividi_base());
    exit;
}
[$lingua, $giorni, $hex, $cs] = $parti;
// ?dati=1: i testi dei pulsanti di condivisione in questa lingua (li chiede la scheda per il selettore IT/EN)
if (isset($_GET['dati'])) {
    require_once __DIR__ . '/ps_lib.php';
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, max-age=120');
    header('X-Robots-Tag: noindex');
    echo json_encode(condividi_dati($db, $hex, ps_foto($hex), $cs), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    exit;
}
$scheda = condividi_base() . 'scheda.php?hex=' . $hex;
$e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES);
$titolo = $c['nome'] . ' · ' . strtoupper($hex) . ($c['modello'] ? ' · ' . $c['modello'] : '');
$perche = condividi_perche($db, $c, $giorni);
$descr = $perche ? implode(' · ', array_slice($perche, 0, 3)) : trim(implode(' · ', array_filter([
    $c['paese_nome'], $c['operatore'] ? t('operatore %s', $c['operatore']) : '', t('rarità %s (%s)', $c['rarita'], rarita_grado($c['rarita'])),
    $c['lista'] ? ($c['militare'] ? '◈ ' : '◆ ') . $c['lista_nome'] : '',
    t('ultima volta il %s', condividi_data($c['ultimo'])),
])));
$descr = mb_strlen($descr) > 280 ? rtrim(mb_substr($descr, 0, 279)) . '…' : $descr;
$img = condividi_link_immagine($lingua, $giorni, $hex, $cs);
header('X-Robots-Tag: noindex');
header('Cache-Control: public, max-age=300');
?>
<!DOCTYPE html>
<html lang="<?= $e($lingua) ?>">
<head>
    <meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $e($titolo) ?> – MILAIR ITA</title>
    <meta name="description" content="<?= $e($descr) ?>">
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="MilAir ITA">
    <meta property="og:title" content="<?= $e($titolo) ?>">
    <meta property="og:description" content="<?= $e($descr) ?>">
    <meta property="og:url" content="<?= $e(condividi_link($lingua, $giorni, $hex, $cs)) ?>">
    <meta property="og:image" content="<?= $e($img) ?>">
    <meta property="og:image:type" content="image/png">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">
    <meta property="og:image:alt" content="<?= $e(t('Dove ha volato %s, %s', $c['nome'], condividi_periodo($giorni))) ?>">
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="<?= $e($titolo) ?>">
    <meta name="twitter:description" content="<?= $e($descr) ?>">
    <meta name="twitter:image" content="<?= $e($img) ?>">
    <?php /* Niente <meta http-equiv="refresh">: TelegramBot lo segue e prende l'anteprima dalla
             pagina d'arrivo, la scheda, che per lui (senza il cookie della verifica del browser)
             risponde 403. Il browser lo manda sulla scheda lo script in fondo; senza JavaScript,
             il link. */ ?>
    <style>body{background:#0a0f14;color:#cdd7e0;font:15px/1.5 system-ui,sans-serif;padding:24px}a{color:#5cc8ff}img{max-width:100%;height:auto;border:1px solid #1c2733}</style>
</head>
<body>
    <p><a href="<?= $e($scheda) ?>"><?= $e(t('Apri la scheda del contatto')) ?> →</a></p>
    <img src="<?= $e($img) ?>" width="1200" height="630" alt="<?= $e($titolo) ?>">
    <script>location.replace(<?= json_script($scheda) ?>);</script>
</body>
</html>
