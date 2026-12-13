<?php
/**
 * Il canale Telegram di MilAir: un post automatico per ogni velivolo d'interesse.
 *
 * Gira dal cron ogni 5 minuti. Prende gli alert dei tipi scelti (auth.db), aspetta
 * che la cartina «Dove ha volato» abbia una traccia vera (attesa_min minuti dopo
 * l'alert) e pubblica un post per velivolo al giorno: il testo del pulsante
 * Condividi della scheda, in italiano e in inglese in un post solo, con il link
 * alla scheda e la sua anteprima grande sopra il testo (l'immagine con la cartina
 * delle ultime 24 ore, la stessa di condividi_immagine.php).
 *
 * Configurazione: MILAIR_DATI/canale_telegram.json, fuori dal codice e leggibile
 * solo dall'utente del cron, perche' contiene il token del bot:
 *
 *   {
 *     "token": "123456:ABC...",                       bot creato con @BotFather
 *     "chat": "@nome_del_canale",                     il bot e' amministratore del canale
 *     "base": "https://esempio.org/milair_ita/",      indirizzo pubblico di MilAir
 *     "tipi": ["interest", "watchlist", "pattern", "rare_contact", "emergency_squawk"],
 *     "attesa_min": 45,
 *     "lingua_link": "it",                            lingua del link e dell'immagine
 *     "attivo": true                                  false: il canale tace
 *   }
 *
 * Stato: MILAIR_DATI/canale_telegram.db (cosa e' stato pubblicato e quando). Al
 * primo giro vi si segna l'ora: gli alert precedenti non vengono pubblicati.
 *
 *   php canale_telegram.php               un giro: pubblica i post maturi
 *   php canale_telegram.php --prova       come sopra, ma stampa i post e non scrive niente
 *   php canale_telegram.php --prova HEX   il post di quel velivolo, stampato
 *   php canale_telegram.php --invia HEX   il post di quel velivolo, inviato subito (prova del canale)
 *   php canale_telegram.php --stato       JSON per il bot di amministrazione
 *   php canale_telegram.php --testo it|en HEX BASE
 *                                         (interno) il testo in una lingua sola: la lingua
 *                                         di MilAir e' fissata per tutto il processo
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$argv = $_SERVER['argv'] ?? [];
if (($argv[1] ?? '') === '--testo' && in_array($argv[2] ?? '', ['it', 'en'], true)) {
    define('MILAIR_LINGUA_FORZATA', $argv[2]);
}
require_once __DIR__ . '/percorsi.php';
require_once __DIR__ . '/lingua_lib.php';

const CANALE_CONF = MILAIR_DATI . '/canale_telegram.json';
const CANALE_DB = MILAIR_DATI . '/canale_telegram.db';
const CANALE_GIORNI = 1;          // «Dove ha volato»: le ultime 24 ore
const CANALE_MAX_GIRO = 5;        // post al massimo per giro (un arretrato non inonda il canale)
const CANALE_TENTATIVI = 3;       // poi quel velivolo, quel giorno, si lascia stare
const CANALE_MAX_CARATTERI = 4000; // Telegram: 4096 per messaggio

date_default_timezone_set('Europe/Rome');

// --testo: un processo per lingua, chiamato dal giro -------------------------------
if (defined('MILAIR_LINGUA_FORZATA')) {
    require_once __DIR__ . '/condividi_lib.php';
    require_once __DIR__ . '/ps_lib.php';
    $hex = strtolower((string)($argv[3] ?? ''));
    $base = parse_url((string)($argv[4] ?? ''));
    if (!preg_match('/^[0-9a-f]{6}$/', $hex) || empty($base['host'])) exit(2);
    // condividi_base() ricava l'indirizzo dalla richiesta: qui la richiesta non c'e'
    $_SERVER['HTTP_HOST'] = $base['host'] . (isset($base['port']) ? ':' . $base['port'] : '');
    $_SERVER['HTTPS'] = ($base['scheme'] ?? '') === 'https' ? 'on' : '';
    $_SERVER['SCRIPT_NAME'] = rtrim($base['path'] ?? '/', '/') . '/canale_telegram.php';
    $db = new SQLite3(EVENTS_DB_PATH, SQLITE3_OPEN_READONLY);
    $db->busyTimeout(5000);
    $c = condividi_contatto($db, $hex);
    if (!$c) exit(3);
    $posizioni = count(traccia_punti($db, $hex, time() - CANALE_GIORNI * 86400));
    echo json_encode([
        'testo' => condividi_testo($c, CANALE_GIORNI, $posizioni, '%LINK%', ps_foto($hex), condividi_perche($db, $c, CANALE_GIORNI)),
        'link' => condividi_link(milair_lingua(), CANALE_GIORNI, $hex),
        'nome' => $c['nome'],
        'posizioni' => $posizioni,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// funzioni del giro -----------------------------------------------------------------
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

/** Gli alert maturi (piu' vecchi di attesa_min) e non ancora pubblicati, il primo di ogni velivolo al giorno. */
function candidati(array $conf, SQLite3 $stato, int $dal): array {
    $auth = new SQLite3(AUTH_DB_PATH, SQLITE3_OPEN_READONLY);
    $auth->busyTimeout(5000);
    $tipi = array_values(array_filter($conf['tipi'], fn($t) => is_string($t) && preg_match('/^[a-z_]+$/', $t)));
    if (!$tipi) return [];
    $segnaposto = implode(',', array_map(fn($i) => ":t$i", array_keys($tipi)));
    $st = $auth->prepare("SELECT id, created_at, alert_type, hex FROM alerts
        WHERE alert_type IN ($segnaposto) AND hex IS NOT NULL AND created_at >= :dal AND created_at <= :fino ORDER BY id");
    foreach ($tipi as $i => $t) $st->bindValue(":t$i", $t);
    $st->bindValue(':dal', gmdate('Y-m-d H:i:s', $dal));
    $st->bindValue(':fino', gmdate('Y-m-d H:i:s', time() - (int)$conf['attesa_min'] * 60));
    $r = $st->execute();
    $visti = [];
    $c = [];
    while ($a = $r->fetchArray(SQLITE3_ASSOC)) {
        $hex = strtolower((string)$a['hex']);
        if (!preg_match('/^[0-9a-f]{6}$/', $hex)) continue;
        $giorno = date('Y-m-d', utc_epoch($a['created_at']));
        if (isset($visti["$hex $giorno"])) continue;
        $visti["$hex $giorno"] = true;
        $p = $stato->prepare('SELECT inviato, tentativi FROM pubblicati WHERE hex = :h AND giorno = :g');
        if ($p) {
            $p->bindValue(':h', $hex);
            $p->bindValue(':g', $giorno);
            $fatto = $p->execute()->fetchArray(SQLITE3_ASSOC);
            if ($fatto && ($fatto['inviato'] || $fatto['tentativi'] >= CANALE_TENTATIVI)) continue;
        }
        $c[] = $a + ['hex' => $hex, 'giorno' => $giorno];
    }
    return $c;
}

/** Il testo di una lingua, da un processo a parte (la lingua di MilAir e' una per processo). */
function testo_lingua(string $lingua, string $hex, string $base): ?array {
    $cmd = [PHP_BINARY, __FILE__, '--testo', $lingua, $hex, $base];
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubi);
    if (!is_resource($p)) return null;
    $out = stream_get_contents($tubi[1]);
    $err = stream_get_contents($tubi[2]);
    fclose($tubi[1]);
    fclose($tubi[2]);
    if (proc_close($p) !== 0) {
        if (trim($err) !== '') riga_log("testo $lingua di $hex: " . trim(substr($err, 0, 300)));
        return null;
    }
    $d = json_decode($out, true);
    return is_array($d) && isset($d['testo'], $d['link']) ? $d : null;
}

