<?php
// token_lib.php - Le chiavi d'accesso dell'app Android (api.php). Una per dispositivo, nata da un
// login riuscito: 256 bit casuali che il server mostra una volta sola e conserva come impronta
// SHA-256. A differenza delle sessioni del sito non sta in RAM, quindi sopravvive ai riavvii.
// Decade se non si usa per 90 giorni, dopo un anno, se l'utente e' disattivato o cambia password.
require_once __DIR__ . '/auth.php';

const TOKEN_INATTIVO = 90 * 86400;
const TOKEN_MASSIMO = 365 * 86400;
const TOKEN_PER_UTENTE = 10;             // oltre, si toglie il meno usato

function token_prepara(SQLite3 $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS app_token (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL REFERENCES users(id),
        impronta TEXT NOT NULL UNIQUE,
        dispositivo TEXT NOT NULL DEFAULT '',
        pwfp TEXT NOT NULL,
        creato INTEGER NOT NULL,
        usato INTEGER NOT NULL
    )");
}

function token_disponibili(SQLite3 $db): bool {
    return (bool)$db->querySingle("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'app_token'");
}

/** Una chiave nuova per $utente (riga di users). Il valore si vede solo qui. */
function token_crea(array $utente, string $dispositivo): string {
    $db = get_auth_db();
    token_prepara($db);
    $chiave = 'milair_' . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $ora = time();
    $db->exec('BEGIN IMMEDIATE');
    try {
        $db->exec('DELETE FROM app_token WHERE usato < ' . ($ora - TOKEN_INATTIVO) . ' OR creato < ' . ($ora - TOKEN_MASSIMO));
        $st = $db->prepare('INSERT INTO app_token (user_id, impronta, dispositivo, pwfp, creato, usato) VALUES (?, ?, ?, ?, ?, ?)');
        foreach ([(int)$utente['id'], hash('sha256', $chiave), mb_substr(trim(preg_replace('/[^\P{C}]+/u', ' ', $dispositivo) ?? ''), 0, 60),
                  password_fingerprint($utente['password_hash']), $ora, $ora] as $i => $v) $st->bindValue($i + 1, $v);
        $st->execute();
        $db->exec('DELETE FROM app_token WHERE user_id = ' . (int)$utente['id'] . ' AND id NOT IN (
            SELECT id FROM app_token WHERE user_id = ' . (int)$utente['id'] . ' ORDER BY usato DESC, id DESC LIMIT ' . TOKEN_PER_UTENTE . ')');
        $db->exec('COMMIT');
    } catch (Throwable $e) {
        @$db->exec('ROLLBACK');
        throw $e;
    }
    return $chiave;
}

/** L'utente di una chiave valida, nella forma di $_SESSION['user'] piu' `token` (id della chiave); o null. */
function token_utente(string $chiave): ?array {
    if (!preg_match('/^milair_[A-Za-z0-9_\-]{43}$/', $chiave)) return null;
    $db = get_auth_db();
    if (!token_disponibili($db)) return null;
    $st = $db->prepare('SELECT k.id AS token, k.pwfp, k.creato, k.usato, u.id, u.username, u.role, u.display_name, u.is_active, u.password_hash
                        FROM app_token k JOIN users u ON u.id = k.user_id WHERE k.impronta = ?');
    $st->bindValue(1, hash('sha256', $chiave));
    $r = $st->execute()->fetchArray(SQLITE3_ASSOC);
    $ora = time();
    if (!$r || !(int)$r['is_active'] || !hash_equals($r['pwfp'], password_fingerprint($r['password_hash']))
        || $ora - (int)$r['usato'] > TOKEN_INATTIVO || $ora - (int)$r['creato'] > TOKEN_MASSIMO) return null;
    // l'ultimo uso si segna una volta al giorno: un avviso ogni 15 minuti non deve scrivere sulla SSD
    if ($ora - (int)$r['usato'] > 86400) @$db->exec('UPDATE app_token SET usato = ' . $ora . ' WHERE id = ' . (int)$r['token']);
    return ['id' => (int)$r['id'], 'username' => $r['username'], 'role' => $r['role'],
            'display_name' => $r['display_name'] ?: $r['username'], 'token' => (int)$r['token']];
}

/** I dispositivi collegati di un utente, dal piu' recente. */
function token_elenco(int $utente): array {
    $db = get_auth_db();
    if (!token_disponibili($db)) return [];
    $r = $db->query('SELECT id, dispositivo, creato, usato FROM app_token WHERE user_id = ' . $utente . ' ORDER BY usato DESC, id DESC');
    $out = [];
    while ($x = $r->fetchArray(SQLITE3_ASSOC)) $out[] = $x;
    return $out;
}

/** Toglie tutte le chiavi di un utente: disattivato e poi riattivato, i vecchi dispositivi non rientrano da soli. */
function token_revoca_tutte(int $utente): void {
    $db = get_auth_db();
    if (token_disponibili($db)) $db->exec("DELETE FROM app_token WHERE user_id = $utente");
}

/** Toglie una chiave: solo fra quelle dell'utente indicato. */
function token_revoca(int $utente, int $id): bool {
    $db = get_auth_db();
    if (!token_disponibili($db)) return false;
    $db->exec("DELETE FROM app_token WHERE id = $id AND user_id = $utente");
    return $db->changes() > 0;
}
