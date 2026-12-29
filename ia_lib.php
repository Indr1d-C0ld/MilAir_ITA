<?php
// ia_lib.php - I dati di MilAir impaginati per un'intelligenza artificiale: lo stesso testo
// serve a «Copia per IA» (da incollare in ChatGPT, Claude, Gemini o Grok) e all'analista
// locale (ia_coda.php). E il controllo delle risposte contro quel testo.
//
// Il principio: i numeri li calcola MilAir, il modello li racconta. Picchi, percentuali e
// durate stanno gia' nei «Fatti calcolati», perche' i modelli sbagliano proprio li'.
//
// Quel che e' riservato (watchlist, note, anomalie, stazione) entra solo se lo chiede chi
// puo' vederlo; quando manca, il testo dice che cosa manca.
require_once __DIR__ . '/percorsi.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/geo_lib.php';
require_once __DIR__ . '/watchlist_lib.php';
require_once __DIR__ . '/basi_lib.php';
require_once __DIR__ . '/anomalie_lib.php';
require_once __DIR__ . '/stazione_lib.php';
require_once __DIR__ . '/campo_lib.php';
require_once __DIR__ . '/diary_lib.php';
require_once __DIR__ . '/escape_lib.php';

const IA_TIPI = ['scheda', 'giorno', 'schemi', 'anomalie', 'campo'];
const IA_PERIODI = [7, 30, 90, 0];           // giorni; 0 = tutto l'archivio
const IA_MAX_CARATTERI = 30000;              // circa 12.000 token: sta nella finestra di tutti
const IA_RIGHE = 40;                         // righe per tabella

/** Le due lingue del testo, senza passare dal dizionario delle pagine. */
function ia_l(string $it, string $en): string {
    return milair_en() ? $en : $it;
}

/** Gli extra che chi guarda puo' aggiungere, per tipo: chiave => etichetta. */
function ia_extra(string $tipo): array {
    $x = [];
    if ($tipo !== 'anomalie') $x['liste'] = t('Watchlist e voli d\'interesse');
    if (is_logged_in()) {
        if ($tipo === 'scheda') $x['note'] = t('Note degli analisti');
        if ($tipo === 'scheda') $x['anomalie'] = t('Anomalie');
    }
    if ($tipo === 'scheda' && stazione_visibile()) $x['stazione'] = t('Ricezione della nostra stazione');
    return $x;
}

/** Le domande pronte, per tipo: chiave => [etichetta, testo per il modello]. */
function ia_domande(string $tipo): array {
    $d = [
        'sintesi' => [t('Sintesi ragionata'), ia_l(
            'Scrivi una sintesi per un lettore esperto, al massimo 350 parole: che cosa emerge dai dati, che cosa è insolito rispetto al resto, che cosa merita un approfondimento.',
            'Write a summary for an expert reader, 350 words at most: what the data show, what is unusual compared with the rest, what deserves a closer look.')],
        'verifica' => [t('Verifica e ipotesi alternative'), ia_l(
            'Elenca le 5 osservazioni più solide. Per ognuna indica: il dato che la sostiene, almeno una spiegazione ordinaria alternativa, il grado di fiducia (alto, medio, basso) e quale fonte aperta potrebbe confermarla o smentirla.',
            'List the 5 most robust observations. For each give: the supporting data, at least one ordinary alternative explanation, the confidence level (high, medium, low) and which open source could confirm or refute it.')],
        'fonti' => [t('Piano di ricerca su fonti aperte'), ia_l(
            'Proponi un piano di ricerca su fonti aperte: domande a cui rispondere, fonti da consultare in ordine di utilità, chiavi di ricerca esatte (marche, nominativi, modelli). Se puoi cercare sul web fallo, e cita l\'indirizzo di ogni pagina usata; tieni separato quello che trovi da quello che dicono questi dati.',
            'Propose an open-source research plan: questions to answer, sources in order of usefulness, exact search terms (registrations, callsigns, types). If you can search the web, do so and cite the address of every page used; keep what you find separate from what these data say.')],
    ];
    if ($tipo === 'scheda') $d['abitudini'] = [t('Abitudini del velivolo'), ia_l(
        'Descrivi le abitudini di questo velivolo: orari, basi, durata dei voli, nominativi, schemi. Poi indica i voli che se ne discostano e di quanto.',
        'Describe this aircraft\'s habits: hours, bases, flight duration, callsigns, patterns. Then point out the flights that depart from them, and by how much.')];
    if ($tipo === 'giorno') $d['diario'] = [t('Bozza per il Diario'), ia_l(
        "Scrivi la sintesi della giornata in Markdown, al massimo 350 parole, con queste sezioni: ## In breve, ## Contatti insoliti, ## Ricorrenze, ## Quando e da dove, ## Da approfondire. Niente preamboli.",
        "Write the summary of the day in Markdown, 350 words at most, with these sections: ## In short, ## Unusual contacts, ## Recurrences, ## When and from where, ## To look into. No preamble.")];
    return $d;
}

/** Le regole per chi risponde: le stesse per tutti i modelli. */
function ia_regole(): string {
    return ia_l(<<<'TXT'
- Usa i dati qui sopra. Non inventare codici, nominativi, orari o numeri: se un dato manca, scrivi che manca.
- Riporta percentuali, picchi e durate solo come sono scritti nei «Fatti calcolati» o nelle tabelle; non calcolarne altri e non dire «il più lungo», «il più breve», «il primo» se non c'è scritto.
- Un contatto visto una volta sola non ha durata, e fra il primo e l'ultimo contatto un velivolo può essere uscito e rientrato: non dire che è rimasto a lungo.
- Distingui sempre i fatti dalle ipotesi. Non attribuire scopi, missioni o intenzioni a un volo.
- Nomina ogni velivolo con il codice hex tra backtick, per esempio `33FF01`.
- Un velivolo non è una persona: non dire chi c'era a bordo.
- Rispondi in italiano.
TXT, <<<'TXT'
- Use the data above. Do not invent codes, callsigns, times or numbers: if something is missing, say so.
- Quote percentages, peaks and durations only as written in "Computed facts" or in the tables; do not compute others, and do not say "longest", "shortest" or "first" unless it is written.
- A contact seen only once has no duration, and between first and last contact an aircraft may have left and come back: do not say it stayed for long.
- Always separate facts from hypotheses. Do not attribute purposes, missions or intentions to a flight.
- Name every aircraft by its hex code in backticks, for example `33FF01`.
- An aircraft is not a person: do not say who was on board.
- Answer in English.
TXT);
}

// --- Mattoni ---------------------------------------------------------------------

/** Un valore in una cella Markdown: niente barre, a capo o testo che si finge struttura. */
function ia_cella(mixed $v): string {
    if ($v === null || $v === '') return '—';
    $s = trim(preg_replace('/\s+/u', ' ', (string)$v) ?? '');
    return mb_substr(str_replace(['|', '`', '#'], ['/', "'", ''], $s), 0, 200);
}

/** Tabella Markdown; vuota se non ci sono righe. Oltre IA_RIGHE dice quante ne mancano. */
function ia_tabella(string $titolo, array $colonne, array $righe, ?int $totale = null): string {
    if (!$righe) return '';
    $totale ??= count($righe);
    $righe = array_slice($righe, 0, IA_RIGHE);
    $s = "### $titolo\n| " . implode(' | ', $colonne) . " |\n|" . str_repeat('---|', count($colonne)) . "\n";
    foreach ($righe as $r) $s .= '| ' . implode(' | ', array_map('ia_cella', $r)) . " |\n";
    if ($totale > count($righe)) $s .= ia_l('(mostrate ' . count($righe) . " righe su $totale)", '(' . count($righe) . " rows shown out of $totale)") . "\n";
    return $s . "\n";
}

function ia_elenco(array $voci): string {
    return $voci ? '- ' . implode("\n- ", $voci) . "\n\n" : '';
}

function ia_righe(SQLite3 $db, string $sql, array $val = []): array {
    $st = @$db->prepare($sql);
    if (!$st) return [];
    foreach ($val as $k => $v) $st->bindValue($k, $v);
    $r = @$st->execute();
    $o = [];
    while ($r && ($x = $r->fetchArray(SQLITE3_ASSOC))) $o[] = $x;
    return $o;
}

function ia_epoch(?string $utc): int {
    return $utc ? (strtotime(str_replace(' UTC', '', $utc) . ' UTC') ?: 0) : 0;
}

