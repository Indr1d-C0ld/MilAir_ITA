<?php
// anomalie_lib.php - Un velivolo fa qualcosa che non aveva mai fatto. Ogni contatto si
// confronta solo con la storia precedente dello stesso velivolo (o, per i picchi, dello
// stesso operatore). Sono indizi, non accuse: un prefisso nuovo puo' essere un nominativo
// «paravento» o un cambio di missione. Nessun contatto si modifica o si nasconde.
//
// Le chiama alert_scan.php; le mostrano anomalie.php e la scheda, solo dopo il login.
// Soglie provate sui 30 giorni fino al 22/12/2026: 2-3 segnalazioni al giorno in tutto.
// Esclusi gli indirizzi condivisi (000001...): li usano velivoli diversi, senza abitudini proprie.
require_once __DIR__ . '/percorsi.php';

const ANOMALIE_TIPI = [
    'nominativo' => '🏷️ Nominativo insolito',
    'muto'       => '🔇 Senza nominativo',
    'assenza'    => '⏳ Ritorno dopo lunga assenza',
    'orario'     => '🕒 Orario mai visto',
    'picco'      => '📈 Picco di un operatore',
];
const ANOMALIE_CONTATTI = 20;            // contatti con nominativo prima di dire «di solito»
const ANOMALIE_PREVALENTE = 0.9;         // ... e quota del prefisso abituale
const ANOMALIE_MUTO = 7200;              // secondi: due rilevamenti muti di fila sono lo stesso silenzio
const ANOMALIE_GIORNI = 8;               // giorni di attivita' prima di parlare di assenza
const ANOMALIE_ASSENZA = 14;             // giorni di raccolta senza vederlo, almeno
const ANOMALIE_ASSENZA_VOLTE = 3;        // ... e almeno tante volte la sua assenza piu' lunga
const ANOMALIE_CONTATTI_ORARIO = 30;     // contatti prima di dire «mai a quest'ora» (+-2 ore)
const ANOMALIE_PICCO_VELIVOLI = 5;       // velivoli di un operatore in un giorno, almeno
const ANOMALIE_PICCO_GIORNI = 28;        // giorni di raccolta di confronto (almeno 20)
const ANOMALIE_SILENZIO = 86400;         // la stessa anomalia dello stesso velivolo una volta al giorno
const ANOMALIE_STORICO = 30;             // giorni ricostruiti alla prima esecuzione, senza avvisi

/** Le lettere iniziali del nominativo («IAM1482» -> «IAM»); senza lettere, il nominativo intero. */
function anomalie_prefisso(string $cs): string {
    return preg_match('/^[A-Z]+/', $cs, $m) ? $m[0] : $cs;
}

function anomalie_epoch(string $utc): int {
    return strtotime(str_replace(' UTC', '', $utc) . ' UTC') ?: 0;
}

function anomalie_ora(int $t): int {
    static $tz = null, $note = [];
    $tz ??= new DateTimeZone('Europe/Rome');
    return $note[intdiv($t, 3600)] ??= (int)(new DateTime('@' . $t))->setTimezone($tz)->format('G');
}

/** Un contatto pronto per i confronti: ora, giorno UTC, nominativo e prefisso. */
function anomalie_voce(int $t, string $cs): array {
    return ['t' => $t, 'g' => gmdate('Y-m-d', $t), 'cs' => $cs, 'p' => $cs === '' ? '' : anomalie_prefisso($cs)];
}

/**
 * Le anomalie di un contatto. $storia: i contatti precedenti dello stesso hex, in ordine
 * (anomalie_voce). $giorni: 'YYYY-MM-DD' => numero d'ordine dei
 * giorni con dati, cosi' un buco di raccolta non passa per un'assenza.
 * Ritorna ['tipo' => 'motivo in chiaro'].
 */
