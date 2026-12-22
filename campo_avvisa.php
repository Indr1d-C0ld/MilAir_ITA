<?php
/**
 * L'annuncio di un passaggio sul campo osservato, con la scheda tecnica. Lo lancia il logger
 * (Campo.lancia_annunci) quando in campo.json c'e' "avvisi":
 *
 *   php campo_avvisa.php ingresso 33ffea-1797070094     un velivolo e' entrato nella zona
 *   php campo_avvisa.php aggiorna 33ffea-1797070094     ne e' uscito, ma e' ancora nei dintorni
 *   php campo_avvisa.php uscita   33ffea-1797070094     il passaggio e' finito
 *   php campo_avvisa.php uscita   33ffea-1797070094 --prova     mostra e non invia
 *
 * L'ingresso manda un messaggio, le altre due fasi aggiornano lo stesso messaggio. Due strade,
 * le stesse degli alert (notifica_alert in auth.php):
 *  1. una riga nel registro di sistema, identificativo `milair-alert`, tipo «campo»: la raccoglie
 *     un bot che legge il registro, e l'immagine la prende da campo_scheda.php;
 *  2. Telegram diretto, se c'e' telegram_secrets.php.
 * Non passa dalla tabella degli alert e non scrive sul disco: i messaggi inviati si ricordano in RAM.
 * E' l'avviso a chi amministra, in diretta. Nel canale pubblico va semmai la scheda del passaggio
 * concluso, se campo.json lo chiede: canale_campo_lib.php.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/campo_scheda_lib.php';

$fase = $argv[1] ?? '';
$id = campo_scheda_id($argv[2] ?? '');
if (!in_array($fase, ['ingresso', 'aggiorna', 'uscita'], true) || !$id) { fwrite(STDERR, "uso: campo_avvisa.php ingresso|aggiorna|uscita hex-inizio [--prova]\n"); exit(2); }
if (!($campo = campo_conf()) || !($p = campo_passaggio($campo, ...$id))) { fwrite(STDERR, "campo_avvisa: passaggio {$argv[2]} non trovato\n"); exit(1); }

$x = campo_scheda_testi($campo, $p, $fase);
$avviso = ['type' => 'campo', 'fase' => $fase, 'id' => $p['id'], 'hex' => $p['hex'], 'title' => $x['titolo'], 'detail' => mb_substr($x['dettaglio'], 0, 700), 'link' => $x['link'],
           'img' => "campo_scheda.php?v={$p['id']}"];
$json = json_encode($avviso, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
if (in_array('--prova', $argv, true)) { echo $json, "\n"; exit; }
if (getenv('MILAIR_SENZA_AVVISI')) exit;

openlog('milair-alert', LOG_NDELAY, LOG_DAEMON);
syslog(LOG_NOTICE, 'ALERT ' . $json);
closelog();

if (is_file(__DIR__ . '/telegram_secrets.php')) {
    require_once __DIR__ . '/telegram_secrets.php';
    if (defined('TELEGRAM_BOT_TOKEN') && TELEGRAM_BOT_TOKEN !== '' && defined('TELEGRAM_CHAT_ID') && (string)TELEGRAM_CHAT_ID !== ''
        && (!defined('TELEGRAM_TIPI') || !TELEGRAM_TIPI || in_array('campo', (array)TELEGRAM_TIPI, true))) campo_telegram($campo, $p, $avviso);
}

/** Manda la scheda, o aggiorna quella gia' mandata per lo stesso passaggio. */
function campo_telegram(array $campo, array $p, array $a): void {
    $e = fn($s) => htmlspecialchars((string)$s, ENT_NOQUOTES);
    $testo = '<b>' . $e($a['title']) . "</b>\n" . $e($a['detail']);
    $link = $a['link'];
    if (defined('TELEGRAM_URL_SITO') && TELEGRAM_URL_SITO !== '') {
        $base = rtrim((string)TELEGRAM_URL_SITO, '/');
        array_push($link, [t('scheda'), "$base/scheda.php?hex={$p['hex']}"], [t('campo'), "$base/campo.php"]);
    }
    $testo .= "\n" . implode(' · ', array_map(fn($l) => '<a href="' . htmlspecialchars($l[1]) . '">' . $e($l[0]) . '</a>', $link));
    $ricordo = MILAIR_RAM . '/campo-messaggi.json';
    $h = fopen($ricordo, 'c+');
    if (!$h) return;
    flock($h, LOCK_EX);                                     // due fasi dello stesso passaggio non si sorpassano
    $inviati = array_filter((array)json_decode((string)stream_get_contents($h), true), fn($m) => time() - (int)$m[1] < 2 * 86400);
    $mid = $inviati[$p['id']][0] ?? null;
    $png = tempnam(MILAIR_RAM, 'campo');
    file_put_contents($png, campo_scheda_png($campo, $p));
    $foto = new CURLFile($png, 'image/png', 'scheda.png');
    $chiama = function (string $metodo, array $campi): ?array {
        $c = curl_init('https://api.telegram.org/bot' . TELEGRAM_BOT_TOKEN . "/$metodo");
        curl_setopt_array($c, [CURLOPT_POSTFIELDS => $campi + ['chat_id' => (string)TELEGRAM_CHAT_ID], CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 5]);
        $j = json_decode((string)curl_exec($c), true);
        return is_array($j) ? $j : null;
    };
    $manda = fn() => $chiama('sendPhoto', ['photo' => $foto, 'caption' => $testo, 'parse_mode' => 'HTML']);
    if ($mid) {
        $r = $chiama('editMessageMedia', ['message_id' => (string)$mid, 'scheda' => $foto,
            'media' => json_encode(['type' => 'photo', 'media' => 'attach://scheda', 'caption' => $testo, 'parse_mode' => 'HTML'])]);
        // cancellato a mano nella chat: la scheda finale si manda lo stesso
        if (!($r['ok'] ?? false) && str_contains((string)($r['description'] ?? ''), 'not found')) $r = $manda();
    } else {
        $r = $manda();
    }
    unlink($png);
    if ($r['ok'] ?? false) $inviati[$p['id']] = [(int)$r['result']['message_id'], time()];
    // mai l'indirizzo della richiesta: contiene il token
    else error_log("MilAir, scheda del campo non consegnata ({$p['id']}): " . ($r['description'] ?? 'nessuna risposta'));
    ftruncate($h, 0);
    rewind($h);
    fwrite($h, (string)json_encode($inviati));
    fclose($h);
}