/** Ora italiana, sempre: due fusi nello stesso testo sono il modo piu' rapido per sbagliare. */
function ia_ora(int $t, string $f = 'd/m/Y H:i'): string {
    return $t > 0 ? (new DateTime('@' . $t))->setTimezone(new DateTimeZone('Europe/Rome'))->format($f) : '—';
}

function ia_durata(int $minuti): string {
    return $minuti < 60 ? "$minuti min" : intdiv($minuti, 60) . ' h ' . ($minuti % 60) . ' min';
}

/** «44% (12 su 27)»: la percentuale con i suoi due numeri. */
function ia_quota(int $n, int $su): string {
    return $su > 0 ? round(100 * $n / $su) . '% (' . $n . ia_l(' su ', ' of ') . $su . ')' : '—';
}

/** Le ore piu' affollate, scritte come intervalli: le tre prime, con quota sul totale. */
function ia_picco(array $perOra): ?string {
    $tot = array_sum($perOra);
    if ($tot < 5) return null;                  // con pochi contatti un «picco» non vuol dire niente
    $o = $perOra;
    arsort($o);
    $v = [];
    foreach (array_slice($o, 0, 3, true) as $h => $n) if ($n) $v[] = sprintf('%02d:00–%02d:59: %d', $h, $h, $n);
    return ia_l('Ore con più contatti (ora italiana): ', 'Busiest hours (Italian time): ') . implode('; ', $v);
}

function ia_tipo_schema(string $t): string {
    return ['orbita' => ia_l('orbita', 'orbit'), 'circuito' => ia_l('circuito', 'circuit'), 'pettine' => ia_l('rilievo a pettine', 'survey pattern'),
            'area' => ia_l('ingresso in area sorvegliata', 'entry into monitored area')][$t] ?? $t;
}

function ia_base(?string $icao, mixed $certo): string {
    if (!$icao) return ia_l('non determinata', 'undetermined');
    return $icao . ' ' . base_nome($icao) . ($certo ? '' : ia_l(' (probabile)', ' (probable)'));
}

function ia_eventi_db(): SQLite3 {
    $db = new SQLite3(EVENTS_DB_PATH, SQLITE3_OPEN_READONLY);
    $db->busyTimeout(5000);
    return $db;
}

// --- I quattro testi ---------------------------------------------------------------
// Ognuno torna ['titolo', 'fatti' => [...], 'dati' => Markdown, 'manca' => [...]], o null.