function anomalie_contatto(array $storia, int $t, string $cs, array $giorni): array {
    $out = [];
    $n = count($storia);
    $prefissi = [];
    $conNome = 0;
    foreach ($storia as $s) if ($s['cs'] !== '') { $conNome++; $prefissi[$s['p']] = ($prefissi[$s['p']] ?? 0) + 1; }
    arsort($prefissi);
    if ($conNome >= ANOMALIE_CONTATTI) {
        $solito = (string)array_key_first($prefissi);
        $volte = $prefissi[$solito];
        if ($cs !== '' && !isset($prefissi[anomalie_prefisso($cs)]) && $volte >= ANOMALIE_PREVALENTE * $conNome) {
            $out['nominativo'] = "usa $cs; di solito $solito ($volte volte su $conNome)";
        } elseif ($cs === '') {
            // Al primo rilevamento il nominativo spesso manca solo perche' non e' ancora stato
            // ricevuto: conta il secondo di fila, e solo se non era mai successo prima
            $muto = fn(int $i) => $storia[$i]['cs'] === '' && ($i + 1 < $n ? $storia[$i + 1]['t'] : $t) - $storia[$i]['t'] <= ANOMALIE_MUTO;
            $gia = false;
            for ($i = 0; $i < $n - 1 && !$gia; $i++) $gia = $storia[$i + 1]['cs'] === '' && $muto($i);
            if (!$gia && $muto($n - 1)) {
                $out['muto'] = 'vola senza nominativo da ' . round(($t - $storia[$n - 1]['t']) / 60) . " minuti almeno; in $n contatti non era mai successo (di solito $solito)";
            }
        }
    }
    $attivi = [];
    foreach ($storia as $s) if (isset($giorni[$s['g']])) $attivi[$giorni[$s['g']]] = true;
    $attivi = array_keys($attivi);
    sort($attivi);
    $oggi = $giorni[gmdate('Y-m-d', $t)] ?? null;
    if ($oggi !== null && count($attivi) >= ANOMALIE_GIORNI) {
        $lunga = 1;
        for ($i = 1; $i < count($attivi); $i++) $lunga = max($lunga, $attivi[$i] - $attivi[$i - 1]);
        $assente = $oggi - end($attivi);
        if ($assente >= ANOMALIE_ASSENZA && $assente >= ANOMALIE_ASSENZA_VOLTE * $lunga) {
            $out['assenza'] = "torna dopo $assente giorni; la sua assenza più lunga era di $lunga";
        }
    }
    if ($n >= ANOMALIE_CONTATTI_ORARIO) {
        $ora = anomalie_ora($t);
        $vicino = false;
        foreach ($storia as $s) {
            $d = abs(anomalie_ora($s['t']) - $ora);
            if (min($d, 24 - $d) <= 2) { $vicino = true; break; }
        }
        if (!$vicino) $out['orario'] = "vola alle " . sprintf('%02d', $ora) . " circa (ora italiana); in $n contatti mai entro due ore da quest'orario";
    }
    return $out;
}

/** Molti piu' velivoli del solito per un operatore? $giornalieri: velivoli al giorno nei giorni di confronto. */
function anomalie_picco(int $oggi, array $giornalieri): ?float {
    if ($oggi < ANOMALIE_PICCO_VELIVOLI || count($giornalieri) < 20) return null;
    $media = array_sum($giornalieri) / count($giornalieri);
    $var = array_sum(array_map(fn($x) => ($x - $media) ** 2, $giornalieri)) / count($giornalieri);
    return $oggi > $media + 3 * max(1, sqrt($var)) ? $media : null;
}

function anomalie_disponibili(SQLite3 $auth): bool {
    return (bool)$auth->querySingle("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'anomalie'");
}

/**
 * Le anomalie di un gruppo di eventi (righe con first_seen_utc, hex, callsign, in ordine):
 * le registra e ritorna quelle nuove, una voce per contatto con tutti i suoi motivi.
 * I conti si fanno prima, a database libero; la transazione serve solo a scrivere.
 */
