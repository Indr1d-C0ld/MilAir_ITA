<?php
/**
 * Il canale Telegram di MilAir: configurazione, stato e invio, comuni ai post dei
 * velivoli (canale_telegram.php) e ai riepiloghi del giorno e della settimana
 * (canale_riepiloghi.php). Il formato della configurazione e' in testa a canale_telegram.php.
 */
require_once __DIR__ . '/percorsi.php';

const CANALE_CONF = MILAIR_DATI . '/canale_telegram.json';
const CANALE_DB = MILAIR_DATI . '/canale_telegram.db';
const CANALE_MAX_CARATTERI = 4000; // Telegram: 4096 per messaggio
define('CANALE_API', rtrim(getenv('MILAIR_TELEGRAM_API') ?: 'https://api.telegram.org', '/'));   // un altro indirizzo solo nelle prove

function riga_log(string $s): void {
    echo '[' . date('Y-m-d H:i') . '] ' . $s . "\n";
}

function conf(): array {
    $c = is_file(CANALE_CONF) ? json_decode((string)file_get_contents(CANALE_CONF), true) : null;
    if (!is_array($c)) throw new RuntimeException('configurazione assente o non valida: ' . CANALE_CONF);
    $c += ['tipi' => ['interest', 'watchlist', 'pattern', 'rare_contact', 'emergency_squawk'],
           'attesa_min' => 45, 'lingua_link' => 'it', 'attivo' => true];
    foreach (['token', 'chat', 'base'] as $k) {
        if (empty($c[$k]) || !is_string($c[$k])) throw new RuntimeException("manca «$k» in " . CANALE_CONF);
    }
    if (!in_array($c['lingua_link'], ['it', 'en'], true)) $c['lingua_link'] = 'it';
    $c['base'] = rtrim($c['base'], '/') . '/';
    return $c;
}

function stato_db(bool $scrivi): SQLite3 {
    // --prova e --stato: in sola lettura, o in memoria se il file non c'e' ancora
    if (!$scrivi && is_file(CANALE_DB)) return new SQLite3(CANALE_DB, SQLITE3_OPEN_READONLY);
    $db = new SQLite3($scrivi ? CANALE_DB : ':memory:');
    $db->busyTimeout(5000);
    $db->exec('CREATE TABLE IF NOT EXISTS pubblicati (
        hex TEXT NOT NULL, giorno TEXT NOT NULL, alert_id INTEGER, tipo TEXT,
        tentativi INTEGER NOT NULL DEFAULT 0, inviato INTEGER, message_id INTEGER, errore TEXT,
        PRIMARY KEY (hex, giorno))');
    $db->exec('CREATE TABLE IF NOT EXISTS meta (k TEXT PRIMARY KEY, v TEXT)');
    // i riepiloghi del giorno e della settimana (canale_riepiloghi.php): uno per periodo
    $db->exec('CREATE TABLE IF NOT EXISTS riepiloghi (
        tipo TEXT NOT NULL, dal TEXT NOT NULL, tentativi INTEGER NOT NULL DEFAULT 0,
        inviato INTEGER, message_id INTEGER, errore TEXT, PRIMARY KEY (tipo, dal))');
    // le schede dei passaggi sul campo osservato (canale_campo_lib.php): una per passaggio
    $db->exec('CREATE TABLE IF NOT EXISTS schede (
        id TEXT PRIMARY KEY, tentativi INTEGER NOT NULL DEFAULT 0, inviato INTEGER, message_id INTEGER, errore TEXT)');
    return $db;
}

function meta(SQLite3 $db, string $k): ?string {
    if (!@$db->querySingle("SELECT 1 FROM sqlite_master WHERE name = 'meta'")) return null;
    $st = $db->prepare('SELECT v FROM meta WHERE k = :k');
    $st->bindValue(':k', $k);
    $r = $st->execute()->fetchArray(SQLITE3_NUM);
    return $r ? (string)$r[0] : null;
}

function utc_epoch(string $s): int {
    return strtotime($s . ' UTC') ?: 0;
}

/** Un giro alla volta per $nome: false se un altro e' ancora in corso. Il blocco cade con il processo. */
function canale_blocco(string $nome): bool {
    static $aperti = [];
    $h = @fopen(MILAIR_RAM . "/canale-$nome.lock", 'c');
    if (!$h) throw new RuntimeException("blocco «$nome» non disponibile in " . MILAIR_RAM);
    $aperti[$nome] = $h;
    return flock($h, LOCK_EX | LOCK_NB);
}

/**
 * Lo stato di un post, in una delle tre tabelle. Senza $esito si scrive prima della chiamata e il
 * post risulta gia' uscito, «in invio»: se il processo muore o la risposta non arriva non si ripete,
 * perche' in un canale pubblico un post doppio e' peggio di uno che manca. $esito e' quello di
 * canale_chiama(). Contano come tentativi solo i rifiuti di Telegram: un errore di rete o un
 * «aspetta» (429) non dicono nulla del post, e tre giri cosi' bastavano a perderlo.
 */