function ia_scheda(string $hex, int $giorni, array $extra): ?array {
    $hex = strtolower($hex);
    if (!preg_match('/^[0-9a-f]{6}$/', $hex)) return null;
    $db = ia_eventi_db();
    $colI = interesse_disponibile($db) ? 'a.interest' : 'NULL';
    $a = ia_righe($db, "SELECT a.*, $colI AS interest, r.rarity FROM aircraft a LEFT JOIN rarity_cache r ON r.hex = a.hex WHERE a.hex = :h", [':h' => $hex])[0] ?? null;
    if (!$a) return null;
    $H = strtoupper($hex);
    $da = $giorni ? time() - $giorni * 86400 : 0;
    $daUtc = $da ? gmdate('Y-m-d H:i:s', $da) : '';
    $corr = ia_righe($db, 'SELECT reg, callsign, model_t FROM manual_overrides WHERE hex = :h', [':h' => $hex])[0] ?? [];
    foreach (['reg', 'model_t'] as $f) if (!empty($corr[$f])) $a[$f] = $corr[$f];
    $regole = loadOperatorRules($db);
    [$op, $origine] = resolveOperator($a['hex'], $a['callsign'] ?? '', $a['reg'] ?? '', $a['model_t'] ?? '', $regole, loadOperatorHistory($db, $regole, $a['hex']));
    $paese = getCountryCode($a['hex'], $a['reg'], $a['callsign'], loadCountryRules($db));
    $eventi = ia_righe($db, 'SELECT first_seen_utc, callsign, lat, lon, alt_ft, gs_kt, squawk FROM events WHERE hex = :h AND first_seen_utc >= :d ORDER BY first_seen_utc DESC', [':h' => $hex, ':d' => $daUtc]);

    $perOra = array_fill(0, 24, 0);
    $giorniVisti = $nomi = [];
    foreach ($eventi as $x) {
        $t = ia_epoch($x['first_seen_utc']);
        $perOra[(int)ia_ora($t, 'G')]++;
        $giorniVisti[ia_ora($t, 'Y-m-d')] = true;
        if ($x['callsign']) $nomi[$x['callsign']] = ($nomi[$x['callsign']] ?? 0) + 1;
    }
    arsort($nomi);

    $voli = [];
    $tdb = null;
    if (is_file(TRACKS_DB_PATH)) {
        $tdb = new SQLite3(TRACKS_DB_PATH, SQLITE3_OPEN_READONLY);
        $tdb->busyTimeout(3000);
        $voli = ia_righe($tdb, voli_disponibili($tdb)
            ? 'SELECT t.inizio, t.fine, t.dati, v.da, v.da_certo, v.a, v.a_certo FROM tracce t LEFT JOIN voli v ON v.hex = t.hex AND v.inizio = t.inizio WHERE t.hex = :h AND t.fine >= :d ORDER BY t.inizio DESC LIMIT 300'
            : 'SELECT inizio, fine, dati, NULL AS da, 0 AS da_certo, NULL AS a, 0 AS a_certo FROM tracce WHERE hex = :h AND fine >= :d ORDER BY inizio DESC LIMIT 300', [':h' => $hex, ':d' => $da]);
    }
    $nostri = in_array('stazione', $extra, true) ? stazione_voli_di($hex) : [];
    $righeVoli = $rotte = $durate = [];
    foreach ($voli as $i => $v) {
        $durate[] = $min = max(1, (int)round(($v['fine'] - $v['inizio']) / 60));
        if ($v['da'] && $v['a']) { $k = $v['da'] . ' → ' . $v['a']; $rotte[$k] = ($rotte[$k] ?? 0) + 1; }
        if ($i >= IA_RIGHE) continue;
        $quote = $vel = [];
        foreach (json_decode((string)@gzuncompress((string)$v['dati']), true) ?: [] as $p) {
            if (is_numeric($p[3] ?? null)) $quote[] = (int)$p[3];
            if (is_numeric($p[4] ?? null)) $vel[] = (int)$p[4];
        }
        $r = [ia_ora((int)$v['inizio']), ia_ora((int)$v['fine'], 'H:i'), ia_durata($min), ia_base($v['da'], $v['da_certo']), ia_base($v['a'], $v['a_certo']),
              $quote ? max($quote) . ' ft' : '', $vel ? max($vel) . ' kt' : ''];
        if ($nostri) $r[] = isset($nostri[(int)$v['inizio']]) ? $nostri[(int)$v['inizio']] . ' min' : ia_l('no', 'no');
        $righeVoli[] = $r;
    }
    $colNota = colonna_disponibile($db, 'schemi', 'nota') ? 'nota' : 'NULL AS nota';
    $schemi = ia_righe($db, "SELECT rilevato_utc, callsign, tipo, raggio_nm, minuti, quota_ft, zona, $colNota FROM schemi WHERE hex = :h AND rilevato_utc >= :d ORDER BY id DESC", [':h' => $hex, ':d' => $daUtc]);

    $fatti = [ia_l('Contatti registrati nel periodo: ', 'Contacts recorded in the period: ') . count($eventi) . ia_l(', in ', ', on ') . count($giorniVisti) . ia_l(' giorni diversi', ' different days')];
    if ($nomi) $fatti[] = ia_l('Nominativo più usato: ', 'Most used callsign: ') . array_key_first($nomi) . ', ' . ia_quota(reset($nomi), array_sum($nomi)) . ia_l('; nominativi diversi: ', '; different callsigns: ') . count($nomi);
    if ($muti = count($eventi) - array_sum($nomi)) $fatti[] = ia_l('Contatti senza nominativo: ', 'Contacts without a callsign: ') . ia_quota($muti, count($eventi));
    if ($p = ia_picco($perOra)) $fatti[] = $p;
    if ($durate) {
        sort($durate);
        $fatti[] = ia_l('Voli seguiti con traccia: ', 'Flights tracked: ') . count($durate) . ia_l('; durata seguita, mediana ', '; tracked duration, median ') . ia_durata($durate[intdiv(count($durate), 2)]) . ia_l(', massima ', ', longest ') . ia_durata(end($durate));
    }
    if ($rotte) { arsort($rotte); $fatti[] = ia_l('Rotta più frequente: ', 'Most frequent route: ') . array_key_first($rotte) . ', ' . reset($rotte) . ia_l(' voli su ', ' flights out of ') . array_sum($rotte) . ia_l(' con partenza e arrivo noti', ' with known departure and arrival'); }
    if ($schemi) $fatti[] = ia_l('Schemi di volo riconosciuti: ', 'Flight patterns recognised: ') . count($schemi);

    $dati = '### ' . ia_l('Identità', 'Identity') . "\n" . ia_elenco(array_filter([
        "Hex: `$H`",
        ia_l('Marche: ', 'Registration: ') . ia_cella($a['reg'] ?? ''),
        ia_l('Modello (codice ICAO): ', 'Type (ICAO code): ') . ia_cella($a['model_t'] ?? ''),
        ia_l('Paese dedotto da indirizzo e marche: ', 'Country inferred from address and registration: ') . ia_cella($paese === 'ZZ' ? '' : $paese),
        ia_l('Operatore: ', 'Operator: ') . ia_cella($op) . ($op && $origine ? ' (' . operatorOriginLabel($origine) . ')' : ''),
        ia_l('Classificato militare da adsb.fi: ', 'Classified as military by adsb.fi: ') . (empty($a['interest']) ? ia_l('sì', 'yes') : 'no'),
        ia_l('Rarità nell\'archivio (Common, Uncommon, Rare, Epic, Legendary, Mythic): ', 'Rarity in the archive (Common, Uncommon, Rare, Epic, Legendary, Mythic): ') . ($a['rarity'] ?: 'Common'),
        ia_l('Primo contatto in assoluto: ', 'First contact ever: ') . ia_ora(ia_epoch($a['first_seen_utc'] ?? null)),
        ia_l('Ultimo contatto: ', 'Last contact: ') . ia_ora(ia_epoch($a['last_seen_utc'] ?? null)),
    ]));
    if (hex_condiviso($hex)) $dati .= ia_l("ATTENZIONE: `$H` è un indirizzo condiviso, trasmesso da velivoli diversi. Ogni nominativo può essere un velivolo diverso: non descriverlo come un aereo solo.",
        "WARNING: `$H` is a shared address, transmitted by different aircraft. Each callsign may be a different aircraft: do not describe it as a single airframe.") . "\n\n";
    $righeNomi = [];
    foreach ($nomi as $k => $n) $righeNomi[] = [$k, $n];
    $dati .= ia_tabella(ia_l('Nominativi nel periodo', 'Callsigns in the period'), [ia_l('Nominativo', 'Callsign'), ia_l('Contatti', 'Contacts')], $righeNomi);
    $col = [ia_l('Inizio', 'Start'), ia_l('Fine', 'End'), ia_l('Durata seguita', 'Tracked duration'), ia_l('Partenza', 'Departure'), ia_l('Arrivo', 'Arrival'), ia_l('Quota massima', 'Max altitude'), ia_l('Velocità massima', 'Max speed')];
    if ($nostri) $col[] = ia_l('Ricevuto dalla nostra stazione', 'Received by our station');
    $dati .= ia_tabella(ia_l('Voli seguiti', 'Tracked flights'), $col, $righeVoli, count($voli));
    $dati .= ia_tabella(ia_l('Schemi di volo', 'Flight patterns'), [ia_l('Quando', 'When'), ia_l('Nominativo', 'Callsign'), ia_l('Tipo', 'Type'), ia_l('Raggio', 'Radius'), ia_l('Durata', 'Duration'), ia_l('Quota', 'Altitude'), ia_l('Nota', 'Note')],
        array_map(fn($s) => [ia_ora(ia_epoch($s['rilevato_utc'])), $s['callsign'], ia_tipo_schema($s['tipo']) . ($s['zona'] ? ' «' . $s['zona'] . '»' : ''),
            $s['raggio_nm'] !== null ? round((float)$s['raggio_nm']) . ' NM' : '', $s['minuti'] !== null ? $s['minuti'] . ' min' : '', $s['quota_ft'] !== null ? $s['quota_ft'] . ' ft' : '', schema_nota($s['nota'])], $schemi));
    $dati .= ia_tabella(ia_l('Contatti registrati (uno ogni 30 minuti al massimo)', 'Recorded contacts (one every 30 minutes at most)'),
        [ia_l('Quando', 'When'), ia_l('Nominativo', 'Callsign'), 'Lat', 'Lon', ia_l('Quota', 'Altitude'), ia_l('Velocità', 'Speed'), 'Squawk'],
        array_map(fn($x) => [ia_ora(ia_epoch($x['first_seen_utc'])), $x['callsign'], is_numeric($x['lat']) ? round((float)$x['lat'], 2) : '', is_numeric($x['lon']) ? round((float)$x['lon'], 2) : '',
            is_numeric($x['alt_ft']) ? $x['alt_ft'] . ' ft' : '', is_numeric($x['gs_kt']) ? round((float)$x['gs_kt']) . ' kt' : '', $x['squawk']], $eventi));

    $manca = [];
    $voci = watchlist_voci($db, $hex, $a['reg'] ?? '');
    if (!empty($a['interest']) || $voci) {
        if (in_array('liste', $extra, true)) {
            $v = [];
            if (!empty($a['interest'])) $v[] = ia_l('Seguito nella lista: ', 'Followed in the list: ') . ia_cella(watchlist_etichetta($a['interest']));
            // le attribuzioni, spesso presunte, solo a chi le vede nella scheda
            foreach (is_logged_in() ? $voci : array_slice($voci, 0, 1) as $w) $v[] = ia_cella(watchlist_etichetta($w['label']) . ': ' . watchlist_perche($w['label'])
                . (is_logged_in() ? ' ' . ($w['operatore'] ?: '') . ($w['note'] ? ' — ' . $w['note'] : '') . ia_l('. Affidabilità: ', '. Reliability: ') . $w['affidabilita'] : ''));
            $dati .= "### Watchlist\n" . ia_elenco($v);
        } else $manca[] = ia_l('l\'appartenenza a watchlist o liste d\'interesse', 'membership of watchlists or lists of interest');
    }
    if (is_logged_in()) {
        $nota = ia_righe($db, 'SELECT note FROM notes WHERE hex = :h', [':h' => $hex])[0]['note'] ?? '';
        if (trim((string)$nota) !== '') {
            if (in_array('note', $extra, true)) $dati .= '### ' . ia_l('Note degli analisti (non verificate)', 'Analyst notes (unverified)') . "\n" . ia_elenco([ia_cella($nota)]);
            else $manca[] = ia_l('le note degli analisti', 'analyst notes');
        }
        $auth = get_auth_db();
        $an = anomalie_disponibili($auth) ? ia_righe($auth, 'SELECT rilevata_utc, motivo FROM anomalie WHERE hex = :h AND rilevata_utc >= :d ORDER BY id DESC LIMIT 20', [':h' => $hex, ':d' => $daUtc]) : [];
        if ($an) {
            if (in_array('anomalie', $extra, true)) $dati .= '### ' . ia_l('Comportamenti insoliti segnalati da MilAir (indizi)', 'Unusual behaviour flagged by MilAir (clues)') . "\n" . ia_elenco(array_map(fn($x) => ia_ora(ia_epoch($x['rilevata_utc'])) . ': ' . ia_cella($x['motivo']), $an));
            else $manca[] = ia_l('i comportamenti insoliti segnalati da MilAir', 'the unusual behaviour flagged by MilAir');
        }
    }
    return ['titolo' => ia_l('Contatto ', 'Contact ') . $H . (!empty($a['reg']) ? ' (' . ia_cella($a['reg']) . ')' : ''), 'periodo' => ia_periodo($giorni), 'fatti' => $fatti, 'dati' => $dati, 'manca' => $manca];
}

