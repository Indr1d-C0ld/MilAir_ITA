<?php
/**
 * I riepiloghi periodici del canale Telegram: il giorno di ieri e la settimana scorsa,
 * dai riassunti del Diario (diary_lib.php). Li usano canale_riepiloghi.php (il testo
 * del post), diario_immagine.php (l'immagine 1200×630) e diario_condividi.php (la
 * pagina dell'anteprima, con il link al Diario).
 *
 *   giorno     un giorno di calendario italiano; si confronta con la media dei 7 prima
 *   settimana  da lunedi' a domenica; si confronta con la settimana prima
 */
require_once __DIR__ . '/percorsi.php';
require_once __DIR__ . '/diary_lib.php';
require_once __DIR__ . '/watchlist_lib.php';

const RIEPILOGO_FASCE = [5 => '🟥', 4 => '🟧', 3 => '🟨', 2 => '🟩', 1 => '🟦'];   // Telegram non ha colori: un quadratino per fascia

/** [primo giorno, ultimo giorno, giorni] di un riepilogo, o null. Senza $dal: ieri, o la settimana scorsa. */
function riepilogo_periodo(string $tipo, ?string $dal = null): ?array {
    $rome = new DateTimeZone('Europe/Rome');
    if ($tipo === 'giorno') {
        $d = $dal ?? (new DateTime('yesterday', $rome))->format('Y-m-d');
        return diary_valid_day($d) && $d < diary_today() ? [$d, $d, 1] : null;
    }
    if ($tipo === 'settimana') {
        $d = $dal ?? (new DateTime('monday last week', $rome))->format('Y-m-d');
        // da lunedi' a domenica: un altro giorno d'inizio dava «la settimana 2-8 dicembre»
        if (!diary_valid_day($d) || (new DateTime($d, $rome))->format('N') !== '1') return null;
        $al = (new DateTime($d, $rome))->modify('+6 days')->format('Y-m-d');
        return $al < diary_today() ? [$d, $al, 7] : null;
    }
    return null;
}

/** Una connessione nuova: diary_build_digest() lascia la sua ristretta ai militari. */
function riepilogo_db(): SQLite3 {
    $db = new SQLite3(EVENTS_DB_PATH);
    $db->busyTimeout(10000);
    return $db;
}

/** Il riassunto salvato di un giorno (quello del Diario), o calcolato adesso. */
function riepilogo_giorno(string $day): ?array {
    $r = diary_get(riepilogo_db(), $day);
    $d = $r ? json_decode((string)$r['digest_json'], true) : null;
    return is_array($d) ? $d : diary_build_digest(riepilogo_db(), $day);
}

/**
 * Tutto quello che serve a un riepilogo: 'digest' del periodo (come quello del Diario),
 * 'confronto' (velivoli e contatti del periodo prima: media dei 7 giorni, o la settimana
 * prima), 'per_giorno' (i totali di ogni giorno, per la settimana). null se il periodo
 * non e' valido o non e' ancora finito.
 */
function riepilogo_dati(string $tipo, ?string $dal = null): ?array {
    $p = riepilogo_periodo($tipo, $dal);
    if (!$p) return null;
    [$dal, $al, $giorni] = $p;
    $rome = new DateTimeZone('Europe/Rome');
    $giorno = fn(string $d, int $n) => (new DateTime($d, $rome))->modify(($n >= 0 ? '+' : '') . $n . ' days')->format('Y-m-d');
    $perGiorno = [];
    if ($giorni === 1) {
        // Solo un giorno pubblicato nel Diario: ritirato o mai costruito, niente riepilogo
        // (prima l'anteprima e il post mostravano anche i giorni ritirati a mano)
        $r = diary_get(riepilogo_db(), $dal);
        if (!$r || !(int)$r['published']) return null;
        $digest = riepilogo_giorno($dal);
        $prima = [];
        for ($i = 1; $i <= 7; $i++) {
            $r = diary_get(riepilogo_db(), $giorno($dal, -$i));
            $j = $r ? json_decode((string)$r['digest_json'], true) : null;
            // un giorno senza contatti e' un buco di raccolta, non un giorno di traffico zero:
            // fuori dalla media (prima il 22/10 risultava «+70%» su una media con un giorno a zero)
            if (is_array($j['totals'] ?? null) && (int)($j['totals']['events'] ?? 0) > 0) $prima[] = $j['totals'];
        }
        $confronto = $prima ? ['distinct_hex' => array_sum(array_column($prima, 'distinct_hex')) / count($prima),
                               'events' => array_sum(array_column($prima, 'events')) / count($prima), 'giorni' => count($prima)] : null;
    } else {
        $digest = diary_build_digest(riepilogo_db(), $dal, $giorni);
        $pr = diary_build_digest(riepilogo_db(), $giorno($dal, -$giorni), $giorni);
        $confronto = ['distinct_hex' => $pr['totals']['distinct_hex'] ?? 0, 'events' => $pr['totals']['events'] ?? 0, 'giorni' => $giorni];
        for ($i = 0; $i < $giorni; $i++) {
            $d = $giorno($dal, $i);
            $j = riepilogo_giorno($d);
            $perGiorno[$d] = $j['totals'] ?? ['distinct_hex' => 0, 'events' => 0];
        }
    }
    return ['tipo' => $tipo, 'dal' => $dal, 'al' => $al, 'giorni' => $giorni, 'digest' => $digest,
            'confronto' => $confronto, 'per_giorno' => $perGiorno];
}

