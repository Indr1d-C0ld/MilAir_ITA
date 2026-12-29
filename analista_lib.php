<?php
// analista_lib.php - Le scritture dell'analista su un contatto (preferito, contrassegno, nota,
// correzioni): una regola sola per le pagine e per l'app Android. Chi chiama ha gia' controllato
// ruolo e CSRF. Un valore non ammesso lancia InvalidArgumentException con il motivo.
require_once __DIR__ . '/percorsi.php';

const CONTRASSEGNI = ['🔴','🟠','🟡','🟢','🔵','🟣','⚫','⚪','⭐','💡','🔥','❄️','🚨','❓','🚁','✈️','🛩️','🚀','🛰️','🌍','🌎','🌏','🔔','📌','📎','🗂️','🏁','🚩'];
const NOTA_MAX = 4000;

/** events.db in scrittura. */
function analista_db(): SQLite3 {
    $db = new SQLite3(EVENTS_DB_PATH);
    $db->enableExceptions(true);
    $db->busyTimeout(5000);
    return $db;
}

/** Un hex ICAO in minuscolo, com'e' scritto in archivio. */
function analista_hex(mixed $hex): string {
    $hex = is_string($hex) ? strtolower(trim($hex)) : '';
    if (!preg_match('/^[0-9a-f]{6}$/', $hex)) throw new InvalidArgumentException('hex non valido');
    return $hex;
}

function analista_esegui(SQLite3 $db, string $sql, array $valori): void {
    $st = $db->prepare($sql);
    foreach ($valori as $i => $v) $st->bindValue($i + 1, $v);
    $st->execute();
}

function preferito_imposta(SQLite3 $db, string $hex, bool $si): void {
    $db->exec("CREATE TABLE IF NOT EXISTS favorites (
        hex TEXT PRIMARY KEY,
        note TEXT,
        created_at TEXT DEFAULT CURRENT_TIMESTAMP
    )");
    analista_esegui($db, $si ? 'INSERT OR IGNORE INTO favorites (hex) VALUES (?)' : 'DELETE FROM favorites WHERE hex = ?', [$hex]);
}

/** $emoji: uno dei CONTRASSEGNI, o '' per toglierlo. */
function contrassegno_imposta(SQLite3 $db, string $hex, string $emoji): void {
    if ($emoji !== '' && !in_array($emoji, CONTRASSEGNI, true)) throw new InvalidArgumentException('emoji non valida');
    $db->exec("CREATE TABLE IF NOT EXISTS markers (
        hex TEXT PRIMARY KEY,
        emoji TEXT
    )");
    if ($emoji === '') analista_esegui($db, 'DELETE FROM markers WHERE hex = ?', [$hex]);
    else analista_esegui($db, 'INSERT OR REPLACE INTO markers (hex, emoji) VALUES (?, ?)', [$hex, $emoji]);
}

/** Una nota vuota e' una nota tolta. */
function nota_imposta(SQLite3 $db, string $hex, string $nota): void {
    $nota = trim(str_replace("\r\n", "\n", $nota));
    if (mb_strlen($nota) > NOTA_MAX) throw new InvalidArgumentException('nota troppo lunga: al massimo ' . NOTA_MAX . ' caratteri');
    $db->exec("CREATE TABLE IF NOT EXISTS notes (hex TEXT PRIMARY KEY, note TEXT)");
    if ($nota === '') analista_esegui($db, 'DELETE FROM notes WHERE hex = ?', [$hex]);
    else analista_esegui($db, 'INSERT OR REPLACE INTO notes (hex, note) VALUES (?, ?)', [$hex, $nota]);
}

/** Marche, nominativo o modello scritti dall'analista: lettere, cifre e trattino (il modello anche _), al massimo 12. */
function analista_codice(string $campo, mixed $valore): string {
    $v = is_string($valore) ? strtoupper(trim($valore)) : '';
    if ($v !== '' && !preg_match($campo === 'model_t' ? '/^[A-Z0-9_-]{1,12}$/' : '/^[A-Z0-9-]{1,12}$/', $v))
        throw new InvalidArgumentException("$campo non valido: solo lettere, cifre e trattino, al massimo 12 caratteri");
    return $v;
}

/** $campi: reg, callsign, model_t; uno vuoto lascia com'e' la correzione di prima. */
function correzione_imposta(SQLite3 $db, string $hex, array $campi): void {
    $v = [];
    foreach (['reg', 'callsign', 'model_t'] as $c) $v[$c] = analista_codice($c, $campi[$c] ?? '') ?: null;
    if (!array_filter($v)) return;
    $db->exec("CREATE TABLE IF NOT EXISTS manual_overrides (
        hex TEXT PRIMARY KEY,
        reg TEXT,
        callsign TEXT,
        model_t TEXT,
        updated_at TEXT DEFAULT CURRENT_TIMESTAMP
    )");
    analista_esegui($db, "INSERT INTO manual_overrides (hex, reg, callsign, model_t, updated_at)
        VALUES (?, ?, ?, ?, CURRENT_TIMESTAMP)
        ON CONFLICT(hex) DO UPDATE SET
            reg      = COALESCE(excluded.reg, manual_overrides.reg),
            callsign = COALESCE(excluded.callsign, manual_overrides.callsign),
            model_t  = COALESCE(excluded.model_t, manual_overrides.model_t),
            updated_at = CURRENT_TIMESTAMP", [$hex, $v['reg'], $v['callsign'], $v['model_t']]);
}

function correzione_togli(SQLite3 $db, string $hex): void {
    if ($db->querySingle("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'manual_overrides'"))
        analista_esegui($db, 'DELETE FROM manual_overrides WHERE hex = ?', [$hex]);
}