function ia_giorno(string $day, array $extra): ?array {
    if (!diary_valid_day($day)) return null;
    $db = ia_eventi_db();
    $riga = $db->querySingle("SELECT 1 FROM sqlite_master WHERE name = 'diary_days'") ? diary_get($db, $day) : null;
    // le bozze sono dell'amministratore, come nella pagina del Diario
    if (!$riga || (!(int)$riga['published'] && !is_admin_corrente())) return null;
    $d = json_decode((string)$riga['digest_json'], true);
    if (!is_array($d)) return null;
    $liste = in_array('liste', $extra, true);
    $tot = (int)($d['totals']['events'] ?? 0);
    $nome = fn(array $r) => '`' . strtoupper((string)$r['hex']) . '`';
    $c = fn(array $r, string $k) => $r[$k] ?? '';

    $fatti = [ia_l('Contatti militari registrati: ', 'Military contacts recorded: ') . $tot . ia_l('; velivoli diversi: ', '; different aircraft: ') . (int)($d['totals']['distinct_hex'] ?? 0)];
    if (($d['hours_tz'] ?? '') === 'Europe/Rome' && ($p = ia_picco($d['by_hour'] ?? []))) $fatti[] = $p;
    foreach ([['by_country', 'country', 'Paese più presente: ', 'Most present country: '], ['by_operator', 'operator', 'Operatore più presente: ', 'Most present operator: '], ['by_model', 'model_t', 'Modello più presente: ', 'Most present type: ']] as [$k, $f, $it, $en]) {
        if (!empty($d[$k][0])) $fatti[] = ia_l($it, $en) . ia_cella($d[$k][0][$f]) . ', ' . ia_quota((int)$d[$k][0]['n'], $tot) . ia_l(' contatti', ' contacts');
    }
    $schemi = array_values(array_filter($d['patterns'] ?? [], fn($s) => $liste || empty($s['list'])));
    $giri = array_values(array_filter($schemi, fn($s) => $s['type'] !== 'area' && $s['minutes'] !== null));
    if ($giri) {
        usort($giri, fn($x, $y) => $y['minutes'] <=> $x['minutes']);
        $fatti[] = ia_l('Schema di volo più lungo: ', 'Longest flight pattern: ') . $nome($giri[0]) . ', ' . ia_tipo_schema($giri[0]['type']) . ', ' . $giri[0]['minutes'] . ' min';
    }
    $fatti[] = ia_l('Operatori mai visti nei 14 giorni precedenti: ', 'Operators not seen in the previous 14 days: ') . (implode(', ', array_map('ia_cella', $d['new_operators'] ?? [])) ?: ia_l('nessuno', 'none'));
    $fatti[] = ia_l('Paesi mai visti nei 14 giorni precedenti: ', 'Countries not seen in the previous 14 days: ') . (implode(', ', array_map('ia_cella', $d['new_countries'] ?? [])) ?: ia_l('nessuno', 'none'));

    $velivolo = [ia_l('Velivolo', 'Aircraft'), ia_l('Nominativo', 'Callsign'), ia_l('Marche', 'Registration'), ia_l('Modello', 'Type')];
    $ore = [];
    if (($d['hours_tz'] ?? '') === 'Europe/Rome') foreach ($d['by_hour'] ?? [] as $h => $n) if ($n) $ore[] = [sprintf('%02d:00–%02d:59', $h, $h), $n];
    $dati = ia_tabella(ia_l('Contatti per ora (ora italiana)', 'Contacts by hour (Italian time)'), [ia_l('Ora', 'Hour'), ia_l('Contatti', 'Contacts')], $ore)
        . ia_tabella(ia_l('Paesi più presenti (codici ISO)', 'Most present countries (ISO codes)'), [ia_l('Paese', 'Country'), ia_l('Contatti', 'Contacts')], array_map(fn($r) => [$r['country'], $r['n']], array_filter($d['by_country'] ?? [], fn($r) => $r['country'] !== 'ZZ')))
        . ia_tabella(ia_l('Operatori più presenti (sigle)', 'Most present operators (codes)'), [ia_l('Operatore', 'Operator'), ia_l('Contatti', 'Contacts')], array_map(fn($r) => [$r['operator'], $r['n']], $d['by_operator'] ?? []))
        . ia_tabella(ia_l('Modelli più presenti (codici ICAO)', 'Most present types (ICAO codes)'), [ia_l('Modello', 'Type'), ia_l('Contatti', 'Contacts')], array_map(fn($r) => [$r['model_t'], $r['n']], $d['by_model'] ?? []))
        . ia_tabella(ia_l('Emergenze (squawk)', 'Emergencies (squawk)'), [ia_l('Ora', 'Time'), ia_l('Velivolo', 'Aircraft'), ia_l('Nominativo', 'Callsign'), 'Squawk', ia_l('Significato', 'Meaning')],
            array_map(fn($r) => [$c($r, 'ora_it'), strtoupper($r['hex']), $r['callsign'], $r['squawk'], $c($r, 'label')], $d['emergencies'] ?? []))
        . ia_tabella(ia_l('Contatti rari', 'Rare contacts'), [...$velivolo, ia_l('Paese', 'Country'), ia_l('Rarità', 'Rarity'), ia_l('Contatti', 'Contacts')],
            array_map(fn($r) => [strtoupper($r['hex']), $c($r, 'callsign'), $c($r, 'reg'), $c($r, 'model_t'), $c($r, 'country'), $r['rarity'], $r['n']], $d['rare_contacts'] ?? []))
        . ia_tabella(ia_l('Velivoli visti più volte', 'Aircraft seen several times'), [...$velivolo, ia_l('Operatore', 'Operator'), ia_l('Contatti', 'Contacts')],
            array_map(fn($r) => [strtoupper($r['hex']), $r['callsign'], $r['reg'], $r['model_t'], $r['operator'], $r['n']], $d['repeat_aircraft'] ?? []))
        . ia_tabella(ia_l('Nominativi ricorrenti (oggi e nei 14 giorni precedenti)', 'Recurring callsigns (today and in the previous 14 days)'), [ia_l('Nominativo', 'Callsign'), ia_l('Giorni diversi', 'Different days'), ia_l('Contatti oggi', 'Contacts today')],
            array_map(fn($r) => [$r['callsign'], $r['days'], $r['n']], array_slice($d['recurring_callsigns'] ?? [], 0, 15)), count($d['recurring_callsigns'] ?? []))
        . ia_tabella(ia_l('Schemi di volo', 'Flight patterns'), [ia_l('Ora', 'Time'), ia_l('Velivolo', 'Aircraft'), ia_l('Nominativo', 'Callsign'), ia_l('Tipo', 'Type'), ia_l('Raggio', 'Radius'), ia_l('Durata', 'Duration'), ia_l('Quota', 'Altitude')],
            array_map(fn($s) => [$s['time'], strtoupper($s['hex']), $s['callsign'], ia_tipo_schema($s['type']) . ($s['area'] ? ' «' . $s['area'] . '»' : ''), $s['radius_nm'] !== null ? $s['radius_nm'] . ' NM' : '', $s['minutes'] !== null ? $s['minutes'] . ' min' : '', $s['alt_ft'] !== null ? $s['alt_ft'] . ' ft' : ''], $schemi));
    $manca = [];
    if ($liste) {
        $dati .= ia_tabella(ia_l('Voli d\'interesse: non militari, seguiti per scelta, fuori dai conteggi qui sopra', 'Flights of interest: not military, followed by choice, outside the counts above'),
            [...$velivolo, ia_l('Lista', 'List'), ia_l('Contatti', 'Contacts'), ia_l('Primo e ultimo contatto', 'First and last contact')],
            array_map(fn($r) => [strtoupper($r['hex']), $r['callsign'], $r['reg'], $r['model_t'], watchlist_etichetta($r['list']), $r['n'], $r['n'] > 1 ? $r['first'] . '–' . $r['last'] : $r['first'] . ia_l(' (uno solo)', ' (only one)')], $d['interest']['contacts'] ?? []));
        $dati .= ia_tabella(ia_l('Militari in watchlist', 'Military aircraft on the watchlist'), [...$velivolo, ia_l('Lista', 'List'), ia_l('Contatti', 'Contacts')],
            array_map(fn($r) => [strtoupper($r['hex']), $r['callsign'], $r['reg'], $r['model_t'], watchlist_etichetta($r['list']), $r['n']], $d['watchlist'] ?? []));
    } elseif (!empty($d['interest']['contacts']) || !empty($d['watchlist'])) $manca[] = ia_l('voli d\'interesse, appartenenza alle watchlist e i loro schemi di volo', 'flights of interest, watchlist membership and their flight patterns');
    if (!diary_chiuso($d, $day)) $manca[] = ia_l('la fine della giornata: i conteggi sono parziali', 'the end of the day: counts are partial');
    return ['titolo' => ia_l('Giornata del ', 'Day of ') . ia_ora(strtotime("$day 12:00 UTC"), 'd/m/Y'), 'periodo' => ia_l('la giornata, da mezzanotte a mezzanotte ora italiana', 'the day, midnight to midnight Italian time'), 'fatti' => $fatti, 'dati' => $dati, 'manca' => $manca];
}

