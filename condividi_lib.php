<?php
/**
 * Condividere la scheda di un contatto: il testo, il link con l'anteprima per X e
 * Telegram (condividi.php) e l'immagine con la cartina di «Dove ha volato»
 * (condividi_immagine.php).
 *
 * I link condivisi non hanno parametri ma un percorso: condividi.php/it/30/4d03c2.
 * Cosi' le regole contro gli scraper (che fermano le pagine con parametri senza il
 * cookie del browser) non fermano i lettori di anteprime di X e Telegram, e
 * robots.txt, che esclude le pagine con «?», non li tiene fuori.
 *
 * Mai nell'immagine la foto reale dell'esemplare: arriva da Planespotters.net o
 * Airport-Data.com, che vietano di copiarla. Va nel testo, come link con il nome
 * del fotografo.
 */
require_once __DIR__ . '/percorsi.php';
require_once __DIR__ . '/geo_lib.php';
require_once __DIR__ . '/watchlist_lib.php';

const CONDIVIDI_PERIODI = [1, 7, 30, 365, 0];     // giorni di «Dove ha volato»; 0 = sempre
const TRACCIA_MAX_PUNTI_RISPOSTA = 6000;

/** Aggiunge i punti fitti [t, lat, lon, alt, gs, prua] di un volo. */
function aggiungi_fitti(array &$punti, $lista, int $fromTs): void {
    if (!is_array($lista)) return;
    foreach ($lista as $p) {
        if (!is_array($p) || count($p) < 3 || $p[0] < $fromTs) continue;
        $punti[(int)$p[0]] = [
            'first_seen_utc' => gmdate('Y-m-d H:i:s', (int)$p[0]) . ' UTC',
            'lat' => $p[1], 'lon' => $p[2], 'alt_ft' => $p[3] ?? null, 'gs_kt' => $p[4] ?? null,
            'track' => $p[5] ?? null, 't' => (int)$p[0], 'fitta' => 1,
        ];
    }
}

/**
 * La traccia di un hex da $fromTs in poi, in ordine di tempo (epoch => punto).
 * Tre fonti, fuse: events.db (una posizione per registrazione, tutto lo storico),
 * tracce.db (le tracce fitte dei voli finiti), tracce-vive.json in RAM (il volo
 * in corso e quelli non ancora scaricati). A parita' di istante vince la fitta.
 */
