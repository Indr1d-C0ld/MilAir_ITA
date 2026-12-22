<?php
// campo.php - Il campo osservato: chi arriva, chi parte, chi si addestra. I passaggi e le
// manovre li ricava il logger (classi Campo e Manovre). Senza campo.json la pagina non c'e'.
require_once __DIR__ . '/percorsi.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/watchlist_lib.php';
require_once __DIR__ . '/campo_lib.php';
require_once __DIR__ . '/ia_lib.php';
auth_bootstrap();
if (!($campo = campo_conf())) {
    http_response_code(404);
    exit(t('Pagina non trovata.'));
}

const CAMPO_PERIODI = [7, 30, 90, 0];    // giorni; 0 = sempre
const CAMPO_RIGHE = 100;                 // passaggi nell'elenco
const CAMPO_TRACCE = 150;                // tracce sulla cartina

$giorni = in_array((int)get_testo('giorni', '30'), CAMPO_PERIODI, true) ? (int)get_testo('giorni', '30') : 30;
$chi = in_array(get_testo('chi', 'mil'), ['mil', 'civ', 'tutti'], true) ? get_testo('chi', 'mil') : 'mil';
$fa = get_testo('fa');
if (!isset(campo_manovre()[$fa])) $fa = '';

$dati = campo_dati($campo, $giorni);
$classi = ['mil' => ['mil', 'int'], 'civ' => ['civ'], 'tutti' => ['mil', 'int', 'civ', 'gen']][$chi];
$passaggi = array_values(array_filter($dati['passaggi'], fn($p) => in_array($p['classe'], $classi, true)));

$ora = fn(int $t, string $f = 'd/m/Y H:i') => (new DateTime('@' . $t))->setTimezone(new DateTimeZone('Europe/Rome'))->format($f);
$velivoli = $giorniVivi = $quante = $piste = [];
foreach ($passaggi as $p) {
    $velivoli[$p['hex']] = $giorniVivi[$ora((int)$p['vic_t'], 'Ymd')] = 1;
    if ($p['pista']) $piste[$p['pista']] = ($piste[$p['pista']] ?? 0) + 1;
    foreach ($p['manovre'] as $m) {
        $k = $m['certo'] ? 'c' : 'p';
        $quante[$m['tipo']][$k] = ($quante[$m['tipo']][$k] ?? 0) + 1;
    }
}
arsort($piste);
$griglia = array_fill(1, 7, array_fill(0, 24, 0));
$privati = 0;
foreach ($dati['ore'] as [$q, $classe, , $n]) {
    if ($classe === 'gen') $privati += $n;
    if (in_array($classe, $classi, true)) $griglia[(int)$ora($q, 'N')][(int)$ora($q, 'G')] += $n;
}
$maxOra = max(1, ...array_map('max', $griglia));
$abituali = $chi === 'civ' ? [] : campo_abituali($campo, $giorni, $dati['passaggi']);
$elenco = $fa === '' ? $passaggi : array_values(array_filter($passaggi, fn($p) => in_array($fa, array_column($p['manovre'], 'tipo'), true)));

$vivo = campo_vivo($campo['icao']);
$meteo = $vivo['meteo'] && time() - (int)$vivo['meteo'][0] < 7200 ? $vivo['meteo'] : null;
$piu = campo_correzione($meteo);
$k = cos(deg2rad($campo['lat']));
$adesso = [];
foreach ($vivo['vivi'] as $v) {
    $p = end($v['p']);
    if (!$p || time() - (int)$v['u'] > 180) continue;
    $adesso[] = ['v' => $v, 'nm' => hypot(($p[1] - $campo['lat']) * 60, ($p[2] - $campo['lon']) * 60 * $k), 'ft' => $p[3] === null ? null : $p[3] + $piu, 'gs' => $p[4]];
}
usort($adesso, fn($a, $b) => $a['nm'] <=> $b['nm']);