/** Variazione percentuale arrotondata, con il segno («+12%», «−6%»), o '' senza confronto. */
function riepilogo_variazione(float $ora, ?float $prima): string {
    if (!$prima) return '';
    $v = (int)round(($ora - $prima) / $prima * 100);
    return ($v > 0 ? '+' : ($v < 0 ? '−' : '±')) . abs($v) . '%';
}

/** I gruppi della watchlist nel periodo, dalla fascia piu' grave: lista => [fascia, colore, d'interesse, militari]. */
function riepilogo_watchlist(array $digest, array $stili): array {
    $out = [];
    foreach ($digest['interest']['by_list'] ?? [] as $l) {
        $s = watchlist_stile($stili, $l['list']);
        $out[$l['list']] = ['fascia' => $s['fascia'], 'colore' => $s['colore'], 'int' => (int)($l['hex'] ?? 0), 'mil' => 0];
    }
    foreach ($digest['watchlist'] ?? [] as $w) {
        $s = watchlist_stile($stili, $w['list']);
        $out[$w['list']] ??= ['fascia' => $s['fascia'], 'colore' => $s['colore'], 'int' => 0, 'mil' => 0];
        $out[$w['list']]['mil']++;
    }
    uksort($out, fn($a, $b) => [$out[$b]['fascia'], $out[$b]['int'] + $out[$b]['mil']] <=> [$out[$a]['fascia'], $out[$a]['int'] + $out[$a]['mil']]);
    return $out;
}

/** Il nome di una nazione nella lingua della pagina (Locale), o il codice. */
function riepilogo_paese(string $cc): string {
    if (class_exists('Locale') && preg_match('/^[A-Z]{2}$/', $cc) && $cc !== 'ZZ') {
        $n = Locale::getDisplayRegion('-' . $cc, milair_lingua());
        if ($n && $n !== $cc) return $n;
    }
    return $cc === 'ZZ' ? t('sconosciuta') : $cc;
}

/** Una data nella lingua della pagina: «sabato 13 dicembre 2026» (formato ICU). */
function riepilogo_data(string $ymd, string $formato = 'EEEE d MMMM y'): string {
    if (class_exists('IntlDateFormatter')) {
        $f = new IntlDateFormatter(milair_lingua() === 'en' ? 'en_GB' : 'it_IT', IntlDateFormatter::NONE, IntlDateFormatter::NONE, 'Europe/Rome', null, $formato);
        $s = $f->format(new DateTime($ymd . ' 12:00', new DateTimeZone('Europe/Rome')));
        if ($s !== false) return $s;
    }
    return (DateTime::createFromFormat('!Y-m-d', $ymd) ?: new DateTime())->format('d/m/Y');
}

/** Il titolo del periodo: «sabato 13 dicembre 2026», «7–13 dicembre 2026», «29 novembre – 5 dicembre 2026». */
function riepilogo_titolo_periodo(array $r): string {
    if ($r['giorni'] === 1) return riepilogo_data($r['dal']);
    $stessoMese = substr($r['dal'], 0, 7) === substr($r['al'], 0, 7);
    return ($stessoMese ? riepilogo_data($r['dal'], 'd') . '–' : riepilogo_data($r['dal'], substr($r['dal'], 0, 4) === substr($r['al'], 0, 4) ? 'd MMMM' : 'd MMMM y') . ' – ')
         . riepilogo_data($r['al'], 'd MMMM y');
}

const RIEPILOGO_BUCO = 1200;                // oltre 20 minuti senza posizioni non si unisce: niente linea inventata
const RIEPILOGO_KT_MAX = 1500;              // un salto piu' veloce di cosi' e' un punto sbagliato
const RIEPILOGO_VICINO = 900;               // un contatto entro un quarto d'ora da un volo e' quel volo

