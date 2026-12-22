<?php
// stazione_lib.php - La nostra stazione ADS-B: configurazione, chi la puo' vedere, a quali
// voli ha contribuito. I dati li scrive il logger (classe Stazione) in tracce.db.
//
// MILAIR_DATI/stazione.json, facoltativo e mai nel repo:
//   {"url": "http://192.168.1.10/tar1090", "nome": "La nostra stazione", "visibile": "admin"}
// "visibile": "admin" (di base), "utenti" (dopo il login) o "tutti". Attenzione: l'insieme
// dei voli e delle zone ricevute racconta dove sta l'antenna, cioe' di solito casa.
require_once __DIR__ . '/percorsi.php';

function stazione_conf(): ?array {
    static $c = false;
    if ($c === false) {
        $j = json_decode((string)@file_get_contents(MILAIR_DATI . '/stazione.json'), true);
        $c = is_array($j) && is_string($j['url'] ?? null) && preg_match('#^https?://#', $j['url']) ? [
            'nome' => is_string($j['nome'] ?? null) ? mb_substr(trim($j['nome']), 0, 60) : '',
            'visibile' => in_array($j['visibile'] ?? '', ['utenti', 'tutti'], true) ? $j['visibile'] : 'admin',
        ] : null;
    }
    return $c;
}

/** Chi guarda puo' vedere i dati della stazione? Senza configurazione, nessuno. */
function stazione_visibile(): bool {
    $c = stazione_conf();
    if (!$c) return false;
    return $c['visibile'] === 'tutti' || ($c['visibile'] === 'utenti' ? is_logged_in() : is_admin_corrente());
}

function stazione_db(): ?SQLite3 {
    if (!is_file(TRACKS_DB_PATH)) return null;
    $db = new SQLite3(TRACKS_DB_PATH, SQLITE3_OPEN_READONLY);
    $db->busyTimeout(3000);
    return $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name IN ('stazione_voli', 'stazione_ore', 'stazione_celle')") === 3 ? $db : null;
}

/** Per ogni hex, quando la stazione l'ha ricevuto l'ultima volta: per il distintivo in tabella. */
function stazione_ricevuti(array $hex): array {
    $hex = array_values(array_unique(array_filter(array_map(fn($h) => strtolower((string)$h), $hex), fn($h) => !hex_condiviso($h))));
    if (!$hex || !stazione_visibile() || !($db = stazione_db())) return [];
    $st = $db->prepare('SELECT hex, MAX(ultimo) AS u FROM stazione_voli WHERE hex IN (' . implode(',', array_fill(0, count($hex), '?')) . ') GROUP BY hex');
    foreach ($hex as $i => $h) $st->bindValue($i + 1, $h);
    $r = $st->execute();
    $fatti = [];
    while ($x = $r->fetchArray(SQLITE3_ASSOC)) $fatti[$x['hex']] = (int)$x['u'];
    return $fatti;
}

/** I voli di un velivolo ricevuti da noi: inizio del volo => minuti (un giro del logger al minuto). */
function stazione_voli_di(string $hex): array {
    if (!stazione_visibile() || !($db = stazione_db())) return [];
    $st = $db->prepare('SELECT inizio, giri FROM stazione_voli WHERE hex = :h ORDER BY inizio DESC LIMIT 200');
    $st->bindValue(':h', strtolower($hex));
    $r = $st->execute();
    $v = [];
    while ($x = $r->fetchArray(SQLITE3_NUM)) $v[(int)$x[0]] = (int)$x[1];
    return $v;
}

/** Lo stato di adesso, dal segno di vita del logger: [in linea?, velivoli, ultima risposta]. */
function stazione_adesso(): array {
    $j = json_decode((string)@file_get_contents(MILAIR_RAM . '/raccolta.json'), true);
    $f = is_array($j) && is_array($j['fonti']['stazione'] ?? null) ? $j['fonti']['stazione'] : [];
    $ok = (int)($f['ok'] ?? 0);
    return [$ok > time() - 300, (int)($f['n'] ?? 0), $ok];
}