$e = fn($s) => htmlspecialchars((string)$s);
$link = fn(array $cambia) => 'campo.php?' . http_build_query(array_filter(array_merge(['chi' => $chi, 'giorni' => $giorni, 'fa' => $fa], $cambia), fn($v) => $v !== ''));
$tipi = campo_tipi();
$manovre = campo_manovre();
$nomeDi = fn(array $p) => ($p['callsign'] ?? null) ?: (hex_condiviso($p['hex']) ? strtoupper($p['hex']) : (($p['reg'] ?? null) ?: strtoupper($p['hex'])));
$quota = fn($ft) => $ft === null ? '—' : milair_nf(max(0, (int)$ft)) . ' ft';
$colori = ['arrivo' => '#5cc8ff', 'partenza' => '#f2a33a', 'locale' => '#7ddc8a', 'toccata' => '#ff7ab6', 'basso' => '#d9c2ff', 'transito' => '#8a97a6'];
$perMappa = ['campo' => [$campo['lat'], $campo['lon']], 'raggio' => CAMPO_RAGGIO_NM * 1852, 'piste' => array_map(fn($p) => ['nome' => (string)($p['nome'] ?? ''), 'a' => $p['a'], 'b' => $p['b']], $campo['piste']), 'tracce' => []];
foreach (array_slice($elenco, 0, CAMPO_TRACCE) as $p) if (count($p['punti']) > 1)
    $perMappa['tracce'][] = ['p' => array_map(fn($x) => [$x[1], $x[2]], $p['punti']), 'c' => $colori[$p['tipo']] ?? '#8a97a6',
        'n' => $nomeDi($p) . ' · ' . $ora((int)$p['vic_t'], 'd/m H:i') . ' · ' . ($tipi[$p['tipo']][1] ?? $p['tipo'])];
