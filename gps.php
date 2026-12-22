<?php
// gps.php - Dove e quando gli aerei perdono precisione GPS (tabella `gps` in tracce.db,
// riempita dal logger: conteggi per ora e per cella di un grado). Sola lettura e pubblica.
require_once __DIR__ . '/percorsi.php';
require_once __DIR__ . '/auth.php';
auth_bootstrap();

const GPS_PERIODI = [1, 7, 30, 90];      // giorni
const GPS_MIN = 2;                       // aerei degradati nella stessa cella e ora, almeno
const GPS_QUOTA = 0.1;                   // ... e quota sugli aerei visti
const GPS_RIGHE = 100;

$giorni = in_array((int)get_testo('giorni', '7'), GPS_PERIODI, true) ? (int)get_testo('giorni', '7') : 7;
$tot = ['ore' => 0, 'passaggi' => 0, 'scarsi' => 0, 'dal' => null];
$celle = $episodi = [];
if (is_file(TRACKS_DB_PATH)) {
    $db = new SQLite3(TRACKS_DB_PATH, SQLITE3_OPEN_READONLY);
    $db->busyTimeout(5000);
    if ($db->querySingle("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'gps'")) {
        $da = intdiv(time(), 3600) - $giorni * 24;
        // probabile: almeno due l'hanno persa li'; da valutare: degradati, ma arrivati cosi' da altrove
        $forte = 'scarsi >= ' . GPS_MIN . ' AND scarsi >= ' . GPS_QUOTA . ' * aerei';
        $livello = "CASE WHEN $forte AND persi >= " . GPS_MIN . " THEN 2 WHEN $forte THEN 1 ELSE 0 END";
        $tot = $db->querySingle("SELECT COUNT(DISTINCT ora) AS ore, COALESCE(SUM(aerei), 0) AS passaggi, COALESCE(SUM(scarsi), 0) AS scarsi,
                                        (SELECT MIN(ora) FROM gps) AS dal FROM gps WHERE ora >= $da", true) ?: $tot;
        $r = $db->query("SELECT lat, lon, SUM(aerei) AS aerei, SUM(scarsi) AS scarsi, SUM(persi) AS persi, MAX($livello) AS livello FROM gps WHERE ora >= $da GROUP BY lat, lon");
        while ($x = $r->fetchArray(SQLITE3_NUM)) $celle[] = $x;
        $r = $db->query("SELECT *, $livello AS livello FROM gps WHERE ora >= $da AND $forte ORDER BY ora DESC, persi DESC, scarsi DESC LIMIT " . (GPS_RIGHE + 1));
        while ($x = $r->fetchArray(SQLITE3_ASSOC)) $episodi[] = $x;
    }
}
$troppi = count($episodi) > GPS_RIGHE;
if ($troppi) array_pop($episodi);
$e = fn($s) => htmlspecialchars((string)$s);
$ora = fn(int $o, string $f = 'd/m/Y H:i') => (new DateTime('@' . $o * 3600))->setTimezone(new DateTimeZone('Europe/Rome'))->format($f);
$dove = fn(int $la, int $lo) => abs($la) . '–' . abs($la + 1) . '° ' . ($la >= 0 ? 'N' : 'S') . ', ' . min(abs($lo), abs($lo + 1)) . '–' . max(abs($lo), abs($lo + 1)) . '° ' . ($lo >= 0 ? 'E' : t('O'));
$livelli = [2 => t('Probabile disturbo'), 1 => t('Da valutare')];
?>
<!DOCTYPE html>
<html lang="<?= milair_lingua() ?>">
<head>
    <meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= t('Interferenze GPS') ?> – MILAIR ITA</title>
    <link rel="stylesheet" href="leaflet/leaflet.css" />
    <link rel="stylesheet" href="style.css">
    <script src="leaflet/leaflet.js"></script>
    <style>
        .gps-filtri { display: flex; flex-wrap: wrap; gap: 6px; margin: 14px 0; }
        .gps-filtri .btn.attivo { border-color: var(--ambra) !important; color: var(--ambra) !important; }
        .gps-numeri { display: flex; flex-wrap: wrap; gap: 12px; margin: 0 0 16px; }
        .gps-numeri div { border: 1px solid var(--bordo); border-radius: 6px; padding: 9px 14px; min-width: 110px; background: var(--pannello); }
        .gps-numeri b { display: block; font: 700 20px/1.2 var(--mono); }
        .gps-numeri span, .vuoto-msg, .gps-nota { color: var(--tenue); font-size: 13px; }
        .gps-nota { max-width: 900px; }
        #mappaGps { height: 460px; border-radius: 6px; }
        .riquadro { background: var(--pannello); border: 1px solid var(--bordo); border-radius: 6px; padding: 14px 16px; min-width: 0; margin-bottom: 18px; }
        .riquadro h3 { margin: 0 0 10px; font: 600 11.5px/1 var(--sans); letter-spacing: .1em; text-transform: uppercase; color: var(--tenue); }
        .gps-legenda { display: flex; flex-wrap: wrap; gap: 6px 18px; margin: 10px 0 0; color: var(--tenue); font-size: 13px; }
        .gps-legenda i { display: inline-block; width: 12px; height: 12px; border-radius: 2px; margin-right: 6px; vertical-align: -1px; }
        .scorri { overflow-x: auto; }
        @media (max-width: 900px) { #mappaGps { height: 340px; } }
    </style>
</head>
<body>
    <?php render_nav('gps.php'); ?>
    <h2>📡 <?= t('Interferenze GPS') ?></h2>
    <p class="gps-nota"><?= t('Ogni aereo dichiara quanto è precisa la propria posizione. Se più aerei nella stessa zona e nella stessa ora scendono sotto il minimo richiesto, il segnale satellitare è probabilmente disturbato. Si contano solo gli aerei di linea e simili in volo, mai quali sono; chi arriva già degradato può aver incontrato il disturbo molto lontano da qui.') ?></p>
    <p class="gps-nota"><?= t('Soglie provvisorie: almeno %d aerei e il %d%% di quelli visti nella cella. Sono indizi, non la prova di un disturbo voluto.', GPS_MIN, (int)(GPS_QUOTA * 100)) ?></p>

    <div class="gps-filtri">
        <?php foreach (GPS_PERIODI as $g): ?><a class="btn<?= $giorni === $g ? ' attivo' : '' ?>" href="gps.php?giorni=<?= $g ?>"><?= $g === 1 ? t('24 ore') : t('%d giorni', $g) ?></a><?php endforeach; ?>
    </div>

<?php if (!$celle): ?>
    <p class="vuoto-msg"><?= t('Ancora nessun dato: i conteggi si scrivono una volta l\'ora.') ?></p>
<?php else: ?>
    <div class="gps-numeri">
        <div><b><?= milair_nf((int)$tot['ore']) ?></b><span><?= t('ore osservate') ?></span></div>
        <div><b><?= milair_nf((int)$tot['passaggi']) ?></b><span><?= t('passaggi contati') ?></span></div>
        <div><b><?= milair_nf(100 * $tot['scarsi'] / max(1, $tot['passaggi']), 2) ?>%</b><span><?= t('con posizione degradata') ?></span></div>
        <div><b><?= count($episodi) . ($troppi ? '+' : '') ?></b><span><?= t('segnalazioni') ?></span></div>
        <div><b><?= $e($ora((int)$tot['dal'], 'd/m/Y')) ?></b><span><?= t('inizio della raccolta') ?></span></div>
    </div>
    <div class="riquadro">
        <h3><?= t('Dove') ?></h3><div id="mappaGps"></div>
        <p class="gps-legenda"><span><i style="background:#ff5a4f"></i><?= $livelli[2] ?></span><span><i style="background:#f2a33a"></i><?= $livelli[1] ?></span><span><i style="background:#3f8f6b"></i><?= t('Normale') ?></span></p>
    </div>
    <div class="riquadro">
        <h3><?= t('Segnalazioni') ?></h3>
        <?php if (!$episodi): ?><p class="vuoto-msg"><?= t('Nessuna zona sopra le soglie in questo periodo.') ?></p><?php else: ?>
        <div class="scorri"><table>
            <thead><tr><th><?= t('Ora') ?></th><th><?= t('Zona') ?></th><th><?= t('Giudizio') ?></th><th><?= t('Aerei visti') ?></th><th><?= t('Degradati') ?></th><th><?= t('Precisione persa qui') ?></th></tr></thead>
            <tbody>
            <?php foreach ($episodi as $x): ?>
                <tr><td><?= $e($ora((int)$x['ora'])) ?></td><td><?= $e($dove((int)$x['lat'], (int)$x['lon'])) ?></td><td><?= $livelli[(int)$x['livello']] ?></td>
                    <td><?= (int)$x['aerei'] ?></td><td><?= (int)$x['scarsi'] ?></td><td><?= (int)$x['persi'] ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php if ($troppi): ?><p class="vuoto-msg" style="margin:10px 0 0"><?= t('Mostrate le %d più recenti.', GPS_RIGHE) ?></p><?php endif; ?>
        <?php endif; ?>
    </div>
    <?= lingua_script(['passaggi', 'degradati', 'persi qui']) ?>
    <script>
    (function () {
        const celle = <?= json_script($celle) ?>, colori = ['#3f8f6b', '#f2a33a', '#ff5a4f'];
        const mappa = L.map('mappaGps', {scrollWheelZoom: false}).setView([41.5, 13], 5);
        L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/Canvas/World_Dark_Gray_Base/MapServer/tile/{z}/{y}/{x}', {
            attribution: 'Tiles &copy; Esri &mdash; Esri, HERE, Garmin, OpenStreetMap', maxZoom: 16
        }).addTo(mappa);
        L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/Canvas/World_Dark_Gray_Reference/MapServer/tile/{z}/{y}/{x}', {maxZoom: 16}).addTo(mappa);
        mappa.on('click', () => mappa.scrollWheelZoom.enable());
        celle.forEach(([la, lo, n, s, p, l]) => L.rectangle([[la, lo], [la + 1, lo + 1]], {color: colori[l], weight: l ? 1.5 : .4, fillOpacity: l ? .45 : .12})
            .bindPopup(n + ' ' + tr('passaggi') + ' · ' + s + ' ' + tr('degradati') + ' · ' + p + ' ' + tr('persi qui')).addTo(mappa));
    })();
    </script>
<?php endif; ?>
</body>
</html>
