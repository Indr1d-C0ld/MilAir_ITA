<?php
require_once __DIR__ . '/percorsi.php';
// Restituisce in JSON la traccia (posizioni successive) di un singolo hex, usata
// dalla mappa (map.php) per disegnare il percorso on-demand di un aeromobile.
//
// Tre fonti, fuse in ordine di tempo:
//   - events.db: una posizione per registrazione (ogni mezz'ora), tutto lo storico;
//   - tracce.db: le tracce fitte dei voli finiti (una posizione al minuto);
//   - tracce-vive.json, in RAM: il volo in corso e quelli non ancora scaricati.
// Per un indirizzo condiviso (000001...) `cs` sceglie il nominativo: senza, le posizioni sono di
// velivoli diversi e chi le disegna non le unisce con una linea.
// Ogni punto ha `t` (epoch): la mappa spezza la linea dove c'e' un buco di tempo.
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/geo_lib.php';
auth_bootstrap();

$dbPath = EVENTS_DB_PATH;
$db = new SQLite3($dbPath, SQLITE3_OPEN_READONLY);
$db->enableExceptions(true);
$db->busyTimeout(5000);

header('Content-Type: application/json; charset=utf-8');

$hex = strtolower(trim(get_testo('hex')));
if (!preg_match('/^[0-9a-f]{6}$/', $hex)) {
    http_response_code(400);
    echo json_encode(['error' => 'hex non valido']);
    exit;
}

$fromTs = 0;
$from = trim(get_testo('from'));
if ($from !== '' && ($ts = strtotime($from)) !== false) $fromTs = $ts;

require_once __DIR__ . '/condividi_lib.php';   // traccia_punti(): la usa anche l'immagine da condividere

try {
    $cs = hex_condiviso($hex) && isset($_GET['cs']) ? mb_substr(trim(get_testo('cs')), 0, 16) : null;
    $punti = traccia_punti($db, $hex, $fromTs, $cs);
    echo json_encode(array_values($punti), JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
} catch (Exception $e) {
    http_response_code(500);
    error_log('track.php: ' . $e->getMessage());
    echo json_encode(['error' => 'traccia non disponibile']);
}
