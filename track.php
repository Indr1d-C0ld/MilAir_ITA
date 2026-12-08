<?php
require_once __DIR__ . '/percorsi.php';
// Restituisce in JSON la traccia (posizioni successive) di un singolo hex, usata
// dalla mappa (map.php) per disegnare il percorso on-demand di un aeromobile.
//
// Tre fonti, fuse in ordine di tempo:
//   - events.db: una posizione per registrazione (ogni mezz'ora), tutto lo storico;
//   - tracce.db: le tracce fitte dei voli finiti (una posizione al minuto);
//   - tracce-vive.json, in RAM: il volo in corso e quelli non ancora scaricati.
// Ogni punto ha `t` (epoch): la mappa spezza la linea dove c'e' un buco di tempo.
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/geo_lib.php';
auth_bootstrap();

const TRACCIA_MAX_PUNTI_RISPOSTA = 6000;

$dbPath = EVENTS_DB_PATH;
$db = new SQLite3($dbPath, SQLITE3_OPEN_READONLY);
$db->enableExceptions(true);
$db->busyTimeout(5000);

header('Content-Type: application/json; charset=utf-8');

$hex = strtolower(trim($_GET['hex'] ?? ''));
if (!preg_match('/^[0-9a-f]{6}$/', $hex)) {
    http_response_code(400);
    echo json_encode(['error' => 'hex non valido']);
    exit;
}

$where = 'hex = :hex';
$params = [':hex' => $hex];

$fromTs = 0;
$from = trim($_GET['from'] ?? '');
if ($from !== '') {
    $ts = strtotime($from);
    if ($ts !== false) {
        $fromTs = $ts;
        $where .= ' AND first_seen_utc >= :from';
        $params[':from'] = gmdate('Y-m-d H:i:s', $ts) . ' UTC';
    }
}

/** Aggiunge i punti fitti [t, lat, lon, alt, gs, prua] di un volo. */
function aggiungi_fitti(array &$punti, $lista, int $fromTs): void {
    if (!is_array($lista)) return;
    foreach ($lista as $p) {
        if (!is_array($p) || count($p) < 3 || $p[0] < $fromTs) continue;
        $punti[(int)$p[0]] = [
            'first_seen_utc' => gmdate('Y-m-d H:i:s', (int)$p[0]) . ' UTC',
            'lat' => $p[1], 'lon' => $p[2], 'alt_ft' => $p[3] ?? null, 'gs_kt' => $p[4] ?? null,
            'track' => $p[5] ?? null, 't' => (int)$p[0], 'fitta' => 1,
        ];
    }
}

try {
    $punti = []; // epoch => punto: a parita' di istante vince la traccia fitta

    // Le 3000 posizioni PIÙ RECENTI: con ORDER BY ASC LIMIT 3000 un periodo lungo
    // mostrava solo l'inizio della traccia.
    $colPrua = colonna_disponibile($db, 'events', 'track') ? 'track' : 'NULL';
    $stmt = $db->prepare("SELECT first_seen_utc, lat, lon, alt_ft, gs_kt, $colPrua AS track
            FROM events
            WHERE $where AND lat IS NOT NULL AND lon IS NOT NULL
            ORDER BY first_seen_utc DESC
            LIMIT 3000");
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v);
    }
    $res = $stmt->execute();
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
        $t = strtotime(str_replace(' UTC', '', $row['first_seen_utc']) . ' UTC') ?: 0;
        $punti[$t] = $row + ['t' => $t, 'fitta' => 0];
    }

    // Voli finiti, dal piu' recente; ci si ferma quando i punti bastano
    if (is_file(TRACKS_DB_PATH)) {
        try {
            $tdb = new SQLite3(TRACKS_DB_PATH, SQLITE3_OPEN_READONLY);
            $tdb->enableExceptions(true);
            $tdb->busyTimeout(3000);
            $st = $tdb->prepare("SELECT dati FROM tracce WHERE hex = :hex AND fine >= :da ORDER BY inizio DESC LIMIT 400");
            $st->bindValue(':hex', $hex);
            $st->bindValue(':da', $fromTs, SQLITE3_INTEGER);
            $r = $st->execute();
            while (($row = $r->fetchArray(SQLITE3_ASSOC)) && count($punti) < TRACCIA_MAX_PUNTI_RISPOSTA) {
                $json = @gzuncompress($row['dati']);
                if ($json !== false) aggiungi_fitti($punti, json_decode($json, true), $fromTs);
            }
            $tdb->close();
        } catch (Exception $e) {
            error_log('track.php, tracce.db: ' . $e->getMessage()); // si prosegue con il resto
        }
    }

    // Volo in corso e voli finiti non ancora scaricati su disco (RAM)
    $vive = is_file(TRACCE_VIVE_PATH) ? json_decode((string)@file_get_contents(TRACCE_VIVE_PATH), true) : null;
    if (is_array($vive)) {
        aggiungi_fitti($punti, $vive['voli'][$hex]['p'] ?? null, $fromTs);
        foreach (($vive['chiuse'] ?? []) as $c) {
            if (($c['hex'] ?? '') === $hex) aggiungi_fitti($punti, $c['p'] ?? null, $fromTs);
        }
    }

    ksort($punti);
    if (count($punti) > TRACCIA_MAX_PUNTI_RISPOSTA) {
        $punti = array_slice($punti, -TRACCIA_MAX_PUNTI_RISPOSTA, null, true);
    }
    echo json_encode(array_values($punti));
} catch (Exception $e) {
    http_response_code(500);
    error_log('track.php: ' . $e->getMessage());
    echo json_encode(['error' => 'traccia non disponibile']);
}
