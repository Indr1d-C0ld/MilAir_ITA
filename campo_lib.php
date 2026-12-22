<?php
// campo_lib.php - Il campo osservato (classe Campo del logger): configurazione, passaggi,
// manovre. Parti comuni a campo.php e «Copia per IA».
//
// MILAIR_DATI/campo.json, facoltativo e mai nel repo: un campo vicino a casa dice dove si abita.
//   {"icao": "LIPZ", "piste": [{"nome": "04/22", "a": [lat, lon], "b": [lat, lon]}], "avvisi": true, "canale": true}
// Facoltativi: "avvisi", la scheda tecnica di chi entra nella zona, a chi amministra (campo_avvisa.php);
// "canale", la scheda di ogni passaggio concluso nel canale Telegram pubblico (canale_campo_lib.php).
// Dei voli privati il logger tiene solo il conto per ora: qui non c'e' modo di sapere chi fossero.
require_once __DIR__ . '/percorsi.php';
require_once __DIR__ . '/basi_lib.php';
require_once __DIR__ . '/geo_lib.php';

const CAMPO_RAGGIO_NM = 5;               // come nel logger
const CAMPO_QUOTA_FT = 3000;

/** ['icao', 'nome', 'lat', 'lon', 'quota', 'piste'] o null se non c'e' un campo da osservare. */
function campo_conf(): ?array {
    static $c = false;
    if ($c === false) {
        $j = json_decode((string)@file_get_contents(MILAIR_DATI . '/campo.json'), true);
        $icao = is_array($j) && is_string($j['icao'] ?? null) ? strtoupper(trim($j['icao'])) : '';
        $a = $icao !== '' ? (aeroporti()[$icao] ?? null) : null;
        $c = $a ? ['icao' => $icao, 'nome' => base_nome($icao), 'lat' => (float)$a[4], 'lon' => (float)$a[5], 'quota' => (int)$a[6],
                   'piste' => array_values(array_filter(is_array($j['piste'] ?? null) ? $j['piste'] : [], fn($p) => is_array($p['a'] ?? null) && is_array($p['b'] ?? null))),
                   'canale' => $j['canale'] ?? null] : null;
    }
    return $c;
}

function campo_db(): ?SQLite3 {
    if (!is_file(TRACKS_DB_PATH)) return null;
    $db = new SQLite3(TRACKS_DB_PATH, SQLITE3_OPEN_READONLY);
    $db->busyTimeout(5000);
    return $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name IN ('campo_passaggi', 'campo_ore', 'campo_stato')") === 3 ? $db : null;
}

/** Lo stato in RAM: chi e' in zona, i passaggi finiti da meno di un'ora, l'ultimo METAR. */
function campo_vivo(string $icao): array {
    $j = json_decode((string)@file_get_contents(MILAIR_RAM . '/campo-vivo.json'), true);
    if (!is_array($j) || ($j['icao'] ?? '') !== $icao || time() - (int)($j['agg'] ?? 0) > 600) return ['meteo' => null, 'vivi' => [], 'attesa' => []];
    return ['meteo' => is_array($j['meteo'] ?? null) ? $j['meteo'] : null, 'vivi' => array_filter((array)($j['vivi'] ?? []), fn($v) => ($v['classe'] ?? 'gen') !== 'gen'),
            'attesa' => (array)($j['attesa'] ?? [])];
}

/** Piedi da aggiungere alla quota trasmessa (riferita a 1013,25 hPa) per averla sul mare. */
function campo_correzione(?array $meteo): int {
    return $meteo && time() - (int)$meteo[0] < 7200 ? (int)round(((float)$meteo[1] - 1013.25) * 27.3) : 0;
}

/** Un passaggio come lo tiene il logger in RAM, con i nomi delle colonne del database. */
function campo_da_ram(array $x): array {
    return ['hex' => $x['hex'], 'inizio' => $x['p'][0][0], 'fine' => end($x['p'])[0], 'interest' => $x['int'] ?? null, 'manovre' => $x['manovre'] ?? [], 'punti' => $x['p'], 'tel' => $x['tel'] ?? []]
        + array_intersect_key($x, array_flip(['tipo', 'certo', 'classe', 'callsign', 'reg', 'model_t', 'vic_t', 'vic_nm', 'vic_ft', 'min_ft', 'gs', 'pista', 'qnh']));
}