function ia_schemi(string $tipo, int $giorni, array $extra, string $cerca = ''): ?array {
    $db = ia_eventi_db();
    if (!$db->querySingle("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'schemi'")) return null;
    $liste = in_array('liste', $extra, true);
    $colNota = colonna_disponibile($db, 'schemi', 'nota') ? 's.nota' : 'NULL AS nota';
    $righe = ia_righe($db, "SELECT s.rilevato_utc, s.hex, s.callsign, s.tipo, s.lat, s.lon, s.raggio_nm, s.minuti, s.quota_ft, s.zona, s.interest, $colNota, a.model_t
        FROM schemi s LEFT JOIN aircraft a ON a.hex = s.hex WHERE s.rilevato_utc >= :d" . ($tipo !== '' ? ' AND s.tipo = :t' : '')
        . ($cerca !== '' ? " AND (upper(s.hex) LIKE :q OR upper(coalesce(s.callsign,'')) LIKE :q OR upper(coalesce(a.reg,'')) LIKE :q OR upper(coalesce(a.model_t,'')) LIKE :q)" : '') . ' ORDER BY s.id DESC LIMIT 5000',
        [':d' => $giorni ? gmdate('Y-m-d H:i:s', time() - $giorni * 86400) : ''] + ($tipo !== '' ? [':t' => $tipo] : []) + ($cerca !== '' ? [':q' => $cerca . '%'] : []));
    $tutte = count($righe);
    if (!$liste) $righe = array_values(array_filter($righe, fn($r) => $r['interest'] === null));
    $perTipo = $perHex = $posti = [];
    $perOra = array_fill(0, 24, 0);
    foreach ($righe as $r) {
        $perTipo[$r['tipo']] = ($perTipo[$r['tipo']] ?? 0) + 1;
        $perHex[$r['hex']] = ($perHex[$r['hex']] ?? 0) + 1;
        $perOra[(int)ia_ora(ia_epoch($r['rilevato_utc']), 'G')]++;
        if ($r['tipo'] !== 'area' && $r['lat'] !== null) {
            $k = (round($r['lat'] * 2) / 2) . ' N, ' . (round($r['lon'] * 2) / 2) . ' E';
            $posti[$k][$r['hex']] = ($posti[$k][$r['hex']] ?? 0) + 1;
        }
    }
    arsort($perHex);
    uasort($posti, fn($x, $y) => array_sum($y) <=> array_sum($x));
    $fatti = [ia_l('Schemi riconosciuti: ', 'Patterns recognised: ') . count($righe) . ia_l('; velivoli diversi: ', '; different aircraft: ') . count($perHex)];
    foreach ($perTipo as $t => $n) $fatti[] = ucfirst(ia_tipo_schema($t)) . ': ' . $n;
    if ($perHex) $fatti[] = ia_l('Velivolo con più schemi: ', 'Aircraft with most patterns: ') . '`' . strtoupper((string)array_key_first($perHex)) . '`, ' . reset($perHex);
    if ($p = ia_picco($perOra)) $fatti[] = $p;
    $dati = ia_tabella(ia_l('Zone ricorrenti (quadrati di mezzo grado)', 'Recurring areas (half-degree squares)'), [ia_l('Centro', 'Centre'), ia_l('Schemi', 'Patterns'), ia_l('Velivoli diversi', 'Different aircraft')],
            array_map(fn($k, $v) => [$k, array_sum($v), count($v)], array_slice(array_keys($posti), 0, 12), array_slice($posti, 0, 12)), count($posti))
        . ia_tabella(ia_l('Schemi, dal più recente', 'Patterns, most recent first'), [ia_l('Quando', 'When'), ia_l('Velivolo', 'Aircraft'), ia_l('Nominativo', 'Callsign'), ia_l('Modello', 'Type'), ia_l('Schema', 'Pattern'), 'Lat', 'Lon', ia_l('Raggio', 'Radius'), ia_l('Durata', 'Duration'), ia_l('Quota', 'Altitude'), ia_l('Nota', 'Note')],
            array_map(fn($r) => [ia_ora(ia_epoch($r['rilevato_utc'])), strtoupper($r['hex']), $r['callsign'], $r['model_t'], ia_tipo_schema($r['tipo']) . ($r['zona'] ? ' «' . $r['zona'] . '»' : ''),
                $r['lat'] !== null ? round((float)$r['lat'], 2) : '', $r['lon'] !== null ? round((float)$r['lon'], 2) : '', $r['raggio_nm'] !== null ? round((float)$r['raggio_nm']) . ' NM' : '', $r['minuti'] !== null ? $r['minuti'] . ' min' : '', $r['quota_ft'] !== null ? $r['quota_ft'] . ' ft' : '',
                trim(($liste && $r['interest'] ? watchlist_etichetta($r['interest']) . '. ' : '') . schema_nota($r['nota']))], $righe));
    $manca = $tutte > count($righe) ? [ia_l('gli schemi dei voli d\'interesse non militari: ', 'patterns of non-military flights of interest: ') . ($tutte - count($righe))] : [];
    return ['titolo' => ia_l('Schemi di volo sull\'Italia', 'Flight patterns over Italy') . ($tipo !== '' ? ': ' . ia_tipo_schema($tipo) : '') . ($cerca !== '' ? ', ' . ia_l('ricerca ', 'search ') . $cerca : ''), 'periodo' => ia_periodo($giorni), 'fatti' => $fatti, 'dati' => $dati, 'manca' => $manca];
}

/** Il campo osservato: passaggi, manovre, abitudini. $chi: mil (e seguiti), civ, tutti. */
function ia_campo(string $chi, int $giorni, array $extra): ?array {
    if (!($campo = campo_conf())) return null;
    $liste = in_array('liste', $extra, true);
    $dati = campo_dati($campo, $giorni);
    $classi = ['civ' => ['civ'], 'tutti' => ['mil', 'int', 'civ']][$chi] ?? ['mil', 'int'];
    $tutti = array_filter($dati['passaggi'], fn($p) => in_array($p['classe'], $classi, true));
    $righe = array_values(array_filter($tutti, fn($p) => $liste || !$p['interest']));
    $tipi = campo_tipi();
    $manovre = campo_manovre();
    $perTipo = $perHex = $perGiorno = $quante = $piste = [];
    $perOra = array_fill(0, 24, 0);
    foreach ($righe as $p) {
        $perTipo[$p['tipo']] = ($perTipo[$p['tipo']] ?? 0) + 1;
        $perHex[$p['hex']] = ($perHex[$p['hex']] ?? 0) + 1;
        $g = ia_ora((int)$p['vic_t'], 'd/m/Y');
        $perGiorno[$g] = ($perGiorno[$g] ?? 0) + 1;
        $perOra[(int)ia_ora((int)$p['vic_t'], 'G')]++;
        if ($p['pista']) $piste[$p['pista']] = ($piste[$p['pista']] ?? 0) + 1;
        foreach ($p['manovre'] as $m) $quante[$m['tipo']][$m['certo'] ? 0 : 1] = ($quante[$m['tipo']][$m['certo'] ? 0 : 1] ?? 0) + 1;
    }
    arsort($perHex); arsort($perGiorno); arsort($piste);
    $fatti = [ia_l('Passaggi: ', 'Passes: ') . count($righe) . ia_l('; velivoli diversi: ', '; different aircraft: ') . count($perHex) . ia_l('; giorni con attività: ', '; days with activity: ') . count($perGiorno)];
    foreach ($perTipo as $k => $n) $fatti[] = ($tipi[$k][1] ?? $k) . ': ' . $n;
    foreach ($quante as $k => $n) $fatti[] = ($manovre[$k][0] ?? $k) . ': ' . ($n[0] ?? 0) . ia_l(' certe, ', ' certain, ') . ($n[1] ?? 0) . ia_l(' probabili', ' probable');
    foreach ($piste as $k => $n) $fatti[] = ia_l('Passaggi allineati alla pista ', 'Passes aligned with runway ') . $k . ': ' . $n;
    if ($perHex) $fatti[] = ia_l('Velivolo con più passaggi: ', 'Aircraft with most passes: ') . '`' . strtoupper((string)array_key_first($perHex)) . '`, ' . reset($perHex);
    if ($perGiorno) $fatti[] = ia_l('Giorno con più passaggi: ', 'Day with most passes: ') . array_key_first($perGiorno) . ', ' . reset($perGiorno);
    if ($p = ia_picco($perOra)) $fatti[] = $p;
    $presenti = array_intersect_key($manovre, $quante);
    $testo = ia_tabella(ia_l('Come si riconoscono le manovre', 'How manoeuvres are recognised'), [ia_l('Manovra', 'Manoeuvre'), ia_l('Criterio', 'Criterion')], array_values($presenti))
        . ia_tabella(ia_l('Passaggi, dal più recente (quote sul campo, corrette con la pressione)', 'Passes, most recent first (heights above the field, pressure-corrected)'),
            [ia_l('Quando', 'When'), ia_l('Velivolo', 'Aircraft'), ia_l('Nominativo', 'Callsign'), ia_l('Modello', 'Type'), ia_l('Che cosa', 'What'), ia_l('Più vicino', 'Closest'), ia_l('Quota minima', 'Lowest'), ia_l('Manovre', 'Manoeuvres'), ia_l('Nota', 'Note')],
            array_map(fn($p) => [ia_ora((int)$p['vic_t']), strtoupper($p['hex']), $p['callsign'], hex_condiviso($p['hex']) ? '' : $p['model_t'],
                ($p['certo'] ? '' : ia_l('probabile ', 'probable ')) . ($tipi[$p['tipo']][1] ?? $p['tipo']) . ($p['pista'] ? ', ' . t('pista') . ' ' . $p['pista'] : ''),
                milair_nf((float)$p['vic_nm'], 1) . ' NM', $p['min_ft'] === null ? '' : max(0, $p['min_ft'] - $campo['quota']) . ' ft',
                implode('; ', array_map(fn($m) => ($m['certo'] ? '' : ia_l('probabile ', 'probable ')) . campo_manovra_testo($m) . ' ' . ia_ora((int)$m['t'], 'H:i'), $p['manovre'])),
                $liste && $p['interest'] ? watchlist_etichetta($p['interest']) : ''], $righe));
    $manca = [ia_l('i voli privati, di cui si tiene solo il numero', 'private flights, of which only the count is kept')];
    if (count($tutti) > count($righe)) $manca[] = ia_l('i passaggi dei voli d\'interesse non militari: ', 'passes of non-military flights of interest: ') . (count($tutti) - count($righe));
    return ['titolo' => ia_l('Attività sul campo di ', 'Activity at ') . $campo['nome'] . ' (' . $campo['icao'] . ')', 'periodo' => ia_periodo($giorni), 'fatti' => $fatti, 'dati' => $testo, 'manca' => $manca];
}

