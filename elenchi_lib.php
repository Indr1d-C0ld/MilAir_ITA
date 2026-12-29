<?php
// elenchi_lib.php - Schemi di volo, basi e rotte, interferenze GPS, anomalie, avvisi e
// preferiti, senza HTML: li usano le pagine omonime e l'app Android (api.php).
require_once __DIR__ . '/percorsi.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/geo_lib.php';
require_once __DIR__ . '/basi_lib.php';
require_once __DIR__ . '/anomalie_lib.php';

const SCHEMI_MAX = 400;
const SCHEMI_PERIODI = [7, 30, 90, 0];   // giorni; 0 = sempre
const SCHEMI_TIPI = ['orbita', 'circuito', 'pettine', 'area'];
const BASI_MAX = 200;                    // voli nell'elenco
const BASI_PERIODI = [7, 30, 90, 0];     // giorni; 0 = sempre
const GPS_PERIODI = [1, 7, 30, 90];      // giorni
const GPS_MIN = 2;                       // aerei degradati nella stessa cella e ora, almeno
const GPS_QUOTA = 0.1;                   // ... e quota sugli aerei visti
const GPS_RIGHE = 100;
const ANOMALIE_PERIODI = [7, 30, 90, 0];
const ANOMALIE_RIGHE = 300;
const AVVISI_TIPI = ['watchlist', 'new_request', 'emergency_squawk', 'rare_contact', 'custom_rule', 'interest', 'pattern', 'pattern_dubbio', 'anomalia'];
const AVVISI_ORDINI = ['created_at' => 'a.created_at', 'alert_type' => 'a.alert_type', 'hex' => 'a.hex', 'is_read' => 'a.is_read'];

