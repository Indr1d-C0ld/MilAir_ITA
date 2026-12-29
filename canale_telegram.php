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
 *                                                     altri: "anomalia" (velivoli fuori dalle loro abitudini, con
 *                                                     il motivo), "pattern_dubbio" (schemi probabilmente ordinari,
 *                                                     con la nota), "custom_rule" (le regole di rules.php)
 *     "attesa_min": 45,
 *     "lingua_link": "it",                            lingua del link e dell'immagine
 *     "attivo": true                                  false: il canale tace
 *   }
 *
 * Dopo i velivoli, le schede tecniche dei passaggi sul campo osservato, se campo.json le
 * vuole nel canale ("canale": true): vedi canale_campo_lib.php.
 *
 * Stato: MILAIR_DATI/canale_telegram.db (cosa e' stato pubblicato e quando). Al
 * primo giro vi si segna l'ora: gli alert precedenti non vengono pubblicati.
 *
 *   php canale_telegram.php               un giro: pubblica i post maturi
 *   php canale_telegram.php --prova       come sopra, ma stampa i post e non scrive niente
 *   php canale_telegram.php --prova HEX   il post di quel velivolo, stampato
 *   php canale_telegram.php --invia HEX   il post di quel velivolo, inviato subito (prova del canale)
 *   php canale_telegram.php --prova HEX-INIZIO, --invia HEX-INIZIO   la scheda di quel passaggio
 *   (per un indirizzo condiviso, HEX/NOMINATIVO: «--prova 000001/IEI1576»)
 *   php canale_telegram.php --stato       JSON per il bot di amministrazione
 *   php canale_telegram.php --testo it|en HEX BASE NOMINATIVO|- [insoliti]
 *                                         (interno) il testo in una lingua sola: la lingua
 *                                         di MilAir e' fissata per tutto il processo
 *   php canale_telegram.php --campo it|en HEX-INIZIO BASE [PNG [comunque]]
 *                                         (interno) lo stesso per la scheda di un passaggio
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$argv = $_SERVER['argv'] ?? [];
if (in_array($argv[1] ?? '', ['--testo', '--campo'], true) && in_array($argv[2] ?? '', ['it', 'en'], true)) {
    define('MILAIR_LINGUA_FORZATA', $argv[2]);
}
require_once __DIR__ . '/percorsi.php';
require_once __DIR__ . '/lingua_lib.php';
require_once __DIR__ . '/canale_lib.php';

const CANALE_GIORNI = 1;          // «Dove ha volato»: le ultime 24 ore
const CANALE_MAX_GIRO = 5;        // post al massimo per giro (un arretrato non inonda il canale)
const CANALE_TENTATIVI = 3;       // poi quel velivolo, quel giorno, si lascia stare
const CANALE_ETA_MAX = 3 * 3600;  // un alert piu' vecchio non si pubblica: dopo un fermo, niente raffica di voli di ore prima

date_default_timezone_set('Europe/Rome');

// --testo: un processo per lingua, chiamato dal giro -------------------------------
if (defined('MILAIR_LINGUA_FORZATA')) {
    require_once __DIR__ . '/condividi_lib.php';
    require_once __DIR__ . '/ps_lib.php';
    require_once __DIR__ . '/anomalie_lib.php';
    $hex = strtolower((string)($argv[3] ?? ''));
    $base = parse_url((string)($argv[4] ?? ''));
    if (empty($base['host'])) exit(2);
    // condividi_base() ricava l'indirizzo dalla richiesta: qui la richiesta non c'e'
    $_SERVER['HTTP_HOST'] = $base['host'] . (isset($base['port']) ? ':' . $base['port'] : '');
    $_SERVER['HTTPS'] = ($base['scheme'] ?? '') === 'https' ? 'on' : '';
    $_SERVER['SCRIPT_NAME'] = rtrim($base['path'] ?? '/', '/') . '/canale_telegram.php';
    if ($argv[1] === '--campo') {
        require_once __DIR__ . '/canale_campo_lib.php';
        if (!($x = scheda_parti($hex, (string)($argv[5] ?? ''), ($argv[6] ?? '') === 'comunque'))) exit(3);
        echo json_encode($x, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }
    $cs = nominativo_valido($argv[5] ?? null);          // indirizzo condiviso: il nominativo del velivolo
    if (!preg_match('/^[0-9a-f]{6}$/', $hex)) exit(2);
    $db = new SQLite3(EVENTS_DB_PATH, SQLITE3_OPEN_READONLY);
    $db->busyTimeout(5000);
    $c = condividi_contatto($db, $hex, $cs);
    if (!$c) exit(3);
    $cs = $c['nominativo'];
    $posizioni = count(traccia_punti($db, $hex, time() - CANALE_GIORNI * 86400, $cs));
    $perche = condividi_perche($db, $c, CANALE_GIORNI);
    // i comportamenti insoliti per primi, e solo se il canale li pubblica: sul sito sono riservati
    if (($argv[6] ?? '') === 'insoliti') array_unshift($perche, ...anomalie_recenti($db, $hex, $cs, time() - CANALE_GIORNI * 86400));
    echo json_encode([
        'testo' => condividi_testo($c, CANALE_GIORNI, $posizioni, '%LINK%', ps_foto($hex), $perche),
        'link' => condividi_link(milair_lingua(), CANALE_GIORNI, $hex, $cs),
        'nome' => $c['nome'],
        'posizioni' => $posizioni,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// funzioni del giro -----------------------------------------------------------------

/**
 * Gli alert maturi (piu' vecchi di attesa_min) e non ancora pubblicati, il primo di ogni velivolo al giorno.
 * Un indirizzo condiviso (000001...) non e' un velivolo: lo e' il nominativo registrato all'ora
 * dell'alert, e la chiave dello stato diventa «000001/IEI1576» (prima un post al giorno per
 * l'indirizzo sommava 49 velivoli e taceva tutti gli altri).
 * Un'anomalia che scatta quando il post del giorno e' gia' uscito ne merita un altro, perche'
 * quello non la diceva: la chiave diventa «33fc77+anomalia», anche lei una volta al giorno.
 */
function candidati(array $conf, SQLite3 $stato, int $dal): array {
    $auth = new SQLite3(AUTH_DB_PATH, SQLITE3_OPEN_READONLY);
    $auth->busyTimeout(5000);
    $tipi = array_values(array_filter($conf['tipi'], fn($t) => is_string($t) && $t !== 'new_request' && preg_match('/^[a-z_]+$/', $t)));
    if (!$tipi) return [];
    $segnaposto = implode(',', array_map(fn($i) => ":t$i", array_keys($tipi)));
    // il nominativo scritto con l'avviso: due velivoli di 000001 nello stesso minuto hanno due post.
    // Per gli avvisi di prima si ricava dall'ultimo evento, come si faceva per tutti
    $nominativo = $auth->querySingle("SELECT 1 FROM pragma_table_info('alerts') WHERE name = 'nominativo'") ? 'nominativo' : 'NULL';
    $st = $auth->prepare("SELECT id, created_at, alert_type, hex, $nominativo AS nominativo FROM alerts
        WHERE alert_type IN ($segnaposto) AND hex IS NOT NULL AND created_at >= :dal AND created_at <= :fino ORDER BY id");
    foreach ($tipi as $i => $t) $st->bindValue(":t$i", $t);
    $st->bindValue(':dal', gmdate('Y-m-d H:i:s', $dal));
    $st->bindValue(':fino', gmdate('Y-m-d H:i:s', time() - (int)$conf['attesa_min'] * 60));
    $r = $st->execute();
    $eventi = null;
    $visti = [];
    $c = [];
    $gia = function (string $chiave, string $giorno) use ($stato): ?array {
        $p = $stato->prepare('SELECT inviato, tentativi FROM pubblicati WHERE hex = :h AND giorno = :g');
        if (!$p) return null;
        $p->bindValue(':h', $chiave);
        $p->bindValue(':g', $giorno);
        return $p->execute()->fetchArray(SQLITE3_ASSOC) ?: null;
    };
    while ($a = $r->fetchArray(SQLITE3_ASSOC)) {
        $hex = strtolower((string)$a['hex']);
        if (!preg_match('/^[0-9a-f]{6}$/', $hex)) continue;
        $cs = null;
        if (hex_condiviso($hex) && $a['nominativo'] !== null) {
            $cs = nominativo_valido($a['nominativo']);
            if ($cs === null) continue;                // senza un nominativo non si sa chi sia
        } elseif (hex_condiviso($hex)) {
            $eventi ??= new SQLite3(EVENTS_DB_PATH, SQLITE3_OPEN_READONLY);
            $eventi->busyTimeout(5000);
            $q = $eventi->prepare('SELECT callsign FROM events WHERE hex = :h AND first_seen_utc <= :t ORDER BY first_seen_utc DESC LIMIT 1');
            $q->bindValue(':h', $hex);
            $q->bindValue(':t', $a['created_at'] . ' UTC');
            $cs = nominativo_valido(($q->execute()->fetchArray(SQLITE3_NUM) ?: [null])[0]);
            if ($cs === null) continue;                // senza un nominativo non si sa chi sia
        }
        $chiave = $cs === null ? $hex : "$hex/$cs";
        $giorno = date('Y-m-d', utc_epoch($a['created_at']));
        $fatto = $gia($chiave, $giorno);
        if ($a['alert_type'] === 'anomalia' && !empty($fatto['inviato']) && $fatto['inviato'] < utc_epoch($a['created_at'])) {
            $chiave .= '+anomalia';
            $fatto = $gia($chiave, $giorno);
        }
        if (isset($visti["$chiave $giorno"])) continue;
        $visti["$chiave $giorno"] = true;
        if ($fatto && ($fatto['inviato'] || $fatto['tentativi'] >= CANALE_TENTATIVI)) continue;
        $c[] = ['hex' => $hex, 'cs' => $cs, 'chiave' => $chiave, 'giorno' => $giorno] + $a;
    }
    return $c;
}

/** Il post di un velivolo, nelle due lingue (canale_bilingue() in canale_lib.php). */
function post(array $conf, string $hex, ?string $cs = null): ?array {
    $prima = $conf['lingua_link'];
    $seconda = $prima === 'it' ? 'en' : 'it';
    $d = [];
    foreach ([$prima, $seconda] as $l) {
        $d[$l] = canale_processo(array_merge([__FILE__, '--testo', $l, $hex, $conf['base'], $cs ?? '-'], in_array('anomalia', $conf['tipi'], true) ? ['insoliti'] : []), "testo $l di $hex" . ($cs ? "/$cs" : ''));
    }
    $p = canale_bilingue($d, $prima);
    return $p ? $p + ['nome' => $d[$prima]['nome'], 'posizioni' => $d[$prima]['posizioni']] : null;
}

/**
 * $conta: se il tentativo conta per il limite. Un errore di rete o un «aspetta» di Telegram
 * (429) non dicono nulla del post: prima tre giri cosi' bastavano a perdere il velivolo per
 * tutto il giorno (15 minuti senza rete bruciavano i post del mattino).
 */
function registra(SQLite3 $db, array $a, ?int $mid, ?string $errore, bool $conta = true): void {
    $st = $db->prepare('INSERT INTO pubblicati (hex, giorno, alert_id, tipo, tentativi, inviato, message_id, errore)
        VALUES (:h, :g, :a, :t, :n, :i, :m, :e)
        ON CONFLICT (hex, giorno) DO UPDATE SET tentativi = tentativi + :n, inviato = :i, message_id = :m, errore = :e,
            alert_id = :a, tipo = :t');
    $st->bindValue(':n', $conta ? 1 : 0, SQLITE3_INTEGER);
    $st->bindValue(':h', $a['chiave'] ?? $a['hex']);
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
            'schede_oggi' => (int)@$db->querySingle('SELECT COUNT(*) FROM schede WHERE inviato >= ' . strtotime('today')),
            'errori_oggi' => $esiste ? (int)$db->querySingle("SELECT COUNT(*) FROM pubblicati WHERE giorno = '$oggi' AND inviato IS NULL") : 0,
            'ultimo' => $esiste ? $q("SELECT replace(hex, '+anomalia', '') AS hex, tipo, inviato, message_id FROM pubblicati WHERE inviato IS NOT NULL ORDER BY inviato DESC LIMIT 1") : [],
            'ultimo_errore' => $esiste ? $q('SELECT hex, errore, tentativi FROM pubblicati WHERE errore IS NOT NULL ORDER BY rowid DESC LIMIT 1') : [],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
        exit;
    }
    $conf = conf();
    foreach ($opz as $o) if (preg_match('/^[0-9a-f]{6}-\d{9,11}$/', $o) && ($prova || in_array('--invia', $opz, true))) {
        require_once __DIR__ . '/canale_campo_lib.php';
        if (!($p = scheda_post($conf, $o, $prova))) throw new RuntimeException("$o: passaggio non trovato, o non da canale");
        [$mid, $err] = $prova ? [1, null] : scheda_invia($conf, $p);
        if ($prova) echo $p['testo'] . "\n\n[immagine: " . filesize($p['png']) . ' byte · ' . scheda_lunga($p['testo']) . " caratteri]\n";
        else riga_log($mid ? "prova: pubblicata la scheda $o, messaggio $mid" : "errore: scheda $o non pubblicata: $err");
        unlink($p['png']);
        exit($mid ? 0 : 1);
    }
    $hexProva = $csProva = null;
    foreach ($opz as $o) if (preg_match('#^([0-9a-fA-F]{6})(?:/([A-Za-z0-9]{2,8}))?$#', $o, $m)) [$hexProva, $csProva] = [strtolower($m[1]), $m[2] ?? null];
    if (($prova || in_array('--invia', $opz, true)) && $hexProva) {
        $p = post($conf, $hexProva, $csProva ? strtoupper($csProva) : null);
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
    $dal = max((int)$inizio, time() - CANALE_ETA_MAX);
    if ($prova) $dal = time() - 86400;                // in prova: le ultime 24 ore, come se fosse attivo da ieri
    $fatti = 0;
    foreach (candidati($conf, $stato, $dal) as $a) {
        if ($fatti >= CANALE_MAX_GIRO) break;
        $p = post($conf, $a['hex'], $a['cs']);
        if (!$p) {
            if (!$prova) registra($stato, $a, null, 'testo non disponibile');
            riga_log("errore: {$a['chiave']} ({$a['alert_type']}): testo non disponibile");
            continue;
        }
        $fatti++;
        if ($prova) {
            echo "\n===== {$a['chiave']} · {$a['alert_type']} · alert delle " . date('H:i', utc_epoch($a['created_at']))
               . ' · ' . mb_strlen($p['testo']) . " caratteri\n" . $p['testo'] . "\n[anteprima: {$p['link']}]\n";
            continue;
        }
        [$mid, $err, $attesa] = invia($conf, $p);
        registra($stato, $a, $mid, $err, !($attesa > 0 || str_starts_with((string)$err, 'rete:')));
        riga_log($mid ? "pubblicato {$a['chiave']} {$p['nome']} ({$a['alert_type']}, {$p['posizioni']} posizioni), messaggio $mid"
                      : "errore: {$a['chiave']} ({$a['alert_type']}) non pubblicato: $err");
        if ($attesa > 0) exit;                        // 429: Telegram chiede di aspettare, si riprova al giro dopo
        sleep(2);
    }
    require_once __DIR__ . '/canale_campo_lib.php';
    schede_giro($conf, $stato, $prova);
} catch (Throwable $e) {
    riga_log('errore: ' . $e->getMessage());
    exit(1);
}