/** Riservate: solo per chi ha un accesso, come la pagina. */
function ia_anomalie(string $tipo, int $giorni): ?array {
    if (!is_logged_in()) return null;
    $auth = get_auth_db();
    if (!anomalie_disponibili($auth)) return null;
    $righe = ia_righe($auth, 'SELECT * FROM anomalie WHERE rilevata_utc >= :d' . ($tipo !== '' ? ' AND tipo = :t' : '') . ' ORDER BY rilevata_utc DESC, id DESC LIMIT 2000',
        [':d' => $giorni ? gmdate('Y-m-d H:i:s', time() - $giorni * 86400) : ''] + ($tipo !== '' ? [':t' => $tipo] : []));
    $db = ia_eventi_db();
    $nomi = ['nominativo' => ia_l('nominativo insolito', 'unusual callsign'), 'muto' => ia_l('senza nominativo', 'no callsign'), 'assenza' => ia_l('ritorno dopo lunga assenza', 'return after a long absence'),
             'orario' => ia_l('orario mai visto', 'hour never seen before'), 'picco' => ia_l('picco di un operatore', 'operator peak')];
    $conta = $perHex = $out = [];
    foreach ($righe as $i => $r) {
        $conta[$r['tipo']] = ($conta[$r['tipo']] ?? 0) + 1;
        if ($r['hex']) $perHex[$r['hex']] = ($perHex[$r['hex']] ?? 0) + 1;
        if ($i >= IA_RIGHE) continue;
        $a = $r['hex'] ? (ia_righe($db, 'SELECT reg, model_t FROM aircraft WHERE hex = :h', [':h' => $r['hex']])[0] ?? []) : [];
        $out[] = [ia_ora(ia_epoch($r['rilevata_utc'])), $nomi[$r['tipo']] ?? $r['tipo'], $r['hex'] ? strtoupper($r['hex']) : ($r['operatore'] ?? ''), $r['callsign'] ?? '', $a['reg'] ?? '', $a['model_t'] ?? '', $r['motivo']];
    }
    arsort($perHex);
    $fatti = [ia_l('Anomalie: ', 'Anomalies: ') . count($righe) . ia_l('; velivoli diversi: ', '; different aircraft: ') . count($perHex)];
    foreach ($conta as $k => $n) $fatti[] = ucfirst($nomi[$k] ?? $k) . ': ' . $n;
    if ($perHex && reset($perHex) > 1) $fatti[] = ia_l('Velivolo con più anomalie: ', 'Aircraft with most anomalies: ') . '`' . strtoupper((string)array_key_first($perHex)) . '`, ' . reset($perHex);
    return ['titolo' => ia_l('Comportamenti insoliti rispetto alla storia di ogni velivolo', 'Unusual behaviour compared with each aircraft\'s own history'), 'periodo' => ia_periodo($giorni), 'fatti' => $fatti, 'manca' => [],
            'dati' => ia_tabella(ia_l('Anomalie, dalla più recente (indizi, non conclusioni)', 'Anomalies, most recent first (clues, not conclusions)'), [ia_l('Quando', 'When'), ia_l('Tipo', 'Type'), ia_l('Velivolo o operatore', 'Aircraft or operator'), ia_l('Nominativo', 'Callsign'), ia_l('Marche', 'Registration'), ia_l('Modello', 'Type'), ia_l('Motivo', 'Reason')], $out, count($righe))];
}

function ia_periodo(int $giorni): string {
    return $giorni ? ia_l("ultimi $giorni giorni", "last $giorni days") : ia_l('tutto l\'archivio', 'the whole archive');
}

// --- Il pulsante ---

const IA_SERVIZI = ['ChatGPT' => 'https://chatgpt.com/', 'Claude' => 'https://claude.ai/new', 'Gemini' => 'https://gemini.google.com/app', 'Grok' => 'https://grok.com/'];

/**
 * «Copia per IA» con la sua finestra. $cosa sono i parametri fissi della pagina (tipo, hex,
 * giorno, filtro, cerca); periodo, domanda ed extra li sceglie chi guarda (ia_copia.js).
 */