/**
 * Il post: le due lingue, prima quella del link; in fondo una volta sola il link e gli
 * hashtag di entrambe. Come il pulsante «IT + EN» della scheda (condTesto() in scheda.php).
 * Se non sta in un messaggio, la lingua del link da sola.
 */
function post(array $conf, string $hex): ?array {
    $prima = $conf['lingua_link'];
    $seconda = $prima === 'it' ? 'en' : 'it';
    $d = [$prima => testo_lingua($prima, $hex, $conf['base']), $seconda => testo_lingua($seconda, $hex, $conf['base'])];
    if (!$d[$prima]) return null;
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
    return ['testo' => mb_substr($testo, 0, CANALE_MAX_CARATTERI), 'link' => $link, 'nome' => $d[$prima]['nome'],
            'posizioni' => $d[$prima]['posizioni']];
}

/** sendMessage con l'anteprima grande del link sopra il testo. [message_id, errore, attesa in s se 429]. */
function invia(array $conf, array $post): array {
    $corpo = json_encode([
        'chat_id' => $conf['chat'],
        'text' => $post['testo'],
        'link_preview_options' => ['url' => $post['link'], 'prefer_large_media' => true, 'show_above_text' => true],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $ch = curl_init('https://api.telegram.org/bot' . $conf['token'] . '/sendMessage');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $corpo, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_TIMEOUT => 30]);
    $r = curl_exec($ch);
    $errCurl = curl_error($ch);
    curl_close($ch);
    if ($r === false) return [null, 'rete: ' . $errCurl, 0];          // mai l'URL: contiene il token
    $j = json_decode((string)$r, true);
    if (!empty($j['ok'])) return [(int)$j['result']['message_id'], null, 0];
    return [null, 'Telegram: ' . substr((string)($j['description'] ?? 'risposta non valida'), 0, 200),
            (int)($j['parameters']['retry_after'] ?? 0)];
}

