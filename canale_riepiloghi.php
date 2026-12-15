<?php
/**
 * I riepiloghi del canale Telegram di MilAir: ogni mattina il giorno prima, il lunedi'
 * la settimana prima (da lunedi' a domenica). Il testo, in italiano e in inglese in un
 * post solo come quelli dei velivoli, viene dal riassunto del Diario (riepilogo_lib.php):
 * velivoli e contatti con il confronto, ora di punta o giorno piu' intenso, operatori,
 * nazioni, modelli, novita', contatti rari, la watchlist per fascia (un quadratino
 * colorato), schemi di volo, emergenze. Sopra, grande, l'anteprima del link: l'immagine
 * con le rotte del periodo (diario_immagine.php); il link porta al Diario.
 *
 * Configurazione e stato sono quelli del canale (canale_lib.php); un riepilogo per periodo.
 *
 *   php canale_riepiloghi.php giorno [AAAA-MM-GG]      (cron, ogni mattina) ieri, o quel giorno
 *   php canale_riepiloghi.php settimana [AAAA-MM-GG]   (cron, il lunedi') la settimana scorsa, o quella da quel lunedi'
 *   ... --prova      stampa il post, non invia e non scrive niente
 *   ... --di-nuovo   invia anche se quel periodo e' gia' uscito
 *   php canale_riepiloghi.php --testo giorno|settimana it|en AAAA-MM-GG BASE
 *                    (interno) il testo in una lingua: la lingua di MilAir e' fissata per processo
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$argv = $_SERVER['argv'] ?? [];
if (($argv[1] ?? '') === '--testo' && in_array($argv[3] ?? '', ['it', 'en'], true)) {
    define('MILAIR_LINGUA_FORZATA', $argv[3]);
}
require_once __DIR__ . '/percorsi.php';
require_once __DIR__ . '/lingua_lib.php';
require_once __DIR__ . '/canale_lib.php';
date_default_timezone_set('Europe/Rome');

const RIEPILOGO_TENTATIVI = 3;

// --testo: un processo per lingua, chiamato dal giro --------------------------------------
if (defined('MILAIR_LINGUA_FORZATA')) {
    require_once __DIR__ . '/riepilogo_lib.php';
    require_once __DIR__ . '/condividi_lib.php';
    [, , $tipo, , $dal, $base] = $argv + array_fill(0, 6, '');
    $base = parse_url($base);
    if (!in_array($tipo, ['giorno', 'settimana'], true) || empty($base['host'])) exit(2);
    $_SERVER['HTTP_HOST'] = $base['host'] . (isset($base['port']) ? ':' . $base['port'] : '');
    $_SERVER['HTTPS'] = ($base['scheme'] ?? '') === 'https' ? 'on' : '';
    $_SERVER['SCRIPT_NAME'] = rtrim($base['path'] ?? '/', '/') . '/canale_riepiloghi.php';
    $r = riepilogo_dati($tipo, $dal);
    if (!$r) exit(3);
    echo json_encode(['testo' => riepilogo_testo($r, watchlist_stili(riepilogo_db())),
                      'link' => condividi_base() . 'diario_condividi.php/' . riepilogo_percorso(milair_lingua(), $r)],
                     JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** I primi $n di una classifica del Diario: «CNV 16 · IAM 13 · …». */
function classifica(array $righe, string $chiave, int $n, ?callable $nome = null): string {
    $out = [];
    foreach (array_slice($righe, 0, $n) as $x) $out[] = ($nome ? $nome($x[$chiave]) : $x[$chiave]) . ' ' . milair_nf($x['n']);
    return implode(' · ', $out);
}