function ia_pulsante(array $cosa): string {
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE);
    $tipo = $cosa['tipo'];
    $o = '<button type="button" class="btn" id="iaApri">🧠 ' . t('Copia per IA') . '</button>'
        . '<dialog id="iaFinestra" class="ia-finestra" aria-labelledby="iaTitolo"><div class="ia-testa"><h3 id="iaTitolo">🧠 ' . t('Copia per IA') . '</h3>'
        . '<button type="button" class="btn" id="iaChiudi" aria-label="' . t('Chiudi') . '">✕</button></div>'
        . '<p class="ia-nota">' . t('I dati di questa pagina, impaginati con i fatti già calcolati, i limiti e le regole contro le invenzioni. Scegli che cosa includere, copia e incolla nella chat che preferisci.') . '</p><div class="ia-scelte">';
    if ($tipo !== 'giorno') {
        $o .= '<label>' . t('Periodo') . ' <select id="iaGiorni">';
        foreach (IA_PERIODI as $g) $o .= '<option value="' . $g . '"' . ($g === (int)($cosa['giorni'] ?? 30) ? ' selected' : '') . '>' . ($g ? t('%d giorni', $g) : t('Sempre')) . '</option>';
        $o .= '</select></label>';
    }
    $o .= '<label>' . t('Domanda') . ' <select id="iaDomanda">';
    foreach (ia_domande($tipo) as $k => [$n]) $o .= '<option value="' . $k . '">' . $h($n) . '</option>';
    $o .= '</select></label></div><label class="ia-larga">' . t('Oppure una domanda tua') . ' <input type="text" id="iaLibera" maxlength="600"></label>';
    if ($x = ia_extra($tipo)) {
        $o .= '<fieldset><legend>' . t('Aggiungi') . '</legend>';
        // da chi e' entrato queste voci portano dati che il pubblico non vede
        foreach ($x as $k => $n) $o .= '<label><input type="checkbox" name="iaExtra" value="' . $k . '"' . (is_logged_in() || $k === 'stazione' ? ' data-riservato' : '') . '> ' . $h($n) . '</label>';
        $o .= '</fieldset>';
    }
    $o .= '<p class="ia-avviso" id="iaRiservato"' . ($tipo === 'anomalie' ? ' data-sempre' : '') . ' hidden>⚠️ ' . t('Il testo contiene dati riservati: incollandolo li affidi al servizio che scegli.') . '</p>'
        . '<textarea id="iaTesto" readonly rows="12" aria-label="' . t('Testo da copiare') . '"></textarea><p class="ia-nota" id="iaPeso" role="status"></p>'
        . '<div class="ia-azioni"><button type="button" class="btn btn-primary" id="iaCopia">' . t('Copia') . '</button>';
    foreach (IA_SERVIZI as $n => $u) $o .= '<a class="btn ia-servizio" href="' . $u . '" target="_blank" rel="noopener noreferrer">' . t('Copia e apri %s', $n) . '</a>';
    $o .= '</div>';
    if (is_logged_in()) $o .= '<div class="ia-azioni"><button type="button" class="btn" id="iaCasa">🏠 ' . t('Analizza in casa') . '</button> <span class="ia-nota">' . t('Il modello sul computer di casa: i dati non escono dalla nostra rete.') . '</span></div>';
    $frasi = ['Preparo il testo…' => t('Preparo il testo…'),
        'Testo non disponibile' => t('Testo non disponibile'),
        '%s caratteri, circa %s token' => t('%s caratteri, circa %s token'),
        'Copiato: ora incollalo nella chat' => t('Copiato: ora incollalo nella chat'),
        'Copia non riuscita: seleziona e copia a mano' => t('Copia non riuscita: seleziona e copia a mano'),
        'In coda: apri le analisi' => t('In coda: apri le analisi'),
        'Richiesta non riuscita' => t('Richiesta non riuscita')];
    return $o . '</dialog><script>window.IA_COPIA = ' . json_script(['cosa' => $cosa, 'frasi' => $frasi, 'locale' => milair_locale(), 'csrf' => is_logged_in() ? csrf_token() : '']) . ';</script>'
        . '<script src="ia_copia.js?v=' . (@filemtime(__DIR__ . '/ia_copia.js') ?: 1) . '" defer></script>';
}

// --- Il testo intero ----------------------------------------------------------------

/** Le richieste valide, da GET o POST: valori fuori elenco tornano a quelli di base. */
function ia_richiesta(array $p): ?array {
    $s = fn(string $k) => is_string($p[$k] ?? null) ? trim($p[$k]) : '';
    if (!in_array($s('tipo'), IA_TIPI, true)) return null;
    $r = ['tipo' => $s('tipo'), 'hex' => strtolower(substr($s('hex'), 0, 6)), 'giorno' => substr($s('giorno'), 0, 10),
          'filtro' => preg_match('/^[a-z]{1,12}$/', $s('filtro')) ? $s('filtro') : '',
          'giorni' => ctype_digit($s('giorni')) && in_array((int)$s('giorni'), IA_PERIODI, true) ? (int)$s('giorni') : 30];
    $r['cerca'] = strtoupper(substr(preg_replace('/[^A-Za-z0-9\-]/', '', $s('cerca')), 0, 12));
    $r['libera'] = mb_substr(trim(preg_replace('/\s+/u', ' ', $s('libera')) ?? ''), 0, 600);
    $r['domanda'] = isset(ia_domande($r['tipo'])[$s('domanda')]) ? $s('domanda') : 'sintesi';
    $r['extra'] = array_values(array_intersect(array_keys(ia_extra($r['tipo'])), explode(',', $s('extra'))));
    return $r;
}

/** ['titolo', 'testo'] pronti da incollare, o null se l'oggetto non c'e' o non si puo' vedere. */
function ia_testo(array $r): ?array {
    $x = match ($r['tipo']) {
        'scheda' => ia_scheda($r['hex'], $r['giorni'], $r['extra']),
        'giorno' => ia_giorno($r['giorno'], $r['extra']),
        'schemi' => ia_schemi($r['filtro'], $r['giorni'], $r['extra'], $r['cerca']),
        'anomalie' => ia_anomalie($r['filtro'], $r['giorni']),
        'campo' => ia_campo($r['filtro'], $r['giorni'], $r['extra']),
    };
    if (!$x) return null;
    $testa = '# ' . ia_l('Dati di MilAir ITA', 'MilAir ITA data') . ' — ' . $x['titolo'] . "\n\n"
        . ia_elenco([
            ia_l('Periodo: ', 'Period: ') . $x['periodo'],
            ia_l('Estratti il ', 'Extracted on ') . ia_ora(time()) . ia_l('. Tutti gli orari sono italiani (Europe/Rome).', '. All times are Italian (Europe/Rome).'),
            ia_l('Fonte: segnali ADS-B raccolti dalla rete adsb.fi (https://adsb.fi) sopra l\'Italia e archiviati da MilAir ITA.', 'Source: ADS-B signals collected by the adsb.fi network (https://adsb.fi) over Italy and archived by MilAir ITA.'),
        ])
        . '## ' . ia_l('Fatti calcolati', 'Computed facts') . "\n" . ia_elenco($x['fatti'])
        . '## ' . ia_l('Dati', 'Data') . "\n";
    $limiti = [
        ia_l('Si vede solo chi trasmette ed è alla portata dei ricevitori: l\'assenza di un volo dai dati non prova che non ci sia stato.', 'Only aircraft that transmit and are within range of the receivers are seen: a flight missing from the data does not prove it did not happen.'),
        ia_l('Nominativi e codici possono essere sbagliati, condivisi o scelti apposta.', 'Callsigns and codes can be wrong, shared or deliberately chosen.'),
        ia_l('Partenze, arrivi, paese e operatore sono deduzioni; quelli «probabili» lo sono meno.', 'Departures, arrivals, country and operator are inferences; "probable" ones are weaker.'),
    ];
    if ($x['manca']) $limiti[] = ia_l('Non compresi in questo testo: ', 'Not included in this text: ') . implode('; ', $x['manca']) . '.';
    $coda = '## ' . ia_l('Limiti', 'Limitations') . "\n" . ia_elenco($limiti)
        . '## ' . ia_l('Richiesta', 'Request') . "\n" . ($r['libera'] !== '' ? $r['libera'] : ia_domande($r['tipo'])[$r['domanda']][1]) . "\n\n"
        . '## ' . ia_l('Regole', 'Rules') . "\n" . ia_regole() . "\n";
    // troppo lungo: si accorciano i dati, a riga intera, mai le regole
    $spazio = IA_MAX_CARATTERI - mb_strlen($testa) - mb_strlen($coda) - 100;
    $dati = $x['dati'];
    if (mb_strlen($dati) > $spazio) {
        $dati = mb_substr($dati, 0, $spazio);
        $dati = substr($dati, 0, (int)strrpos($dati, "\n")) . "\n" . ia_l('(dati accorciati: scegliere un periodo più breve per averli tutti)', '(data shortened: choose a shorter period to get them all)') . "\n\n";
    }
    return ['titolo' => $x['titolo'], 'testo' => $testa . $dati . $coda];
}

// --- Il controllo di una risposta ------------------------------------------------------

/** I numeri di un testo, normalizzati: «1.234», «1234» e «1 234» sono lo stesso. */
function ia_numeri(string $s): array {
    preg_match_all('/\d+(?:[.,  ]\d{3})*(?:[.,]\d+)?/u', $s, $m);
    $o = [];
    foreach ($m[0] as $n) {
        $o[$n] = true;
        $o[ia_numero($n)] = true;
    }
    return $o;
}
function ia_numero(string $n): string {
    if (preg_match('/^\d{1,3}(?:[.,  ]\d{3})+$/u', $n)) return ltrim(preg_replace('/\D/', '', $n), '0') ?: '0';
    $n = str_replace(',', '.', $n);
    return is_numeric($n) ? (string)(float)$n : $n;
}

/**
 * Confronta una risposta con il testo dei dati. Torna le segnalazioni in ordine di
 * posizione: [inizio, lunghezza, 'errore'|'dubbio', motivo] (posizioni in byte).
 *   errore: un codice, un nominativo o un orario che nei dati non c'e'
 *   dubbio: un numero che nei dati non c'e', un valore che c'e' ma su righe di altri velivoli,
 *           o una parola che interpreta invece di riferire
 * Che un valore ci sia non prova che sia usato bene: la rilettura resta di una persona.
 */