/** I limiti del periodo in secondi: [dalla mezzanotte italiana di $dal, alla mezzanotte dopo $al]. */
function riepilogo_limiti(string $dal, string $al): array {
    $s = fn(string $utc) => (int)strtotime(str_replace(' UTC', '', $utc) . ' UTC');
    return [$s(diary_day_bounds_utc($dal)[0]), $s(diary_day_bounds_utc($al)[1])];
}

/** Una traccia [[t, lat, lon, ...], ...] nei suoi tratti continui [[[lat, lon], ...], ...], dentro il periodo. */
function riepilogo_tratti(array $p, int $ta, int $tb): array {
    $tratti = [];
    $prima = null;
    foreach ($p as $x) {
        if (!is_array($x) || count($x) < 3 || !is_numeric($x[1]) || !is_numeric($x[2]) || $x[0] < $ta || $x[0] >= $tb) continue;
        $qui = [round((float)$x[1], 3), round((float)$x[2], 3)];          // 100 metri: su una cartina dell'Italia bastano
        if ($prima) {
            $dt = $x[0] - $prima[0];
            $nm = 60 * hypot($qui[0] - $prima[1], ($qui[1] - $prima[2]) * cos(deg2rad($qui[0])));
        }
        if (!$prima || $dt > RIEPILOGO_BUCO || $nm > RIEPILOGO_KT_MAX * max($dt, 20) / 3600) $tratti[] = [];
        elseif (end($tratti[count($tratti) - 1]) === $qui) { $prima[0] = $x[0]; continue; }      // fermo
        $tratti[count($tratti) - 1][] = $qui;
        $prima = [$x[0], ...$qui];
    }
    return $tratti;
}

/**
 * I voli del periodo dalle tracce fitte: quelli finiti (tracce.db, che tiene un anno) e
 * quelli in RAM, in corso o non ancora scaricati. Una voce per volo, con la lista
 * d'interesse (null per un militare) e i suoi tratti. La stessa fonte per l'immagine del
 * canale, per la cartina del Diario e per l'app.
 */
function riepilogo_voli(string $dal, string $al): array {
    [$ta, $tb] = riepilogo_limiti($dal, $al);
    $out = [];
    $metti = function (string $hex, $p, ?string $lista, ?string $cs = null) use (&$out, $ta, $tb) {
        if (!is_array($p) || !$p) return;
        $tratti = riepilogo_tratti($p, $ta, $tb);
        if (array_sum(array_map('count', $tratti)) < 2) return;
        $out[$hex . ' ' . (int)$p[0][0]] = ['hex' => $hex, 'cs' => $cs, 'inizio' => (int)$p[0][0], 'fine' => (int)end($p)[0], 'lista' => $lista ?: null, 'tratti' => $tratti];
    };
    if (is_file(TRACKS_DB_PATH)) {
        $t = new SQLite3(TRACKS_DB_PATH, SQLITE3_OPEN_READONLY);
        $t->busyTimeout(5000);
        $st = $t->prepare('SELECT hex, interest, dati FROM tracce WHERE fine >= :a AND inizio < :b ORDER BY inizio');
        $st->bindValue(':a', $ta, SQLITE3_INTEGER);
        $st->bindValue(':b', $tb, SQLITE3_INTEGER);
        $r = $st->execute();
        while ($row = $r->fetchArray(SQLITE3_ASSOC)) $metti($row['hex'], json_decode((string)@gzuncompress($row['dati']), true), $row['interest']);
        $t->close();
    }
    $vive = $tb > time() - 86400 && is_file(TRACCE_VIVE_PATH) ? json_decode((string)@file_get_contents(TRACCE_VIVE_PATH), true) : null;
    if (is_array($vive)) {
        foreach ($vive['chiuse'] ?? [] as $c) $metti((string)($c['hex'] ?? ''), $c['p'] ?? null, $c['int'] ?? null, $c['cs'] ?? null);
        foreach ($vive['voli'] ?? [] as $hex => $c) $metti((string)$hex, $c['p'] ?? null, $c['int'] ?? null, $c['cs'] ?? null);
    }
    return array_values($out);
}

/**
 * La cartina di un giorno del Diario: tutti i voli con il nome, i contatti di cui c'e' solo
 * la posizione registrata, gli schemi. Dove le tracce fitte non ci sono (giorni prima che si
 * registrassero, o piu' vecchi di un anno) restano i contatti, che non si uniscono con una linea.
 */
