<?php
// anomalie.php - I comportamenti insoliti riconosciuti da alert_scan.php (anomalie_lib.php).
// Riservata: prima di mostrarle ad altri le valuta un analista.
require_once __DIR__ . '/percorsi.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/geo_lib.php';
require_once __DIR__ . '/anomalie_lib.php';
require_once __DIR__ . '/ia_lib.php';
auth_bootstrap();
require_role('collaboratore');

const ANOMALIE_PERIODI = [7, 30, 90, 0];
const ANOMALIE_RIGHE = 300;

$tipo = isset(ANOMALIE_TIPI[get_testo('tipo')]) ? get_testo('tipo') : '';
$giorni = in_array((int)get_testo('giorni', '30'), ANOMALIE_PERIODI, true) ? (int)get_testo('giorni', '30') : 30;
$auth = get_auth_db();
$righe = [];
$conta = [];
if (anomalie_disponibili($auth)) {
    $da = $giorni ? gmdate('Y-m-d H:i:s', time() - $giorni * 86400) : '';
    $st = $auth->prepare('SELECT tipo, COUNT(*) AS n FROM anomalie WHERE rilevata_utc >= :da GROUP BY tipo');
    $st->bindValue(':da', $da);
    $r = $st->execute();
    while ($x = $r->fetchArray(SQLITE3_ASSOC)) $conta[$x['tipo']] = (int)$x['n'];
    $st = $auth->prepare('SELECT * FROM anomalie WHERE rilevata_utc >= :da' . ($tipo !== '' ? ' AND tipo = :t' : '') . ' ORDER BY rilevata_utc DESC, id DESC LIMIT ' . (ANOMALIE_RIGHE + 1));
    $st->bindValue(':da', $da);
    if ($tipo !== '') $st->bindValue(':t', $tipo);
    $r = $st->execute();
    while ($x = $r->fetchArray(SQLITE3_ASSOC)) $righe[] = $x;
}
$troppe = count($righe) > ANOMALIE_RIGHE;
if ($troppe) array_pop($righe);
$db = new SQLite3(EVENTS_DB_PATH, SQLITE3_OPEN_READONLY);
$db->busyTimeout(5000);
vista_corretta($db, 'aircraft');
$sa = $db->prepare('SELECT a.reg, a.model_t, r.rarity FROM aircraft a LEFT JOIN rarity_cache r ON r.hex = a.hex WHERE a.hex = :h');

$e = fn($s) => htmlspecialchars((string)$s);
$link = fn(array $c) => 'anomalie.php?' . http_build_query(array_filter(array_merge(['tipo' => $tipo, 'giorni' => $giorni], $c), fn($v) => $v !== ''));
?>
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Anomalie – MILAIR ITA</title>
    <link rel="stylesheet" href="style.css">
    <style>
        .anomalie-filtri { display: flex; flex-wrap: wrap; gap: 8px 14px; margin: 14px 0; }
        .anomalie-filtri div { display: flex; flex-wrap: wrap; gap: 6px; }
        .anomalie-filtri .btn.attivo { border-color: var(--ambra) !important; color: var(--ambra) !important; }
        .scorri { overflow-x: auto; }
        .nota-pagina, .muto { color: var(--tenue); font-size: 13px; }
        .nota-pagina { max-width: 900px; }
        td.motivo { min-width: 260px; white-space: normal; }
    </style>
</head>
<body>
    <?php render_nav('anomalie.php'); ?>
    <h2>🔎 Anomalie</h2>
    <p class="nota-pagina">Velivoli che fanno qualcosa di diverso dalle loro abitudini, ognuno confrontato solo con la propria storia. Sono indizi da valutare: un nominativo nuovo può coprire un volo particolare o essere un semplice cambio di missione. Gli indirizzi condivisi come 000001 restano fuori, perché li usano velivoli diversi. Questa pagina è riservata, e le anomalie non vanno nel canale pubblico.</p>

    <div class="anomalie-filtri">
        <div>
            <a class="btn<?= $tipo === '' ? ' attivo' : '' ?>" href="<?= $e($link(['tipo' => ''])) ?>">Tutte (<?= array_sum($conta) ?>)</a>
            <?php foreach (ANOMALIE_TIPI as $k => $n): ?><a class="btn<?= $tipo === $k ? ' attivo' : '' ?>" href="<?= $e($link(['tipo' => $k])) ?>"><?= $e($n) ?> (<?= $conta[$k] ?? 0 ?>)</a><?php endforeach; ?>
        </div>
        <div>
            <?php foreach (ANOMALIE_PERIODI as $g): ?><a class="btn<?= $giorni === $g ? ' attivo' : '' ?>" href="<?= $e($link(['giorni' => $g])) ?>"><?= $g ? "$g giorni" : 'Sempre' ?></a><?php endforeach; ?>
        </div>
        <div><?= ia_pulsante(['tipo' => 'anomalie', 'filtro' => $tipo, 'giorni' => $giorni]) ?></div>
    </div>

<?php if (!$righe): ?>
    <p class="muto">Nessuna anomalia con questi filtri.</p>
<?php else: ?>
    <div class="scorri"><table>
        <thead><tr><th>Quando</th><th>Anomalia</th><th>Contatto</th><th>Modello</th><th>Rarità</th><th>Perché</th></tr></thead>
        <tbody>
        <?php foreach ($righe as $x):
            $a = [];
            if ($x['hex']) { $sa->bindValue(':h', $x['hex']); $a = $sa->execute()->fetchArray(SQLITE3_ASSOC) ?: []; } ?>
            <tr>
                <td><?= $e(format_date_it($x['rilevata_utc'])) ?></td>
                <td><?= $e(ANOMALIE_TIPI[$x['tipo']] ?? $x['tipo']) ?></td>
                <td><?php if ($x['hex']): ?><a href="scheda.php?hex=<?= $e($x['hex']) ?>"><?= $e($x['callsign'] ?: (($a['reg'] ?? '') ?: strtoupper($x['hex']))) ?></a>
                    <span class="muto"><?= $e(strtoupper($x['hex'])) ?><?= !empty($a['reg']) ? ' · ' . $e($a['reg']) : '' ?></span>
                    <?php else: ?><a href="index.php?<?= $e(http_build_query(['operator' => $x['operatore']])) ?>"><?= $e($x['operatore']) ?></a><?php endif; ?></td>
                <td><?= $e(($a['model_t'] ?? '') ?: '—') ?></td>
                <td><?= $e(($a['rarity'] ?? '') ?: '—') ?></td>
                <td class="motivo"><?= $e($x['motivo']) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php if ($troppe): ?><p class="muto">Mostrate le <?= ANOMALIE_RIGHE ?> più recenti: scegli un tipo o un periodo più breve.</p><?php endif; ?>
<?php endif; ?>
</body>
</html>