/** Il testo di un riepilogo nella lingua del processo; finisce con «🔗 %LINK%» e gli hashtag. */
function riepilogo_testo(array $r, array $stili): string {
    $d = $r['digest'];
    $tot = $d['totals'] ?? [];
    $giorno = $r['giorni'] === 1;
    $c = $r['confronto'];
    $blocchi = [];

    $testa = ['📊 ' . ($giorno ? t('Il diario di %s', riepilogo_titolo_periodo($r)) : t('La settimana %s', riepilogo_titolo_periodo($r)))];
    $nv = (int)($tot['distinct_hex'] ?? 0);
    $nc = (int)($tot['events'] ?? 0);
    $riga = '✈️ ' . ($nv === 1 ? t('1 velivolo militare') : t('%s velivoli militari', milair_nf($nv))) . ', '
          . ($nc === 1 ? t('1 contatto') : t('%s contatti', milair_nf($nc)));
    if ($c) {
        $var = riepilogo_variazione($tot['distinct_hex'] ?? 0, $c['distinct_hex']);
        $mediaDi = (int)($c['giorni'] ?? 7);
        $riga .= ' (' . ($giorno ? ($mediaDi === 7 ? t('media dei 7 giorni prima: %s velivoli', milair_nf(round($c['distinct_hex'])))
                                                   : t('media dei %d giorni prima con dati: %s velivoli', $mediaDi, milair_nf(round($c['distinct_hex']))))
                                 : t('la settimana prima: %s velivoli', milair_nf($c['distinct_hex']))) . ($var !== '' ? ', ' . $var : '') . ')';
    }
    $testa[] = $riga;
    if ($giorno) {
        $ore = array_map('intval', $d['by_hour'] ?? []);
        if ($ore && max($ore) > 0) {
            $h = array_search(max($ore), $ore, true);
            $testa[] = '🕘 ' . t('Ora di punta: %s, %s contatti', sprintf('%02d–%02d', $h, ($h + 1) % 24), milair_nf(max($ore)));
        }
    } elseif ($r['per_giorno']) {
        $max = max(array_map(fn($x) => (int)($x['distinct_hex'] ?? 0), $r['per_giorno']));
        $g = array_search($max, array_map(fn($x) => (int)($x['distinct_hex'] ?? 0), $r['per_giorno']), true);
        $testa[] = '📅 ' . t('Il giorno più intenso: %s, %s velivoli', riepilogo_data($g, 'EEEE d'), milair_nf($max));
    }
    $blocchi[] = implode("\n", $testa);

    $chi = array_filter([
        ($s = classifica($d['by_operator'] ?? [], 'operator', 5)) !== '' ? '🏷️ ' . t('Operatori') . ': ' . $s : '',
        ($s = classifica($d['by_country'] ?? [], 'country', 5, fn($cc) => trim(countryToEmoji($cc) . ' ' . riepilogo_paese($cc)))) !== '' ? '🌍 ' . t('Nazioni') . ': ' . $s : '',
        ($s = classifica($d['by_model'] ?? [], 'model_t', 5)) !== '' ? '🛩️ ' . t('Modelli') . ': ' . $s : '',
    ]);
    if ($chi) $blocchi[] = t('Per numero di contatti:') . "\n" . implode("\n", $chi);

    $op = $d['new_operators'] ?? [];
    $paesi = array_map(fn($cc) => trim(countryToEmoji($cc) . ' ' . riepilogo_paese($cc)), $d['new_countries'] ?? []);
    $nuovi = array_filter([$op ? (count($op) === 1 ? t('operatore %s', $op[0]) : t('operatori %s', implode(', ', $op))) : '',
                           implode(', ', $paesi)]);
    $rari = array_map(fn($x) => trim(($x['callsign'] ?: $x['reg'] ?: strtoupper($x['hex'])) . ' (' . trim(($x['model_t'] ?? '') . ' ' . countryToEmoji($x['country'] ?? '')) . ') ' . $x['rarity']),
                      array_slice($d['rare_contacts'] ?? [], 0, 6));
    $novita = array_filter([
        $nuovi ? '🆕 ' . t('Mai visti nei 14 giorni prima: %s', implode(' · ', $nuovi)) : '',
        $rari ? '💎 ' . t('Contatti rari') . ': ' . implode(' · ', $rari) : '',
    ]);
    if ($novita) $blocchi[] = implode("\n", $novita);

    $wl = riepilogo_watchlist($d, $stili);
    if ($wl) {
        $n = array_sum(array_map(fn($w) => $w['int'] + $w['mil'], $wl));
        $per = [];
        foreach ($wl as $lista => $w) {
            $per[$w['fascia']][] = watchlist_etichetta($lista) . ' ' . milair_nf($w['int'] + $w['mil']) . ($w['mil'] ? ' (' . ($w['mil'] === 1 ? t('1 militare') : t('%s militari', milair_nf($w['mil']))) . ')' : '');
        }
        krsort($per);
        $righe = ['◆ ' . ($n === 1 ? t('Watchlist: 1 velivolo') : t('Watchlist: %s velivoli, dalla fascia più grave', milair_nf($n)))];
        foreach ($per as $f => $voci) $righe[] = (RIEPILOGO_FASCE[$f] ?? '▫️') . ' ' . implode(' · ', $voci);
        $blocchi[] = implode("\n", $righe);
    }

    $altro = [];
    if ($schemi = $d['patterns'] ?? []) {
        $nomi = ['orbita' => [t('orbita'), t('orbite')], 'circuito' => [t('circuito'), t('circuiti')],
                 'pettine' => [t('rilievo'), t('rilievi')], 'area' => [t('ingresso in area'), t('ingressi in area')]];
        $conta = array_count_values(array_map(fn($s) => (string)($s['type'] ?? ''), $schemi));
        arsort($conta);
        $altro[] = '🌀 ' . t('Schemi di volo: %s', milair_nf(count($schemi))) . ' (' . implode(', ', array_map(fn($k, $v) => $v . ' ' . ($nomi[$k][$v === 1 ? 0 : 1] ?? $k), array_keys($conta), $conta)) . ')';
    }
    $em = $d['emergencies'] ?? [];
    $altro[] = $em ? '🚨 ' . t('Squawk di emergenza') . ': ' . implode(' · ', array_map(fn($e) => trim(($e['callsign'] ?: strtoupper($e['hex'])) . ' ' . $e['squawk'] . ' ' . ($e['ora_it'] ?? '')), array_slice($em, 0, 5)))
                   : '✅ ' . t('Nessuno squawk di emergenza');
    $blocchi[] = implode("\n", $altro);

    $tag = ['#MilAirITA', '#MilAir', '#ADSB', '#OSINT', '#AvGeek', milair_en() ? '#MilitaryAviation' : '#AviazioneMilitare', milair_en() ? '#Italy' : '#Italia'];
    return implode("\n\n", $blocchi) . "\n🔗 %LINK%\n" . implode(' ', $tag);
}