/** Gli schemi riconosciuti dal logger: righe (al massimo SCHEMI_MAX, con `operatore`), troppi, conta per tipo e velivoliTutti sull'intero filtro, velivoli delle righe, posti ricorrenti. */
function schemi_dati(SQLite3 $db, string $tipo, int $giorni, string $cerca): array {
    $righe = [];
    $troppi = false;
    $contaTutti = $velivoliTutti = null;
    if ($db->querySingle("SELECT name FROM sqlite_master WHERE type='table' AND name='schemi'")) {
        $dove = ['1=1'];
        $val = [];
        if ($tipo !== '') { $dove[] = 's.tipo = :tipo'; $val[':tipo'] = $tipo; }
        if ($giorni > 0) { $dove[] = 's.rilevato_utc >= :da'; $val[':da'] = gmdate('Y-m-d H:i:s', time() - $giorni * 86400); }
        if ($cerca !== '') {
            $dove[] = "(upper(s.hex) LIKE :q OR upper(coalesce(s.callsign,'')) LIKE :q OR upper(coalesce(a.reg,'')) LIKE :q OR upper(coalesce(a.model_t,'')) LIKE :q)";
            $val[':q'] = $cerca . '%';
        }
        $colNota = colonna_disponibile($db, 'schemi', 'nota') ? 's.nota' : 'NULL AS nota';
        $st = $db->prepare("SELECT s.id, s.rilevato_utc, s.hex, s.tipo, s.lat, s.lon, s.raggio_nm, s.minuti, s.quota_ft, s.zona, $colNota,
                                   s.callsign, s.interest, a.reg, a.model_t, a.callsign AS callsign_ora
                            FROM schemi s LEFT JOIN aircraft a ON a.hex = s.hex
                            WHERE " . implode(' AND ', $dove) . " ORDER BY s.id DESC LIMIT " . (SCHEMI_MAX + 1));
        foreach ($val as $k => $v) $st->bindValue($k, $v);
        $res = $st->execute();
        while ($r = $res->fetchArray(SQLITE3_ASSOC)) $righe[] = $r;
        if (count($righe) > SCHEMI_MAX) { $troppi = true; array_pop($righe); }
        // I contatori su tutti gli schemi del filtro, non sulle righe mostrate: oltre SCHEMI_MAX
        // erano parziali (con 512 schemi, 87 orbite invece di 112)
        $st = $db->prepare("SELECT s.tipo, COUNT(*) AS n, COUNT(DISTINCT s.hex) AS v FROM schemi s LEFT JOIN aircraft a ON a.hex = s.hex
                            WHERE " . implode(' AND ', $dove) . " GROUP BY s.tipo");
        foreach ($val as $k => $v) $st->bindValue($k, $v);
        $res = $st->execute();
        $contaTutti = [];
        while ($r = $res->fetchArray(SQLITE3_ASSOC)) $contaTutti[$r['tipo']] = (int)$r['n'];
        $st = $db->prepare("SELECT COUNT(DISTINCT s.hex) FROM schemi s LEFT JOIN aircraft a ON a.hex = s.hex WHERE " . implode(' AND ', $dove));
        foreach ($val as $k => $v) $st->bindValue($k, $v);
        $velivoliTutti = (int)($st->execute()->fetchArray(SQLITE3_NUM)[0] ?? 0);
    }

    $regoleOperatore = loadOperatorRules($db);
    $storicoOperatore = loadOperatorHistory($db, $regoleOperatore);
    $conta = ['orbita' => 0, 'circuito' => 0, 'pettine' => 0, 'area' => 0];
    $posti = [];
    $velivoli = [];
    foreach ($righe as &$r) {
        $conta[$r['tipo']] = ($conta[$r['tipo']] ?? 0) + 1;
        $velivoli[$r['hex']] = true;
        [$r['operatore']] = resolveOperator($r['hex'], $r['callsign'] ?: ($r['callsign_ora'] ?? ''), $r['reg'] ?? '', $r['model_t'] ?? '', $regoleOperatore, $storicoOperatore);
        if ($r['tipo'] !== 'area' && $r['lat'] !== null) {
            // posti ricorrenti: caselle di un quarto di grado, circa 15 NM
            $k = (round($r['lat'] * 4) / 4) . ',' . (round($r['lon'] * 4) / 4);
            if (!isset($posti[$k])) $posti[$k] = ['n' => 0, 'hex' => [], 'lat' => 0.0, 'lon' => 0.0];
            $posti[$k]['n']++; $posti[$k]['hex'][$r['hex']] = true; $posti[$k]['lat'] += $r['lat']; $posti[$k]['lon'] += $r['lon'];
        }
    }
    unset($r);
    if ($contaTutti !== null) $conta = array_merge(['orbita' => 0, 'circuito' => 0, 'pettine' => 0, 'area' => 0], $contaTutti);
    uasort($posti, fn($a, $b) => $b['n'] <=> $a['n']);
    $posti = array_slice(array_filter($posti, fn($p) => $p['n'] >= 2), 0, 6, true);
    return compact('righe', 'troppi', 'conta', 'velivoliTutti', 'velivoli', 'posti');
}

/** Basi, rotte e ultimi voli dedotti dalle tracce. $tipo: mil, int o tutti; $base: un codice ICAO o ''. */
function basi_dati(int $giorni, string $tipo, string $base): array {
    $basi = $rotte = $voli = [];
    $tot = ['n' => 0, 'da' => 0, 'a' => 0, 'loc' => 0, 'hex' => 0];
    if (is_file(TRACKS_DB_PATH)) {
        $db = new SQLite3(EVENTS_DB_PATH, SQLITE3_OPEN_READONLY);
        $tdb = new SQLite3(TRACKS_DB_PATH, SQLITE3_OPEN_READONLY);
        // un archivio occupato e' un errore, non «nessun volo»: la risposta vuota restava anche in cache
        foreach ([$db, $tdb] as $x) { $x->enableExceptions(true); $x->busyTimeout(5000); }
        if (voli_disponibili($tdb)) {
            $dove = 'volato = 1' . ($giorni ? ' AND fine >= ' . (time() - $giorni * 86400) : '')
                . ($tipo === 'mil' ? ' AND interest IS NULL' : ($tipo === 'int' ? ' AND interest IS NOT NULL' : ''));
            $righe = function (string $sql) use ($tdb, $base): array {
                $st = $tdb->prepare($sql);
                if (str_contains($sql, ':b')) $st->bindValue(':b', $base);
                $res = $st->execute();
                $out = [];
                while ($r = $res->fetchArray(SQLITE3_ASSOC)) $out[] = $r;
                return $out;
            };
            $qui = $base !== '' ? ' AND (da = :b OR a = :b)' : '';
            $tot = $righe("SELECT COUNT(*) AS n, COUNT(da) AS da, COUNT(a) AS a, COALESCE(SUM(da = a), 0) AS loc, COUNT(DISTINCT hex) AS hex FROM voli WHERE $dove$qui")[0];
            $basi = $righe("SELECT ap, SUM(p) AS partenze, SUM(q) AS arrivi, COUNT(DISTINCT hex) AS velivoli, SUM(certo) AS certi FROM (
                                SELECT da AS ap, 1 AS p, 0 AS q, hex, da_certo AS certo FROM voli WHERE da IS NOT NULL AND $dove$qui
                                UNION ALL SELECT a, 0, 1, hex, a_certo FROM voli WHERE a IS NOT NULL AND $dove$qui)
                            GROUP BY ap ORDER BY COUNT(*) DESC, ap");
            $rotte = $righe("SELECT da, a, COUNT(*) AS n, COUNT(DISTINCT hex) AS velivoli, SUM(da_certo AND a_certo) AS certi FROM voli
                             WHERE da IS NOT NULL AND a IS NOT NULL AND da != a AND $dove$qui GROUP BY da, a ORDER BY n DESC, da, a");
            $voli = $righe("SELECT * FROM voli WHERE $dove" . ($base !== '' ? $qui : ' AND (da IS NOT NULL OR a IS NOT NULL)') . ' ORDER BY fine DESC LIMIT ' . (BASI_MAX + 1));
        }
        vista_corretta($db, 'aircraft');     // con le correzioni manuali
        $sa = $db->prepare('SELECT reg, model_t, callsign FROM aircraft WHERE hex = :h');
        // il nominativo di quel volo, non l'ultimo usato dal velivolo
        $sc = $db->prepare("SELECT callsign FROM main.events WHERE hex = :h AND first_seen_utc BETWEEN :i AND :f AND callsign != '' ORDER BY first_seen_utc LIMIT 1");
        foreach ($voli as &$v) {
            $sa->bindValue(':h', $v['hex']);
            $v += $sa->execute()->fetchArray(SQLITE3_ASSOC) ?: ['reg' => null, 'model_t' => null, 'callsign' => null];
            $sc->bindValue(':h', $v['hex']);
            $sc->bindValue(':i', gmdate('Y-m-d H:i:s', $v['inizio'] - 120) . ' UTC');
            $sc->bindValue(':f', gmdate('Y-m-d H:i:s', $v['fine'] + 60) . ' UTC');
            $v['cs'] = $sc->execute()->fetchArray(SQLITE3_NUM)[0] ?? null;
        }
        unset($v);
    }
    $troppi = count($voli) > BASI_MAX;
    if ($troppi) array_pop($voli);
    return compact('tot', 'basi', 'rotte', 'voli', 'troppi');
}

/** Dove e quando piu' aerei insieme perdono precisione: celle [lat, lon, aerei, scarsi, persi, livello] ed episodi per ora. */
function gps_dati(int $giorni): array {
    $tot = ['ore' => 0, 'passaggi' => 0, 'scarsi' => 0, 'dal' => null];
    $celle = $episodi = [];
    if (is_file(TRACKS_DB_PATH)) {
        $db = new SQLite3(TRACKS_DB_PATH, SQLITE3_OPEN_READONLY);
        $db->enableExceptions(true);
        $db->busyTimeout(5000);
        if ($db->querySingle("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'gps'")) {
            $da = intdiv(time(), 3600) - $giorni * 24;
            // probabile: almeno due l'hanno persa li'; da valutare: degradati, ma arrivati cosi' da altrove
            $forte = 'scarsi >= ' . GPS_MIN . ' AND scarsi >= ' . GPS_QUOTA . ' * aerei';
            $livello = "CASE WHEN $forte AND persi >= " . GPS_MIN . " THEN 2 WHEN $forte THEN 1 ELSE 0 END";
            $tot = $db->querySingle("SELECT COUNT(DISTINCT ora) AS ore, COALESCE(SUM(aerei), 0) AS passaggi, COALESCE(SUM(scarsi), 0) AS scarsi,
                                            (SELECT MIN(ora) FROM gps) AS dal FROM gps WHERE ora >= $da", true) ?: $tot;
            $r = $db->query("SELECT lat, lon, SUM(aerei) AS aerei, SUM(scarsi) AS scarsi, SUM(persi) AS persi, MAX($livello) AS livello FROM gps WHERE ora >= $da GROUP BY lat, lon");
            while ($x = $r->fetchArray(SQLITE3_NUM)) $celle[] = $x;
            $r = $db->query("SELECT *, $livello AS livello FROM gps WHERE ora >= $da AND $forte ORDER BY ora DESC, persi DESC, scarsi DESC LIMIT " . (GPS_RIGHE + 1));
            while ($x = $r->fetchArray(SQLITE3_ASSOC)) $episodi[] = $x;
        }
    }
    $troppi = count($episodi) > GPS_RIGHE;
    if ($troppi) array_pop($episodi);
    return compact('tot', 'celle', 'episodi', 'troppi');
}

/** Le anomalie registrate da alert_scan.php: righe (dalla piu' recente), troppe, conta per tipo nel periodo. */
function anomalie_elenco(SQLite3 $auth, string $tipo, int $giorni): array {
    $righe = [];
    $conta = [];
    if (anomalie_disponibili($auth)) {
        $da = $giorni ? gmdate('Y-m-d H:i:s', time() - $giorni * 86400) : '';
        $st = $auth->prepare('SELECT tipo, COUNT(*) AS n FROM anomalie WHERE rilevata_utc >= :da GROUP BY tipo');
        $st->bindValue(':da', $da);
        $r = $st->execute();
        while ($x = $r->fetchArray(SQLITE3_ASSOC)) $conta[$x['tipo']] = (int)$x['n'];
        $st = $auth->prepare('SELECT * FROM anomalie WHERE rilevata_utc >= :da' . ($tipo !== '' ? ' AND tipo = :t' : '') . ' ORDER BY rilevata_utc DESC, id DESC LIMIT ' . (ANOMALIE_RIGHE + 1));
        $st->bindValue(':da', $da);
        if ($tipo !== '') $st->bindValue(':t', $tipo);
        $r = $st->execute();
        while ($x = $r->fetchArray(SQLITE3_ASSOC)) $righe[] = $x;
    }
    $troppe = count($righe) > ANOMALIE_RIGHE;
    if ($troppe) array_pop($righe);
    return compact('righe', 'troppe', 'conta');
}
/**
 * Gli avvisi che chi chiede puo' vedere, filtrati: ['righe', 'totale', 'pagina', 'pagine'].
 * $f: type, read ('read', 'unread' o ''), date_from, date_to (giorni italiani), search, sort, order, dopo (solo id maggiori).
 */
function avvisi_elenco(SQLite3 $db, array $f, int $pagina, int $perPagina = 50): array {
    // Le richieste di accesso portano nome e messaggio di chi scrive: solo per l'admin
    $where = is_admin_corrente() ? [] : ["a.alert_type != 'new_request'"];
    $params = [];
    if (in_array($f['type'] ?? '', AVVISI_TIPI, true)) {
        $where[] = 'alert_type = :type';
        $params[':type'] = $f['type'];
    }
    if (($f['read'] ?? '') === 'read') $where[] = 'is_read = 1';
    elseif (($f['read'] ?? '') === 'unread') $where[] = 'is_read = 0';
    if (($f['dopo'] ?? null) !== null) { $where[] = 'a.id > :dopo'; $params[':dopo'] = (int)$f['dopo']; }
    // Giorni italiani convertiti in UTC (le date in auth.db sono UTC): prima il
    // filtro "Al 22/09" escludeva ciò che era avvenuto dalle 22:00 (o 23:00) italiane.
    if (($dfrom = rome_day_start_utc($f['date_from'] ?? '')) !== null) { $where[] = 'a.created_at >= :dfrom'; $params[':dfrom'] = $dfrom; }
    if (($dto = rome_day_start_utc($f['date_to'] ?? '', true)) !== null) { $where[] = 'a.created_at < :dto'; $params[':dto'] = $dto; }
    if (($f['search'] ?? '') !== '') {
        $where[] = "(title LIKE :search ESCAPE '\\' OR detail LIKE :search ESCAPE '\\' OR hex LIKE :search ESCAPE '\\' OR note LIKE :search ESCAPE '\\')";
        $params[':search'] = '%' . addcslashes($f['search'], '\\%_') . '%';
    }
    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    $st = $db->prepare("SELECT COUNT(*) AS c FROM alerts a $whereSql");
    foreach ($params as $k => $v) $st->bindValue($k, $v);
    $totale = (int)$st->execute()->fetchArray(SQLITE3_ASSOC)['c'];
    $pagine = max(1, (int)ceil($totale / $perPagina));
    $pagina = max(1, min($pagina, $pagine));

    $ordine = AVVISI_ORDINI[$f['sort'] ?? 'created_at'] ?? 'a.created_at';
    $verso = ($f['order'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';
    $st = $db->prepare("SELECT a.*, u.username AS note_updated_by_name FROM alerts a
        LEFT JOIN users u ON a.note_updated_by = u.id
        $whereSql ORDER BY $ordine $verso, a.id DESC LIMIT :limit OFFSET :offset");
    foreach ($params as $k => $v) $st->bindValue($k, $v);
    $st->bindValue(':limit', $perPagina, SQLITE3_INTEGER);
    $st->bindValue(':offset', ($pagina - 1) * $perPagina, SQLITE3_INTEGER);
    $res = $st->execute();
    $righe = [];
    while ($r = $res->fetchArray(SQLITE3_ASSOC)) $righe[] = $r;
    return compact('righe', 'totale', 'pagina', 'pagine');
}

/** I preferiti con i dati correnti del velivolo e le correzioni manuali; [] se la tabella non c'e' ancora. */
function preferiti_elenco(SQLite3 $db): array {
    if (!$db->querySingle("SELECT 1 FROM main.sqlite_master WHERE type = 'table' AND name = 'favorites'")) return [];
    vista_corretta($db, 'aircraft');   // con le correzioni manuali
    $res = $db->query("
        SELECT f.hex, f.note AS fav_note, f.created_at, a.callsign, a.reg, a.model_t,
               a.first_seen_utc, a.last_seen_utc, r.rarity
        FROM favorites f
        LEFT JOIN aircraft a ON f.hex = a.hex
        LEFT JOIN rarity_cache r ON f.hex = r.hex
    ");
    $righe = [];
    while ($r = $res->fetchArray(SQLITE3_ASSOC)) $righe[] = $r;
    return $righe;
}
