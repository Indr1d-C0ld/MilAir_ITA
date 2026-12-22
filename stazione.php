<?php
// stazione.php - La nostra stazione ADS-B: come sta, quanto traffico riceve, a quali voli
// dell'archivio ha contribuito. La vede chi dice stazione.json (stazione_lib.php).
require_once __DIR__ . '/percorsi.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/table_lib.php';
require_once __DIR__ . '/watchlist_lib.php';
require_once __DIR__ . '/stazione_lib.php';
require_once __DIR__ . '/campo_lib.php';
auth_bootstrap();
if (!stazione_visibile()) {
    // a chi non puo' vederla non si dice nemmeno se c'e'
    if (!is_logged_in()) require_role('admin');
    http_response_code(404);
    exit(t('Pagina non trovata.'));
}

const STAZIONE_PERIODI = [1, 7, 30, 90];
const STAZIONE_RIGHE = 100;

$giorni = in_array((int)get_testo('giorni', '7'), STAZIONE_PERIODI, true) ? (int)get_testo('giorni', '7') : 7;
$conf = stazione_conf();
[$viva, $adesso, $ultima] = stazione_adesso();
$tot = $ore = $celle = $voli = [];
$numVoli = $seguiti = 0;
$bassi = null;
if ($db = stazione_db()) {
    $da = time() - $giorni * 86400;
    $daOra = intdiv($da, 3600);
    $tot = $db->querySingle("SELECT COUNT(*) AS ore, SUM(giri) AS giri, SUM(risposte) AS risposte, MAX(insieme) AS insieme, SUM(messaggi) AS messaggi,
                                    AVG(segnale) AS segnale, AVG(rumore) AS rumore, AVG(velivoli) AS velivoli FROM stazione_ore WHERE ora >= $daOra", true) ?: [];
    // fino a una settimana ora per ora, oltre giorno per giorno (la media delle ore)
    $passo = $giorni <= 7 ? 1 : 24;
    $r = $db->query("SELECT ora / $passo * $passo AS o, ROUND(AVG(velivoli), 1), MAX(militari), ROUND(AVG(segnale), 1), ROUND(AVG(rumore), 1) FROM stazione_ore WHERE ora >= $daOra GROUP BY o ORDER BY o");
    while ($x = $r->fetchArray(SQLITE3_NUM)) $ore[] = $x;
    $r = $db->query('SELECT lat, lon, SUM(passaggi), MIN(quota_min) FROM stazione_celle WHERE giorno >= ' . intdiv($da, 86400) . ' GROUP BY lat, lon');
    while ($x = $r->fetchArray(SQLITE3_NUM)) $celle[] = $x;
    if (($campo = campo_conf()) && $db->querySingle("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'stazione_campo'"))
        $bassi = $db->querySingle("SELECT COUNT(*) AS ore, MIN(quota_min) AS quota FROM stazione_campo WHERE ora >= $daOra AND icao = '{$campo['icao']}' AND quota_min IS NOT NULL", true) ?: null;
    $numVoli = (int)$db->querySingle("SELECT COUNT(*) FROM stazione_voli WHERE ultimo >= $da");
    if ($db->querySingle("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'tracce'")) {
        // i voli finiti da quando la stazione raccoglie: il confronto con quelli di prima non vorrebbe dire niente
        $dal = max($da, 3600 * (int)$db->querySingle('SELECT MIN(ora) FROM stazione_ore'));
        $seguiti = (int)$db->querySingle("SELECT COUNT(*) FROM tracce WHERE inizio >= $dal");
        $nostri = (int)$db->querySingle("SELECT COUNT(*) FROM tracce t JOIN stazione_voli s ON s.hex = t.hex AND s.inizio = t.inizio WHERE t.inizio >= $dal");
        $r = $db->query("SELECT s.*, t.fine, t.interest FROM stazione_voli s LEFT JOIN tracce t ON t.hex = s.hex AND t.inizio = s.inizio WHERE s.ultimo >= $da ORDER BY s.ultimo DESC LIMIT " . STAZIONE_RIGHE);
        while ($x = $r->fetchArray(SQLITE3_ASSOC)) $voli[] = $x;
    }
}
// nominativo e modello dall'archivio dei contatti
$chi = [];
if ($voli && is_file(EVENTS_DB_PATH)) {
    $edb = new SQLite3(EVENTS_DB_PATH, SQLITE3_OPEN_READONLY);
    $edb->busyTimeout(3000);
    $st = $edb->prepare("SELECT callsign, model_t FROM events WHERE hex = :h AND first_seen_utc BETWEEN :a AND :b ORDER BY first_seen_utc DESC LIMIT 1");
    $sa = $edb->prepare("SELECT callsign, model_t FROM aircraft WHERE hex = :h");
    foreach ($voli as $i => $v) {
        $st->bindValue(':h', $v['hex']);
        $st->bindValue(':a', gmdate('Y-m-d H:i:s', $v['inizio'] - 120));
        $st->bindValue(':b', gmdate('Y-m-d H:i:s', max((int)$v['fine'], (int)$v['ultimo'])) . ' UTC');
        $x = $st->execute()->fetchArray(SQLITE3_ASSOC);
        if (!$x) {
            // fuori dal volo: il modello vale, il nominativo no (cambia da un volo all'altro)
            $sa->bindValue(':h', $v['hex']);
            $x = ['callsign' => null, 'model_t' => ($sa->execute()->fetchArray(SQLITE3_ASSOC) ?: [])['model_t'] ?? null];
        }
        $chi[$i] = $x;
    }
}
$e = fn($s) => htmlspecialchars((string)$s);
$data = fn(int $t, string $f = 'd/m H:i') => (new DateTime('@' . $t))->setTimezone(new DateTimeZone('Europe/Rome'))->format($f);
$nome = $conf['nome'] !== '' ? $conf['nome'] : t('La nostra stazione');
?>
<!DOCTYPE html>
<html lang="<?= milair_lingua() ?>">
<head>
    <meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= t('Stazione') ?> – MILAIR ITA</title>
    <link rel="stylesheet" href="leaflet/leaflet.css" />
    <link rel="stylesheet" href="style.css">
    <script src="leaflet/leaflet.js"></script>
    <script src="vendor/chart.umd.js?v=4.4.4"></script>
    <style>
        .st-filtri { display: flex; flex-wrap: wrap; gap: 6px; margin: 14px 0; }
        .st-filtri .btn.attivo { border-color: var(--ambra) !important; color: var(--ambra) !important; }
        .st-numeri { display: flex; flex-wrap: wrap; gap: 12px; margin: 0 0 16px; }
        .st-numeri div { border: 1px solid var(--bordo); border-radius: 6px; padding: 9px 14px; min-width: 110px; background: var(--pannello); }
        .st-numeri b { display: block; font: 700 20px/1.2 var(--mono); }
        .st-numeri span, .vuoto-msg, .st-nota { color: var(--tenue); font-size: 13px; }
        .st-nota { max-width: 900px; }
        #mappaStazione { height: 460px; border-radius: 6px; }
        .st-grafico { position: relative; height: 220px; }
        .riquadro { background: var(--pannello); border: 1px solid var(--bordo); border-radius: 6px; padding: 14px 16px; min-width: 0; margin-bottom: 18px; }
        .riquadro h3 { margin: 0 0 10px; font: 600 11.5px/1 var(--sans); letter-spacing: .1em; text-transform: uppercase; color: var(--tenue); }
        .scorri { overflow-x: auto; }
        @media (max-width: 900px) { #mappaStazione { height: 340px; } }
    </style>
</head>
<body>
    <?php render_nav('stazione.php'); ?>
    <h2>📶 <?= $e($nome) ?></h2>
    <p class="st-nota"><?= t('Il nostro ricevitore è uno dei nodi della rete adsb.fi: quello che sente arriva anche lì. Qui si vede a quali voli dell\'archivio ha contribuito e come sta lavorando.') ?></p>
    <?php if ($conf['visibile'] !== 'tutti'): ?><p class="st-nota">🔒 <?= $conf['visibile'] === 'admin' ? t('Pagina riservata agli amministratori: le zone ricevute rivelano dove si trova l\'antenna.') : t('Pagina riservata a chi ha un accesso: le zone ricevute rivelano dove si trova l\'antenna.') ?></p><?php endif; ?>
    <p><?php if ($viva): ?><i class="spia verde"></i> <?= t('In linea: %d velivoli ricevuti in questo momento.', $adesso) ?><?php elseif ($ultima): ?><i class="spia ambra"></i> <?= t('Non risponde dalle %s.', $e($data($ultima))) ?><?php else: ?><i class="spia grigia"></i> <?= t('In attesa della prima lettura.') ?><?php endif; ?></p>

    <div class="st-filtri">
        <?php foreach (STAZIONE_PERIODI as $g): ?><a class="btn<?= $giorni === $g ? ' attivo' : '' ?>" href="stazione.php?giorni=<?= $g ?>"><?= $g === 1 ? t('24 ore') : t('%d giorni', $g) ?></a><?php endforeach; ?>
    </div>

<?php if (!$ore): ?>
    <p class="vuoto-msg"><?= t('Ancora nessun dato: i conteggi si scrivono una volta l\'ora.') ?></p>
<?php else: ?>
    <div class="st-numeri">
        <div><b><?= milair_nf($numVoli) ?></b><span><?= t('voli dell\'archivio ricevuti da noi') ?></span></div>
        <?php if ($seguiti): ?><div><b><?= milair_nf(100 * $nostri / $seguiti, 1) ?>%</b><span><?= t('dei voli seguiti e conclusi') ?></span></div><?php endif; ?>
        <div><b><?= milair_nf((float)$tot['velivoli'], 0) ?></b><span><?= t('velivoli l\'ora, in media') ?></span></div>
        <div><b><?= milair_nf((int)$tot['insieme']) ?></b><span><?= t('al massimo insieme') ?></span></div>
        <?php if ($tot['messaggi'] !== null): ?><div><b><?= milair_nf((int)$tot['messaggi']) ?></b><span><?= t('messaggi decodificati') ?></span></div><?php endif; ?>
        <?php if ($tot['segnale'] !== null && $tot['rumore'] !== null): ?><div><b><?= milair_nf((float)$tot['segnale'], 1) ?> / <?= milair_nf((float)$tot['rumore'], 1) ?></b><span><?= t('segnale / rumore, dBFS') ?></span></div><?php endif; ?>
        <div><b><?= milair_nf(100 * $tot['risposte'] / max(1, (int)$tot['giri']), 1) ?>%</b><span><?= t('disponibilità') ?></span></div>
    </div>
    <div class="riquadro"><h3><?= $passo === 1 ? t('Velivoli ricevuti, ora per ora') : t('Velivoli ricevuti all\'ora, media del giorno') ?></h3><div class="st-grafico"><canvas id="graficoVelivoli"></canvas></div></div>
    <div class="riquadro">
        <h3><?= t('Copertura') ?></h3><div id="mappaStazione"></div>
        <p class="vuoto-msg" style="margin:10px 0 0"><?= t('Celle di mezzo grado in cui abbiamo ricevuto almeno una posizione direttamente dall\'aereo. Più è chiara, più passaggi; toccandola compare la quota più bassa ricevuta.') ?></p>
        <?php if ($bassi && $bassi['ore']): ?><p class="vuoto-msg" style="margin:10px 0 0"><?= t('Sul campo di %s la stazione vede fino a %s piedi di quota: %d ore con almeno un velivolo basso negli ultimi %d giorni.', $e($campo['nome']), milair_nf(max(0, (int)$bassi['quota'])), (int)$bassi['ore'], $giorni) ?></p><?php endif; ?>
    </div>
<?php endif; ?>
<?php if ($voli): ?>
    <div class="riquadro">
        <h3><?= t('Voli a cui abbiamo contribuito') ?></h3>
        <div class="scorri"><table>
            <thead><tr><th><?= t('Ultima ricezione') ?></th><th>Hex</th><th>Callsign</th><th><?= t('Modello') ?></th><th><?= t('Lista') ?></th><th><?= t('Ricevuto per') ?></th><th><?= t('Parte del volo') ?></th><th><?= t('Segnale migliore') ?></th></tr></thead>
            <tbody>
            <?php foreach ($voli as $i => $v): $durata = $v['fine'] ? max(1, intdiv($v['fine'] - $v['inizio'], 60) + 1) : 0; ?>
                <tr><td><?= $e($data((int)$v['ultimo'])) ?></td><td><a href="scheda.php?hex=<?= urlencode($v['hex']) ?>"><?= $e($v['hex']) ?></a></td>
                    <td><?= $e($chi[$i]['callsign'] ?? '') ?: '—' ?></td><td><?= $e($chi[$i]['model_t'] ?? '') ?: '—' ?></td>
                    <td><?= $v['interest'] ? $e(watchlist_etichetta($v['interest'])) : '—' ?></td><td><?= t('%d min', (int)$v['giri']) ?></td>
                    <td><?= $durata ? min(100, (int)round(100 * $v['giri'] / $durata)) . '%' : t('non ancora in archivio') ?></td>
                    <td><?= $v['rssi'] === null ? '—' : milair_nf((float)$v['rssi'], 1) . ' dBFS' ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php if ($numVoli > STAZIONE_RIGHE): ?><p class="vuoto-msg" style="margin:10px 0 0"><?= t('Mostrate le %d più recenti.', STAZIONE_RIGHE) ?></p><?php endif; ?>
    </div>
<?php endif; ?>
<?php if ($ore): ?>
    <?= lingua_script(['passaggi', 'quota più bassa', 'velivoli', 'militari']) ?>
    <script>
    (function () {
        const ore = <?= json_script($ore) ?>, celle = <?= json_script($celle) ?>, giorno = <?= $passo === 24 ? 'true' : 'false' ?>;
        Chart.defaults.color = '#7f94a7';
        const quando = o => new Date(o * 3600000).toLocaleString(<?= json_script(milair_lingua() === 'en' ? 'en-GB' : 'it-IT') ?>,
            Object.assign({timeZone: 'Europe/Rome', day: '2-digit', month: '2-digit'}, giorno ? {} : {hour: '2-digit', minute: '2-digit'}));
        new Chart(document.getElementById('graficoVelivoli'), {
            type: 'bar',
            data: {labels: ore.map(x => quando(x[0])), datasets: [
                {label: tr('velivoli'), data: ore.map(x => x[1]), backgroundColor: '#3f8f6b'},
                {label: tr('militari'), data: ore.map(x => x[2]), backgroundColor: '#f2a33a'}]},
            options: {maintainAspectRatio: false, animation: false, scales: {x: {ticks: {maxTicksLimit: 12, maxRotation: 0}, grid: {display: false}}, y: {beginAtZero: true}}}
        });
        const mappa = L.map('mappaStazione', {scrollWheelZoom: false}).setView([42, 12.5], 6);
        L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/Canvas/World_Dark_Gray_Base/MapServer/tile/{z}/{y}/{x}', {
            attribution: 'Tiles &copy; Esri &mdash; Esri, HERE, Garmin, OpenStreetMap', maxZoom: 16
        }).addTo(mappa);
        L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/Canvas/World_Dark_Gray_Reference/MapServer/tile/{z}/{y}/{x}', {maxZoom: 16}).addTo(mappa);
        mappa.on('click', () => mappa.scrollWheelZoom.enable());
        const max = Math.max(1, ...celle.map(c => c[2]));
        celle.forEach(([la, lo, n, q]) => L.rectangle([[la / 2, lo / 2], [(la + 1) / 2, (lo + 1) / 2]], {color: '#3ddc97', weight: .4, fillOpacity: .1 + .6 * Math.sqrt(n / max)})
            .bindPopup(n + ' ' + tr('passaggi') + (q === null ? '' : ' · ' + tr('quota più bassa') + ' ' + q + ' ft')).addTo(mappa));
        if (celle.length) mappa.fitBounds(celle.map(c => [(c[0] + .5) / 2, (c[1] + .5) / 2]), {padding: [30, 30], maxZoom: 8});
    })();
    </script>
<?php endif; ?>
</body>
</html>
