<?php
// ia_coda_lib.php - La coda dell'analista locale: i lavori chiesti dalle pagine, che un
// computer con un modello (analista/analista.py) ritira via SSH con ia_coda.php e riconsegna.
// Il server non si collega a nessuno e nessuna porta si apre: e' l'analista che chiama.
require_once __DIR__ . '/percorsi.php';

if (!defined('IA_DB_PATH')) define('IA_DB_PATH', MILAIR_DATI . '/ia.db');
const IA_CODA_MAX = 20;                 // lavori in attesa, in tutto
const IA_SCADENZA_S = 900;              // un lavoro preso e mai riconsegnato torna in coda
const IA_TENTATIVI = 2;
const IA_VIVO_S = 120;                  // oltre, l'analista risulta spento
const IA_MAX_RISPOSTA = 40000;          // byte
const IA_STATI = ['attesa', 'corso', 'bozza', 'approvata', 'errore'];

function ia_db(): SQLite3 {
    static $db = null;
    if ($db) return $db;
    $nuovo = !is_file(IA_DB_PATH);
    $db = new SQLite3(IA_DB_PATH);
    $db->enableExceptions(true);
    $db->busyTimeout(5000);
    // lo scrivono sia il sito sia l'utente che lancia ia_coda.php (stesso gruppo)
    if ($nuovo) @chmod(IA_DB_PATH, 0660);
    $db->exec("CREATE TABLE IF NOT EXISTS lavori (
        id INTEGER PRIMARY KEY AUTOINCREMENT, tipo TEXT NOT NULL, oggetto TEXT NOT NULL, titolo TEXT NOT NULL, dati TEXT NOT NULL,
        stato TEXT NOT NULL DEFAULT 'attesa', tentativi INTEGER NOT NULL DEFAULT 0, utente INTEGER, chiesto INTEGER NOT NULL, preso INTEGER, finito INTEGER,
        modello TEXT, secondi INTEGER, risposta TEXT, errore TEXT, approvata_da TEXT, approvata INTEGER);
        CREATE INDEX IF NOT EXISTS lavori_stato ON lavori (stato, id);
        CREATE INDEX IF NOT EXISTS lavori_oggetto ON lavori (tipo, oggetto)");
    return $db;
}

function ia_db_fai(string $sql, array $val = []): SQLite3Result {
    $st = ia_db()->prepare($sql);
    foreach ($val as $k => $v) $st->bindValue($k, $v);
    return $st->execute();
}
function ia_db_riga(string $sql, array $val = []): ?array {
    return ia_db_fai($sql, $val)->fetchArray(SQLITE3_ASSOC) ?: null;
}

/** Mette in coda; se lo stesso testo e' gia' in attesa torna quello. null = coda piena. */
function ia_accoda(string $tipo, string $oggetto, string $titolo, string $dati, ?int $utente): ?int {
    $db = ia_db();
    $db->exec('BEGIN IMMEDIATE');
    try {
        // la riga «Estratti il …» cambia a ogni minuto: non basta a farne un altro lavoro
        $c = ia_db_riga("SELECT id FROM lavori WHERE stato IN ('attesa', 'corso') AND tipo = :t AND oggetto = :o AND utente IS :u AND abs(length(dati) - :l) < 3 AND substr(dati, -300) = :f",
            [':t' => $tipo, ':o' => $oggetto, ':u' => $utente, ':l' => mb_strlen($dati), ':f' => mb_substr($dati, -300)]);
        $id = $c['id'] ?? null;
        if ($id === null && (int)$db->querySingle("SELECT COUNT(*) FROM lavori WHERE stato IN ('attesa', 'corso')") < IA_CODA_MAX) {
            ia_db_fai('INSERT INTO lavori (tipo, oggetto, titolo, dati, utente, chiesto) VALUES (:t, :o, :n, :d, :u, :q)',
                [':t' => $tipo, ':o' => $oggetto, ':n' => $titolo, ':d' => $dati, ':u' => $utente, ':q' => time()]);
            $id = $db->lastInsertRowID();
        }
        $db->exec('COMMIT');
        return $id;
    } catch (Throwable $e) { @$db->exec('ROLLBACK'); throw $e; }
}