/** Tutto il periodo: ['passaggi' => dal piu' recente, 'ore' => [[epoch, classe, tipo, n]], 'dal', 'civili_dal']. */
function campo_dati(array $campo, int $giorni): array {
    $da = $giorni ? time() - $giorni * 86400 : 0;
    $r = ['passaggi' => [], 'ore' => [], 'dal' => null, 'civili_dal' => null];
    if ($db = campo_db()) {
        $leggi = function (string $sql) use ($db, $campo, $da): array {
            $st = $db->prepare($sql);
            $st->bindValue(':i', $campo['icao']);
            if (str_contains($sql, ':d')) $st->bindValue(':d', $da);
            $q = $st->execute();
            $o = [];
            while ($x = $q->fetchArray(SQLITE3_ASSOC)) $o[] = $x;
            return $o;
        };
        $r['passaggi'] = $leggi('SELECT * FROM campo_passaggi WHERE icao = :i AND vic_t >= :d ORDER BY vic_t DESC LIMIT 3000');
        foreach ($r['passaggi'] as &$p) {
            $p['manovre'] = json_decode((string)$p['manovre'], true) ?: [];
            $p['punti'] = json_decode((string)@gzuncompress((string)$p['dati']), true) ?: [];
            $p['tel'] = json_decode((string)($p['tel'] ?? ''), true) ?: [];
            unset($p['dati']);
        }
        unset($p);
        foreach ($leggi('SELECT ora, classe, tipo, n FROM campo_ore WHERE icao = :i AND ora * 3600 >= :d') as $x) $r['ore'][] = [$x['ora'] * 3600, $x['classe'], $x['tipo'], (int)$x['n']];
        if ($s = $leggi('SELECT dal, civili_dal FROM campo_stato WHERE icao = :i')) [$r['dal'], $r['civili_dal']] = [(int)$s[0]['dal'], (int)$s[0]['civili_dal']];
    }
    // l'ultima ora sta ancora in RAM
    foreach (campo_vivo($campo['icao'])['attesa'] as $x) {
        if (!isset($x['vic_t'], $x['classe'], $x['tipo']) || $x['vic_t'] < $da) continue;
        $r['ore'][] = [(int)$x['vic_t'], $x['classe'], $x['tipo'], 1];
        if ($x['classe'] === 'gen') continue;
        $r['passaggi'][] = campo_da_ram($x);
    }
    usort($r['passaggi'], fn($a, $b) => $b['vic_t'] <=> $a['vic_t']);
    $r['passaggi'] = campo_nomi($r['passaggi']);
    return $r;
}

/** I passaggi con nominativo, marche e modello, dove mancano. */
function campo_nomi(array $passaggi): array {
    // i passaggi ricavati dall'archivio non hanno nominativo e modello: si prendono dai contatti
    if ($passaggi && is_file(EVENTS_DB_PATH)) {
        $e = new SQLite3(EVENTS_DB_PATH, SQLITE3_OPEN_READONLY);
        $e->busyTimeout(5000);
        vista_corretta($e, 'aircraft');
        $sa = $e->prepare('SELECT reg, model_t FROM aircraft WHERE hex = :h');
        $sc = $e->prepare("SELECT callsign FROM main.events WHERE hex = :h AND first_seen_utc BETWEEN :i AND :f AND callsign != '' ORDER BY first_seen_utc DESC LIMIT 1");
        foreach ($passaggi as &$p) {
            if ($p['classe'] === 'civ' || hex_condiviso($p['hex'])) continue;
            $sa->bindValue(':h', $p['hex']);
            $a = $sa->execute()->fetchArray(SQLITE3_ASSOC) ?: [];
            $p['reg'] = ($a['reg'] ?? '') ?: ($p['reg'] ?? null);
            $p['model_t'] = ($a['model_t'] ?? '') ?: ($p['model_t'] ?? null);
            if ($p['callsign'] ?? null) continue;
            $sc->bindValue(':h', $p['hex']);
            $sc->bindValue(':i', gmdate('Y-m-d H:i:s', $p['inizio'] - 2400) . ' UTC');
            $sc->bindValue(':f', gmdate('Y-m-d H:i:s', $p['fine'] + 600) . ' UTC');
            $p['callsign'] = $sc->execute()->fetchArray(SQLITE3_NUM)[0] ?? null;
        }
        unset($p);
    }
    return $passaggi;
}

