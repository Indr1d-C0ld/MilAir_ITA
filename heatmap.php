<?php
require_once __DIR__ . '/percorsi.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/geo_lib.php';
auth_bootstrap();

$dbPath = EVENTS_DB_PATH;
$db = new SQLite3($dbPath, SQLITE3_OPEN_READONLY);
$db->busyTimeout(5000);

// Heatmap opzionalmente filtrata su un singolo contatto (hex)
$hexFilter = strtolower(trim(get_testo('hex')));
if (!preg_match('/^[0-9a-f]{6}$/', $hexFilter)) {
    $hexFilter = '';
}

if ($hexFilter !== '') {
    $stmt = $db->prepare("SELECT lat, lon, first_seen_utc FROM events WHERE lat IS NOT NULL AND lon IS NOT NULL AND hex = :hex ORDER BY first_seen_utc DESC LIMIT 200000");
    $stmt->bindValue(':hex', $hexFilter);
    $res = $stmt->execute();
} else {
    // Oltre il limite si tengono le posizioni più recenti: senza ORDER BY SQLite
    // restituiva le prime in ordine di chiave, cioè le più vecchie, e i filtri
    // "Oggi/Settimana" della heatmap sarebbero rimasti vuoti.
    // `i` = posizione di un volo d'interesse (non militare): il filtro «Contatti» le separa
    $colI = interesse_disponibile($db) ? '(interest IS NOT NULL)' : '0';
    $res = $db->query("SELECT lat, lon, first_seen_utc, $colI AS i FROM events WHERE lat IS NOT NULL AND lon IS NOT NULL ORDER BY first_seen_utc DESC LIMIT 200000");
}

$points = [];
while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
    // [lat, lon, secondi, d'interesse]: array compatti, un terzo del peso di prima
    $points[] = [round((float)$row['lat'], 4), round((float)$row['lon'], 4), strtotime($row['first_seen_utc']) ?: 0, (int)($row['i'] ?? 0)];
}
$pointsJson = json_script($points);

