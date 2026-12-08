<?php
require_once __DIR__ . '/percorsi.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/table_lib.php'; // geojson_polygons(): stessa lettura del filtro in tabella
auth_bootstrap();
require_role('collaboratore');

$dbPath = EVENTS_DB_PATH;
$db = new SQLite3($dbPath);
$db->enableExceptions(true);
$db->busyTimeout(5000);

// Crea tabella
$db->exec("CREATE TABLE IF NOT EXISTS geo_profiles (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    note TEXT,
    geojson TEXT NOT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
)");

// «Avvisa»: il profilo diventa un'area sorvegliata, e il logger segnala ogni
// volo seguito che ci entra (la colonna la aggiunge anche il logger all'avvio).
$haAvvisa = false;
$cols = $db->query("PRAGMA table_info(geo_profiles)");
while ($c = $cols->fetchArray(SQLITE3_ASSOC)) { if ($c['name'] === 'alert') $haAvvisa = true; }
if (!$haAvvisa) {
    $db->exec("ALTER TABLE geo_profiles ADD COLUMN alert INTEGER NOT NULL DEFAULT 0");
}

// Gestione azioni POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    if (isset($_POST['save_profile'])) {
        $name = trim($_POST['name'] ?? '');
        $note = trim($_POST['note'] ?? '');
        $geojson = $_POST['geojson'] ?? '';
        // Un GeoJSON senza poligoni utilizzabili veniva salvato lo stesso e, applicato
        // alla tabella, la svuotava senza spiegazioni.
        if ($name !== '' && !geojson_polygons($geojson)) {
            header('Location: geofilter.php?error=geojson');
            exit;
        }
        if ($name !== '' && $geojson !== '') {
            $stmt = $db->prepare("INSERT INTO geo_profiles (name, note, geojson, alert) VALUES (?, ?, ?, ?)");
            $stmt->bindValue(1, $name);
            $stmt->bindValue(2, $note);
            $stmt->bindValue(3, $geojson);
            $stmt->bindValue(4, empty($_POST['alert']) ? 0 : 1, SQLITE3_INTEGER);
            $stmt->execute();
        }
        header('Location: geofilter.php');
        exit;
    } elseif (isset($_POST['toggle_alert'])) {
        $db->exec("UPDATE geo_profiles SET alert = 1 - alert WHERE id = " . (int)($_POST['id'] ?? 0));
        header('Location: geofilter.php');
        exit;
    } elseif (isset($_POST['delete_profile'])) {
        $id = (int)($_POST['id'] ?? 0);
        $db->exec("DELETE FROM geo_profiles WHERE id = " . $id);
        header('Location: geofilter.php');
        exit;
    } elseif (isset($_POST['import_geojson'])) {
        $name = trim($_POST['import_name'] ?? '');
        $geojson = trim($_POST['import_geojson'] ?? '');
        if ($name !== '' && !geojson_polygons($geojson)) {
            header('Location: geofilter.php?error=geojson');
            exit;
        }
        if ($name !== '' && $geojson !== '') {
            $stmt = $db->prepare("INSERT INTO geo_profiles (name, note, geojson) VALUES (?, 'Importato', ?)");
            $stmt->bindValue(1, $name);
            $stmt->bindValue(2, $geojson);
            $stmt->execute();
        }
        header('Location: geofilter.php');
        exit;
    }
}