function riepilogo_cartina(SQLite3 $db, string $giorno): array {
    [$ta, $tb] = riepilogo_limiti($giorno, $giorno);
    $contatti = [];
    // una connessione sua: quella della pagina puo' avere gia' la vista ristretta ai soli militari
    $tutti = riepilogo_db();
    vista_corretta($tutti, 'events');
    $st = $tutti->prepare('SELECT first_seen_utc, hex, callsign, reg, model_t, lat, lon, interest FROM events
                        WHERE first_seen_utc >= :a AND first_seen_utc < :b AND lat IS NOT NULL AND lon IS NOT NULL ORDER BY first_seen_utc');
    [$a, $b] = diary_day_bounds_utc($giorno);
    $st->bindValue(':a', $a);
    $st->bindValue(':b', $b);
    $r = $st->execute();
    while ($x = $r->fetchArray(SQLITE3_ASSOC)) $contatti[$x['hex']][] = $x + ['t' => (int)strtotime(str_replace(' UTC', '', $x['first_seen_utc']) . ' UTC'), 'visto' => false];
    $voli = [];
    foreach (riepilogo_voli($giorno, $giorno) as $v) {
        // nominativo e modello dal contatto registrato durante quel volo: un indirizzo condiviso ne ha uno per velivolo
        $suo = null;
        foreach ($contatti[$v['hex']] ?? [] as $i => $c) {
            if ($c['t'] < $v['inizio'] - RIEPILOGO_VICINO || $c['t'] > $v['fine'] + RIEPILOGO_VICINO) continue;
            $contatti[$v['hex']][$i]['visto'] = true;
            if (!$suo || !trim((string)$suo['callsign'])) $suo = $c;
        }
        $suo ??= hex_condiviso($v['hex']) ? null : ($contatti[$v['hex']][0] ?? null);
        $voli[] = ['hex' => $v['hex'], 'cs' => $v['cs'] ?: (trim((string)($suo['callsign'] ?? '')) ?: (trim((string)($suo['reg'] ?? '')) ?: null)),
                   'modello' => trim((string)($suo['model_t'] ?? '')) ?: null, 'lista' => $v['lista'], 'inizio' => max($ta, $v['inizio']), 'fine' => min($tb, $v['fine']), 'tratti' => $v['tratti']];
    }
    $punti = [];
    foreach ($contatti as $hex => $cc) foreach ($cc as $c) {
        if ($c['visto']) continue;
        $punti[] = ['hex' => (string)$hex, 'cs' => trim((string)$c['callsign']) ?: (trim((string)$c['reg']) ?: null), 'modello' => trim((string)$c['model_t']) ?: null, 'lista' => $c['interest'] ?: null,
                    't' => $c['t'], 'lat' => round((float)$c['lat'], 3), 'lon' => round((float)$c['lon'], 3)];
    }
    return ['voli' => $voli, 'punti' => $punti, 'schemi' => array_map(fn($s) => ['tipo' => $s['tipo'], 'lat' => (float)$s['lat'], 'lon' => (float)$s['lon'], 'raggio_nm' => (float)$s['raggio_nm']], riepilogo_schemi($db, $giorno, $giorno))];
}

/** Gli schemi di volo del periodo con il centro: [[tipo, lat, lon, raggio_nm], ...]. */
function riepilogo_schemi(SQLite3 $db, string $dal, string $al): array {
    [$a] = diary_day_bounds_utc($dal);
    [, $b] = diary_day_bounds_utc($al);
    $out = [];
    if (!$db->querySingle("SELECT 1 FROM main.sqlite_master WHERE type='table' AND name='schemi'")) return $out;
    $st = $db->prepare("SELECT tipo, lat, lon, raggio_nm FROM main.schemi WHERE lat IS NOT NULL AND rilevato_utc >= :a AND rilevato_utc < :b");
    $st->bindValue(':a', $a);
    $st->bindValue(':b', $b);
    $r = $st->execute();
    while ($s = $r->fetchArray(SQLITE3_ASSOC)) $out[] = $s;
    return $out;
}

/** Il percorso della pagina d'anteprima, senza parametri: diario_condividi.php/it/2026-12-13 (/7 per la settimana). */
function riepilogo_percorso(string $lingua, array $r): string {
    return "$lingua/{$r['dal']}" . ($r['giorni'] > 1 ? '/' . $r['giorni'] : '');
}

/** [lingua, tipo, dal] da PATH_INFO («/it/2026-12-13», «/en/2026-12-07/7.png»), o null. */
function riepilogo_da_percorso(): ?array {
    if (!preg_match('#^/(it|en)/(\d{4}-\d{2}-\d{2})(?:/(7))?(?:\.png)?$#', (string)($_SERVER['PATH_INFO'] ?? ''), $m)) return null;
    return [$m[1], ($m[3] ?? '') === '7' ? 'settimana' : 'giorno', $m[2]];
}
