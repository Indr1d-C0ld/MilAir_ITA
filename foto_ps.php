<?php
/**
 * La foto reale di un contatto da Planespotters.net o Airport-Data.com, per le
 * righe della tabella che non ne hanno una caricata a mano in fdbphotos/. Risponde in JSON a fetch() da index.php:
 * {"foto": {"thumb","thumb_large","link","fotografo"}} oppure {"foto": null}.
 * Regole e limiti in ps_lib.php; qui si accettano solo hex presenti nel
 * database, cosi' nessuno puo' usare questa pagina per interrogare l'API a
 * piacere.
 */
require_once __DIR__ . '/percorsi.php';
require_once __DIR__ . '/ps_lib.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Robots-Tag: noindex');

$hex = strtoupper(trim((string)($_GET['hex'] ?? '')));
if ($_SERVER['REQUEST_METHOD'] !== 'GET' || !preg_match('/^[0-9A-F]{6}$/', $hex)) {
    http_response_code(400);
    echo json_encode(['foto' => null]);
    exit;
}

$foto = ps_foto($hex, true);
if ($foto === null && ps_attivo() && !is_file(ps_file_cache($hex))) {
    // Mai vista: si chiede a Planespotters solo se l'hex e' un nostro contatto
    try {
        $db = new SQLite3(EVENTS_DB_PATH, SQLITE3_OPEN_READONLY);
        $db->busyTimeout(3000);
        $q = $db->prepare('SELECT 1 FROM aircraft WHERE upper(hex) = :h LIMIT 1');
        $q->bindValue(':h', $hex, SQLITE3_TEXT);
        $noto = (bool)$q->execute()->fetchArray();
        $db->close();
    } catch (Throwable $e) {
        $noto = false;
    }
    if ($noto) $foto = ps_foto($hex);
} elseif ($foto === null) {
    $foto = ps_foto($hex);   // in cache ma scaduta, o spento: decide ps_foto()
}

header('Cache-Control: private, max-age=3600');
echo json_encode(['foto' => $foto], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
