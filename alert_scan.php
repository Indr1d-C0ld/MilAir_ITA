#!/usr/bin/env php
<?php
require_once __DIR__ . '/percorsi.php';
if (php_sapi_name() !== 'cli') { http_response_code(403); exit; }

/**
 * Scanner periodico per il sistema di alert. Esegue una scansione incremen-
 * tale (via checkpoint su rowid) delle nuove righe in events.db e genera
 * notifiche in auth.db per: contatti in watchlist (marker ❓) che ricompaiono,
 * squawk di emergenza, contatti mai visti prima con rarità Mythic/Legendary,
 * voli d'interesse (non militari seguiti per scelta, se la regola lo chiede),
 * schemi di volo (orbite, circuiti, ingressi nelle aree sorvegliate), e
 * corrispondenze con le regole di notifica personalizzate (rules.php) — utili
 * per essere avvertiti su contatti attesi ma non ancora presenti in database.
 *
 * Lo lancia flight_mil_ita.py dopo ogni registrazione di contatti nuovi (e
 * dopo update_rarity.php): non serve un cron. Si puo' lanciare anche a mano.
 */

// Una sola esecuzione alla volta: se una scansione dura più di 5 minuti (database
// bloccato a lungo), la successiva ripartirebbe dallo stesso checkpoint e
// genererebbe gli stessi avvisi due volte. Il lock si libera all'uscita.
// In MILAIR_RAM e non in /tmp: il servizio ha un /tmp privato, e un lancio a mano non vedeva il lock.
require_once __DIR__ . '/percorsi.php';
$runLock = fopen(MILAIR_RAM . '/alert_scan.lock', 'c');
if ($runLock === false) {
    fwrite(STDERR, "[WARN] alert_scan: lock non apribile in " . MILAIR_RAM . ", proseguo senza\n");
} elseif (!flock($runLock, LOCK_EX | LOCK_NB)) {
    echo '[' . date('Y-m-d H:i:s') . "] Scansione precedente ancora in corso: salto questo giro.\n";
    exit(0);
}

require_once __DIR__ . '/geo_lib.php';
require_once __DIR__ . '/watchlist_lib.php';
require_once __DIR__ . '/anomalie_lib.php';
require_once __DIR__ . '/auth.php'; // solo per get_auth_db()/create_alert(): NON chiama auth_bootstrap() (nessuna sessione in CLI)

const ALERT_COOLDOWN_MINUTES = 60;
const RARITY_PENDING_MAX_HOURS = 6;

$emergencySquawks = [
    '7500' => 'Interferenza illecita (dirottamento)',
    '7600' => 'Guasto radio / perdita comunicazioni',
    '7700' => 'Emergenza generale',
];

$eventsDb = new SQLite3(EVENTS_DB_PATH, SQLITE3_OPEN_READONLY);
$eventsDb->enableExceptions(true);
$eventsDb->busyTimeout(5000);
// Una lettura sola per tutta la scansione: se il database e' occupato ci si ferma qui, prima di
// segnare qualcosa come guardato, e si riprova al giro dopo. Una volta cominciata nessuno la blocca,
// e un errore piu' avanti vuol dire davvero che una tabella manca.
$eventsDb->exec('BEGIN');
$eventsDb->querySingle('SELECT COUNT(*) FROM sqlite_master');

$authDb = get_auth_db();
// il nominativo di chi ha fatto scattare l'avviso: su un indirizzo condiviso e' lui il velivolo
if (!colonna_disponibile($authDb, 'alerts', 'nominativo')) $authDb->exec("ALTER TABLE alerts ADD COLUMN nominativo TEXT");
$primoAlert = (int)$authDb->querySingle("SELECT COALESCE(MAX(id), 0) FROM alerts");
function hexLabel(SQLite3 $eventsDb, string $hex, ?string $callsign = null): string {
    // `aircraft` tiene un nominativo solo, l'ultimo: su un indirizzo condiviso sarebbe quello di un altro
    if (hex_condiviso($hex)) return $hex . (trim((string)$callsign) !== '' ? ' (' . trim((string)$callsign) . ')' : '');
    $stmt = $eventsDb->prepare("SELECT callsign, reg, model_t FROM aircraft WHERE hex = ?");
    $stmt->bindValue(1, $hex);
    $a = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
    if (!$a) return $hex;
    $bits = array_filter([$a['callsign'], $a['reg'], $a['model_t']]);
    return $hex . ($bits ? ' (' . implode(' / ', $bits) . ')' : '');
}

