<?php
/**
 * La foto reale di un contatto da Planespotters.net o Airport-Data.com, per le
 * righe della tabella. Risponde in JSON a fetch() da index.php:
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

$foto = ps_foto_contatto($hex);

header('Cache-Control: private, max-age=3600');
echo json_encode(['foto' => $foto], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