function canale_segna(SQLite3 $db, string $tabella, array $chiave, ?array $esito = null, array $altri = []): void {
    [$mid, $err, $attesa] = $esito ?? [null, 'in invio', 0];
    $uscito = $mid || $esito === null || str_starts_with((string)$err, 'incerto:');
    $n = $esito === null || $attesa > 0 || str_starts_with((string)$err, 'rete:') ? 0 : 1;
    $v = $chiave + $altri + ['inviato' => $uscito ? time() : null, 'message_id' => $mid, 'errore' => $err];
    $campi = array_keys($v);
    $st = $db->prepare("INSERT INTO $tabella (tentativi, " . implode(', ', $campi) . ") VALUES ($n, :" . implode(', :', $campi) . ')
        ON CONFLICT (' . implode(', ', array_keys($chiave)) . ") DO UPDATE SET tentativi = tentativi + $n, "
        . implode(', ', array_map(fn($c) => "$c = excluded.$c", array_keys(array_diff_key($v, $chiave)))));
    if ($st) foreach ($v as $k => $x) $st->bindValue(":$k", $x);
    if (!$st || !$st->execute()) throw new RuntimeException("stato del canale non scritto ($tabella): " . $db->lastErrorMsg());
}

/** sendMessage con l'anteprima grande del link sopra il testo. [message_id, errore, attesa in s se 429]. */
function invia(array $conf, array $post): array {
    return canale_chiama($conf, 'sendMessage', json_encode([
        'chat_id' => $conf['chat'],
        'text' => $post['testo'],
        'link_preview_options' => ['url' => $post['link'], 'prefer_large_media' => true, 'show_above_text' => true],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

/**
 * Una richiesta a Telegram: $campi in JSON, o un array se c'e' un file. [message_id, errore, attesa in s se 429].
 * L'errore comincia con «rete:» se il post non e' uscito di certo, con «incerto:» se la richiesta e'
 * arrivata tutta ma la risposta no: allora il post puo' esserci.
 */
function canale_chiama(array $conf, string $metodo, string|array $campi): array {
    $ch = curl_init(CANALE_API . '/bot' . $conf['token'] . '/' . $metodo);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $campi, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30]
        + (is_string($campi) ? [CURLOPT_HTTPHEADER => ['Content-Type: application/json']] : []));
    $r = curl_exec($ch);
    $errCurl = curl_error($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $partiti = curl_getinfo($ch, CURLINFO_SIZE_UPLOAD_T);
    $partita = $partiti > 0 && $partiti >= curl_getinfo($ch, CURLINFO_CONTENT_LENGTH_UPLOAD_T);
    curl_close($ch);
    if ($r === false) return [null, ($partita ? 'incerto: nessuna risposta dopo l\'invio, ' : 'rete: ') . $errCurl, 0];     // mai l'URL: contiene il token
    $j = json_decode((string)$r, true);
    if (!empty($j['ok'])) return [(int)($j['result']['message_id'] ?? 0) ?: null, isset($j['result']['message_id']) ? null : 'incerto: risposta senza numero', 0];
    if ($http === 504 || ($http === 200 && !is_array($j))) return [null, "incerto: risposta non valida (HTTP $http)", 0];
    if ($http >= 500) return [null, "rete: Telegram risponde HTTP $http", 0];
    return [null, 'Telegram: ' . substr((string)($j['description'] ?? 'risposta non valida'), 0, 200),
            (int)($j['parameters']['retry_after'] ?? 0)];
}

/**
 * Un testo da un processo a parte (la lingua di MilAir e' una per processo): php $argomenti,
 * che stampa un JSON con almeno 'testo' e 'link'. null se fallisce; l'errore va nel registro.
 */
function canale_processo(array $argomenti, string $cosa): ?array {
    $p = proc_open([PHP_BINARY, ...$argomenti], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubi);
    if (!is_resource($p)) return null;
    $out = stream_get_contents($tubi[1]);
    $err = stream_get_contents($tubi[2]);
    fclose($tubi[1]);
    fclose($tubi[2]);
    if (proc_close($p) !== 0) {
        if (trim($err) !== '') riga_log("$cosa: " . trim(substr($err, 0, 300)));
        return null;
    }
    $d = json_decode($out, true);
    return is_array($d) && isset($d['testo'], $d['link']) ? $d : null;
}

/**
 * Il post nelle due lingue: [lingua => ['testo' => …, 'link' => …]], con ogni testo che
 * finisce in «\n🔗 %LINK%\n» e gli hashtag. Prima la lingua del link; in fondo una volta
 * sola il link e gli hashtag di entrambe, come il pulsante «IT + EN» della scheda
 * (condTesto() in scheda.php). Se non sta in un messaggio, la lingua del link da sola.
 * ['testo' => …, 'link' => …] o null.
 */
function canale_bilingue(array $d, string $prima): ?array {
    if (empty($d[$prima])) return null;
    $link = $d[$prima]['link'];
    $fine = "\n🔗 %LINK%\n";
    $bandiera = ['it' => '🇮🇹', 'en' => '🇬🇧'];
    $parti = [];
    $tag = [];
    foreach ($d as $l => $x) {
        if (!$x) continue;
        [$corpo, $t] = array_pad(explode($fine, $x['testo'], 2), 2, '');
        $parti[$l] = trim($corpo);
        foreach (preg_split('/\s+/', trim($t)) ?: [] as $h) if ($h !== '') $tag[$h] = true;
    }
    $testo = implode("\n\n", array_map(fn($l) => '━━━ ' . $bandiera[$l] . " ━━━\n\n" . $parti[$l], array_keys($parti)))
           . "\n\n━━━━━━━━━\n\n🔗 " . $link . "\n" . implode(' ', array_keys($tag));
    if (count($parti) < 2 || mb_strlen($testo) > CANALE_MAX_CARATTERI) {
        $testo = str_replace('%LINK%', $link, $d[$prima]['testo']);
    }
    return ['testo' => mb_substr($testo, 0, CANALE_MAX_CARATTERI), 'link' => $link];
}
