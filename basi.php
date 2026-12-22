<?php
// basi.php - Da dove partono e dove arrivano i voli, dedotto dalle tracce fitte: le basi
// piu' usate, le rotte e gli ultimi voli. Sola lettura e pubblica, come schemi.php.
require_once __DIR__ . '/percorsi.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/geo_lib.php';
require_once __DIR__ . '/watchlist_lib.php';
require_once __DIR__ . '/basi_lib.php';
auth_bootstrap();

const BASI_MAX = 200;                    // voli nell'elenco
const BASI_RIGHE = 25;                   // basi e rotte nelle tabelle (sulla cartina ci sono tutte)
const BASI_PERIODI = [7, 30, 90, 0];     // giorni; 0 = sempre

$giorni = in_array((int)get_testo('giorni', '30'), BASI_PERIODI, true) ? (int)get_testo('giorni', '30') : 30;
$tipo = in_array(get_testo('tipo', 'mil'), ['mil', 'int', 'tutti'], true) ? get_testo('tipo', 'mil') : 'mil';
$base = strtoupper(get_testo('base'));
if (!isset(aeroporti()[$base])) $base = '';

$basi = $rotte = $voli = [];
$tot = ['n' => 0, 'da' => 0, 'a' => 0, 'loc' => 0, 'hex' => 0];
if (is_file(TRACKS_DB_PATH)) {
    $db = new SQLite3(EVENTS_DB_PATH, SQLITE3_OPEN_READONLY);
    $db->busyTimeout(5000);
    $tdb = new SQLite3(TRACKS_DB_PATH, SQLITE3_OPEN_READONLY);
    $tdb->busyTimeout(5000);
    if (voli_disponibili($tdb)) {
        $dove = 'volato = 1' . ($giorni ? ' AND fine >= ' . (time() - $giorni * 86400) : '')
            . ($tipo === 'mil' ? ' AND interest IS NULL' : ($tipo === 'int' ? ' AND interest IS NOT NULL' : ''));
        $righe = function (string $sql) use ($tdb, $base): array {
            $st = $tdb->prepare($sql);
            if (str_contains($sql, ':b')) $st->bindValue(':b', $base);
            $res = $st->execute();
            $out = [];
            while ($r = $res->fetchArray(SQLITE3_ASSOC)) $out[] = $r;
            return $out;
        };
        $qui = $base !== '' ? ' AND (da = :b OR a = :b)' : '';
        $tot = $righe("SELECT COUNT(*) AS n, COUNT(da) AS da, COUNT(a) AS a, COALESCE(SUM(da = a), 0) AS loc, COUNT(DISTINCT hex) AS hex FROM voli WHERE $dove$qui")[0];
        $basi = $righe("SELECT ap, SUM(p) AS partenze, SUM(q) AS arrivi, COUNT(DISTINCT hex) AS velivoli, SUM(certo) AS certi FROM (
                            SELECT da AS ap, 1 AS p, 0 AS q, hex, da_certo AS certo FROM voli WHERE da IS NOT NULL AND $dove$qui
                            UNION ALL SELECT a, 0, 1, hex, a_certo FROM voli WHERE a IS NOT NULL AND $dove$qui)
                        GROUP BY ap ORDER BY COUNT(*) DESC, ap");
        $rotte = $righe("SELECT da, a, COUNT(*) AS n, COUNT(DISTINCT hex) AS velivoli, SUM(da_certo AND a_certo) AS certi FROM voli
                         WHERE da IS NOT NULL AND a IS NOT NULL AND da != a AND $dove$qui GROUP BY da, a ORDER BY n DESC, da, a");
        $voli = $righe("SELECT * FROM voli WHERE $dove" . ($base !== '' ? $qui : ' AND (da IS NOT NULL OR a IS NOT NULL)') . ' ORDER BY fine DESC LIMIT ' . (BASI_MAX + 1));
    }
    vista_corretta($db, 'aircraft');     // con le correzioni manuali
    $sa = $db->prepare('SELECT reg, model_t, callsign FROM aircraft WHERE hex = :h');
    // il nominativo di quel volo, non l'ultimo usato dal velivolo
    $sc = $db->prepare("SELECT callsign FROM main.events WHERE hex = :h AND first_seen_utc BETWEEN :i AND :f AND callsign != '' ORDER BY first_seen_utc LIMIT 1");
    foreach ($voli as &$v) {
        $sa->bindValue(':h', $v['hex']);
        $v += $sa->execute()->fetchArray(SQLITE3_ASSOC) ?: ['reg' => null, 'model_t' => null, 'callsign' => null];
        $sc->bindValue(':h', $v['hex']);
        $sc->bindValue(':i', gmdate('Y-m-d H:i:s', $v['inizio'] - 120) . ' UTC');
        $sc->bindValue(':f', gmdate('Y-m-d H:i:s', $v['fine'] + 60) . ' UTC');
        $v['cs'] = $sc->execute()->fetchArray(SQLITE3_NUM)[0] ?? null;
    }
    unset($v);
}
$troppi = count($voli) > BASI_MAX;
if ($troppi) array_pop($voli);

$e = fn($s) => htmlspecialchars((string)$s);
$ora = fn(int $t) => (new DateTime('@' . $t))->setTimezone(new DateTimeZone('Europe/Rome'))->format('d/m/Y H:i');
$link = fn(array $cambia) => 'basi.php?' . http_build_query(array_filter(array_merge(['tipo' => $tipo, 'giorni' => $giorni, 'base' => $base], $cambia), fn($v) => $v !== ''));
$ap = aeroporti();
$paese = fn(string $c) => isset($ap[$c]) ? getFlagHtml($ap[$c][3]) : '';
$inTabella = array_values(array_filter($basi, fn($b) => $b['ap'] !== $base));
$perMappa = ['basi' => [], 'rotte' => []];
foreach ($basi as $b) if (isset($ap[$b['ap']])) $perMappa['basi'][] = ['c' => $b['ap'], 'nome' => base_nome($b['ap']), 'lat' => $ap[$b['ap']][4], 'lon' => $ap[$b['ap']][5],
    'p' => (int)$b['partenze'], 'a' => (int)$b['arrivi'], 'v' => (int)$b['velivoli'], 'url' => $link(['base' => $b['ap']])];
foreach ($rotte as $r) if (isset($ap[$r['da']], $ap[$r['a']])) $perMappa['rotte'][] = ['da' => [$ap[$r['da']][4], $ap[$r['da']][5]], 'a' => [$ap[$r['a']][4], $ap[$r['a']][5]],
    'nome' => base_nome($r['da']) . ' → ' . base_nome($r['a']), 'n' => (int)$r['n']];
?>
<!DOCTYPE html>
<html lang="<?= milair_lingua() ?>">
<head>
    <meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= t('Basi e rotte') ?> – MILAIR ITA</title>
    <link rel="stylesheet" href="leaflet/leaflet.css" />
    <link rel="stylesheet" href="style.css">
    <script src="leaflet/leaflet.js"></script>
    <style>
        .basi-filtri { display: flex; flex-wrap: wrap; gap: 8px 14px; align-items: center; margin: 14px 0; }
        .basi-filtri .gruppo { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; }
        .basi-filtri .btn.attivo { border-color: var(--ambra) !important; color: var(--ambra) !important; }
        .basi-numeri { display: flex; flex-wrap: wrap; gap: 12px; margin: 0 0 16px; }
        .basi-numeri div { border: 1px solid var(--bordo); border-radius: 6px; padding: 9px 14px; min-width: 110px; background: var(--pannello); }
        .basi-numeri b { display: block; font: 700 20px/1.2 var(--mono); }
        .basi-numeri span { color: var(--tenue); font-size: 12px; }
        .flag-icon { height: 13px; width: auto; vertical-align: middle; margin-right: 4px; }
        #mappaBasi { height: 460px; border-radius: 6px; }
        .riquadro { background: var(--pannello); border: 1px solid var(--bordo); border-radius: 6px; padding: 14px 16px; min-width: 0; margin-bottom: 18px; }
        .riquadro h3 { margin: 0 0 10px; font: 600 11.5px/1 var(--sans); letter-spacing: .1em; text-transform: uppercase; color: var(--tenue); }
        .riquadro table { width: 100%; }
        .basi-griglia { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 18px; align-items: start; }
        .scorri { overflow-x: auto; }
        .vuoto-msg { color: var(--tenue); font-size: 13px; }
        .basi-nota { color: var(--tenue); font-size: 13px; max-width: 900px; }
        @media (max-width: 900px) { .basi-griglia { grid-template-columns: minmax(0, 1fr); gap: 0; } #mappaBasi { height: 320px; } }
    </style>
</head>
<body>
    <?php render_nav('basi.php'); ?>

    <h2>🛬 <?= $base !== '' ? $e(base_nome($base)) . ' <small class="vuoto-msg">' . $e($base) . '</small> ' . $paese($base) : t('Basi e rotte') ?></h2>
    <p class="basi-nota"><?= t('Partenze e arrivi dedotti dal primo e dall\'ultimo punto della traccia, confrontati con le piste: non sono piani di volo. ≈ vuol dire probabile: la traccia si perde in salita o in avvicinamento. Dove il segnale manca lontano da una pista il posto resta non determinato (—).') ?></p>

    <div class="basi-filtri">
        <div class="gruppo">
            <?php foreach (['mil' => t('Militari'), 'int' => t('◆ D\'interesse'), 'tutti' => t('Tutti')] as $k => $n): ?>
                <a class="btn<?= $tipo === $k ? ' attivo' : '' ?>" href="<?= $e($link(['tipo' => $k])) ?>"><?= $n ?></a>
            <?php endforeach; ?>
        </div>
        <div class="gruppo">
            <?php foreach (BASI_PERIODI as $g): ?>
                <a class="btn<?= $giorni === $g ? ' attivo' : '' ?>" href="<?= $e($link(['giorni' => $g])) ?>"><?= $g ? t('%d giorni', $g) : t('Sempre') ?></a>
            <?php endforeach; ?>
        </div>
        <?php if ($base !== ''): ?><a class="btn" href="<?= $e($link(['base' => ''])) ?>">← <?= t('Tutte le basi') ?></a><?php endif; ?>
    </div>

    <div class="basi-numeri">
        <div><b><?= milair_nf((int)$tot['n']) ?></b><span><?= t('voli seguiti') ?></span></div>
        <div><b><?= milair_nf((int)$tot['da']) ?></b><span><?= t('partenze note') ?></span></div>
        <div><b><?= milair_nf((int)$tot['a']) ?></b><span><?= t('arrivi noti') ?></span></div>
        <div><b><?= milair_nf((int)$tot['loc']) ?></b><span><?= t('voli locali') ?></span></div>
        <div><b><?= milair_nf((int)$tot['hex']) ?></b><span><?= t('velivoli') ?></span></div>
    </div>

<?php if (!$voli): ?>
    <p class="vuoto-msg"><?= t('Nessuna partenza e nessun arrivo con questi filtri.') ?></p>
<?php else: ?>
    <div class="riquadro"><h3><?= t('Dove') ?></h3><div id="mappaBasi"></div></div>
    <div class="basi-griglia">
        <div class="riquadro">
            <h3><?= $base !== '' ? t('Basi collegate') : t('Basi più usate') ?></h3>
            <div class="scorri"><table>
                <thead><tr><th><?= t('Base') ?></th><th><?= t('Partenze') ?></th><th><?= t('Arrivi') ?></th><th><?= t('Velivoli') ?></th></tr></thead>
                <tbody>
                <?php foreach (array_slice($inTabella, 0, BASI_RIGHE) as $b): ?>
                    <tr><td><?= $paese($b['ap']) ?> <a href="<?= $e($link(['base' => $b['ap']])) ?>" title="<?= $e($ap[$b['ap']][1] ?? $b['ap']) ?>"><?= $e(base_nome($b['ap'])) ?></a> <span class="vuoto-msg"><?= $e($b['ap']) ?></span></td>
                        <td><?= (int)$b['partenze'] ?></td><td><?= (int)$b['arrivi'] ?></td><td><?= (int)$b['velivoli'] ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php if (count($inTabella) > BASI_RIGHE): ?><p class="vuoto-msg" style="margin:10px 0 0"><?= t('Le prime %d di %d: le altre sono sulla cartina.', BASI_RIGHE, count($inTabella)) ?></p><?php endif; ?>
        </div>
        <div class="riquadro">
            <h3><?= t('Rotte più volate') ?></h3>
            <?php if (!$rotte): ?><p class="vuoto-msg"><?= t('Nessun volo con partenza e arrivo noti e diversi.') ?></p><?php else: ?>
            <div class="scorri"><table>
                <thead><tr><th><?= t('Partenza') ?></th><th><?= t('Arrivo') ?></th><th><?= t('Voli') ?></th><th><?= t('Velivoli') ?></th></tr></thead>
                <tbody>
                <?php foreach (array_slice($rotte, 0, BASI_RIGHE) as $r): ?>
                    <tr><td><a href="<?= $e($link(['base' => $r['da']])) ?>"><?= $e(base_nome($r['da'])) ?></a></td><td><a href="<?= $e($link(['base' => $r['a']])) ?>"><?= $e(base_nome($r['a'])) ?></a></td>
                        <td><?= (int)$r['n'] ?></td><td><?= (int)$r['velivoli'] ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php if (count($rotte) > BASI_RIGHE): ?><p class="vuoto-msg" style="margin:10px 0 0"><?= t('Le prime %d di %d: le altre sono sulla cartina.', BASI_RIGHE, count($rotte)) ?></p><?php endif; ?>
            <?php endif; ?>
        </div>
    </div>

    <div class="riquadro">
        <h3><?= t('Ultimi voli') ?></h3>
        <div class="scorri"><table>
            <thead><tr><th><?= t('Inizio') ?></th><th><?= t('Fine') ?></th><th><?= t('Contatto') ?></th><th><?= t('Modello') ?></th><th><?= t('Partenza') ?></th><th><?= t('Arrivo') ?></th></tr></thead>
            <tbody>
            <?php foreach ($voli as $v): $condiviso = hex_condiviso($v['hex']);
                $nome = $v['cs'] ?: ($condiviso ? strtoupper($v['hex']) : ($v['reg'] ?: strtoupper($v['hex']))); ?>
                <tr>
                    <td><?= $e($ora((int)$v['inizio'])) ?></td><td><?= $e($ora((int)$v['fine'])) ?></td>
                    <td><a href="scheda.php?hex=<?= $e($v['hex']) ?>"><?= $e($nome) ?></a>
                        <span class="vuoto-msg"><?= $e(strtoupper($v['hex'])) ?><?= !$condiviso && $v['reg'] && $v['reg'] !== $nome ? ' · ' . $e($v['reg']) : '' ?><?= $v['interest'] ? ' · ◆ ' . $e(watchlist_etichetta($v['interest'])) : '' ?></span></td>
                    <td><?= $e($condiviso ? '—' : ($v['model_t'] ?: '—')) ?></td>
                    <td><?= base_html($v['da'], $v['da_certo']) ?></td><td><?= base_html($v['a'], $v['a_certo']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php if ($troppi): ?><p class="vuoto-msg" style="margin:10px 0 0"><?= t('Mostrati i %d più recenti: restringere il periodo o scegliere una base per vedere gli altri.', BASI_MAX) ?></p><?php endif; ?>
    </div>

    <?= lingua_script(['partenze', 'arrivi', 'velivoli', 'voli']) ?>
    <script>
    (function () {
        const d = <?= json_script($perMappa) ?>;
        const mappa = L.map('mappaBasi', {scrollWheelZoom: false}).setView([42.5, 12.5], 5);
        L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/Canvas/World_Dark_Gray_Base/MapServer/tile/{z}/{y}/{x}', {
            attribution: 'Tiles &copy; Esri &mdash; Esri, HERE, Garmin, OpenStreetMap', maxZoom: 16
        }).addTo(mappa);
        L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/Canvas/World_Dark_Gray_Reference/MapServer/tile/{z}/{y}/{x}', {maxZoom: 16}).addTo(mappa);
        mappa.on('click', () => mappa.scrollWheelZoom.enable());
        const maxR = Math.max(1, ...d.rotte.map(r => r.n)), maxB = Math.max(1, ...d.basi.map(b => b.p + b.a));
        d.rotte.forEach(r => {
            const t = document.createElement('div'); t.textContent = r.nome + ' · ' + r.n + ' ' + tr('voli');
            L.polyline([r.da, r.a], {color: '#5cc8ff', weight: 1 + 4 * Math.sqrt(r.n / maxR), opacity: .25 + .5 * Math.sqrt(r.n / maxR)}).bindPopup(t).addTo(mappa);
        });
        const forme = d.basi.map(b => {
            const t = document.createElement('div'), a = document.createElement('a');
            a.href = b.url; a.textContent = b.nome + ' (' + b.c + ')'; t.appendChild(a);
            t.appendChild(document.createElement('br'));
            t.appendChild(document.createTextNode(b.p + ' ' + tr('partenze') + ' · ' + b.a + ' ' + tr('arrivi') + ' · ' + b.v + ' ' + tr('velivoli')));
            return L.circleMarker([b.lat, b.lon], {radius: 4 + 16 * Math.sqrt((b.p + b.a) / maxB), color: '#f2a33a', weight: 1.5, fillOpacity: .3}).bindTooltip(b.nome).bindPopup(t).addTo(mappa);
        });
        // si inquadrano i posti piu' usati (l'80% dei movimenti): poche mete lontane rimpicciolivano tutto
        const tot = d.basi.reduce((s, b) => s + b.p + b.a, 0); let somma = 0, n = 0;
        while (n < forme.length && (n < 3 || somma < .8 * tot)) { somma += d.basi[n].p + d.basi[n].a; n++; }
        if (forme.length) mappa.fitBounds(L.featureGroup(forme.slice(0, n)).getBounds().pad(0.15), {maxZoom: 8, animate: false});
    })();
    </script>
<?php endif; ?>
</body>
</html>
