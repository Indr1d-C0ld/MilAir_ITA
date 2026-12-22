<?php
/**
 * Le schede del campo osservato nel canale Telegram: un post per ogni passaggio concluso, con
 * l'immagine tecnica e il testo nelle due lingue. Le pubblica il giro di canale_telegram.php.
 *
 * Si accende in MILAIR_DATI/campo.json, ed e' spento finche' non lo si chiede: il canale e'
 * pubblico, e chi osserva un campo vicino a casa dice a tutti dove abita.
 *
 *   "canale": true
 *   "canale": {"classi": ["mil"], "salta": ["H500", "IAM12"], "attesa_min": 45}
 *
 * classi: "mil" e "int" (velivoli seguiti), entrambe se non detto; salta: prefissi di hex,
 * nominativo, marche o modello; attesa_min: minuti dalla fine del passaggio, come gli altri
 * post se non detto. I privati non ci sono mai: il logger non dice chi siano. Dei velivoli
 * seguiti passano solo quelli che il canale gia' annuncia: gruppo che avvisa, attribuzione
 * verificata.
 */
require_once __DIR__ . '/canale_lib.php';
require_once __DIR__ . '/campo_scheda_lib.php';

const SCHEDE_MAX_GIRO = 3;
const SCHEDE_TENTATIVI = 3;
const SCHEDE_ETA_MAX = 3 * 3600;          // un passaggio finito da piu' tempo non si pubblica: niente raffiche dopo un fermo
const SCHEDE_MAX_CARATTERI = 1024;        // Telegram, per la didascalia di una foto

/** Le scelte in campo.json, o null se le schede non vanno nel canale. */
function schede_conf(?array $campo): ?array {
    $c = $campo['canale'] ?? null;
    return $c ? (is_array($c) ? $c : []) : null;
}

/** Il passaggio si pubblica? Con le colonne di campo_passaggi. */
function schede_ammesso(array $p, array $scelte, bool $interesse, SQLite3 $eventi, array $liste): bool {
    $classi = is_array($scelte['classi'] ?? null) ? $scelte['classi'] : ['mil', 'int'];
    if (!in_array($p['classe'], ['mil', 'int'], true) || !in_array($p['classe'], $classi, true)) return false;
    if ($p['classe'] === 'int' && (!$interesse || !isset($liste[(string)$p['interest']]) || watchlist_da_verificare($eventi, $p['hex'], $p['reg'] ?? null))) return false;
    foreach (is_array($scelte['salta'] ?? null) ? $scelte['salta'] : [] as $s) {
        if (!is_string($s) || $s === '') continue;
        foreach (['hex', 'callsign', 'reg', 'model_t'] as $k) if (stripos((string)($p[$k] ?? ''), $s) === 0) return false;
    }
    return true;
}

/** I passaggi conclusi fra $dal e $fino e non ancora pubblicati, dal piu' vecchio: [id => tentativi gia' fatti]. */
function schede_candidate(array $campo, array $conf, SQLite3 $stato, int $dal, int $fino): array {
    if (!is_file(EVENTS_DB_PATH)) return [];
    // prima la RAM e poi il disco: un passaggio scritto nel frattempo si trova comunque
    $tutti = array_map('campo_da_ram', array_filter(campo_vivo($campo['icao'])['attesa'], fn($x) => ($x['classe'] ?? 'gen') !== 'gen' && !empty($x['p'])));
    if ($db = campo_db()) {
        $st = $db->prepare("SELECT hex, inizio, fine, classe, interest, callsign, reg, model_t FROM campo_passaggi WHERE icao = :i AND fine >= :d AND classe IN ('mil', 'int')");
        $st->bindValue(':i', $campo['icao']);
        $st->bindValue(':d', $dal);
        $q = $st->execute();
        while ($x = $q->fetchArray(SQLITE3_ASSOC)) $tutti[] = $x;
    }
    $eventi = new SQLite3(EVENTS_DB_PATH, SQLITE3_OPEN_READONLY);
    $eventi->busyTimeout(5000);
    $liste = watchlist_da_notificare($eventi);
    unset($liste[WATCHLIST_GRUPPI['comportamento'][0]]);          // i voli in cerchio hanno il loro post
    $o = [];
    foreach ($tutti as $p) {
        $id = $p['hex'] . '-' . $p['inizio'];
        if (isset($o[$id]) || $p['fine'] < $dal || $p['fine'] > $fino || !campo_scheda_id($id)) continue;
        if (!schede_ammesso($p, schede_conf($campo) ?? [], in_array('interest', $conf['tipi'], true), $eventi, $liste)) continue;
        $f = null;
        if ($st = @$stato->prepare('SELECT inviato, tentativi FROM schede WHERE id = :i')) {
            $st->bindValue(':i', $id);
            $f = $st->execute()->fetchArray(SQLITE3_ASSOC);
            if ($f && ($f['inviato'] || $f['tentativi'] >= SCHEDE_TENTATIVI)) continue;
        }
        $o[$id] = [$p['fine'], (int)($f['tentativi'] ?? 0)];
    }
    asort($o);
    return array_column(array_map(fn($k, $x) => [$k, $x[1]], array_keys($o), $o), 1, 0);
}