function ia_controlla(string $risposta, string $dati): array {
    // i dati veri finiscono dove cominciano richiesta e regole: gli esempi non valgono come fonte
    if (preg_match('/^## (?:Richiesta|Request)$/m', $dati, $m, PREG_OFFSET_CAPTURE)) $dati = substr($dati, 0, $m[0][1]);
    $su = strtoupper($dati);
    $presi = $out = [];
    $segna = function (int $i, int $l, string $grado, string $motivo) use (&$presi, &$out) {
        foreach ($presi as [$a, $b]) if ($i < $b && $i + $l > $a) return;
        $presi[] = [$i, $i + $l];
        if ($grado !== '') $out[] = [$i, $l, $grado, $motivo];
    };
    $trova = function (string $re) use ($risposta): array {
        preg_match_all($re, $risposta, $m, PREG_OFFSET_CAPTURE);
        return $m[1] ?? [];
    };
    $c = fn(string $x) => (bool)preg_match('/(?<![A-Z0-9])' . preg_quote(strtoupper($x), '/') . '(?![A-Z0-9])/', $su);

    // le frasi che nominano dei velivoli in tabella, o la data e l'ora di un volo: i loro valori
    // devono stare su quelle righe
    $frasi = [];
    preg_match_all('/(?:[^.;!?\n]|[.;!?](?!\s))+/', $risposta, $m, PREG_OFFSET_CAPTURE);
    foreach ($m[0] as [$f, $i]) {
        preg_match_all('/(?<![\w-])[0-9A-F]{6}(?![\w-])/i', $f, $h);
        $righe = '';
        preg_match_all('/(?<!\d)\d{2}\/\d{2}\/\d{4} \d{2}:\d{2}(?!\d)/', $f, $o);
        foreach (array_map(fn($x) => preg_quote($x, '/'), array_unique([...array_map('strtoupper', $h[0]), ...$o[0]])) as $x) {
            if (!preg_match('/^\|.*(?<![A-Z0-9])' . $x . '(?![A-Z0-9])/m', $su)) { $righe = ''; break; }
            preg_match_all('/^.*(?<![A-Z0-9])' . $x . '(?![A-Z0-9]).*$/m', $su, $q);
            $righe .= implode("\n", $q[0]) . "\n";
        }
        if ($righe !== '') $frasi[] = [$i, $i + strlen($f), $righe, ia_numeri($righe)];
    }
    $altrove = function (int $i, string $x, bool $numero = false) use ($frasi): bool {
        foreach ($frasi as [$a, $b, $righe, $n]) {
            if ($i >= $a && $i < $b) return $numero ? !isset($n[$x]) && !isset($n[ia_numero($x)]) : !preg_match('/(?<![A-Z0-9])' . preg_quote(strtoupper($x), '/') . '(?![A-Z0-9])/', $righe);
        }
        return false;
    };
    $sposta = fn(bool $ok, bool $fuori, string $grado, string $motivo) => !$ok ? [$grado, $motivo] : ($fuori ? ['dubbio', t('c\'è nei dati, ma non sulla riga di cui parla la frase')] : ['', '']);

    // codici hex: fra backtick, o sei cifre esadecimali con almeno una lettera e una cifra
    foreach ([...$trova('/`([0-9A-Fa-f]{6})`/'), ...$trova('/(?<![\w-])((?=[0-9A-Fa-f]*[A-Fa-f])(?=[0-9A-Fa-f]*\d)[0-9A-Fa-f]{6})(?![\w-])/')] as [$x, $i]) {
        $segna($i, strlen($x), $c($x) ? '' : 'errore', t('codice che nei dati non c\'è'));
    }
    foreach ($trova('/(?<!\d)([0-2]?\d:[0-5]\d)(?!\d)/') as [$x, $i]) {
        $ok = str_contains($dati, str_pad($x, 5, '0', STR_PAD_LEFT)) || $c($x);
        // «fra le 9:00 e le 12:00» chiude un'ora: vale se l'ora prima c'e' nella tabella
        if (!$ok && str_ends_with($x, ':00')) $ok = str_contains($dati, sprintf('%02d:59', ((int)$x + 23) % 24));
        $segna($i, strlen($x), ...$sposta($ok, $altrove($i, str_pad($x, 5, '0', STR_PAD_LEFT)), 'errore', t('orario che nei dati non c\'è')));
    }
    // nominativi, marche e modelli: lettere maiuscole e cifre insieme
    foreach ($trova('/(?<![\w-])((?=[A-Z0-9-]*[A-Z])(?=[A-Z0-9-]*\d)[A-Z0-9][A-Z0-9-]{2,9})(?![\w-])/') as [$x, $i]) {
        if ($x === 'ADS-B') continue;
        $segna($i, strlen($x), ...$sposta($c($x), $altrove($i, $x), 'errore', t('sigla che nei dati non c\'è')));
    }
    // aeroporti: quattro lettere non bastano a riconoscerne uno inventato, ma uno fuori riga si'
    foreach ($trova('/(?<![\w-])([A-Z]{4})(?![\w-])/') as [$x, $i]) {
        if ($x !== 'ICAO' && $c($x) && $altrove($i, $x)) $segna($i, 4, 'dubbio', t('c\'è nei dati, ma non sulla riga di cui parla la frase'));
    }
    $numeri = ia_numeri($dati);
    foreach ($trova('/(?<![\w.,:\/-])(\d+(?:[.,  ]\d{3})*(?:[.,]\d+)?)(?![\w:\/])/u') as [$x, $i]) {
        // l'elenco numerato «1. » e i numeri piccoli scritti per contare non dicono niente
        if (preg_match('/(?:^|\n)\s*$/', substr($risposta, 0, $i)) && preg_match('/^\d+[.)]/', substr($risposta, $i, 4))) continue;
        // solo le misure si legano a una riga: «uno dei 111 velivoli» parla d'altro
        $misura = (bool)preg_match('/^\s*(?:min|NM|ft|kt|contatt|volt|passagg|presenz|contacts?|times|minutes)/iu', substr($risposta, $i + strlen($x), 14));
        $segna($i, strlen($x), ...$sposta(isset($numeri[$x]) || isset($numeri[ia_numero($x)]), $misura && $altrove($i, $x, true), 'dubbio', t('numero che nei dati non c\'è: calcolato o inventato')));
    }
    $parole = 'tattic\w*|strategic\w*|segret\w*|clandestin\w*|spionag\w*|intelligence|ricognizion\w*|sorveglianz\w*|addestra\w*|esercitazion\w*|mission\w*|operativ\w*|prolungat\w*|sospett\w*|probabilmente|sugger\w*|ottimizz\w*|elud\w*|coordinat\w*|copertura|indica(?:ndo|no) (?:una|un)|conferma\w*|scopo|intent\w*'
        . '|tactical\w*|secret\w*|covert\w*|espionage|surveillance|reconnaissance|training|exercise\w*|operational\w*|prolonged|suspicious\w*|probably|suggest\w*|confirm\w*|purpose';
    foreach ($trova("/(?<!\\w)($parole)(?!\\w)/iu") as [$x, $i]) {
        if (mb_stripos($dati, $x) === false) $segna($i, strlen($x), 'dubbio', t('interpretazione: nei dati questa parola non c\'è'));
    }
    usort($out, fn($a, $b) => $a[0] <=> $b[0]);
    return $out;
}

/** La risposta in HTML: segnalazioni evidenziate, titoli, grassetto e codici; il resto e' testo semplice. */
function ia_evidenzia(string $risposta, array $segnalazioni): string {
    $h = fn(string $s) => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE);
    $o = '';
    $p = 0;
    foreach ($segnalazioni as [$i, $l, $grado, $motivo]) {
        $o .= $h(substr($risposta, $p, $i - $p)) . '<mark class="ia-' . $h($grado) . '" title="' . $h($motivo) . '">' . $h(substr($risposta, $i, $l)) . '</mark>';
        $p = $i + $l;
    }
    $o .= $h(substr($risposta, $p));
    return preg_replace(['/^#{1,4} +(.+)$/m', '/\*\*([^*\n]+)\*\*/', '/`([^`\n]+)`/'], ['<strong class="ia-titolo">$1</strong>', '<strong>$1</strong>', '<code>$1</code>'], $o) ?? $o;
}
