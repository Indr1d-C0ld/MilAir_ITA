<?php
// schemi.php - Gli schemi di volo riconosciuti dal logger, tutti insieme: orbite,
// circuiti e ingressi nelle aree sorvegliate. Prima si vedevano solo un pezzo alla
// volta (livello della mappa, scheda del contatto, diario del giorno, alert).
//
// Sola lettura e pubblica, come tabella e scheda. Filtri per tipo, periodo e
// contatto; cartina con i cerchi; i posti dove si gira piu' spesso; l'elenco.
require_once __DIR__ . '/percorsi.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/geo_lib.php';
require_once __DIR__ . '/watchlist_lib.php';
require_once __DIR__ . '/ia_lib.php';
auth_bootstrap();

const SCHEMI_TZ = 'Europe/Rome';
const SCHEMI_MAX = 400;
const SCHEMI_PERIODI = [7, 30, 90, 0];   // giorni; 0 = sempre
const SCHEMI_TIPI = ['orbita', 'circuito', 'pettine', 'area'];

$tipo = in_array($_GET['tipo'] ?? '', SCHEMI_TIPI, true) ? $_GET['tipo'] : '';
$giorni = in_array((int)($_GET['giorni'] ?? 30), SCHEMI_PERIODI, true) ? (int)($_GET['giorni'] ?? 30) : 30;
$cerca = strtoupper(substr(preg_replace('/[^A-Za-z0-9\-]/', '', (string)($_GET['q'] ?? '')), 0, 12));

$db = new SQLite3(EVENTS_DB_PATH, SQLITE3_OPEN_READONLY);
$db->busyTimeout(5000);

