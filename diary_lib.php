<?php
require_once __DIR__ . '/geo_lib.php';
require_once __DIR__ . '/watchlist_lib.php';
// diary_lib.php - "Diario di bordo": sintesi giornaliera dei contatti.
//
// Ogni giorno (fuso Europe/Rome) ha una riga in diary_days (dentro events.db):
//   - digest_json  : aggregati DETERMINISTICI (solo SQL/PHP), sempre rigenerabili
//   - narrative_md : sintesi discorsiva OPZIONALE (assistente IA locale)
//   - published    : 0 = bozza (solo admin) / 1 = visibile nel diario pubblico
//
// La pagina è diary.php (pubblica in lettura, solo voci pubblicate). La
// rigenerazione del digest, la generazione della narrativa e la pubblicazione
// sono azioni riservate all'admin.
//
// Terza eccezione deliberata alla convenzione "nessun include condiviso" di
// questo progetto (dopo auth.php): diary.php è l'unico
// consumatore, ma tenere schema/aggregazione in un solo posto evita che
// un domani si debba ritoccare la stessa logica in più file.

const DIARY_LIST_MAX = 60; // voci per pagina nella lista del diario

/** true se $d è una data valida "YYYY-MM-DD". */
function diary_valid_day(?string $d): bool {
    if (!is_string($d) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
        return false;
    }
    $t = DateTime::createFromFormat('!Y-m-d', $d);
    return $t && $t->format('Y-m-d') === $d;
}

/** "Oggi" nel fuso Europe/Rome (YYYY-MM-DD). */
function diary_today(): string {
    return (new DateTime('now', new DateTimeZone('Europe/Rome')))->format('Y-m-d');
}

/**
 * [inizio, fine) del giorno locale $day come stringhe "Y-m-d H:i:s UTC" —
 * stesso formato esatto con cui first_seen_utc è memorizzato in events.db,
 * necessario perché il confronto è testuale (colonna TEXT), non temporale.
 */
function diary_day_bounds_utc(string $day): array {
    $rome = new DateTimeZone('Europe/Rome');
    $utc  = new DateTimeZone('UTC');
    $a = (new DateTime($day . ' 00:00:00', $rome))->setTimezone($utc);
    $b = (new DateTime($day . ' 00:00:00', $rome))->modify('+1 day')->setTimezone($utc);
    return [$a->format('Y-m-d H:i:s') . ' UTC', $b->format('Y-m-d H:i:s') . ' UTC'];
}

function diary_ensure_schema(SQLite3 $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS diary_days (
        day                    TEXT PRIMARY KEY,
        digest_json            TEXT NOT NULL,
        digest_generated_at    TEXT NOT NULL,
        event_count            INTEGER NOT NULL DEFAULT 0,
        narrative_md           TEXT,
        narrative_model        TEXT,
        narrative_generated_at TEXT,
        published              INTEGER NOT NULL DEFAULT 0,
        published_at           TEXT,
        updated_at             TEXT
    )");
}

/** Riga di diary_days per $day, o null. */
function diary_get(SQLite3 $db, string $day): ?array {
    diary_ensure_schema($db);
    $s = $db->prepare("SELECT * FROM diary_days WHERE day = ?");
    $s->bindValue(1, $day, SQLITE3_TEXT);
    $r = $s->execute()->fetchArray(SQLITE3_ASSOC);
    return $r ?: null;
}
/**
 * Aggregati deterministici del giorno. Sola lettura di events/rarity_cache.
 * Operatore e nazionalità non sono colonne del database: si
 * ricalcolano riga per riga con le funzioni sopra (stesso approccio già
 * usato in stats.php). Gli hex sono inclusi così la pagina (e la narrativa
 * IA) possono linkare a index.php?hex=... (non esiste un permalink per
 * singolo avvistamento in questo progetto).
 */
/**
 * Il riassunto di un giorno, o di $giorni giorni a partire da $day (il riepilogo
 * settimanale del canale Telegram): stessi conteggi, una finestra piu' lunga.
 * Attenzione: lascia la connessione ristretta ai militari (ambito_contatti), quindi
 * per un secondo riassunto serve una connessione nuova.
 */
