<?php
require_once __DIR__ . '/percorsi.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/geo_lib.php';
require_once __DIR__ . '/watchlist_lib.php';
auth_bootstrap();

$dbPath = EVENTS_DB_PATH;
$db = new SQLite3($dbPath, SQLITE3_OPEN_READONLY);
$db->busyTimeout(5000);

function formatDateIt($utcString) {
    if (empty($utcString)) {
        return '';
    }
    $clean = str_replace(' UTC', '', trim($utcString));
    try {
        $date = new DateTime($clean, new DateTimeZone('UTC'));
        $date->setTimezone(new DateTimeZone('Europe/Rome'));
        return $date->format('d/m/Y H:i:s');
    } catch (Exception $e) {
        return htmlspecialchars($utcString);
    }
}
// Regole personalizzate per la nazionalità (stesse usate in index.php)
$customRules = loadCountryRules($db); // geo_lib.php: unica fonte, ordine = precedenza

vista_corretta($db, 'aircraft');   // con le correzioni manuali
// Legge tutti i marker (limitati a 5000 per performance)
$colInteresse = interesse_disponibile($db) ? 'a.interest' : 'NULL';
$colPrua = colonna_disponibile($db, 'aircraft', 'track') ? 'a.track' : 'NULL';
// Posizioni vive: l'ultima di ogni volo in corso, che il logger tiene in RAM e
// aggiorna a ogni giro. In archivio la posizione e' quella dell'ultima
// registrazione, vecchia anche di mezz'ora.
$vive = is_file(POSIZIONI_VIVE_PATH) ? json_decode((string)@file_get_contents(POSIZIONI_VIVE_PATH), true) : null;
$posVive = (is_array($vive) && time() - (int)($vive['agg'] ?? 0) < 300 && is_array($vive['pos'] ?? null)) ? $vive['pos'] : [];
$res = $db->query("SELECT a.hex, a.callsign, a.reg, a.model_t, a.lat, a.lon, a.alt_ft, a.gs_kt, a.squawk, a.last_seen_utc, a.ground,
                          $colInteresse AS interest, $colPrua AS track, r.rarity AS rarity,
                          (SELECT e.callsign IS NULL OR e.callsign = '' FROM main.events e WHERE e.first_seen_utc = a.last_seen_utc AND e.hex = a.hex) AS cs_vecchio
                   FROM aircraft a
                   LEFT JOIN rarity_cache r ON a.hex = r.hex
                   WHERE a.lat IS NOT NULL AND a.lon IS NOT NULL
                   ORDER BY a.last_seen_utc DESC
                   LIMIT 5000");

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
    // Aggiungi URL per filtri tabella
    $row['hex_url']    = 'index.php?hex=' . urlencode($row['hex']) . '&sort=ident_last_seen&order=desc';
    $row['reg_url']    = !empty($row['reg']) ? 'index.php?reg=' . urlencode($row['reg']) . '&sort=ident_last_seen&order=desc' : '';
    $row['model_url']  = !empty($row['model_t']) ? 'index.php?model=' . urlencode($row['model_t']) . '&sort=ident_last_seen&order=desc' : '';

    // Data formattata in italiano e ora italiana (ULTIMO avvistamento)
    $row['last_seen_it'] = formatDateIt($row['last_seen_utc']);
    // Istante in millisecondi per i filtri JS: "2026-09-18 09:44:07 UTC" non è un
    // formato che tutti i browser sanno leggere con new Date() (Safari no).
    $row['last_seen_ms'] = (strtotime($row['last_seen_utc']) ?: 0) * 1000;

    // Aggiungi silhouette se esiste
    $safeType = preg_replace('/[^A-Za-z0-9_\-]/', '', strtoupper(trim($row['model_t'] ?? '')));
    $silhouettePath = null;
    if ($safeType !== '') {
        $exts = ['bmp', 'png', 'svg', 'gif'];
        foreach ($exts as $ext) {
            $localFile = __DIR__ . '/silhouettes/' . $safeType . '.' . $ext;
            if (file_exists($localFile) && filesize($localFile) > 0) {
                $silhouettePath = 'silhouettes/' . $safeType . '.' . $ext;
                break;
            }
        }
    }
    $row['silhouette'] = $silhouettePath ?: null;

    $markers[] = $row;
}

// Ottieni il timestamp Unix per ogni marker per il filtraggio client-side
$markersJson = json_script($markers);