/** Il segno di vita sta in RAM: arriva ogni minuto, e sul disco sarebbero 1.440 scritture al giorno per niente. */
function ia_segna_vivo(string $stato, ?string $modello): void {
    $f = MILAIR_RAM . '/analista.json';
    $prima = json_decode((string)@file_get_contents($f), true);
    @file_put_contents("$f.tmp", json_encode(['visto' => time(), 'stato' => $stato, 'modello' => $modello ?? $prima['modello'] ?? null]));
    @chmod("$f.tmp", 0660);
    @rename("$f.tmp", $f);
}
/** ['stato' => 'spento'|'pronto'|'lavora'|'occupato', 'visto', 'modello']. */
function ia_analista(): array {
    $a = json_decode((string)@file_get_contents(MILAIR_RAM . '/analista.json'), true);
    if (!is_array($a) || !isset($a['visto'], $a['stato'])) $a = ['visto' => 0, 'stato' => 'spento', 'modello' => null];
    // mentre scrive non chiama: vale il tempo massimo di un lavoro
    if (time() - $a['visto'] > ($a['stato'] === 'lavora' ? IA_SCADENZA_S : IA_VIVO_S)) $a['stato'] = 'spento';
    return $a;
}

/** Il prossimo lavoro, segnato come preso; prima rimette in coda quelli rimasti a meta'. */
function ia_prendi(): ?array {
    $db = ia_db();
    $db->exec('BEGIN IMMEDIATE');
    try {
        ia_db_fai("UPDATE lavori SET stato = CASE WHEN tentativi >= :m THEN 'errore' ELSE 'attesa' END,
                          errore = CASE WHEN tentativi >= :m THEN 'L''analista non ha riconsegnato il lavoro' END, preso = NULL WHERE stato = 'corso' AND preso < :l",
            [':m' => IA_TENTATIVI, ':l' => time() - IA_SCADENZA_S]);
        $r = ia_db_riga("SELECT id, tipo, titolo, dati FROM lavori WHERE stato = 'attesa' ORDER BY id LIMIT 1");
        if ($r) ia_db_fai("UPDATE lavori SET stato = 'corso', preso = :p, tentativi = tentativi + 1 WHERE id = :i", [':p' => time(), ':i' => $r['id']]);
        $db->exec('COMMIT');
        return $r;
    } catch (Throwable $e) { @$db->exec('ROLLBACK'); throw $e; }
}

/** La riconsegna: una bozza, o un errore (che rimette in coda finche' ci sono tentativi). */
function ia_consegna(int $id, array $x): bool {
    $r = ia_db_riga("SELECT tentativi FROM lavori WHERE id = :i AND stato = 'corso'", [':i' => $id]);
    if (!$r) return false;
    $testo = trim(mb_strcut(mb_scrub((string)($x['risposta'] ?? '')), 0, IA_MAX_RISPOSTA));
    if ($testo === '') {
        $ancora = $r['tentativi'] < IA_TENTATIVI;
        ia_db_fai('UPDATE lavori SET stato = :s, errore = :e, preso = NULL, finito = :f WHERE id = :i',
            [':s' => $ancora ? 'attesa' : 'errore', ':e' => mb_substr(mb_scrub((string)($x['errore'] ?? 'risposta vuota')), 0, 300), ':f' => $ancora ? null : time(), ':i' => $id]);
        return true;
    }
    ia_db_fai("UPDATE lavori SET stato = 'bozza', risposta = :r, modello = :m, secondi = :s, errore = NULL, finito = :f WHERE id = :i",
        [':r' => $testo, ':m' => mb_substr((string)($x['modello'] ?? ''), 0, 80), ':s' => (int)($x['secondi'] ?? 0), ':f' => time(), ':i' => $id]);
    return true;
}