/**
 * (interno, un processo per lingua) Le parti del post; con $png scrive li' l'immagine.
 * Un post non si corregge da solo: se alla cartina manca un pezzo si riprova al giro dopo, a meno di $comunque.
 */
function scheda_parti(string $id, string $png, bool $comunque): ?array {
    $chi = campo_scheda_id($id);
    $campo = campo_conf();
    if (!$chi || !$campo || !($p = campo_passaggio($campo, ...$chi)) || $p['stato'] !== 'finito' || !in_array($p['classe'], ['mil', 'int'], true)) return null;
    $e = fn($s) => htmlspecialchars((string)$s, ENT_NOQUOTES);
    $x = campo_scheda_testi($campo, $p, 'uscita');
    $righe = explode("\n", $x['dettaglio']);
    $link = $x['link'];
    // un contatto mai registrato non ha una scheda da aprire
    if (isset($p['chi']['hex'])) $link[] = [t('scheda'), condividi_link(milair_lingua(), 7, $p['hex'], $p['chi']['nominativo'] ?? null)];
    $link[] = [t('campo'), condividi_base() . 'campo.php'];
    if ($png !== '') {
        $immagine = campo_scheda_png($campo, $p);
        if (ci_mancate() && !$comunque) { fwrite(STDERR, 'cartina incompleta, si riprova'); return null; }
        if (file_put_contents($png, $immagine) === false) return null;
    }
    return [
        'testo' => '<b>' . $e($x['titolo']) . "</b>\n" . $e($x['dettaglio']),
        'corto' => '<b>' . $e($x['titolo']) . "</b>\n" . $e(implode("\n", array_filter($righe, fn($r) => !str_starts_with($r, '• ')))),
        'link' => implode(' · ', array_map(fn($l) => '<a href="' . htmlspecialchars($l[1]) . '">' . $e($l[0]) . '</a>', $link)),
        'tag' => explode(' ', condividi_tag($p['chi'])),
        'testa' => '📍 <b>' . $e($campo['nome'] . ' (' . $campo['icao'] . ')') . '</b> · ' . condividi_data($p['vic_t'], 'd/m/Y H:i'),
        'nome' => $p['chi']['nome'],
    ];
}

/** I caratteri come li conta Telegram: senza i tag, in unita' UTF-16. */
function scheda_lunga(string $html): int {
    return intdiv(strlen(mb_convert_encoding(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5), 'UTF-16LE', 'UTF-8')), 2);
}

/** La didascalia nelle due lingue; se non ci sta, via via piu' corta. $d: lingua => scheda_parti(), prima quella del link. */
function scheda_didascalia(array $d): string {
    $d = array_filter($d);
    $a = reset($d);
    $bandiera = ['it' => '🇮🇹', 'en' => '🇬🇧'];
    $tag = array_values(array_unique(array_merge(...array_column($d, 'tag'))));
    $due = fn(string $k) => implode("\n\n", array_map(fn($l) => '━━━ ' . $bandiera[$l] . " ━━━\n" . $d[$l][$k], array_keys($d)));
    foreach ([[$due('testo'), $tag], [$due('testo'), array_slice($tag, 0, 5)], [$due('corto'), array_slice($tag, 0, 5)], [$a['testo'], array_slice($tag, 0, 5)], [$a['corto'], []]] as [$corpo, $h]) {
        $s = trim($a['testa'] . "\n\n$corpo\n\n🔗 " . $a['link'] . "\n" . implode(' ', $h));
        if (scheda_lunga($s) <= SCHEDE_MAX_CARATTERI) break;
    }
    return $s;
}