function anomalie_esamina(SQLite3 $db, SQLite3 $auth, array $eventi): array {
    $c = anomalie_disponibili($auth);
    $giorni = [];
    if ($eventi) {
        $r = $db->query("SELECT DISTINCT substr(first_seen_utc, 1, 10) AS g FROM main.events ORDER BY g");
        while ($x = $r->fetchArray(SQLITE3_NUM)) $giorni[$x[0]] = count($giorni);
    }
    $elenco = array_keys($giorni);

    $stH = $db->prepare("SELECT first_seen_utc, callsign FROM main.events WHERE hex = :h ORDER BY first_seen_utc");
    $stO = $db->prepare("SELECT substr(first_seen_utc, 1, 10) AS g, hex, MIN(first_seen_utc) FROM main.events
                         WHERE first_seen_utc >= :da AND callsign GLOB :op GROUP BY g, hex");
    $visto = $c ? $auth->prepare("SELECT MAX(rilevata_utc) FROM anomalie WHERE COALESCE(hex, operatore) = :k AND tipo = :t AND rilevata_utc <= :fino") : null;
    $righe = [];
    $ultima = [];
    $registra = function (string $quando, ?string $hex, ?string $op, string $tipo, string $cs, string $motivo) use ($visto, &$righe, &$ultima): bool {
        $k = ($hex ?? $op) . '|' . $tipo;
        if (!isset($ultima[$k])) {
            $ultima[$k] = '';
            if ($visto) {
                foreach ([':k' => $hex ?? $op, ':t' => $tipo, ':fino' => $quando] as $n => $v) $visto->bindValue($n, $v);
                $ultima[$k] = (string)$visto->execute()->fetchArray(SQLITE3_NUM)[0];
                $visto->reset();
            }
        }
        // per un operatore vale il giorno, per un velivolo le ultime 24 ore
        if ($ultima[$k] !== '' && ($op !== null ? substr($ultima[$k], 0, 10) === substr($quando, 0, 10)
                                                : anomalie_epoch($quando) - anomalie_epoch($ultima[$k]) < ANOMALIE_SILENZIO)) return false;
        $ultima[$k] = $quando;
        $righe[] = [$quando, $hex, $op, $tipo, $cs, $motivo];
        return true;
    };

    $storie = [];
    $operatori = [];
    $nuove = [];
    foreach ($eventi as $e) {
        $hex = (string)$e['hex'];
        $cs = strtoupper(trim((string)($e['callsign'] ?? '')));
        $quando = (string)$e['first_seen_utc'];
        if ($hex !== '' && !hex_condiviso($hex)) {
            if (!isset($storie[$hex])) {
                $storie[$hex] = [];
                $stH->bindValue(':h', $hex);
                $r = $stH->execute();
                while ($x = $r->fetchArray(SQLITE3_NUM)) $storie[$hex][] = ['q' => $x[0]] + anomalie_voce(anomalie_epoch($x[0]), strtoupper(trim((string)$x[1])));
            }
            $prima = [];
            foreach ($storie[$hex] as $s) { if ($s['q'] >= $quando) break; $prima[] = $s; }
            $motivi = array_filter(anomalie_contatto($prima, anomalie_epoch($quando), $cs, $giorni),
                fn($m, $tipo) => $registra($quando, $hex, null, $tipo, $cs, $m), ARRAY_FILTER_USE_BOTH);
            if ($motivi) $nuove[] = ['hex' => $hex, 'operatore' => null, 'quando' => $quando, 'motivi' => $motivi];
        }
        if (preg_match('/^([A-Z]{3})\d/', $cs, $m)) {
            $op = $m[1];
            $g = substr($quando, 0, 10);
            if (!isset($operatori[$op])) {
                $operatori[$op] = [];
                $stO->bindValue(':da', $elenco[max(0, $giorni[$g] - ANOMALIE_PICCO_GIORNI)]);
                $stO->bindValue(':op', $op . '[0-9]*');
                $r = $stO->execute();
                while ($x = $r->fetchArray(SQLITE3_NUM)) $operatori[$op][$x[0]][] = $x[2];
            }
            $oggi = count(array_filter($operatori[$op][$g] ?? [], fn($q) => $q <= $quando));
            if ($oggi < ANOMALIE_PICCO_VELIVOLI) continue;
            $i = $giorni[$g];
            $confronto = array_slice($elenco, max(0, $i - ANOMALIE_PICCO_GIORNI), min($i, ANOMALIE_PICCO_GIORNI));
            $media = anomalie_picco($oggi, array_map(fn($x) => count($operatori[$op][$x] ?? []), $confronto));
            if ($media === null) continue;
            $motivo = "$oggi velivoli $op in un giorno; di solito " . str_replace('.', ',', (string)round($media, 1));
            if ($registra($quando, null, $op, 'picco', $cs, $motivo)) $nuove[] = ['hex' => null, 'operatore' => $op, 'quando' => $quando, 'motivi' => ['picco' => $motivo]];
        }
    }
    if ($c && !$righe) return [];

    $auth->exec('BEGIN IMMEDIATE');
    try {
        $auth->exec("CREATE TABLE IF NOT EXISTS anomalie (
            id INTEGER PRIMARY KEY AUTOINCREMENT, rilevata_utc TEXT NOT NULL, hex TEXT, operatore TEXT,
            tipo TEXT NOT NULL, callsign TEXT, motivo TEXT NOT NULL)");
        $auth->exec("CREATE INDEX IF NOT EXISTS idx_anomalie_hex ON anomalie(hex, tipo, rilevata_utc)");
        $auth->exec("CREATE INDEX IF NOT EXISTS idx_anomalie_quando ON anomalie(rilevata_utc)");
        $ins = $auth->prepare("INSERT INTO anomalie (rilevata_utc, hex, operatore, tipo, callsign, motivo) VALUES (?, ?, ?, ?, ?, ?)");
        foreach ($righe as $riga) {
            foreach ($riga as $i => $v) $ins->bindValue($i + 1, $v);
            $ins->execute();
            $ins->reset();
        }
        $auth->exec('COMMIT');
    } catch (Throwable $e) {
        $auth->exec('ROLLBACK');
        throw $e;
    }
    return $nuove;
}

/** La prima volta: gli ultimi ANOMALIE_STORICO giorni, registrati senza avvisi. Ritorna quante. */
function anomalie_storico(SQLite3 $db, SQLite3 $auth, string $fino): int {
    $st = $db->prepare("SELECT first_seen_utc, hex, callsign FROM main.events WHERE first_seen_utc >= :da AND first_seen_utc <= :fino ORDER BY first_seen_utc, rowid");
    $st->bindValue(':da', gmdate('Y-m-d H:i:s', (anomalie_epoch($fino) ?: time()) - ANOMALIE_STORICO * 86400));
    $st->bindValue(':fino', $fino);
    $r = $st->execute();
    $ev = [];
    while ($x = $r->fetchArray(SQLITE3_ASSOC)) $ev[] = $x;
    anomalie_esamina($db, $auth, $ev);
    return (int)$auth->querySingle("SELECT COUNT(*) FROM anomalie");
}
