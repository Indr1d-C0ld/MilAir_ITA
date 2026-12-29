<?php
require_once __DIR__ . '/percorsi.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/stats_lib.php';
auth_bootstrap();

$dbPath = EVENTS_DB_PATH;
function st_bar($v, $max, $w = 90) {
    $px = $max > 0 ? max(2, (int) round($w * $v / $max)) : 2;
    return '<span class="bar" style="width:' . $px . 'px"></span>';
}
// ---------------------------------------------------------------------------

try {
    $db = new SQLite3($dbPath, SQLITE3_OPEN_READONLY);
    $db->enableExceptions(true);
    $db->busyTimeout(5000);

    extract(stats_dati($db, $_GET['tipo'] ?? 'mil'));
} catch (Exception $e) {
    http_response_code(500);
    error_log('stats.php: ' . $e->getMessage());
    echo "Errore nel caricamento delle statistiche. Riprova tra qualche minuto.";
    exit;
}
?>
<!DOCTYPE html>
<html lang="<?= milair_lingua() ?>">
<head>
    <meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= t('Statistiche MILAIR ITA') ?></title>
    <link rel="stylesheet" href="style.css">
    <script src="vendor/chart.umd.js?v=4.4.4"></script>
    <style>
        canvas { max-width: 600px; margin: 0 auto 20px; display: block; }
        .op-logo { height: 15px; width: auto; vertical-align: middle; margin-right: 4px; }
        .flag-icon { height: 14px; width: auto; vertical-align: middle; margin-right: 4px; }
        .stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 16px; align-items: start; margin-bottom: 30px; }
        .stats-card { border: 1px solid #dee2e6; border-radius: 8px; padding: 12px 14px; overflow-x: auto; background: #fff; }
        .stats-card h3 { margin: 0 0 8px; font-size: 1rem; }
        .stats-card table { font-size: 0.86rem; width: 100%; }
        .stats-card th, .stats-card td { padding: 4px 6px; white-space: nowrap; }
        .stats-card td:first-child { white-space: normal; }
        .stats-card td .bar { max-width: 90px; }
        .bar { background: #007bff; height: 10px; border-radius: 3px; display: inline-block; vertical-align: middle; max-width: 100%; }
        .muted { color: #6c757d; font-size: 0.9em; }
        .stats-summary {
            display: flex;
            flex-wrap: wrap;
            gap: 15px;
            margin-bottom: 30px;
        }
        .stat-card {
            background: #f8f9fa;
            border: 1px solid #dee2e6;
            border-radius: 8px;
            padding: 15px 20px;
            min-width: 150px;
        }
        .stat-card .stat-value {
            font-size: 1.8em;
            font-weight: bold;
            color: #007bff;
        }
        .stat-card .stat-label {
            font-size: 0.9em;
            color: #495057;
        }
        .record-cards {
            display: flex;
            flex-wrap: wrap;
            gap: 15px;
            margin-bottom: 30px;
        }
        .record-card {
            background: #fff8e6;
            border: 1px solid #ffe4a3;
            border-radius: 8px;
            padding: 15px 20px;
            min-width: 200px;
        }
        .record-card .record-icon {
            font-size: 1.4em;
        }
        .record-card .record-value {
            font-size: 1.5em;
            font-weight: bold;
            color: #b8860b;
        }
        .record-card .record-label {
            font-size: 0.85em;
            color: #495057;
            margin-bottom: 4px;
        }
        .record-card .record-detail {
            font-size: 0.85em;
            color: #6c757d;
        }
        .record-card .record-detail a {
            color: #007bff;
            text-decoration: none;
        }
        .record-card .record-detail a:hover {
            text-decoration: underline;
        }
        .heatmap-wrap {
            overflow-x: auto;
            margin-bottom: 30px;
        }
        table.heatmap {
            border-collapse: collapse;
            font-size: 0.8em;
            white-space: nowrap;
        }
        table.heatmap th, table.heatmap td {
            padding: 3px 5px;
            text-align: center;
            border: 1px solid #f1f1f1;
        }
        table.heatmap th {
            background: #f8f9fa;
            font-weight: normal;
            color: #495057;
        }
        table.heatmap td.hm-cell {
            color: #212529;
        }
        .squawk-alert-banner {
            padding: 12px 15px;
            border-radius: 6px;
            margin-bottom: 20px;
            font-weight: bold;
        }
        .squawk-alert-banner.has-emergency {
            background: #f8d7da;
            color: #721c24;
            border: 1px solid #f5c6cb;
        }
        .squawk-alert-banner.no-emergency {
            background: #d4edda;
            color: #155724;
            border: 1px solid #c3e6cb;
        }
        .squawk-alert-banner ul {
            margin: 8px 0 0;
            padding-left: 20px;
            font-weight: normal;
        }
        .squawk-alert-banner a {
            color: inherit;
            font-weight: bold;
        }
    </style>
</head>
<body>
    <?php render_nav('stats.php'); ?>
    <h2><?= t('📊 Statistiche e Grafici') ?></h2>
    <?php if (!empty($haInteresse)): ?>
    <p class="quick-buttons">
        <a class="btn" href="stats.php"<?= $tipo === 'mil' ? ' style="border-color:var(--ambra)!important;color:var(--ambra)!important"' : '' ?>><?= t('Militari') ?></a>
        <a class="btn" href="stats.php?tipo=int"<?= $tipo === 'int' ? ' style="border-color:var(--ambra)!important;color:var(--ambra)!important"' : '' ?>><?= t('◆ D\'interesse') ?></a>
        <a class="btn" href="stats.php?tipo="<?= $tipo === '' ? ' style="border-color:var(--ambra)!important;color:var(--ambra)!important"' : '' ?>><?= t('Tutti') ?></a>
    </p>
    <?php endif; ?>

    <!-- Dettagli database -->
    <div class="stats-summary">
        <div class="stat-card">
            <div class="stat-value"><?= htmlspecialchars($dbSize) ?></div>
            <div class="stat-label"><?= t('Dimensione DB') ?></div>
        </div>
        <div class="stat-card">
            <div class="stat-value"><?= milair_nf($numEvents) ?></div>
            <div class="stat-label"><?= t('Eventi registrati') ?></div>
        </div>
        <div class="stat-card">
            <div class="stat-value"><?= milair_nf($numAircraft) ?></div>
            <div class="stat-label"><?= t('Aeromobili (hex unici)') ?></div>
        </div>
        <div class="stat-card">
            <div class="stat-value"><?= milair_nf($numIdentities) ?></div>
            <div class="stat-label"><?= t('Identità (hex+callsign+reg)') ?></div>
        </div>
        <div class="stat-card">
            <div class="stat-value"><?= milair_nf($numActiveDays) ?></div>
            <div class="stat-label"><?= t('Giorni di attività') ?></div>
        </div>
        <div class="stat-card">
            <div class="stat-value"><?= milair_nf($numNotes) ?></div>
            <div class="stat-label"><?= t('Note annotate') ?></div>
        </div>
    </div>

    <h3><?= t('🏆 Record e Primati') ?></h3>
    <div class="record-cards">
        <?php if ($recordAlt): ?>
        <div class="record-card">
            <div class="record-label"><?= t('🚀 Quota massima registrata') ?></div>
            <div class="record-value"><?= milair_nf((int)$recordAlt['alt_ft']) ?> ft</div>
            <div class="record-detail">
                <a href="index.php?hex=<?= urlencode($recordAlt['hex']) ?>"><?= htmlspecialchars($recordAlt['callsign'] ?: $recordAlt['hex']) ?></a>
                <?= $recordAlt['model_t'] ? ' · ' . htmlspecialchars($recordAlt['model_t']) : '' ?>
            </div>
        </div>
        <?php endif; ?>
        <?php if ($recordSpeed): ?>
        <div class="record-card">
            <div class="record-label"><?= t('⚡ Velocità massima registrata') ?></div>
            <div class="record-value"><?= milair_nf((float)$recordSpeed['gs_kt'], 1) ?> kt</div>
            <div class="record-detail">
                <a href="index.php?hex=<?= urlencode($recordSpeed['hex']) ?>"><?= htmlspecialchars($recordSpeed['callsign'] ?: $recordSpeed['hex']) ?></a>
                <?= $recordSpeed['model_t'] ? ' · ' . htmlspecialchars($recordSpeed['model_t']) : '' ?>
            </div>
        </div>
        <?php endif; ?>
        <?php if ($recordStreak && $recordStreak['max_consecutive_days'] > 0): ?>
        <div class="record-card">
            <div class="record-label"><?= t('🔥 Streak di giorni consecutivi più lunga') ?></div>
            <div class="record-value"><?= milair_nf($recordStreak['max_consecutive_days']) ?> <?= t('giorni') ?></div>
            <div class="record-detail">
                <a href="index.php?hex=<?= urlencode($recordStreak['hex']) ?>"><?= htmlspecialchars($recordStreak['callsign'] ?: $recordStreak['hex']) ?></a>
                <?= $recordStreak['model_t'] ? ' · ' . htmlspecialchars($recordStreak['model_t']) : '' ?>
            </div>
        </div>
        <?php endif; ?>
        <?php if ($recordConsistency && $recordConsistency['seen_count'] > 0): ?>
        <div class="record-card">
            <div class="record-label"><?= t('📅 Aeromobile più costante (totale giorni visti)') ?></div>
            <div class="record-value"><?= milair_nf($recordConsistency['seen_count']) ?> <?= t('giorni') ?></div>
            <div class="record-detail">
                <a href="index.php?hex=<?= urlencode($recordConsistency['hex']) ?>"><?= htmlspecialchars($recordConsistency['callsign'] ?: $recordConsistency['hex']) ?></a>
                <?= $recordConsistency['model_t'] ? ' · ' . htmlspecialchars($recordConsistency['model_t']) : '' ?>
            </div>
        </div>
        <?php endif; ?>
        <?php if ($busiestDay): ?>
        <div class="record-card">
            <div class="record-label"><?= t('📈 Giorno più intenso') ?></div>
            <div class="record-value"><?= milair_nf($busiestDay['cnt']) ?> <?= t('eventi') ?></div>
            <div class="record-detail"><?= htmlspecialchars(date('d/m/Y', strtotime($busiestDay['day']))) ?></div>
        </div>
        <?php endif; ?>
    </div>

    <h3><?= t('Contatti distinti al giorno (ultimi 30 giorni)') ?></h3>
    <canvas id="dailyChart" width="600" height="180"></canvas>

    <h3><?= t('🕐 Attività per ora del giorno e giorno della settimana (ora italiana)') ?></h3>
    <div class="heatmap-wrap">
        <table class="heatmap">
            <thead>
                <tr>
                    <th></th>
                    <?php for ($h = 0; $h < 24; $h++): ?>
                        <th><?= sprintf('%02d', $h) ?></th>
                    <?php endfor; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($heatmapDayNames as $dowIndex => $dayName): ?>
                    <tr>
                        <th><?= htmlspecialchars($dayName) ?></th>
                        <?php for ($h = 0; $h < 24; $h++):
                            $cnt = $heatmapMatrix[$dowIndex][$h];
                            $ratio = $heatmapMax > 0 ? $cnt / $heatmapMax : 0;
                            $bg = $cnt > 0 ? sprintf('rgba(75, 192, 192, %.2f)', 0.15 + $ratio * 0.85) : 'transparent';
                        ?>
                            <td class="hm-cell" style="background: <?= $bg ?>;" title="<?= htmlspecialchars($dayName) ?> <?= sprintf('%02d:00', $h) ?> – <?= t('%d eventi', $cnt) ?>"><?= $cnt > 0 ? $cnt : '' ?></td>
                        <?php endfor; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <h2><?= t('🎖️ Classifiche') ?></h2>
    <div class="stats-grid">
        <div class="stats-card">
            <h3><?= t('Forze Aeree / Compagnie') ?></h3>
            <table>
                <?php $opMax = $topOperators ? max($topOperators) : 0; ?>
                <?php foreach ($topOperators as $op => $cnt): $logo = getOperatorLogo($op); ?>
                    <tr>
                        <td>
                            <a href="index.php?operator=<?= urlencode($op) ?>" title="<?= t('Filtra per %s (sempre)', htmlspecialchars($op)) ?>">
                                <?php if ($logo): ?><img src="<?= htmlspecialchars($logo) ?>" class="op-logo" alt=""><?php endif; ?>
                                <?= htmlspecialchars($op) ?>
                            </a>
                        </td>
                        <td><?= milair_nf($cnt) ?></td>
                        <td><?= st_bar($cnt, $opMax) ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$topOperators): ?><tr><td colspan="3"><?= t('Nessun operatore identificabile dai callsign in archivio.') ?></td></tr><?php endif; ?>
            </table>
        </div>
        <div class="stats-card">
            <h3><?= t('Nazionalità') ?></h3>
            <table>
                <?php $ccMax = $countryValues ? max($countryValues) : 0; ?>
                <?php foreach ($countryCounts as $cc => $cnt): ?>
                    <tr>
                        <td><a href="index.php?country=<?= urlencode($cc) ?>" title="<?= t('Filtra per %s (sempre)', htmlspecialchars($cc)) ?>"><?= getFlagHtml($cc) ?> <?= htmlspecialchars($cc) ?></a></td>
                        <td><?= milair_nf($cnt) ?></td>
                        <td><?= st_bar($cnt, $ccMax) ?></td>
                    </tr>
                <?php endforeach; ?>
            </table>
        </div>
        <div class="stats-card">
            <h3><?= t('HEX più frequenti') ?></h3>
            <table>
                <?php $hxMax = $topHexes ? max(array_column($topHexes, 'cnt')) : 0; ?>
                <?php foreach ($topHexes as $r): ?>
                    <tr>
                        <td>
                            <a href="index.php?hex=<?= urlencode($r['hex']) ?>" title="<?= t('Filtra per %s (sempre)', htmlspecialchars($r['hex'])) ?>"><?= htmlspecialchars($r['hex']) ?></a>
                            <?php if (!empty($r['callsign'])): ?><span class="muted"> (<?= htmlspecialchars($r['callsign']) ?>)</span><?php endif; ?>
                        </td>
                        <td><?= milair_nf($r['cnt']) ?></td>
                        <td><?= st_bar($r['cnt'], $hxMax) ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$topHexes): ?><tr><td colspan="3"><?= t('Nessun dato.') ?></td></tr><?php endif; ?>
            </table>
        </div>
        <div class="stats-card">
            <h3><?= t('Callsign più frequenti') ?></h3>
            <table>
                <?php $csMax = $topCallsigns ? max(array_column($topCallsigns, 'cnt')) : 0; ?>
                <?php foreach ($topCallsigns as $r): ?>
                    <tr>
                        <td><a href="index.php?callsign=<?= urlencode($r['callsign']) ?>" title="<?= t('Filtra per %s (sempre)', htmlspecialchars($r['callsign'])) ?>"><?= htmlspecialchars($r['callsign']) ?></a></td>
                        <td><?= milair_nf($r['cnt']) ?></td>
                        <td><?= st_bar($r['cnt'], $csMax) ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$topCallsigns): ?><tr><td colspan="3"><?= t('Nessun dato.') ?></td></tr><?php endif; ?>
            </table>
        </div>
        <div class="stats-card">
            <h3><?= t('Registrazioni più frequenti') ?></h3>
            <table>
                <?php $rgMax = $topRegs ? max(array_column($topRegs, 'cnt')) : 0; ?>
                <?php foreach ($topRegs as $r): ?>
                    <tr>
                        <td><a href="index.php?reg=<?= urlencode($r['reg']) ?>" title="<?= t('Filtra per %s (sempre)', htmlspecialchars($r['reg'])) ?>"><?= htmlspecialchars($r['reg']) ?></a></td>
                        <td><?= milair_nf($r['cnt']) ?></td>
                        <td><?= st_bar($r['cnt'], $rgMax) ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$topRegs): ?><tr><td colspan="3"><?= t('Nessun dato.') ?></td></tr><?php endif; ?>
            </table>
        </div>
    </div>

    <h3><?= t('Distribuzione Altitudini') ?></h3>
    <canvas id="altChart" width="600" height="180"></canvas>

    <h3><?= t('Top 10 Modelli più avvistati') ?></h3>
    <canvas id="modelChart" width="600" height="250"></canvas>

    <h3><?= t('Distribuzione Rarità') ?></h3>
    <canvas id="rarityChart" width="400" height="250"></canvas>

    <h3><?= t('Velocità media per modello (Top 10)') ?></h3>
    <canvas id="speedChart" width="600" height="250"></canvas>

    <h3><?= t('Top 10 HEX più frequenti') ?></h3>
    <canvas id="hexChart" width="600" height="250"></canvas>

    <h3><?= t('Distribuzione per Nazionalità') ?></h3>
    <canvas id="countryChart" width="600" height="300"></canvas>

    <h3><?= t('📡 Codici Squawk') ?></h3>
    <?php if (!empty($emergencySquawks)): ?>
        <div class="squawk-alert-banner has-emergency">
            <?= t('⚠️ %d codice/i di emergenza (7500/7600/7700) registrato/i in archivio:', count($emergencySquawks)) ?>
            <ul>
                <?php foreach ($emergencySquawks as $es): ?>
                    <li>
                        <?= htmlspecialchars(format_date_it($es['first_seen_utc'])) ?> —
                        squawk <strong><?= htmlspecialchars($es['squawk']) ?></strong> —
                        <a href="index.php?hex=<?= urlencode($es['hex']) ?>"><?= htmlspecialchars($es['callsign'] ?: $es['hex']) ?></a>
                        <?= $es['model_t'] ? ' (' . htmlspecialchars($es['model_t']) . ')' : '' ?>
                        <?= ($es['alt_ft'] !== '' && $es['alt_ft'] !== null) ? ' — ' . milair_nf((int)$es['alt_ft']) . ' ft' : '' ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php else: ?>
        <div class="squawk-alert-banner no-emergency">
            <?= t('✅ Nessun codice di emergenza (7500/7600/7700) registrato in archivio.') ?>
        </div>
    <?php endif; ?>
    <canvas id="squawkChart" width="600" height="250"></canvas>

    <?= lingua_script(['Contatti distinti', 'Conteggio', 'Contatti (ultima quota rilevata)', 'Velocità media (kt)', 'Nodi', 'Numero eventi', 'Numero aeromobili']) ?>
    <script>
        // I colori del tema scuro (tema.css): assi, griglie, testo in monospaziato
        Chart.defaults.color = '#7f94a7';
        Chart.defaults.borderColor = 'rgba(44, 66, 85, .55)';
        Chart.defaults.font.family = '"JetBrains Mono", ui-monospace, monospace';
        Chart.defaults.font.size = 11;

        // Eventi giornalieri
        new Chart(document.getElementById('dailyChart'), {
            type: 'line',
            data: {
                labels: <?= json_script(array_column($dates, 'day')) ?>,
                datasets: [{
                    label: tr('Contatti distinti'),
                    data: <?= json_script(array_column($dates, 'cnt')) ?>,
                    borderColor: '#f2a33a',
                    backgroundColor: 'rgba(242, 163, 58, 0.14)',
                    fill: true,
                    tension: 0.2
                }]
            },
            options: {
                scales: {
                    y: { beginAtZero: true, title: { display: true, text: tr('Conteggio') } }
                }
            }
        });

        // Altitudini
        new Chart(document.getElementById('altChart'), {
            type: 'bar',
            data: {
                labels: ['0-10k', '10-20k', '20-30k', '30k+'],
                datasets: [{
                    label: tr('Contatti (ultima quota rilevata)'),
                    data: [<?= implode(',', $altBins) ?>],
                    backgroundColor: 'rgba(54, 162, 235, 0.6)'
                }]
            },
            options: {
                scales: {
                    y: { beginAtZero: true, title: { display: true, text: tr('Conteggio') } }
                }
            }
        });

        // Modelli
        new Chart(document.getElementById('modelChart'), {
            type: 'bar',
            data: {
                labels: <?= json_script(array_column($models, 'model_t')) ?>,
                datasets: [{
                    label: tr('Conteggio'),
                    data: <?= json_script(array_column($models, 'cnt')) ?>,
                    backgroundColor: 'rgba(255, 159, 64, 0.6)'
                }]
            },
            options: {
                indexAxis: 'y',
                scales: {
                    x: { beginAtZero: true, title: { display: true, text: tr('Conteggio') } }
                }
            }
        });

        // Rarità
        const rarityLabels = <?= json_script(array_column($rarity, 'rarity')) ?>;
        const rarityCounts = <?= json_script(array_column($rarity, 'cnt')) ?>;
        const rarityColors = {
            'Mythic': '#ff4d6d',
            'Legendary': '#ff9f1c',
            'Epic': '#b48cff',
            'Rare': '#5cc8ff',
            'Uncommon': '#3ddc97',
            'Common': '#9aa9b7'
        };
        new Chart(document.getElementById('rarityChart'), {
            type: 'pie',
            data: {
                labels: rarityLabels,
                datasets: [{
                    data: rarityCounts,
                    backgroundColor: rarityLabels.map(l => rarityColors[l] || '#999')
                }]
            }
        });

        // Velocità per modello
        new Chart(document.getElementById('speedChart'), {
            type: 'bar',
            data: {
                labels: <?= json_script(array_column($speedData, 'model_t')) ?>,
                datasets: [{
                    label: tr('Velocità media (kt)'),
                    data: <?= json_script(array_column($speedData, 'avg_speed')) ?>,
                    backgroundColor: 'rgba(75, 192, 192, 0.6)'
                }]
            },
            options: {
                scales: {
                    y: { beginAtZero: true, title: { display: true, text: tr('Nodi') } }
                }
            }
        });

        // HEX più frequenti
        new Chart(document.getElementById('hexChart'), {
            type: 'bar',
            data: {
                labels: <?= json_script(array_column($hexs, 'hex')) ?>,
                datasets: [{
                    label: tr('Numero eventi'),
                    data: <?= json_script(array_column($hexs, 'cnt')) ?>,
                    backgroundColor: 'rgba(153, 102, 255, 0.6)'
                }]
            },
            options: {
                indexAxis: 'y',
                scales: {
                    x: { beginAtZero: true, title: { display: true, text: tr('Numero eventi') } }
                }
            }
        });

        // Nazionalità
        new Chart(document.getElementById('countryChart'), {
            type: 'bar',
            data: {
                labels: <?= json_script($countryLabels) ?>,
                datasets: [{
                    label: tr('Numero aeromobili'),
                    data: <?= json_script($countryValues) ?>,
                    backgroundColor: 'rgba(255, 205, 86, 0.6)'
                }]
            },
            options: {
                indexAxis: 'y',
                scales: {
                    x: { beginAtZero: true, title: { display: true, text: tr('Numero aeromobili') } }
                }
            }
        });

        // Codici squawk
        new Chart(document.getElementById('squawkChart'), {
            type: 'bar',
            data: {
                labels: <?= json_script(array_column($squawkTop, 'squawk')) ?>,
                datasets: [{
                    label: tr('Numero eventi'),
                    data: <?= json_script(array_column($squawkTop, 'cnt')) ?>,
                    backgroundColor: 'rgba(220, 53, 69, 0.6)'
                }]
            },
            options: {
                indexAxis: 'y',
                scales: {
                    x: { beginAtZero: true, title: { display: true, text: tr('Numero eventi') } }
                }
            }
        });
    </script>
</body>
</html>
