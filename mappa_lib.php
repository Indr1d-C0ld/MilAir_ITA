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

/** I contatti con una posizione, dal piu' recente, con le correzioni manuali; `live` = 1 per i voli in corso. */
function mappa_contatti(SQLite3 $db): array {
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
    $markers = [];
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
        // Nazionalità e bandiera
        $row['country'] = getCountryCode($row['hex'], $row['reg'], $row['callsign'], $customRules);
        $row['country_flag'] = countryToEmoji($row['country']);
        $row['rarity'] = $row['rarity'] ?: 'Common';

        // Volo in corso: posizione, quota, velocita' e prua del minuto, non dell'ultima registrazione
        $row['live'] = 0;
        $v = $posVive[$row['hex']] ?? null;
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
            $aree[] = $row;
            if ($ultimo === null || $row['fetched_at'] > $ultimo) $ultimo = $row['fetched_at'];
        }
    }
    return ['aree' => $aree, 'ultimo' => $ultimo];
}
