<?php
// mappa_lib.php - I contatti e gli strati della mappa, senza HTML: li usano la pagina (map.php)
// e l'app Android (api.php).
require_once __DIR__ . '/percorsi.php';
require_once __DIR__ . '/lingua_lib.php';
require_once __DIR__ . '/geo_lib.php';
require_once __DIR__ . '/watchlist_lib.php';

const MAPPA_MAX_CONTATTI = 5000;

/**
 * Le posizioni vive: hex => [epoch, lat, lon, ft, kt, prua], l'ultima di ogni volo in corso, che
 * il logger tiene in RAM e aggiorna a ogni giro. In archivio la posizione e' quella dell'ultima
 * registrazione, vecchia anche di mezz'ora. Vuoto se il logger e' fermo da 5 minuti.
 */
function posizioni_vive(): array {
    $vive = is_file(POSIZIONI_VIVE_PATH) ? json_decode((string)@file_get_contents(POSIZIONI_VIVE_PATH), true) : null;
    return (is_array($vive) && time() - (int)($vive['agg'] ?? 0) < 300 && is_array($vive['pos'] ?? null)) ? $vive['pos'] : [];
}

/**
 * I contatti con una posizione, dal piu' recente, con le correzioni manuali; `live` = 1 per i voli in corso.
 * $separa: di un indirizzo condiviso (000001...) una voce per nominativo, con `cs` valorizzato. In archivio
 * `aircraft` ne tiene una sola, l'ultima, e sulla mappa gli altri velivoli sparivano. L'app 2.0 riconosce i
 * contatti dall'hex e ne vuole uno solo.
 */
function mappa_contatti(SQLite3 $db, bool $separa = false): array {
    $customRules = loadCountryRules($db); // geo_lib.php: unica fonte, ordine = precedenza
    vista_corretta($db, 'aircraft');      // con le correzioni manuali
    $colInteresse = interesse_disponibile($db) ? 'a.interest' : 'NULL';
    $colPrua = colonna_disponibile($db, 'aircraft', 'track') ? 'a.track' : 'NULL';
    $posVive = posizioni_vive();
    $res = $db->query("SELECT a.hex, a.callsign, a.reg, a.model_t, a.lat, a.lon, a.alt_ft, a.gs_kt, a.squawk, a.last_seen_utc, a.ground,
                              $colInteresse AS interest, $colPrua AS track, r.rarity AS rarity,
                              (SELECT e.callsign IS NULL OR e.callsign = '' FROM main.events e WHERE e.first_seen_utc = a.last_seen_utc AND e.hex = a.hex) AS cs_vecchio
                       FROM aircraft a
                       LEFT JOIN rarity_cache r ON a.hex = r.hex
                       WHERE a.lat IS NOT NULL AND a.lon IS NOT NULL
                       ORDER BY a.last_seen_utc DESC
                       LIMIT " . MAPPA_MAX_CONTATTI);
    $watchlist = watchlist_mappa($db);
    $righe = [];
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
        $condiviso = $separa && hex_condiviso($row['hex']);
        $righe[] = $row + ['cs' => $condiviso ? trim((string)$row['callsign']) : null, 'ultimo' => true];
        if ($condiviso) array_push($righe, ...mappa_altri_nominativi($db, $row['hex'], trim((string)$row['callsign'])));
    }
    $markers = [];
    foreach ($righe as $row) {
        // Nazionalità e bandiera
        $row['country'] = getCountryCode($row['hex'], $row['reg'], $row['callsign'], $customRules);
        $row['country_flag'] = countryToEmoji($row['country']);
        $row['rarity'] = $row['rarity'] ?: 'Common';

        // Volo in corso: posizione, quota, velocita' e prua del minuto, non dell'ultima registrazione
        $row['live'] = 0;
        $v = $row['ultimo'] ? $posVive[$row['hex']] ?? null : null;   // su un indirizzo condiviso il volo in corso e' dell'ultimo registrato
        unset($row['ultimo']);
        if (is_array($v) && count($v) >= 3 && time() - (int)$v[0] < 300
            && (int)$v[0] >= (strtotime($row['last_seen_utc']) ?: 0) - 120) {
            $row['lat'] = $v[1]; $row['lon'] = $v[2];
            $row['alt_ft'] = $v[3] ?? $row['alt_ft']; $row['gs_kt'] = $v[4] ?? $row['gs_kt'];
            $row['track'] = $v[5] ?? $row['track'];
            $row['last_seen_utc'] = gmdate('Y-m-d H:i:s', max((int)$v[0], strtotime($row['last_seen_utc']) ?: 0)) . ' UTC';
            $row['live'] = 1;
        }

        $row['wl'] = empty($row['interest']) ? watchlist_di($watchlist, $row['hex'], $row['reg']) : null;   // militare, ma in watchlist
        if ($row['wl']) $row['wl'] += ['nome' => watchlist_etichetta($row['wl']['lista']), 'perche' => watchlist_perche($row['wl']['lista'])];
        $row['lista'] = empty($row['interest']) ? null : watchlist_etichetta($row['interest']);
        $markers[] = $row;
    }
    return $markers;
}