/**
 * Il velivolo a cui vale il silenzio: l'hex o, per un indirizzo condiviso, hex/nominativo, come
 * chiave_velivolo() nel logger. Prima il primo velivolo su 000001 zittiva per un'ora tutti gli altri.
 */
function chiaveVelivolo(string $hex, ?string $callsign): string {
    return hex_condiviso($hex) ? $hex . '/' . trim((string)$callsign) : $hex;
}

/**
 * Un avviso e il suo silenzio, insieme ($anche: altro da scrivere con loro): se una scrittura non
 * riesce non resta niente, e il giro dopo riprova senza perderlo ne' ripeterlo. Esce dal sito solo
 * quando e' scritto davvero.
 */
function avvisa(SQLite3 $authDb, string $tipo, string $hex, ?string $callsign, string $titolo, string $dettaglio, string $silenzio, ?callable $anche = null): void {
    $authDb->exec('BEGIN IMMEDIATE');
    try {
        $id = alert_scrivi($tipo, $hex, null, $titolo, $dettaglio, trim((string)$callsign) ?: null);
        touchCooldown($authDb, chiaveVelivolo($hex, $callsign), $silenzio);
        if ($anche) $anche();
        $authDb->exec('COMMIT');
    } catch (Throwable $e) {
        try { $authDb->exec('ROLLBACK'); } catch (Throwable) { }
        throw $e;
    }
    notifica_alert($id, $tipo, $hex, $titolo, $dettaglio);
}

function onCooldown(SQLite3 $authDb, string $hex, string $type): bool {
    $stmt = $authDb->prepare("SELECT last_alerted_at FROM alert_cooldown WHERE hex = ? AND alert_type = ?");
    $stmt->bindValue(1, $hex);
    $stmt->bindValue(2, $type);
    $row = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
    if (!$row) return false;
    return (time() - strtotime($row['last_alerted_at'] . ' UTC')) < ALERT_COOLDOWN_MINUTES * 60;
}