$pageTitle = $hexFilter !== '' ? 'Heatmap — HEX ' . strtoupper($hexFilter) : t('Heatmap Voli Militari');
?>
<!DOCTYPE html>
<html lang="<?= milair_lingua() ?>">
<head>
    <meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= htmlspecialchars($pageTitle) ?></title>
    <link rel="stylesheet" href="leaflet/leaflet.css" />
    <link rel="stylesheet" href="style.css">
    <script src="leaflet/leaflet.js"></script>
    <script src="leaflet/leaflet-heat.js"></script>
    <style>
        body { margin: 0; padding: 0; }
        #map { height: calc(100vh - 60px); width: 100%; }
        /* Navbar centrata in alto, larghezza limitata per non invadere l'angolo
           dove Leaflet mette il controllo zoom (in alto a sinistra). */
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
        .quick-buttons a {
            padding: 4px 8px;
            background: #007bff;
            color: white;
            border-radius: 4px;
            text-decoration: none;
            font-size: 0.9em;
        }
        .quick-buttons a:hover { background: #0056b3; }
        .hex-filter-banner {
            position: absolute;
            top: 10px;
            right: 10px;
            z-index: 1000;
            background: rgba(255,255,255,0.95);
            padding: 8px 12px;
            border-radius: 5px;
            box-shadow: 0 2px 6px rgba(0,0,0,0.3);
            font-family: 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif;
            font-size: 0.9em;
        }
        .hex-filter-banner a { color: #007bff; text-decoration: none; margin-left: 8px; }
        .hex-filter-banner a:hover { text-decoration: underline; }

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
    <?php render_nav('heatmap.php'); ?>
    <div id="map"></div>

    <?php if ($hexFilter !== ''): ?>
    <div class="hex-filter-banner">
        <?= t('🎯 Heatmap singolo contatto:') ?> <strong><?= htmlspecialchars(strtoupper($hexFilter)) ?></strong>
        <a href="heatmap.php"><?= t('✖ Vedi heatmap globale') ?></a>
    </div>
    <?php endif; ?>

    <!-- Stessa barra della mappa dei contatti (vedi map.php e mappa_ui.js) -->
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
            <?php if ($hexFilter === ''): ?>
            <label><?= t('Contatti:') ?>
                <select id="tipoContatti">
                    <option value="mil" selected><?= t('Solo militari') ?></option>
                    <option value="int"><?= t('Solo d\'interesse') ?></option>
                    <option value=""><?= t('Tutti') ?></option>
                </select>
            </label>
            <?php endif; ?>
        </div>
    </div>

    <?= lingua_script(['Nessun punto nel periodo selezionato', 'posizione', 'posizioni']) ?>
    <script>
        const map = L.map('map').setView([42.5, 12.5], 6);
        // Tile: tile.openstreetmap.org blocca ormai questo traffico (403 policy
        // anti-abuso) e i tile CARTO anonimi richiedono adesso una API key.
        // Esri World Street Map non richiede chiave per uso leggero come questo.
        // Nota: l'URL Esri usa l'ordine {z}/{y}/{x} (non {z}/{x}/{y}).
        // Base notturna, come la mappa dei contatti: il calore risalta sul grigio scuro
        L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/Canvas/World_Dark_Gray_Base/MapServer/tile/{z}/{y}/{x}', {
            attribution: 'Tiles &copy; Esri &mdash; Esri, HERE, Garmin, OpenStreetMap',
            maxZoom: 16
        }).addTo(map);
        L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/Canvas/World_Dark_Gray_Reference/MapServer/tile/{z}/{y}/{x}', {
            maxZoom: 16, pane: 'shadowPane'
        }).addTo(map);
        window.addEventListener('load', () => map.invalidateSize());

        const allPoints = <?= $pointsJson ?>.map(p => ({lat: p[0], lon: p[1], ms: p[2] * 1000, i: p[3]}));
        const isHexFiltered = <?= json_script($hexFilter !== '') ?>;
        let heatLayer = null;
        let hasFitBounds = false;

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

        function getCutoff(unit, value) {
            if (todayMode) return romeMidnight();
            const now = new Date();
            switch(unit) {
                case 'hours': return new Date(now.getTime() - value * 60 * 60 * 1000);
                case 'days': return new Date(now.getTime() - value * 24 * 60 * 60 * 1000);
                case 'weeks': return new Date(now.getTime() - value * 7 * 24 * 60 * 60 * 1000);
                case 'months': return new Date(now.getFullYear(), now.getMonth() - value, now.getDate());
                default: return new Date(0);
            }
        }

        function updateHeatmap() {
            const unit = document.getElementById('timeUnit').value;
            const value = parseInt(document.getElementById('sliderValue').textContent, 10);
            const cutoff = getCutoff(unit, value);

            const selTipo = document.getElementById('tipoContatti');
            const tipo = selTipo ? selTipo.value : '';
            const filtered = allPoints.filter(p => p.ms >= cutoff.getTime()
                && !(tipo === 'mil' && p.i) && !(tipo === 'int' && !p.i));

            if (heatLayer) {
                map.removeLayer(heatLayer);
            }

            if (filtered.length > 0) {
                const points = filtered.map(p => [p.lat, p.lon]);
                heatLayer = L.heatLayer(points, {
                    radius: isHexFiltered ? 25 : 18,
                    blur: isHexFiltered ? 15 : 12,
                    maxZoom: 10,
                    max: isHexFiltered ? 0.5 : 0.08
                }).addTo(map);

                // Per un singolo contatto centra automaticamente sulla sua area di attività
                if (isHexFiltered && !hasFitBounds) {
                    map.fitBounds(points, { padding: [40, 40], maxZoom: 11 });
                    hasFitBounds = true;
                }
            }
            // Messaggio nel pannello invece di alert(), che trascinando lo slider su
            // un periodo vuoto si ripresentava a ogni passo.
            document.getElementById('periodStatus').textContent = filtered.length === 0
                ? tr('Nessun punto nel periodo selezionato')
                : filtered.length.toLocaleString(LOCALE) + ' ' + (filtered.length === 1 ? tr('posizione') : tr('posizioni'));
        }

        document.querySelectorAll('.quick-buttons a').forEach(btn => {
            btn.addEventListener('click', (e) => {
                e.preventDefault();
                const period = btn.dataset.period;
                const unitSelect = document.getElementById('timeUnit');
                const slider = document.getElementById('timeSlider');
                const sliderVal = document.getElementById('sliderValue');
                switch(period) {
                    case 'today': unitSelect.value = 'days'; slider.value = 1; break;
                    case 'week': unitSelect.value = 'days'; slider.value = 7; break;
                    case 'month': unitSelect.value = 'months'; slider.value = 1; break;
                    case 'year': unitSelect.value = 'months'; slider.value = 12; break;
                    case 'all': unitSelect.value = 'days'; slider.value = 3650; break;
                }
                sliderVal.textContent = slider.value;
                todayMode = (period === 'today');
                updateHeatmap();
            });
        });

        document.getElementById('timeSlider').addEventListener('input', function() {
            document.getElementById('sliderValue').textContent = this.value;
            todayMode = false;
            updateHeatmap();
        });
        document.getElementById('timeUnit').addEventListener('change', () => { todayMode = false; updateHeatmap(); });

        const selTipo = document.getElementById('tipoContatti');
        if (selTipo) {
            // Senza posizioni d'interesse in archivio il filtro non serve
            if (!allPoints.some(p => p.i)) selTipo.closest('label').style.display = 'none';
            selTipo.addEventListener('change', updateHeatmap);
        }

        updateHeatmap();
    </script>
    <script src="mappa_ui.js?v=<?= @filemtime(__DIR__ . '/mappa_ui.js') ?: 1 ?>"></script>
</body>
</html>