// Esporta un profilo come file .geojson (il link "Esporta" puntava a un
// export_geojson.php mai esistito: 404).
if (isset($_GET['export'])) {
    $stmt = $db->prepare("SELECT name, geojson FROM geo_profiles WHERE id = ?");
    $stmt->bindValue(1, (int)$_GET['export'], SQLITE3_INTEGER);
    $prof = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
    if (!$prof) {
        http_response_code(404);
        echo 'Profilo non trovato.';
        exit;
    }
    $fname = preg_replace('/[^A-Za-z0-9_-]+/', '_', $prof['name']) ?: 'profilo';
    header('Content-Type: application/geo+json; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $fname . '.geojson"');
    echo $prof['geojson'];
    exit;
}

// Carica profili
$profiles = $db->query("SELECT * FROM geo_profiles ORDER BY created_at DESC");
?>
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Filtro Geografico – MILAIR ITA</title>
    <link rel="stylesheet" href="leaflet/leaflet.css" />
    <!-- Leaflet.draw da CDN per risolvere problema icone -->
    <link rel="stylesheet" href="leaflet/leaflet.draw.css" />
    <link rel="stylesheet" href="style.css">
    <script src="leaflet/leaflet.js"></script>
    <script src="leaflet/leaflet.draw.js"></script>
    <style>
        #map { height: 500px; width: 100%; margin-bottom: 20px; }
        .geo-form { background: #f8f9fa; padding: 15px; border-radius: 8px; margin-bottom: 20px; }
        .geo-form textarea { width: 100%; height: 80px; }
        .profile-list { display: flex; flex-wrap: wrap; gap: 15px; }
        .profile-card {
            background: white;
            border: 1px solid #dee2e6;
            border-radius: 8px;
            padding: 10px;
            width: 250px;
            box-shadow: 0 2px 5px rgba(0,0,0,0.05);
        }
        .profile-card h4 { margin: 0 0 5px; }
        .profile-card .actions { margin-top: 5px; }
        .profile-card .actions a, .profile-card .actions button {
            font-size: 0.9em;
            margin-right: 5px;
        }
        @media (max-width: 768px) {
            .profile-card { width: 100%; }
        }
    </style>
</head>
<body>
    <?php render_nav('geofilter.php'); ?>
    <?php if (($_GET['error'] ?? '') === 'geojson'): ?>
        <p style="background:#f8d7da;color:#721c24;padding:10px 15px;border-radius:6px;">GeoJSON non valido o senza poligoni: profilo non salvato.</p>
    <?php endif; ?>

    <h2>🌍 Filtro Geografico</h2>
    <p>Disegna uno o più poligoni sulla mappa, poi salvali come profilo. Potrai applicare il filtro dalla tabella.
       Con <strong>🔔 Avvisa</strong> il profilo diventa anche un'<strong>area sorvegliata</strong>: ogni volo seguito che ci entra
       genera un alert (uno per volo), e l'ingresso resta nella scheda del contatto e sulla mappa.</p>

    <!-- Mappa per disegno -->
    <div id="map"></div>

    <!-- Form salvataggio profilo corrente -->
    <div class="geo-form">
        <form method="post" id="saveForm">
            <?= csrf_field() ?>
            <input type="hidden" name="save_profile" value="1">
            <label>Nome profilo: <input type="text" name="name" required></label>
            <label>Nota: <input type="text" name="note"></label>
            <input type="hidden" name="geojson" id="geojsonInput">
            <label><input type="checkbox" name="alert" value="1"> 🔔 Avvisa quando un volo entra</label>
            <button type="submit">Salva profilo</button>
        </form>
        <small>Disegna un poligono con il pulsante a sinistra in alto sulla mappa.</small>
    </div>

    <!-- Import GeoJSON -->
    <div class="geo-form">
        <h3>Importa GeoJSON</h3>
        <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="import_geojson" value="1">
            <label>Nome: <input type="text" name="import_name" required></label><br>
            <label>Incolla GeoJSON:<br><textarea name="import_geojson" required></textarea></label><br>
            <button type="submit">Importa</button>
        </form>
    </div>

    <!-- Elenco profili salvati -->
    <h3>Profili salvati</h3>
    <div class="profile-list">
        <?php while ($p = $profiles->fetchArray(SQLITE3_ASSOC)): ?>
            <div class="profile-card">
                <h4><?= htmlspecialchars($p['name']) ?><?= !empty($p['alert']) ? ' <span title="Area sorvegliata: avvisa a ogni ingresso">🔔</span>' : '' ?></h4>
                <small><?= htmlspecialchars($p['note'] ?? '') ?></small>
                <div class="actions">
                    <a href="index.php?geofilter=<?= $p['id'] ?>" target="_blank">Applica</a>
                    <a href="geofilter.php?export=<?= (int)$p['id'] ?>">Esporta</a>
                    <form method="post" style="display:inline;">
                        <?= csrf_field() ?>
                        <input type="hidden" name="toggle_alert" value="1">
                        <input type="hidden" name="id" value="<?= $p['id'] ?>">
                        <button type="submit" style="border:none;background:none;color:var(--ciano, #007bff);cursor:pointer;" title="<?= !empty($p['alert']) ? 'Smetti di avvisare agli ingressi' : 'Avvisa quando un volo seguito entra in quest\'area' ?>"><?= !empty($p['alert']) ? '🔕 Non avvisare' : '🔔 Avvisa' ?></button>
                    </form>
                    <form method="post" style="display:inline;" onsubmit="return confirm('Eliminare profilo?');">
                        <?= csrf_field() ?>
                        <input type="hidden" name="delete_profile" value="1">
                        <input type="hidden" name="id" value="<?= $p['id'] ?>">
                        <button type="submit" style="border:none;background:none;color:#dc3545;cursor:pointer;">Elimina</button>
                    </form>
                </div>
            </div>
        <?php endwhile; ?>
    </div>

    <script>
        // Inizializza mappa
        const map = L.map('map').setView([42.5, 12.5], 6);
        // Tile: tile.openstreetmap.org blocca ormai questo traffico (403 policy
        // anti-abuso) e i tile CARTO anonimi richiedono adesso una API key.
        // Esri World Street Map non richiede chiave per uso leggero come questo.
        // Nota: l'URL Esri usa l'ordine {z}/{y}/{x} (non {z}/{x}/{y}).
        // Base notturna, come le altre mappe del portale
        L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/Canvas/World_Dark_Gray_Base/MapServer/tile/{z}/{y}/{x}', {
            attribution: 'Tiles &copy; Esri &mdash; Esri, HERE, Garmin, OpenStreetMap',
            maxZoom: 16
        }).addTo(map);
        L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/Canvas/World_Dark_Gray_Reference/MapServer/tile/{z}/{y}/{x}', {
            maxZoom: 16, pane: 'shadowPane'
        }).addTo(map);

        // FeatureGroup per i layer disegnati
        const drawnItems = new L.FeatureGroup();
        map.addLayer(drawnItems);

        // Controllo disegno (Leaflet.draw)
        const drawControl = new L.Control.Draw({
            edit: { featureGroup: drawnItems },
            draw: {
                polygon: { allowIntersection: false, showArea: true },
                rectangle: {},
                polyline: false,
                circle: false,
                marker: false,
                circlemarker: false
            }
        });
        map.addControl(drawControl);

        // Evento layer aggiunto
        map.on('draw:created', function (e) {
            const layer = e.layer;
            drawnItems.addLayer(layer);
            updateGeojson();
        });

        // Evento modifica/elimina layer
        map.on('draw:edited', function () { updateGeojson(); });
        map.on('draw:deleted', function () { updateGeojson(); });

        function updateGeojson() {
            const geojson = drawnItems.toGeoJSON();
            document.getElementById('geojsonInput').value = JSON.stringify(geojson);
        }
    </script>
</body>
</html>