function touchCooldown(SQLite3 $authDb, string $hex, string $type): void {
    $stmt = $authDb->prepare("INSERT INTO alert_cooldown (hex, alert_type, last_alerted_at) VALUES (?, ?, CURRENT_TIMESTAMP)
        ON CONFLICT(hex, alert_type) DO UPDATE SET last_alerted_at = CURRENT_TIMESTAMP");
    $stmt->bindValue(1, $hex);
    $stmt->bindValue(2, $type);
    $stmt->execute();
}

// --- 1. Checkpoint ---
$authDb->exec("INSERT OR IGNORE INTO alert_scan_checkpoint (id, last_events_rowid) VALUES (1, 0)");
// Il segno e' l'ora dell'ultimo evento guardato, non il rowid: dopo una cancellazione o un VACUUM
// i rowid si riusano, e gli avvisi seguenti si perdevano in silenzio.
if (!colonna_disponibile($authDb, 'alert_scan_checkpoint', 'ultimo_utc')) $authDb->exec("ALTER TABLE alert_scan_checkpoint ADD COLUMN ultimo_utc TEXT");
$ultimoUtc = (string)$authDb->querySingle("SELECT ultimo_utc FROM alert_scan_checkpoint WHERE id = 1");
if ($ultimoUtc === '') {
    $rid = (int)$authDb->querySingle("SELECT last_events_rowid FROM alert_scan_checkpoint WHERE id = 1");
    $ultimoUtc = (string)$eventsDb->querySingle("SELECT COALESCE(MAX(first_seen_utc), '') FROM events WHERE rowid <= $rid");
}

// Regole di notifica personalizzate (gestite in rules.php) — caricate una volta per run.
// La tabella potrebbe non esistere ancora se rules.php non è mai stata aperta dopo il deploy:
// allora nessuna regola. Ogni altro errore ferma la scansione, che si ripete al giro dopo.
$tabella = fn(string $nome): bool => (bool)$eventsDb->querySingle("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = '$nome'");
$alertRules = [];
if ($tabella('alert_rules')) {
    $resRules = $eventsDb->query("SELECT id, field, pattern, description FROM alert_rules");
    while ($r = $resRules->fetchArray(SQLITE3_ASSOC)) $alertRules[] = $r;
}

// Le liste d'interesse e i gruppi della watchlist che chiedono una notifica
$listeDaNotificare = watchlist_da_notificare($eventsDb);
// I voli in cerchio hanno gia' l'avviso del loro schema (1b): niente doppione
$listaCerchi = WATCHLIST_GRUPPI['comportamento'][0];
$colInteresse = interesse_disponibile($eventsDb) ? 'interest' : 'NULL';

$stmt = $eventsDb->prepare("SELECT rowid, hex, first_seen_utc, squawk, callsign, reg, model_t, $colInteresse AS interest FROM events WHERE first_seen_utc > ? ORDER BY first_seen_utc, rowid");
$stmt->bindValue(1, $ultimoUtc);
$res = $stmt->execute();

$maxUtc = $ultimoUtc;
$maxRowid = 0;
$newCount = 0;

$perAnomalie = [];
while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
    $newCount++;
    $perAnomalie[] = $row;
    $maxUtc = max($maxUtc, (string)$row['first_seen_utc']);
    $maxRowid = max($maxRowid, (int)$row['rowid']);
    $hex = $row['hex'];
    if (!$hex) continue;
    $cs = $row['callsign'];
    $chi = chiaveVelivolo($hex, $cs);

    // --- Watchlist: hex marcato ❓ che produce un nuovo evento ---
    $stmtM = $eventsDb->prepare("SELECT 1 FROM markers WHERE hex = ? AND emoji = '❓'");
    $stmtM->bindValue(1, $hex);
    if ($stmtM->execute()->fetchArray(SQLITE3_ASSOC) && !onCooldown($authDb, $chi, 'watchlist')) {
        avvisa($authDb, 'watchlist', $hex, $cs,
            'Contatto in watchlist rilevato: ' . hexLabel($eventsDb, $hex, $cs),
            'Nuovo evento alle ' . format_date_it($row['first_seen_utc']) . ' per un contatto contrassegnato "da tenere d\'occhio".',
            'watchlist');
    }

    // --- Emergency squawk: il silenzio vale per quel codice (un 7600 che diventa 7700 avvisa di nuovo) ---
    $squawk = trim((string)($row['squawk'] ?? ''));
    if (isset($emergencySquawks[$squawk]) && !onCooldown($authDb, $chi, 'emergency_squawk:' . $squawk)) {
        avvisa($authDb, 'emergency_squawk', $hex, $cs,
            'Squawk di emergenza ' . $squawk . ': ' . hexLabel($eventsDb, $hex, $cs),
            $emergencySquawks[$squawk] . ' — rilevato alle ' . format_date_it($row['first_seen_utc']) . '.',
            'emergency_squawk:' . $squawk);
    }

    // --- Volo d'interesse: un avviso per contatto, non piu' di uno all'ora ---
    $lista = (string)($row['interest'] ?? '');
    if ($lista !== '' && $lista !== $listaCerchi && isset($listeDaNotificare[$lista]) && !onCooldown($authDb, $chi, 'interest')
        && !watchlist_da_verificare($eventsDb, $hex, $row['reg'])) {   // attribuzione non verificata: niente avviso
        avvisa($authDb, 'interest', $hex, $cs,
            "Volo d'interesse (" . $lista . '): ' . hexLabel($eventsDb, $hex, $cs),
            'Contatto non militare seguito per scelta — rilevato alle ' . format_date_it($row['first_seen_utc']) . '.',
            'interest');
    }

    // --- Rare contact: prima apparizione assoluta di questo hex ---
    // (non per i voli d'interesse: hanno gia' il loro avviso, e la rarita' e'
    // pensata sul traffico militare)
    $stmtA = $eventsDb->prepare("SELECT first_seen_utc FROM aircraft WHERE hex = ?");
    $stmtA->bindValue(1, $hex);
    $aRow = $stmtA->execute()->fetchArray(SQLITE3_ASSOC);
    if ($lista === '' && $aRow && $aRow['first_seen_utc'] === $row['first_seen_utc']) {
        $stmtR = $eventsDb->prepare("SELECT rarity FROM rarity_cache WHERE hex = ?");
        $stmtR->bindValue(1, $hex);
        $rRow = $stmtR->execute()->fetchArray(SQLITE3_ASSOC);
        if ($rRow === false) {
            // Non ancora classificato (rarity_cache si ricostruisce una volta l'ora): rimando.
            $stmtP = $authDb->prepare("INSERT OR IGNORE INTO alert_rarity_pending (hex, events_rowid, first_seen_utc) VALUES (?, ?, ?)");
            $stmtP->bindValue(1, $hex);
            $stmtP->bindValue(2, (int)$row['rowid']);
            $stmtP->bindValue(3, $row['first_seen_utc']);
            $stmtP->execute();
        } elseif (in_array($rRow['rarity'], ['Mythic', 'Legendary'], true) && !onCooldown($authDb, $chi, 'rare_contact')) {
            // irripetibile, ma una scansione interrotta a meta' ricomincia dagli stessi eventi
            avvisa($authDb, 'rare_contact', $hex, $cs,
                'Contatto mai visto prima (' . $rRow['rarity'] . '): ' . hexLabel($eventsDb, $hex, $cs),
                'Prima apparizione registrata alle ' . format_date_it($row['first_seen_utc']) . '.',
                'rare_contact');
        }
    }

    // --- Regole di notifica personalizzate (rules.php): contatti attesi ma non ancora in database ---
    $fieldValues = [
        'hex' => $hex,
        'callsign' => (string)($row['callsign'] ?? ''),
        'reg' => (string)($row['reg'] ?? ''),
        'model_t' => (string)($row['model_t'] ?? ''),
    ];
    foreach ($alertRules as $rule) {
        $value = $fieldValues[$rule['field']] ?? '';
        if ($value === '' || !patternMatch($value, $rule['pattern'])) continue;
        $cooldownKey = 'custom_rule:' . $rule['id'];
        if (onCooldown($authDb, $chi, $cooldownKey)) continue;

        $desc = trim((string)($rule['description'] ?? ''));
        avvisa($authDb, 'custom_rule', $hex, $cs,
            'Regola corrispondente (' . $rule['field'] . ': ' . $rule['pattern'] . '): ' . hexLabel($eventsDb, $hex, $cs),
            ($desc !== '' ? $desc . ' — ' : '') . 'rilevato alle ' . format_date_it($row['first_seen_utc']) . '.',
            $cooldownKey);
    }
}

