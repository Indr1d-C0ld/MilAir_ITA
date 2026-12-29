<?php
// osservazione_lib.php - Il campo osservato e la nostra stazione, senza HTML: li usano campo.php,
// stazione.php e l'app Android (api.php). Chi chiama ha gia' controllato campo_conf() o stazione_visibile().
require_once __DIR__ . '/percorsi.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/watchlist_lib.php';
require_once __DIR__ . '/stazione_lib.php';
require_once __DIR__ . '/campo_lib.php';

const STAZIONE_PERIODI = [1, 7, 30, 90];
const STAZIONE_RIGHE = 100;
const CAMPO_PERIODI = [7, 30, 90, 0];    // giorni; 0 = sempre
const CAMPO_CHI = ['mil' => ['mil', 'int'], 'civ' => ['civ'], 'tutti' => ['mil', 'int', 'civ', 'gen']];

/** Numeri, ore, celle e voli della stazione negli ultimi $giorni; `chi` = nominativo e modello di ogni volo. */
function stazione_dati(int $giorni): array {
    $tot = $ore = $celle = $voli = [];
    $numVoli = $seguiti = $nostri = 0;
    $bassi = null;
    if ($db = stazione_db()) {
        $da = time() - $giorni * 86400;
        $daOra = intdiv($da, 3600);
        $tot = $db->querySingle("SELECT COUNT(*) AS ore, SUM(giri) AS giri, SUM(risposte) AS risposte, MAX(insieme) AS insieme, SUM(messaggi) AS messaggi,
                                        AVG(segnale) AS segnale, AVG(rumore) AS rumore, AVG(velivoli) AS velivoli FROM stazione_ore WHERE ora >= $daOra", true) ?: [];
        // fino a una settimana ora per ora, oltre giorno per giorno (la media delle ore)
        $passo = $giorni <= 7 ? 1 : 24;
        $r = $db->query("SELECT ora / $passo * $passo AS o, ROUND(AVG(velivoli), 1), MAX(militari), ROUND(AVG(segnale), 1), ROUND(AVG(rumore), 1) FROM stazione_ore WHERE ora >= $daOra GROUP BY o ORDER BY o");
        while ($x = $r->fetchArray(SQLITE3_NUM)) $ore[] = $x;
        $r = $db->query('SELECT lat, lon, SUM(passaggi), MIN(quota_min) FROM stazione_celle WHERE giorno >= ' . intdiv($da, 86400) . ' GROUP BY lat, lon');
        while ($x = $r->fetchArray(SQLITE3_NUM)) $celle[] = $x;
        if (($campo = campo_conf()) && $db->querySingle("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'stazione_campo'"))
            $bassi = $db->querySingle("SELECT COUNT(*) AS ore, MIN(quota_min) AS quota FROM stazione_campo WHERE ora >= $daOra AND icao = '{$campo['icao']}' AND quota_min IS NOT NULL", true) ?: null;
        $numVoli = (int)$db->querySingle("SELECT COUNT(*) FROM stazione_voli WHERE ultimo >= $da");
        if ($db->querySingle("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'tracce'")) {
            // i voli finiti da quando la stazione raccoglie: il confronto con quelli di prima non vorrebbe dire niente
            $dal = max($da, 3600 * (int)$db->querySingle('SELECT MIN(ora) FROM stazione_ore'));
            $seguiti = (int)$db->querySingle("SELECT COUNT(*) FROM tracce WHERE inizio >= $dal");
            $nostri = (int)$db->querySingle("SELECT COUNT(*) FROM tracce t JOIN stazione_voli s ON s.hex = t.hex AND s.inizio = t.inizio WHERE t.inizio >= $dal");
            $r = $db->query("SELECT s.*, t.fine, t.interest FROM stazione_voli s LEFT JOIN tracce t ON t.hex = s.hex AND t.inizio = s.inizio WHERE s.ultimo >= $da ORDER BY s.ultimo DESC LIMIT " . STAZIONE_RIGHE);
            while ($x = $r->fetchArray(SQLITE3_ASSOC)) $voli[] = $x;
        }
    }
    // nominativo e modello dall'archivio dei contatti
    $chi = [];
    if ($voli && is_file(EVENTS_DB_PATH)) {
        $edb = new SQLite3(EVENTS_DB_PATH, SQLITE3_OPEN_READONLY);
        $edb->busyTimeout(3000);
        $st = $edb->prepare("SELECT callsign, model_t FROM events WHERE hex = :h AND first_seen_utc BETWEEN :a AND :b ORDER BY first_seen_utc DESC LIMIT 1");
        $sa = $edb->prepare("SELECT callsign, model_t FROM aircraft WHERE hex = :h");
        foreach ($voli as $i => $v) {
            $st->bindValue(':h', $v['hex']);
            $st->bindValue(':a', gmdate('Y-m-d H:i:s', $v['inizio'] - 120));
            $st->bindValue(':b', gmdate('Y-m-d H:i:s', max((int)$v['fine'], (int)$v['ultimo'])) . ' UTC');
            $x = $st->execute()->fetchArray(SQLITE3_ASSOC);
            if (!$x) {
                // fuori dal volo: il modello vale, il nominativo no (cambia da un volo all'altro)
                $sa->bindValue(':h', $v['hex']);
                $x = ['callsign' => null, 'model_t' => ($sa->execute()->fetchArray(SQLITE3_ASSOC) ?: [])['model_t'] ?? null];
            }
            $chi[$i] = $x;
        }
    }
    return compact('tot', 'ore', 'celle', 'voli', 'numVoli', 'seguiti', 'nostri', 'bassi', 'chi');
}

/** La pagina del campo: passaggi della classe $chi, conti di velivoli, giorni, manovre e piste, griglia giorno x ora, abituali. */
function campo_riassunto(array $campo, int $giorni, string $chi): array {
    $dati = campo_dati($campo, $giorni);
    $classi = CAMPO_CHI[$chi];
    $passaggi = array_values(array_filter($dati['passaggi'], fn($p) => in_array($p['classe'], $classi, true)));
    $tz = new DateTimeZone('Europe/Rome');
    $ora = fn(int $t, string $f) => (new DateTime('@' . $t))->setTimezone($tz)->format($f);
    $velivoli = $giorniVivi = $quante = $piste = [];
    foreach ($passaggi as $p) {
        $velivoli[$p['hex']] = $giorniVivi[$ora((int)$p['vic_t'], 'Ymd')] = 1;
        if ($p['pista']) $piste[$p['pista']] = ($piste[$p['pista']] ?? 0) + 1;
        foreach ($p['manovre'] as $m) {
            $k = $m['certo'] ? 'c' : 'p';
            $quante[$m['tipo']][$k] = ($quante[$m['tipo']][$k] ?? 0) + 1;
        }
    }
    arsort($piste);
    $griglia = array_fill(1, 7, array_fill(0, 24, 0));
    $privati = 0;
    foreach ($dati['ore'] as [$q, $classe, , $n]) {
        if ($classe === 'gen') $privati += $n;
        if (in_array($classe, $classi, true)) $griglia[(int)$ora($q, 'N')][(int)$ora($q, 'G')] += $n;
    }
    $maxOra = max(1, ...array_map('max', $griglia));
    $abituali = $chi === 'civ' ? [] : campo_abituali($campo, $giorni, $dati['passaggi']);
    return compact('dati', 'classi', 'passaggi', 'velivoli', 'giorniVivi', 'quante', 'piste', 'griglia', 'privati', 'maxOra', 'abituali');
}

/** Chi e' vicino al campo adesso, dal piu' vicino: ['meteo', 'piu' (correzione QNH in piedi), 'adesso' => [['v', 'nm', 'ft', 'gs']]]. */
function campo_adesso(array $campo): array {
    $vivo = campo_vivo($campo['icao']);
    $meteo = $vivo['meteo'] && time() - (int)$vivo['meteo'][0] < 7200 ? $vivo['meteo'] : null;
    $piu = campo_correzione($meteo);
    $k = cos(deg2rad($campo['lat']));
    $adesso = [];
    foreach ($vivo['vivi'] as $v) {
        $p = end($v['p']);
        if (!$p || time() - (int)$v['u'] > 180) continue;
        $adesso[] = ['v' => $v, 'nm' => hypot(($p[1] - $campo['lat']) * 60, ($p[2] - $campo['lon']) * 60 * $k), 'ft' => $p[3] === null ? null : $p[3] + $piu, 'gs' => $p[4]];
    }
    usort($adesso, fn($a, $b) => $a['nm'] <=> $b['nm']);
    return compact('meteo', 'piu', 'adesso');
}