/** Il post di un passaggio (con $comunque anche se la cartina ha dei buchi): ['testo', 'png' => file da cancellare, 'nome'], o null. */
function scheda_post(array $conf, string $id, bool $comunque = false): ?array {
    $prima = $conf['lingua_link'];
    $png = tempnam(MILAIR_RAM, 'scheda');
    $d = [];
    foreach ([$prima, $prima === 'it' ? 'en' : 'it'] as $l)
        $d[$l] = canale_processo([__DIR__ . '/canale_telegram.php', '--campo', $l, $id, $conf['base'], $l === $prima ? $png : '', $comunque ? 'comunque' : ''], "scheda $l di $id");
    if (empty($d[$prima]) || !filesize($png)) { unlink($png); return null; }
    return ['testo' => scheda_didascalia($d), 'png' => $png, 'nome' => $d[$prima]['nome']];
}

/** sendPhoto, con gli stessi esiti di invia(). */
function scheda_invia(array $conf, array $post): array {
    return canale_chiama($conf, 'sendPhoto', ['chat_id' => $conf['chat'], 'caption' => $post['testo'], 'parse_mode' => 'HTML', 'photo' => new CURLFile($post['png'], 'image/png', 'scheda.png')]);
}

/** Il giro delle schede. Con $prova stampa e non scrive ne' invia. */
function schede_giro(array $conf, SQLite3 $stato, bool $prova): void {
    $campo = campo_conf();
    if (($scelte = schede_conf($campo)) === null) return;
    $inizio = meta($stato, 'schede_inizio');
    if ($inizio === null && !$prova) {
        $st = $stato->prepare("INSERT INTO meta (k, v) VALUES ('schede_inizio', :v)");
        $st->bindValue(':v', $inizio = (string)time());
        $st->execute();
        riga_log("schede di {$campo['icao']}: si pubblicano i passaggi da adesso in poi");
    }
    $attesa = max(0, (int)($scelte['attesa_min'] ?? $conf['attesa_min']));
    $dal = $prova ? time() - 86400 : max((int)$inizio, time() - SCHEDE_ETA_MAX - $attesa * 60);
    foreach (array_slice(schede_candidate($campo, $conf, $stato, $dal, time() - $attesa * 60), 0, $prova ? null : SCHEDE_MAX_GIRO, true) as $id => $tentativi) {
        $p = scheda_post($conf, $id, $prova || $tentativi >= SCHEDE_TENTATIVI - 1);
        if ($prova) {
            echo "\n===== scheda $id · " . ($p ? scheda_lunga($p['testo']) . " caratteri\n" . $p['testo'] . "\n[immagine: " . filesize($p['png']) . " byte]\n" : "non disponibile\n");
            if ($p) unlink($p['png']);
            continue;
        }
        [$mid, $err, $aspetta] = $p ? scheda_invia($conf, $p) : [null, 'scheda non disponibile', 0];
        if ($p) unlink($p['png']);
        // come per gli altri post, la rete e le attese chieste da Telegram non contano come tentativi
        $st = $stato->prepare('INSERT INTO schede (id, tentativi, inviato, message_id, errore) VALUES (:i, :n, :q, :m, :e)
            ON CONFLICT (id) DO UPDATE SET tentativi = tentativi + :n, inviato = :q, message_id = :m, errore = :e');
        foreach ([':i' => $id, ':n' => $aspetta > 0 || str_starts_with((string)$err, 'rete:') ? 0 : 1, ':q' => $mid ? time() : null, ':m' => $mid, ':e' => $err] as $k => $v) $st->bindValue($k, $v);
        $st->execute();
        riga_log($mid ? "pubblicata la scheda $id {$p['nome']}, messaggio $mid" : "errore: scheda $id non pubblicata: $err");
        if ($aspetta > 0) return;
        sleep(2);
    }
}
