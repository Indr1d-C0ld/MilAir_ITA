<?php
// scheda.php - La scheda di un contatto: tutto quello che l'archivio sa di un hex
// in una pagina sola (identità, immagini, numeri, tracce sulla cartina, nominativi
// usati, attività per ora e per giorno, ultime registrazioni, voli seguiti, note,
// alert). Prima queste cose erano sparse fra tabella, mappa, heatmap e alert.
//
// Sola lettura e pubblica come la tabella; gli alert si vedono solo dopo il login.
// Le modifiche (note, contrassegni, correzioni) restano nella tabella.
require_once __DIR__ . '/percorsi.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/geo_lib.php';
require_once __DIR__ . '/watchlist_lib.php';
require_once __DIR__ . '/ps_lib.php';
require_once __DIR__ . '/condividi_lib.php';
require_once __DIR__ . '/basi_lib.php';
require_once __DIR__ . '/anomalie_lib.php';
require_once __DIR__ . '/ia_lib.php';
auth_bootstrap();

const SCHEDA_TZ = 'Europe/Rome';
const SCHEDA_SQUAWK_EMERGENZA = [
    '7500' => 'Interferenza illecita (dirottamento)',
    '7600' => 'Guasto radio / perdita comunicazioni',
    '7700' => 'Emergenza generale',
];

$hex = strtolower(trim(get_testo('hex')));
if (!preg_match('/^[0-9a-f]{6}$/', $hex)) {
    http_response_code(400);
    $hex = '';
}

$db = new SQLite3(EVENTS_DB_PATH, SQLITE3_OPEN_READONLY);
$db->busyTimeout(5000);

/** Una riga, o null: le tabelle delle personalizzazioni nascono al primo uso. */
function scheda_riga(SQLite3 $db, string $sql, string $hex): ?array {
    $st = @$db->prepare($sql);
    if (!$st) return null;
    $st->bindValue(':hex', $hex);
    $r = @$st->execute();
    $riga = $r ? $r->fetchArray(SQLITE3_ASSOC) : false;
    return $riga ?: null;
}
/** Tutte le righe, o []. */
function scheda_righe(SQLite3 $db, string $sql, string $hex): array {
    $st = @$db->prepare($sql);
    if (!$st) return [];
    $st->bindValue(':hex', $hex);
    $r = @$st->execute();
    $out = [];
    while ($r && ($riga = $r->fetchArray(SQLITE3_ASSOC))) $out[] = $riga;
    return $out;
}
/** Epoch di una data del database ("2026-09-18 09:44:07 UTC"). */
function scheda_epoch(?string $utc): int {
    return $utc ? (strtotime(str_replace(' UTC', '', $utc) . ' UTC') ?: 0) : 0;
}
/** Data e ora italiane da un epoch. */
function scheda_data(int $t, string $formato = 'd/m/Y H:i'): string {
    if ($t <= 0) return '—';
    return (new DateTime('@' . $t))->setTimezone(new DateTimeZone(SCHEDA_TZ))->format($formato);
}
/** Immagine scaricata dagli script notturni, se c'e' (percorso web relativo). */
function scheda_immagine(string $cartella, string $nome, array $estensioni): ?string {
    $nome = preg_replace('/[^A-Za-z0-9_\-]/', '', strtoupper(trim($nome)));
    if ($nome === '') return null;
    foreach ($estensioni as $e) {
        $f = __DIR__ . "/$cartella/$nome.$e";
        if (is_file($f) && filesize($f) > 0) return "$cartella/$nome.$e?v=" . filemtime($f);   // la cache dura una settimana: cosi' un file cambiato si vede subito
    }
    return null;
}
function scheda_durata(int $secondi): string {
    $m = (int)round($secondi / 60);
    return $m < 60 ? $m . ' min' : intdiv($m, 60) . ' h ' . str_pad((string)($m % 60), 2, '0', STR_PAD_LEFT); // min e h valgono nelle due lingue
}

