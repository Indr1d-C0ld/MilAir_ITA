#!/usr/bin/env php
<?php
require_once __DIR__ . '/percorsi.php';
if (php_sapi_name() !== 'cli') { http_response_code(403); exit; }

/**
 * Ricalcola la cache di rarità (rarity_cache). La lancia flight_mil_ita.py
 * ogni volta che registra contatti nuovi; si puo' lanciare anche a mano.
 *
 * Sistema di rarità composita, ispirato ai loot table dei GdR: a differenza
 * di un vero drop table (dove la rarità è una regola fissa decisa a monte),
 * qui non possiamo "autorare" a mano una probabilità per ciascun aeromobile —
 * la deriviamo da tre segnali osservati, ciascuno convertito in "punti
 * rarità" (0-5, più alto = più raro) tramite la stessa scala a soglie fisse
 * su "quanti elementi condividono questo stesso valore":
 *
 *   - seen_count: quante volte abbiamo avvistato QUESTO hex (peso doppio:
 *     è il segnale primario, riflette direttamente il comportamento osservato)
 *   - operatore: quanti hex condividono lo stesso codice operatore/forza
 *     aerea a 3 lettere derivato dal callsign (peso singolo, modificatore)
 *   - nazionalità: quanti hex condividono lo stesso codice paese (peso
 *     singolo, modificatore)
 *
 * I punti si sommano in un punteggio composito (0-20), che decide la fascia
 * finale tramite SOGLIE FISSE (non percentili sulla popolazione corrente) —
 * un vero drop table non retrocede un oggetto Leggendario a Comune solo
 * perché il gruppo ha trovato altri 50 oggetti dopo, e questa logica fa lo
 * stesso: la fascia di un hex resta stabile nel tempo (a parità di
 * seen_count/operatore/nazionalità), non viene ricalcolata "relativamente"
 * a cosa c'è oggi nel database.
 *
 * Le soglie sono state calibrate sulla distribuzione reale del database al
 * 28/08/2026 (532 hex): vanno probabilmente ritoccate in futuro quando
 * l'archivio sarà molto più maturo (esattamente come un drop table di un
 * gioco viene ribilanciato tra una patch e l'altra) — non è previsto un
 * ricalcolo automatico, è una scelta deliberata.
 */

require_once __DIR__ . '/geo_lib.php';

$dbPath = EVENTS_DB_PATH;
$db = new SQLite3($dbPath);
$db->enableExceptions(true);
// events.db non usa WAL (scelta deliberata: lo scrivono sia il logger sia
// Apache, e i file -wal/-shm resterebbero con il proprietario sbagliato).
// Storicamente la ricostruzione della cache (DELETE + ~750 INSERT) collideva
// con l'import del CSV, che girava alla stessa ora.
//
// Storia del problema: senza busyTimeout falliva il 73% delle esecuzioni orarie;
// con busyTimeout(5000) + "BEGIN TRANSACTION" falliva ancora il 56% (165 successi
// contro 212 "database is locked" in rarity.log). Il motivo è che BEGIN TRANSACTION
// è DEFERRED: il lock di scrittura viene richiesto solo alla prima INSERT/DELETE,
// e in quel punto SQLite può restituire SQLITE_BUSY senza nemmeno invocare il busy
// handler (non può attendere senza rischiare un deadlock). BEGIN IMMEDIATE invece
// acquisisce subito il lock di scrittura, dove il busy handler si applica davvero.
// Per confronto: alert_scan.php gira ogni 5 min sullo stesso database e non è mai
// fallito, perché apre events.db in sola lettura.
$db->busyTimeout(30000);