// il giro ------------------------------------------------------------------------------------
$opz = array_slice($argv, 1);
$prova = in_array('--prova', $opz, true);
$tipo = in_array('settimana', $opz, true) ? 'settimana' : (in_array('giorno', $opz, true) ? 'giorno' : '');
$dal = null;
foreach ($opz as $o) if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $o)) $dal = $o;
try {
    if ($tipo === '') throw new RuntimeException('uso: php canale_riepiloghi.php giorno|settimana [AAAA-MM-GG] [--prova] [--di-nuovo]');
    $conf = conf();
    if (!$conf['attivo'] && !$prova) exit;
    require_once __DIR__ . '/riepilogo_lib.php';
    $periodo = riepilogo_periodo($tipo, $dal);
    if (!$periodo) throw new RuntimeException("$tipo $dal: periodo non valido o non ancora finito");
    $dal = $periodo[0];
    $stato = stato_db(!$prova);
    $fatto = null;
    // in prova lo stato si apre in sola lettura: prima del primo riepilogo la tabella non c'e'
    if (@$stato->querySingle("SELECT 1 FROM sqlite_master WHERE name = 'riepiloghi'")) {
        $st = $stato->prepare('SELECT inviato, tentativi FROM riepiloghi WHERE tipo = :t AND dal = :d');
        $st->bindValue(':t', $tipo);
        $st->bindValue(':d', $dal);
        $fatto = $st->execute()->fetchArray(SQLITE3_ASSOC);
    }
    if (!$prova && !in_array('--di-nuovo', $opz, true) && $fatto && ($fatto['inviato'] || $fatto['tentativi'] >= RIEPILOGO_TENTATIVI)) exit;

    $prima = $conf['lingua_link'];
    $d = [];
    foreach ([$prima, $prima === 'it' ? 'en' : 'it'] as $l) {
        $d[$l] = canale_processo([__FILE__, '--testo', $tipo, $l, $dal, $conf['base']], "riepilogo $tipo $dal, $l");
    }
    $post = canale_bilingue($d, $prima);
    if (!$post) throw new RuntimeException("riepilogo $tipo $dal: testo non disponibile");
    if ($prova) {
        echo $post['testo'] . "\n\n[anteprima: " . $post['link'] . ' · ' . mb_strlen($post['testo']) . " caratteri]\n";
        exit;
    }
    [$mid, $err] = invia($conf, $post);
    $up = $stato->prepare('INSERT INTO riepiloghi (tipo, dal, tentativi, inviato, message_id, errore) VALUES (:t, :d, 1, :i, :m, :e)
        ON CONFLICT (tipo, dal) DO UPDATE SET tentativi = tentativi + 1, inviato = :i, message_id = :m, errore = :e');
    $up->bindValue(':t', $tipo);
    $up->bindValue(':d', $dal);
    $up->bindValue(':i', $mid ? time() : null, $mid ? SQLITE3_INTEGER : SQLITE3_NULL);
    $up->bindValue(':m', $mid, $mid ? SQLITE3_INTEGER : SQLITE3_NULL);
    $up->bindValue(':e', $err, $err === null ? SQLITE3_NULL : SQLITE3_TEXT);
    $up->execute();
    riga_log($mid ? "pubblicato il riepilogo $tipo dal $dal, messaggio $mid" : "errore: riepilogo $tipo dal $dal non pubblicato: $err");
} catch (Throwable $e) {
    riga_log('errore: ' . $e->getMessage());
    exit(1);
}