// Layer NOTAM (aree geografiche delimitate), se la cache esiste
$notamAreas = [];
$notamUpdatedAt = null;
$notamsTableExists = $db->querySingle("SELECT name FROM sqlite_master WHERE type='table' AND name='notams_cache'");
if ($notamsTableExists) {
    $resNotam = $db->query("SELECT id, lat, lon, area_type, radius_nm, polygon_json, reference, meaning, notam_text, validity, fl_lower, fl_upper, fetched_at
        FROM notams_cache
        WHERE area_type IN ('circle', 'polygon')
        ORDER BY id");
    while ($row = $resNotam->fetchArray(SQLITE3_ASSOC)) {
        if ($row['area_type'] === 'polygon' && !empty($row['polygon_json'])) {
            $row['polygon'] = json_decode($row['polygon_json'], true);
        }
        unset($row['polygon_json']);
        $notamAreas[] = $row;
        if ($notamUpdatedAt === null || $row['fetched_at'] > $notamUpdatedAt) {
            $notamUpdatedAt = $row['fetched_at'];
        }
    }
}
// L'ultima voce nuova o cambiata: se la fonte non ne manda da giorni, la mappa lo dice.
// Dal 7/12 al 15/12 la fonte non ha mandato nulla di nuovo e la mappa scriveva «agg.»
// con l'ora dell'ultimo controllo, come se i dati fossero freschi.
$notamUltimoNuovo = $notamUpdatedAt;
$notamFermoGiorni = $notamUltimoNuovo ? intdiv(time() - (int)strtotime($notamUltimoNuovo . ' UTC'), 86400) : 0;
// L'ultimo controllo riuscito (fetch_notams.php lo segna in RAM); dopo un
// riavvio, finche' non ne arriva uno, la data dell'ultima voce cambiata.
$notamControllo = @filemtime(MILAIR_RAM . '/cache/notams-controllati');
if ($notamControllo && $notamAreas) {
    $notamUpdatedAt = gmdate('Y-m-d H:i:s', $notamControllo);
}
$notamAreasJson = json_script($notamAreas);

// Schemi di volo degli ultimi 14 giorni (orbite, circuiti, ingressi nelle aree
// sorvegliate), che il logger riconosce sulle tracce: uno strato della mappa.
$schemi = [];
if ($db->querySingle("SELECT name FROM sqlite_master WHERE type='table' AND name='schemi'")) {
    $colNota = colonna_disponibile($db, 'schemi', 'nota') ? 'nota' : 'NULL AS nota';
    $st = $db->prepare("SELECT hex, tipo, rilevato_utc, lat, lon, raggio_nm, minuti, quota_ft, zona, callsign, interest, $colNota
                        FROM schemi WHERE rilevato_utc >= ? AND lat IS NOT NULL ORDER BY id DESC LIMIT 500");
    $st->bindValue(1, gmdate('Y-m-d H:i:s', time() - 14 * 86400) . ' UTC');
    $rs = $st->execute();
    while ($s = $rs->fetchArray(SQLITE3_ASSOC)) {
        $s['quando'] = formatDateIt($s['rilevato_utc']);
        $s['lista'] = empty($s['interest']) ? null : watchlist_etichetta($s['interest']);
        $s['nota'] = schema_nota($s['nota']);
        $schemi[] = $s;
    }
}
?>
<!DOCTYPE html>
<html lang="<?= milair_lingua() ?>">
<head>
    <meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= t('Mappa Voli Militari') ?></title>
    <link rel="stylesheet" href="leaflet/leaflet.css" />
    <link rel="stylesheet" href="style.css">
    <script src="leaflet/leaflet.js"></script>
    <style>
        body { margin: 0; padding: 0; }
        #map { height: calc(100vh - 60px); width: 100%; }
        /* Navbar centrata in alto, larghezza limitata per non invadere gli angoli
           dove Leaflet mette i controlli zoom (in alto a sinistra) e layer
           (in alto a destra) — evita la sovrapposizione invece di rincorrerla. */
        .nav-links {
            display: flex;
            flex-wrap: wrap;
            justify-content: center;
            align-items: center;
            gap: 4px 12px;
            position: absolute;
            top: 10px;
            left: 50%;
            transform: translateX(-50%);
            width: max-content;
            max-width: calc(100vw - 180px);
            z-index: 1000;
            background: rgba(255,255,255,0.92);
            padding: 6px 14px;
            border-radius: 5px;
            box-shadow: 0 2px 6px rgba(0,0,0,0.3);
            font-family: 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif;
            font-size: 0.92em;
        }
        .nav-links-primary {
            display: flex;
            flex-wrap: wrap;
            justify-content: center;
            align-items: center;
            gap: 3px 10px;
        }
        .nav-links-secondary {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-shrink: 0;
            margin-left: 0;
        }
        .nav-links a { margin-right: 0; text-decoration: none; font-weight: 500; color: #007bff; }
        .nav-links a:hover { text-decoration: underline; }
        .alert-bell-wrap { padding-right: 8px; margin-right: 0; border-right: 1px solid rgba(0,0,0,0.15); }
        .alert-bell { font-size: 0.95em; padding: 2px 6px; }

        .leaflet-popup-content a { color: #007bff; text-decoration: none; }
        .leaflet-popup-content a:hover { color: #0056b3; text-decoration: none; }

        .time-controls {
            position: absolute;
            bottom: 20px;
            left: 50%;
            transform: translateX(-50%);
            z-index: 1000;
            background: rgba(255,255,255,0.95);
            padding: 10px 15px;
            border-radius: 8px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.2);
            display: flex;
            gap: 10px;
            align-items: center;
            flex-wrap: wrap;
        }
        .time-controls label { font-weight: 500; }
        .period-status { font-size: 0.9em; color: #495057; }
        .time-controls select, .time-controls input[type="range"] {
            vertical-align: middle;
        }
        .quick-buttons a {
            padding: 4px 8px;
            background: #007bff;
            color: white;
            border-radius: 4px;
            text-decoration: none;
            font-size: 0.9em;
        }
        .quick-buttons a:hover { background: #0056b3; }

        .map-legend {
            position: absolute;
            top: 60px;
            right: 10px;
            z-index: 1000;
            background: rgba(255,255,255,0.95);
            padding: 10px 12px;
            border-radius: 8px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.2);
            font-family: 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif;
            font-size: 0.85em;
            max-width: 220px;
            max-height: 60vh;
            overflow-y: auto;
            display: none;
        }
        .map-legend h4 { margin: 0 0 6px; font-size: 0.95em; }
        .map-legend .gradient-bar {
            height: 12px;
            border-radius: 3px;
            margin-bottom: 4px;
        }
        .map-legend .gradient-labels {
            display: flex;
            justify-content: space-between;
            font-size: 0.85em;
            color: #495057;
        }
        .map-legend .legend-swatch {
            display: inline-block;
            width: 10px;
            height: 10px;
            border-radius: 50%;
            margin-right: 6px;
            vertical-align: middle;
        }
        .map-legend .legend-row {
            white-space: nowrap;
            margin-bottom: 3px;
        }
        .track-info {
            position: absolute;
            top: 60px;
            left: 10px;
            z-index: 1000;
            background: rgba(255,255,255,0.95);
            padding: 6px 10px;
            border-radius: 6px;
            box-shadow: 0 2px 6px rgba(0,0,0,0.3);
            font-family: 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif;
            font-size: 0.85em;
            display: none;
        }
        .track-info button {
            margin-left: 8px;
            border: none;
            background: none;
            cursor: pointer;
            color: #dc3545;
            font-weight: bold;
        }
        .track-info button.isolate-btn {
            color: #007bff;
        }
        .notam-controls {
            position: absolute;
            bottom: 20px;
            right: 10px;
            z-index: 1000;
            max-width: 260px;
            background: rgba(255,255,255,0.95);
            padding: 8px 12px;
            border-radius: 8px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.2);
            font-family: 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif;
            font-size: 0.85em;
        }
        .notam-controls .notam-fermi { color: #ffb35c; }
        .notam-controls .notam-meta {
            color: #6c757d;
            font-size: 0.9em;
            margin-top: 3px;
        }
        .leaflet-popup-content .notam-text {
            font-size: 0.85em;
            max-height: 200px;
            overflow-y: auto;
            display: block;
            margin-top: 4px;
        }

        /* Su schermi molto stretti la formula "centrata con margine calcolato"
           non lascia spazio a sufficienza: la navbar scende sotto il controllo
           zoom di Leaflet invece di provare a stargli accanto. */
        @media (max-width: 480px) {
            .nav-links {
                top: 82px;
                left: 8px;
                right: 8px;
                transform: none;
                width: auto;
                max-width: none;
            }
        }
    </style>
</head>
<body>
    <?php render_nav('map.php'); ?>
    <div id="map"></div>

    <!-- Info layer opzionali (attivabili dal selettore layer in alto a destra) -->
    <div class="notam-controls">
        <div class="notam-meta">
            <?php if ($notamUpdatedAt): ?>
                <?= t('🚧 NOTAM: %d aree · agg. %s', count($notamAreas), h(formatDateIt($notamUpdatedAt))) ?><br>
                <?php if ($notamFermoGiorni >= 2): ?>
                    <span class="notam-fermi">⚠️ <?= t('Nessun NOTAM nuovo dal %s: la fonte potrebbe essere ferma.', h(formatDateIt($notamUltimoNuovo))) ?></span><br>
                <?php endif; ?>
            <?php else: ?>
                <?= t('🚧 NOTAM: cache non ancora popolata.') ?><br>
            <?php endif; ?>
            <?= t('Fonti:') ?> <a href="https://notaminfo.com/ITALYMAP" target="_blank">notaminfo.com</a> ·
            <a href="https://dataspace.copernicus.eu/" target="_blank">Copernicus</a> ·
            <a href="https://openweathermap.org/" target="_blank">OpenWeather</a>
        </div>
    </div>

    <!-- Legenda colore dinamica -->
    <div class="map-legend" id="mapLegend"></div>

    <!-- Traccia storica attiva -->
    <div class="track-info" id="trackInfo">
        <?= t('🛰️ Traccia:') ?> <span id="trackHexLabel"></span>
        <button type="button" class="isolate-btn" id="isolateTrackBtn" onclick="toggleIsolateTrack()"><?= t('🎯 Isola') ?></button>
        <button type="button" onclick="hideTrack(); updateMarkers();"><?= t('✖ Nascondi') ?></button>
    </div>

    <!-- Controlli: una barra sempre visibile (periodi rapidi e conteggio) e, sotto
         «Filtri», tutto il resto. Su telefono e nei riquadri stretti dell'app i
         filtri partono chiusi: prima il pannello aperto copriva mezza cartina. -->
    <div class="time-controls dock" id="dock">
        <div class="dock-barra">
            <div class="quick-buttons">
                <a href="#" data-period="today"><?= t('Oggi') ?></a>
                <a href="#" data-period="week" class="attivo"><?= t('7 giorni') ?></a>
                <a href="#" data-period="month"><?= t('Mese') ?></a>
                <a href="#" data-period="year"><?= t('Anno') ?></a>
                <a href="#" data-period="all"><?= t('Sempre') ?></a>
            </div>
            <span id="periodStatus" class="period-status"></span>
            <button type="button" class="dock-apri" id="dockApri" aria-expanded="true" aria-controls="dockCorpo"><?= t('Filtri') ?></button>
        </div>
        <div class="dock-corpo" id="dockCorpo">
            <label><?= t('Unità:') ?>
                <select id="timeUnit">
                    <option value="hours"><?= t('Ore') ?></option>
                    <option value="days" selected><?= t('Giorni') ?></option>
                    <option value="weeks"><?= t('Settimane') ?></option>
                    <option value="months"><?= t('Mesi') ?></option>
                </select>
            </label>
            <label><?= t('Periodo:') ?>
                <input type="range" id="timeSlider" min="1" max="3650" value="7">
                <span id="sliderValue">7</span>
            </label>
            <label><?= t('Colora per:') ?>
                <select id="colorMode">
                    <option value="none"><?= t('Nessuna (simbolo neutro)') ?></option>
                    <option value="alt"><?= t('Altitudine') ?></option>
                    <option value="speed"><?= t('Velocità') ?></option>
                    <option value="country"><?= t('Nazionalità') ?></option>
                    <option value="rarity" selected><?= t('Rarità') ?></option>
                </select>
            </label>
            <label><?= t('Contatti:') ?>
                <select id="tipoContatti">
                    <option value="" selected><?= t('Tutti') ?></option>
                    <option value="mil"><?= t('Solo militari') ?></option>
                    <option value="int"><?= t('Solo d\'interesse') ?></option>
                    <option value="wl"><?= t('◈ In watchlist, militari compresi') ?></option>
                    <?= liste_interesse_opzioni($db, '', 'lista:') ?>
                </select>
            </label>
            <label>
                <input type="checkbox" id="emergencyOnly">
                <?= t('🚨 Solo squawk emergenza') ?>
            </label>
        </div>
    </div>

    <?= lingua_script([
        'Immagini satellitari:',
        'Ultimo nominativo noto: in questo contatto non lo trasmette',
        'massima', 'alta', 'media', 'bassa', 'minima', 'Fascia %s', 'Velivoli sulla cartina',
        "Rombo: volo d'interesse, non militare, seguito per scelta",
        'Cerchio tratteggiato: militare che è anche nella watchlist',
        'Colore: il gruppo. Più pieno e luminoso, più grave (fasce da 5 a 1)',
        'Anello rosso e sagoma più grande: squawk di emergenza',
        'Meteo:',
        '☁️ Nuvole',
        '🌧️ Precipitazioni',
        '💨 Vento',
        '🌡️ Temperatura',
        '🌀 Orbita',
        '🌀 Circuito',
        '📍 Ingresso in area',
        '📐 Rilievo a pettine',
        '%s min entro %s NM',
        'circa %s ft',
        'Notturna (Esri)',
        '🗺️ Stradale (Esri)',
        '🛰️ Satellite (Copernicus)',
        '🚧 NOTAM (Italia)',
        '🌀 Schemi di volo, 14 giorni (%s)',
        'Altitudine',
        'Velocità',
        'Rarità',
        'Nazionalità',
        'Nessun contatto',
        '👁️ Mostra tutti',
        '🎯 Isola',
        'Traccia non disponibile per il periodo selezionato (servono almeno 2 posizioni).',
        'nessuna posizione nel periodo',
        'punti',
        'Errore nel caricamento della traccia.',
        'Interferenza illecita (dirottamento)',
        'Guasto radio / perdita comunicazioni',
        'Emergenza generale',
        'Sì',
        'No',
        'N/D',
        'Volo d\'interesse, non militare per adsb.fi',
        'Naz:',
        'Reg:',
        'Modello:',
        'Alt:',
        'Vel:',
        'Prua:',
        'A terra:',
        'in volo ora',
        '🛰️ Mostra traccia storica',
        '🔥 Heatmap di questo contatto',
        '🪪 Scheda del contatto',
        'Nessun contatto nel periodo selezionato',
        'contatto',
        'contatti',
    ]) ?>
    <script>
        const map = L.map('map').setView([42.5, 12.5], 6);

        // Tile: tile.openstreetmap.org blocca ormai questo traffico (403 policy
        // anti-abuso) e i tile CARTO anonimi richiedono adesso una API key.
        // Esri World Street Map non richiede chiave per uso leggero come questo.
        // Nota: l'URL Esri usa l'ordine {z}/{y}/{x} (non {z}/{x}/{y}).
        const osmLayer = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Street_Map/MapServer/tile/{z}/{y}/{x}', {
            attribution: 'Tiles &copy; Esri &mdash; Source: Esri, DeLorme, NAVTEQ',
            maxZoom: 19
        });
        // Base predefinita: il grigio scuro di Esri (stesso fornitore, nessuna
        // chiave), con le etichette in un livello a parte. Sul fondo scuro i
        // contatti colorati si leggono a colpo d'occhio.
        const notturnaLayer = L.layerGroup([
            L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/Canvas/World_Dark_Gray_Base/MapServer/tile/{z}/{y}/{x}', {
                attribution: 'Tiles &copy; Esri &mdash; Esri, HERE, Garmin, OpenStreetMap', maxZoom: 16
            }),
            L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/Canvas/World_Dark_Gray_Reference/MapServer/tile/{z}/{y}/{x}', {
                maxZoom: 16
            })
        ]).addTo(map);
        window.addEventListener('load', () => map.invalidateSize());

        const satelliteLayer = L.tileLayer('satellite_tile.php?z={z}&x={x}&y={y}', {
            minZoom: 4,
            maxZoom: 16,
            attribution: tr('Immagini satellitari:') + ' <a href="https://dataspace.copernicus.eu/" target="_blank">Copernicus Sentinel-2</a>'
        });

        const weatherLayerDefs = {
            [tr('☁️ Nuvole')]: 'clouds_new',
            [tr('🌧️ Precipitazioni')]: 'precipitation_new',
            [tr('💨 Vento')]: 'wind_new',
            [tr('🌡️ Temperatura')]: 'temp_new'
        };
        const weatherLayers = {};
        Object.keys(weatherLayerDefs).forEach(label => {
            weatherLayers[label] = L.tileLayer('weather_tile.php?layer=' + weatherLayerDefs[label] + '&z={z}&x={x}&y={y}', {
                maxZoom: 18,
                opacity: 0.7,
                attribution: tr('Meteo:') + ' <a href="https://openweathermap.org/" target="_blank">OpenWeather</a>'
            });
        });

        // Il simbolo di un contatto: un aereo visto dall'alto, colorato secondo
        // «Colora per» (neutro se nessuna colorazione), piu' grande e rosso con
        // un alone per gli squawk di emergenza. La sagoma punta dove punta l'aereo;
        // i contatti registrati prima che il logger salvasse la prua puntano a nord.
        // I voli d'interesse (non militari seguiti per scelta) hanno un rombo attorno alla
        // sagoma, i militari in watchlist un cerchio tratteggiato: nel colore del gruppo, che
        // dice la gravita' (watchlist_lib.php). Rombo piu' pieno e alone salendo di fascia.
        const STILI_LISTE = <?= json_script((object)watchlist_stili($db)) ?>;
        const STILE_RISERVA = {colore: <?= json_script(WATCHLIST_COLORE) ?>, fascia: <?= WATCHLIST_FASCIA ?>};
        const FASCE = {5: [.30, 5], 4: [.24, 4], 3: [.18, 3], 2: [.12, 0], 1: [.08, 0]};   // riempimento, alone (px)
        function stileLista(lista) { return STILI_LISTE[lista] || STILE_RISERVA; }
        // Il distintivo di una lista, come watchlist_badge() in PHP
        function badgeLista(lista, nome, militare, titolo) {
            const st = stileLista(lista);
            return ` <span class="distintivo-interesse${militare ? ' distintivo-mil' : ''} fascia-${st.fascia}" style="--lista:${esc(st.colore)}"${titolo ? ` title="${esc(titolo)}"` : ''}>${militare ? '◈' : '◆'} ${esc(nome)}</span>`;
        }
        function iconaContatto(colore, emergenza, interesse, prua, wl) {
            const lato = emergenza ? 30 : (interesse || wl ? 26 : 22);
            const st = interesse ? stileLista(interesse) : (wl ? {colore: wl.colore, fascia: wl.fascia || STILE_RISERVA.fascia} : null);
            const [pieno, alone2] = st ? (FASCE[st.fascia] || FASCE[2]) : [0, 0];
            const tinta = st ? st.colore : '';
            const rombo = interesse ? '<path d="M12 .9 23.1 12 12 23.1.9 12Z" fill="' + tinta + '" fill-opacity="' + pieno + '" stroke="' + tinta + '" stroke-width="1.3"/>' : '';
            // Militare in watchlist: un cerchio tratteggiato nel colore del suo gruppo
            const cerchio = wl ? `<circle cx="12" cy="12" r="11" fill="none" stroke="${tinta}" stroke-width="1.4" stroke-dasharray="3 2"/>` : '';
            const sagoma = 'M12 2.5c.8 0 1.3.9 1.3 2v5.2l7.2 4.3v2l-7.2-2.2v4.6l2.2 1.7v1.6L12 20.8l-3.5.9v-1.6l2.2-1.7v-4.6L3.5 16v-2l7.2-4.3V4.5c0-1.1.5-2 1.3-2z';
            const alone = emergenza ? '<circle cx="12" cy="12" r="11" fill="none" stroke="#ff5b6e" stroke-width="1.2" opacity=".8"/>' : '';
            return L.divIcon({
                className: 'contatto' + (emergenza ? ' emergenza' : '') + (interesse ? ' interesse' : ''),
                iconSize: [lato, lato], iconAnchor: [lato / 2, lato / 2], popupAnchor: [0, -lato / 2],
                html: `<svg viewBox="0 0 24 24" width="${lato}" height="${lato}"${alone2 ? ` style="filter:drop-shadow(0 0 ${alone2}px ${tinta})"` : ''}>${rombo}${cerchio}${alone}<path d="${sagoma}" fill="${colore}" stroke="#0a0f14" stroke-width="1.1"${prua == null ? '' : ` transform="rotate(${Math.round(prua)} 12 12)"`}/></svg>`
            });
        }

        const allMarkers = <?= $markersJson ?>;
        // Testo scelto da chi scrive le regole: mai dentro l'HTML cosi' com'e'
        function esc(s) {
            return String(s ?? '').replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
        }
        // Senza contatti d'interesse in archivio il filtro non serve
        if (!allMarkers.some(m => m.interest || m.wl)) {
            document.getElementById('tipoContatti').closest('label').style.display = 'none';
        }
        let layerGroup = L.layerGroup().addTo(map);
        let trackLayerGroup = L.layerGroup().addTo(map);
        let focusAperto = false;
        const focusHex = <?= json_script(is_string($_GET['focus'] ?? null) && preg_match('/^[0-9a-f]{6}$/i', $_GET['focus']) ? strtolower($_GET['focus']) : '') ?>;

        // ---------------- Layer NOTAM (aree geografiche) ----------------
        const notamAreas = <?= $notamAreasJson ?>;
        let notamLayerGroup = L.layerGroup();

        function notamPopup(n) {
            // Testi di una fonte esterna: escape di tutto; i soli <br> della validita' tornano a capo
            const conBr = s => esc(s).replace(/&lt;br\s*\/?&gt;/gi, '<br>');
            return `
                <b>${esc(n.reference || n.id)}</b><br>
                ${esc(n.meaning)}<br>
                <small>FL ${esc(n.fl_lower ?? '?')} - ${esc(n.fl_upper ?? '?')}</small><br>
                <small>${conBr(n.validity)}</small>
                <span class="notam-text">${conBr(n.notam_text)}</span>
            `;
        }

        function renderNotamLayer() {
            notamLayerGroup.clearLayers();
            notamAreas.forEach(n => {
                let shape;
                if (n.area_type === 'circle' && n.radius_nm) {
                    shape = L.circle([n.lat, n.lon], {
                        radius: n.radius_nm * 1852,
                        color: '#dc3545',
                        weight: 2,
                        opacity: 0.8,
                        dashArray: '6, 4',
                        fillColor: '#dc3545',
                        fillOpacity: 0.12
                    });
                } else if (n.area_type === 'polygon' && Array.isArray(n.polygon)) {
                    shape = L.polygon(n.polygon, {
                        color: '#dc3545',
                        weight: 2,
                        opacity: 0.8,
                        dashArray: '6, 4',
                        fillColor: '#dc3545',
                        fillOpacity: 0.12
                    });
                } else {
                    return;
                }
                shape.bindPopup(notamPopup(n), {maxWidth: 400});
                notamLayerGroup.addLayer(shape);
            });
        }
        renderNotamLayer();
        // ------------------------------------------------------------------

        // ---------------- Schemi di volo (ultimi 14 giorni) ----------------
        const schemi = <?= json_script($schemi) ?>;
        const schemiLayerGroup = L.layerGroup();
        const NOMI_SCHEMA = {orbita: tr('🌀 Orbita'), circuito: tr('🌀 Circuito'), pettine: tr('📐 Rilievo a pettine'), area: tr('📍 Ingresso in area')};
        schemi.forEach(s => {
            const testo = `<b>${esc(NOMI_SCHEMA[s.tipo] || s.tipo)}</b>${s.zona ? ' «' + esc(s.zona) + '»' : ''}<br>
                ${esc(s.callsign || tr('N/D'))} · <a href="scheda.php?hex=${encodeURIComponent(s.hex)}" target="_blank">${esc(s.hex)}</a>${s.interest ? badgeLista(s.interest, s.lista, false) : ''}<br>
                ${s.tipo === 'area' ? '' : `${tr('%s min entro %s NM', esc(s.minuti), Math.round(s.raggio_nm))}<br>`}
                ${s.quota_ft == null ? '' : `${tr('circa %s ft', Number(s.quota_ft).toLocaleString(LOCALE))}<br>`}
                ${s.nota ? `<small>⚠️ ${esc(s.nota)}</small><br>` : ''}<small>${esc(s.quando)}</small>`;
            const forma = s.tipo === 'area'
                ? L.circleMarker([s.lat, s.lon], {radius: 6, color: '#5cc8ff', weight: 2, fillColor: '#5cc8ff', fillOpacity: .35})
                : L.circle([s.lat, s.lon], {radius: Math.max(2, s.raggio_nm) * 1852, color: '#f2a33a', weight: 1.5,
                                            dashArray: s.tipo === 'circuito' ? '8, 6' : null, fillColor: '#f2a33a', fillOpacity: .08});
            schemiLayerGroup.addLayer(forma.bindPopup(testo));
        });
        // ------------------------------------------------------------------

        // ---------------- Selettore layer unificato ----------------
        const baseLayers = {
            [tr('Notturna (Esri)')]: notturnaLayer,
            [tr('🗺️ Stradale (Esri)')]: osmLayer,
            [tr('🛰️ Satellite (Copernicus)')]: satelliteLayer
        };
        const overlayLayers = Object.assign({
            [tr('🚧 NOTAM (Italia)')]: notamLayerGroup,
            [tr('🌀 Schemi di volo, 14 giorni (%s)', schemi.length)]: schemiLayerGroup
        }, weatherLayers);
        L.control.layers(baseLayers, overlayLayers, {collapsed: true}).addTo(map);
        // ------------------------------------------------------------------

        // ---------------- Colorazione dinamica dei pin ----------------
        const ALT_MAX = 45000;   // ft, tetto usato per la scala
        const SPEED_MAX = 600;   // kt, tetto usato per la scala
        // gli stessi colori della tabella (tema.css), schiariti per il fondo scuro
        const RARITY_COLORS = {
            'Mythic': '#ff4d6d', 'Legendary': '#ff9f1c', 'Epic': '#b48cff',
            'Rare': '#5cc8ff', 'Uncommon': '#3ddc97', 'Common': '#9aa9b7'
        };

        function gradientColor(value, max) {
            const ratio = Math.max(0, Math.min(1, (value || 0) / max));
            const hue = 240 - ratio * 240; // blu (basso) -> rosso (alto)
            return `hsl(${hue}, 85%, 62%)`;   // 62%: le quote basse (blu) a 48% erano 2:1 sul fondo scuro
        }
        function countryColor(code) {
            const c = code || 'ZZ';
            let hash = 0;
            for (let i = 0; i < c.length; i++) hash = c.charCodeAt(i) + ((hash << 5) - hash);
            const hue = Math.abs(hash) % 360;
            return `hsl(${hue}, 65%, 48%)`;
        }
        function rarityColor(r) {
            return RARITY_COLORS[r] || '#adb5bd';
        }

        function markerColor(mode, m) {
            switch (mode) {
                case 'alt': return gradientColor(m.alt_ft, ALT_MAX);
                case 'speed': return gradientColor(m.gs_kt, SPEED_MAX);
                case 'country': return countryColor(m.country);
                case 'rarity': return rarityColor(m.rarity);
                default: return null;
            }
        }

        // La parte della legenda sulla watchlist: prima come si leggono i simboli (solo quelli
        // che si vedono sulla cartina), poi i gruppi presenti, divisi per fascia dalla piu'
        // grave, ognuno col suo simbolo e quanti velivoli ci sono.
        const NOMI_FASCE = {5: tr('massima'), 4: tr('alta'), 3: tr('media'), 2: tr('bassa'), 1: tr('minima')};
        function simboloLegenda(colore, tipo, fascia) {
            const c = esc(colore);
            const [pieno, alone2] = FASCE[fascia] || FASCE[2];
            const ombra = alone2 ? ` style="filter:drop-shadow(0 0 ${Math.min(alone2, 3)}px ${c})"` : '';
            const forma = {
                rombo: `<path d="M12 .9 23.1 12 12 23.1.9 12Z" fill="${c}" fill-opacity="${pieno}" stroke="${c}" stroke-width="1.6"/>`,
                cerchio: `<circle cx="12" cy="12" r="10.5" fill="none" stroke="${c}" stroke-width="1.8" stroke-dasharray="3 2"/>`,
                emergenza: `<circle cx="12" cy="12" r="10.5" fill="none" stroke="#ff5b6e" stroke-width="1.6"/>`
            }[tipo];
            const sagoma = tipo === 'emergenza' ? '#ff5b6e' : '#9aa9b7';
            return `<svg class="simbolo-legenda" viewBox="0 0 24 24" width="18" height="18"${ombra}>${forma}<path d="M12 6c.5 0 .8.6.8 1.3v3.4l4.6 2.7v1.3l-4.6-1.4v2.9l1.4 1.1v1L12 17.8l-2.2.5v-1l1.4-1.1v-2.9l-4.6 1.4v-1.3l4.6-2.7V7.3c0-.7.3-1.3.8-1.3z" fill="${sagoma}"/></svg>`;
        }
        function legendaListe(visibleMarkers) {
            const viste = {};
            let emergenze = false;
            visibleMarkers.forEach(m => {
                if (isEmergencySquawk(m.squawk)) emergenze = true;
                const lista = m.interest || m.wl?.lista;
                if (!lista) return;
                const v = viste[lista] ||= {nome: m.interest ? m.lista : m.wl.nome, civ: false, mil: false, hex: new Set()};
                if (m.interest) v.civ = true; else v.mil = true;
                v.hex.add(m.hex);
            });
            const liste = Object.keys(viste).sort((a, b) => stileLista(b).fascia - stileLista(a).fascia || viste[a].nome.localeCompare(viste[b].nome));
            if (!liste.length) return '';
            const civ = liste.some(l => viste[l].civ), mil = liste.some(l => viste[l].mil);
            let html = '<h4>' + tr('Watchlist') + '</h4><div class="legenda-chiave">';
            if (civ) html += `<div>${simboloLegenda('#cdd7e0', 'rombo', 2)}<span>${tr('Rombo: volo d\'interesse, non militare, seguito per scelta')}</span></div>`;
            if (mil) html += `<div>${simboloLegenda('#cdd7e0', 'cerchio', 2)}<span>${tr('Cerchio tratteggiato: militare che è anche nella watchlist')}</span></div>`;
            html += `<div>${simboloLegenda('#ffb35c', 'rombo', 5)}<span>${tr('Colore: il gruppo. Più pieno e luminoso, più grave (fasce da 5 a 1)')}</span></div>`;
            if (emergenze) html += `<div>${simboloLegenda('#ff5b6e', 'emergenza', 1)}<span>${tr('Anello rosso e sagoma più grande: squawk di emergenza')}</span></div>`;
            html += '</div>';
            let fascia = 0;
            liste.forEach(l => {
                const st = stileLista(l), v = viste[l];
                if (st.fascia !== fascia) {
                    fascia = st.fascia;
                    html += `<div class="legenda-fascia">${tr('Fascia %s', fascia)} · ${NOMI_FASCE[fascia] || ''}</div>`;
                }
                const simboli = (v.civ ? simboloLegenda(st.colore, 'rombo', st.fascia) : '') + (v.mil ? simboloLegenda(st.colore, 'cerchio', st.fascia) : '');
                html += `<div class="legend-row legenda-gruppo"><span class="legenda-simboli">${simboli}</span><span class="legenda-nome" style="color:${esc(st.colore)}">${esc(v.nome)}</span><small title="${esc(tr('Velivoli sulla cartina'))}">${v.hex.size}</small></div>`;
            });
            return html;
        }

        function updateLegend(mode, visibleMarkers) {
            const legend = document.getElementById('mapLegend');
            const liste = legendaListe(visibleMarkers);
            if (mode === 'none') {
                legend.style.display = liste ? 'block' : 'none';
                legend.innerHTML = liste;
                return;
            }
            legend.style.display = 'block';
            if (mode === 'alt' || mode === 'speed') {
                const max = mode === 'alt' ? ALT_MAX : SPEED_MAX;
                const unit = mode === 'alt' ? 'ft' : 'kt';
                const title = mode === 'alt' ? tr('Altitudine') : tr('Velocità');
                const stops = [0, 0.25, 0.5, 0.75, 1].map(r => `hsl(${240 - r * 240}, 85%, 62%)`).join(', ');
                legend.innerHTML = `
                    <h4>${title}</h4>
                    <div class="gradient-bar" style="background: linear-gradient(to right, ${stops});"></div>
                    <div class="gradient-labels"><span>0 ${unit}</span><span>${max.toLocaleString('it-IT')}+ ${unit}</span></div>
                `;
            } else if (mode === 'rarity') {
                let html = '<h4>' + tr('Rarità') + '</h4>';
                Object.keys(RARITY_COLORS).forEach(r => {
                    html += `<div class="legend-row"><span class="legend-swatch" style="background:${RARITY_COLORS[r]};"></span>${r}</div>`;
                });
                legend.innerHTML = html;
            } else if (mode === 'country') {
                const seen = {};
                visibleMarkers.forEach(m => { seen[m.country || 'ZZ'] = esc(m.country_flag) + ' ' + esc(m.country || 'ZZ'); });
                const codes = Object.keys(seen).sort();
                let html = '<h4>' + tr('Nazionalità') + '</h4>';
                codes.forEach(code => {
                    html += `<div class="legend-row"><span class="legend-swatch" style="background:${countryColor(code)};"></span>${seen[code]}</div>`;
                });
                legend.innerHTML = html || '<h4>' + tr('Nazionalità') + '</h4><em>' + tr('Nessun contatto') + '</em>';
            }
            if (liste) legend.insertAdjacentHTML('beforeend', liste);
        }
        // ----------------------------------------------------------------

        // Mezzanotte di oggi in ora italiana, qualunque sia il fuso del browser: il
        // pulsante "Oggi" copre il giorno di calendario, come nella tabella (prima
        // erano le ultime 24 ore, quindi anche mezza giornata di ieri).
        function scartoRoma(istante) {            // ora italiana meno UTC, in ms, in quell'istante
            const p = {};
            new Intl.DateTimeFormat('en-GB', {
                timeZone: 'Europe/Rome', year: 'numeric', month: '2-digit', day: '2-digit',
                hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23'
            }).formatToParts(istante).forEach(x => { p[x.type] = +x.value; });
            return Date.UTC(p.year, p.month - 1, p.day, p.hour, p.minute, p.second) - Math.floor(istante.getTime() / 1000) * 1000;
        }
        function romeMidnight(now = new Date()) {
            const muro = new Date(now.getTime() + scartoRoma(now));
            const zero = Date.UTC(muro.getUTCFullYear(), muro.getUTCMonth(), muro.getUTCDate());
            // lo scarto di mezzanotte, non quello di adesso: nei due giorni del cambio d'ora sono diversi
            return new Date(zero - scartoRoma(new Date(zero - scartoRoma(now))));
        }
        let todayMode = false; // attivato dal pulsante "Oggi", annullato da slider/unità

        // Funzione per calcolare il timestamp di cutoff
        function getCutoff(unit, value) {
            if (todayMode) return romeMidnight();
            const now = new Date();
            switch(unit) {
                case 'hours':
                    return new Date(now.getTime() - value * 60 * 60 * 1000);
                case 'days':
                    return new Date(now.getTime() - value * 24 * 60 * 60 * 1000);
                case 'weeks':
                    return new Date(now.getTime() - value * 7 * 24 * 60 * 60 * 1000);
                case 'months':
                    return new Date(now.getFullYear(), now.getMonth() - value, now.getDate());
                default:
                    return new Date(0);
            }
        }

        // ---------------- Traccia storica on-demand ----------------
        // hex/label della traccia attualmente mostrata (null = nessuna): permette
        // a updateMarkers() di ridisegnarla con il nuovo intervallo temporale
        // invece di nasconderla ad ogni modifica dello slider/unità di tempo.
        let activeTrackHex = null;
        let activeTrackLabel = null;
        // Se valorizzato, updateMarkers() disegna solo il marker di questo hex,
        // nascondendo tutti gli altri — attivato/disattivato dal pulsante "Isola"
        // nel pannello della traccia storica.
        let isolateTrackHex = null;
        // Numero progressivo dell'ultima richiesta di traccia: trascinando lo slider
        // partono molte richieste e le risposte possono arrivare fuori ordine; solo
        // l'ultima va disegnata (prima si sommavano, con punti duplicati o di un
        // periodo diverso da quello selezionato).
        let trackRequestSeq = 0;

        // Data/ora italiana da una data UTC del database ("2026-09-18 09:44:07 UTC").
        function formatUtcIt(s) {
            const m = /^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})/.exec(s || '');
            if (!m) return s || '';
            const d = new Date(Date.UTC(+m[1], +m[2] - 1, +m[3], +m[4], +m[5], +m[6]));
            return d.toLocaleString(LOCALE, {timeZone: 'Europe/Rome'});
        }

        function updateIsolateButtonLabel() {
            const btn = document.getElementById('isolateTrackBtn');
            if (!btn) return;
            btn.textContent = isolateTrackHex ? tr('👁️ Mostra tutti') : tr('🎯 Isola');
        }

        function toggleIsolateTrack() {
            if (!activeTrackHex) return;
            isolateTrackHex = isolateTrackHex ? null : activeTrackHex;
            updateIsolateButtonLabel();
            updateMarkers();
        }

        function hideTrack() {
            trackRequestSeq++; // scarta eventuali risposte ancora in viaggio
            trackLayerGroup.clearLayers();
            document.getElementById('trackInfo').style.display = 'none';
            activeTrackHex = null;
            activeTrackLabel = null;
            isolateTrackHex = null;
            updateIsolateButtonLabel();
        }

        function showTrack(hex, label, silent) {
            if (isolateTrackHex && isolateTrackHex !== hex) {
                // Traccia diversa da quella isolata: evita di restare "bloccati"
                // sull'hex precedente, che non sarebbe più quello mostrato.
                isolateTrackHex = null;
            }
            activeTrackHex = hex;
            activeTrackLabel = label;
            updateIsolateButtonLabel();
            const unit = document.getElementById('timeUnit').value;
            const value = parseInt(document.getElementById('sliderValue').textContent, 10);
            const cutoff = getCutoff(unit, value);
            const seq = ++trackRequestSeq;

            fetch('track.php?hex=' + encodeURIComponent(hex) + '&from=' + encodeURIComponent(cutoff.toISOString()))
                .then(r => r.json())
                .then(points => {
                    if (seq !== trackRequestSeq) return; // risposta superata da una più recente
                    trackLayerGroup.clearLayers();
                    if (!Array.isArray(points) || points.length < 2) {
                        if (!silent) {
                            const wasIsolated = !!isolateTrackHex;
                            hideTrack();
                            if (wasIsolated) updateMarkers();
                            alert(tr('Traccia non disponibile per il periodo selezionato (servono almeno 2 posizioni).'));
                            return;
                        }
                        // Refresh da slider: la traccia resta "attiva" e il pannello
                        // visibile, così il pulsante "Isola / Mostra tutti" resta
                        // raggiungibile (prima il pannello spariva e, se l'isolamento
                        // era attivo, la mappa restava bloccata su un solo contatto).
                        document.getElementById('trackHexLabel').textContent = (label || hex) + ' (' + tr('nessuna posizione nel periodo') + ')';
                        document.getElementById('trackInfo').style.display = 'block';
                        return;
                    }
                    // Una linea per volo: dove fra due posizioni passano piu' di 45
                    // minuti il contatto non era in vista, e unirle con un tratto
                    // dritto disegnerebbe una rotta mai volata. Le posizioni rade
                    // (una ogni mezz'ora, prima delle tracce fitte) restano unite.
                    const tratti = [[]];
                    points.forEach((p, i) => {
                        if (i > 0 && p.t - points[i - 1].t > 2700) tratti.push([]);
                        tratti[tratti.length - 1].push([p.lat, p.lon]);
                    });
                    const line = L.polyline(tratti, {color: '#ff6600', weight: 3, opacity: 0.8});
                    trackLayerGroup.addLayer(line);
                    // Con le tracce fitte i punti sono migliaia: un puntino ogni tanto
                    const passo = Math.max(1, Math.ceil(points.length / 400));
                    points.forEach((p, i) => {
                        if (i % passo !== 0 && i !== points.length - 1) return;
                        const dot = L.circleMarker([p.lat, p.lon], {
                            radius: p.fitta ? 2 : 3, color: '#ff6600', fillColor: '#ff6600', fillOpacity: 0.9, weight: 1
                        }).bindPopup(`${tr('Alt:')} ${p.alt_ft ?? '?'} ft, ${tr('Vel:')} ${p.gs_kt ?? '?'} kt${p.track == null ? '' : `, ${tr('Prua:')} ${String(Math.round(p.track)).padStart(3, '0')}°`}<br><small>${formatUtcIt(p.first_seen_utc)}</small>`);
                        trackLayerGroup.addLayer(dot);
                    });
                    // Al primo caricamento (click manuale) centra la mappa sulla traccia;
                    // sui refresh automatici (slider) lascia la vista dove si trova, per
                    // non "strappare" la mappa da sotto il mouse dell'utente mentre trascina.
                    if (!silent) {
                        map.fitBounds(line.getBounds(), {padding: [30, 30]});
                    }

                    document.getElementById('trackHexLabel').textContent = (label || hex) + ' (' + points.length + ' ' + tr('punti') + ')';
                    document.getElementById('trackInfo').style.display = 'block';
                })
                .catch(() => { if (seq === trackRequestSeq && !silent) alert(tr('Errore nel caricamento della traccia.')); });
        }
        // -------------------------------------------------------------

        const EMERGENCY_SQUAWKS = ['7500', '7600', '7700'];
        const EMERGENCY_SQUAWK_LABELS = {
            '7500': tr('Interferenza illecita (dirottamento)'),
            '7600': tr('Guasto radio / perdita comunicazioni'),
            '7700': tr('Emergenza generale')
        };
        function isEmergencySquawk(squawk) {
            return EMERGENCY_SQUAWKS.includes(String(squawk || '').trim());
        }

        // Il logger scrive True/False (o vuoto se ignoto): prima un valore assente
        // era mostrato come "No", cioè "in volo", senza saperlo davvero.
        function groundLabel(g) {
            const v = String(g ?? '').trim().toLowerCase();
            if (v === '') return '?';
            return ['true', '1', 'yes'].includes(v) ? tr('Sì') : tr('No');
        }

        function updateMarkers() {
            const unit = document.getElementById('timeUnit').value;
            const value = parseInt(document.getElementById('sliderValue').textContent, 10);
            const cutoff = getCutoff(unit, value);
            const colorMode = document.getElementById('colorMode').value;
            const emergencyOnly = document.getElementById('emergencyOnly').checked;
            const tipo = document.getElementById('tipoContatti').value;

            // Filtra marker in base a last_seen_utc (ed eventualmente solo squawk di emergenza)
            const filtered = allMarkers.filter(m => {
                if (isolateTrackHex) return m.hex === isolateTrackHex;
                if (m.last_seen_ms < cutoff.getTime()) return false;
                if (emergencyOnly && !isEmergencySquawk(m.squawk)) return false;
                if (tipo === 'mil' && m.interest) return false;
                if (tipo === 'int' && !m.interest) return false;
                if (tipo === 'wl' && !m.interest && !m.wl) return false;
                if (tipo.startsWith('lista:') && m.interest !== tipo.slice(6) && !(m.wl && m.wl.lista === tipo.slice(6))) return false;
                return true;
            });

            layerGroup.clearLayers();
            if (activeTrackHex) {
                showTrack(activeTrackHex, activeTrackLabel, true);
            } else {
                hideTrack();
            }

            filtered.forEach(m => {
                const popupContent = `
                    <b>${esc(m.callsign || tr('N/D'))}</b>${m.callsign && +m.cs_vecchio ? ` <small title="${esc(tr('Ultimo nominativo noto: in questo contatto non lo trasmette'))}">≈</small>` : ''}${m.interest ? badgeLista(m.interest, m.lista, false, tr("Volo d'interesse, non militare per adsb.fi")) : ''}${m.wl ? badgeLista(m.wl.lista, m.wl.nome, true) + `<br><small>${esc(m.wl.perche)}</small>` : ''}<br>
                    ${m.silhouette ? `<img src="${esc(m.silhouette)}" style="height:20px;vertical-align:middle;"><br>` : ''}
                    HEX: <a href="${esc(m.hex_url)}" target="_blank" rel="noopener">${esc(m.hex)}</a><br>
                    ${tr('Naz:')} ${esc(m.country_flag)} ${esc(m.country || '-')}<br>
                    ${tr('Reg:')} ${m.reg_url ? `<a href="${esc(m.reg_url)}" target="_blank" rel="noopener">${esc(m.reg)}</a>` : esc(m.reg || '-')}<br>
                    ${tr('Modello:')} ${m.model_url ? `<a href="${esc(m.model_url)}" target="_blank" rel="noopener">${esc(m.model_t)}</a>` : esc(m.model_t || '-')}<br>
                    ${tr('Alt:')} ${esc(m.alt_ft ?? '?')} ft, ${tr('Vel:')} ${esc(m.gs_kt ?? '?')} kt${m.track == null ? '' : `, ${tr('Prua:')} ${String(Math.round(m.track)).padStart(3, '0')}°`}<br>
                    Squawk: ${isEmergencySquawk(m.squawk) ? `<strong style="color:#dc3545;">⚠️ ${esc(m.squawk)} — ${EMERGENCY_SQUAWK_LABELS[String(m.squawk).trim()]}</strong>` : esc(m.squawk || '-')} | ${tr('Rarità')}: ${esc(m.rarity || '-')} | ${tr('A terra:')} ${groundLabel(m.ground)}<br>
                    <small>${m.live ? '<span style="color:#3ddc97">● ' + tr('in volo ora') + '</span> · ' : ''}${esc(m.last_seen_it)}</small><br>
                    <a href="#" onclick="showTrack(${esc(JSON.stringify(String(m.hex)))}); return false;">${tr('🛰️ Mostra traccia storica')}</a><br>
                    <a href="heatmap.php?hex=${encodeURIComponent(m.hex)}" target="_blank">${tr('🔥 Heatmap di questo contatto')}</a><br>
                    <a href="scheda.php?hex=${encodeURIComponent(m.hex)}" target="_blank">${tr('🪪 Scheda del contatto')}</a>
                `;

                const emergency = isEmergencySquawk(m.squawk);
                const color = markerColor(colorMode, m);
                let marker;
                // Uno squawk di emergenza ha sempre priorità visiva, indipendentemente dalla colorazione attiva
                marker = L.marker([m.lat, m.lon], {
                    icon: iconaContatto(emergency ? '#ff5b6e' : (color || '#cdd7e0'), emergency, m.interest, m.track, m.wl),
                    zIndexOffset: emergency ? 1000 : 0
                }).bindPopup(popupContent);
                layerGroup.addLayer(marker);

                if (focusHex && !focusAperto && m.hex.toUpperCase() === focusHex.toUpperCase()) {
                    focusAperto = true;      // una volta sola: si riapriva a ogni cambio di periodo o colore
                    marker.openPopup();
                }
            });

            updateLegend(colorMode, filtered);

            // Messaggio nel pannello invece di alert(): trascinando lo slider su un
            // periodo vuoto l'alert si ripresentava a ogni passo.
            document.getElementById('periodStatus').textContent = filtered.length === 0
                ? tr('Nessun contatto nel periodo selezionato')
                : filtered.length.toLocaleString(LOCALE) + ' ' + (filtered.length === 1 ? tr('contatto') : tr('contatti'));
        }

        // Aggiorna slider in base ai pulsanti rapidi
        document.querySelectorAll('.quick-buttons a').forEach(btn => {
            btn.addEventListener('click', (e) => {
                e.preventDefault();
                const period = btn.dataset.period;
                const unitSelect = document.getElementById('timeUnit');
                const slider = document.getElementById('timeSlider');
                const sliderVal = document.getElementById('sliderValue');
                switch(period) {
                    case 'today':
                        unitSelect.value = 'days';
                        slider.value = 1;
                        break;
                    case 'week':
                        unitSelect.value = 'days';
                        slider.value = 7;
                        break;
                    case 'month':
                        unitSelect.value = 'months';
                        slider.value = 1;
                        break;
                    case 'year':
                        unitSelect.value = 'months';
                        slider.value = 12;
                        break;
                    case 'all':
                        unitSelect.value = 'days';
                        slider.value = 3650;
                        break;
                }
                sliderVal.textContent = slider.value;
                todayMode = (period === 'today');
                updateMarkers();
            });
        });

        // Slider e unità
        document.getElementById('timeSlider').addEventListener('input', function() {
            document.getElementById('sliderValue').textContent = this.value;
            todayMode = false;
            updateMarkers();
        });
        document.getElementById('timeUnit').addEventListener('change', () => { todayMode = false; updateMarkers(); });
        document.getElementById('colorMode').addEventListener('change', updateMarkers);
        document.getElementById('emergencyOnly').addEventListener('change', updateMarkers);
        document.getElementById('tipoContatti').addEventListener('change', updateMarkers);

        // Link "vedi sulla mappa" (map.php?focus=hex): se l'ultimo avvistamento è più
        // vecchio del periodo predefinito (7 giorni) si allarga il periodo quanto
        // basta, altrimenti il marker restava nascosto e il popup non si apriva.
        if (focusHex) {
            const fm = allMarkers.find(m => m.hex.toUpperCase() === focusHex.toUpperCase());
            if (fm && fm.last_seen_ms < getCutoff('days', 7).getTime()) {
                const days = Math.min(3650, Math.ceil((Date.now() - fm.last_seen_ms) / 86400000) + 1);
                document.getElementById('timeUnit').value = 'days';
                document.getElementById('timeSlider').value = days;
                document.getElementById('sliderValue').textContent = days;
            }
        }

        // Inizializza
        updateMarkers();
    </script>
    <script src="mappa_ui.js?v=<?= @filemtime(__DIR__ . '/mappa_ui.js') ?: 1 ?>"></script>
</body>
</html>