function traccia_punti(SQLite3 $db, string $hex, int $fromTs = 0, ?string $cs = null): array {
    // $cs: per un indirizzo condiviso (000001...), le sole posizioni di quel nominativo ('' = di chi non ne trasmette)
    $punti = [];
    $where = 'hex = :hex';
    $params = [':hex' => $hex];
    if ($cs !== null) {
        $where .= $cs === '' ? " AND coalesce(callsign, '') = :cs" : ' AND callsign = :cs';
        $params[':cs'] = $cs;
    }
    if ($fromTs > 0) {
        $where .= ' AND first_seen_utc >= :from';
        $params[':from'] = gmdate('Y-m-d H:i:s', $fromTs) . ' UTC';
    }
    // Le 3000 posizioni PIÙ RECENTI: con ORDER BY ASC LIMIT 3000 un periodo lungo
    // mostrava solo l'inizio della traccia.
    $colPrua = colonna_disponibile($db, 'events', 'track') ? 'track' : 'NULL';
    $stmt = $db->prepare("SELECT first_seen_utc, lat, lon, alt_ft, gs_kt, $colPrua AS track FROM main.events
                          WHERE $where AND lat IS NOT NULL AND lon IS NOT NULL ORDER BY first_seen_utc DESC LIMIT 3000");
    foreach ($params as $k => $v) $stmt->bindValue($k, $v);
    $res = $stmt->execute();
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
        $t = strtotime(str_replace(' UTC', '', $row['first_seen_utc']) . ' UTC') ?: 0;
        $punti[$t] = $row + ['t' => $t, 'fitta' => 0];
    }
    // Voli finiti, dal piu' recente; ci si ferma quando i punti bastano
    if (is_file(TRACKS_DB_PATH)) {
        try {
            $tdb = new SQLite3(TRACKS_DB_PATH, SQLITE3_OPEN_READONLY);
            $tdb->enableExceptions(true);
            $tdb->busyTimeout(3000);
            $st = $tdb->prepare("SELECT dati FROM tracce WHERE hex = :hex AND fine >= :da ORDER BY inizio DESC LIMIT 400");
            $st->bindValue(':hex', $hex);
            $st->bindValue(':da', $fromTs, SQLITE3_INTEGER);
            $r = $st->execute();
            // un indirizzo condiviso: solo i voli in cui quel nominativo e' stato registrato
            $tempi = $cs !== null ? array_keys($punti) : null;
            while (($row = $r->fetchArray(SQLITE3_ASSOC)) && count($punti) < TRACCIA_MAX_PUNTI_RISPOSTA) {
                $json = @gzuncompress($row['dati']);
                if ($json === false) continue;
                $p = json_decode($json, true);
                if ($tempi !== null) {
                    if (!is_array($p) || !$p) continue;
                    [$i, $f] = [(int)$p[0][0], (int)end($p)[0]];
                    if (!array_filter($tempi, fn($t) => $t >= $i - 900 && $t <= $f + 900)) continue;
                }
                aggiungi_fitti($punti, $p, $fromTs);
            }
            $tdb->close();
        } catch (Exception $e) {
            error_log('traccia_punti, tracce.db: ' . $e->getMessage());   // si prosegue con il resto
        }
    }
    $vive = is_file(TRACCE_VIVE_PATH) ? json_decode((string)@file_get_contents(TRACCE_VIVE_PATH), true) : null;
    if (is_array($vive)) {
        if ($cs === null || trim((string)($vive['voli'][$hex]['cs'] ?? '')) === $cs) aggiungi_fitti($punti, $vive['voli'][$hex]['p'] ?? null, $fromTs);
        foreach (($vive['chiuse'] ?? []) as $c) {
            if (($c['hex'] ?? '') === $hex && ($cs === null || trim((string)($c['cs'] ?? '')) === $cs)) aggiungi_fitti($punti, $c['p'] ?? null, $fromTs);
        }
    }
    ksort($punti);
    if (count($punti) > TRACCIA_MAX_PUNTI_RISPOSTA) $punti = array_slice($punti, -TRACCIA_MAX_PUNTI_RISPOSTA, null, true);
    return $punti;
}

/** Dal percorso «/it/30/4d03c2» (o «…/4d03c2.png»): [lingua, giorni, hex], o null. */
function condividi_percorso(): ?array {
    // «/it/30/4d03c2», e per un indirizzo condiviso anche il nominativo: «/it/30/000001/iei1576»
    $p = (string)($_SERVER['PATH_INFO'] ?? '');
    if (!preg_match('#^/(it|en)/(\d{1,3})/([0-9a-f]{6})(?:/([a-z0-9]{2,8}))?(?:\.png)?$#', strtolower($p), $m)) return null;
    $g = (int)$m[2];
    $cs = hex_condiviso($m[3]) && !empty($m[4]) ? nominativo_valido($m[4]) : null;
    return in_array($g, CONDIVIDI_PERIODI, true) ? [$m[1], $g, $m[3], $cs] : null;
}

/** L'indirizzo assoluto della cartella di MilAir (http(s)://host/milair_ita/). */
function condividi_base(): string {
    return base_pubblica();
}

function condividi_link(string $lingua, int $giorni, string $hex, ?string $cs = null): string {
    return condividi_base() . "condividi.php/$lingua/$giorni/$hex" . ($cs ? '/' . strtolower($cs) : '');
}
function condividi_link_immagine(string $lingua, int $giorni, string $hex, ?string $cs = null): string {
    return condividi_base() . "condividi_immagine.php/$lingua/$giorni/$hex" . ($cs ? '/' . strtolower($cs) : '') . '.png';
}

/** Il nome di un periodo, nella lingua della pagina. */
function condividi_periodo(int $g): string {
    return [1 => t('ultime 24 ore'), 7 => t('ultimi 7 giorni'), 30 => t('ultimi 30 giorni'), 365 => t('ultimo anno'), 0 => t('da sempre')][$g] ?? '';
}

/**
 * Tutto quello che si condivide di un contatto, con le stesse regole della scheda
 * (correzioni manuali, nazionalita', operatore dedotto, watchlist). null se l'hex
 * non e' in archivio.
 */