$righe = [];
$troppi = false;
$contaTutti = $velivoliTutti = null;
if ($db->querySingle("SELECT name FROM sqlite_master WHERE type='table' AND name='schemi'")) {
    $dove = ['1=1'];
    $val = [];
    if ($tipo !== '') { $dove[] = 's.tipo = :tipo'; $val[':tipo'] = $tipo; }
    if ($giorni > 0) { $dove[] = 's.rilevato_utc >= :da'; $val[':da'] = gmdate('Y-m-d H:i:s', time() - $giorni * 86400); }
    if ($cerca !== '') {
        $dove[] = "(upper(s.hex) LIKE :q OR upper(coalesce(s.callsign,'')) LIKE :q OR upper(coalesce(a.reg,'')) LIKE :q OR upper(coalesce(a.model_t,'')) LIKE :q)";
        $val[':q'] = $cerca . '%';
    }
    $colNota = colonna_disponibile($db, 'schemi', 'nota') ? 's.nota' : 'NULL AS nota';
    $st = $db->prepare("SELECT s.id, s.rilevato_utc, s.hex, s.tipo, s.lat, s.lon, s.raggio_nm, s.minuti, s.quota_ft, s.zona, $colNota,
                               s.callsign, s.interest, a.reg, a.model_t, a.callsign AS callsign_ora
                        FROM schemi s LEFT JOIN aircraft a ON a.hex = s.hex
                        WHERE " . implode(' AND ', $dove) . " ORDER BY s.id DESC LIMIT " . (SCHEMI_MAX + 1));
    foreach ($val as $k => $v) $st->bindValue($k, $v);
    $res = $st->execute();
    while ($r = $res->fetchArray(SQLITE3_ASSOC)) $righe[] = $r;
    if (count($righe) > SCHEMI_MAX) { $troppi = true; array_pop($righe); }
    // I contatori su tutti gli schemi del filtro, non sulle righe mostrate: oltre SCHEMI_MAX
    // erano parziali (con 512 schemi, 87 orbite invece di 112)
    $st = $db->prepare("SELECT s.tipo, COUNT(*) AS n, COUNT(DISTINCT s.hex) AS v FROM schemi s LEFT JOIN aircraft a ON a.hex = s.hex
                        WHERE " . implode(' AND ', $dove) . " GROUP BY s.tipo");
    foreach ($val as $k => $v) $st->bindValue($k, $v);
    $res = $st->execute();
    $contaTutti = [];
    while ($r = $res->fetchArray(SQLITE3_ASSOC)) $contaTutti[$r['tipo']] = (int)$r['n'];
    $st = $db->prepare("SELECT COUNT(DISTINCT s.hex) FROM schemi s LEFT JOIN aircraft a ON a.hex = s.hex WHERE " . implode(' AND ', $dove));
    foreach ($val as $k => $v) $st->bindValue($k, $v);
    $velivoliTutti = (int)($st->execute()->fetchArray(SQLITE3_NUM)[0] ?? 0);
}

$regoleOperatore = loadOperatorRules($db);
$storicoOperatore = loadOperatorHistory($db, $regoleOperatore);
$conta = ['orbita' => 0, 'circuito' => 0, 'pettine' => 0, 'area' => 0];
$posti = [];
$velivoli = [];
foreach ($righe as &$r) {
    $conta[$r['tipo']] = ($conta[$r['tipo']] ?? 0) + 1;
    $velivoli[$r['hex']] = true;
    [$r['operatore']] = resolveOperator($r['hex'], $r['callsign'] ?: ($r['callsign_ora'] ?? ''), $r['reg'] ?? '', $r['model_t'] ?? '', $regoleOperatore, $storicoOperatore);
    if ($r['tipo'] !== 'area' && $r['lat'] !== null) {
        // posti ricorrenti: caselle di un quarto di grado, circa 15 NM
        $k = (round($r['lat'] * 4) / 4) . ',' . (round($r['lon'] * 4) / 4);
        if (!isset($posti[$k])) $posti[$k] = ['n' => 0, 'hex' => [], 'lat' => 0.0, 'lon' => 0.0];
        $posti[$k]['n']++; $posti[$k]['hex'][$r['hex']] = true; $posti[$k]['lat'] += $r['lat']; $posti[$k]['lon'] += $r['lon'];
    }
}
unset($r);
if ($contaTutti !== null) $conta = array_merge(['orbita' => 0, 'circuito' => 0, 'pettine' => 0, 'area' => 0], $contaTutti);
uasort($posti, fn($a, $b) => $b['n'] <=> $a['n']);
$posti = array_slice(array_filter($posti, fn($p) => $p['n'] >= 2), 0, 6, true);

$e = fn($s) => htmlspecialchars((string)$s);
$nomi = ['orbita' => t('🌀 Orbita'), 'circuito' => t('🌀 Circuito'), 'pettine' => t('📐 Rilievo a pettine'), 'area' => t('📍 Ingresso in area')];
$quando = function (?string $utc): string {
    $t = $utc ? (strtotime(str_replace(' UTC', '', $utc) . ' UTC') ?: 0) : 0;
    return $t > 0 ? (new DateTime('@' . $t))->setTimezone(new DateTimeZone(SCHEMI_TZ))->format('d/m/Y H:i') : '—';
};
$link = fn(array $cambia) => 'schemi.php?' . http_build_query(array_filter(array_merge(['tipo' => $tipo, 'giorni' => $giorni, 'q' => $cerca], $cambia), fn($v) => $v !== '' && $v !== null));
$perMappa = [];
foreach ($righe as $r) {
    if ($r['lat'] === null) continue;
    $perMappa[] = ['tipo' => $r['tipo'], 'lat' => (float)$r['lat'], 'lon' => (float)$r['lon'], 'raggio' => (float)($r['raggio_nm'] ?? 0),
                   'minuti' => (int)($r['minuti'] ?? 0), 'hex' => $r['hex'], 'nome' => $r['callsign'] ?: ($r['reg'] ?: strtoupper($r['hex'])),
                   'quando' => $quando($r['rilevato_utc']), 'zona' => $r['zona']];
}
?>
<!DOCTYPE html>
<html lang="<?= milair_lingua() ?>">
<head>
    <meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= t('Schemi di volo') ?> – MILAIR ITA</title>
    <link rel="stylesheet" href="leaflet/leaflet.css" />
    <link rel="stylesheet" href="style.css">
    <script src="leaflet/leaflet.js"></script>
    <style>
        .schemi-filtri { display: flex; flex-wrap: wrap; gap: 8px 14px; align-items: center; margin: 14px 0; }
        .schemi-filtri .gruppo { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; }
        .schemi-filtri .btn.attivo { border-color: var(--ambra) !important; color: var(--ambra) !important; }
        .schemi-numeri { display: flex; flex-wrap: wrap; gap: 12px; margin: 0 0 16px; }
        .schemi-numeri div { border: 1px solid var(--bordo); border-radius: 6px; padding: 9px 14px; min-width: 110px; background: var(--pannello); }
        .schemi-numeri b { display: block; font: 700 20px/1.2 var(--mono); }
        .schemi-numeri span { color: var(--tenue); font-size: 12px; }
        .schemi-griglia { display: grid; grid-template-columns: minmax(0, 3fr) minmax(0, 2fr); gap: 18px; align-items: start; margin-bottom: 18px; }
        #mappaSchemi { height: 420px; border-radius: 6px; }
        .riquadro { background: var(--pannello); border: 1px solid var(--bordo); border-radius: 6px; padding: 14px 16px; min-width: 0; }
        .riquadro h3 { margin: 0 0 10px; font: 600 11.5px/1 var(--sans); letter-spacing: .1em; text-transform: uppercase; color: var(--tenue); }
        .riquadro table { width: 100%; }
        .scorri { overflow-x: auto; }
        .vuoto-msg { color: var(--tenue); font-size: 13px; }
        .schemi-nota { color: var(--tenue); font-size: 13px; max-width: 900px; }
        @media (max-width: 900px) { .schemi-griglia { grid-template-columns: minmax(0, 1fr); } #mappaSchemi { height: 300px; } }
    </style>
</head>
<body>
    <?php render_nav('schemi.php'); ?>

    <h2>🌀 <?= t('Schemi di volo') ?></h2>
    <p class="schemi-nota"><?= t('Orbite, circuiti e ingressi nelle aree sorvegliate che il logger riconosce sulle tracce fitte: un\'orbita o un circuito quando un volo gira a lungo sullo stesso posto, un ingresso quando entra in un profilo geografico con «Avvisa». Ogni schema si registra una volta sola per volo.') ?></p>

    <form class="schemi-filtri" method="get" action="schemi.php">
        <div class="gruppo">
            <a class="btn<?= $tipo === '' ? ' attivo' : '' ?>" href="<?= $e($link(['tipo' => ''])) ?>"><?= t('Tutti') ?></a>
            <?php foreach (SCHEMI_TIPI as $tp): ?>
                <a class="btn<?= $tipo === $tp ? ' attivo' : '' ?>" href="<?= $e($link(['tipo' => $tp])) ?>"><?= $e($nomi[$tp]) ?></a>
            <?php endforeach; ?>
        </div>
        <div class="gruppo">
            <?php foreach (SCHEMI_PERIODI as $g): ?>
                <a class="btn<?= $giorni === $g ? ' attivo' : '' ?>" href="<?= $e($link(['giorni' => $g])) ?>"><?= $g ? t('%d giorni', $g) : t('Sempre') ?></a>
            <?php endforeach; ?>
        </div>
        <div class="gruppo">
            <input type="hidden" name="tipo" value="<?= $e($tipo) ?>"><input type="hidden" name="giorni" value="<?= $giorni ?>">
            <input type="text" name="q" value="<?= $e($cerca) ?>" placeholder="<?= t('hex, callsign, reg o modello') ?>" size="22">
            <button type="submit" class="btn"><?= t('Cerca') ?></button>
            <?php if ($cerca !== ''): ?><a class="btn" href="<?= $e($link(['q' => ''])) ?>"><?= t('Reset') ?></a><?php endif; ?>
        </div>
        <div class="gruppo"><?= ia_pulsante(['tipo' => 'schemi', 'filtro' => $tipo, 'cerca' => $cerca, 'giorni' => $giorni]) ?></div>
    </form>

    <div class="schemi-numeri">
        <div><b><?= milair_nf(array_sum($conta)) ?></b><span><?= t('schemi') ?></span></div>
        <div><b><?= milair_nf($conta['orbita']) ?></b><span><?= t('orbite') ?></span></div>
        <div><b><?= milair_nf($conta['circuito']) ?></b><span><?= t('circuiti') ?></span></div>
        <div><b><?= milair_nf($conta['pettine']) ?></b><span><?= t('rilievi') ?></span></div>
        <div><b><?= milair_nf($conta['area']) ?></b><span><?= t('ingressi in area') ?></span></div>
        <div><b><?= milair_nf($velivoliTutti ?? count($velivoli)) ?></b><span><?= t('velivoli') ?></span></div>
    </div>

<?php if (!$righe): ?>
    <p class="vuoto-msg"><?= t('Nessuno schema con questi filtri.') ?></p>
<?php else: ?>
    <div class="schemi-griglia">
        <div class="riquadro">
            <h3><?= t('Dove') ?></h3>
            <div id="mappaSchemi"></div>
        </div>
        <div class="riquadro">
            <h3><?= t('Dove si gira più spesso') ?></h3>
            <?php if (!$posti): ?>
                <p class="vuoto-msg"><?= t('Nessun posto con almeno due orbite o circuiti nel periodo.') ?></p>
            <?php else: ?>
            <div class="scorri"><table>
                <thead><tr><th><?= t('Attorno a') ?></th><th><?= t('Schemi') ?></th><th><?= t('Velivoli') ?></th></tr></thead>
                <tbody>
                <?php foreach ($posti as $p): $la = $p['lat'] / $p['n']; $lo = $p['lon'] / $p['n']; ?>
                    <tr>
                        <td><a href="#" class="vai" data-lat="<?= round($la, 3) ?>" data-lon="<?= round($lo, 3) ?>"><?= $e(number_format($la, 2, '.', '') . ', ' . number_format($lo, 2, '.', '')) ?></a></td>
                        <td><?= (int)$p['n'] ?></td>
                        <td><?= count($p['hex']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <p class="vuoto-msg" style="margin:10px 0 0"><?= t('Caselle di un quarto di grado, circa 15 miglia: un clic centra la cartina.') ?></p>
            <?php endif; ?>
        </div>
    </div>

    <div class="riquadro">
        <h3><?= t('Elenco') ?></h3>
        <div class="scorri"><table>
            <thead><tr><th><?= t('Quando') ?></th><th><?= t('Schema') ?></th><th><?= t('Contatto') ?></th><th><?= t('Operatore') ?></th><th><?= t('Modello') ?></th><th><?= t('Dove') ?></th><th><?= t('Quota') ?></th></tr></thead>
            <tbody>
            <?php foreach ($righe as $r): ?>
                <tr>
                    <td><?= $e($quando($r['rilevato_utc'])) ?></td>
                    <td><?= $e($nomi[$r['tipo']] ?? $r['tipo']) ?><?= $r['zona'] ? ' «' . $e($r['zona']) . '»' : '' ?><?php if (($nota = schema_nota($r['nota'] ?? null)) !== ''): ?><br><small class="vuoto-msg" title="<?= t('Riconosciuto e registrato come gli altri; il suo avviso non va nel canale pubblico') ?>">⚠️ <?= $e($nota) ?></small><?php endif; ?></td>
                    <td><a href="scheda.php?hex=<?= $e($r['hex']) ?>" title="<?= t('Scheda del contatto: storico, tracce, nominativi, note') ?>"><?= $e($r['callsign'] ?: ($r['reg'] ?: strtoupper($r['hex']))) ?></a>
                        <span class="vuoto-msg"><?= $e(strtoupper($r['hex'])) ?><?= $r['reg'] && $r['callsign'] && $r['reg'] !== $r['callsign'] ? ' · ' . $e($r['reg']) : '' ?><?= $r['interest'] ? ' · ◆ ' . $e(watchlist_etichetta($r['interest'])) : '' ?></span></td>
                    <td><?php if ($r['operatore']): ?><a href="index.php?<?= http_build_query(['operator' => $r['operatore']]) ?>"><?= $e($r['operatore']) ?></a><?php else: ?>—<?php endif; ?></td>
                    <td><?= $e($r['model_t'] ?: '—') ?></td>
                    <td><?php if ($r['lat'] === null): ?>—<?php else: ?><a href="#" class="vai" data-lat="<?= round((float)$r['lat'], 3) ?>" data-lon="<?= round((float)$r['lon'], 3) ?>"><?= $r['tipo'] === 'area' ? $e(round((float)$r['lat'], 2) . ', ' . round((float)$r['lon'], 2))
                             : $e(t('%d min entro %d NM da %s', (int)$r['minuti'], round((float)$r['raggio_nm']), round((float)$r['lat'], 2) . ', ' . round((float)$r['lon'], 2))) ?></a><?php endif; ?></td>
                    <td><?= $r['quota_ft'] !== null ? $e(milair_nf((float)$r['quota_ft'])) . ' ft' : '—' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php if ($troppi): ?><p class="vuoto-msg" style="margin:10px 0 0"><?= t('Mostrati i %d più recenti: restringere il periodo o il tipo per vedere gli altri.', SCHEMI_MAX) ?></p><?php endif; ?>
    </div>

    <?= lingua_script(['📍 Ingresso in area', '📐 Rilievo a pettine', '🌀 Circuito', '🌀 Orbita']) ?>
    <script>
    (function () {
        const schemi = <?= json_script($perMappa) ?>;
        const mappa = L.map('mappaSchemi', {scrollWheelZoom: false});
        L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/Canvas/World_Dark_Gray_Base/MapServer/tile/{z}/{y}/{x}', {
            attribution: 'Tiles &copy; Esri &mdash; Esri, HERE, Garmin, OpenStreetMap', maxZoom: 16
        }).addTo(mappa);
        L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/Canvas/World_Dark_Gray_Reference/MapServer/tile/{z}/{y}/{x}', {maxZoom: 16}).addTo(mappa);
        mappa.on('click', () => mappa.scrollWheelZoom.enable());   // la rotella scorre la pagina finche' non si tocca la cartina
        mappa.setView([42.5, 12.5], 5);                            // prima dei cerchi: Leaflet ne calcola i bordi sulla vista
        const testo = s => {
            const d = document.createElement('div');
            const a = document.createElement('a'); a.href = 'scheda.php?hex=' + encodeURIComponent(s.hex); a.textContent = s.nome;
            d.appendChild(document.createTextNode((s.tipo === 'area' ? tr('📍 Ingresso in area') : s.tipo === 'pettine' ? tr('📐 Rilievo a pettine') : s.tipo === 'circuito' ? tr('🌀 Circuito') : tr('🌀 Orbita'))
                + (s.zona ? ' «' + s.zona + '»' : '') + (s.tipo === 'area' ? '' : ', ' + s.minuti + ' min') + ' · '));
            d.appendChild(a); d.appendChild(document.createTextNode(' · ' + s.quando));
            return d;
        };
        const forme = [];
        schemi.forEach(s => {
            const f = s.tipo === 'area'
                ? L.circleMarker([s.lat, s.lon], {radius: 5, color: '#5cc8ff', weight: 2, fillOpacity: .3})
                : L.circle([s.lat, s.lon], {radius: Math.max(2, s.raggio) * 1852, color: '#f2a33a', weight: 1.5, dashArray: s.tipo === 'circuito' ? '8, 6' : null, fillOpacity: .06});
            f.bindPopup(testo(s)).addTo(mappa); forme.push(f);
        });
        if (forme.length) mappa.fitBounds(L.featureGroup(forme).getBounds().pad(0.15), {maxZoom: 9});
        document.querySelectorAll('a.vai').forEach(a => a.addEventListener('click', ev => {
            ev.preventDefault();
            mappa.setView([parseFloat(a.dataset.lat), parseFloat(a.dataset.lon)], 9);
            document.getElementById('mappaSchemi').scrollIntoView({behavior: 'smooth', block: 'center'});
        }));
    })();
    </script>
<?php endif; ?>
</body>
</html>