/** I velivoli militari e seguiti visti in basso sul campo, dai contatti di sempre: hex => ['giorni', 'ultimo', 'reg', 'model_t']. */
function campo_abituali(array $campo, int $giorni, array $passaggi): array {
    $v = [];
    $segna = function (string $hex, int $t) use (&$v): void {
        $v[$hex]['g'][(new DateTime('@' . $t))->setTimezone(new DateTimeZone('Europe/Rome'))->format('Y-m-d')] = 1;
        $v[$hex]['ultimo'] = max($v[$hex]['ultimo'] ?? 0, $t);
    };
    foreach ($passaggi as $p) if ($p['classe'] !== 'civ' && !hex_condiviso($p['hex'])) $segna($p['hex'], (int)$p['vic_t']);
    if (!is_file(EVENTS_DB_PATH)) return [];
    $e = new SQLite3(EVENTS_DB_PATH, SQLITE3_OPEN_READONLY);
    $e->busyTimeout(5000);
    vista_corretta($e, 'aircraft');
    $dl = CAMPO_RAGGIO_NM / 60;
    $k = cos(deg2rad($campo['lat']));
    $st = $e->prepare('SELECT hex, first_seen_utc AS q, lat, lon FROM main.events WHERE lat BETWEEN :a AND :b AND lon BETWEEN :c AND :d
        AND first_seen_utc >= :g AND (alt_ft IS NULL OR alt_ft <= :f)');
    foreach ([':a' => $campo['lat'] - $dl, ':b' => $campo['lat'] + $dl, ':c' => $campo['lon'] - $dl / $k, ':d' => $campo['lon'] + $dl / $k,
              ':g' => $giorni ? gmdate('Y-m-d H:i:s', time() - $giorni * 86400) : '', ':f' => CAMPO_QUOTA_FT + $campo['quota']] as $n => $x) $st->bindValue($n, $x);
    $r = $st->execute();
    while ($x = $r->fetchArray(SQLITE3_ASSOC)) {
        if (hypot(($x['lat'] - $campo['lat']) * 60, ($x['lon'] - $campo['lon']) * 60 * $k) <= CAMPO_RAGGIO_NM && !hex_condiviso($x['hex'])) $segna($x['hex'], (int)strtotime($x['q']));
    }
    $sa = $e->prepare('SELECT reg, model_t, callsign FROM aircraft WHERE hex = :h');
    $o = [];
    foreach ($v as $hex => $x) {
        $sa->bindValue(':h', (string)$hex);
        $o[(string)$hex] = ['giorni' => count($x['g']), 'ultimo' => $x['ultimo']] + ($sa->execute()->fetchArray(SQLITE3_ASSOC) ?: ['reg' => null, 'model_t' => null, 'callsign' => null]);
    }
    uasort($o, fn($a, $b) => [$b['giorni'], $b['ultimo']] <=> [$a['giorni'], $a['ultimo']]);
    return $o;
}

/** I tipi di passaggio: chiave => [icona, nome]. */
function campo_tipi(): array {
    return ['arrivo' => ['🛬', t('Arrivo')], 'partenza' => ['🛫', t('Partenza')], 'locale' => ['🔁', t('Volo locale')], 'toccata' => ['👣', t('Contatto e ripartenza')],
            'basso' => ['⬇️', t('Sorvolo basso')], 'transito' => ['➡️', t('Transito')]];
}

/** Le manovre: chiave => [nome, come si riconosce]. */
function campo_manovre(): array {
    return [
        'touch_and_go' => [t('Touch and go'), t('Scende in pista e riparte senza fermarsi. Certo se il transponder dichiara il contatto con il suolo; probabile se arriva sotto i 100 piedi e risale.')],
        'giri_campo' => [t('Giri campo'), t('Circuiti ripetuti: torna basso sul campo più volte, a distanza di 2-15 minuti, senza allontanarsi oltre 6 miglia.')],
        'passaggio_basso' => [t('Avvicinamento interrotto o passaggio basso'), t('Scende sotto i 500 piedi sul campo e risale senza toccare.')],
        'avvicinamento' => [t('Avvicinamento diretto'), t('Allineato alla pista da almeno 4 miglia, in discesa regolare: è il profilo di un avvicinamento strumentale.')],
        'scalo' => [t('Scalo breve'), t('Si ferma a terra, o quasi, e riparte nello stesso volo: tipico degli elicotteri.')],
        'stazionario' => [t('Stazionario'), t('In volo quasi fermo per almeno un minuto: solo un elicottero ci riesce. Spesso è addestramento al soccorso.')],
        'attesa' => [t('Attesa in volo'), t('Almeno un giro e mezzo dalla stessa parte entro 10 miglia dal campo, senza scendere in pista.')],
    ];
}

/** Una manovra in poche parole: «Touch and go ×3 · pista 03». */
function campo_manovra_testo(array $m): string {
    $o = campo_manovre()[$m['tipo']][0] ?? $m['tipo'];
    if (!empty($m['n'])) $o .= ' ×' . (int)$m['n'];
    if (!empty($m['s'])) $o .= ' ' . max(1, (int)round($m['s'] / 60)) . ' min';
    if (!empty($m['pista'])) $o .= ' · ' . t('pista') . ' ' . $m['pista'];
    if (isset($m['ft']) && in_array($m['tipo'], ['passaggio_basso', 'stazionario', 'attesa'], true)) $o .= ' · ' . milair_nf((int)$m['ft']) . ' ft';
    if (isset($m['nm']) && $m['tipo'] !== 'avvicinamento') $o .= ' · ' . t('a %s NM', milair_nf((float)$m['nm'], 1));
    return $o;
}