$db->exec("CREATE TABLE IF NOT EXISTS rarity_cache (hex TEXT PRIMARY KEY, seen_count INTEGER, rarity TEXT, composite_score INTEGER)");
// Migrazione idempotente: aggiunge la colonna se la cache esisteva già dalla versione precedente (solo percentili).
$hasScoreCol = false;
$cols = $db->query("PRAGMA table_info(rarity_cache)");
while ($c = $cols->fetchArray(SQLITE3_ASSOC)) {
    if ($c['name'] === 'composite_score') { $hasScoreCol = true; break; }
}
// finalize() OBBLIGATORIO: il break sopra interrompe la lettura a metà, e una
// query non completata né finalizzata tiene aperta la transazione di lettura
// (lock SHARED) finché lo script non termina. Con il BEGIN IMMEDIATE più sotto,
// che attende fino a 30s il lock di scrittura, si creava un deadlock con
// csv_to_db.py: l'import teneva il lock di scrittura e al commit aspettava che
// questo script rilasciasse la lettura; questo script aspettava l'import. Ne
// usciva l'import, al timeout di 5s, con "database is locked" — ogni ora, allo
// scoccare delle :00 quando partono entrambi (104 volte fra il 15 e il 23/09).
// Riprodotto e verificato in modo deterministico su una copia del database.
$cols->finalize();
if (!$hasScoreCol) {
    $db->exec("ALTER TABLE rarity_cache ADD COLUMN composite_score INTEGER");
}
/**
 * Converte la dimensione di un gruppo (quanti elementi condividono questo
 * stesso valore) in punti rarità 0-5: più piccolo il gruppo, più alto il
 * punteggio. Soglie fisse, non ricalcolate sulla popolazione — stesso
 * principio per tutti e tre i fattori (seen_count, operatore, nazionalità).
 */
function rarityPoints($groupSize) {
    if ($groupSize <= 1)  return 5;
    if ($groupSize == 2)  return 4;
    if ($groupSize <= 4)  return 3;
    if ($groupSize <= 9)  return 2;
    if ($groupSize <= 19) return 1;
    return 0;
}

// --- Passata 1: raccogli i dati e conta le dimensioni dei gruppi ----------
// Regole personalizzate di nazionalità: stessa fonte usata da index.php, map.php
// e stats.php. Senza di esse la nazionalità qui calcolata divergerebbe da quella
// mostrata all'utente, falsando il punteggio di rarità (vedi getCountryCode()).
$customRules = loadCountryRules($db); // geo_lib.php: unica fonte, ordine = precedenza

$rows = [];
$operatorCounts = [];
$countryCounts = [];
// L'operatore come lo mostra la tabella: dal nominativo, da una regola o dallo
// storico del velivolo (geo_lib.php). Prima contava solo il nominativo, e un
// elicottero che vola come VOLPE valeva «operatore ignoto» pur avendone uno.
$operatorRules = loadOperatorRules($db);
$operatorHistory = loadOperatorHistory($db, $operatorRules);
$res = $db->query("SELECT hex, seen_count, reg, callsign, model_t FROM aircraft");
while ($r = $res->fetchArray(SQLITE3_ASSOC)) {
    [$op] = resolveOperator($r['hex'], $r['callsign'], $r['reg'], $r['model_t'], $operatorRules, $operatorHistory);
    $cc = getCountryCode($r['hex'], $r['reg'], $r['callsign'], $customRules);
    $r['op'] = $op;
    $r['cc'] = $cc;
    if ($op !== null) {
        $operatorCounts[$op] = ($operatorCounts[$op] ?? 0) + 1;
    }
    $countryCounts[$cc] = ($countryCounts[$cc] ?? 0) + 1;
    $rows[] = $r;
}
// Stessa precauzione per le altre letture, anche se completate: SQLite non
// garantisce che un'istruzione arrivata in fondo rilasci subito il lock finché
// non viene resettata o finalizzata. Prima di chiedere il lock di scrittura,
// nessuna lettura deve restare aperta.
$res->finalize(); // (le regole di nazionalità le legge e finalizza loadCountryRules())

// --- Passata 2: punteggio composito e fascia finale ------------------------
// Soglie sul punteggio composito (0-20 = seen_count[0-5]*2 + operatore[0-5] + nazionalità[0-5]),
// calibrate sulla distribuzione reale del 28/08/2026 per dare una curva discendente
// "da loot table": Common la fascia più popolata, Mythic genuinamente eccezionale.
function rarityTier($score) {
    if ($score >= 18) return 'Mythic';
    if ($score >= 16) return 'Legendary';
    if ($score >= 14) return 'Epic';
    if ($score >= 12) return 'Rare';
    if ($score >= 9)  return 'Uncommon';
    return 'Common';
}