function registra(SQLite3 $db, array $a, ?int $mid, ?string $errore): void {
    $st = $db->prepare('INSERT INTO pubblicati (hex, giorno, alert_id, tipo, tentativi, inviato, message_id, errore)
        VALUES (:h, :g, :a, :t, 1, :i, :m, :e)
        ON CONFLICT (hex, giorno) DO UPDATE SET tentativi = tentativi + 1, inviato = :i, message_id = :m, errore = :e,
            alert_id = :a, tipo = :t');
    $st->bindValue(':h', $a['hex']);
    $st->bindValue(':g', $a['giorno']);
    $st->bindValue(':a', (int)$a['id'], SQLITE3_INTEGER);
    $st->bindValue(':t', $a['alert_type']);
    $st->bindValue(':i', $mid ? time() : null, $mid ? SQLITE3_INTEGER : SQLITE3_NULL);
    $st->bindValue(':m', $mid, $mid ? SQLITE3_INTEGER : SQLITE3_NULL);
    $st->bindValue(':e', $errore, $errore === null ? SQLITE3_NULL : SQLITE3_TEXT);
    $st->execute();
}

// il giro ---------------------------------------------------------------------------
$opz = array_slice($argv, 1);
$prova = in_array('--prova', $opz, true);
try {
    if (in_array('--stato', $opz, true)) {
        $db = stato_db(false);
        $c = is_file(CANALE_CONF) ? json_decode((string)file_get_contents(CANALE_CONF), true) : null;
        $oggi = date('Y-m-d');
        $q = fn($sql) => @$db->querySingle($sql, true) ?: [];
        $esiste = (bool)@$db->querySingle("SELECT 1 FROM sqlite_master WHERE name = 'pubblicati'");
        echo json_encode([
            'configurato' => is_array($c) && !empty($c['token']) && !empty($c['chat']),
            'attivo' => is_array($c) ? (bool)($c['attivo'] ?? true) : false,
            'chat' => is_array($c) ? ($c['chat'] ?? null) : null,
            'dal' => meta($db, 'inizio'),
            'oggi' => $esiste ? (int)$db->querySingle("SELECT COUNT(*) FROM pubblicati WHERE giorno = '$oggi' AND inviato IS NOT NULL") : 0,
            'errori_oggi' => $esiste ? (int)$db->querySingle("SELECT COUNT(*) FROM pubblicati WHERE giorno = '$oggi' AND inviato IS NULL") : 0,
            'ultimo' => $esiste ? $q('SELECT hex, tipo, inviato, message_id FROM pubblicati WHERE inviato IS NOT NULL ORDER BY inviato DESC LIMIT 1') : [],
            'ultimo_errore' => $esiste ? $q('SELECT hex, errore, tentativi FROM pubblicati WHERE errore IS NOT NULL ORDER BY rowid DESC LIMIT 1') : [],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
        exit;
    }
    $conf = conf();
    $hexProva = null;
    foreach ($opz as $o) if (preg_match('/^[0-9a-fA-F]{6}$/', $o)) $hexProva = strtolower($o);
    if (($prova || in_array('--invia', $opz, true)) && $hexProva) {
        $p = post($conf, $hexProva);
        if (!$p) throw new RuntimeException("$hexProva non e' in archivio");
        if ($prova) {
            echo $p['testo'] . "\n\n[anteprima: " . $p['link'] . ' · ' . mb_strlen($p['testo']) . " caratteri]\n";
            exit;
        }
        // --invia HEX: il post di quel velivolo adesso, per provare il canale (non entra nello stato)
        [$mid, $err] = invia($conf, $p);
        riga_log($mid ? "prova: pubblicato $hexProva, messaggio $mid" : "errore: prova di $hexProva non pubblicata: $err");
        exit($mid ? 0 : 1);
    }
    if (!$conf['attivo']) exit;
    $stato = stato_db(!$prova);
    $inizio = meta($stato, 'inizio');
    if ($inizio === null) {
        $inizio = (string)time();
        if (!$prova) {
            $st = $stato->prepare("INSERT INTO meta (k, v) VALUES ('inizio', :v)");
            $st->bindValue(':v', $inizio);
            $st->execute();
            riga_log('primo giro: si pubblicano gli alert da adesso in poi');
        }
    }
    $dal = max((int)$inizio, time() - 86400);
    if ($prova) $dal = time() - 86400;                // in prova: le ultime 24 ore, come se fosse attivo da ieri
    $fatti = 0;
    foreach (candidati($conf, $stato, $dal) as $a) {
        if ($fatti >= CANALE_MAX_GIRO) break;
        $p = post($conf, $a['hex']);
        if (!$p) {
            if (!$prova) registra($stato, $a, null, 'testo non disponibile');
            riga_log("errore: {$a['hex']} ({$a['alert_type']}): testo non disponibile");
            continue;
        }
        $fatti++;
        if ($prova) {
            echo "\n===== {$a['hex']} · {$a['alert_type']} · alert delle " . date('H:i', utc_epoch($a['created_at']))
               . ' · ' . mb_strlen($p['testo']) . " caratteri\n" . $p['testo'] . "\n[anteprima: {$p['link']}]\n";
            continue;
        }
        [$mid, $err, $attesa] = invia($conf, $p);
        registra($stato, $a, $mid, $err);
        riga_log($mid ? "pubblicato {$a['hex']} {$p['nome']} ({$a['alert_type']}, {$p['posizioni']} posizioni), messaggio $mid"
                      : "errore: {$a['hex']} ({$a['alert_type']}) non pubblicato: $err");
        if ($attesa > 0) break;                       // 429: Telegram chiede di aspettare, si riprova al giro dopo
        sleep(2);
    }
} catch (Throwable $e) {
    riga_log('errore: ' . $e->getMessage());
    exit(1);
}