$colInteresse = interesse_disponibile($db) ? 'a.interest' : 'NULL';
$colPrua = colonna_disponibile($db, 'aircraft', 'track') ? 'a.track' : 'NULL';
$a = $hex === '' ? null : scheda_riga($db, "SELECT a.*, $colInteresse AS interest, $colPrua AS track, r.rarity, r.composite_score
        FROM aircraft a LEFT JOIN rarity_cache r ON r.hex = a.hex WHERE a.hex = :hex", $hex);

if ($a) {
    // Correzioni manuali dell'analista: valgono qui come in tabella
    $corr = scheda_riga($db, "SELECT reg, callsign, model_t FROM manual_overrides WHERE hex = :hex", $hex);
    $corretto = false;
    $piuIdentita = (int)(scheda_riga($db, "SELECT COUNT(*) AS n FROM aircraft_identity WHERE hex = :hex", $hex)['n'] ?? 0) > 1;
    foreach (['reg', 'callsign', 'model_t'] as $f) {
        if ($f === 'callsign' && !empty($a['callsign']) && $piuIdentita) continue;   // come in tabella
        if (!empty($corr[$f])) { $a[$f] = $corr[$f]; $corretto = true; }
    }

    $paese = getCountryCode($a['hex'], $a['reg'], $a['callsign'], loadCountryRules($db));
    [$operatore, $operatoreOrigine] = resolveOperator($a['hex'], $a['callsign'] ?? '', $a['reg'] ?? '', $a['model_t'] ?? '', $regoleOperatore = loadOperatorRules($db), loadOperatorHistory($db, $regoleOperatore));
    $logoOperatore = $operatore ? getOperatorLogo($operatore) : null;
    $rarita = $a['rarity'] ?: 'Common';
    $squawk = trim((string)($a['squawk'] ?? ''));

    $contrassegno = scheda_riga($db, "SELECT emoji FROM markers WHERE hex = :hex", $hex)['emoji'] ?? null;
    $preferito = scheda_riga($db, "SELECT note FROM favorites WHERE hex = :hex", $hex);
    $nota = scheda_riga($db, "SELECT note FROM notes WHERE hex = :hex", $hex)['note'] ?? '';

    // Note automatiche: le stesse regole della tabella
    $noteAuto = [];
    $valori = ['hex' => $a['hex'], 'callsign' => $a['callsign'] ?? '', 'reg' => $a['reg'] ?? '',
               'model_t' => $a['model_t'] ?? '', 'squawk' => $squawk];
    $rn = @$db->query("SELECT field, pattern, note FROM note_rules");
    while ($rn && ($r = $rn->fetchArray(SQLITE3_ASSOC))) {
        $v = strtoupper(trim((string)($valori[$r['field']] ?? '')));
        if ($v !== '' && patternMatch($v, $r['pattern'])) $noteAuto[] = $r['note'];
    }

    // Immagini
    $modello = (string)($a['model_t'] ?? '');
    $immagini = array_filter([
        t('Foto del modello')        => scheda_immagine('photos', $modello, ['jpg']),
        t('Silhouette')              => scheda_immagine('silhouettes', $modello, ['bmp', 'png', 'svg', 'gif']),
        t('Disegno tecnico')         => scheda_immagine('drawings', $modello, ['jpg']),
    ]);

    // La foto reale viene da Planespotters.net o Airport-Data.com (ps_lib.php): l'immagine
    // la carica il browser da loro, con link alla pagina e nome del fotografo
    $fotoPs = ps_foto($hex);

    // Registrazioni: numeri d'insieme, e le piu' recenti
    $colPruaEv = colonna_disponibile($db, 'events', 'track') ? 'track' : 'NULL';
    $tot = scheda_riga($db, "WITH " . sql_cte_velocita() . " SELECT COUNT(*) AS n, MAX(CASE WHEN typeof(e.alt_ft) IN ('integer','real') THEN e.alt_ft END) AS alt,
            MAX(CASE WHEN " . sql_velocita_credibile('e.gs_kt', 'e.category') . " THEN e.gs_kt END) AS gs
            FROM main.events e LEFT JOIN vm ON vm.model_t = e.model_t WHERE e.hex = :hex", $hex) ?: ['n' => 0, 'alt' => null, 'gs' => null];
    $ultime = scheda_righe($db, "SELECT first_seen_utc, callsign, lat, lon, alt_ft, gs_kt, squawk, ground, $colPruaEv AS track
            FROM main.events WHERE hex = :hex ORDER BY first_seen_utc DESC LIMIT 25", $hex);

    // Attivita': per ora del giorno (ora italiana) e per giorno negli ultimi 90
    $perOra = array_fill(0, 24, 0);
    $perGiorno = [];
    $tz = new DateTimeZone(SCHEDA_TZ);
    $st = $db->prepare("SELECT first_seen_utc FROM main.events WHERE hex = :hex");
    $st->bindValue(':hex', $hex);
    $r = $st->execute();
    while ($riga = $r->fetchArray(SQLITE3_NUM)) {
        $t = scheda_epoch($riga[0]);
        if (!$t) continue;
        $d = (new DateTime('@' . $t))->setTimezone($tz);
        $perOra[(int)$d->format('G')]++;
        $g = $d->format('Y-m-d');
        $perGiorno[$g] = ($perGiorno[$g] ?? 0) + 1;
    }
    $giorni = [];
    $oggi = new DateTime('today', $tz);
    for ($i = 89; $i >= 0; $i--) {
        $g = (clone $oggi)->modify("-$i days")->format('Y-m-d');
        $giorni[$g] = $perGiorno[$g] ?? 0;
    }
    $giorniAttivi90 = count(array_filter($giorni));

    $identita = scheda_righe($db, "SELECT callsign, reg, model_t, first_seen_utc, last_seen_utc
            FROM aircraft_identity WHERE hex = :hex ORDER BY last_seen_utc DESC LIMIT 60", $hex);

    // Voli seguiti con la traccia fitta (tracce.db, lo scrive il logger)
    $voli = [];
    $numVoli = 0;
    if (is_file(TRACKS_DB_PATH)) {
        try {
            $tdb = new SQLite3(TRACKS_DB_PATH, SQLITE3_OPEN_READONLY);
            $tdb->busyTimeout(3000);
            $voli = scheda_righe($tdb, voli_disponibili($tdb)
                ? "SELECT t.inizio, t.fine, t.punti, v.da, v.da_certo, v.a, v.a_certo FROM tracce t LEFT JOIN voli v ON v.hex = t.hex AND v.inizio = t.inizio
                   WHERE t.hex = :hex ORDER BY t.inizio DESC LIMIT 20"
                : "SELECT inizio, fine, punti FROM tracce WHERE hex = :hex ORDER BY inizio DESC LIMIT 20", $hex);
            $numVoli = (int)(scheda_riga($tdb, "SELECT COUNT(*) AS n FROM tracce WHERE hex = :hex", $hex)['n'] ?? 0);
            $tdb->close();
        } catch (Exception $e) {
            error_log('scheda.php, tracce.db: ' . $e->getMessage());
        }
    }

    $daNoi = stazione_voli_di($hex);        // vuoto se la stazione non c'e' o chi guarda non puo' vederla

    // Schemi di volo riconosciuti dal logger (orbite, circuiti, ingressi nelle aree sorvegliate)
    $schemi = scheda_righe($db, "SELECT tipo, rilevato_utc, lat, lon, raggio_nm, minuti, quota_ft, zona
            FROM schemi WHERE hex = :hex ORDER BY id DESC LIMIT 30", $hex);
    $nomiSchema = ['orbita' => t('🌀 Orbita'), 'circuito' => t('🌀 Circuito'), 'pettine' => t('📐 Rilievo a pettine'), 'area' => t('📍 Ingresso in area')];

    // In volo adesso? (posizioni vive in RAM, aggiornate dal logger a ogni giro)
    $inVolo = null;
    $vive = is_file(POSIZIONI_VIVE_PATH) ? json_decode((string)@file_get_contents(POSIZIONI_VIVE_PATH), true) : null;
    $p = is_array($vive) ? ($vive['pos'][$hex] ?? null) : null;
    if (is_array($p) && count($p) >= 3 && time() - (int)$p[0] < 300) {
        $inVolo = ['t' => (int)$p[0], 'lat' => $p[1], 'lon' => $p[2], 'alt' => $p[3] ?? null, 'gs' => $p[4] ?? null, 'prua' => $p[5] ?? null];
    }

    // Alert di questo contatto: solo per chi ha un account
    $alert = [];
    if (is_logged_in()) {
        $st = get_auth_db()->prepare("SELECT created_at, alert_type, title, is_read FROM alerts WHERE hex = :hex ORDER BY id DESC LIMIT 15");
        $st->bindValue(':hex', $hex);
        $r = $st->execute();
        while ($riga = $r->fetchArray(SQLITE3_ASSOC)) $alert[] = $riga;
    }
    // etichette e titoli degli alert restano in italiano: e' una sezione riservata
    $tipiAlert = ['watchlist' => '❓ Watchlist', 'emergency_squawk' => '🚨 Squawk emergenza', 'rare_contact' => '✨ Contatto raro',
                  'custom_rule' => '🎯 Regola', 'interest' => "◆ Volo d'interesse", 'pattern' => '🌀 Schema di volo', 'anomalia' => '🔎 Comportamento insolito'];
    $anomalie = [];
    if (is_logged_in() && anomalie_disponibili(get_auth_db())) {
        $st = get_auth_db()->prepare('SELECT rilevata_utc, tipo, motivo FROM anomalie WHERE hex = :hex ORDER BY rilevata_utc DESC LIMIT 10');
        $st->bindValue(':hex', $hex);
        $r = $st->execute();
        while ($riga = $r->fetchArray(SQLITE3_ASSOC)) $anomalie[] = $riga;
    }

    $primo = scheda_epoch($a['first_seen_utc']);
    $ultimo = max(scheda_epoch($a['last_seen_utc']), $inVolo['t'] ?? 0);
    $nome = trim((string)($a['callsign'] ?? '')) ?: (trim((string)($a['reg'] ?? '')) ?: strtoupper($hex));
    $datiMappa = [
        'hex' => $hex, 'lat' => $inVolo['lat'] ?? $a['lat'], 'lon' => $inVolo['lon'] ?? $a['lon'],
        'prua' => $inVolo['prua'] ?? $a['track'], 'interesse' => !empty($a['interest']),
        'schemi' => array_values(array_filter($schemi, fn($s) => $s['lat'] !== null)),
    ];
} elseif ($hex !== '') {
    http_response_code(404);
}
$e = fn($s) => htmlspecialchars((string)$s);
?>
<!DOCTYPE html>
<html lang="<?= milair_lingua() ?>">
<head>
    <meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $a ? $e($nome) . ' · ' . strtoupper($hex) . ' – ' . t('scheda del contatto') : t('Scheda del contatto') ?> – MILAIR ITA</title>
    <link rel="stylesheet" href="leaflet/leaflet.css" />
    <link rel="stylesheet" href="style.css">
    <script src="leaflet/leaflet.js"></script>
    <style>
        .scheda-testa { display: flex; flex-wrap: wrap; align-items: center; gap: 10px 18px; margin: 18px 0 6px; }
        .scheda-testa h2 { margin: 0; font-family: var(--mono); letter-spacing: .04em; }
        .scheda-testa .hex { font: 700 15px/1 var(--mono); color: var(--ambra); border: 1px solid var(--bordo-forte); border-radius: 4px; padding: 6px 9px; }
        .scheda-testa img.flag-icon { height: 18px; vertical-align: middle; }
        .scheda-testa img.op-logo { height: 20px; vertical-align: middle; background: #fff; border-radius: 2px; }
        .scheda-sotto { color: var(--tenue); font: 13px/1.6 var(--mono); margin: 0 0 14px; }
        .scheda-sotto a { margin-right: 4px; }
        .vivo { color: var(--verde); font: 700 12px/1 var(--mono); letter-spacing: .06em; text-transform: uppercase; }
        .scheda-azioni { display: flex; flex-wrap: wrap; gap: 8px; margin: 0 0 18px; }
        .scheda-griglia { display: grid; grid-template-columns: minmax(0, 3fr) minmax(0, 2fr); gap: 18px; align-items: start; }
        .riquadro { background: var(--pannello); border: 1px solid var(--bordo); border-radius: 6px; padding: 14px 16px; margin-bottom: 18px; min-width: 0; }
        .riquadro h3 { margin: 0 0 10px; font: 600 11.5px/1 var(--sans); letter-spacing: .1em; text-transform: uppercase; color: var(--tenue); }
        .numeri { display: grid; grid-template-columns: repeat(auto-fit, minmax(130px, 1fr)); gap: 10px; }
        .numero { background: var(--incavo); border: 1px solid var(--bordo); border-radius: 4px; padding: 9px 11px; }
        .numero b { display: block; font: 700 17px/1.2 var(--mono); color: var(--titolo); }
        .numero span { font-size: 11px; letter-spacing: .06em; text-transform: uppercase; color: var(--tenue); }
        #mappaScheda { height: 380px; border-radius: 4px; }
        .periodi { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; margin-bottom: 10px; }
        .periodi a { padding: 6px 9px; }
        .periodi a.attivo { border-color: var(--ambra) !important; color: var(--ambra) !important; }
        .periodi span { margin-left: auto; font: 12px/1 var(--mono); color: var(--tenue); }
        .immagini { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 10px; }
        .immagini figure { margin: 0; }
        .immagini img { width: 100%; max-height: 170px; object-fit: contain; border-radius: 3px; }
        .immagini figcaption { font-size: 11px; color: var(--tenue); margin-top: 4px; }
        .ore, .giorni { display: flex; align-items: flex-end; gap: 2px; height: 64px; }
        .ore i, .giorni i { flex: 1; min-width: 1px; background: linear-gradient(180deg, rgba(242,163,58,.9), rgba(242,163,58,.35)); border-radius: 1px 1px 0 0; }
        .giorni i.vuoto, .ore i.vuoto { background: var(--bordo); height: 2px !important; }
        .assi { display: flex; justify-content: space-between; font: 10.5px/1.6 var(--mono); color: var(--tenue); }
        .riquadro table { width: 100%; }
        .riquadro .scorri { overflow-x: auto; }
        .nota { white-space: pre-wrap; font: 13px/1.5 var(--mono); }
        .vuoto-msg { color: var(--tenue); font-size: 13px; }
        .condividi-griglia { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 16px; align-items: start; }
        .condividi-griglia img { width: 100%; height: auto; border: 1px solid var(--bordo); border-radius: 4px; background: #0d141b; }
        .condividi textarea { width: 100%; box-sizing: border-box; font: 12.5px/1.5 var(--mono); resize: vertical; }
        .condividi-lingua { display: flex; align-items: center; gap: 6px; margin: 0 0 10px; font-size: 13px; color: var(--tenue); }
        .condividi-lingua .btn { padding: 3px 9px; }
        .condividi-lingua .btn.attivo { border-color: var(--ambra) !important; color: var(--ambra) !important; }
        .condividi-azioni { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 8px; }
        @media (max-width: 900px) { .condividi-griglia { grid-template-columns: minmax(0, 1fr); } }
        @media (max-width: 900px) { .scheda-griglia { grid-template-columns: minmax(0, 1fr); } #mappaScheda { height: 300px; } }
    </style>
</head>
<body>
    <?php render_nav(''); ?>

<?php if (!$a): ?>
    <h2><?= t('Scheda del contatto') ?></h2>
    <p><?= $hex === '' ? t('Indicare un hex valido (sei cifre esadecimali), ad esempio <code>scheda.php?hex=33ff01</code>.')
                       : t('Nessun contatto con hex <strong>%s</strong> in archivio.', $e(strtoupper($hex))) ?></p>
    <p><a class="btn" href="index.php"><?= t('Torna alla tabella') ?></a></p>
<?php else: ?>

    <div class="scheda-testa">
        <span class="hex"><?= $e(strtoupper($hex)) ?></span>
        <h2><?= $e($nome) ?></h2>
        <?php if (!empty($a['callsign']) && empty($ultime[0]['callsign'])): ?><span title="<?= t('Ultimo nominativo noto: in questo contatto non lo trasmette') ?>" style="cursor:help">≈</span><?php endif; ?>
        <?= getFlagHtml($paese) ?>
        <?php if ($operatore): ?>
            <a href="index.php?<?= http_build_query(['operator' => $operatore]) ?>" title="<?= t("Tutti i contatti dell'operatore %s", $e($operatore)) ?>">
                <?php if ($logoOperatore): ?><img src="<?= $e($logoOperatore) ?>" class="op-logo" alt=""><?php endif; ?> <?= $e($operatore) ?></a><?php if ($operatoreOrigine): ?><span title="<?= $e(operatorOriginLabel($operatoreOrigine)) ?>" style="opacity:.65;cursor:help;margin-left:3px">≈</span><?php endif; ?>
        <?php endif; ?>
        <span class="rarity-<?= $e($rarita) ?>" title="<?= $e(rarita_spiegazione($rarita)) ?>" style="cursor:help"><?= $e($rarita) ?> <small style="opacity:.7">(<?= $e(rarita_grado($rarita)) ?>)</small></span>
        <?php if (!empty($a['interest'])): ?><?= watchlist_badge($a['interest'], watchlist_stile(watchlist_stili($db), $a['interest']), false, 'index.php?' . http_build_query(['tipo' => 'lista:' . $a['interest']]), t('Volo d\'interesse: non militare per adsb.fi, seguito per scelta')) ?><?php endif; ?>
        <?php if (empty($a['interest']) && ($w = watchlist_di(watchlist_mappa($db), $hex, $a['reg'] ?? ''))): ?><?= watchlist_distintivo($w) ?><?php endif; ?>
        <?php if ($contrassegno): ?><span title="<?= t('Contrassegno dell\'analista') ?>"><?= $e($contrassegno) ?></span><?php endif; ?>
        <?php if ($preferito): ?><span title="<?= t('Nei preferiti') ?>">⭐</span><?php endif; ?>
        <?php if ($corretto): ?><span title="<?= t('Dati corretti a mano da un collaboratore') ?>">🛠️</span><?php endif; ?>
        <?php if ($inVolo): ?><span class="vivo"><?= t('● in volo ora') ?></span><?php endif; ?>
    </div>
    <p class="scheda-sotto">
        Reg <strong><?= $e($a['reg'] ?: '—') ?></strong> · <?= t('Modello') ?> <strong><?= $e($modello ?: '—') ?></strong> ·
        Squawk <?php if (isset(SCHEDA_SQUAWK_EMERGENZA[$squawk])): ?><span class="squawk-emergency" title="<?= $e(t(SCHEDA_SQUAWK_EMERGENZA[$squawk])) ?>">⚠️ <?= $e($squawk) ?></span><?php else: ?><strong><?= $e($squawk ?: '—') ?></strong><?php endif; ?>
        <br>
        <?= t('Altrove:') ?>
        <a href="https://globe.adsb.fi/?icao=<?= $e($hex) ?>" target="_blank" rel="noopener">adsb.fi</a>
        <a href="https://www.flightdb.net/aircraft.php?modes=<?= urlencode($hex) ?>" target="_blank" rel="noopener">FlightDB</a>
        <?php if (!empty($a['callsign'])): ?>
            <a href="https://www.flightradar24.com/<?= urlencode($a['callsign']) ?>" target="_blank" rel="noopener">Flightradar24</a>
            <a href="https://www.planespotters.net/search?q=<?= urlencode($a['callsign']) ?>" target="_blank" rel="noopener">Planespotters</a>
        <?php endif; ?>
        <?php if (!empty($a['reg'])): ?><a href="https://www.jetphotos.com/photo/keyword/<?= urlencode($a['reg']) ?>" target="_blank" rel="noopener">JetPhotos</a><?php endif; ?>
        <?php if ($modello !== ''): ?><a href="https://doc8643.com/aircraft/<?= urlencode($modello) ?>" target="_blank" rel="noopener">DOC 8643</a><?php endif; ?>
    </p>
    <div class="scheda-azioni">
        <a class="btn" href="index.php?<?= http_build_query(['hex' => $hex, 'sort' => 'ident_last_seen', 'order' => 'desc']) ?>"><?= is_logged_in() ? t('In tabella (note, correzioni)') : t('In tabella') ?></a>
        <a class="btn" href="map.php?focus=<?= urlencode($hex) ?>"><?= t('Sulla mappa generale') ?></a>
        <a class="btn" href="heatmap.php?hex=<?= urlencode($hex) ?>">Heatmap</a>
        <button type="button" class="btn" id="apriCondividi" aria-expanded="false">↗ <?= t('Condividi') ?></button>
        <?= ia_pulsante(['tipo' => 'scheda', 'hex' => $hex]) ?>
    </div>

    <?php if (hex_condiviso($hex)):
        // Indirizzo condiviso (000001...): non un velivolo ma molti. I numeri qui sotto li
        // sommano; ogni nominativo ha i suoi contatti, e il suo link da condividere.
        $nominativi = [];
        $st = $db->prepare("SELECT callsign, COUNT(*) AS n, COUNT(DISTINCT substr(first_seen_utc, 1, 10)) AS giorni, MAX(first_seen_utc) AS ultimo
                            FROM events WHERE hex = :h AND callsign IS NOT NULL AND callsign <> '' GROUP BY callsign ORDER BY ultimo DESC");
        $st->bindValue(':h', $hex);
        $r = $st->execute();
        while ($r && ($n = $r->fetchArray(SQLITE3_ASSOC))) $nominativi[] = $n; ?>
    <div class="riquadro" id="nominativi">
        <h3>⚠️ <?= t('Indirizzo condiviso da %d nominativi', count($nominativi)) ?></h3>
        <p class="vuoto-msg"><?= t('%s è l\'indirizzo predefinito dei transponder non configurati: lo usano velivoli diversi, spesso militari in esercitazione o a bassa quota. I numeri di questa scheda li sommano; qui sotto ogni nominativo, con i suoi contatti e il suo link da condividere.', $e(strtoupper($hex))) ?></p>
        <div class="scorri"><table>
            <thead><tr><th><?= t('Nominativo') ?></th><th><?= t('Contatti') ?></th><th><?= t('Giorni') ?></th><th><?= t('Ultima volta') ?></th><th></th></tr></thead>
            <tbody>
            <?php foreach ($nominativi as $n): $csN = nominativo_valido($n['callsign']); ?>
                <tr>
                    <td><a href="index.php?<?= http_build_query(['hex' => $hex, 'callsign' => $n['callsign'], 'sort' => 'ident_last_seen', 'order' => 'desc']) ?>"><?= $e($n['callsign']) ?></a></td>
                    <td><?= (int)$n['n'] ?></td>
                    <td><?= (int)$n['giorni'] ?></td>
                    <td><?= $e(scheda_data(scheda_epoch($n['ultimo']), 'd/m/Y H:i')) ?></td>
                    <td><?php if ($csN): ?><a href="<?= $e(condividi_link(milair_lingua(), 30, $hex, $csN)) ?>" target="_blank" rel="noopener" title="<?= t('Link da condividere, ultimi 30 giorni') ?>">↗</a><?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    </div>
    <?php endif; ?>

    <?php // Condividere la scheda: testo ordinato, link con anteprima, immagine con la cartina del periodo scelto in «Dove ha volato»
    $cond = condividi_contatto($db, $hex); ?>
    <div class="riquadro condividi" id="condividi" hidden>
        <h3><?= t('Condividi la scheda') ?> · <span id="condPeriodo"><?= $e(condividi_periodo(1)) ?></span></h3>
        <p class="condividi-lingua"><?= t('Lingua del post:') ?>
            <?php foreach (['it' => 'IT', 'en' => 'EN', 'bi' => 'IT + EN'] as $l => $n): ?><button type="button" class="btn<?= $l === 'bi' ? ' attivo' : '' ?>" data-lingua="<?= $l ?>"<?= $l === 'bi' ? ' title="' . t('Le due lingue in un post solo') . '"' : '' ?>><?= $n ?></button><?php endforeach; ?></p>
        <div class="condividi-griglia">
            <a id="condImgLink" href="#" target="_blank" rel="noopener"><img id="condImg" alt="<?= t('Immagine da condividere') ?>" width="600" height="315"></a>
            <div>
                <textarea id="condTesto" rows="12" aria-label="<?= t('Testo da condividere, modificabile') ?>"></textarea>
                <p class="vuoto-msg" id="condConta"></p>
                <div class="condividi-azioni">
                    <a class="btn" id="condX" href="#" target="_blank" rel="noopener">𝕏 <?= t('Pubblica su X') ?></a>
                    <a class="btn" id="condTg" href="#" target="_blank" rel="noopener">✈ Telegram</a>
                    <button type="button" class="btn" id="condCopiaLink">🔗 <?= t('Copia link') ?></button>
                    <button type="button" class="btn" id="condCopiaTesto">📋 <?= t('Copia testo') ?></button>
                    <button type="button" class="btn" id="condCopiaImg" hidden>🖼 <?= t('Copia immagine') ?></button>
                    <a class="btn" id="condScarica" href="#" download>⬇ <?= t('Scarica immagine') ?></a>
                    <button type="button" class="btn" id="condNativo" hidden>📤 <?= t('Condividi…') ?></button>
                </div>
                <p class="vuoto-msg" id="condEsito" aria-live="polite"></p>
                <p class="vuoto-msg"><?= t('Il link mostra un\'anteprima con l\'immagine su X e Telegram; l\'immagine segue il periodo scelto in «Dove ha volato». La foto reale dell\'esemplare non vi compare: appartiene al fotografo, e nel testo c\'è il link.') ?></p>
            </div>
        </div>
    </div>

    <div class="scheda-griglia">
      <div>
        <div class="riquadro">
            <h3><?= t('Numeri') ?></h3>
            <div class="numeri">
                <div class="numero"><b><?= $e(scheda_data($primo, 'd/m/Y')) ?></b><span><?= t('Primo avvistamento') ?></span></div>
                <div class="numero"><b><?= $e(scheda_data($ultimo)) ?></b><span><?= t('Ultimo avvistamento') ?></span></div>
                <div class="numero"><b><?= (int)$a['seen_count'] ?></b><span><?= t('Giorni distinti') ?></span></div>
                <div class="numero"><b><?= (int)$a['max_consecutive_days'] ?></b><span><?= t('Giorni di fila (record)') ?></span></div>
                <div class="numero"><b><?= milair_nf((int)$tot['n']) ?></b><span><?= t('Registrazioni') ?></span></div>
                <div class="numero"><b><?= $numVoli ?></b><span><?= t('Voli con traccia fitta') ?></span></div>
                <div class="numero"><b><?= $tot['alt'] !== null ? milair_nf((float)$tot['alt']) . ' ft' : '—' ?></b><span><?= t('Quota massima') ?></span></div>
                <div class="numero"><b><?= $tot['gs'] !== null ? milair_nf((float)$tot['gs']) . ' kt' : '—' ?></b><span><?= t('Velocità massima') ?></span></div>
            </div>
        </div>

        <div class="riquadro">
            <h3><?= t('Dove ha volato') ?></h3>
            <div class="periodi quick-buttons" id="periodi">
                <a href="#" data-giorni="1" class="attivo"><?= t('24 ore') ?></a>
                <a href="#" data-giorni="7"><?= t('7 giorni') ?></a>
                <a href="#" data-giorni="30"><?= t('30 giorni') ?></a>
                <a href="#" data-giorni="365"><?= t('Anno') ?></a>
                <a href="#" data-giorni="0"><?= t('Sempre') ?></a>
                <span id="statoTraccia"></span>
            </div>
            <div id="mappaScheda"></div>
        </div>

        <div class="riquadro">
            <h3><?= t('Quando vola · per ora del giorno (ora italiana), tutte le registrazioni') ?></h3>
            <?php $maxOra = max($perOra) ?: 1; ?>
            <div class="ore">
                <?php foreach ($perOra as $ora => $n): ?><i class="<?= $n ? '' : 'vuoto' ?>" style="height:<?= max(3, (int)round(100 * $n / $maxOra)) ?>%" title="<?= sprintf('%02d:00', $ora) ?> — <?= t('%d registrazioni', $n) ?>"></i><?php endforeach; ?>
            </div>
            <div class="assi"><span>00</span><span>06</span><span>12</span><span>18</span><span>23</span></div>
            <h3 style="margin-top:16px"><?= t('Ultimi 90 giorni · %d con attività', $giorniAttivi90) ?></h3>
            <?php $maxGiorno = max($giorni) ?: 1; ?>
            <div class="giorni">
                <?php foreach ($giorni as $g => $n): ?><i class="<?= $n ? '' : 'vuoto' ?>" style="height:<?= max(3, (int)round(100 * $n / $maxGiorno)) ?>%" title="<?= $e(date('d/m/Y', strtotime($g))) ?> — <?= t('%d registrazioni', $n) ?>"></i><?php endforeach; ?>
            </div>
            <div class="assi"><span><?= $e(date('d/m', strtotime(array_key_first($giorni)))) ?></span><span><?= t('oggi') ?></span></div>
        </div>

        <div class="riquadro">
            <h3><?= t('Ultime registrazioni') ?></h3>
            <div class="scorri"><table>
                <thead><tr><th><?= t('Quando') ?></th><th>Callsign</th><th><?= t('Posizione') ?></th><th><?= t('Quota') ?></th><th><?= t('Vel.') ?></th><th><?= t('Prua') ?></th><th>Squawk</th></tr></thead>
                <tbody>
                <?php foreach ($ultime as $u):
                    $sq = trim((string)($u['squawk'] ?? ''));
                    // le registrazioni piu' vecchie hanno a volte un testo vuoto al posto del numero
                    foreach (['lat', 'lon', 'alt_ft', 'gs_kt', 'track'] as $k) $u[$k] = is_numeric($u[$k] ?? null) ? (float)$u[$k] : null; ?>
                    <tr>
                        <td><?= $e(scheda_data(scheda_epoch($u['first_seen_utc']), 'd/m/Y H:i')) ?></td>
                        <td><?= $e($u['callsign'] ?: '—') ?></td>
                        <td><?= ($u['lat'] !== null && $u['lon'] !== null) ? $e(round($u['lat'], 3) . ', ' . round($u['lon'], 3)) : '—' ?></td>
                        <td><?= in_array(strtolower((string)$u['ground']), ['true', '1'], true) ? t('a terra') : ($u['alt_ft'] !== null ? $e(milair_nf((float)$u['alt_ft'])) . ' ft' : '—') ?></td>
                        <td><?= $u['gs_kt'] !== null ? $e(round($u['gs_kt'])) . ' kt' : '—' ?></td>
                        <td><?= $u['track'] !== null ? sprintf('%03d°', ((int)round($u['track'])) % 360) : '—' ?></td>
                        <td class="<?= isset(SCHEDA_SQUAWK_EMERGENZA[$sq]) ? 'squawk-emergency' : '' ?>"><?= $e($sq ?: '—') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        </div>
      </div>

      <div>
        <?php if ($immagini || $fotoPs || ps_attivo()): ?>
        <div class="riquadro">
            <h3><?= t('Immagini') ?></h3>
            <div class="immagini">
                <?php if ($fotoPs): ?>
                    <figure><a href="<?= $e($fotoPs['link']) ?>" target="_blank" rel="noopener"><img src="<?= $e($fotoPs['thumb_large']) ?>" class="model-photo" alt="<?= $e(t('Foto di questo velivolo')) ?>"></a><figcaption><?= $e(t('Foto di questo velivolo')) ?> · © <?= $e($fotoPs['fotografo'] ?: $fotoPs['fonte']) ?> · <a href="<?= $e($fotoPs['link']) ?>" target="_blank" rel="noopener"><?= $e($fotoPs['fonte']) ?></a></figcaption></figure>
                <?php endif; ?>
                <?php foreach ($immagini as $didascalia => $src): $classe = strpos($src, 'silhouettes/') === 0 ? 'model-silhouette' : (strpos($src, 'drawings/') === 0 ? 'model-drawing' : 'model-photo');
                      $fonteImm = $classe === 'model-silhouette' ? 'flightdb.net' : 'doc8643.com'; ?>
                    <figure><a href="<?= $e($src) ?>" target="_blank"><img src="<?= $e($src) ?>" class="<?= $classe ?>" alt="<?= $e($didascalia) ?>"></a><figcaption><?= $e($didascalia) ?> · © <a href="https://<?= $fonteImm ?>/" target="_blank" rel="noopener"><?= $fonteImm ?></a></figcaption></figure>
                <?php endforeach; ?>
            </div>
            <?php if (!$fotoPs && ps_attivo()): ?>
                <p class="vuoto-msg" style="margin:8px 0 0"><?= t('Di questo esemplare non c\'è una foto pubblicata su Planespotters.net né su Airport-Data.com.') ?></p>
            <?php endif; ?>
            <?php if ($immagini && $modello !== ''): ?>
                <p class="vuoto-msg" style="margin:8px 0 0"><?= $fotoPs ? t('Solo la prima è di questo esemplare: le altre sono di riferimento per il modello %s.', $e($modello))
                                                                       : t('Immagini di riferimento per il modello %s, non di questo esemplare.', $e($modello)) ?></p>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <div class="riquadro">
            <h3><?= t('Note') ?></h3>
            <?php if ($nota === '' && !$noteAuto && empty($preferito['note'])): ?>
                <p class="vuoto-msg"><?= t('Nessuna nota.') ?></p>
            <?php endif; ?>
            <?php if ($nota !== ''): ?><p class="nota"><?= $e($nota) ?></p><?php endif; ?>
            <?php foreach ($noteAuto as $n): ?><p class="nota"><span class="muted"><?= t('[auto]') ?></span> <?= $e($n) ?></p><?php endforeach; ?>
            <?php if (!empty($preferito['note'])): ?><p class="nota">⭐ <?= $e($preferito['note']) ?></p><?php endif; ?>
        </div>

        <div class="riquadro">
            <h3><?= t('Nominativi e marche usati · %d', count($identita)) ?></h3>
            <div class="scorri"><table>
                <thead><tr><th>Callsign</th><th>Reg</th><th><?= t('Modello') ?></th><th><?= t('Dal') ?></th><th><?= t('Al') ?></th></tr></thead>
                <tbody>
                <?php foreach ($identita as $i): ?>
                    <tr>
                        <td><?= $e($i['callsign'] ?: '—') ?></td>
                        <td><?= $e($i['reg'] ?: '—') ?></td>
                        <td><?= $e($i['model_t'] ?: '—') ?></td>
                        <td><?= $e(scheda_data(scheda_epoch($i['first_seen_utc']), 'd/m/Y')) ?></td>
                        <td><?= $e(scheda_data(scheda_epoch($i['last_seen_utc']), 'd/m/Y')) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        </div>

        <div class="riquadro">
            <h3><?= t('Voli seguiti · traccia fitta') ?></h3>
            <?php if (!$voli): ?>
                <p class="vuoto-msg"><?= $inVolo ? t('Ancora nessuno: le tracce fitte (una posizione al minuto) arrivano in archivio a volo finito; quello in corso è già sulla cartina.')
                                             : t('Ancora nessuno: le tracce fitte (una posizione al minuto) arrivano in archivio a volo finito.') ?></p>
            <?php else: ?>
            <div class="scorri"><table>
                <thead><tr><th><?= t('Inizio') ?></th><th><?= t('Durata') ?></th><th><?= t('Partenza') ?></th><th><?= t('Arrivo') ?></th><th><?= t('Punti') ?></th><?php if ($daNoi): ?><th title="<?= t('Ricevuto anche dalla nostra stazione') ?>">📶 <?= t('Stazione') ?></th><?php endif; ?></tr></thead>
                <tbody>
                <?php foreach ($voli as $v): ?>
                    <tr><td><?= $e(scheda_data((int)$v['inizio'])) ?></td><td><?= $e(scheda_durata((int)$v['fine'] - (int)$v['inizio'])) ?></td><td><?= base_html($v['da'] ?? null, $v['da_certo'] ?? null) ?></td><td><?= base_html($v['a'] ?? null, $v['a_certo'] ?? null) ?></td><td><?= (int)$v['punti'] ?></td><?php if ($daNoi): ?><td><?= isset($daNoi[(int)$v['inizio']]) ? t('%d min', $daNoi[(int)$v['inizio']]) : '—' ?></td><?php endif; ?></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php endif; ?>
        </div>

        <?php if ($voci = watchlist_voci($db, $hex, $a['reg'] ?? '')): ?>
        <div class="riquadro">
            <h3>◆ <?= t('Watchlist') ?></h3>
            <?php foreach (is_logged_in() ? $voci : array_slice($voci, 0, 1) as $v): ?>
                <p style="margin:0 0 8px"><strong><?= $e(watchlist_etichetta($v['label'])) ?></strong> <span class="vuoto-msg">· <?= $e(watchlist_natura((string)$v['natura'])) ?></span>
                <br><?= $e(watchlist_perche($v['label'])) ?>
                <?php if (is_logged_in()):   // attribuzioni, spesso presunte, solo per gli analisti ?>
                    <br><?= $e($v['operatore'] ?: '—') ?><?= $v['tipo'] ? ' · ' . $e($v['tipo']) : '' ?><?= $v['reg'] ? ' · ' . $e($v['reg']) : '' ?>
                    <br><span class="vuoto-msg">Affidabilità: <?= $e(['verificato' => 'verificata', 'probabile' => 'probabile', 'da_verificare' => 'da verificare (nessun avviso automatico)', 'lista_comunitaria' => 'lista comunitaria, non verificata'][$v['affidabilita']] ?? $v['affidabilita']) ?><?= $v['opaco'] ? ' · operatore opaco occidentale' : '' ?></span>
                    <?php if ($v['note']): ?><br><?= $e($v['note']) ?><?php endif; ?>
                    <?php if ($v['link']): ?><br><a href="<?= $e($v['link']) ?>" target="_blank" rel="noopener noreferrer">Fonte</a><?php endif; ?>
                <?php endif; ?></p>
            <?php endforeach; ?>
            <p class="vuoto-msg" style="margin:0"><?= t('Un velivolo tracciato dice dove va l\'aereo, non chi è a bordo.') ?><?php if (in_array('estesa', array_column($voci, 'origine'), true)): ?> <?= t('Elenco:') ?> <a href="https://github.com/sdr-enthusiasts/plane-alert-db" target="_blank" rel="noopener">plane-alert-db</a> (ODbL).<?php endif; ?></p>
        </div>
        <?php endif; ?>

        <div class="riquadro">
            <h3><?= t('Schemi di volo · orbite, circuiti, aree sorvegliate') ?></h3>
            <?php if (!$schemi): ?>
                <p class="vuoto-msg"><?= t('Nessuno finora. Si riconoscono sulle tracce fitte: un\'orbita o un circuito quando il volo gira a lungo sullo stesso posto, un ingresso quando entra in un profilo geografico con «Avvisa».') ?></p>
            <?php else: ?>
            <div class="scorri"><table>
                <thead><tr><th><?= t('Quando') ?></th><th><?= t('Schema') ?></th><th><?= t('Dove') ?></th><th><?= t('Quota') ?></th></tr></thead>
                <tbody>
                <?php foreach ($schemi as $s): ?>
                    <tr>
                        <td><?= $e(scheda_data(scheda_epoch($s['rilevato_utc']))) ?></td>
                        <td><?= $e($nomiSchema[$s['tipo']] ?? $s['tipo']) ?><?= $s['zona'] ? ' «' . $e($s['zona']) . '»' : '' ?></td>
                        <td><?= $s['tipo'] === 'area' ? $e(round((float)$s['lat'], 2) . ', ' . round((float)$s['lon'], 2))
                                 : $e(t('%d min entro %d NM da %s', (int)$s['minuti'], round((float)$s['raggio_nm']), round((float)$s['lat'], 2) . ', ' . round((float)$s['lon'], 2))) ?></td>
                        <td><?= $s['quota_ft'] !== null ? $e(milair_nf((float)$s['quota_ft'])) . ' ft' : '—' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php endif; ?>
        </div>

        <?php if ($anomalie): ?>
        <div class="riquadro">
            <h3>🔎 Comportamenti insoliti</h3>
            <?php foreach ($anomalie as $x): ?><p style="margin:0 0 8px"><strong><?= $e(ANOMALIE_TIPI[$x['tipo']] ?? $x['tipo']) ?></strong> <span class="vuoto-msg">· <?= $e(scheda_data(scheda_epoch($x['rilevata_utc']))) ?></span><br><?= $e($x['motivo']) ?></p><?php endforeach; ?>
        </div>
        <?php endif; ?>

        <?php if (is_logged_in()): ?>
        <div class="riquadro">
            <h3><?= t('Alert di questo contatto') ?></h3>
            <?php if (!$alert): ?><p class="vuoto-msg"><?= t('Nessun alert.') ?></p><?php else: ?>
            <div class="scorri"><table>
                <thead><tr><th><?= t('Quando') ?></th><th><?= t('Tipo') ?></th><th><?= t('Titolo') ?></th></tr></thead>
                <tbody>
                <?php foreach ($alert as $al): ?>
                    <tr class="<?= $al['is_read'] ? '' : 'unread-row' ?>">
                        <td><?= $e(scheda_data(strtotime($al['created_at'] . ' UTC') ?: 0)) ?></td>
                        <td><?= $e($tipiAlert[$al['alert_type']] ?? $al['alert_type']) ?></td>
                        <td><?= $e($al['title']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <p style="margin:10px 0 0"><a href="alerts.php?<?= http_build_query(['search' => $hex]) ?>"><?= t('Tutti gli alert di questo hex') ?></a></p>
            <?php endif; ?>
        </div>
        <?php endif; ?>
      </div>
    </div>

    <script>
    // Condividere: link, testo e immagine dipendono dal periodo scelto in «Dove ha volato»
    let CONDIVIDI = <?= json_script(condividi_dati($db, $hex, $fotoPs)) ?>;
    </script>
    <?= lingua_script(['📍 Ingresso in area', '📐 Rilievo a pettine', '🌀 Circuito', '🌀 Orbita', 'carico…', 'nessuna posizione nel periodo', 'Link copiato', 'Testo copiato', 'Immagine copiata: incollala dove vuoi', 'Copia dell\'immagine non riuscita: usa «Scarica immagine»', 'Immagine copiata: nel post incollala con Ctrl+V (o «Incolla» sul telefono)', 'Il browser ha bloccato la nuova finestra: riprova il pulsante', 'Questo browser non apre la condivisione di sistema: testo copiato negli appunti', 'Copia non riuscita: seleziona e copia a mano', 'Condivisione non riuscita', '%s caratteri', '%s caratteri: Telegram ne accetta fino a 4.096, accorcia il testo', 'per X solo la lingua della pagina: nelle due è troppo lungo', 'troppo lungo per aprire X già scritto: il pulsante copia il testo, da incollare nel post', 'Testo copiato: incollalo nel post, poi aggiungi l\'immagine con «Copia immagine»', 'Alt:', 'Vel:', 'posizioni', '%s fitte', 'tratto', 'tratti', 'traccia non disponibile']) ?>
    <script>
    (function () {
        const dati = <?= json_script($datiMappa) ?>;
        const mappa = L.map('mappaScheda', {scrollWheelZoom: false});
        L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/Canvas/World_Dark_Gray_Base/MapServer/tile/{z}/{y}/{x}', {
            attribution: 'Tiles &copy; Esri &mdash; Esri, HERE, Garmin, OpenStreetMap', maxZoom: 16
        }).addTo(mappa);
        L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/Canvas/World_Dark_Gray_Reference/MapServer/tile/{z}/{y}/{x}', {maxZoom: 16}).addTo(mappa);
        // La rotella scorre la pagina finche' non si tocca la cartina
        mappa.on('click', () => mappa.scrollWheelZoom.enable());

        const haPosizione = dati.lat !== null && dati.lon !== null;
        mappa.setView(haPosizione ? [dati.lat, dati.lon] : [42.5, 12.5], haPosizione ? 7 : 5);
        const strato = L.layerGroup().addTo(mappa);
        const sagoma = 'M12 2.5c.8 0 1.3.9 1.3 2v5.2l7.2 4.3v2l-7.2-2.2v4.6l2.2 1.7v1.6L12 20.8l-3.5.9v-1.6l2.2-1.7v-4.6L3.5 16v-2l7.2-4.3V4.5c0-1.1.5-2 1.3-2z';
        if (haPosizione) {
            L.marker([dati.lat, dati.lon], {zIndexOffset: 500, icon: L.divIcon({
                className: 'contatto' + (dati.interesse ? ' interesse' : ''), iconSize: [28, 28], iconAnchor: [14, 14],
                html: `<svg viewBox="0 0 24 24" width="28" height="28"><path d="${sagoma}" fill="#f2a33a" stroke="#0a0f14" stroke-width="1.1"${dati.prua == null ? '' : ` transform="rotate(${Math.round(dati.prua)} 12 12)"`}/></svg>`
            })}).addTo(mappa);
        }

        // Orbite e circuiti riconosciuti: il cerchio dentro cui il volo e' rimasto
        (dati.schemi || []).forEach(s => {
            if (s.tipo === 'area') {
                L.circleMarker([s.lat, s.lon], {radius: 5, color: '#5cc8ff', weight: 2, fillOpacity: .3}).bindPopup(tr('📍 Ingresso in area')).addTo(mappa);
            } else {
                L.circle([s.lat, s.lon], {radius: Math.max(2, s.raggio_nm) * 1852, color: '#f2a33a', weight: 1.5,
                    dashArray: s.tipo === 'circuito' ? '8, 6' : null, fillOpacity: .06}).bindPopup((s.tipo === 'pettine' ? tr('📐 Rilievo a pettine') : s.tipo === 'circuito' ? tr('🌀 Circuito') : tr('🌀 Orbita')) + ', ' + s.minuti + ' min').addTo(mappa);
            }
        });

        function quando(t) {
            return new Date(t * 1000).toLocaleString(LOCALE, {timeZone: 'Europe/Rome', day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit'});
        }
        let richiesta = 0;
        // --- Condividi ---
        let condGiorni = 1, condPosizioni = 0;
        const $ = id => document.getElementById(id);
        // Lingua del post, indipendente da quella della pagina: 'it', 'en' o 'bi', le due
        // in un post solo (si parte da questo). I testi dell'altra lingua li da' condividi.php.
        const condPagina = CONDIVIDI.lingua, condAltra = condPagina === 'it' ? 'en' : 'it';
        const condCache = {[condPagina]: CONDIVIDI};
        let condModo = 'bi';
        function condCarica(l) {
            if (condCache[l]) return Promise.resolve(condCache[l]);
            return fetch(CONDIVIDI.link[0].replace('/' + CONDIVIDI.lingua + '/0/', '/' + l + '/0/') + '?dati=1')
                .then(r => { if (!r.ok) throw new Error(r.status); return r.json(); }).then(d => condCache[l] = d);
        }
        // il numero di posizioni e' quello appena disegnato sulla cartina
        const pos = s => s.replace('%POS%', condPosizioni.toLocaleString(LOCALE));
        function condUnaLingua() { return pos(CONDIVIDI.testo[condGiorni]).replace('%LINK%', CONDIVIDI.link[condGiorni]); }
        function condTesto() {
            const altra = condCache[condAltra];
            if (condModo !== 'bi' || !altra) return condUnaLingua();
            // Le due lingue, prima quella della pagina; in fondo una volta sola il link
            // (della lingua della pagina, come l'immagine) e gli hashtag di entrambe
            const fine = '\n🔗 %LINK%\n', bandiera = {it: '🇮🇹', en: '🇬🇧'};
            const parti = [CONDIVIDI, altra].map(D => D.testo[condGiorni].split(fine));
            const tag = [...new Set(parti.flatMap(p => (p[1] || '').trim().split(/\s+/)).filter(Boolean))].join(' ');
            return [CONDIVIDI, altra].map((D, i) => '━━━ ' + bandiera[D.lingua] + ' ━━━\n\n' + pos(parti[i][0].trim())).join('\n\n')
                + '\n\n━━━━━━━━━\n\n🔗 ' + CONDIVIDI.link[condGiorni] + '\n' + tag;
        }
        // Il testo si puo' ritoccare: finche' non lo si tocca segue il periodo, poi resta quello scritto
        let condToccato = false, condXTesto = '';
        const X_MAX = 6000;
        function condScritto() { return condToccato ? $('condTesto').value : condTesto(); }
        function condLinkSocial() {
            const link = CONDIVIDI.link[condGiorni], testo = condScritto();
            // X: il testo completo, link compreso (e' l'ultimo, quindi e' quello dell'anteprima).
            // Il testo viaggia nell'indirizzo, e X rifiuta quelli oltre 7 KB circa: se non ci sta,
            // il post bilingue scende alla lingua della pagina; un testo ritoccato troppo lungo
            // va negli appunti al posto dell'immagine (condXTesto).
            const xUrl = s => 'https://x.com/intent/post?text=' + encodeURIComponent(s);
            let perX = testo, nota = '';
            if (xUrl(perX).length > X_MAX && condModo === 'bi' && !condToccato) { perX = condUnaLingua(); nota = tr('per X solo la lingua della pagina: nelle due è troppo lungo'); }
            condXTesto = xUrl(perX).length > X_MAX ? testo : '';
            if (condXTesto) nota = tr('troppo lungo per aprire X già scritto: il pulsante copia il testo, da incollare nel post');
            $('condX').href = condXTesto ? 'https://x.com/intent/post' : xUrl(perX);
            $('condTg').href = 'https://t.me/share/url?url=' + encodeURIComponent(link) + '&text=' + encodeURIComponent(testo.replace('🔗 ' + link, '').trim());
            const n = testo.length.toLocaleString(LOCALE);
            $('condConta').textContent = (testo.length > 4096 ? tr('%s caratteri: Telegram ne accetta fino a 4.096, accorcia il testo', n) : tr('%s caratteri', n)) + (nota ? ' · ' + nota : '');
        }
        function condAggiorna() {
            $('condPeriodo').textContent = CONDIVIDI.periodo[condGiorni];
            if (!condToccato) $('condTesto').value = condTesto();
            condLinkSocial();
            $('condScarica').href = CONDIVIDI.img[condGiorni];
            $('condScarica').download = 'MilAir_' + CONDIVIDI.nome + '_' + condGiorni + 'g.png';
            $('condImgLink').href = CONDIVIDI.img[condGiorni];
            if (!$('condividi').hidden) { $('condImg').src = CONDIVIDI.img[condGiorni]; condPrepara(); }
        }
        // L'immagine si scarica appena serve, non al clic: copia e condivisione devono
        // partire subito, finche' il browser considera valido il gesto dell'utente.
        let condBlob = null, condBlobUrl = '';
        function condPrepara() {
            const url = CONDIVIDI.img[condGiorni];
            if (condBlobUrl === url) return;
            condBlobUrl = url; condBlob = null;
            fetch(url).then(r => r.ok ? r.blob() : null).then(b => { if (condBlobUrl === url && b) condBlob = new Blob([b], {type: 'image/png'}); }).catch(() => {});
        }
        const puoCopiareImmagini = !!(navigator.clipboard && navigator.clipboard.write && window.ClipboardItem);
        $('condCopiaImg').hidden = !puoCopiareImmagini;
        async function copiaImmagine() {
            if (!puoCopiareImmagini || !condBlob) return false;
            try { await navigator.clipboard.write([new ClipboardItem({'image/png': condBlob})]); return true; } catch (e) { return false; }
        }
        $('condCopiaImg').addEventListener('click', async () => {
            $('condEsito').textContent = tr(await copiaImmagine() ? 'Immagine copiata: incollala dove vuoi' : 'Copia dell\'immagine non riuscita: usa «Scarica immagine»');
        });
        // X e Telegram: prima l'immagine negli appunti, poi il post; nel post basta incollarla
        ['condX', 'condTg'].forEach(id => $(id).addEventListener('click', async ev => {
            if (id === 'condX' && condXTesto) {   // testo troppo lungo per l'indirizzo: negli appunti lui
                ev.preventDefault();
                const w = window.open($(id).href, '_blank'); if (w) w.opener = null;   // con 'noopener' torna sempre null: «finestra bloccata» era falso
                await copia(condXTesto, 'Testo copiato: incollalo nel post, poi aggiungi l\'immagine con «Copia immagine»');
                if (w === null) $('condEsito').textContent += ' ' + tr('Il browser ha bloccato la nuova finestra: riprova il pulsante');
                return;
            }
            if (!puoCopiareImmagini || !condBlob) return;   // si apre il post come sempre
            ev.preventDefault();
            const href = $(id).href, copiata = await copiaImmagine();
            const w = window.open(href, '_blank'); if (w) w.opener = null;
            $('condEsito').textContent = (copiata ? tr('Immagine copiata: nel post incollala con Ctrl+V (o «Incolla» sul telefono)') : '')
                + (w === null ? ' ' + tr('Il browser ha bloccato la nuova finestra: riprova il pulsante') : '');
        }));

        async function copia(testo, ok) {
            try { await navigator.clipboard.writeText(testo); $('condEsito').textContent = tr(ok); }
            catch (e) {
                const t = $('condTesto'); t.value = testo; t.select();
                $('condEsito').textContent = document.execCommand && document.execCommand('copy') ? tr(ok) : tr('Copia non riuscita: seleziona e copia a mano');
                t.value = condScritto();
            }
        }
        $('apriCondividi').addEventListener('click', () => {
            const p = $('condividi'); p.hidden = !p.hidden;
            $('apriCondividi').setAttribute('aria-expanded', String(!p.hidden));
            if (!p.hidden) {
                condAggiorna(); p.scrollIntoView({behavior: 'smooth', block: 'nearest'});
                // il post nelle due lingue aspetta i testi dell'altra
                if (condModo === 'bi' && !condCache[condAltra]) condCarica(condAltra).then(() => { if (condModo === 'bi' && !condToccato) condAggiorna(); }).catch(() => {});
            }
        });
        $('condCopiaLink').addEventListener('click', () => copia(CONDIVIDI.link[condGiorni], 'Link copiato'));
        $('condTesto').addEventListener('input', () => { condToccato = true; condLinkSocial(); });
        document.querySelectorAll('.condividi-lingua [data-lingua]').forEach(b => b.addEventListener('click', async () => {
            const l = b.dataset.lingua;
            try {
                // nel post bilingue link e immagine sono quelli della lingua della pagina
                await condCarica(l === 'bi' ? condAltra : l);
                CONDIVIDI = condCache[l === 'bi' ? condPagina : l];
                condModo = l;
                condToccato = false;
                document.querySelectorAll('.condividi-lingua [data-lingua]').forEach(x => x.classList.toggle('attivo', x === b));
                condAggiorna();
            } catch (e) { $('condEsito').textContent = tr('Condivisione non riuscita'); }
        }));
        $('condCopiaTesto').addEventListener('click', () => copia(condScritto(), 'Testo copiato'));
        // Sul telefono: il pannello di condivisione del sistema, con l'immagine allegata
        // Sul telefono (e sui computer che lo prevedono): il pannello di condivisione del sistema.
        // Si chiama subito al clic, con l'immagine gia' pronta: dopo un'attesa il browser lo rifiuta.
        // Su Linux Chrome espone navigator.share, ma il sistema non ha un pannello di
        // condivisione e la richiesta fallisce: il pulsante si mostra solo dove c'e' davvero.
        const condivisioneDiSistema = !!navigator.share
            && (/Android|iPhone|iPad|iPod/.test(navigator.userAgent) || (/Windows|Macintosh|CrOS/.test(navigator.userAgent) && !/Linux x86|X11/.test(navigator.userAgent))
                || (navigator.maxTouchPoints > 1 && /Macintosh/.test(navigator.userAgent)));
        if (condivisioneDiSistema) {
            $('condNativo').hidden = false;
            $('condNativo').addEventListener('click', () => {
                const dati = {title: CONDIVIDI.nome, text: condScritto().replace(CONDIVIDI.link[condGiorni], '').trim(), url: CONDIVIDI.link[condGiorni]};
                if (condBlob) {
                    const file = new File([condBlob], 'MilAir_' + CONDIVIDI.nome + '.png', {type: 'image/png'});
                    if (navigator.canShare && navigator.canShare({files: [file]})) dati.files = [file];
                }
                let promessa;
                try { promessa = navigator.share(dati); } catch (e) { promessa = Promise.reject(e); }
                promessa.catch(async e => {
                    if (e.name === 'AbortError') return;                   // chiusa dall'utente
                    if (dati.files && e.name !== 'NotAllowedError') {     // senza immagine, a volte, si'
                        delete dati.files;
                        try { await navigator.share(dati); return; } catch (e2) { if (e2.name === 'AbortError') return; e = e2; }
                    }
                    // qui il sistema non condivide: almeno il testo negli appunti, e il motivo
                    await copia(condScritto(), 'Questo browser non apre la condivisione di sistema: testo copiato negli appunti');
                    $('condEsito').textContent += ' (' + (e.name || 'errore') + ')';
                });
            });
        }

        function carica(giorni) {
            condGiorni = giorni; condPosizioni = 0; condAggiorna();
            const n = ++richiesta;
            const stato = document.getElementById('statoTraccia');
            stato.textContent = tr('carico…');
            const da = giorni > 0 ? '&from=' + encodeURIComponent(new Date(Date.now() - giorni * 86400000).toISOString()) : '';
            fetch('track.php?hex=' + dati.hex + da).then(r => r.json()).then(punti => {
                if (n !== richiesta) return;
                strato.clearLayers();
                if (!Array.isArray(punti) || punti.length === 0) { stato.textContent = tr('nessuna posizione nel periodo'); return; }
                // Una linea per volo: oltre 45 minuti fra due posizioni il contatto non era in vista
                const tratti = [[]];
                punti.forEach((p, i) => {
                    if (i > 0 && p.t - punti[i - 1].t > 2700) tratti.push([]);
                    tratti[tratti.length - 1].push([p.lat, p.lon]);
                });
                const linea = L.polyline(tratti, {color: '#ff6600', weight: 2.5, opacity: .85}).addTo(strato);
                const passo = Math.max(1, Math.ceil(punti.length / 300));
                punti.forEach((p, i) => {
                    if (i % passo !== 0 && i !== punti.length - 1) return;
                    L.circleMarker([p.lat, p.lon], {radius: p.fitta ? 2 : 3, color: '#ff6600', fillColor: '#ff6600', fillOpacity: .9, weight: 1})
                        .bindPopup(`${quando(p.t)}<br>${tr('Alt:')} ${p.alt_ft ?? '?'} ft, ${tr('Vel:')} ${p.gs_kt == null ? '?' : Math.round(p.gs_kt)} kt`).addTo(strato);
                });
                mappa.fitBounds(linea.getBounds(), {padding: [25, 25], maxZoom: 10});
                condPosizioni = punti.length; condAggiorna();
                const fitte = punti.filter(p => p.fitta).length;
                stato.textContent = punti.length.toLocaleString(LOCALE) + ' ' + tr('posizioni') + (fitte ? ' (' + tr('%s fitte', fitte.toLocaleString(LOCALE)) + ')' : '') + ', ' + tratti.length + ' ' + (tratti.length === 1 ? tr('tratto') : tr('tratti'));
            }).catch(() => { if (n === richiesta) stato.textContent = tr('traccia non disponibile'); });
        }
        document.querySelectorAll('#periodi a').forEach(a => a.addEventListener('click', ev => {
            ev.preventDefault();
            document.querySelectorAll('#periodi a').forEach(x => x.classList.toggle('attivo', x === a));
            carica(+a.dataset.giorni);
        }));
        carica(1);   // si parte dalle ultime 24 ore: e' anche il periodo dell'immagine da condividere
    })();
    </script>
<?php endif; ?>
</body>
</html>
