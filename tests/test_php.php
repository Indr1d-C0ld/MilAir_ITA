<?php
/**
 * Test delle pagine e delle funzioni PHP, su un'installazione nuova e vuota in una cartella
 * temporanea: nessun dato reale, nessuna richiesta a servizi esterni.
 *
 *     php tests/test_php.php          (servono sqlite3, gd e python3 con requests)
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
$radice = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/milair-test-' . getmypid();
mkdir("$tmp/ram/sessions", 0700, true); mkdir("$tmp/dati", 0700);
putenv("MILAIR_DATI=$tmp/dati"); putenv("MILAIR_RAM=$tmp/ram"); putenv('MILAIR_SENZA_AVVISI=1');
$ko = 0; $n = 0;
function prova(string $cosa, mixed $avuto, mixed $atteso = true): void {
    global $ko, $n; $n++;
    if ($avuto === $atteso) { echo "ok    $cosa\n"; return; }
    $ko++; echo "ROTTO $cosa: avuto " . json_encode($avuto) . ', atteso ' . json_encode($atteso) . "\n";
}
register_shutdown_function(function () use ($tmp) { global $server; if ($server) proc_terminate($server); exec('rm -rf ' . escapeshellarg($tmp)); });

exec('cd ' . escapeshellarg($radice) . ' && python3 -B -c ' . escapeshellarg("import flight_mil_ita as f; f.apri_db('$tmp/dati/events.db').close()"), $o, $rc);
prova('il logger crea il database', $rc, 0);
$db = new SQLite3("$tmp/dati/events.db"); $db->enableExceptions(true);
$ieri = gmdate('Y-m-d', time() - 86400); $quando = "$ieri 10:00:00 UTC";
$ev = function (string $hex, string $t, ?string $cs, string $reg = 'MM1', string $mod = 'C130') use ($db) {
    $v = fn($x) => $x === null ? 'NULL' : "'" . SQLite3::escapeString($x) . "'";
    $db->exec("INSERT INTO events (first_seen_utc, hex, callsign, reg, model_t, lat, lon, alt_ft, gs_kt, squawk) VALUES ('$t', '$hex', {$v($cs)}, '$reg', '$mod', 42, 12, 20000, 300, '1234')");
    $db->exec("INSERT INTO aircraft (hex, first_seen_utc, last_seen_utc, seen_count, callsign, reg, model_t, lat, lon, alt_ft, gs_kt) VALUES ('$hex', '$t', '$t', 1, {$v($cs)}, '$reg', '$mod', 42, 12, 20000, 300)
               ON CONFLICT(hex) DO UPDATE SET last_seen_utc = '$t'");
    $db->exec("INSERT OR IGNORE INTO aircraft_identity (hex, callsign, reg, model_t, first_seen_utc, last_seen_utc) VALUES ('$hex', {$v($cs)}, '$reg', '$mod', '$t', '$t')");
    $db->exec("INSERT OR IGNORE INTO daily_hex VALUES ('$hex', '" . substr($t, 0, 10) . "')");
};
$ev('33ffea', "$ieri 09:00:00 UTC", 'IAM1'); $ev('33ffea', $quando, 'IAM2'); $ev('33fffb', $quando, 'TIGER1', 'SBAGLIATA', 'P180');

require "$radice/percorsi.php"; require "$radice/escape_lib.php"; require "$radice/table_lib.php"; require "$radice/diary_lib.php"; require "$radice/immagine_lib.php"; require_once "$radice/auth.php"; require_once "$radice/anomalie_lib.php"; require_once "$radice/ia_lib.php"; require_once "$radice/ia_coda_lib.php";

// chi usa le costanti di percorsi.php deve caricarlo, da se' o con una libreria (che lo riceve da chi la chiama): i loghi settimanali si erano fermati cosi'
$orfani = array_filter(glob("$radice/*.php"), fn($f) => basename($f) !== 'percorsi.php' && !str_ends_with($f, '_lib.php') && preg_match('/\\b(MILAIR_(DATI|RAM|USER_AGENT)|[A-Z]+_DB_PATH)\\b/', $x = file_get_contents($f)) && !preg_match('/^\\s*(require|include)(_once)?\\b.*(percorsi|auth|_lib)\\.php/m', $x));
prova('ogni script carica i percorsi che usa', array_values(array_map('basename', $orfani)), []);

// --- funzioni
prova('un campo vuoto non sta in un intervallo', patternMatch('', '0 - 9'), false);
prova('un valore dentro l\'intervallo si\'', patternMatch('0123', '0000 - 0777'));
prova('poligono con coordinate rotte scartato', geojson_polygons('{"type":"Polygon","coordinates":"abc"}'), []);
prova('poligono con meno di 4 punti scartato', geojson_polygons('{"type":"Polygon","coordinates":[[[1,2],[3,4]]]}'), []);
prova('poligono buono tenuto', count(geojson_polygons('{"type":"Polygon","coordinates":[[[11,41],[13,41],[13,43],[11,41]]]}')), 1);
$ora = time();
prova('sessione recente valida', sessione_valida(['creata' => $ora - 86400, 'ultima' => $ora - 60], $ora));
prova('sessione ferma da 13 ore scaduta', sessione_valida(['creata' => $ora - 86400, 'ultima' => $ora - 46800], $ora), false);
prova('sessione di 31 giorni scaduta', sessione_valida(['creata' => $ora - 31 * 86400, 'ultima' => $ora - 60], $ora), false);
$t0 = microtime(true); $im = imagecreatetruecolor(400, 60); ci_testo($im, 'sans', 10, 0, 20, '#ffffff', str_repeat('W', 8000), 200);
prova('testo di 8.000 caratteri in meno di un secondo', microtime(true) - $t0 < 1);

// contatori: 8 processi insieme, 100 richieste l'uno, tetto 50
$cmd = PHP_BINARY . ' -r ' . escapeshellarg("require '$radice/percorsi.php'; \$k = 0; for (\$i = 0; \$i < 100; \$i++) \$k += contatore_sotto('$tmp/ram/prova', 50) ? 1 : 0; echo \$k;");
$p = []; $tot = 0;
for ($i = 0; $i < 8; $i++) { $p[$i] = popen($cmd, 'r'); } foreach ($p as $h) { $tot += (int)stream_get_contents($h); pclose($h); }
prova('contatore atomico: passano esattamente 50', $tot, 50);

// --- regole: vince la piu' recente
$db->exec("CREATE TABLE IF NOT EXISTS row_rules (id INTEGER PRIMARY KEY AUTOINCREMENT, field TEXT, pattern TEXT, bg_color TEXT, bold INTEGER)");
$db->exec("INSERT INTO row_rules (field, pattern, bg_color, bold) VALUES ('hex','33','#111111',0), ('hex','33','#222222',0)");
foreach (['note_rules (id INTEGER PRIMARY KEY, field TEXT, pattern TEXT, note TEXT)', 'marker_rules (id INTEGER PRIMARY KEY, field TEXT, pattern TEXT, emoji TEXT)', 'markers (hex TEXT PRIMARY KEY, emoji TEXT)',
          'favorites (hex TEXT PRIMARY KEY, note TEXT, created_at TEXT)', 'notes (hex TEXT PRIMARY KEY, note TEXT)',
          'manual_overrides (hex TEXT PRIMARY KEY, reg TEXT, callsign TEXT, model_t TEXT, updated_at TEXT)'] as $s) $db->exec("CREATE TABLE IF NOT EXISTS $s");
exec('cd ' . escapeshellarg($radice) . ' && ' . PHP_BINARY . ' update_rarity.php 2>&1', $o2, $rc); prova('rarita\' calcolata', $rc, 0);
$db->exec("INSERT INTO manual_overrides (hex, reg, callsign) VALUES ('33fffb','GIUSTA',NULL), ('33ffea',NULL,'CORRETTO')");
$t = table_load($db, table_params([]));
prova('regole di riga: la piu\' recente per prima', $t['rowRules'][0]['bg_color'] ?? null, '#222222');
$cs = array_column(array_filter($t['rows'], fn($r) => $r['hex'] === '33ffea'), 'callsign'); sort($cs);
prova('il nominativo corretto non schiaccia le altre identita\'', $cs, ['IAM1', 'IAM2']);
$c2 = new SQLite3("$tmp/dati/events.db", SQLITE3_OPEN_READONLY); ambito_contatti($c2, 'mil');
prova('le correzioni valgono nelle viste di mappa e statistiche', $c2->querySingle("SELECT reg FROM aircraft WHERE hex='33fffb'"), 'GIUSTA');
prova('... e negli eventi del Diario', $c2->querySingle("SELECT reg FROM events WHERE hex='33fffb'"), 'GIUSTA');

// --- Diario: un giorno chiuso tiene i suoi rari
$dg = diary_build_digest(new SQLite3("$tmp/dati/events.db"), $ieri); $dg['rare_contacts'] = [['hex' => 'aaaaaa'], ['hex' => '000001']];
diary_store_digest($db, $ieri, $dg); $dg['rare_contacts'] = []; diary_store_digest($db, $ieri, $dg);
prova('rigenerare un giorno chiuso non cambia i rari', (function (array $x) { return [$x['rare_contacts'], $x['totals']['rare']]; })(json_decode(diary_get($db, $ieri)['digest_json'], true)), [[['hex' => 'aaaaaa']], 1]);

// --- alert: segno sull'ora, non sul rowid
$auth = get_auth_db();
$auth->exec("INSERT INTO users (username, password_hash, role) VALUES ('capo', '" . password_hash('prova-prova-1', PASSWORD_BCRYPT, ['cost' => 12]) . "', 'admin'), ('collab', '" . password_hash('prova-prova-2', PASSWORD_BCRYPT, ['cost' => 12]) . "', 'collaboratore')");
$scan = fn() => exec('cd ' . escapeshellarg($radice) . ' && ' . PHP_BINARY . ' alert_scan.php 2>&1');
$scan();
$db->exec("DELETE FROM events WHERE rowid = (SELECT MAX(rowid) FROM events)");
$db->exec("INSERT INTO events (first_seen_utc, hex, callsign, squawk) VALUES ('" . gmdate('Y-m-d H:i:s') . " UTC', '33ffea', 'IAM2', '7700')");
$scan();
prova('dopo una cancellazione il 7700 avvisa ancora', (int)$auth->querySingle("SELECT COUNT(*) FROM alerts WHERE alert_type = 'emergency_squawk'"), 1);
$scan(); prova('... e una volta sola', (int)$auth->querySingle("SELECT COUNT(*) FROM alerts WHERE alert_type = 'emergency_squawk'"), 1);
$auth->exec("INSERT INTO alerts (alert_type, title) VALUES ('new_request', 'Segreto di chi scrive')");

// --- basi e rotte: un volo Pratica di Mare -> Pisa, uno mai decollato
$tr = new SQLite3("$tmp/dati/tracce.db");
$tr->exec('CREATE TABLE gps (ora INTEGER NOT NULL, lat INTEGER NOT NULL, lon INTEGER NOT NULL, aerei INTEGER NOT NULL, scarsi INTEGER NOT NULL, persi INTEGER NOT NULL, PRIMARY KEY (ora, lat, lon)) WITHOUT ROWID');
$h = intdiv(time(), 3600) - 2;
$tr->exec("INSERT INTO gps VALUES ($h, 44, -2, 12, 5, 4), ($h, 36, 20, 10, 3, 0), ($h, 50, 9, 4, 1, 1), ($h, 41, 12, 20, 0, 0)");
$tr->exec("CREATE TABLE voli (hex TEXT, inizio INTEGER, fine INTEGER, interest TEXT, da TEXT, da_certo INTEGER, a TEXT, a_certo INTEGER, volato INTEGER, PRIMARY KEY (hex, inizio))");
$t1 = strtotime($quando) - 60;
$tr->exec("INSERT INTO voli VALUES ('33ffea', $t1, " . ($t1 + 3000) . ", NULL, 'LIRE', 1, 'LIRP', 0, 1), ('33fffb', $t1, " . ($t1 + 300) . ", NULL, NULL, NULL, NULL, NULL, 0)");
// --- campo osservato: un militare che fa un touch and go, un volo seguito, una compagnia, tre privati
file_put_contents("$tmp/dati/campo.json", '{"icao": "LIRP", "piste": [{"nome": "04/22", "a": [43.67, 10.38], "b": [43.69, 10.40]}]}');
exec('cd ' . escapeshellarg($radice) . ' && python3 -B -c ' . escapeshellarg("import sqlite3, flight_mil_ita as f; c = sqlite3.connect('$tmp/dati/tracce.db'); [c.execute(q) for q in f.CAMPO_SCHEMA]; c.commit()"), $o3, $rc); prova('il logger crea le tabelle del campo', $rc, 0);
$man = '[{"t":' . ($t1 + 100) . ',"pista":"04","ft":0,"tipo":"touch_and_go","certo":1}]';
$cp = $tr->prepare('INSERT INTO campo_passaggi (icao, hex, inizio, fine, tipo, certo, classe, interest, callsign, reg, model_t, vic_t, vic_nm, vic_ft, min_ft, gs, pista, qnh, manovre, dati) VALUES (\'LIRP\', :h, :i, :f, :t, 1, :c, :n, :cs, NULL, NULL, :v, 0.1, 0, 20, 90, :p, 1013, :m, :d)');
foreach ([['33ffea', 'toccata', 'mil', null, null, '04', $man], ['300002', 'arrivo', 'int', 'RISERVATA', 'SEGUITO1', null, null], ['300001', 'partenza', 'civ', null, 'RYR<b>1', null, null]] as [$hx, $tp, $cl, $in, $cs2, $pi, $mm2]) {
    foreach ([':h' => $hx, ':i' => $t1, ':f' => $t1 + 300, ':t' => $tp, ':c' => $cl, ':n' => $in, ':cs' => $cs2, ':v' => $t1 + 100, ':p' => $pi, ':m' => $mm2] as $kk => $vv) $cp->bindValue($kk, $vv);
    $cp->bindValue(':d', gzcompress(json_encode([[$t1, 43.6, 10.3, 1500, 120, 30], [$t1 + 100, 43.68, 10.39, null, 90, 40], [$t1 + 300, 43.8, 10.5, 1500, 120, 30]])), SQLITE3_BLOB); $cp->execute(); $cp->reset();
}
$tr->exec('INSERT INTO campo_ore VALUES (\'LIRP\', ' . intdiv($t1, 3600) . ", 'gen', 'locale', 3), ('LIRP', " . intdiv($t1, 3600) . ", 'mil', 'toccata', 1)");
$tr->exec("INSERT INTO campo_stato VALUES ('LIRP', $t1, $t1)");
$vivoT = time();
file_put_contents("$tmp/ram/campo-vivo.json", json_encode(['agg' => time(), 'icao' => 'LIRP', 'meteo' => [time(), 1023.0, null, 4], 'attesa' => [],
    'vivi' => ['300abc' => ['hex' => '300abc', 'u' => time(), 'classe' => 'gen', 'p' => [[$vivoT, 43.68, 10.39, 900, 90, 30]]], '33ffea' => ['hex' => '33ffea', 'callsign' => 'IAM77', 'u' => time(), 'classe' => 'mil', 'p' => [[$vivoT, 43.68, 10.39, 1000, 90, 30]]]]]));
$tr->close();

// --- anomalie: funzioni pure
$gg = []; for ($i = 0; $i < 100; $i++) $gg[gmdate('Y-m-d', 1780000000 + $i * 86400)] = $i;
$t0 = strtotime(array_key_first($gg) . ' 09:00:00 UTC');
$st = []; for ($i = 0; $i < 40; $i++) $st[] = anomalie_voce($t0 + $i * 86400, 'FLTCK' . $i);
$dopo = fn(int $g, int $ore = 0) => $t0 + $g * 86400 + $ore * 3600;
prova('contatto abituale: nessuna anomalia', anomalie_contatto($st, $dopo(40), 'FLTCK9', $gg), []);
prova('prefisso mai usato', array_keys(anomalie_contatto($st, $dopo(40), 'IAM1482', $gg)), ['nominativo']);
prova('nominativo non ancora ricevuto: niente', anomalie_contatto($st, $dopo(40), '', $gg), []);
$mm = array_merge($st, [anomalie_voce($dopo(40), '')]);
prova('senza nominativo due volte di fila', array_keys(anomalie_contatto($mm, $dopo(40) + 1800, '', $gg)), ['muto']);
prova('... ma non se era gia\' successo', anomalie_contatto(array_merge($mm, [anomalie_voce($dopo(40) + 1800, ''), anomalie_voce($dopo(41), '')]), $dopo(41) + 1800, '', $gg), []);
prova('ritorno dopo 20 giorni', array_keys(anomalie_contatto($st, $dopo(59), 'FLTCK9', $gg)), ['assenza']);
prova('orario mai visto', array_keys(anomalie_contatto($st, $dopo(40, 12), 'FLTCK9', $gg)), ['orario']);
prova('poca storia: nessun giudizio', anomalie_contatto(array_slice($st, 0, 6), $dopo(60, 12), 'IAM1', $gg), []);
prova('un buco di raccolta non e\' un\'assenza', anomalie_contatto($st, $dopo(59), 'FLTCK9', array_flip(array_merge(array_slice(array_keys($gg), 0, 40), array_slice(array_keys($gg), 59)))), []);
prova('picco di un operatore', [anomalie_picco(5, array_fill(0, 28, 1)) !== null, anomalie_picco(5, array_fill(0, 28, 4)), anomalie_picco(9, [1, 1])], [true, null, null]);

// ... e dal vivo: un velivolo abitudinario cambia nominativo, 000001 no
for ($i = 25; $i > 0; $i--) foreach (['33aaaa', '000001'] as $h)
    $db->exec("INSERT INTO events (first_seen_utc, hex, callsign) VALUES ('" . gmdate('Y-m-d H:i:s', time() - $i * 3600 - 86400) . " UTC', '$h', 'SOLITO$i')");
$auth->exec("UPDATE alert_scan_checkpoint SET ultimo_utc = '" . gmdate('Y-m-d H:i:s', time() - 2) . " UTC'");
foreach (['33aaaa', '000001'] as $h) $db->exec("INSERT INTO events (first_seen_utc, hex, callsign) VALUES ('" . gmdate('Y-m-d H:i:s', time() + 1) . " UTC', '$h', 'NUOVO1')");
$scan(); $scan();
prova('un solo avviso, con il motivo', $auth->querySingle("SELECT COUNT(*) || '|' || MAX(hex) || '|' || MAX(detail LIKE 'Usa NUOVO1; di solito SOLITO (25 volte su 25)%') FROM alerts WHERE alert_type = 'anomalia'"), '1|33aaaa|1');

prova('motivo: riconosciuto, tradotto e con i numeri all\'inglese', array_map(fn($l) => trim((string)shell_exec(PHP_BINARY . ' -r ' . escapeshellarg("define('MILAIR_LINGUA_FORZATA', '$l'); require '$radice/lingua_lib.php'; require '$radice/anomalie_lib.php'; echo anomalie_motivo('5 velivoli RCH in un giorno; di solito 1,3'), '|', anomalie_motivo('torna dopo 72 giorni; la sua assenza più lunga era di 21'), '|', anomalie_motivo('altro');"))), ['it', 'en']),
    ['5 velivoli RCH in un giorno; di solito 1,3|torna dopo 72 giorni; la sua assenza più lunga era di 21|altro', '5 RCH aircraft in one day; usually 1.3|back after 72 days; its longest absence so far was 21|altro']);
$mm = array_merge($st, [anomalie_voce($dopo(40), '')]);
foreach ([anomalie_contatto($st, $dopo(40), 'IAM1482', $gg), anomalie_contatto($mm, $dopo(40) + 1800, '', $gg), anomalie_contatto($st, $dopo(59), 'FLTCK9', $gg), anomalie_contatto($st, $dopo(40, 12), 'FLTCK9', $gg)] as $x) foreach ($x as $k => $m)
    prova("il motivo «{$k}» ha la sua frase da tradurre", count(array_filter(ANOMALIE_MOTIVI, fn($f) => preg_match('/^' . str_replace('%s', '\S+', preg_quote($f, '/')) . '$/u', $m))), 1);

// --- pagine, via HTTP
$porta = random_int(20000, 40000);
file_put_contents("$tmp/dati/base_url", 'https://esempio.test/milair/');
$server = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', "error_log=$tmp/err.log", '-S', "127.0.0.1:$porta", '-t', $radice], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $tubi);
usleep(700000);
function http(string $u, string $jar = '', ?array $post = null, array $h = []): array {
    global $porta; $c = curl_init("http://127.0.0.1:$porta/$u");
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 60]);
    if ($jar) curl_setopt_array($c, [CURLOPT_COOKIE => (string)@file_get_contents($jar), CURLOPT_HEADERFUNCTION => function ($c, $r) use ($jar) {
        if (preg_match('/^Set-Cookie: (MILAIRSESSID=[^;]+)/i', $r, $m)) file_put_contents($jar, $m[1]); return strlen($r); }]);
    if ($post) curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post));
    $b = curl_exec($c); return [curl_getinfo($c, CURLINFO_RESPONSE_CODE), (string)$b];
}
function entra(string $u, string $p, string $jar): void {
    [, $b] = http('login.php', $jar); preg_match('/name="csrf_token" value="([^"]+)"/', $b, $m);
    prova("accesso di $u", http('login.php', $jar, ['csrf_token' => $m[1] ?? '', 'username' => $u, 'password' => $p])[0], 302);
}
foreach (['index.php', 'map.php', 'heatmap.php', 'stats.php', 'schemi.php', 'basi.php', 'basi.php?base=LIRE&tipo=tutti&giorni=0', 'basi.php?base[]=1', 'basi.php?base=XXXX', 'gps.php', 'gps.php?giorni[]=1', 'diary.php', 'favorites.php', 'metodo.php', 'richieste.php', 'scheda.php?hex=33ffea',
          'index.php?hex[]=1', 'index.php?date_from[]=1', 'heatmap.php?hex[]=1', 'diary.php?day[]=1', "diary.php?p=2"] as $u) prova("$u risponde", http($u)[0], 200);
foreach (['track.php', 'scheda.php'] as $u) prova("$u con un array: 400, non 500", http("$u?hex[]=1")[0], 400);
$b = http('basi.php')[1];
prova('la rotta compare, con il nominativo di quel volo', array_values(array_filter(['Pratica di Mare', 'Pisa', 'IAM2', '≈'], fn($x) => !str_contains($b, $x))), []);
$b = http('gps.php?giorni=1')[1];
prova('GPS: due episodi, un giudizio per ciascuno, un aereo solo non basta', [substr_count($b, '<td>Probabile disturbo</td>'), substr_count($b, '<td>Da valutare</td>'), str_contains($b, '44–45° N, 1–2° O'), str_contains($b, '50–51°')], [1, 1, true, false]);
prova('chi resta a terra non e\' un volo', str_contains($b, 'TIGER1'), false);
prova('messaggio inventato nel Diario non mostrato', str_contains(strip_tags(http('diary.php?m=SitoTrasferito')[1]), 'SitoTrasferito'), false);
$b = http('condividi.php/it/30/33ffea', '', null, ['Host: sito-falso.example'])[1];
prova('l\'Host del visitatore non entra nei link', !str_contains($b, 'sito-falso') && str_contains($b, 'https://esempio.test/milair/condividi.php'));
prova('immagine di un periodo inesistente: 404', http('diario_immagine.php/it/2031-01-01.png')[0], 404);
entra('capo', 'prova-prova-1', "$tmp/a"); entra('collab', 'prova-prova-2', "$tmp/c");
foreach (["alerts.php?date_from=$ieri", "alerts.php?date_from=$ieri&date_to=$ieri&sort=hex", 'alerts.php?search=%25', 'alerts.php?type[]=x', 'rules.php', 'anomalie.php', 'anomalie.php?tipo=nominativo&giorni=0', 'anomalie.php?tipo[]=x', 'scheda.php?hex=33ffea'] as $u) prova("$u risponde", http($u, "$tmp/a")[0], 200);
prova('anomalie: solo dopo il login', http('anomalie.php')[0], 302);
prova('anomalie: la pagina dice il motivo', str_contains(http('anomalie.php', "$tmp/a")[1], 'di solito SOLITO'));
prova('... e la scheda no, a chi non ha l\'accesso', str_contains(http('scheda.php?hex=33aaaa')[1], 'Comportamenti insoliti'), false);
prova('l\'admin vede le richieste di accesso', str_contains(http('alerts.php', "$tmp/a")[1], 'Segreto di chi scrive'));
prova('il collaboratore no', str_contains(http('alerts.php', "$tmp/c")[1] . http('index.php', "$tmp/c")[1], 'Segreto di chi scrive'), false);
prova('nessun rimando a news_article.php', (bool)preg_match('/news_article/', file_get_contents("$radice/alerts.php")), false);
prova('Metodo e fonti non cita piu\' jsDelivr', str_contains(http('metodo.php')[1], 'jsDelivr'), false);
// --- la nostra stazione: chi la vede, e che non se ne dica niente agli altri
$st = fn(?string $chi) => $chi === null ? @unlink("$tmp/dati/stazione.json") : file_put_contents("$tmp/dati/stazione.json", json_encode(['url' => 'http://127.0.0.1:9/tar1090', 'nome' => 'Nodo <b>uno</b>', 'visibile' => $chi]));
prova('stazione non configurata: 404 anche all\'admin, niente menu', [http('stazione.php', "$tmp/a")[0], str_contains(http('index.php', "$tmp/a")[1], 'stazione.php')], [404, false]);
$st('admin');
prova('configurata ma senza dati: risponde', http('stazione.php', "$tmp/a")[0], 200);
$py = "import flight_mil_ita as f, time, json, sqlite3, zlib
t = time.time() // 3600 * 3600 - 7200 + 60
s = f.Stazione('$tmp/dati/tracce.db', '$tmp/dati/stazione.json')
s.leggi = lambda n: {'now': adesso, 'aircraft': [{'hex': '33ffea', 'type': 'adsb_icao', 'seen': 1, 'seen_pos': 1, 'lat': 42.2, 'lon': 12.2, 'alt_baro': 3000, 'rssi': -9.5}]} if n == 'aircraft.json' else {'last15min': {'messages_valid': 5000, 'local': {'signal': -7, 'noise': -23}}}
for m in range(10):
    adesso = t + m * 60
    s.osserva(adesso, {'33ffea'}, {'33ffea': {'i': int(t)}})
s.ferma()
c = sqlite3.connect('$tmp/dati/tracce.db')
with c:
    c.execute('CREATE TABLE IF NOT EXISTS tracce (hex TEXT NOT NULL, inizio INTEGER NOT NULL, fine INTEGER NOT NULL, punti INTEGER NOT NULL, interest TEXT, dati BLOB NOT NULL, PRIMARY KEY (hex, inizio)) WITHOUT ROWID')
    c.execute('INSERT OR REPLACE INTO tracce VALUES (?,?,?,?,?,?)', ('33ffea', int(t), int(t) + 19 * 60, 2, None, zlib.compress(json.dumps([[int(t), 42.2, 12.2, 3000, 200, 90], [int(t) + 1140, 42.4, 12.6, 3000, 200, 90]]).encode())))
c.close()";
$o = []; exec('cd ' . escapeshellarg($radice) . ' && python3 -B -c ' . escapeshellarg($py) . ' 2>&1', $o, $rc);
prova('il logger scrive i dati della stazione', [$rc, $o], [0, []]);
$b = http('stazione.php?giorni=1', "$tmp/a")[1];
prova('stazione: volo, meta\' del percorso, nome in chiaro', [str_contains($b, 'hex=33ffea'), str_contains($b, '<td>50%</td>'), str_contains($b, 'Nodo &lt;b&gt;uno'), str_contains($b, '127.0.0.1:9')], [true, true, true, false]);
foreach (['7', '90'] as $g) prova("stazione.php?giorni=$g risponde", http("stazione.php?giorni=$g", "$tmp/a")[0], 200);
prova('stazione.php con un array risponde', http('stazione.php?giorni[]=1', "$tmp/a")[0], 200);
$vede = function (string $jar) use ($tmp): array {
    $t = http('index.php?date_from=2020-01-01', $jar)[1];
    return [http('stazione.php', $jar)[0], str_contains($t, 'stazione.php'), str_contains($t, '📶'), str_contains(http('scheda.php?hex=33ffea', $jar)[1], '📶')];
};
prova('admin: pagina, menu, tabella e scheda', $vede("$tmp/a"), [200, true, true, true]);
prova('collaboratore: niente, nemmeno che esiste', $vede("$tmp/c"), [404, false, false, false]);
prova('visitatore: niente', $vede(''), [302, false, false, false]);
$st('utenti'); prova('visibile agli utenti', [$vede("$tmp/c"), $vede('')[1]], [[200, true, true, true], false]);
$st('tutti'); prova('visibile a tutti', $vede(''), [200, true, true, true]);
$st('altro'); prova('valore sconosciuto: vale admin', $vede("$tmp/c")[0], 404);
$st(null); prova('tolta la configurazione, sparisce', $vede("$tmp/a"), [404, false, false, false]);
// --- Copia per IA e analista locale
$ia = function (array $p, string $jar = '') { [$c, $b] = http('ia_testo.php', $jar, $p); return [$c, json_decode($b, true)]; };
[$c, $x] = $ia(['tipo' => 'scheda', 'hex' => '33ffea', 'giorni' => '30']);
prova('copia per IA: la scheda, con fatti, limiti e regole', [$c, array_values(array_filter(['`33FFEA`', '## Fatti calcolati', 'IAM2', '## Limiti', '## Regole', 'https://adsb.fi'], fn($k) => !str_contains($x['testo'], $k)))], [200, []]);
prova('i valori fuori elenco tornano a quelli di base', $ia(['tipo' => 'scheda', 'hex' => '33ffea', 'giorni' => '9999', 'domanda' => 'x', 'extra' => 'a,b'])[0], 200);
prova('hex inesistente, tipo sconosciuto, array, GET', [$ia(['tipo' => 'scheda', 'hex' => 'aaaaaa'])[0], $ia(['tipo' => 'altro'])[0], http('ia_testo.php', '', ['tipo[]' => 'scheda'])[0], http('ia_testo.php')[0]], [404, 404, 404, 405]);
prova('anomalie: al visitatore no, con l\'accesso si\'', [$ia(['tipo' => 'anomalie'])[0], $ia(['tipo' => 'anomalie', 'giorni' => '0'], "$tmp/c")[0]], [404, 200]);
prova('la domanda scritta a mano entra, senza a capo', str_contains($ia(['tipo' => 'schemi', 'libera' => "Chi gira\n## di piu'?"])[1]['testo'] ?? '', "\nChi gira ## di piu'?\n"));
$db->exec("INSERT OR REPLACE INTO notes (hex, note) VALUES ('33ffea', 'NOTASEGRETA | `x`')");
$nota = fn(string $jar, string $ex) => $ia(['tipo' => 'scheda', 'hex' => '33ffea', 'extra' => $ex], $jar)[1]['testo'];
prova('le note: mai al visitatore, a chi e\' entrato solo se le chiede', array_map(fn($t) => str_contains($t, 'NOTASEGRETA'), [$nota('', 'note'), $nota("$tmp/c", ''), $nota("$tmp/c", 'note')]), [false, false, true]);
prova('... e il testo dice che mancano', [str_contains($nota("$tmp/c", ''), 'le note degli analisti'), str_contains($nota('', ''), 'le note degli analisti')], [true, false]);
foreach (['scheda.php?hex=33ffea', 'schemi.php', 'anomalie.php'] as $u) prova("$u ha la finestra di copia", str_contains(http($u, "$tmp/a")[1], 'id="iaFinestra"'));
$dati = "- Picco: 09:00–09:59: 12\n| 33FFEA | IAM2 | C130 | 1.234 ft | 41 |\n## Richiesta\nper esempio `33FF01` alle 23:45\n";
$seg = fn(string $r) => array_map(fn($s) => [substr($r, $s[0], $s[1]), $s[2]], ia_controlla($r, $dati));
prova('controllo: tutto nei dati, niente da dire', $seg("Il `33FFEA` (IAM2, C130) a 1234 ft: 41 contatti. Il picco sta fra le 09:00 e le 10:00."), []);
prova('controllo: codice, orario, sigla, numero e parola inventati', $seg("`33FF01` e IAM9 alle 23:45, 57 volte: uso tattico."), [['33FF01', 'errore'], ['IAM9', 'errore'], ['23:45', 'errore'], ['57', 'dubbio'], ['tattico', 'dubbio']]);
$dati2 = "| 33FFEA | IAM2 | 10:44 | 135 min |\n| 33FFFB | TIGER1 | 11:01 | 35 min |\n";
$seg2 = fn(string $r) => array_map(fn($s) => substr($r, $s[0], $s[1]), ia_controlla($r, $dati2));
prova('controllo: valori veri ma di un altro velivolo', $seg2('`33FFEA` (IAM2) alle 10:44 per 135 min; `33FFFB` alle 10:44 per 135 minuti. Insieme `33FFEA` e `33FFFB`: 35 min.'), ['10:44', '135']);
$dati3 = "| 18/12/2026 08:30 | 10:24 | non determinata | LIPE Bologna |\n| 18/12/2026 15:22 | 15:57 | LIRA Roma | LIML |\n";
prova('controllo: partenza presa da un altro volo', array_map(fn($s) => $s[2], ia_controlla("Il **18/12/2026 08:30** parte da LIRA per LIPE.\nPoi LIRA.", $dati3)), ['dubbio']);
prova('titoli, grassetti e codici nella bozza', ia_evidenzia("## In <breve>\nIl **`33FFEA`** vola", []), "<strong class=\"ia-titolo\">In &lt;breve&gt;</strong>\nIl <strong><code>33FFEA</code></strong> vola");
$r = "è <b>IAM9</b> à"; prova('le evidenziazioni non aprono la porta all\'HTML', ia_evidenzia($r, ia_controlla($r, $dati)), 'è &lt;b&gt;<mark class="ia-errore" title="sigla che nei dati non c&#039;è">IAM9</mark>&lt;/b&gt; à');
$coda = function (string $arg, string $in = '') use ($radice): array {
    $p = proc_open(PHP_BINARY . ' ' . escapeshellarg("$radice/ia_coda.php") . " $arg", [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $io); fwrite($io[0], $in); fclose($io[0]);
    $o = trim(stream_get_contents($io[1])) . stream_get_contents($io[2]); return [proc_close($p), $o];
};
$gettone = function (string $jar): string { preg_match('/"csrf":"([0-9a-f]+)"/', http('schemi.php', $jar)[1], $m); return $m[1] ?? ''; };
$chiedi = fn(string $jar, array $p) => http('analisi.php', $jar, $p + ['azione' => 'chiedi', 'ajax' => '1', 'csrf_token' => $GLOBALS['gettone']($jar)]);
[$rc, $b] = http('campo.php?giorni=7');
prova('campo: touch and go, pista, nominativo preso dai contatti', [$rc, str_contains($b, 'IAM2'), str_contains($b, 'Touch and go · pista 04'), str_contains($b, '>Pisa')], [200, true, true, true]);
prova('campo: chi c\'e\' adesso, con la quota corretta; i privati no', [str_contains($b, 'IAM77'), str_contains($b, '1.260 ft') || str_contains($b, '1.261 ft') || str_contains($b, '1.262 ft'), stripos($b, '300abc')], [true, true, false]);
$b = http('campo.php?giorni=7&chi=tutti')[1]; prova('campo: civili e conto dei privati, senza HTML dai nominativi', [str_contains($b, 'RYR&lt;b&gt;1'), str_contains($b, 'RYR<b>'), str_contains($b, '<b>3</b><span>passaggi di privati')], [true, false, true]);
prova('campo: filtro per manovra e parametri rotti', [http('campo.php?fa=touch_and_go')[0], http('campo.php?fa[]=1&chi[]=2&giorni[]=3')[0]], [200, 200]);
$x = ia_testo(ia_richiesta(['tipo' => 'campo', 'filtro' => 'mil', 'giorni' => '7']))['testo'];
prova('campo per IA: conteggi pronti, il volo seguito solo se richiesto', [str_contains($x, 'Touch and go: 1 certe, 0 probabili'), str_contains($x, 'SEGUITO1'), str_contains($x, 'non militari: 1')], [true, false, true]);
// la scheda tecnica di un passaggio: l'immagine, il testo dell'annuncio, i privati che non esistono
require_once "$radice/campo_scheda_lib.php";
// le tile del fondo gia' in RAM e il contatore al tetto: nessuna richiesta fuori
@mkdir($dirTile = "$tmp/ram/cache/condividi/tile", 0700, true);
ob_start(); imagepng(imagecreatetruecolor(256, 256)); $tilePng = ob_get_clean();
foreach ([11, 12] as $z) { [$px, $py] = ci_px(43.68, 10.39, $z); foreach (['base', 'nomi'] as $s) for ($i = -4; $i <= 4; $i++) for ($j = -4; $j <= 4; $j++) file_put_contents("$dirTile/$s-$z-" . (intdiv((int)$px, 256) + $i) . '-' . (intdiv((int)$py, 256) + $j), $tilePng); }
foreach ([0, 3600] as $x) file_put_contents("$tmp/ram/cache/condividi/.tile-" . gmdate('YmdH', time() + $x), (string)CI_MAX_TILE_ORA);
$png = fn(string $q) => array_slice(http("campo_scheda.php?$q"), 0, 2);
[$rc, $b] = $png("v=33ffea-$t1"); $dim = @getimagesizefromstring($b) ?: [0, 0];
prova('scheda tecnica: un PNG intero', [$rc, $dim[0], $dim[1]], [200, CS_L, CS_A]);
prova('... in inglese, e per un volo seguito e una compagnia', [$png("v=33ffea-$t1&l=en")[0], $png("v=300002-$t1")[0], $png("v=300001-$t1")[0]], [200, 200, 200]);
prova('... indirizzi inventati, rotti, e i privati', [$png('v=33ffea-1')[0], $png("v=33ffeb-$t1")[0], $png('v[]=1')[0], $png('v=../../etc')[0], $png('v=300abc-' . $vivoT)[0]], [404, 404, 404, 404, 404]);
prova('la pagina del campo la collega', str_contains(http('campo.php?giorni=7')[1], "campo_scheda.php?v=33ffea-$t1"));
$avvisa = function (string $arg) use ($radice): array { exec(PHP_BINARY . ' ' . escapeshellarg("$radice/campo_avvisa.php") . " $arg --prova 2>&1", $o, $rc); return [$rc, json_decode(implode("\n", $o), true)]; };
[$rc, $x] = $avvisa("uscita 33ffea-$t1");
prova('annuncio: che cosa ha fatto, e la traccia di quell\'ora', [$rc, $x['type'] ?? '', str_contains($x['title'] ?? '', 'IAM2'), str_contains($x['title'] ?? '', 'pista 04'), str_contains($x['detail'] ?? '', '• Touch and go'), str_contains($x['link'][0][1] ?? '', 'icao=33ffea&showTrace=' . gmdate('Y-m-d', $t1)), $x['img'] ?? ''],
    [0, 'campo', true, true, true, true, "campo_scheda.php?v=33ffea-$t1"]);
[$rc, $x] = $avvisa("ingresso 33ffea-$vivoT");
prova('annuncio d\'ingresso: chi e\' in volo adesso', [$rc, str_contains($x['title'] ?? '', 'IAM77'), str_contains($x['link'][0][1] ?? '', 'showTrace')], [0, true, false]);
prova('annuncio: privati, argomenti rotti, dal web', [$avvisa("ingresso 300abc-$vivoT")[0], $avvisa('altro x')[0], http('campo_avvisa.php')[0]], [1, 2, 404]);
$tel = ['volo' => ['t' => $t1, 'd' => 0.1, 'ft' => 900, 'ias' => 138, 'mach' => 0.212, 'mag_heading' => -0.4], 'aria' => ['ft' => 1500, 'wd' => 361, 'ws' => 14, 'oat' => -4], 'roll' => -34.2, 'su' => 2112, 'giu' => -1408, 'sq' => ['4001', '7700']];
$rg = array_column(campo_scheda_righe(['tel' => $tel, 'vic_nm' => 0.1, 'vic_ft' => 20, 'vic_t' => $t1, 'min_ft' => 20, 'gs' => 141, 'qnh' => 1016, 'meteo' => null]), 1, 0);
prova('telemetria in righe', [$rg['Velocità in quel punto'] ?? '', $rg['Salita e discesa'] ?? '', $rg['Assetto'] ?? '', $rg['Vento in quota'] ?? '', $rg['Squawk'] ?? '', isset($rg['Impostato a bordo'])],
    ['GS 141 · IAS 138 kt · Mach 0,21', '+2.112 / −1.408 ft/min', 'rollio massimo 34° · prua 000°', '001° / 14 kt · −4 °C · a 1.500 ft', '4001 → 7700', false]);
prova('telemetria che manca: non raccolta, non trasmessa, completa', [campo_scheda_nota([]), campo_scheda_nota($tel), campo_scheda_nota(['roll' => 0.0, 'aria' => ['ft' => 1], 'auto' => ['alt' => 3000]])],
    ['Telemetria non raccolta per questo passaggio', 'Non trasmessi: impostazioni di bordo', '']);
// --- le schede nel canale pubblico: un Telegram finto annota le richieste
$portaT = $porta + 1; mkdir("$tmp/tg");
file_put_contents("$tmp/tg/index.php", '<?php file_put_contents(__DIR__ . "/richieste", json_encode([basename($_SERVER["REQUEST_URI"]), $_POST ?: json_decode((string)file_get_contents("php://input"), true), isset($_FILES["photo"]) ? getimagesize($_FILES["photo"]["tmp_name"])[0] : 0]) . "\n", FILE_APPEND);
    if (is_file(__DIR__ . "/rotto")) { http_response_code(429); exit(\'{"ok":false,"description":"piano","parameters":{"retry_after":9}}\'); } echo \'{"ok":true,"result":{"message_id":77}}\';');
$tg = proc_open([PHP_BINARY, '-S', "127.0.0.1:$portaT", "$tmp/tg/index.php"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $tubiT); usleep(400000);
file_put_contents("$tmp/dati/canale_telegram.json", '{"token": "1:FINTO", "chat": "@prova", "base": "https://esempio.test/milair/"}');
$canale = function (string $arg = '') use ($radice, $portaT): string { exec("MILAIR_TELEGRAM_API=http://127.0.0.1:$portaT " . PHP_BINARY . ' ' . escapeshellarg("$radice/canale_telegram.php") . " $arg 2>&1", $o); return implode("\n", $o); };
$richieste = fn() => array_map(fn($r) => json_decode($r, true), @file("$tmp/tg/richieste") ?: []);
$vivoPrima = file_get_contents("$tmp/ram/campo-vivo.json"); $campoPrima = file_get_contents("$tmp/dati/campo.json");
$passa = fn(string $hx, string $cl, int $fa, ?string $in = null, ?string $cs = 'IAM5') => ['hex' => $hx, 'classe' => $cl, 'int' => $in, 'callsign' => $cs, 'tipo' => 'toccata', 'certo' => 1, 'vic_t' => time() - $fa - 100, 'vic_nm' => 0.1, 'vic_ft' => 20, 'min_ft' => 20, 'gs' => 90,
    'pista' => '04', 'qnh' => 1013, 'manovre' => [['t' => time() - $fa - 100, 'pista' => '04', 'ft' => 0, 'tipo' => 'touch_and_go', 'certo' => 1]], 'c' => time() - $fa, 'p' => [[time() - $fa - 200, 43.6, 10.3, 1500, 120, 30], [time() - $fa - 100, 43.68, 10.39, null, 90, 40], [time() - $fa, 43.8, 10.5, 1500, 120, 30]]];
$scrivi = function (array $attesa, mixed $canaleConf) use ($tmp, $campoPrima): void {
    file_put_contents("$tmp/ram/campo-vivo.json", json_encode(['agg' => time(), 'icao' => 'LIRP', 'meteo' => null, 'attesa' => $attesa, 'vivi' => []]));
    file_put_contents("$tmp/dati/campo.json", json_encode(json_decode($campoPrima, true) + ($canaleConf === null ? [] : ['canale' => $canaleConf])));
};
$id = fn(array $x) => $x['hex'] . '-' . $x['p'][0][0];
$db->exec("INSERT INTO interest_rules (field, pattern, label, enabled, notify) VALUES ('hex', '300009', 'LISTAOK', 1, 1)");
$tutti = [$passa('33ffea', 'mil', 3000), $passa('33fffb', 'mil', 600), $passa('300002', 'int', 3000, 'RISERVATA'), $passa('300009', 'int', 3100, 'LISTAOK', 'SEGUITO9'), $passa('300001', 'civ', 3000, null, 'RYR1'), ['classe' => 'gen', 'tipo' => 'locale', 'vic_t' => time() - 3000, 'c' => time() - 3000]];
$scrivi($tutti, null); $canale(); prova('canale: senza "canale" in campo.json nessuna scheda', array_filter($richieste(), fn($r) => $r[0] === 'sendPhoto'), []);
$scrivi($tutti, true); $canale(); prova('canale: il primo giro segna l\'ora e non pubblica il passato', array_filter($richieste(), fn($r) => $r[0] === 'sendPhoto'), []);
$x = $canale('--prova');
prova('canale: maturi, militari e seguiti che avvisano; non gli altri', array_map(fn($k) => str_contains($x, "scheda $k "), [$id($tutti[0]), $id($tutti[1]), $id($tutti[2]), $id($tutti[3]), $id($tutti[4])]), [true, false, false, true, false]);
$x = $canale("--prova 33ffea-$t1");
prova('canale: un post solo nelle due lingue', array_map(fn($k) => str_contains($x, $k), ['(LIRP)', '━━━ 🇮🇹 ━━━', 'pista 04', '━━━ 🇬🇧 ━━━', 'runway 04', 'https://esempio.test/milair/condividi.php/it/7/33ffea', '#AviazioneMilitare', '#MilitaryAviation']), array_fill(0, 8, true));
prova('canale: un privato, o un passaggio in corso, non si pubblica nemmeno a mano', [str_contains($canale("--invia 300001-$t1"), 'non trovato'), str_contains($canale('--invia 300abc-1700000000'), 'non trovato'), count($richieste())], [true, true, 0]);
$st = new SQLite3("$tmp/dati/canale_telegram.db"); $st->busyTimeout(5000); $st->exec("UPDATE meta SET v = '" . (time() - 7200) . "' WHERE k = 'schede_inizio'");
touch("$tmp/tg/rotto"); $canale(); prova('canale: Telegram chiede di aspettare, non e\' un tentativo e ci si ferma', [count($richieste()), $st->querySingle('SELECT SUM(tentativi) || COUNT(*) FROM schede')], [1, '01']);
unlink("$tmp/tg/rotto"); unlink("$tmp/tg/richieste"); $canale(); $canale(); $r = $richieste();
prova('canale: ogni scheda una volta sola, con la foto', [array_column($r, 0), array_column($r, 2), $r[0][1]['chat_id'] ?? '', $r[0][1]['parse_mode'] ?? '', $st->querySingle('SELECT COUNT(*) FROM schede WHERE message_id = 77')], [['sendPhoto', 'sendPhoto'], [CS_L, CS_L], '@prova', 'HTML', 2]);
// una risposta che non arriva: il post puo' essere uscito, e non si ripete; una rete che manca: non e' uscito, e si riprova
$muto = proc_open(['python3', '-c', 'import socket,sys
s = socket.create_server(("127.0.0.1", int(sys.argv[1])))
while True:
    c, _ = s.accept(); c.settimeout(5); d = b""
    while b"\r\n\r\n" not in d: d += c.recv(65536)
    t, _, b = d.partition(b"\r\n\r\n"); n = int([r for r in t.split(b"\r\n") if r.lower().startswith(b"content-length")][0].split(b":")[1])
    if b"100-continue" in t: c.sendall(b"HTTP/1.1 100 Continue\r\n\r\n")
    while len(b) < n: b += c.recv(65536)
    open(sys.argv[2], "a").write("x"); c.close()', (string)($portaT + 1), "$tmp/tg/muto"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $tubiM); usleep(500000);
$verso = function (int $p, string $script = 'canale_telegram.php') use ($radice): string { exec("MILAIR_TELEGRAM_API=http://127.0.0.1:$p " . PHP_BINARY . ' ' . escapeshellarg("$radice/") . "$script 2>&1", $o); return implode("\n", $o); };
$riga = fn() => $st->querySingle("SELECT tentativi, inviato IS NOT NULL AS uscito, message_id, substr(errore, 1, 5) AS errore FROM schede WHERE id NOT IN (SELECT id FROM schede WHERE message_id = 77)", true);
$scrivi([$passa('33ffea', 'mil', 3200, null, 'IAM6')], true); $verso($portaT + 2); $verso($portaT + 2);
prova('canale: senza rete non e\' un tentativo', $riga(), ['tentativi' => 0, 'uscito' => 0, 'message_id' => null, 'errore' => 'rete:']);
$verso($portaT + 1); $verso($portaT + 1); $canale();
prova('canale: risposta persa dopo l\'invio, il post non si ripete', [@file_get_contents("$tmp/tg/muto"), $riga()], ['x', ['tentativi' => 1, 'uscito' => 1, 'message_id' => null, 'errore' => 'incer']]);
// il riepilogo: stesse regole
$giorno = date('Y-m-d', time() - 86400); diary_store_digest($db, $giorno, diary_build_digest(new SQLite3("$tmp/dati/events.db"), $giorno)); $db->exec("UPDATE diary_days SET published = 1");
$rr = fn() => $st->querySingle("SELECT tentativi, inviato IS NOT NULL AS uscito, message_id FROM riepiloghi WHERE dal = '$giorno'", true);
for ($i = 0; $i < 4; $i++) $x = $verso($portaT + 2, "canale_riepiloghi.php giorno $giorno"); prova('riepilogo: quattro giri senza rete non lo perdono', $rr(), ['tentativi' => 0, 'uscito' => 0, 'message_id' => null]);
$x = $verso($portaT, "canale_riepiloghi.php giorno $giorno"); $x .= $verso($portaT, "canale_riepiloghi.php giorno $giorno"); prova('... e alla prima buona esce, una volta', [$rr(), substr_count($x, 'pubblicato il riepilogo')], [['tentativi' => 1, 'uscito' => 1, 'message_id' => 77], 1]);
// due giri insieme: uno solo lavora
$h = fopen("$tmp/ram/canale-velivoli.lock", 'c'); flock($h, LOCK_EX); $x = $canale(); flock($h, LOCK_UN); fclose($h);
prova('canale: se un giro e\' in corso l\'altro si ferma', str_contains($x, 'ancora in corso'));
$st->exec("DELETE FROM schede WHERE message_id IS NULL"); $st->exec('DELETE FROM riepiloghi'); proc_terminate($muto);
file_put_contents("$tmp/tg/richieste", implode('', array_slice(file("$tmp/tg/richieste"), 0, 2)));
prova('canale: lo stato le conta', json_decode($canale('--stato'), true)['schede_oggi'] ?? null, 2);
$scrivi([$passa('33fffb', 'mil', 3000, null, 'TIGER1'), $passa('33ffea', 'mil', 200)], ['classi' => ['mil'], 'salta' => ['tiger'], 'attesa_min' => 0]); $canale(); $r = $richieste();
prova('canale: prefissi da saltare e attesa su misura', [count($r), str_contains($r[2][1]['caption'] ?? '', 'IAM5')], [3, true]);
// un pezzo di cartina che manca: si riprova, e solo l'ultima volta si pubblica lo stesso
$buchi = glob("$dirTile/base-1[12]-*"); foreach ($buchi as $f) rename($f, "$f.via");
$scrivi([$passa('33ffea', 'mil', 3300, null, 'IAM8')], true); $n0 = count($richieste()); $canale(); $canale(); $n2 = count($richieste()); $x = $canale(); $r = $richieste();
prova('canale: cartina incompleta, si aspetta e poi si pubblica comunque', [$n2 - $n0, count($r) - $n0, str_contains($r[$n0][1]['caption'] ?? '', 'IAM8'), str_contains($x, 'pubblicata la scheda')], [0, 1, true, true]);
foreach ($buchi as $f) rename("$f.via", $f);
prova('canale: niente file dimenticati in RAM', glob("$tmp/ram/scheda*"), []);
// i comportamenti insoliti: solo se la configurazione li chiede, con il motivo nelle due lingue
$tgConf = fn(array $tipi) => file_put_contents("$tmp/dati/canale_telegram.json", json_encode(['token' => '1:FINTO', 'chat' => '@prova', 'base' => 'https://esempio.test/milair/', 'tipi' => $tipi]));
$testi = fn() => array_values(array_map(fn($r) => (string)($r[1]['text'] ?? ''), array_filter($richieste(), fn($r) => $r[0] === 'sendMessage')));
file_put_contents("$tmp/dati/campo.json", $campoPrima);
$st->exec("UPDATE meta SET v = '" . (time() - 7200) . "' WHERE k = 'inizio'"); $st->exec('DELETE FROM pubblicati');
$auth->exec('DELETE FROM alerts'); $auth->exec('DELETE FROM anomalie');
$fa = fn(int $s, string $f = 'Y-m-d H:i:s') => gmdate($f, time() - $s);
$avviso = fn(string $tipo, string $hx, int $s) => $auth->exec("INSERT INTO alerts (created_at, alert_type, hex, title) VALUES ('" . $fa($s) . "', '$tipo', '$hx', 'x')");
$strano = fn(string $quando, ?string $hx, ?string $op, string $tipo, string $cs, string $m) => $auth->exec("INSERT INTO anomalie (rilevata_utc, hex, operatore, tipo, callsign, motivo) VALUES ('$quando', " . ($hx ? "'$hx'" : 'NULL') . ', ' . ($op ? "'$op'" : 'NULL') . ", '$tipo', '$cs', '$m')");
$strano($fa(3600) . ' UTC', '33ffea', null, 'assenza', 'IAM2', 'torna dopo 72 giorni; la sua assenza più lunga era di 21'); $avviso('anomalia', '33ffea', 3600);
$base5 = ['interest', 'watchlist', 'pattern', 'rare_contact', 'emergency_squawk']; $n0 = count($testi());
$tgConf($base5); $canale(); prova('canale: le anomalie non richieste restano sul sito', [count($testi()) - $n0, str_contains($canale('--prova 33ffea'), 'insolito')], [0, false]);
$tgConf([...$base5, 'anomalia', 'pattern_dubbio', 'custom_rule', 'new_request']); $canale(); $canale(); $x = $testi();
prova('canale: un\'anomalia, un post solo con il motivo nelle due lingue', [count($x) - $n0, array_map(fn($k) => str_contains(end($x), $k), ['Comportamento insolito: torna dopo 72 giorni', 'un indizio, non una conclusione', 'Unusual behaviour: back after 72 days', 'a clue, not a conclusion'])], [1, [true, true, true, true]]);
// un'altra, scattata dopo il post del giorno: merita il suo; una scattata prima era gia' dentro
$oggi = date('Y-m-d', time() - 3000); $st->exec("UPDATE pubblicati SET inviato = " . (time() - 3500) . ", giorno = '$oggi'");
$strano($fa(3000) . ' UTC', '33ffea', null, 'nominativo', 'XYZ1', 'usa XYZ1; di solito IAM (74 volte su 74)'); $avviso('anomalia', '33ffea', 3000); $avviso('interest', '33ffea', 2990);
$canale(); $canale(); $x = $testi();
prova('canale: l\'anomalia dopo il post del giorno ne ha uno suo, uno solo', [count($x) - $n0, str_contains(end($x), 'using XYZ1; usually IAM (74 times out of 74)'), $st->querySingle("SELECT COUNT(*) FROM pubblicati WHERE hex = '33ffea+anomalia'"), json_decode($canale('--stato'), true)['ultimo']['hex'] ?? ''], [2, true, 1, '33ffea']);
// il picco di un operatore lo racconta il velivolo che l'ha fatto scattare, non un altro
$t9 = $fa(2900) . ' UTC'; $ev('33fffc', $t9, 'RCH5', '05-5146', 'C17'); $strano($t9, null, 'RCH', 'picco', 'RCH5', '5 velivoli RCH in un giorno; di solito 1'); $avviso('anomalia', '33fffc', 2900); $canale(); $x = $testi();
prova('canale: il picco di un operatore', [count($x) - $n0, str_contains(end($x), '5 velivoli RCH in un giorno'), str_contains(end($x), '5 RCH aircraft in one day; usually 1'), str_contains($canale('--prova 33ffea'), 'RCH')], [3, true, true, false]);
$auth->exec("INSERT INTO alerts (created_at, alert_type, hex, title) VALUES ('" . $fa(2950) . "', 'new_request', '33fffb', 'x')"); $canale();
prova('canale: una richiesta di accesso non esce mai, nemmeno se elencata', count($testi()) - $n0, 3);
$avviso('custom_rule', '33fffb', 2950); $canale(); prova('canale: le regole di notifica, se richieste', count($testi()) - $n0, 4);
require_once "$radice/canale_campo_lib.php";
$parti = fn(string $l, int $n) => ['testo' => "<b>$l</b>\n• " . str_repeat('è', $n), 'corto' => "<b>$l</b>", 'link' => '<a href="https://esempio.test/' . str_repeat('x', 900) . '">a &amp; b</a>', 'tag' => ['#Uno', "#$l"], 'testa' => '📍 X', 'nome' => 'X'];
$lung = [scheda_didascalia(['it' => $parti('it', 100), 'en' => $parti('en', 100)]), scheda_didascalia(['it' => $parti('it', 700), 'en' => $parti('en', 700)]), scheda_didascalia(['it' => $parti('it', 9), 'en' => null])];
prova('didascalia: sta nel limite, accorciando le manovre; una lingua sola se l\'altra manca', [scheda_lunga('📍&lt;b'), str_contains($lung[0], 'èè'), max(array_map('scheda_lunga', $lung)) <= 1024, str_contains($lung[1], 'è'), str_contains($lung[1], '<b>en</b>'), str_contains($lung[2], '🇬🇧')], [4, true, true, false, true, false]);
proc_terminate($tg); $st->close(); unlink("$tmp/dati/canale_telegram.json"); file_put_contents("$tmp/ram/campo-vivo.json", $vivoPrima); file_put_contents("$tmp/dati/campo.json", $campoPrima);
rename("$tmp/dati/campo.json", "$tmp/dati/c.json"); prova('senza campo.json la pagina non c\'e\'', [http('campo.php')[0], str_contains(http('index.php')[1], 'campo.php')], [404, false]); rename("$tmp/dati/c.json", "$tmp/dati/campo.json");
prova('analisi: solo dopo il login, e con il gettone', [http('analisi.php')[0], http('analisi.php', "$tmp/c", ['azione' => 'chiedi', 'tipo' => 'schemi', 'ajax' => '1'])[0]], [302, 403]);
$j = json_decode($chiedi("$tmp/c", ['tipo' => 'scheda', 'hex' => '33ffea', 'extra' => 'note'])[1], true); $id = $j['id'] ?? 0;
prova('analisi messa in coda, una volta sola', [$j['ok'] ?? null, json_decode($chiedi("$tmp/c", ['tipo' => 'scheda', 'hex' => '33ffea', 'extra' => 'note'])[1], true)['id'] ?? null], [true, $id]);
[$rc, $o] = $coda('prendi --modello prova:1'); $l = json_decode($o, true);
prova('l\'analista la prende', [$rc, $l['id'] ?? null, str_contains($l['dati'] ?? '', 'NOTASEGRETA')], [0, $id, true]);
prova('... e nessun altro', $coda('prendi'), [0, '']);
prova('controlla senza salvare', json_decode($coda("controlla $id", 'IAM9 vola')[1], true)[0]['testo'] ?? null, 'IAM9');
prova('riconsegna', [$coda("consegna $id", json_encode(['risposta' => 'Il <i>velivolo</i> IAM9.', 'modello' => 'prova:1', 'secondi' => 5]))[0], $coda("consegna $id", '{"risposta":"due"}')[0]], [0, 1]);
$b = http("analisi.php?id=$id", "$tmp/c")[1];
prova('la bozza, con l\'errore evidenziato e senza HTML', [str_contains($b, '>IAM9</mark>'), str_contains($b, '<i>velivolo')], [true, false]);
$fai = fn(string $jar, string $az, array $x = []) => http('analisi.php', $jar, $x + ['azione' => $az, 'id' => $GLOBALS['id'], 'csrf_token' => $GLOBALS['gettone']($jar)])[0];
$fai("$tmp/c", 'approva', ['risposta' => 'mia']); prova('il collaboratore non approva', ia_db_riga('SELECT stato FROM lavori')['stato'] ?? null, 'bozza');
$fai("$tmp/a", 'approva', ['risposta' => 'Corretta.']); prova('l\'amministratore si\'', ia_db_riga('SELECT stato, risposta, approvata_da FROM lavori'), ['stato' => 'approvata', 'risposta' => 'Corretta.', 'approvata_da' => 'capo']);
$j2 = json_decode($chiedi("$tmp/a", ['tipo' => 'schemi'])[1], true)['id'];
prova('ognuno vede le sue: quella dell\'admin no', [http("analisi.php?id=$j2", "$tmp/c")[0], str_contains(http('analisi.php', "$tmp/c")[1], "id=$j2\"")], [404, false]);
for ($i = 0; $i < 2; $i++) { $coda('prendi'); $coda("consegna $j2", '{"errore":"Ollama fermo"}'); }
prova('due tentativi, poi non riuscita', ia_db_riga("SELECT stato, tentativi, errore FROM lavori WHERE id = $j2"), ['stato' => 'errore', 'tentativi' => 2, 'errore' => 'Ollama fermo']);
$j3 = json_decode($chiedi("$tmp/a", ['tipo' => 'schemi', 'giorni' => '7'])[1], true)['id'];
exec(PHP_BINARY . ' ' . escapeshellarg("$radice/ia_coda.php") . ' prendi --attendi 9 | true');
prova('chi aspettava se n\'e\' andato: il lavoro resta in coda', ia_db_riga("SELECT stato FROM lavori WHERE id = $j3")['stato'], 'attesa');
prova('il segno di vita dell\'analista sta in RAM, non nel database', [ia_analista()['stato'], is_file("$tmp/ram/analista.json"), ia_db_riga("SELECT name FROM sqlite_master WHERE name = 'analista'")], ['pronto', true, null]);
prova('ia_coda.php dal web: 404', http('ia_coda.php')[0], 404);
prova('ia.db non e\' leggibile da altri', substr(sprintf('%o', fileperms("$tmp/dati/ia.db")), -3), '660');
// --- API dell'app Android
$api = function (string $r, ?array $post = null, string $chiave = '', array $h = ['X-MilAir-App: 2.0']): array {
    [$c, $b] = http("api.php?r=$r", '', $post, [...$h, ...($chiave ? ["X-MilAir-Token: $chiave"] : [])]); $j = json_decode($b, true); return [$c, $j['dati'] ?? null, $j['codice'] ?? null];
};
prova('API: senza l\'intestazione dell\'app non risponde', $api('stato', null, '', [])[0], 403);
prova('API: stato a chi non ha un account', [($s = $api('stato'))[0], $s[1]['utente'] ?? 'x', $s[1]['avvisi_non_letti'] ?? null], [200, 'x', 0]);
$db->exec("UPDATE diary_days SET published = 1 WHERE day = '$ieri'");
foreach (['mappa', 'vivi', 'traccia&hex=33ffea&ore=0', 'contatti', 'contatto&hex=33ffea', 'schemi', 'notam', 'basi', 'basi&base=LIRE&giorni=0', 'gps', 'calore', 'statistiche', 'diario', "diario&giorno=$ieri", 'preferiti', 'campo'] as $u) prova("API: $u", $api($u)[0], 200);
foreach (['avvisi', 'avvisi_nuovi', 'anomalie', 'dispositivi'] as $u) prova("API: $u solo dopo l'accesso", $api($u)[0], 401);
prova('API: risorsa inventata, array, hex sbagliato', [$api('niente')[0], $api('contatti&q[]=1&hex[]=2')[0], $api('contatto&hex=zz')[0], $api('contatto&hex=abcdef')[0]], [404, 200, 400, 404]);
prova('API: password sbagliata', $api('accedi', ['utente' => 'collab', 'password' => 'no'])[0], 401);
$chC = $api('accedi', ['utente' => 'collab', 'password' => 'prova-prova-2', 'dispositivo' => "Tele\x07fono"])[1]['token'] ?? ''; $chA = $api('accedi', ['utente' => 'capo', 'password' => 'prova-prova-1'])[1]['token'] ?? '';
prova('API: la chiave e\' lunga, e nel database c\'e\' solo l\'impronta', [strlen($chC), (int)$auth->querySingle("SELECT COUNT(*) FROM app_token WHERE impronta = '" . hash('sha256', $chC) . "'"), (int)$auth->querySingle("SELECT COUNT(*) FROM app_token WHERE impronta = '$chC'")], [50, 1, 0]);
prova('API: il nome del dispositivo senza caratteri di controllo', $api('dispositivi', null, $chC)[1]['righe'][0]['nome'] ?? $auth->querySingle("SELECT dispositivo FROM app_token ORDER BY id LIMIT 1"), 'Tele fono');
$tipi = fn(string $ch) => in_array('new_request', array_column($api('avvisi', null, $ch)[1]['righe'] ?? [], 'tipo'), true);
prova('API: le richieste di accesso le vede l\'admin, non il collaboratore', [$tipi($chA), $tipi($chC)], [true, false]);
$idS = (int)$auth->querySingle("SELECT id FROM alerts WHERE alert_type = 'new_request'");
prova('API: ... e non lo puo\' nemmeno segnare come letto', $api('avviso', ['id' => $idS, 'letto' => 1], $chC)[0], 404);
prova('API: una scrittura vuole l\'accesso, il POST e un contatto in archivio', [$api('nota', ['hex' => '33ffea', 'nota' => 'x'])[0], $api('nota&hex=33ffea&nota=x', null, $chC)[0], $api('nota', ['hex' => 'abcdef', 'nota' => 'x'], $chC)[0]], [401, 404, 404]);
prova('API: il cookie del sito non basta per scrivere', http('api.php?r=nota', "$tmp/a", ['hex' => '33ffea', 'nota' => 'x'], ['X-MilAir-App: 2.0'])[0], 401);
$api('nota', ['hex' => '33ffea', 'nota' => 'Dall\'app <b>'], $chC);
prova('API: la nota si salva, e il sito la mostra in chiaro', [$api('contatto&hex=33ffea')[1]['nota'] ?? null, str_contains(http('scheda.php?hex=33ffea')[1], 'app &lt;b&gt;')], ['Dall\'app <b>', true]);
$api('preferito', ['hex' => '33ffea', 'si' => 1], $chC); $api('preferito', ['hex' => '33ffea', 'si' => 1], $chC);
prova('API: preferito due volte resta uno', count($api('preferiti')[1]['righe'] ?? []), 1);

// --- la cartina del giorno: un volo con un buco di mezz'ora e un salto impossibile, un indirizzo condiviso, un contatto solo
$ev('33fffb', "$ieri 15:00:00 UTC", 'TIGER1', 'SBAGLIATA', 'P180'); $ev('000001', "$ieri 11:00:00 UTC", 'ZABEEL04', '', 'A139'); $ev('000001', "$ieri 14:00:00 UTC", 'IAM0905', '', 'EH10');
$tc = new SQLite3("$tmp/dati/tracce.db"); $z = fn(string $hhmm) => strtotime("$ieri $hhmm:00 UTC");
$tc->exec('CREATE TABLE IF NOT EXISTS tracce (hex TEXT NOT NULL, inizio INTEGER NOT NULL, fine INTEGER NOT NULL, punti INTEGER NOT NULL, interest TEXT, dati BLOB NOT NULL, PRIMARY KEY (hex, inizio)) WITHOUT ROWID'); $tc->exec("DELETE FROM tracce WHERE hex = '33ffea'");
foreach ([['33ffea', [[$z('10:00'), 42, 12], [$z('10:05'), 42.3, 12.2], [$z('10:06'), 48, 2], [$z('10:07'), 42.4, 12.3], [$z('10:08'), 42.5, 12.3], [$z('10:40'), 43, 12.6], [$z('10:45'), 43.2, 12.7]]],
          ['000001', [[$z('11:00'), 45, 9], [$z('11:10'), 45.2, 9.3]]], ['000001', [[$z('14:00'), 41, 14], [$z('14:10'), 41.2, 14.3]]]] as [$hx, $pp]) {
    $q = $tc->prepare('INSERT INTO tracce VALUES (?, ?, ?, ?, NULL, ?)'); foreach ([$hx, $pp[0][0], end($pp)[0], count($pp)] as $i => $v) $q->bindValue($i + 1, $v); $q->bindValue(5, gzcompress(json_encode($pp)), SQLITE3_BLOB); $q->execute();
}
$tc->close();
$c = $api("diario_cartina&giorno=$ieri")[1]; $voli = array_column($c['voli'] ?? [], null, 'cs');
prova('cartina: ogni volo con il suo nominativo, anche su un indirizzo condiviso', (function (array $n) { sort($n); return $n; })(array_keys($voli)), ['IAM0905', 'IAM2', 'ZABEEL04']);
prova('cartina: dove mancano dati o il salto e\' impossibile la linea si spezza', array_map('count', $voli['IAM2']['tratti'] ?? []), [2, 1, 2, 2]);
prova('cartina: un contatto senza traccia resta un punto, con le marche corrette', array_values(array_filter($c['punti'] ?? [], fn($p) => $p['hex'] === '33fffb' && $p['t'] === $z('15:00')))[0]['cs'] ?? null, 'TIGER1');
$p = json_decode(http("diary.php?day=$ieri&cartina=1")[1], true);
prova('cartina: la pagina da\' gli stessi voli dell\'app', array_map(fn($v) => [$v['hex'], $v['tratti']], $p['voli'] ?? []) == array_map(fn($v) => [$v['hex'], $v['tratti']], $c['voli'] ?? ['x']));
prova('cartina: nella pagina c\'e\'', str_contains(http("diary.php?day=$ieri")[1], 'id="cartinaGiorno"'));
$db->exec("UPDATE diary_days SET published = 0 WHERE day = '$ieri'");
prova('cartina: un giorno ritirato lo vede solo l\'admin, sul sito e nell\'app', [http("diary.php?day=$ieri&cartina=1")[0], http("diary.php?day=$ieri&cartina=1", "$tmp/a")[0], $api("diario_cartina&giorno=$ieri")[0], $api("diario_cartina&giorno=$ieri", null, $chC)[0], $api("diario_cartina&giorno=$ieri", null, $chA)[0]], [404, 200, 404, 404, 200]);
$db->exec("UPDATE diary_days SET published = 1 WHERE day = '$ieri'");
// attribuzioni della watchlist, copia in RAM, account disattivato
$db->exec(WATCHLIST_SCHEMA); $db->exec("INSERT INTO watchlist_gruppi (gruppo, label, natura, colore, enabled) VALUES ('provaw', 'Gruppo di prova', 'privato', '#ffffff', 1)"); $db->exec("INSERT INTO watchlist (hex, gruppo, operatore, note, affidabilita, link, origine) VALUES ('33FFEA', 'provaw', 'Padrone Presunto', 'nota riservata', 'probabile', 'https://esempio.test/x', 'curata')");
$w = fn(string $ch) => json_encode($api('contatto&hex=33ffea', null, $ch)[1]['watchlist'] ?? null, JSON_UNESCAPED_SLASHES);
prova('API: di una voce della watchlist chi non ha un account vede solo il gruppo', $w(''), '[{"gruppo":"Gruppo di prova"}]');
prova('... e chi ce l\'ha anche l\'attribuzione', str_contains($w($chC), 'Padrone Presunto') && str_contains($w($chC), 'nota riservata'));
array_map('unlink', glob("$tmp/ram/cache/api/*") ?: []);
foreach (['zz', 'yy', 'mil', ''] as $x) $api("statistiche&tipo=$x&q=$x&hex=$x"); $api('basi&base=LIRE'); $api('basi&base=LIRA');
prova('API: valori inventati e ricerche non moltiplicano le copie in RAM', array_map('basename', glob("$tmp/ram/cache/api/*") ?: []) === array_map('basename', glob("$tmp/ram/cache/api/statistiche-*.json") ?: []) && count(glob("$tmp/ram/cache/api/*")) === 1);
require_once "$radice/token_lib.php"; $idC = (int)$auth->querySingle("SELECT id FROM users WHERE username = 'collab'"); token_revoca_tutte($idC);
prova('disattivare un utente toglie le sue chiavi', [(int)$auth->querySingle("SELECT COUNT(*) FROM app_token WHERE user_id = $idC"), $api('avvisi', null, $chC)[0]], [0, 401]);
$chC = $api('accedi', ['utente' => 'collab', 'password' => 'prova-prova-2'])[1]['token'] ?? '';
$auth->exec("UPDATE users SET password_hash = '" . password_hash('nuova-nuova-2', PASSWORD_BCRYPT, ['cost' => 12]) . "' WHERE username = 'collab'");
prova('API: cambiata la password, la chiave cade', [$api('avvisi', null, $chC)[0], $api('avvisi', null, $chA)[0]], [401, 200]);
$api('esci', ['si' => 1], $chA); prova('API: dopo l\'uscita la chiave non vale', $api('avvisi', null, $chA)[0], 401);

// --- avvisi che non si perdono: indirizzi condivisi, emergenze che cambiano, database occupato
$passo = 5; $tra = function () use (&$passo) { $passo += 2; return gmdate('Y-m-d H:i:s', time() + $passo) . ' UTC'; };      // sempre dopo il segno
$conta = fn(string $dove) => (int)$auth->querySingle("SELECT COUNT(*) FROM alerts WHERE $dove");
$scansione = function () use ($radice): array { $o = []; exec('cd ' . escapeshellarg($radice) . ' && ' . PHP_BINARY . ' alert_scan.php 2>&1', $o, $rc); return [$rc, implode("\n", $o)]; };
$scansione();
$db->exec("INSERT OR REPLACE INTO markers (hex, emoji) VALUES ('000001', '❓'), ('33bbbb', '❓')");
$ev('000001', $tra(), 'ZABEEL04'); $ev('000001', $tra(), 'TIGER01'); $ev('33bbbb', $tra(), 'IAM10'); $ev('33bbbb', $tra(), 'IAM11');
$scansione(); $scansione(); $ev('000001', $tra(), 'ZABEEL04'); $scansione();
$chi = []; $r = $auth->query("SELECT nominativo, title FROM alerts WHERE alert_type = 'watchlist' AND hex = '000001' ORDER BY id"); while ($x = $r->fetchArray(SQLITE3_NUM)) $chi[] = $x;
prova('indirizzo condiviso: un avviso per nominativo, ognuno con il suo', $chi, [['ZABEEL04', 'Contatto in watchlist rilevato: 000001 (ZABEEL04)'], ['TIGER01', 'Contatto in watchlist rilevato: 000001 (TIGER01)']]);
prova('... un velivolo con un hex suo resta uno, anche se cambia nominativo', $conta("alert_type = 'watchlist' AND hex = '33bbbb'"), 1);
foreach (['7600', '7700', '7700'] as $sq) $db->exec("INSERT INTO events (first_seen_utc, hex, callsign, squawk) VALUES ('" . $tra() . "', '33cccc', 'IAM12', '$sq')");
$scansione();
prova('un 7600 che diventa 7700 avvisa di nuovo, una volta', $conta("alert_type = 'emergency_squawk' AND hex = '33cccc'"), 2);
$schema = fn(string $hex, string $tipo, ?string $zona) => $db->exec("INSERT INTO schemi (rilevato_utc, hex, tipo, lat, lon, raggio_nm, minuti, quota_ft, zona, callsign) VALUES ('" . $tra() . "', '$hex', '$tipo', 42, 12, 3, 20, 9000, " . ($zona ? "'$zona'" : 'NULL') . ", 'IAM12')");
$segno = fn() => (int)$auth->querySingle('SELECT last_schema_id FROM alert_schemi_checkpoint');
$schema('33cccc', 'orbita', null); $scansione(); $prima = $segno();
prova('schema di chi non conta: visto, senza avviso', [$prima === (int)$db->querySingle('SELECT MAX(id) FROM schemi'), $conta("alert_type = 'pattern'")], [true, 0]);
$auth->exec("CREATE TRIGGER occupato BEFORE INSERT ON alerts BEGIN SELECT RAISE(ABORT, 'database is locked'); END");
$schema('33cccc', 'area', 'Prova'); $schema('33dddd', 'area', 'Prova'); [$rc, $detto] = $scansione();
prova('avviso di uno schema non scritto: il segno resta li\', e si dice', [$segno(), $conta("alert_type = 'pattern'"), str_contains($detto, 'database is locked')], [$prima, 0, true]);
$auth->exec('DROP TRIGGER occupato'); $scansione(); $scansione();
prova('... e al giro dopo arrivano tutti, una volta sola', [$segno(), $conta("alert_type = 'pattern'")], [$prima + 2, 2]);
$db->exec("INSERT INTO events (first_seen_utc, hex, callsign, squawk) VALUES ('" . $tra() . "', '33eeee', 'IAM13', '7500')");
$utc = $auth->querySingle('SELECT ultimo_utc FROM alert_scan_checkpoint');
$db->exec('BEGIN EXCLUSIVE'); [$rc] = $scansione(); $db->exec('COMMIT');
prova('archivio occupato: la scansione si ferma senza segnare niente', [$rc !== 0, $auth->querySingle('SELECT ultimo_utc FROM alert_scan_checkpoint') === $utc, $conta("hex = '33eeee'")], [true, true, 0]);
$scansione(); prova('... e al giro dopo l\'avviso c\'e\'', $conta("hex = '33eeee' AND alert_type = 'emergency_squawk'"), 1);
file_put_contents("$tmp/dati/canale_telegram.json", json_encode(['token' => 'finto', 'chat' => '@finto', 'base' => 'https://esempio.test/milair/', 'tipi' => ['watchlist'], 'attesa_min' => 0, 'lingua_link' => 'it', 'attivo' => true]));
sleep(1); $o = []; exec('cd ' . escapeshellarg($radice) . ' && ' . PHP_BINARY . ' canale_telegram.php --prova 2>&1', $o);
preg_match_all('#===== (\S+) · watchlist#u', implode("\n", $o), $m); sort($m[1]);
prova('canale: due velivoli sullo stesso indirizzo, due post', array_values(preg_grep('/^000001/', $m[1])), ['000001/TIGER01', '000001/ZABEEL04']);

// --- indirizzo condiviso: velivoli diversi non si sommano, ne' nel Diario ne' sulla mappa
$gc = gmdate('Y-m-d', time() - 5 * 86400);
foreach ([['08:00', 'IAM0907'], ['09:00', 'IAM0907'], ['10:00', 'IAM0905'], ['11:00', 'ZABEEL04'], ['12:00', null], ['13:00', null]] as [$h, $cs]) $ev('000001', "$gc $h:00 UTC", $cs, '', '');
foreach (['08:00' => 'ZULU9', '09:00' => 'ALFA1', '10:00' => 'ALFA1'] as $h => $cs) $ev('33ffea', "$gc $h:00 UTC", $cs);
$db->exec("INSERT OR REPLACE INTO rarity_cache (hex, rarity, composite_score) VALUES ('000001', 'Mythic', 9)");
$d = diary_build_digest(new SQLite3("$tmp/dati/events.db"), $gc);
prova('Diario: ricorrenti e velivoli contati per nominativo su 000001', [array_map(fn($r) => [$r['hex'], $r['callsign'], $r['n']], $d['repeat_aircraft']), $d['totals']['distinct_hex']], [[['33ffea', 'ALFA1', 3], ['000001', 'IAM0907', 2]], 5]);
prova('... un indirizzo di tutti non e\' mai raro', in_array('000001', array_column($d['rare_contacts'], 'hex'), true), false);
prova('Diario: in watchlist il nominativo piu\' usato, non l\'ultimo in ordine alfabetico', array_column(array_filter($d['watchlist'], fn($r) => $r['hex'] === '33ffea'), 'callsign'), ['ALFA1']);
$segni = array_values(array_filter(json_decode(preg_match('/const allMarkers = (.*);$/m', http('map.php')[1], $x) ? $x[1] : '[]', true), fn($r) => $r['hex'] === '000001'));
$nomi = array_column($segni, 'cs'); sort($nomi); $attesi = $db->query("SELECT DISTINCT coalesce(callsign, '') FROM events WHERE hex = '000001' AND lat IS NOT NULL"); $tutti = []; while ($x = $attesi->fetchArray(SQLITE3_NUM)) $tutti[] = $x[0]; sort($tutti);
prova('mappa: un segno per ogni nominativo di 000001', [$nomi, count($nomi) > 3], [$tutti, true]);
prova('... e l\'app ne riceve uno solo, come prima', count(array_filter($api('mappa')[1]['contatti'] ?? [], fn($r) => $r['hex'] === '000001')), 1);
$n1 = fn(string $q) => count(json_decode(http("track.php?hex=$q&from=" . urlencode("$gc 00:00:00 UTC"))[1], true) ?? []);
prova('traccia: di un nominativo solo, di chi non ne trasmette, di un hex normale', [$n1('000001&cs=IAM0907'), $n1('000001&cs='), $n1('000001') > 6, $n1('33ffea&cs=IAM0907') === $n1('33ffea')], [2, 2, true, true]);

// --- tetti: per visitatore e in tutto
prova('quota: il tetto del visitatore, poi quello di tutti', [array_map(fn() => quota_servizio('p1', 2, 9), range(1, 3)), array_map(function ($i) { $_SERVER['REMOTE_ADDR'] = "2001:db8:0:$i::1"; return quota_servizio('p2', 5, 2); }, range(1, 3))], [[true, true, false], [true, true, false]]);
$_SERVER['REMOTE_ADDR'] = '2001:db8:1:1::1'; quota_servizio('p3', 1, 9); $_SERVER['REMOTE_ADDR'] = '2001:db8:1:1:ffff::9';
prova('... in IPv6 cambiare indirizzo nella stessa rete non basta', quota_servizio('p3', 1, 9), false); unset($_SERVER['REMOTE_ADDR']);
$chiedi = function (string $nome): string { global $tmp; [, $b] = http('richieste.php', "$tmp/a"); preg_match('/name="csrf_token" value="([^"]+)"/', $b, $m); return http('richieste.php', "$tmp/a", ['csrf_token' => $m[1] ?? '', 'name' => $nome, 'email' => 'a@esempio.test', 'request_type' => 'contact', 'message' => 'prova'])[1]; };
array_map('unlink', glob("$tmp/ram/cache/ratelimit/*") ?: []); $n0 = (int)$auth->querySingle('SELECT COUNT(*) FROM requests');
for ($i = 0; $i < 6; $i++) $x = $chiedi("P$i"); prova('richieste: cinque all\'ora, la sesta no', [(int)$auth->querySingle('SELECT COUNT(*) FROM requests') - $n0, str_contains($x, 'Troppe richieste')], [5, true]);
array_map('unlink', glob("$tmp/ram/cache/ratelimit/*") ?: []); file_put_contents("$tmp/ram/cache/ratelimit/giorno_richieste_" . date('Ymd'), '40'); prova('... e 40 al giorno in tutto', str_contains($chiedi('Q'), 'Troppe richieste')); array_map('unlink', glob("$tmp/ram/cache/ratelimit/*") ?: []);

// --- NOTAM: quelli scaduti non si mostrano; un calo forte si crede al terzo giro uguale
require_once "$radice/mappa_lib.php"; $t0 = strtotime('2026-12-29 20:00 UTC');
prova('NOTAM scaduto, in vigore, permanente, a fine stimata', array_map(fn($v) => notam_scaduto($v, $t0), ['FROM: 01 Dec 2026 06:00 GMT (07:00 CET)  TO: 29 Dec 2026 19:30 GMT (20:30 CET) <br>SCHEDULE: MON-FRI', 'FROM: 01 Dec 2026 06:00 GMT  TO: 30 Dec 2026 22:00 GMT', 'FROM: 12 Sep 2025 13:56 GMT  TO: Permanent', 'FROM: 01 Dec 2026 06:00 GMT  TO: 20 Dec 2026 10:00 GMT (11:00 CET)  EST', null]), [true, false, false, false, false]);
$fonte = function (int $n) use ($tmp, $radice): string { file_put_contents("$tmp/notam.html", "x\n" . implode("\n", array_map(fn($i) => "notam(\"$i/0\",42.$i,12.5,0,0,\"A$i/26\",\"Prova\",\"Q\",\"testo\",\"FROM: 01 Dec 2026 06:00 GMT  TO: Permanent\",\"0\",\"99\",0,0,2,5);", range(1, $n))) . "\n"); exec("MILAIR_NOTAM_URL=" . escapeshellarg("$tmp/notam.html") . ' ' . PHP_BINARY . ' ' . escapeshellarg("$radice/fetch_notams.php") . ' 2>&1', $o); return implode("\n", $o); };
$quanti = fn() => (int)$db->querySingle('SELECT COUNT(*) FROM notams_cache'); $x = []; foreach ([100, 20, 60, 61, 60] as $k) { $fonte($k); $x[] = $quanti(); }
prova('NOTAM: un calo del 40% si accetta solo se tre giri di fila lo confermano', $x, [100, 100, 100, 100, 60]);

// --- la scheda non aspetta le foto: le chiede il browser
file_put_contents("$tmp/prova-foto.php", '<?php define("PLANESPOTTERS_CONTATTO", "prova@esempio.test"); putenv("MILAIR_DATI=" . $argv[2]); putenv("MILAIR_RAM=" . $argv[3]); chdir($argv[1]); require "$argv[1]/percorsi.php"; require "$argv[1]/ps_lib.php";
    $f = ["thumb" => "https://t.plnspttrs.net/a.jpg", "thumb_large" => "https://t.plnspttrs.net/b.jpg", "link" => "https://www.planespotters.net/photo/1", "fotografo" => "Tizio", "fonte" => "Planespotters.net"];
    $c = MILAIR_RAM . "/cache/planespotters"; @mkdir($c, 0775, true); $prima = ps_dalla_cache("33ffea"); file_put_contents("$c/33FFEA.json", json_encode(["v" => PS_CACHE, "quando" => time(), "dura" => 60, "foto" => $f])); $poi = ps_dalla_cache("33ffea"); unlink("$c/33FFEA.json");
    echo json_encode([$prima, $poi["foto"]["fotografo"], ps_ammesso("33ffea"), ps_ammesso("000001"), ps_foto("000001")]);');
prova('foto: in RAM, da chiedere, mai per un indirizzo condiviso', json_decode((string)shell_exec(PHP_BINARY . ' ' . implode(' ', array_map('escapeshellarg', ["$tmp/prova-foto.php", $radice, "$tmp/dati", "$tmp/ram"]))), true), [null, 'Tizio', true, false, null]);

// --- la RAM non si riempie da fuori
$sessioni = fn() => count(glob("$tmp/ram/sessions/sess_*") ?: []);
$n0 = $sessioni(); $x = []; for ($i = 0; $i < 5; $i++) $x[] = http('setup.php')[0];
prova('setup.php dopo il primo avvio: 403 e nessuna sessione', [array_unique($x), $sessioni() - $n0], [[403], 0]);
$x = []; for ($i = 0; $i < 60; $i++) $x[] = http($i % 2 ? 'login.php' : 'richieste.php')[0];
$x = array_count_values($x);
prova('pagine con un modulo: oltre 40 sessioni nuove all\'ora si risponde 429', [($x[200] ?? 0) <= SESSIONI_NUOVE_ORA, ($x[200] ?? 0) + ($x[429] ?? 0), $sessioni() - $n0 <= SESSIONI_NUOVE_ORA], [true, 60, true]);
prova('... ma chi ha gia\' una sessione continua, e le altre pagine rispondono', [http('richieste.php', "$tmp/a")[0], http('index.php')[0], http('login.php')[0]], [200, 200, 429]);
foreach (['vecchia' => ['creata|i:1;', 4], 'nuova' => ['creata|i:1;', 0], 'nuova2' => ['creata|i:1;', 1], 'accesso' => ['creata|i:1;user|a:1:{s:2:"id";i:1;}', 9]] as $k => [$c, $ore]) { file_put_contents("$tmp/ram/sessions/sess_prova$k", $c); touch("$tmp/ram/sessions/sess_prova$k", time() - $ore * 3600); }
$restano = fn() => array_values(array_map(fn($f) => substr(basename($f), 10), glob("$tmp/ram/sessions/sess_prova*") ?: []));
sessioni_contieni(100000); prova('sessioni anonime vecchie via, quelle con accesso mai', $restano(), ['accesso', 'nuova', 'nuova2']);
sessioni_contieni(0); prova('... e oltre il tetto, via tutte le anonime ma non gli accessi', [$restano(), http('richieste.php', "$tmp/a")[0]], [['accesso'], 200]);
prova('contatore non scrivibile: passa, o rifiuta dove costa', [contatore_sotto("$tmp/dati", 5), contatore_sotto("$tmp/dati", 5, 1, true)], [true, false]);
mkdir("$tmp/cache-prova/a/b", 0700, true); mkdir("$tmp/cache-prova/vuota");
for ($i = 0; $i < 10; $i++) { $f = "$tmp/cache-prova/" . ($i % 2 ? 'a/b/' : '') . "f$i"; file_put_contents($f, str_repeat('x', 5000)); touch($f, time() - 100 + $i); }
file_put_contents("$tmp/cache-prova/.conto", '7'); touch("$tmp/cache-prova/.conto", 1); file_put_contents("$tmp/cache-prova/scaduto", 'x'); touch("$tmp/cache-prova/scaduto", time() - 9999);
$resto = cache_contieni("$tmp/cache-prova", 40960, 3600); $nomi = array_map('basename', [...glob("$tmp/cache-prova/f*"), ...glob("$tmp/cache-prova/a/b/*")]); sort($nomi);
prova('cache: via i file scaduti, poi i piu\' vecchi fino al tetto; i contatori restano', [$resto <= 40960, $nomi, is_file("$tmp/cache-prova/.conto"), is_file("$tmp/cache-prova/scaduto"), is_dir("$tmp/cache-prova/vuota")], [true, ['f6', 'f7', 'f8', 'f9'], true, false, false]);

$err = array_unique(preg_grep('/PHP (Fatal|Warning|Deprecated)/', @file("$tmp/err.log") ?: []));
prova('nessun errore PHP nelle pagine', array_values(array_map(fn($x) => substr(trim($x), 0, 220), $err)), []);
echo "\n$n prove, $ko rotte\n";
exit($ko ? 1 : 0);