$giorniNome = [1 => t('lun'), t('mar'), t('mer'), t('gio'), t('ven'), t('sab'), t('dom')];
?>
<!DOCTYPE html>
<html lang="<?= milair_lingua() ?>">
<head>
    <meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $e($campo['nome']) ?> – MILAIR ITA</title>
    <link rel="stylesheet" href="leaflet/leaflet.css" />
    <link rel="stylesheet" href="style.css">
    <script src="leaflet/leaflet.js"></script>
    <style>
        .campo-filtri { display: flex; flex-wrap: wrap; gap: 8px 14px; align-items: center; margin: 14px 0; }
        .campo-filtri .gruppo { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; }
        .campo-filtri .btn.attivo { border-color: var(--ambra) !important; color: var(--ambra) !important; }
        .campo-numeri { display: flex; flex-wrap: wrap; gap: 12px; margin: 0 0 16px; }
        .campo-numeri div { border: 1px solid var(--bordo); border-radius: 6px; padding: 9px 14px; min-width: 110px; background: var(--pannello); }
        .campo-numeri b { display: block; font: 700 20px/1.2 var(--mono); }
        .campo-numeri span { color: var(--tenue); font-size: 12px; }
        .riquadro { background: var(--pannello); border: 1px solid var(--bordo); border-radius: 6px; padding: 14px 16px; min-width: 0; margin-bottom: 18px; }
        .riquadro h3 { margin: 0 0 10px; font: 600 11.5px/1 var(--sans); letter-spacing: .1em; text-transform: uppercase; color: var(--tenue); }
        .riquadro table { width: 100%; }
        .campo-griglia { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 18px; align-items: start; }
        #mappaCampo { height: 480px; border-radius: 6px; }
        .legenda { display: flex; flex-wrap: wrap; gap: 4px 14px; margin: 10px 0 0; font-size: 12px; color: var(--tenue); }
        .legenda i { display: inline-block; width: 16px; height: 3px; border-radius: 2px; vertical-align: middle; margin-right: 5px; }
        .scorri { overflow-x: auto; }
        .vuoto-msg, .campo-nota { color: var(--tenue); font-size: 13px; }
        .campo-nota { max-width: 900px; margin: 0 0 14px; }
        .riquadro table.ritmo { width: 100%; min-width: 520px; table-layout: fixed; border-collapse: separate; border-spacing: 2px; }
        .ritmo th, .ritmo td { padding: 0; border: 0; height: 20px; text-align: center; font: 11px/20px var(--mono); }
        .ritmo th { color: var(--tenue); background: none; position: static; }
        .ritmo th:first-child { width: 34px; text-align: left; }
        .ritmo td { border-radius: 2px; }
        .manovra { display: block; font-size: 13px; }
        @media (max-width: 900px) { .campo-griglia { grid-template-columns: minmax(0, 1fr); gap: 0; } #mappaCampo { height: 340px; } }
        @media (max-width: 700px) {
            .tab-manovre tr { display: grid; grid-template-columns: minmax(0, 1fr) 62px 86px; }
            .tab-manovre th:nth-child(4) { display: none; }
            .tab-manovre td:nth-child(4) { grid-column: 1 / -1; padding-top: 0; }
            .tab-manovre tbody td:not(:nth-child(4)) { border-bottom: 0; }
        }
    </style>
</head>
<body>
    <?php render_nav('campo.php'); ?>

    <h2>🛩️ <?= $e($campo['nome']) ?> <small class="vuoto-msg"><?= $e($campo['icao']) ?></small></h2>
    <p class="campo-nota"><?= t('Chi passa entro %d miglia dal campo e sotto i %s piedi: arrivi, partenze, circuiti e addestramento, ricavati dalla traccia. Si vede solo chi trasmette la posizione: un campo silenzioso qui non è un campo fermo.', CAMPO_RAGGIO_NM, milair_nf(CAMPO_QUOTA_FT)) ?></p>

    <div class="riquadro">
        <h3><?= t('Adesso') ?></h3>
        <?php if ($meteo): ?><p class="vuoto-msg" style="margin:0 0 8px">METAR <?= $e($ora((int)$meteo[0], 'H:i')) ?> · QNH <?= (int)round($meteo[1]) ?> hPa<?php if ($meteo[3] !== null): ?> · <?= t('vento') ?> <?= $meteo[2] !== null ? sprintf('%03d°', (int)$meteo[2]) : t('variabile') ?> <?= (int)$meteo[3] ?> kt<?php endif; ?></p><?php endif; ?>
        <?php if (!$adesso): ?><p class="vuoto-msg" style="margin:0"><?= t('Nessun contatto vicino al campo.') ?></p><?php else: ?>
        <div class="scorri"><table>
            <thead><tr><th><?= t('Contatto') ?></th><th><?= t('Modello') ?></th><th><?= t('Distanza') ?></th><th><?= t('Quota') ?></th><th><?= t('Velocità') ?></th></tr></thead>
            <tbody><?php foreach ($adesso as $a): ?>
                <tr><td><a href="scheda.php?hex=<?= $e($a['v']['hex']) ?>"><?= $e($nomeDi($a['v'])) ?></a></td><td><?= $e(($a['v']['model_t'] ?? '') ?: '—') ?></td>
                    <td><?= milair_nf($a['nm'], 1) ?> NM</td><td><?= $a['ft'] === null ? t('a terra') : $quota($a['ft'] - $campo['quota']) ?></td><td><?= $a['gs'] === null ? '—' : (int)$a['gs'] . ' kt' ?></td></tr>
            <?php endforeach; ?></tbody>
        </table></div>
        <?php endif; ?>
    </div>

    <div class="campo-filtri">
        <div class="gruppo">
            <?php foreach (['mil' => t('Militari e seguiti'), 'civ' => t('Compagnie ed enti'), 'tutti' => t('Tutti')] as $c => $n): ?>
                <a class="btn<?= $chi === $c ? ' attivo' : '' ?>" href="<?= $e($link(['chi' => $c])) ?>"><?= $n ?></a>
            <?php endforeach; ?>
        </div>
        <div class="gruppo">
            <?php foreach (CAMPO_PERIODI as $g): ?>
                <a class="btn<?= $giorni === $g ? ' attivo' : '' ?>" href="<?= $e($link(['giorni' => $g])) ?>"><?= $g ? t('%d giorni', $g) : t('Sempre') ?></a>
            <?php endforeach; ?>
        </div>
        <div class="gruppo"><?= ia_pulsante(['tipo' => 'campo', 'filtro' => $chi, 'giorni' => $giorni]) ?></div>
    </div>

    <div class="campo-numeri">
        <div><b><?= milair_nf(count($passaggi)) ?></b><span><?= t('passaggi') ?></span></div>
        <div><b><?= milair_nf(count($velivoli)) ?></b><span><?= t('velivoli') ?></span></div>
        <div><b><?= milair_nf(count($giorniVivi)) ?></b><span><?= t('giorni con attività') ?></span></div>
        <div><b><?= milair_nf(array_sum($quante['touch_and_go'] ?? [])) ?></b><span><?= t('touch and go') ?></span></div>
        <?php foreach (array_slice($piste, 0, 4, true) as $p => $n): ?><div><b><?= milair_nf($n) ?></b><span><?= t('su pista %s', $e($p)) ?></span></div><?php endforeach; ?>
        <?php if ($chi !== 'mil'): ?><div><b><?= milair_nf($privati) ?></b><span><?= t('passaggi di privati, solo contati') ?></span></div><?php endif; ?>
    </div>
    <?php if ($dati['dal']): ?><p class="campo-nota"><?= t('Militari e velivoli seguiti dal %s, civili dal %s. Dei voli privati si tiene soltanto il numero, mai chi fossero.', $ora($dati['dal'], 'd/m/Y'), $ora($dati['civili_dal'], 'd/m/Y')) ?></p><?php endif; ?>

<?php if ($perMappa['tracce']): ?>
    <div class="riquadro">
        <h3><?= t('Tracce sul campo') ?></h3><div id="mappaCampo"></div>
        <div class="legenda"><?php foreach ($tipi as $c => [, $n]): ?><span><i style="background:<?= $colori[$c] ?>"></i><?= $e($n) ?></span><?php endforeach; ?></div>
        <?php if (count($elenco) > CAMPO_TRACCE): ?><p class="vuoto-msg" style="margin:10px 0 0"><?= t('Disegnate le %d più recenti.', CAMPO_TRACCE) ?></p><?php endif; ?>
    </div>
<?php endif; ?>

    <div class="riquadro">
        <h3><?= t('Manovre riconosciute') ?></h3>
        <div class="scorri"><table class="tab-manovre">
            <thead><tr><th><?= t('Manovra') ?></th><th><?= t('Certe') ?></th><th><?= t('Probabili') ?></th><th><?= t('Come si riconosce') ?></th></tr></thead>
            <tbody><?php foreach ($manovre as $c => [$n, $come]): $q = $quante[$c] ?? []; ?>
                <tr><td><?php if ($q): ?><a href="<?= $e($link(['fa' => $c])) ?>#passaggi"><?= $e($n) ?></a><?php else: ?><?= $e($n) ?><?php endif; ?></td><td><?= (int)($q['c'] ?? 0) ?></td><td><?= (int)($q['p'] ?? 0) ?></td><td class="vuoto-msg"><?= $e($come) ?></td></tr>
            <?php endforeach; ?></tbody>
        </table></div>
        <p class="vuoto-msg" style="margin:10px 0 0"><?= t('Sono indizi ricavati dalla traccia, non dichiarazioni del pilota. Le quote sono corrette con la pressione del campo. Non si riconoscono autorotazioni, voli in formazione e aperture militari sulla pista: servirebbero punti più fitti.') ?></p>
    </div>

    <div class="campo-griglia">
        <div class="riquadro">
            <h3><?= t('Quando si vola') ?></h3>
            <div class="scorri"><table class="ritmo">
                <thead><tr><th></th><?php for ($h = 0; $h < 24; $h++): ?><th><?= $h % 3 ? '' : $h ?></th><?php endfor; ?></tr></thead>
                <tbody><?php foreach ($griglia as $g => $riga): ?>
                    <tr><th><?= $e($giorniNome[$g]) ?></th><?php foreach ($riga as $h => $n): ?><td title="<?= $e($giorniNome[$g]) ?> <?= sprintf('%02d:00', $h) ?> · <?= $n ?>" style="background:<?= $n ? 'rgba(242,163,58,' . round(.2 + .8 * $n / $maxOra, 2) . ')' : 'rgba(128,140,150,.12)' ?>;color:<?= $n / $maxOra > .45 ? '#14181d' : 'inherit' ?>"><?= $n ?: '' ?></td><?php endforeach; ?></tr>
                <?php endforeach; ?></tbody>
            </table></div>
            <p class="vuoto-msg" style="margin:10px 0 0"><?= t('Passaggi per giorno della settimana e ora italiana.') ?></p>
        </div>
<?php if ($abituali): ?>
        <div class="riquadro">
            <h3><?= t('Velivoli abituali') ?></h3>
            <div class="scorri"><table>
                <thead><tr><th><?= t('Velivolo') ?></th><th><?= t('Modello') ?></th><th><?= t('Giorni') ?></th><th><?= t('Ultima volta') ?></th></tr></thead>
                <tbody><?php foreach (array_slice($abituali, 0, 8, true) as $hex => $a): $hex = (string)$hex; ?>
                    <tr><td><a href="scheda.php?hex=<?= $e($hex) ?>"><?= $e($a['reg'] ?: strtoupper($hex)) ?></a><?= $a['callsign'] ? ' <span class="vuoto-msg">' . $e($a['callsign']) . '</span>' : '' ?></td>
                        <td><?= $e($a['model_t'] ?: '—') ?></td><td><?= (int)$a['giorni'] ?></td><td><?= $e($ora((int)$a['ultimo'], 'd/m/Y')) ?></td></tr>
                <?php endforeach; ?></tbody>
            </table></div>
            <p class="vuoto-msg" style="margin:10px 0 0"><?= t('Giorni diversi in cui è stato visto basso sul campo, nel periodo scelto.') ?></p>
        </div>
<?php endif; ?>
    </div>

    <div class="riquadro" id="passaggi">
        <h3><?= $fa === '' ? t('Ultimi passaggi') : $e($manovre[$fa][0]) ?></h3>
        <?php if ($fa !== ''): ?><p><a class="btn" href="<?= $e($link(['fa' => ''])) ?>">← <?= t('Tutti i passaggi') ?></a></p><?php endif; ?>
        <?php if (!$elenco): ?><p class="vuoto-msg"><?= t('Nessun passaggio con questi filtri.') ?></p><?php else: ?>
        <div class="scorri"><table>
            <thead><tr><th><?= t('Quando') ?></th><th><?= t('Contatto') ?></th><th><?= t('Modello') ?></th><th><?= t('Che cosa') ?></th><th><?= t('Più vicino') ?></th><th><?= t('Quota minima') ?></th><th><?= t('Manovre') ?></th><th><?= t('Scheda tecnica') ?></th></tr></thead>
            <tbody><?php foreach (array_slice($elenco, 0, CAMPO_RIGHE) as $p): $nome = $nomeDi($p); $condiviso = hex_condiviso($p['hex']); ?>
                <tr><td><?= $e($ora((int)$p['vic_t'])) ?></td>
                    <td><a href="scheda.php?hex=<?= $e($p['hex']) ?>"><?= $e($nome) ?></a> <span class="vuoto-msg"><?= !$condiviso && $p['reg'] && $p['reg'] !== $nome ? $e($p['reg']) : '' ?><?= $p['interest'] ? ' ◆ ' . $e(watchlist_etichetta($p['interest'])) : '' ?></span></td>
                    <td><?= $e($condiviso ? '—' : ($p['model_t'] ?: '—')) ?></td>
                    <td><?= $tipi[$p['tipo']][0] ?? '' ?> <?= (int)$p['certo'] ? '' : '<span title="' . t('Probabile') . '" style="cursor:help">≈</span> ' ?><?= $e($tipi[$p['tipo']][1] ?? $p['tipo']) ?><?= $p['pista'] ? ' <span class="vuoto-msg">' . t('pista') . ' ' . $e($p['pista']) . '</span>' : '' ?></td>
                    <td><?= milair_nf((float)$p['vic_nm'], 1) ?> NM</td>
                    <td><?= $p['min_ft'] === null ? '—' : $quota($p['min_ft'] - $campo['quota']) ?><?= $p['qnh'] ? '' : ' <span title="' . t('Pressione del campo non disponibile: quota non corretta') . '" style="cursor:help">*</span>' ?></td>
                    <td><?php foreach ($p['manovre'] as $m): ?><span class="manovra"><?= $m['certo'] ? '' : '≈ ' ?><?= $e(campo_manovra_testo($m)) ?> <span class="vuoto-msg"><?= $e($ora((int)$m['t'], 'H:i')) ?></span></span><?php endforeach; ?></td>
                    <td><a href="campo_scheda.php?<?= $e(http_build_query(['v' => $p['hex'] . '-' . $p['inizio'], 'l' => milair_lingua()])) ?>" target="_blank" title="<?= t('Cartina, telemetria e profilo del passaggio, in un\'immagine') ?>">🖼 <?= t('apri') ?></a></td></tr>
            <?php endforeach; ?></tbody>
        </table></div>
        <?php if (count($elenco) > CAMPO_RIGHE): ?><p class="vuoto-msg" style="margin:10px 0 0"><?= t('Mostrati i %d più recenti.', CAMPO_RIGHE) ?></p><?php endif; ?>
        <?php endif; ?>
    </div>

<?php if ($perMappa['tracce']): ?>
    <script>
    (function () {
        const d = <?= json_script($perMappa) ?>;
        const mappa = L.map('mappaCampo', {scrollWheelZoom: false}).setView(d.campo, 11);
        L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/Canvas/World_Dark_Gray_Base/MapServer/tile/{z}/{y}/{x}', {
            attribution: 'Tiles &copy; Esri &mdash; Esri, HERE, Garmin, OpenStreetMap', maxZoom: 16
        }).addTo(mappa);
        L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/Canvas/World_Dark_Gray_Reference/MapServer/tile/{z}/{y}/{x}', {maxZoom: 16}).addTo(mappa);
        mappa.on('click', () => mappa.scrollWheelZoom.enable());
        const cerchio = L.circle(d.campo, {radius: d.raggio, color: '#8a97a6', weight: 1, dashArray: '4 5', fill: false, interactive: false}).addTo(mappa);
        let scelta = null;
        d.tracce.reverse().forEach(x => {
            const t = document.createElement('div'); t.textContent = x.n;
            const l = L.polyline(x.p, {color: x.c, weight: 1.8, opacity: .6}).bindTooltip(t, {sticky: true}).addTo(mappa);
            l.on('click', ev => { L.DomEvent.stop(ev); if (scelta) scelta.setStyle({weight: 1.8, opacity: .6}); scelta = l; l.setStyle({weight: 4, opacity: 1}).bringToFront(); });
        });
        d.piste.forEach(p => { const t = document.createElement('div'); t.textContent = p.nome; L.polyline([p.a, p.b], {color: '#fff', weight: 5}).bindTooltip(t).addTo(mappa); });
        mappa.fitBounds(cerchio.getBounds().pad(.1), {animate: false});
    })();
    </script>
<?php endif; ?>
</body>
</html>