// --- 1b. Schemi di volo riconosciuti dal logger sulle tracce (tabella `schemi`) ---
// L'ingresso in un'area sorvegliata avvisa sempre: l'area l'ha disegnata e attivata
// l'analista. Orbite e circuiti sono frequenti (addestramento, attese): avvisano
// solo per i contatti che contano — voli d'interesse, watchlist (❓), rarità da
// Rare in su. Gli altri restano in archivio, visibili sulla mappa e nella scheda.
// Il segno «guardato fin qui» avanza solo quando l'avviso e' scritto, nella stessa transazione:
// prima avanzava comunque, e con il database occupato lo schema restava senza avviso per sempre.
$authDb->exec("INSERT OR IGNORE INTO alert_schemi_checkpoint (id, last_schema_id) VALUES (1, 0)");
$ultimoSchema = (int)$authDb->querySingle("SELECT last_schema_id FROM alert_schemi_checkpoint WHERE id = 1");
$maxSchema = $ultimoSchema;
$segnaSchema = fn(int $id) => $authDb->exec("UPDATE alert_schemi_checkpoint SET last_schema_id = $id WHERE id = 1");
if ($tabella('schemi')) try {
    $stS = $eventsDb->prepare("SELECT s.*, r.rarity, (SELECT 1 FROM markers m WHERE m.hex = s.hex AND m.emoji = '❓') AS watch
                               FROM schemi s LEFT JOIN rarity_cache r ON r.hex = s.hex WHERE s.id > ? ORDER BY s.id");
    $stS->bindValue(1, $ultimoSchema, SQLITE3_INTEGER);
    $resS = $stS->execute();
    while ($s = $resS->fetchArray(SQLITE3_ASSOC)) {
        $id = (int)$s['id'];
        $hex = (string)$s['hex'];
        $cs = $s['callsign'];
        $quota = $s['quota_ft'] !== null ? ', a circa ' . number_format((float)$s['quota_ft'], 0, ',', '.') . ' ft' : '';
        if ($s['tipo'] === 'area') {
            $chiave = 'pattern:area:' . $s['zona'];
            $titolo = 'Ingresso nell\'area «' . $s['zona'] . '»: ' . hexLabel($eventsDb, $hex, $cs);
            $dettaglio = 'Entrato alle ' . format_date_it($s['rilevato_utc']) . $quota . '.';
        } else {
            $conta = isset($listeDaNotificare[(string)$s['interest']]) || !empty($s['watch'])
                  || in_array($s['rarity'], ['Rare', 'Epic', 'Legendary', 'Mythic'], true);
            if (!$conta) { $maxSchema = $id; continue; }
            $chiave = 'pattern:giro';
            $nome = ['orbita' => 'Orbita', 'pettine' => 'Rilievo a pettine'][$s['tipo']] ?? 'Circuito';
            $titolo = $nome . ' in corso: ' . hexLabel($eventsDb, $hex, $cs);
            $dettaglio = 'Da ' . (int)$s['minuti'] . ' minuti entro ' . round((float)$s['raggio_nm']) . ' NM da '
                       . round((float)$s['lat'], 2) . ', ' . round((float)$s['lon'], 2) . $quota
                       . ' — rilevato alle ' . format_date_it($s['rilevato_utc']) . '.';
        }
        // Un caso probabilmente ordinario (attesa di un aereo di linea, volo scuola): l'avviso
        // resta, con la nota, ma di un tipo a parte: il canale lo pubblica solo se glielo si chiede
        $nota = trim((string)($s['nota'] ?? ''));
        if ($nota !== '') $dettaglio .= ' Nota: ' . $nota . '.';
        if (!onCooldown($authDb, chiaveVelivolo($hex, $cs), $chiave)) {
            avvisa($authDb, $nota !== '' ? 'pattern_dubbio' : 'pattern', $hex, $cs, $titolo, $dettaglio, $chiave, fn() => $segnaSchema($id));
        }
        $maxSchema = $id;
    }
    if ($maxSchema > $ultimoSchema) $segnaSchema($maxSchema);
} catch (Exception $e) {
    // non ferma gli altri avvisi, ma si dice: si riparte dal primo schema senza avviso
    fwrite(STDERR, '[WARN] schemi, riprovo dallo ' . ($maxSchema + 1) . ': ' . $e->getMessage() . "\n");
}

// --- 1c. Anomalie: contatti diversi dalle abitudini del velivolo (anomalie_lib.php) ---
// Un tipo di alert a parte: campanella, journal e, se la sua configurazione le chiede, il canale
// Telegram. Il picco di un operatore porta l'hex del velivolo che l'ha fatto scattare.
// Un errore qui non ferma gli altri avvisi.
try {
    if (!anomalie_disponibili($authDb)) {
        $n = anomalie_storico($eventsDb, $authDb, $ultimoUtc);
        echo "Anomalie: $n negli ultimi " . ANOMALIE_STORICO . " giorni, registrate senza avvisi.\n";
    }
    foreach (anomalie_esamina($eventsDb, $authDb, $perAnomalie) as $an) {
        create_alert('anomalia', $an['hex'] ?? $an['contatto'] ?? null, null,
            'Comportamento insolito: ' . ($an['hex'] ? hexLabel($eventsDb, $an['hex']) : 'operatore ' . $an['operatore']),
            ucfirst(implode('; inoltre ', $an['motivi'])) . ' — rilevato alle ' . format_date_it($an['quando']) . '.');
    }
} catch (Throwable $e) {
    fwrite(STDERR, '[WARN] anomalie: ' . $e->getMessage() . "\n");
}

// --- 2. Rivaluta le prime apparizioni in attesa di classificazione rarità ---
$pending = $authDb->query("SELECT hex, events_rowid, first_seen_utc, discovered_at FROM alert_rarity_pending");
while ($p = $pending->fetchArray(SQLITE3_ASSOC)) {
    $stmtR = $eventsDb->prepare("SELECT rarity FROM rarity_cache WHERE hex = ?");
    $stmtR->bindValue(1, $p['hex']);
    $rRow = $stmtR->execute()->fetchArray(SQLITE3_ASSOC);

    $stmtDel = $authDb->prepare("DELETE FROM alert_rarity_pending WHERE hex = ?");

    if ($rRow !== false) {
        if (in_array($rRow['rarity'], ['Mythic', 'Legendary'], true) && !onCooldown($authDb, $p['hex'], 'rare_contact')) {
            avvisa($authDb, 'rare_contact', $p['hex'], null,
                'Contatto mai visto prima (' . $rRow['rarity'] . '): ' . hexLabel($eventsDb, $p['hex']),
                'Prima apparizione registrata alle ' . format_date_it($p['first_seen_utc']) . '.',
                'rare_contact');
        }
        $stmtDel->bindValue(1, $p['hex']);
        $stmtDel->execute();
    } elseif ((time() - strtotime($p['discovered_at'] . ' UTC')) > RARITY_PENDING_MAX_HOURS * 3600) {
        $stmtDel->bindValue(1, $p['hex']);
        $stmtDel->execute();
    }
}

// --- 3. Aggiorna il checkpoint (dopo aver processato tutto, per idempotenza in caso di crash a metà) ---
// (il rowid si aggiorna ancora: tornando a una versione precedente gli avvisi non ripartono da capo)
$stmt = $authDb->prepare("UPDATE alert_scan_checkpoint SET ultimo_utc = ?, last_events_rowid = CASE WHEN ? > 0 THEN ? ELSE last_events_rowid END WHERE id = 1");
$stmt->bindValue(1, $maxUtc);
$stmt->bindValue(2, $maxRowid, SQLITE3_INTEGER);
$stmt->bindValue(3, $maxRowid, SQLITE3_INTEGER);
$stmt->execute();

// Parla solo se ha creato qualcosa: il logger che la lancia ha gia' detto
// quanti contatti ha registrato.
$creati = (int)$authDb->querySingle("SELECT COUNT(*) FROM alerts WHERE id > $primoAlert");
if ($creati > 0) {
    echo "Alert: {$creati} nuovi su {$newCount} eventi esaminati" . ($maxSchema > $ultimoSchema ? ' e ' . ($maxSchema - $ultimoSchema) . ' schemi' : '') . ".\n";
}