function diary_build_digest(SQLite3 $db, string $day, int $giorni = 1): array {
    [$a] = diary_day_bounds_utc($day);
    [, $b] = diary_day_bounds_utc((new DateTime($day, new DateTimeZone('Europe/Rome')))->modify('+' . (max(1, $giorni) - 1) . ' days')->format('Y-m-d'));

    // Il diario racconta il traffico militare: gli aggregati qui sotto contano
    // solo quello. I voli d'interesse (non militari seguiti per scelta) hanno
    // una sezione a parte, calcolata prima di restringere l'ambito.
    $interesse = diary_interesse($db, $a, $b);
    $schemi = diary_schemi($db, $a, $b);
    $inWatchlist = diary_watchlist($db, $a, $b);
    ambito_contatti($db, 'mil');

    // Regole personalizzate di nazionalità (stessa fonte di index.php/stats.php)
    $customRules = loadCountryRules($db); // geo_lib.php: unica fonte, ordine = precedenza
    $operatorRules = loadOperatorRules($db);   // operatore come in tabella: nominativo, regola o storico
    $operatorHistory = loadOperatorHistory($db, $operatorRules);

    $stmt = $db->prepare("SELECT hex, callsign, reg, model_t, squawk, first_seen_utc
                           FROM events WHERE first_seen_utc >= ? AND first_seen_utc < ?
                           ORDER BY first_seen_utc");
    $stmt->bindValue(1, $a, SQLITE3_TEXT);
    $stmt->bindValue(2, $b, SQLITE3_TEXT);
    $res = $stmt->execute();

    $total = 0;
    $byHour = array_fill(0, 24, 0);
    $byOperator = [];
    $byCountry = [];
    $byModel = [];
    $hexCounts = [];   // velivolo (hex, o hex/nominativo su un indirizzo condiviso) => n. avvistamenti nel giorno
    $hexInfo = [];     // velivolo => ultima callsign/reg/model_t/operator/country NON vuote viste
    $dayCallsigns = []; // callsign => n. avvistamenti nel giorno (tutti, non solo l'ultimo per hex)
    $rome = new DateTimeZone('Europe/Rome');
    $emergencies = [];
    $squawkLabels = [
        '7500' => 'Interferenza illecita (dirottamento)',
        '7600' => 'Guasto radio / perdita comunicazioni',
        '7700' => 'Emergenza generale',
    ];

    while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
        $total++;
        // Ora italiana, come il giorno del diario (prima l'ora UTC: le 00-01 italiane
        // finivano sotto le 22-23 e l'istogramma era sfasato di 1-2 ore).
        $ts = strtotime($row['first_seen_utc']);
        $localTime = $ts !== false ? (new DateTime('@' . $ts))->setTimezone($rome) : null;
        if ($localTime) {
            $byHour[(int) $localTime->format('G')]++;
        }

        [$op] = resolveOperator($row['hex'], $row['callsign'], $row['reg'], $row['model_t'], $operatorRules, $operatorHistory);
        $cc = getCountryCode($row['hex'], $row['reg'], $row['callsign'], $customRules);

        if ($op !== null) {
            $byOperator[$op] = ($byOperator[$op] ?? 0) + 1;
        }
        $byCountry[$cc] = ($byCountry[$cc] ?? 0) + 1;
        if (!empty($row['model_t'])) {
            $byModel[$row['model_t']] = ($byModel[$row['model_t']] ?? 0) + 1;
        }

        $hex = $row['hex'];
        $chi = chiave_velivolo($hex, $row['callsign']);      // prima 000001 era un velivolo solo: «IAM0907 ×18» erano otto
        $hexCounts[$chi] = ($hexCounts[$chi] ?? 0) + 1;
        // Un campo vuoto nell'ultimo avvistamento non cancella quanto visto prima
        // (prima bastava un ultimo evento senza callsign per perdere il nominativo).
        $prev = $hexInfo[$chi] ?? [];
        $hexInfo[$chi] = [
            'hex' => $hex,
            'callsign' => !empty($row['callsign']) ? $row['callsign'] : ($prev['callsign'] ?? $row['callsign']),
            'reg' => !empty($row['reg']) ? $row['reg'] : ($prev['reg'] ?? $row['reg']),
            'model_t' => !empty($row['model_t']) ? $row['model_t'] : ($prev['model_t'] ?? $row['model_t']),
            'operator' => $op ?? ($prev['operator'] ?? null),
            'country' => ($cc !== 'ZZ' || empty($prev['country'])) ? $cc : $prev['country'],
        ];
        if (!empty($row['callsign'])) {
            $dayCallsigns[$row['callsign']] = ($dayCallsigns[$row['callsign']] ?? 0) + 1;
        }

        if (in_array($row['squawk'], ['7500', '7600', '7700'], true)) {
            $emergencies[] = [
                'first_seen_utc' => $row['first_seen_utc'],
                'ora_it' => $localTime ? $localTime->format('H:i') : '',
                'hex' => $hex,
                'callsign' => $row['callsign'], 'squawk' => $row['squawk'],
                'label' => $squawkLabels[$row['squawk']] ?? '',
            ];
        }
    }

    arsort($byOperator);
    arsort($byCountry);
    arsort($byModel);

    // Mezzi ricorrenti nel giorno (stesso velivolo >= 2 volte)
    $repeatAircraft = [];
    foreach ($hexCounts as $chi => $n) {
        // senza nominativo, su un indirizzo condiviso, non si sa se e' lo stesso
        if ($n >= 2 && !str_ends_with((string)$chi, '/')) {
            $repeatAircraft[] = $hexInfo[$chi] + ['n' => $n];
        }
    }
    usort($repeatAircraft, fn($x, $y) => $y['n'] <=> $x['n']);
    $repeatAircraft = array_slice($repeatAircraft, 0, 20);

    // Contatti rari avvistati oggi (Mythic/Legendary secondo rarity_cache): non
    // esistendo un punteggio di confidenza per singolo evento, e' la rarita' a
    // dire che cosa merita attenzione.
    $rareContacts = [];
    // gli indirizzi condivisi non hanno una rarita' loro (update_rarity.php)
    $hexSuoi = array_values(array_filter(array_map('strval', array_keys($hexCounts)), fn($h) => !str_contains($h, '/')));
    if ($hexSuoi) {
        $placeholders = implode(',', array_fill(0, count($hexSuoi), '?'));
        $rStmt = $db->prepare("SELECT hex, rarity, composite_score FROM rarity_cache
                                WHERE hex IN ($placeholders) AND rarity IN ('Mythic','Legendary')");
        $i = 1;
        foreach ($hexSuoi as $hex) {
            $rStmt->bindValue($i++, $hex, SQLITE3_TEXT);
        }
        $rRes = $rStmt->execute();
        while ($r = $rRes->fetchArray(SQLITE3_ASSOC)) {
            $rareContacts[] = ($hexInfo[$r['hex']] ?? ['hex' => $r['hex']]) + [
                'rarity' => $r['rarity'], 'n' => $hexCounts[$r['hex']] ?? 1,
            ];
        }
        usort($rareContacts, fn($x, $y) => ($x['rarity'] === 'Mythic' ? 0 : 1) <=> ($y['rarity'] === 'Mythic' ? 0 : 1));
    }

    // Baseline dei 14 giorni precedenti: operatori/nazioni "nuovi", callsign ricorrenti.
    // 14 giorni di calendario italiano (non 14x24 ore da mezzanotte UTC: a cavallo
    // del cambio d'ora la finestra partiva un'ora prima o dopo la mezzanotte).
    [$pa] = diary_day_bounds_utc((new DateTime($day, $rome))->modify('-14 days')->format('Y-m-d'));
    $prevStmt = $db->prepare("SELECT callsign, reg, hex, first_seen_utc FROM events
                               WHERE first_seen_utc >= ? AND first_seen_utc < ?");
    $prevStmt->bindValue(1, $pa, SQLITE3_TEXT);
    $prevStmt->bindValue(2, $a, SQLITE3_TEXT);
    $prevRes = $prevStmt->execute();
    $prevOperators = [];
    $prevCountries = [];
    $callsignDays = []; // callsign => set di giorni distinti visti nelle 2 settimane precedenti (esclude oggi)
    while ($row = $prevRes->fetchArray(SQLITE3_ASSOC)) {
        [$op] = resolveOperator($row['hex'], $row['callsign'], $row['reg'], '', $operatorRules, $operatorHistory);
        if ($op !== null) $prevOperators[$op] = true;
        $cc = getCountryCode($row['hex'], $row['reg'], $row['callsign'], $customRules);
        if ($cc !== 'ZZ') $prevCountries[$cc] = true;
        if (!empty($row['callsign']) && ($pts = strtotime($row['first_seen_utc'])) !== false) {
            // Giorno italiano, non la data UTC della stringa.
            $callsignDays[$row['callsign']][(new DateTime('@' . $pts))->setTimezone($rome)->format('Y-m-d')] = true;
        }
    }

    $newOperators = array_values(array_diff(array_keys($byOperator), array_keys($prevOperators)));
    sort($newOperators);
    $newCountries = array_values(array_diff(array_keys(array_filter($byCountry, fn($v, $k) => $k !== 'ZZ', ARRAY_FILTER_USE_BOTH)), array_keys($prevCountries)));
    sort($newCountries);

    // Tutti i callsign visti oggi, non solo l'ultimo di ciascun hex: un mezzo che
    // cambia nominativo in giornata li ha tutti; n = avvistamenti di quel callsign.
    $recurringCallsigns = [];
    foreach ($dayCallsigns as $cs => $n) {
        $cs = (string) $cs; // chiavi numeriche ("1234") diventano int in PHP
        $days = $callsignDays[$cs] ?? [];
        $days[$day] = true; // include oggi stesso nel conteggio
        if (count($days) >= 3) {
            $recurringCallsigns[$cs] = ['callsign' => $cs, 'days' => count($days), 'n' => $n];
        }
    }
    usort($recurringCallsigns, fn($x, $y) => [$y['days'], $y['n']] <=> [$x['days'], $x['n']]);

    $toRows = function (array $assoc, string $keyName, int $limit = 12): array {
        $out = [];
        $i = 0;
        foreach ($assoc as $k => $n) {
            if ($i++ >= $limit) break;
            $out[] = [$keyName => $k, 'n' => $n];
        }
        return $out;
    };

    return [
        'day'          => $day,
        'days'         => max(1, $giorni),
        'window_utc'   => [$a, $b],
        'generated_at' => gmdate('c'),
        'totals'       => [
            'events'      => $total,
            'distinct_hex' => count($hexCounts),
            'rare'        => count($rareContacts),
            'emergencies' => count($emergencies),
            'interest'    => $interesse['distinct_hex'],
            'patterns'    => count($schemi),
        ],
        'by_hour'             => $byHour,
        'hours_tz'            => 'Europe/Rome', // i digest salvati prima di questo campo hanno ore UTC
        'by_operator'         => $toRows($byOperator, 'operator'),
        'by_country'          => $toRows($byCountry, 'country'),
        'by_model'            => $toRows($byModel, 'model_t'),
        'repeat_aircraft'     => $repeatAircraft,
        'rare_contacts'       => array_values($rareContacts),
        'emergencies'         => $emergencies,
        'new_operators'       => $newOperators,
        'new_countries'       => $newCountries,
        'recurring_callsigns' => array_values($recurringCallsigns),
        // Voli d'interesse (non militari, fuori dagli aggregati qui sopra) e
        // schemi di volo riconosciuti nel giorno: assenti nei digest piu' vecchi.
        'interest'            => $interesse,
        'patterns'            => $schemi,
        'watchlist'           => $inWatchlist,   // militari del giorno che stanno nella watchlist
    ];
}

/** I contatti militari del giorno che stanno nella watchlist, uno per riga, con il gruppo. */
function diary_watchlist(SQLite3 $db, string $a, string $b): array {
    $mappa = watchlist_mappa($db);
    if (!$mappa) return [];
    $colI = interesse_disponibile($db) ? 'interest IS NULL' : '1';
    $st = $db->prepare("SELECT hex, callsign, reg, model_t FROM main.events WHERE first_seen_utc >= ? AND first_seen_utc < ? AND $colI ORDER BY first_seen_utc");
    $st->bindValue(1, $a, SQLITE3_TEXT);
    $st->bindValue(2, $b, SQLITE3_TEXT);
    $res = $st->execute();
    // Di ogni campo il valore piu' usato nel giorno, a pari merito l'ultimo. Prima era MAX(), cioe'
    // l'ultimo in ordine alfabetico
    $voci = [];
    while ($r = $res->fetchArray(SQLITE3_ASSOC)) {
        $v = &$voci[chiave_velivolo($r['hex'], $r['callsign'])];
        $v['hex'] = $r['hex'];
        $v['n'] = ($v['n'] ?? 0) + 1;
        foreach (['callsign', 'reg', 'model_t'] as $f) if (trim((string)$r[$f]) !== '') $v['usati'][$f][$r[$f]] = [($v['usati'][$f][$r[$f]][0] ?? 0) + 1, $v['n']];
        unset($v);
    }
    uasort($voci, fn($x, $y) => $y['n'] <=> $x['n']);
    $out = [];
    foreach ($voci as $r) {
        foreach (['callsign', 'reg', 'model_t'] as $f) $r[$f] = isset($r['usati'][$f]) ? (string)array_search(max($r['usati'][$f]), $r['usati'][$f], true) : '';
        $w = watchlist_di($mappa, $r['hex'], $r['reg']);
        if ($w) $out[] = ['hex' => $r['hex'], 'callsign' => (string)$r['callsign'], 'reg' => (string)$r['reg'],
                          'model_t' => (string)$r['model_t'], 'n' => (int)$r['n'], 'list' => $w['lista'], 'color' => $w['colore']];
    }
    usort($out, fn($x, $y) => [$x['list'], $y['n']] <=> [$y['list'], $x['n']]);
    return array_slice($out, 0, 60);
}

/**
 * I voli d'interesse del giorno: quanti, per lista, e uno per uno (hex,
 * nominativo, marche, modello, lista, registrazioni, prima e ultima ora italiana).
 * `new` = visto oggi per la prima volta in assoluto. Legge main.events, quindi non
 * risente dell'ambito «solo militari» del resto del digest.
 */
function diary_interesse(SQLite3 $db, string $a, string $b): array {
    $vuoto = ['events' => 0, 'distinct_hex' => 0, 'by_list' => [], 'contacts' => []];
    if (!interesse_disponibile($db)) return $vuoto;

    $st = $db->prepare("SELECT e.hex, e.callsign, e.reg, e.model_t, e.interest, e.first_seen_utc,
                               (SELECT first_seen_utc FROM main.aircraft x WHERE x.hex = e.hex) AS primo
                        FROM main.events e
                        WHERE e.first_seen_utc >= ? AND e.first_seen_utc < ? AND e.interest IS NOT NULL
                        ORDER BY e.first_seen_utc");
    $st->bindValue(1, $a, SQLITE3_TEXT);
    $st->bindValue(2, $b, SQLITE3_TEXT);
    $res = $st->execute();

    $rome = new DateTimeZone('Europe/Rome');
    $ora = function (string $utc) use ($rome): string {
        $t = strtotime($utc);
        return $t !== false ? (new DateTime('@' . $t))->setTimezone($rome)->format('H:i') : '';
    };
    $eventi = 0;
    $voli = [];    // velivolo => riga
    $liste = [];   // lista => ['n' => registrazioni, 'hex' => [velivolo => true]]
    while ($r = $res->fetchArray(SQLITE3_ASSOC)) {
        $eventi++;
        $hex = $r['hex'];
        $lista = (string) $r['interest'];
        $liste[$lista]['n'] = ($liste[$lista]['n'] ?? 0) + 1;
        $chi = chiave_velivolo($hex, $r['callsign']);
        $liste[$lista]['hex'][$chi] = true;
        if (!isset($voli[$chi])) {
            $voli[$chi] = ['hex' => $hex, 'callsign' => '', 'reg' => '', 'model_t' => '', 'list' => $lista,
                           'n' => 0, 'first' => $ora($r['first_seen_utc']), 'last' => '',
                           'new' => $r['primo'] !== null && $r['primo'] >= $a];
        }
        $v = &$voli[$chi];
        $v['n']++;
        $v['last'] = $ora($r['first_seen_utc']);
        $v['list'] = $lista;
        foreach (['callsign', 'reg', 'model_t'] as $f) {
            if (!empty($r[$f])) $v[$f] = $r[$f];   // l'ultimo valore non vuoto
        }
        unset($v);
    }
    $perLista = [];
    foreach ($liste as $nome => $l) {
        $perLista[] = ['list' => (string) $nome, 'n' => $l['n'], 'hex' => count($l['hex'])];
    }
    usort($perLista, fn($x, $y) => $y['n'] <=> $x['n']);
    $contatti = array_values($voli);
    usort($contatti, fn($x, $y) => [$x['list'], $x['first']] <=> [$y['list'], $y['first']]);

    return ['events' => $eventi, 'distinct_hex' => count($voli), 'by_list' => $perLista,
            'contacts' => array_slice($contatti, 0, 60)];
}

/** Gli schemi di volo riconosciuti nel giorno (orbite, circuiti, ingressi nelle aree sorvegliate). */
function diary_schemi(SQLite3 $db, string $a, string $b): array {
    if (!$db->querySingle("SELECT 1 FROM main.sqlite_master WHERE type = 'table' AND name = 'schemi'")) return [];
    $st = $db->prepare("SELECT hex, callsign, tipo, zona, raggio_nm, minuti, quota_ft, interest, rilevato_utc
                        FROM main.schemi WHERE rilevato_utc >= ? AND rilevato_utc < ? ORDER BY id LIMIT 2000");   // prima 80: la settimana ne perdeva
    $st->bindValue(1, $a, SQLITE3_TEXT);
    $st->bindValue(2, $b, SQLITE3_TEXT);
    $res = $st->execute();
    $rome = new DateTimeZone('Europe/Rome');
    $out = [];
    while ($r = $res->fetchArray(SQLITE3_ASSOC)) {
        $t = strtotime($r['rilevato_utc']);
        $out[] = [
            'hex' => $r['hex'], 'callsign' => (string) ($r['callsign'] ?? ''), 'type' => $r['tipo'],
            'area' => $r['zona'], 'radius_nm' => $r['raggio_nm'] !== null ? round((float) $r['raggio_nm']) : null,
            'minutes' => $r['minuti'] !== null ? (int) $r['minuti'] : null,
            'alt_ft' => $r['quota_ft'] !== null ? (int) $r['quota_ft'] : null,
            'list' => $r['interest'],
            'time' => $t !== false ? (new DateTime('@' . $t))->setTimezone($rome)->format('H:i') : '',
        ];
    }
    return $out;
}

/** Il digest e' stato calcolato a giorno finito? */
function diary_chiuso(array $digest, string $day): bool {
    [, $fine] = diary_day_bounds_utc($day);
    return (strtotime((string)($digest['generated_at'] ?? '')) ?: 0) >= strtotime($fine);
}

/** Inserisce/aggiorna il digest del giorno (non tocca narrativa / published). */
function diary_store_digest(SQLite3 $db, string $day, array $digest): void {
    diary_ensure_schema($db);
    $now  = gmdate('Y-m-d H:i:s') . ' UTC';
    // Un giorno chiuso tiene i contatti rari di allora: rigenerarlo con la rarita' di oggi
    // riscriveva la storia (in 50 giorni su 126 i «rari» cambiavano, spesso a zero)
    $prima = json_decode((string)(diary_get($db, $day)['digest_json'] ?? ''), true);
    if (is_array($prima) && isset($prima['rare_contacts']) && diary_chiuso($prima, $day)) {
        // tranne gli indirizzi condivisi, che fino al 29/12/2026 potevano finirci come un velivolo solo
        $digest['rare_contacts'] = array_values(array_filter($prima['rare_contacts'], fn($r) => !hex_condiviso((string)($r['hex'] ?? ''))));
        $digest['totals']['rare'] = count($digest['rare_contacts']);
    }
    $json = json_encode($digest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $s = $db->prepare(
        "INSERT INTO diary_days (day, digest_json, digest_generated_at, event_count, updated_at)
         VALUES (:d, :j, :g, :n, :u)
         ON CONFLICT(day) DO UPDATE SET
            digest_json = :j, digest_generated_at = :g, event_count = :n, updated_at = :u"
    );
    $s->bindValue(':d', $day, SQLITE3_TEXT);
    $s->bindValue(':j', $json, SQLITE3_TEXT);
    $s->bindValue(':g', $now, SQLITE3_TEXT);
    $s->bindValue(':n', (int) ($digest['totals']['events'] ?? 0), SQLITE3_INTEGER);
    $s->bindValue(':u', $now, SQLITE3_TEXT);
    $s->execute();
}

/**
 * Restituisce la riga del giorno, (ri)calcolando il digest se manca, se è il
 * giorno in corso, o se $force. Da usare SOLO in contesti admin: il pubblico
 * legge esclusivamente le voci già pubblicate (diary_get).
 */
function diary_ensure_day(SQLite3 $db, string $day, bool $force = false): array {
    $row   = diary_get($db, $day);
    $stale = !$row || $force || $day >= diary_today();
    if ($stale && $day <= diary_today()) {   // mai bozze di giorni futuri
        diary_store_digest($db, $day, diary_build_digest($db, $day));
        $row = diary_get($db, $day);
    }
    return $row ?: ['day' => $day, 'digest_json' => '{}', 'published' => 0];
}

/** Righe recenti per la lista del diario. */
function diary_recent(SQLite3 $db, bool $onlyPublished, int $limit = DIARY_LIST_MAX, int $salta = 0): array {
    diary_ensure_schema($db);
    $sql = "SELECT day, event_count, published, published_at, digest_json,
                   (narrative_md IS NOT NULL AND narrative_md <> '') AS has_narrative
            FROM diary_days";
    if ($onlyPublished) {
        $sql .= " WHERE published = 1";
    }
    $sql .= " ORDER BY day DESC LIMIT " . (int) $limit . " OFFSET " . max(0, $salta);
    $out = [];
    $res = $db->query($sql);
    while ($r = $res->fetchArray(SQLITE3_ASSOC)) {
        $out[] = $r;
    }
    return $out;
}

/** Mini-renderer Markdown -> HTML per la narrativa (sottoinsieme sicuro). */
function diary_md_to_html(string $s): string {
    $s = str_replace("\r\n", "\n", trim($s));
    $s = htmlspecialchars($s, ENT_QUOTES, 'UTF-8');

    $lines = explode("\n", $s);
    $out = '';
    $in_ul = false;
    $flush_ul = function () use (&$out, &$in_ul) {
        if ($in_ul) {
            $out .= "</ul>\n";
            $in_ul = false;
        }
    };
    foreach ($lines as $ln) {
        $t = trim($ln);
        if ($t === '') {
            $flush_ul();
            continue;
        }
        if (preg_match('/^#{2,4}\s+(.*)$/', $t, $m)) {
            $flush_ul();
            $out .= '<h3>' . $m[1] . "</h3>\n";
            continue;
        }
        if (preg_match('/^[-*]\s+(.*)$/', $t, $m)) {
            if (!$in_ul) {
                $out .= "<ul>\n";
                $in_ul = true;
            }
            $out .= '<li>' . $m[1] . "</li>\n";
            continue;
        }
        $flush_ul();
        $out .= '<p>' . $t . "</p>\n";
    }
    $flush_ul();

    $out = preg_replace('/\*\*(.+?)\*\*/', '<strong>$1</strong>', $out);
    // Cita hex tra backtick markdown -> link a index.php?hex=...&(sempre)
    $out = preg_replace_callback('/`([0-9A-Fa-f]{6})`/', function ($m) {
        $hex = strtoupper($m[1]);
        return '<a href="index.php?hex=' . $hex . '"><code>' . $hex . '</code></a>';
    }, $out);
    // Altro testo tra backtick (callsign, registrazioni): solo stile codice, prima
    // restavano i backtick letterali nella pagina.
    $out = preg_replace('/`([^`<>\n]+)`/', '<code>$1</code>', $out);
    return $out;
}