function condividi_contatto(SQLite3 $db, string $hex, ?string $cs = null): ?array {
    $colI = interesse_disponibile($db) ? 'a.interest' : 'NULL';
    $st = $db->prepare("SELECT a.*, $colI AS interest, r.rarity FROM main.aircraft a LEFT JOIN rarity_cache r ON r.hex = a.hex WHERE a.hex = :h");
    $st->bindValue(':h', $hex);
    $a = $st->execute()->fetchArray(SQLITE3_ASSOC);
    if (!$a) return null;
    $cs = hex_condiviso($hex) ? nominativo_valido($cs) : null;
    if ($cs !== null) {
        // Indirizzo condiviso: il velivolo e' il nominativo. Dati, giorni e posizione sono
        // i suoi soli; rarita' e correzioni manuali dell'indirizzo non gli appartengono.
        $colIe = colonna_disponibile($db, 'events', 'interest') ? 'interest' : 'NULL AS interest';
        $st = $db->prepare("SELECT reg, model_t, lat, lon, squawk, $colIe FROM main.events WHERE hex = :h AND callsign = :c ORDER BY first_seen_utc DESC LIMIT 1");
        $st->bindValue(':h', $hex);
        $st->bindValue(':c', $cs);
        $u = $st->execute()->fetchArray(SQLITE3_ASSOC);
        if (!$u) return null;
        $st = $db->prepare("SELECT MIN(first_seen_utc) AS primo, MAX(first_seen_utc) AS ultimo, COUNT(DISTINCT substr(first_seen_utc, 1, 10)) AS giorni
                            FROM main.events WHERE hex = :h AND callsign = :c");
        $st->bindValue(':h', $hex);
        $st->bindValue(':c', $cs);
        $g = $st->execute()->fetchArray(SQLITE3_ASSOC);
        $a = array_merge($a, $u, ['callsign' => $cs, 'first_seen_utc' => $g['primo'], 'last_seen_utc' => $g['ultimo'],
                                  'seen_count' => (int)$g['giorni'], 'rarity' => null]);
    }
    $st = $cs !== null ? false : @$db->prepare("SELECT reg, callsign, model_t FROM manual_overrides WHERE hex = :h");
    if ($st) {
        $st->bindValue(':h', $hex);
        $o = $st->execute()->fetchArray(SQLITE3_ASSOC) ?: [];
        $n = (int)$db->querySingle("SELECT COUNT(*) FROM main.aircraft_identity WHERE hex = '" . SQLite3::escapeString($hex) . "'");
        foreach (['reg', 'callsign', 'model_t'] as $f) if (!empty($o[$f]) && ($f !== 'callsign' || empty($a['callsign']) || $n <= 1)) $a[$f] = $o[$f];
    }
    $paese = getCountryCode($a['hex'], $a['reg'], $a['callsign'], loadCountryRules($db));
    $nomePaese = $paese;
    if (class_exists('Locale') && preg_match('/^[A-Z]{2}$/', $paese) && $paese !== 'ZZ') {
        $n = Locale::getDisplayRegion('-' . $paese, milair_lingua());
        if ($n && $n !== $paese) $nomePaese = $n;
    }
    [$operatore, $origine] = resolveOperator($a['hex'], $a['callsign'] ?? '', $a['reg'] ?? '', $a['model_t'] ?? '', $r = loadOperatorRules($db), loadOperatorHistory($db, $r, $a['hex']));
    $lista = $a['interest'] ?: null;
    $stile = $lista ? watchlist_stile(watchlist_stili($db), $lista) : null;
    $militare = !$lista;
    if (!$lista && ($w = watchlist_di(watchlist_mappa($db), $cs !== null ? '' : $hex, $a['reg']))) { $lista = $w['lista']; $stile = ['colore' => $w['colore'], 'fascia' => $w['fascia']]; }
    $colore = $stile['colore'] ?? null;
    $st = $db->prepare("WITH " . sql_cte_velocita() . " SELECT COUNT(*) AS n, MAX(CASE WHEN typeof(e.alt_ft) IN ('integer','real') THEN e.alt_ft END) AS alt,
                               MAX(CASE WHEN " . sql_velocita_credibile('e.gs_kt', 'e.category') . " THEN e.gs_kt END) AS gs
                        FROM main.events e LEFT JOIN vm ON vm.model_t = e.model_t
                        WHERE e.hex = :h" . ($cs !== null ? ' AND e.callsign = :c' : ''));
    $st->bindValue(':h', $hex);
    if ($cs !== null) $st->bindValue(':c', $cs);
    $tot = $st->execute()->fetchArray(SQLITE3_ASSOC) ?: [];
    $nome = trim((string)($a['callsign'] ?? '')) ?: (trim((string)($a['reg'] ?? '')) ?: strtoupper($hex));
    return [
        'hex' => $hex, 'nome' => $nome, 'callsign' => (string)$a['callsign'], 'reg' => (string)$a['reg'], 'modello' => (string)$a['model_t'],
        'paese' => $paese, 'paese_nome' => $nomePaese, 'bandiera' => countryToEmoji($paese),
        'operatore' => $operatore, 'operatore_dedotto' => (bool)$origine, 'rarita' => $a['rarity'] ?: 'Common',
        'lista' => $lista, 'lista_nome' => $lista ? watchlist_etichetta($lista) : null, 'lista_colore' => $colore, 'lista_fascia' => $stile['fascia'] ?? WATCHLIST_FASCIA,
        'lista_perche' => $lista ? watchlist_perche($lista) : '', 'militare' => $militare,
        'primo' => condividi_epoch($a['first_seen_utc']), 'ultimo' => condividi_epoch($a['last_seen_utc']),
        'giorni' => (int)($a['seen_count'] ?? 0), 'registrazioni' => (int)($tot['n'] ?? 0),
        'quota_max' => isset($tot['alt']) ? (int)$tot['alt'] : null, 'vel_max' => isset($tot['gs']) ? (int)round((float)$tot['gs']) : null,
        'lat' => $a['lat'], 'lon' => $a['lon'], 'squawk' => trim((string)($a['squawk'] ?? '')),
        'in_volo' => condividi_in_volo($hex, $cs), 'descrizione' => condividi_descrizione($db, $a),
        'nominativo' => $cs, 'condiviso' => hex_condiviso($hex),
    ];
}

/** Le sei fasce di rarita' di MilAir, dalla piu' comune (update_rarity.php). */
const RARITA_FASCE = ['Common', 'Uncommon', 'Rare', 'Epic', 'Legendary', 'Mythic'];

/** «4/6»: la posizione di una fascia di rarita' nella scala. */
function rarita_grado(string $r): string {
    $i = array_search($r, RARITA_FASCE, true);
    return ($i === false ? 1 : $i + 1) . '/' . count(RARITA_FASCE);
}

/** Cosa vuol dire la rarita', per chi non conosce MilAir. */
function rarita_spiegazione(string $r): string {
    return t('Rarità %s, fascia %s: quanto è raro nell\'archivio di MilAir, dai giorni in cui è stato visto e da quanto sono rari il suo operatore e la sua nazione.', $r, rarita_grado($r));
}

/** In volo adesso? (ultima posizione viva, che il logger tiene in RAM, di meno di 5 minuti) */
function condividi_in_volo(string $hex, ?string $cs = null): bool {
    $v = is_file(POSIZIONI_VIVE_PATH) ? json_decode((string)@file_get_contents(POSIZIONI_VIVE_PATH), true) : null;
    $p = is_array($v) ? ($v['pos'][$hex] ?? null) : null;
    if (!is_array($p) || time() - (int)$p[0] >= 300) return false;
    if ($cs === null) return true;
    // indirizzo condiviso: in volo e' il velivolo della traccia viva, se ha quel nominativo
    $t = is_file(TRACCE_VIVE_PATH) ? json_decode((string)@file_get_contents(TRACCE_VIVE_PATH), true) : null;
    return is_array($t) && ($t['voli'][$hex]['cs'] ?? null) === $cs;
}

/**
 * Cos'e' il velivolo, in una frase: la prima delle note automatiche dell'analista
 * (le regole delle note, spesso una descrizione del modello), senza «[auto]».
 * Le note sono in italiano: in inglese non si usano.
 */
function condividi_descrizione(SQLite3 $db, array $a): string {
    if (milair_en()) return '';
    $valori = ['hex' => $a['hex'], 'callsign' => $a['callsign'] ?? '', 'reg' => $a['reg'] ?? '', 'model_t' => $a['model_t'] ?? '', 'squawk' => $a['squawk'] ?? ''];
    $r = @$db->query("SELECT field, pattern, note FROM note_rules ORDER BY id");
    while ($r && ($n = $r->fetchArray(SQLITE3_ASSOC))) {
        $v = strtoupper(trim((string)($valori[$n['field']] ?? '')));
        if ($v === '' || !patternMatch($v, $n['pattern'])) continue;
        $t = trim(preg_replace('/^\[auto\]\s*|\s+/u', ' ', (string)$n['note']));
        if (mb_strlen($t) < 20) continue;                       // etichette brevi («★ AWACS NATO»), non descrizioni
        $frase = preg_split('/(?<=[.!?])\s/u', $t)[0];
        return mb_strlen($frase) > 220 ? rtrim(mb_substr($frase, 0, 219)) . '…' : $frase;
    }
    return '';
}

/**
 * Perche' il contatto interessa, in righe brevi: gruppo della watchlist, rarita',
 * schemi di volo nel periodo, volo in corso, prima apparizione recente, emergenza.
 */
function condividi_perche(SQLite3 $db, array $c, int $giorni): array {
    $out = [];
    if (!empty($c['condiviso'])) {
        $out[] = $c['nominativo']
            ? t('Indirizzo ICAO %s condiviso da più velivoli (transponder sull\'indirizzo predefinito): qui solo i dati del nominativo %s', strtoupper($c['hex']), $c['nominativo'])
            : t('Indirizzo ICAO %s condiviso da più velivoli (transponder sull\'indirizzo predefinito): i dati sommano nominativi diversi', strtoupper($c['hex']));
    }
    if ($c['lista']) $out[] = ($c['militare'] ? '◈ ' : '◆ ') . $c['lista_nome'] . ($c['lista_perche'] ? ' — ' . lcfirst_u($c['lista_perche']) : '');
    if (empty($c['condiviso']) && in_array($c['rarita'], ['Rare', 'Epic', 'Legendary', 'Mythic'], true)) {
        $out[] = $c['giorni'] === 1
            ? t('Rarità %s, fascia %s di MilAir: nell\'archivio compare in un solo giorno, il %s', $c['rarita'], rarita_grado($c['rarita']), condividi_data($c['primo'], 'd/m/Y'))
            : t('Rarità %s, fascia %s di MilAir: nell\'archivio compare in soli %d giorni dal %s', $c['rarita'], rarita_grado($c['rarita']), $c['giorni'], condividi_data($c['primo'], 'd/m/Y'));
    } elseif ($c['giorni'] >= 20) {
        $out[] = t('Presenza assidua: visto in %d giorni dal %s', $c['giorni'], condividi_data($c['primo'], 'd/m/Y'));
    }
    if ($c['primo'] > time() - 7 * 86400) $out[] = t('Visto per la prima volta il %s', condividi_data($c['primo']));
    $st = @$db->prepare("SELECT tipo, COUNT(*) AS n FROM main.schemi WHERE hex = :h AND rilevato_utc >= :da"
                        . (!empty($c['nominativo']) ? ' AND callsign = :c' : '') . " GROUP BY tipo");
    if ($st) {
        $st->bindValue(':h', $c['hex']);
        if (!empty($c['nominativo'])) $st->bindValue(':c', $c['nominativo']);
        $st->bindValue(':da', $giorni > 0 ? gmdate('Y-m-d H:i:s', time() - $giorni * 86400) . ' UTC' : '0');
        $r = $st->execute();
        $nomi = ['orbita' => [t('orbita'), t('orbite')], 'circuito' => [t('circuito'), t('circuiti')],
                 'pettine' => [t('rilievo'), t('rilievi')], 'area' => [t('ingresso in area'), t('ingressi in area')]];
        $parti = [];
        while ($r && ($s = $r->fetchArray(SQLITE3_ASSOC))) {
            $nome = $nomi[$s['tipo']] ?? [$s['tipo'], $s['tipo']];
            $parti[] = $s['n'] . ' ' . $nome[(int)$s['n'] === 1 ? 0 : 1];
        }
        if ($parti) $out[] = t('Schemi di volo riconosciuti, %s: %s', condividi_periodo($giorni), implode(', ', $parti)) . condividi_nota_schemi($db, $c, $giorni);
    }
    $emerg = ['7500' => t('Interferenza illecita (dirottamento)'), '7600' => t('Guasto radio / perdita comunicazioni'), '7700' => t('Emergenza generale')];
    if (isset($emerg[$c['squawk']])) $out[] = t('Ultimo squawk %s: %s', $c['squawk'], $emerg[$c['squawk']]);
    if ($c['in_volo']) $out[] = t('In volo adesso');
    return $out;
}

/** « (probabile volo scuola…)»: la nota degli schemi ordinari, se ce ne sono; «in parte» se non lo sono tutti. */
function condividi_nota_schemi(SQLite3 $db, array $c, int $giorni): string {
    if (!colonna_disponibile($db, 'schemi', 'nota')) return '';
    $st = $db->prepare('SELECT nota FROM main.schemi WHERE hex = :h AND rilevato_utc >= :da' . (!empty($c['nominativo']) ? ' AND callsign = :c' : ''));
    $st->bindValue(':h', $c['hex']);
    if (!empty($c['nominativo'])) $st->bindValue(':c', $c['nominativo']);
    $st->bindValue(':da', $giorni > 0 ? gmdate('Y-m-d H:i:s', time() - $giorni * 86400) . ' UTC' : '0');
    $r = $st->execute();
    $note = [];
    while ($x = $r->fetchArray(SQLITE3_NUM)) $note[] = schema_nota($x[0]);
    $con = array_unique(array_filter($note, fn($n) => $n !== ''));
    if (!$con) return '';
    return ' (' . (in_array('', $note, true) ? t('in parte') . ': ' : '') . implode('; ', $con) . ')';
}

function lcfirst_u(string $s): string {
    // una sigla resta com'e': «US registration», non «uS registration»
    if (preg_match('/^\p{Lu}\p{Lu}/u', $s)) return $s;
    return mb_strtolower(mb_substr($s, 0, 1)) . mb_substr($s, 1);
}

/** La frase d'apertura: chi e', e la sua descrizione se c'e'. */
function condividi_apertura(array $c): string {
    $chi = $c['nome'] . ($c['modello'] ? ' (' . $c['modello'] . ')' : '');
    return $c['descrizione'] !== '' ? t('Nel cielo italiano: %s. %s', $chi, $c['descrizione'])
                                    : t('Nel cielo italiano: %s, registrato da MilAir ITA.', $chi);
}

function condividi_epoch(?string $utc): int {
    return $utc ? (strtotime(str_replace(' UTC', '', $utc) . ' UTC') ?: 0) : 0;
}
function condividi_data(int $t, string $f = 'd/m/Y H:i'): string {
    return $t > 0 ? (new DateTime('@' . $t))->setTimezone(new DateTimeZone('Europe/Rome'))->format($f) : '—';
}

/**
 * Il testo da condividere, completo, per X, Telegram e gli appunti. Finisce con
 * «🔗 link» e gli hashtag: la scheda li toglie per unire le due lingue in un
 * post solo. $foto: la foto reale (ps_foto()), citata con fotografo e link, mai copiata.
 */
function condividi_testo(array $c, int $giorni, int $posizioni, string $link, ?array $foto = null, array $perche = []): string {
    $r1 = '✈️ ' . $c['nome'] . ($c['reg'] && $c['reg'] !== $c['nome'] ? ' · ' . $c['reg'] : '') . ($c['modello'] ? ' · ' . $c['modello'] : '');
    // nazione sconosciuta (ZZ): niente bandiera bianca e sigla, si dice com'e'
    $paese = $c['paese'] === 'ZZ' ? t('nazione non identificata') : trim($c['bandiera'] . ' ' . $c['paese_nome']);
    $r2 = trim($paese . ($c['operatore'] ? ' · ' . t('operatore %s', $c['operatore']) : '') . ' · ' . t('rarità %s (%s)', $c['rarita'], rarita_grado($c['rarita'])));
    $r3 = $c['lista'] ? ($c['militare'] ? '◈ ' : '◆ ') . $c['lista_nome'] : '';
    $r4 = t('Visto dal %s, ultima volta il %s', condividi_data($c['primo'], 'd/m/Y'), condividi_data($c['ultimo']))
        . ' · ' . ($c['giorni'] === 1 ? t('1 giorno') : t('%d giorni', $c['giorni']))
        . (($massimi = array_filter([$c['quota_max'] ? milair_nf($c['quota_max']) . ' ft' : '', $c['vel_max'] ? $c['vel_max'] . ' kt' : '']))
            ? ' · ' . t('max %s', implode(', ', $massimi)) : '');
    // $posizioni < 0: il numero lo mette chi usa il testo (la scheda, dopo aver disegnato la traccia)
    $r5 = t('Dove ha volato, %s: %s posizioni', condividi_periodo($giorni), $posizioni < 0 ? '%POS%' : milair_nf($posizioni));
    $tag = condividi_tag($c);
    $aperta = '📡 ' . condividi_apertura($c);
    $motivi = $perche ? t('Perché interessa:') . "\n" . implode("\n", array_map(fn($m) => '• ' . $m, $perche)) : '';
    $r6 = $foto ? '📷 ' . t('Foto: © %s, %s', $foto['fotografo'] ?: $foto['fonte'], $foto['fonte']) . ' ' . $foto['link'] : '';
    return implode("\n\n", array_filter([$aperta, $motivi])) . "\n\n"
         . implode("\n", array_filter([$r1, $r2, $perche ? '' : $r3, $r4, $r5, $r6]))
         . "\nℹ️ " . rarita_spiegazione($c['rarita'])
         . "\n🔗 " . $link . "\n" . $tag;
}

/**
 * Tutto quello che serve ai pulsanti di condivisione, nella lingua della pagina,
 * per ogni periodo: link, immagine e testo (con %LINK% e %POS%).
 */
function condividi_dati(SQLite3 $db, string $hex, ?array $foto, ?string $cs = null): array {
    $c = condividi_contatto($db, $hex, $cs);
    $cs = $c['nominativo'] ?? null;
    $lingua = milair_lingua();
    $out = ['lingua' => $lingua, 'nome' => $c['nome'] . '_' . strtoupper($hex)];
    foreach (CONDIVIDI_PERIODI as $g) {
        $out['link'][$g] = condividi_link($lingua, $g, $hex, $cs);
        $out['img'][$g] = condividi_link_immagine($lingua, $g, $hex, $cs);
        $out['periodo'][$g] = condividi_periodo($g);
        $out['testo'][$g] = condividi_testo($c, $g, -1, '%LINK%', $foto, condividi_perche($db, $c, $g));
    }
    return $out;
}

/**
 * Gli hashtag del post: quelli che gli appassionati cercano davvero, nella lingua
 * del post, piu' quelli del contesto (natura del velivolo, nazione). Per X meno,
 * perche' il post deve stare in 280 caratteri con i motivi e il link alla foto.
 */
function condividi_tag(array $c): string {
    $en = milair_en();
    // i tag militari solo per i militari: un jet privato della watchlist non e' «#AviazioneMilitare»
    $mil = !empty($c['militare']);
    $base = ['#MilAir', '#MilAirITA', '#ADSB', '#OSINT', '#AvGeek', $mil ? ($en ? '#MilitaryAviation' : '#AviazioneMilitare') : ($en ? '#Aviation' : '#Aviazione')];
    $altri = ['#PlaneSpotting', '#FlightTracking', $en ? '#Italy' : '#Italia', $mil ? ($en ? '#MilitaryAircraft' : '#AereiMilitari') : null];
    $natura = [
        'Voli di Stato' => $en ? '#StateFlight' : '#VoloDiStato', 'Intelligence e ISR' => '#ISR', 'Contractor militari' => '#DefenseContractor',
        'Opachi occidentali' => '#ISR', 'Sorveglianza frontiere' => '#Frontex', 'Frontiere USA' => '#BorderPatrol', 'Cargo sorvegliati' => '#AirCargo',
        'ONG ricognizione' => '#SeaRescue', 'Ricerca scientifica' => '#ResearchAircraft', 'Rilievi aerei' => '#AerialSurvey',
        'Jet VIP' => '#BizJet', 'Grandi patrimoni' => '#PrivateJet', 'Voli in cerchio' => null,
    ][$c['lista'] ?? ''] ?? null;
    $rari = in_array($c['rarita'], ['Epic', 'Legendary', 'Mythic'], true) ? ($en ? '#RareAircraft' : '#AereoRaro') : null;
    $tag = array_merge($base, array_filter([$natura, $rari]), array_filter($altri));
    return implode(' ', array_unique($tag));
}