/** L'ultima posizione degli altri nominativi di un indirizzo condiviso, nella forma delle righe di mappa_contatti(). */
function mappa_altri_nominativi(SQLite3 $db, string $hex, string $tranne): array {
    $interesse = interesse_disponibile($db) ? 'interest' : 'NULL';
    $prua = colonna_disponibile($db, 'events', 'track') ? 'track' : 'NULL';
    // con un solo MAX() SQLite prende le altre colonne dalla riga del massimo
    $st = $db->prepare("SELECT hex, callsign, reg, model_t, lat, lon, alt_ft, gs_kt, squawk, MAX(first_seen_utc) AS last_seen_utc, ground,
                               $interesse AS interest, $prua AS track, NULL AS rarity, 0 AS cs_vecchio, trim(coalesce(callsign, '')) AS cs, 0 AS ultimo
                        FROM main.events WHERE hex = :h AND lat IS NOT NULL AND lon IS NOT NULL AND trim(coalesce(callsign, '')) <> :t
                        GROUP BY trim(coalesce(callsign, '')) ORDER BY last_seen_utc DESC");
    $st->bindValue(':h', $hex, SQLITE3_TEXT);
    $st->bindValue(':t', $tranne, SQLITE3_TEXT);
    $r = $st->execute();
    $righe = [];
    while ($x = $r->fetchArray(SQLITE3_ASSOC)) $righe[] = $x;
    return $righe;
}

/** Scaduto secondo la sua validita' («… TO: 30 Dec 2026 22:00 GMT …»); una fine stimata (EST) vale finche' la fonte lo tiene. */
function notam_scaduto(?string $validita, int $ora): bool {
    return preg_match('/TO:\s*(\d{1,2} [A-Za-z]{3} \d{4} \d{2}:\d{2}) GMT/', (string)$validita, $m)
        && !preg_match('/\bEST\b/', (string)$validita) && ($t = strtotime($m[1] . ' UTC')) !== false && $t < $ora;
}

/** Le aree dei NOTAM: ['aree' => righe con `polygon` gia' decodificato, 'ultimo' => data della voce nuova o cambiata piu' recente]. */
function mappa_notam(SQLite3 $db): array {
    $aree = [];
    $ultimo = null;
    if ($db->querySingle("SELECT name FROM sqlite_master WHERE type='table' AND name='notams_cache'")) {
        $res = $db->query("SELECT id, lat, lon, area_type, radius_nm, polygon_json, reference, meaning, notam_text, validity, fl_lower, fl_upper, fetched_at
            FROM notams_cache
            WHERE area_type IN ('circle', 'polygon')
            ORDER BY id");
        while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
            if ($row['area_type'] === 'polygon' && !empty($row['polygon_json'])) {
                $row['polygon'] = json_decode($row['polygon_json'], true);
            }
            unset($row['polygon_json']);
            if ($ultimo === null || $row['fetched_at'] > $ultimo) $ultimo = $row['fetched_at'];
            // di solito li toglie la fonte: se smette di rispondere, non restano sulla mappa come in vigore
            if (!notam_scaduto($row['validity'], time())) $aree[] = $row;
        }
    }
    return ['aree' => $aree, 'ultimo' => $ultimo];
}
