<?php
// ia_testo.php - Il testo di «Copia per IA» (ia_lib.php), in JSON. Sola lettura. Riceve in
// POST perche' la domanda scritta a mano non finisca nei log del server.
require_once __DIR__ . '/percorsi.php';
require_once __DIR__ . '/auth.php';
auth_bootstrap();
require_once __DIR__ . '/ia_lib.php';

const IA_MAX_ORA = 240;          // per visitatore: ogni casella cambiata e' una richiesta

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
$fine = function (int $stato, array $x): never { http_response_code($stato); echo json_script($x); exit; };

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') $fine(405, ['ok' => false]);
if (random_int(1, 50) === 1) foreach (glob(MILAIR_RAM . '/ia/.ora-*') ?: [] as $v) if (time() - (int)@filemtime($v) > 7200) @unlink($v);
if (!contatore_sotto(MILAIR_RAM . '/ia/.ora-' . gmdate('YmdH') . '-' . chiave_visitatore(), IA_MAX_ORA)) {
    $fine(429, ['ok' => false, 'errore' => t('Troppe richieste: riprova più tardi.')]);
}
$r = ia_richiesta($_POST);
$x = $r ? ia_testo($r) : null;
if (!$x) $fine(404, ['ok' => false, 'errore' => t('Testo non disponibile')]);
// circa 2,6 caratteri per token: tabelle e codici pesano piu' della prosa
$fine(200, ['ok' => true, 'titolo' => $x['titolo'], 'testo' => $x['testo'], 'caratteri' => mb_strlen($x['testo']), 'token' => (int)round(mb_strlen($x['testo']) / 2.6, -2)]);
