<?php
// scheda_lib.php - Tutto quello che l'archivio sa di un hex, senza HTML: lo usano la pagina
// (scheda.php) e l'app Android (api.php). Alert e anomalie solo se chi chiede ha un account.
require_once __DIR__ . '/percorsi.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/geo_lib.php';
require_once __DIR__ . '/watchlist_lib.php';
require_once __DIR__ . '/ps_lib.php';
require_once __DIR__ . '/condividi_lib.php';
require_once __DIR__ . '/basi_lib.php';
require_once __DIR__ . '/anomalie_lib.php';

const SCHEDA_TZ = 'Europe/Rome';
const SCHEDA_SQUAWK_EMERGENZA = [
    '7500' => 'Interferenza illecita (dirottamento)',
    '7600' => 'Guasto radio / perdita comunicazioni',
    '7700' => 'Emergenza generale',
];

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

/** I dati della scheda di $hex, o null se non e' in archivio. $foto = false: senza chiedere la foto reale alle fonti (rete). */
function scheda_dati(SQLite3 $db, string $hex, bool $foto = true): ?array {
    $colInteresse = interesse_disponibile($db) ? 'a.interest' : 'NULL';
    $colPrua = colonna_disponibile($db, 'aircraft', 'track') ? 'a.track' : 'NULL';
    $a = $hex === '' ? null : scheda_riga($db, "SELECT a.*, $colInteresse AS interest, $colPrua AS track, r.rarity, r.composite_score
            FROM aircraft a LEFT JOIN rarity_cache r ON r.hex = a.hex WHERE a.hex = :hex", $hex);

    if (!$a) return null;
    // Correzioni manuali dell'analista: valgono qui come in tabella
    $corr = scheda_riga($db, "SELECT reg, callsign, model_t FROM manual_overrides WHERE hex = :hex", $hex);
    $corretto = false;
    $piuIdentita = (int)(scheda_riga($db, "SELECT COUNT(*) AS n FROM aircraft_identity WHERE hex = :hex", $hex)['n'] ?? 0) > 1;
    foreach (['reg', 'callsign', 'model_t'] as $f) {
        if ($f === 'callsign' && !empty($a['callsign']) && $piuIdentita) continue;   // come in tabella
        if (!empty($corr[$f])) { $a[$f] = $corr[$f]; $corretto = true; }
    }

    $paese = getCountryCode($a['hex'], $a['reg'], $a['callsign'], loadCountryRules($db));
    [$operatore, $operatoreOrigine] = resolveOperator($a['hex'], $a['callsign'] ?? '', $a['reg'] ?? '', $a['model_t'] ?? '', $regoleOperatore = loadOperatorRules($db), loadOperatorHistory($db, $regoleOperatore, $a['hex']));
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
    // La pagina non aspetta le fonti (fino a 16 secondi, se non rispondono): la foto mai chiesta oggi la cerca il browser
    $inRam = $foto && ps_ammesso($hex) ? ps_dalla_cache($hex) : ['foto' => null];
    $fotoPs = $inRam['foto'] ?? null;
    $fotoDaChiedere = $inRam === null;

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
    return compact('a', 'corretto', 'paese', 'operatore', 'operatoreOrigine', 'logoOperatore', 'rarita', 'squawk', 'contrassegno', 'preferito', 'nota', 'noteAuto', 'modello', 'immagini', 'fotoPs', 'fotoDaChiedere', 'tot', 'ultime', 'perOra', 'giorni', 'giorniAttivi90', 'identita', 'voli', 'numVoli', 'daNoi', 'schemi', 'nomiSchema', 'inVolo', 'alert', 'tipiAlert', 'anomalie', 'primo', 'ultimo', 'nome', 'datiMappa');
}
