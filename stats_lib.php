<?php
// stats_lib.php - I numeri delle statistiche, senza HTML: li usano la pagina (stats.php) e
// l'app Android (api.php). Lancia un'eccezione se l'archivio non c'e' o non si legge.
require_once __DIR__ . '/percorsi.php';
require_once __DIR__ . '/lingua_lib.php';
require_once __DIR__ . '/geo_lib.php';

/** $tipo: 'mil' (di base), 'int' o '' per tutti. Su questa connessione events e aircraft restano ristrette all'ambito. */
function stats_dati(SQLite3 $db, mixed $tipo): array {
    // Ambito: i numeri restano quelli dei militari; i voli d'interesse si
    // guardano a parte (o insieme) dal selettore sotto il titolo.
    $haInteresse = interesse_disponibile($db) && $db->querySingle("SELECT 1 FROM main.aircraft WHERE interest IS NOT NULL LIMIT 1");
    $tipo = $haInteresse ? tipo_contatti($tipo, 'mil') : '';
    ambito_contatti($db, $tipo);

    $eventsExist = $db->querySingle("SELECT name FROM sqlite_master WHERE type='table' AND name='aircraft'");
    if (!$eventsExist) {
        throw new Exception("Tabella 'aircraft' mancante. Esegui prima l'import CSV.");
    }

    // ================== STATISTICHE DATABASE ==================
    $dbSizeBytes = filesize(EVENTS_DB_PATH);
    $dbSize = round($dbSizeBytes / 1024, 1) . ' KB';
    if ($dbSizeBytes > 1024 * 1024) {
        $dbSize = round($dbSizeBytes / (1024 * 1024), 2) . ' MB';
    }

    $numEvents = $db->querySingle("SELECT COUNT(*) FROM events");
    $numAircraft = $db->querySingle("SELECT COUNT(*) FROM aircraft");
    // tutti i numeri nell'ambito scelto: prima identita', giorni, note e rarita' restavano sull'archivio intero
    $numIdentities = $db->querySingle("SELECT COUNT(*) FROM aircraft_identity WHERE hex IN (SELECT hex FROM aircraft)");
    $numActiveDays = $db->querySingle("SELECT COUNT(DISTINCT date) FROM daily_hex WHERE hex IN (SELECT hex FROM aircraft)");
    $numNotes = $db->querySingle("SELECT COUNT(*) FROM notes WHERE note IS NOT NULL AND note != '' AND hex IN (SELECT hex FROM aircraft)");

    // Regole personalizzate di nazionalità (stessa fonte di index.php/map.php/rules.php)
    $customRules = loadCountryRules($db); // geo_lib.php: unica fonte, ordine = precedenza

    // ================== QUERY PER GRAFICI ==================

    // 1. Altitudini
    $altBins = $db->query("SELECT
        COALESCE(SUM(CASE WHEN alt_ft BETWEEN 0 AND 9999 THEN 1 ELSE 0 END),0) AS '0-10k',
        COALESCE(SUM(CASE WHEN alt_ft BETWEEN 10000 AND 19999 THEN 1 ELSE 0 END),0) AS '10-20k',
        COALESCE(SUM(CASE WHEN alt_ft BETWEEN 20000 AND 29999 THEN 1 ELSE 0 END),0) AS '20-30k',
        COALESCE(SUM(CASE WHEN alt_ft >= 30000 THEN 1 ELSE 0 END),0) AS '30k+'
        FROM aircraft WHERE typeof(alt_ft) IN ('integer', 'real')")->fetchArray(SQLITE3_ASSOC);
    // typeof(): alcune quote sono stringhe vuote ('') e in SQLite un testo è sempre
    // "maggiore" di un numero, quindi finivano tutte nella fascia 30k+.

    // 2. Modelli più frequenti
    $models = [];
    $res = $db->query("SELECT model_t, COUNT(*) as cnt FROM aircraft WHERE model_t IS NOT NULL AND model_t != '' GROUP BY model_t ORDER BY cnt DESC LIMIT 10");
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) $models[] = $row;

    // 3. Rarità
    $rarity = [];
    $res = $db->query("SELECT rarity, COUNT(*) as cnt FROM rarity_cache WHERE hex IN (SELECT hex FROM aircraft) GROUP BY rarity");
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) $rarity[] = $row;

    // 4. Velocità media per modello
    $speedData = [];
    // solo velocità credibili e numeriche: «'' > 0» è vero in SQLite e AVG contava il testo come 0
    $res = $db->query("WITH " . sql_cte_velocita() . " SELECT a.model_t, AVG(a.gs_kt) as avg_speed FROM aircraft a LEFT JOIN vm ON vm.model_t = a.model_t
                       WHERE " . sql_velocita_credibile('a.gs_kt', 'a.category') . " GROUP BY a.model_t ORDER BY avg_speed DESC LIMIT 10");
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) $speedData[] = $row;

    // 5. Contatti distinti per giorno (ultimi 30 giorni, calendario italiano).
    // Prima si contavano gli aerei di `aircraft` per data dell'ULTIMO avvistamento:
    // un mezzo visto ogni giorno compariva solo nel giorno più recente e i giorni
    // passati si "svuotavano" col tempo. Ora si parte da events (ogni avvistamento)
    // e si contano gli hex distinti per giorno italiano (non UTC).
    $romeTz = new DateTimeZone('Europe/Rome');
    $utcTz = new DateTimeZone('UTC');
    $firstDay = (new DateTime('today', $romeTz))->modify('-29 days');
    $cutoffUtc = (clone $firstDay)->setTimezone($utcTz)->format('Y-m-d H:i:s') . ' UTC';
    $dailyHex = [];
    $stmt = $db->prepare("SELECT hex, first_seen_utc FROM events WHERE first_seen_utc >= :c");
    $stmt->bindValue(':c', $cutoffUtc);
    $res = $stmt->execute();
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
        $ts = strtotime($row['first_seen_utc']);
        if ($ts === false) continue;
        $day = (new DateTime('@' . $ts))->setTimezone($romeTz)->format('Y-m-d');
        $dailyHex[$day][$row['hex']] = true;
    }
    $dates = [];
    for ($i = 0, $d = clone $firstDay; $i < 30; $i++, $d->modify('+1 day')) {
        $k = $d->format('Y-m-d');
        $dates[] = ['day' => $k, 'cnt' => isset($dailyHex[$k]) ? count($dailyHex[$k]) : 0];
    }

    // 6. Top 10 HEX più frequenti
    $hexs = [];
    $res = $db->query("SELECT hex, COUNT(*) as cnt FROM events GROUP BY hex ORDER BY cnt DESC LIMIT 10");
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) $hexs[] = $row;

    // 6b. Classifica HEX più frequenti (per la sezione Classifiche, con l'ultimo nominativo: MAX(callsign) dava il piu' alto in ordine alfabetico)
    $topHexes = [];
    $res = $db->query("SELECT hex, (SELECT a.callsign FROM main.aircraft a WHERE a.hex = events.hex) AS callsign, COUNT(*) as cnt FROM events GROUP BY hex ORDER BY cnt DESC LIMIT 15");
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) $topHexes[] = $row;

    // 7. Nazionalità
    $countryCounts = [];
    $res = $db->query("SELECT hex, reg, callsign FROM aircraft");
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
        $country = getCountryCode($row['hex'] ?? '', $row['reg'], $row['callsign'], $customRules);
        $countryCounts[$country] = ($countryCounts[$country] ?? 0) + 1;
    }
    arsort($countryCounts);
    $countryLabels = array_keys($countryCounts);
    $countryValues = array_values($countryCounts);

    // 7b. Classifica Forze Aeree/Compagnie (codice operatore: dal callsign, da una regola o dallo storico)
    $operatorCounts = [];
    // anche gli operatori dedotti da regole e storico, come in tabella: cosi' il
    // numero qui e le righe che si aprono con un clic coincidono nel criterio
    $operatorRules = loadOperatorRules($db);
    $operatorHistory = loadOperatorHistory($db, $operatorRules);
    $res = $db->query("SELECT hex, callsign, reg, model_t FROM aircraft");
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
        [$op] = resolveOperator($row['hex'], $row['callsign'] ?? '', $row['reg'] ?? '', $row['model_t'] ?? '', $operatorRules, $operatorHistory);
        if ($op !== null) {
            $operatorCounts[$op] = ($operatorCounts[$op] ?? 0) + 1;
        }
    }
    arsort($operatorCounts);
    $topOperators = array_slice($operatorCounts, 0, 15, true);

    // 7c. Classifica Callsign (esatti, storico completo su events)
    $topCallsigns = [];
    $res = $db->query("SELECT callsign, COUNT(*) as cnt FROM events WHERE callsign IS NOT NULL AND callsign != '' GROUP BY callsign ORDER BY cnt DESC LIMIT 15");
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) $topCallsigns[] = $row;

    // 7d. Classifica Registrazioni (esatte, storico completo su events)
    $topRegs = [];
    $res = $db->query("SELECT reg, COUNT(*) as cnt FROM events WHERE reg IS NOT NULL AND reg != '' GROUP BY reg ORDER BY cnt DESC LIMIT 15");
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) $topRegs[] = $row;

    // 8. Record e primati
    // Primati su tutti i contatti registrati (prima: sull'ultima istantanea di ogni velivolo),
    // solo con valori credibili: i dati grezzi restano, ma un PC-7 a 1.967 kt non è un primato
    $recordAlt = $db->query("SELECT hex, callsign, model_t, alt_ft FROM events
        WHERE typeof(alt_ft) IN ('integer','real') AND alt_ft > 0 AND alt_ft <= 80000
        ORDER BY alt_ft DESC LIMIT 1")->fetchArray(SQLITE3_ASSOC);

    $recordSpeed = $db->query("WITH " . sql_cte_velocita() . " SELECT e.hex, e.callsign, e.model_t, e.gs_kt FROM events e LEFT JOIN vm ON vm.model_t = e.model_t
        WHERE " . sql_velocita_credibile('e.gs_kt', 'e.category') . " ORDER BY e.gs_kt DESC LIMIT 1")->fetchArray(SQLITE3_ASSOC);

    $recordStreak = $db->query("SELECT hex, callsign, model_t, max_consecutive_days FROM aircraft
        ORDER BY max_consecutive_days DESC LIMIT 1")->fetchArray(SQLITE3_ASSOC);

    $recordConsistency = $db->query("SELECT hex, callsign, model_t, seen_count FROM aircraft
        ORDER BY seen_count DESC LIMIT 1")->fetchArray(SQLITE3_ASSOC);

    // Giorno più intenso e heatmap settimana x ora: calcolati in ora italiana
    // (prima in UTC, cioè sfasati di 1-2 ore e con i giorni tagliati alle 01/02).
    $eventsPerDay = [];
    $heatmapDayNames = [t('Domenica'), t('Lunedì'), t('Martedì'), t('Mercoledì'), t('Giovedì'), t('Venerdì'), t('Sabato')];
    $heatmapMatrix = array_fill(0, 7, array_fill(0, 24, 0));
    $res = $db->query("SELECT first_seen_utc FROM events WHERE first_seen_utc IS NOT NULL AND first_seen_utc != ''");
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
        $ts = strtotime($row['first_seen_utc']);
        if ($ts === false) continue;
        $local = (new DateTime('@' . $ts))->setTimezone($romeTz);
        $day = $local->format('Y-m-d');
        $eventsPerDay[$day] = ($eventsPerDay[$day] ?? 0) + 1;
        $heatmapMatrix[(int)$local->format('w')][(int)$local->format('G')]++;
    }
    $busiestDay = null;
    if ($eventsPerDay) {
        arsort($eventsPerDay);
        $busiestDay = ['day' => array_key_first($eventsPerDay), 'cnt' => reset($eventsPerDay)];
    }
    $heatmapMax = max(array_map('max', $heatmapMatrix));

    // 9. Codici squawk
    $squawkTop = [];
    $res = $db->query("SELECT squawk, COUNT(*) as cnt FROM events
        WHERE squawk IS NOT NULL AND squawk != '' AND squawk != '0000'
        GROUP BY squawk ORDER BY cnt DESC LIMIT 10");
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) $squawkTop[] = $row;

    $emergencySquawks = [];
    $res = $db->query("SELECT first_seen_utc, hex, callsign, reg, model_t, squawk, alt_ft
        FROM events WHERE squawk IN ('7500','7600','7700') ORDER BY first_seen_utc DESC");
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) $emergencySquawks[] = $row;

    return compact('haInteresse', 'tipo', 'dbSizeBytes', 'dbSize', 'numEvents', 'numAircraft', 'numIdentities', 'numActiveDays', 'numNotes', 'altBins', 'models', 'rarity', 'speedData', 'dates', 'hexs', 'topHexes', 'countryCounts', 'countryLabels', 'countryValues', 'topOperators', 'topCallsigns', 'topRegs', 'recordAlt', 'recordSpeed', 'recordStreak', 'recordConsistency', 'busiestDay', 'heatmapDayNames', 'heatmapMatrix', 'heatmapMax', 'squawkTop', 'emergencySquawks');
}