// La cache nuova, calcolata in memoria; poi si scrive SOLO cio' che e' cambiato.
// Prima si cancellava e si reinseriva l'intera tabella ogni ora, anche quando
// nessun contatto nuovo era arrivato: ~1.000 righe riscritte a vuoto. La
// rarita' dipende solo dai conteggi degli avvistamenti, quindi cambia solo
// quando il logger registra qualcosa (ed e' il logger a lanciare questo script).
$tierCounts = ['Mythic' => 0, 'Legendary' => 0, 'Epic' => 0, 'Rare' => 0, 'Uncommon' => 0, 'Common' => 0];
$nuova = [];
foreach ($rows as $r) {
    $scPts = rarityPoints((int)$r['seen_count']);
    // Operatore non ricavabile (né dal nominativo, né da regole o storico): punteggio
    // neutro (metà scala), per non premiare né penalizzare un formato di callsign atipico.
    $opPts = $r['op'] !== null ? rarityPoints($operatorCounts[$r['op']]) : 2.5;
    $ccPts = rarityPoints($countryCounts[$r['cc']]);

    $composite = (int) round($scPts * 2 + $opPts + $ccPts);
    $tier = rarityTier($composite);
    $tierCounts[$tier]++;
    $nuova[$r['hex']] = [(int)$r['seen_count'], $tier, $composite];
}

$vecchia = [];
$res = $db->query("SELECT hex, seen_count, rarity, composite_score FROM rarity_cache");
while ($v = $res->fetchArray(SQLITE3_ASSOC)) {
    $vecchia[$v['hex']] = [(int)$v['seen_count'], $v['rarity'], (int)$v['composite_score']];
}
$res->finalize();   // niente lettura aperta mentre si chiede il lock di scrittura
$cambiate = array_filter($nuova, fn($v, $hex) => ($vecchia[$hex] ?? null) !== $v, ARRAY_FILTER_USE_BOTH);
$tolte = array_diff_key($vecchia, $nuova);

if (!$cambiate && !$tolte) {
    exit(0);   // niente da scrivere, niente da dire
}

// Scrittura in transazione, con ritentativi: se il logger o una pagina web
// stanno scrivendo proprio adesso, aspettare e riprovare è preferibile sia a
// fallire sia a lasciare la vecchia cache senza dirlo.
$maxAttempts = 3;
for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
    try {
        // BEGIN IMMEDIATE (non DEFERRED): acquisisce subito il lock di scrittura,
        // l'unico punto in cui busyTimeout viene effettivamente rispettato.
        $db->exec("BEGIN IMMEDIATE");
        $del = $db->prepare("DELETE FROM rarity_cache WHERE hex = ?");
        foreach (array_keys($tolte) as $hex) {
            $del->bindValue(1, $hex, SQLITE3_TEXT);
            $del->execute();
            $del->reset();
        }
        $stmt = $db->prepare("INSERT OR REPLACE INTO rarity_cache (hex, seen_count, rarity, composite_score) VALUES (?, ?, ?, ?)");
        foreach ($cambiate as $hex => [$seen, $tier, $composite]) {
            $stmt->bindValue(1, $hex, SQLITE3_TEXT);
            $stmt->bindValue(2, $seen, SQLITE3_INTEGER);
            $stmt->bindValue(3, $tier, SQLITE3_TEXT);
            $stmt->bindValue(4, $composite, SQLITE3_INTEGER);
            $stmt->execute();
            $stmt->reset();
        }
        $db->exec("COMMIT");
        break; // riuscito
    } catch (Exception $e) {
        // Il ROLLBACK va protetto a sua volta: con enableExceptions(true) un
        // "cannot rollback - no transaction is active" (caso tipico quando è
        // stato proprio il BEGIN a fallire) lancerebbe una NUOVA eccezione,
        // che sfuggirebbe a questo catch mascherando l'errore originale.
        try { $db->exec("ROLLBACK"); } catch (Exception $ignored) {}
        if ($attempt < $maxAttempts) {
            sleep(5 * $attempt); // backoff: 5s, poi 10s
            continue;
        }
        fwrite(STDERR, date('c') . " update_rarity: cache NON aggiornata dopo $maxAttempts tentativi: "
            . $e->getMessage() . " (la cache precedente resta valida)\n");
        exit(1);
    }
}

$count = array_sum($tierCounts);
echo date('Y-m-d H:i:s') . " Rarità: " . count($cambiate) . " hex cambiati, " . count($tolte) . " tolti, $count classificati ("
    . implode(', ', array_map(fn($t, $n) => "$t $n", array_keys($tierCounts), $tierCounts)) . ").\n";
