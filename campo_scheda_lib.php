<?php
// campo_scheda_lib.php - La scheda tecnica di un passaggio sul campo osservato: i dati, i testi
// e l'immagine (cartina con la traccia, telemetria, profilo di quota e velocita'). La usano
// campo_scheda.php (l'immagine, dal web) e campo_avvisa.php (l'avviso, lanciato dal logger).
//
// L'immagine la disegna MilAir con GD, in RAM: nessun browser che fotografa la mappa di altri.
// L'idea di annunciare chi passa, e il momento in cui e' piu' vicino, viene da AboveTustin
// (github.com/kevinabrandon/AboveTustin, licenza MIT).
require_once __DIR__ . '/lingua_lib.php';
require_once __DIR__ . '/campo_lib.php';
require_once __DIR__ . '/watchlist_lib.php';
require_once __DIR__ . '/condividi_lib.php';
require_once __DIR__ . '/immagine_lib.php';

const CS_L = 1200, CS_A = 1194;                       // l'immagine
const CS_ML = 760, CS_MA = 590, CS_TESTA = 104;       // la cartina, sotto la testata
const CS_BUCO = 180;                                  // secondi: oltre, fra due punti la linea si interrompe (CAMPO_BUCO del logger)
// Due misure, due riquadri con un asse solo; colori verificati anche per chi non li distingue
const CS_QUOTA = '#3987e5', CS_VELOCITA = '#d95926';

/** «33fd37-1796977215» -> [hex, inizio], o null. */
function campo_scheda_id(string $s): ?array {
    return preg_match('/^([0-9a-f]{6})-(\d{9,11})$/', $s, $m) ? [$m[1], (int)$m[2]] : null;
}

/**
 * Un passaggio, ovunque sia: ancora in corso (RAM), finito da poco (RAM) o su disco.
 * 'stato' => 'corso' | 'finito'. null se non c'e': dei privati non c'e' mai.
 */
function campo_passaggio(array $campo, string $hex, int $inizio): ?array {
    $vivo = campo_vivo($campo['icao']);
    $suo = fn($x) => ($x['classe'] ?? 'gen') !== 'gen' && ($x['hex'] ?? '') === $hex && (int)($x['p'][0][0] ?? 0) === $inizio;
    $p = null;
    foreach ($vivo['vivi'] as $v) if ($suo($v)) $p = ['stato' => 'corso'] + campo_da_ram($v + (is_array($v['r'] ?? null) ? $v['r'] : []));
    if (!$p) foreach ($vivo['attesa'] as $x) if ($suo($x)) $p = ['stato' => 'finito'] + campo_da_ram($x);
    if (!$p && ($db = campo_db())) {
        $st = $db->prepare('SELECT * FROM campo_passaggi WHERE icao = :i AND hex = :h AND inizio = :t');
        foreach ([':i' => $campo['icao'], ':h' => $hex, ':t' => $inizio] as $k => $x) $st->bindValue($k, $x);
        if ($r = $st->execute()->fetchArray(SQLITE3_ASSOC)) {
            $p = ['stato' => 'finito', 'manovre' => json_decode((string)$r['manovre'], true) ?: [], 'tel' => json_decode((string)($r['tel'] ?? ''), true) ?: [],
                  'punti' => json_decode((string)@gzuncompress((string)$r['dati']), true) ?: []] + $r;
            unset($p['dati']);
        }
    }
    if (!$p || !$p['punti']) return null;
    $p += ['tipo' => 'transito', 'certo' => 1, 'vic_t' => (int)$p['punti'][0][0], 'vic_nm' => null, 'vic_ft' => null, 'min_ft' => null, 'gs' => null,
           'pista' => null, 'qnh' => null, 'callsign' => null, 'reg' => null, 'model_t' => null];
    $p = campo_nomi([$p])[0];
    // le quote trasmesse sono riferite a 1013,25 hPa: qui sul mare, come nel resto della pagina
    $piu = $p['qnh'] ? (int)round(((float)$p['qnh'] - 1013.25) * 27.3) : 0;
    foreach ($p['punti'] as &$x) if ($x[3] !== null) $x[3] += $piu;
    unset($x);
    foreach (['volo', 'aria', 'auto', 'segnale'] as $g) if (isset($p['tel'][$g]['ft'])) $p['tel'][$g]['ft'] += $piu;
    $p['id'] = "$hex-$inizio";
    $p['meteo'] = $vivo['meteo'] && abs((int)$vivo['meteo'][0] - $p['vic_t']) <= 5400 ? $vivo['meteo'] : null;
    $p['chi'] = campo_scheda_chi($p);
    $p['visite'] = campo_scheda_visite($campo, $p);
    return $p;
}

/** Chi e': operatore, nazione, rarita', lista. Un velivolo mai registrato ha solo il nominativo. */
function campo_scheda_chi(array $p): array {
    $cs = hex_condiviso($p['hex']) ? nominativo_valido($p['callsign']) : null;
    $c = null;
    if (is_file(EVENTS_DB_PATH) && $p['classe'] !== 'civ' && (!hex_condiviso($p['hex']) || $cs)) {
        $db = new SQLite3(EVENTS_DB_PATH, SQLITE3_OPEN_READONLY);
        $db->busyTimeout(5000);
        $c = condividi_contatto($db, $p['hex'], $cs);
    }
    $c = $c ?: ['operatore' => null, 'operatore_dedotto' => false, 'paese' => 'ZZ', 'paese_nome' => '', 'bandiera' => '', 'rarita' => null, 'lista_nome' => null, 'lista_colore' => null, 'militare' => $p['classe'] === 'mil'];
    $c['nome'] = trim((string)$p['callsign']) ?: (trim((string)$p['reg']) ?: strtoupper($p['hex']));
    return $c;
}

/** Quante volte e' passato qui: ['n' => questa compresa, 'giorni', 'dal' => epoch da cui si contano], o null. */
function campo_scheda_visite(array $campo, array $p): ?array {
    if (!($db = campo_db())) return null;
    $da = $p['vic_t'] - 30 * 86400;
    $condiviso = hex_condiviso($p['hex']);
    $st = $db->prepare('SELECT vic_t FROM campo_passaggi WHERE icao = :i AND hex = :h AND vic_t >= :d AND inizio < :t' . ($condiviso ? ' AND callsign = :c' : ''));
    foreach ([':i' => $campo['icao'], ':h' => $p['hex'], ':d' => $da, ':t' => $p['inizio']] + ($condiviso ? [':c' => (string)$p['callsign']] : []) as $k => $x) $st->bindValue($k, $x);
    $q = $st->execute();
    $t = [$p['vic_t']];
    while ($x = $q->fetchArray(SQLITE3_NUM)) $t[] = (int)$x[0];
    foreach (campo_vivo($campo['icao'])['attesa'] as $x)
        if (($x['hex'] ?? '') === $p['hex'] && (int)$x['p'][0][0] < $p['inizio'] && (!$condiviso || ($x['callsign'] ?? '') === $p['callsign'])) $t[] = (int)$x['vic_t'];
    $st = $db->prepare('SELECT dal FROM campo_stato WHERE icao = :i');
    $st->bindValue(':i', $campo['icao']);
    $dal = (int)($st->execute()->fetchArray(SQLITE3_NUM)[0] ?? 0);
    return ['n' => count($t), 'giorni' => count(array_unique(array_map(fn($x) => condividi_data($x, 'Ymd'), $t))), 'dal' => max($da, $dal)];
}

function campo_scheda_visite_testo(?array $v): string {
    if (!$v) return '';
    $quando = $v['dal'] > time() - 29 * 86400 ? t('dal %s', condividi_data($v['dal'], 'd/m')) : t('in 30 giorni');
    return $v['n'] === 1 ? t('primo passaggio registrato %s', $quando) : ($v['giorni'] === 1 ? t('%d passaggi in un giorno solo, %s', $v['n'], $quando) : t('%d passaggi in %d giorni diversi, %s', $v['n'], $v['giorni'], $quando));
}

/** La telemetria in righe [etichetta, valore]: solo quel che il velivolo ha trasmesso. */
function campo_scheda_righe(array $p): array {
    $nf = fn($n) => milair_nf((int)round((float)$n));
    $segno = fn($n) => ($n > 0 ? '+' : ($n < 0 ? '−' : '')) . $nf(abs($n));
    $gradi = fn($n) => sprintf('%03d°', ((int)round((float)$n) % 360 + 360) % 360);
    $tel = $p['tel'] + ['volo' => [], 'aria' => [], 'auto' => [], 'segnale' => [], 'sq' => [], 'su' => 0, 'giu' => 0, 'roll' => null];
    $o = [];
    if ($p['vic_nm'] !== null)
        $o[] = [t('Punto più vicino'), t('%s NM dal campo', milair_nf((float)$p['vic_nm'], 1)) . ' · ' . ($p['vic_ft'] === null ? t('a terra') : $nf(max(0, $p['vic_ft'])) . ' ft') . ' · ' . condividi_data((int)$p['vic_t'], 'H:i:s')];
    if ($p['min_ft'] !== null && $p['min_ft'] !== $p['vic_ft']) $o[] = [t('Quota minima'), $nf(max(0, $p['min_ft'])) . ' ft'];
    if ($tel['sq']) $o[] = ['Squawk', implode(' → ', $tel['sq'])];
    $v = $tel['volo'];
    if (abs(($v['t'] ?? 0) - $p['vic_t']) > 60) unset($v['ias'], $v['tas'], $v['mach']);     // di un altro momento
    $vel = array_filter([$p['gs'] !== null ? 'GS ' . (int)$p['gs'] : '', isset($v['ias']) ? 'IAS ' . (int)$v['ias'] : '', isset($v['tas']) ? 'TAS ' . (int)$v['tas'] : '']);
    if ($vel) $o[] = [t('Velocità in quel punto'), implode(' · ', $vel) . ' kt' . (isset($v['mach']) ? ' · Mach ' . milair_nf((float)$v['mach'], 2) : '')];
    if ($tel['su'] || $tel['giu']) $o[] = [t('Salita e discesa'), implode(' / ', array_filter([$tel['su'] ? $segno($tel['su']) : '', $tel['giu'] ? $segno($tel['giu']) : ''])) . ' ft/min'];
    $prua = $v['true_heading'] ?? $v['mag_heading'] ?? null;
    $assetto = array_filter([$tel['roll'] !== null ? t('rollio massimo %s°', milair_nf(abs((float)$tel['roll']))) : '', $prua !== null ? t('prua %s', $gradi($prua)) : '']);
    if ($assetto) $o[] = [t('Assetto'), implode(' · ', $assetto)];
    $a = $tel['aria'];
    if (isset($a['wd'], $a['ws'])) $o[] = [t('Vento in quota'), $gradi($a['wd']) . ' / ' . (int)$a['ws'] . ' kt' . (isset($a['oat']) ? ' · ' . str_replace('-', '−', (string)(int)$a['oat']) . ' °C' : '') . (isset($a['ft']) ? ' · ' . t('a %s ft', $nf($a['ft'])) : '')];
    $a = $tel['auto'];
    $scelta = $a['nav_altitude_mcp'] ?? $a['nav_altitude_fms'] ?? null;
    $modi = ['autopilot' => t('autopilota'), 'approach' => t('avvicinamento'), 'althold' => t('tiene la quota'), 'vnav' => 'VNAV', 'lnav' => 'LNAV'];
    $x = array_filter([$scelta !== null ? $nf($scelta) . ' ft' : '', isset($a['nav_heading']) ? $gradi($a['nav_heading']) : '', isset($a['nav_qnh']) ? 'QNH ' . (int)round((float)$a['nav_qnh']) : '',
                       implode(', ', array_intersect_key($modi, array_flip((array)($a['nav_modes'] ?? []))))]);
    if ($x) $o[] = [t('Impostato a bordo'), implode(' · ', $x)];
    $x = array_filter([$p['qnh'] ? t('QNH %d hPa', $p['qnh']) : '', isset($p['meteo'][3]) ? t('vento %s', (isset($p['meteo'][2]) ? $gradi($p['meteo'][2]) : t('variabile')) . ' / ' . (int)$p['meteo'][3] . ' kt') : '']);
    if ($x) $o[] = [t('Al suolo, dal METAR'), implode(' · ', $x)];
    $s = $tel['segnale'];
    $fonte = str_starts_with((string)($s['type'] ?? ''), 'adsb') ? 'ADS-B' : (['mlat' => t('MLAT, posizione calcolata'), 'adsr_icao' => 'ADS-R', 'tisb_icao' => 'TIS-B', 'mode_s' => 'Mode S'][$s['type'] ?? ''] ?? '');
    if ($fonte) $o[] = [t('Segnale'), $fonte . (isset($s['nic'], $s['nac_p']) && $fonte === 'ADS-B' ? ' · NIC ' . (int)$s['nic'] . ' · NACp ' . (int)$s['nac_p'] : '')];
    return $o;
}

/** Il testo dell'avviso: titolo, dettaglio (righe) e collegamenti [testo, indirizzo]. */
function campo_scheda_testi(array $campo, array $p, string $fase): array {
    [$icona, $tipo] = campo_tipi()[$p['tipo']] ?? ['✈️', $p['tipo']];
    $c = $p['chi'];
    $dentro = $fase === 'ingresso';
    $titolo = ($dentro ? '📍' : $icona) . ' ' . $c['nome'] . ($p['model_t'] ? ' · ' . $p['model_t'] : '') . ' · '
            . ($dentro ? t('in zona %s', $campo['icao']) : $tipo . ($p['certo'] ? '' : ' (' . t('probabile') . ')') . ($p['pista'] ? ', ' . t('pista') . ' ' . $p['pista'] : ''));
    $r = [];
    $r[] = implode(' · ', array_filter([$p['reg'] && $p['reg'] !== $c['nome'] ? $p['reg'] : '', strtoupper($p['hex']), $c['operatore'] ? $c['operatore'] . ($c['operatore_dedotto'] ? ' ≈' : '') : '',
                                       $c['paese'] !== 'ZZ' ? trim($c['bandiera'] . ' ' . $c['paese_nome']) : '']));
    if ($c['lista_nome']) $r[] = ($c['militare'] ? '◈ ' : '◆ ') . $c['lista_nome'];
    if ($dentro) {
        $u = end($p['punti']);
        $r[] = implode(' · ', array_filter([$u[3] === null ? t('a terra') : milair_nf(max(0, $u[3])) . ' ft', $u[4] === null ? '' : $u[4] . ' kt', $u[5] === null ? '' : t('rotta %s', sprintf('%03d°', $u[5]))]));
    } else {
        foreach (array_slice(campo_scheda_righe($p), 0, 1) as [$k, $x]) $r[] = "$k: $x";
        foreach (array_slice($p['manovre'], 0, 6) as $m) $r[] = '• ' . campo_manovra_testo($m) . ($m['certo'] ? '' : ' (' . t('probabile') . ')');
    }
    if ($v = campo_scheda_visite_testo($p['visite'])) $r[] = '🔁 ' . mb_strtoupper(mb_substr($v, 0, 1)) . mb_substr($v, 1);
    $giorno = gmdate('Y-m-d', $p['inizio']);
    // la traccia su adsb.fi si apre su un giorno UTC solo: a cavallo della mezzanotte senza orari
    $ore = gmdate('Y-m-d', $p['fine']) === $giorno && !$dentro ? '&startTime=' . gmdate('H:i:s', $p['inizio']) . '&endTime=' . gmdate('H:i:s', $p['fine']) : '';
    $link = [[$dentro ? t('dal vivo su adsb.fi') : t('traccia su adsb.fi'), "https://globe.adsb.fi/?icao={$p['hex']}" . ($dentro ? '' : "&showTrace=$giorno$ore")]];
    require_once __DIR__ . '/ps_lib.php';
    if ($foto = ps_foto($p['hex'])) $link[] = [t('foto © %s', $foto['fotografo'] ?: $foto['fonte']), $foto['link']];
    return ['titolo' => $titolo, 'dettaglio' => implode("\n", array_filter($r)), 'link' => $link];
}

// --- L'immagine ---------------------------------------------------------------

/** Il corpo piu' grande, da $da a $a, con cui il testo sta in $max pixel. Con $si dice solo se ci sta. */
function cs_corpo(string $font, string $s, float $da, float $a, int $max, bool $si = false): float|bool {
    if (!($f = ci_font($font))) return $si ? false : $da;
    for ($c = $da; $c >= $a; $c -= 0.5) if (imagettfbbox($c, 0, $f, $s)[2] <= $max) return $si ? true : $c;
    return $si ? false : $a;
}

/** Il punto e' nella zona del campo? Le quote sono gia' corrette. */
function cs_dentro(array $campo, array $x): bool {
    return hypot(($x[1] - $campo['lat']) * 60, ($x[2] - $campo['lon']) * 60 * cos(deg2rad($campo['lat']))) <= CAMPO_RAGGIO_NM
        && ($x[3] === null || $x[3] - $campo['quota'] <= CAMPO_QUOTA_FT);
}

/** Un numero in un cerchio: la stessa manovra sulla cartina, nel grafico e nell'elenco. */
function cs_numero($im, int $n, float $x, float $y): void {
    imagefilledellipse($im, (int)$x, (int)$y, 24, 24, ci_colore($im, '#0a0f14'));
    imagefilledellipse($im, (int)$x, (int)$y, 20, 20, ci_colore($im, '#f2a33a'));
    ci_testo($im, 'sansb', 9, (int)$x - ($n > 9 ? 7 : 4), (int)$y + 5, '#0a0f14', (string)$n);
}

/** La foto o la sagoma del modello, con la fonte: mai la foto reale dell'esemplare. */
function cs_modello(string $modello): ?array {
    $m = preg_replace('/[^A-Za-z0-9_\-]/', '', strtoupper($modello));
    if ($m === '') return null;
    foreach ([['photos', ['jpg'], 'doc8643.com'], ['silhouettes', ['png', 'gif', 'bmp'], 'flightdb.net']] as [$dir, $est, $fonte]) foreach ($est as $e) {
        $f = __DIR__ . "/$dir/$m.$e";
        if (!is_file($f) || !filesize($f) || !($src = $e === 'bmp' ? ci_bmp($f) : @imagecreatefromstring((string)file_get_contents($f)))) continue;
        if ($dir === 'silhouettes') {                       // scura su chiaro: sul pannello scuro si inverte
            $t = imagecreatetruecolor(imagesx($src), imagesy($src));
            imagefill($t, 0, 0, imagecolorallocate($t, 255, 255, 255));
            imagecopy($t, $src, 0, 0, 0, 0, imagesx($src), imagesy($src));
            $src = $t;
            imagefilter($src, IMG_FILTER_NEGATE);
        }
        return [$src, $dir === 'photos' ? t('Foto del modello') : t('Silhouette'), $fonte];
    }
    return null;
}

/** La cartina: zona, piste, traccia, manovre numerate, punto piu' vicino, ultima posizione. */
function cs_cartina(array $campo, array $p) {
    $k = cos(deg2rad($campo['lat']));
    $dist = fn($x) => hypot(($x[1] - $campo['lat']) * 60, ($x[2] - $campo['lon']) * 60 * $k);
    $z = max(array_map($dist, $p['punti'])) <= 3.6 ? 12 : 11;
    [$cx, $cy] = ci_px($campo['lat'], $campo['lon'], $z);
    $sx = $cx - CS_ML / 2; $sy = $cy - (CS_MA - 30) / 2;
    $S = 2;                                                 // al doppio, poi si riduce: linee morbide
    $base = ci_cartina($z, $sx, $sy, CS_ML, CS_MA);
    $g = imagescale($base, CS_ML * $S, CS_MA * $S, IMG_BILINEAR_FIXED);
    imagealphablending($g, true);
    $xy = function (float $lat, float $lon) use ($z, $sx, $sy, $S) { [$x, $y] = ci_px($lat, $lon, $z); return [(int)(($x - $sx) * $S), (int)(($y - $sy) * $S)]; };
    [$fx, $fy] = $xy($campo['lat'], $campo['lon']);
    [, $ry] = $xy($campo['lat'] + CAMPO_RAGGIO_NM / 60, $campo['lon']);
    $r = 2 * abs($fy - $ry);
    imagefilledellipse($g, $fx, $fy, $r, $r, ci_colore($g, '#5cc8ff', 118));
    imagesetthickness($g, 2);
    imageellipse($g, $fx, $fy, $r, $r, ci_colore($g, '#5cc8ff', 60));
    foreach ($campo['piste'] as $q) {
        [$a, $b] = [$xy((float)$q['a'][0], (float)$q['a'][1]), $xy((float)$q['b'][0], (float)$q['b'][1])];
        imagesetthickness($g, 9);
        imageline($g, $a[0], $a[1], $b[0], $b[1], ci_colore($g, '#e8eef3'));
    }
    $traccia = ci_colore($g, '#ff6600');
    imagesetthickness($g, 5);
    foreach ($p['punti'] as $i => $x) {
        [$x1, $y1] = $xy($x[1], $x[2]);
        if ($i && $x[0] - $p['punti'][$i - 1][0] <= CS_BUCO) {
            [$x0, $y0] = $xy($p['punti'][$i - 1][1], $p['punti'][$i - 1][2]);
            imageline($g, $x0, $y0, $x1, $y1, $traccia);
        }
        imagefilledellipse($g, $x1, $y1, 9, 9, $traccia);
    }
    // da dove arriva e dove va: una freccia sull'ultimo punto, un anello sul primo
    [$x0, $y0] = $xy($p['punti'][0][1], $p['punti'][0][2]);
    imagefilledellipse($g, $x0, $y0, 22, 22, ci_colore($g, '#0a0f14'));
    imagefilledellipse($g, $x0, $y0, 14, 14, ci_colore($g, '#e8eef3'));
    $u = end($p['punti']);
    [$x1, $y1] = $xy($u[1], $u[2]);
    $a = deg2rad((float)($u[5] ?? 0));
    $forma = [];
    foreach ([[0, -30], [20, 22], [0, 11], [-20, 22]] as [$px, $py]) { $forma[] = (int)($x1 + $px * cos($a) - $py * sin($a)); $forma[] = (int)($y1 + $px * sin($a) + $py * cos($a)); }
    imagefilledpolygon($g, $forma, ci_colore($g, '#f2a33a'));
    imagesetthickness($g, 3);
    imagepolygon($g, $forma, ci_colore($g, '#0a0f14'));
    $im = imagecreatetruecolor(CS_ML, CS_MA);
    imagecopyresampled($im, $g, 0, 0, 0, 0, CS_ML, CS_MA, CS_ML * $S, CS_MA * $S);
    imagealphablending($im, true);
    $pos = fn(array $q) => array_map(fn($v) => $v / $S, $xy($q[1], $q[2]));
    $a = fn(int $t) => array_reduce($p['punti'], fn($m, $q) => $m === null || abs($q[0] - $t) < abs($m[0] - $t) ? $q : $m);
    if ($p['vic_nm'] !== null) {                            // il punto piu' vicino: fra due letture e' interpolato
        [$q, $f] = [$a((int)$p['vic_t']), null];
        foreach ($p['punti'] as $i => $w) if ($i && $p['punti'][$i - 1][0] <= $p['vic_t'] && $w[0] >= $p['vic_t'] && $w[0] > $p['punti'][$i - 1][0]) {
            $f = ($p['vic_t'] - $p['punti'][$i - 1][0]) / ($w[0] - $p['punti'][$i - 1][0]);
            $q = [$p['vic_t'], $p['punti'][$i - 1][1] + $f * ($w[1] - $p['punti'][$i - 1][1]), $p['punti'][$i - 1][2] + $f * ($w[2] - $p['punti'][$i - 1][2])];
            break;
        }
        [$x, $y] = $pos($q);
        imagesetthickness($im, 2);
        foreach ([[24, '#0a0f14'], [21, '#e8eef3'], [18, '#e8eef3']] as [$d, $c]) imageellipse($im, (int)$x, (int)$y, $d, $d, ci_colore($im, $c));
    }
    $messi = [];
    foreach (array_slice($p['manovre'], 0, 9) as $n => $m) {
        [$x, $y] = $pos($a((int)$m['t']));
        [$vx, $vy] = [$x, $y];                              // dove e' successo: se il posto e' occupato, il numero sta accanto con un filo
        for ($giro = 0; $giro < 24 && array_filter($messi, fn($w) => hypot($w[0] - $x, $w[1] - $y) < 24); $giro++) {
            $g8 = deg2rad(45 * $giro - 45); $lontano = 30 + 14 * intdiv($giro, 8);
            [$x, $y] = [$vx + $lontano * cos($g8), $vy + $lontano * sin($g8)];
        }
        $messi[] = [$x, $y];
        imagesetthickness($im, 2);
        if ($giro) imageline($im, (int)$vx, (int)$vy, (int)$x, (int)$y, ci_colore($im, '#f2a33a'));
        cs_numero($im, $n + 1, $x, $y);
    }
    imagefilledrectangle($im, 0, CS_MA - 30, CS_ML, CS_MA, ci_colore($im, '#0a0f14', 25));
    ci_testo($im, 'sans', 9.5, 16, CS_MA - 10, '#9aa9b7', t('Cerchio: %d NM', CAMPO_RAGGIO_NM) . ' · ' . t('anello: punto più vicino') . ' · Tiles © Esri — Esri, HERE, Garmin, OpenStreetMap', CS_ML - 32);
    return $im;
}

/** Un profilo nel tempo: un riquadro, un asse, una linea. $serie = [[epoch, valore|null se manca, a terra?]]. */
function cs_profilo($im, array $serie, int $x, int $y, int $w, int $h, string $colore, string $titolo, int $t0, int $t1, array $zona, array $manovre, bool $ore): void {
    $v = array_filter(array_column($serie, 1), fn($n) => $n !== null);
    $max = max(1, ...($v ?: [1]));
    $passo = 1;
    foreach ([50, 100, 200, 250, 500, 1000, 2000, 2500, 5000, 10000] as $passo) if ($max / $passo <= 4) break;
    $cima = max($passo, ceil($max * 1.02 / $passo) * $passo);
    $px = fn($t) => $x + ($t - $t0) / max(1, $t1 - $t0) * $w;
    $py = fn($n) => $y + $h - $n / $cima * $h;
    foreach ($zona as [$a, $b]) imagefilledrectangle($im, (int)$px($a), $y, (int)max($px($a) + 2, $px($b)), $y + $h, ci_colore($im, '#5cc8ff', 115));
    imagesetthickness($im, 1);
    for ($n = 0; $n <= $cima; $n += $passo) {
        imageline($im, $x, (int)$py($n), $x + $w, (int)$py($n), ci_colore($im, $n ? '#1f2a35' : '#3b4a59'));
        $s = milair_nf($n);
        ci_testo($im, 'mono', 9, $x - 10 - 7 * mb_strlen($s), (int)$py($n) + 4, '#7d8c99', $s);
    }
    ci_testo($im, 'sansb', 11, $x, $y - 21, '#cdd7e0', $titolo);        // sopra i numeri delle manovre
    foreach ($manovre as $m) for ($q = $y; $q < $y + $h; $q += 8) imageline($im, (int)$px($m['t']), $q, (int)$px($m['t']), min($q + 3, $y + $h), ci_colore($im, '#f2a33a', 40));
    if ($ore) {
        $salto = 60;
        foreach ([60, 120, 300, 600, 900, 1800, 3600, 7200] as $salto) if (($t1 - $t0) / $salto <= 10) break;
        for ($t = (int)ceil($t0 / $salto) * $salto; $t <= $t1; $t += $salto) {
            imageline($im, (int)$px($t), $y + $h, (int)$px($t), $y + $h + 4, ci_colore($im, '#3b4a59'));
            if ($px($t) < $x + $w - 14) ci_testo($im, 'mono', 9, (int)$px($t) - 18, $y + $h + 19, '#7d8c99', condividi_data($t, 'H:i'));
        }
    }
    // la linea al doppio, in un riquadro trasparente, poi si riduce
    $S = 2;
    $g = imagecreatetruecolor(($w + 16) * $S, ($h + 16) * $S);
    imagealphablending($g, false);
    imagefill($g, 0, 0, imagecolorallocatealpha($g, 13, 20, 27, 127));
    imagealphablending($g, true);
    $linea = ci_colore($g, $colore);
    imagesetthickness($g, 5);
    $prec = null;
    foreach ($serie as [$t, $n, $terra]) {
        if ($n === null) { $prec = null; continue; }
        $q = [(int)(($px($t) - $x + 8) * $S), (int)(($py($n) - $y + 8) * $S), $t];
        if ($prec && $t - $prec[2] <= CS_BUCO) imageline($g, $prec[0], $prec[1], $q[0], $q[1], $linea);
        imagefilledellipse($g, $q[0], $q[1], $terra ? 15 : 8, $terra ? 15 : 8, $linea);
        if ($terra) imagefilledellipse($g, $q[0], $q[1], 8, 8, ci_colore($g, '#0d141b'));
        $prec = $q;
    }
    imagecopyresampled($im, $g, $x - 8, $y - 8, 0, 0, $w + 16, $h + 16, ($w + 16) * $S, ($h + 16) * $S);
}

// Che cosa manca alla telemetria. Senza nessun dato il passaggio e' di prima che si raccogliesse: il velivolo non c'entra
function campo_scheda_nota(array $tel): string {
    if (!$tel) return t('Telemetria non raccolta per questo passaggio');
    $manca = array_filter([!isset($tel['roll']) ? t('assetto') : '', !isset($tel['aria']) ? t('vento in quota') : '', !isset($tel['auto']) ? t('impostazioni di bordo') : '']);
    return $manca ? t('Non trasmessi: %s', implode(', ', $manca)) : '';
}

/** La scheda, come immagine GD. */
function campo_scheda_immagine(array $campo, array $p) {
    $im = imagecreatetruecolor(CS_L, CS_A);
    imagealphablending($im, true);
    imagefill($im, 0, 0, ci_colore($im, '#0d141b'));
    $c = $p['chi'];
    $corso = $p['stato'] === 'corso';
    // Testata
    $w = ci_testo($im, 'monob', 34, 28, 54, '#e8eef3', $c['nome'], 420);
    imagesetthickness($im, 1);
    imagerectangle($im, 28 + $w + 18, 25, 28 + $w + 112, 57, ci_colore($im, '#f2a33a'));
    ci_testo($im, 'monob', 14, 28 + $w + 31, 48, '#f2a33a', strtoupper($p['hex']));
    ci_testo($im, 'sans', 14, 28, 86, '#cdd7e0', implode(' · ', array_filter([$p['model_t'], $p['reg'] && $p['reg'] !== $c['nome'] ? $p['reg'] : '', $c['operatore'] ? $c['operatore'] . ($c['operatore_dedotto'] ? ' ≈' : '') : '',
        $c['paese_nome'], $c['lista_nome'] ? ($c['militare'] ? '◈ ' : '◆ ') . $c['lista_nome'] : ''])) ?: t('Velivolo mai registrato prima'), CS_ML - 40);
    $X = CS_ML + 24; $W = CS_L - $X - 24;
    ci_testo($im, 'monob', 13, $X, 34, '#f2a33a', 'MILAIR ITA · ' . $campo['icao'] . ' ' . $campo['nome'], $W);
    ci_testo($im, 'sans', 13, $X, 60, '#cdd7e0', condividi_data($p['vic_t'], 'd/m/Y H:i') . ' · ' . gmdate('H:i', $p['vic_t']) . ' UTC', $W);
    // verde acceso = adesso; il testo lo dice comunque
    imagefilledellipse($im, $X + 6, 81, 11, 11, ci_colore($im, $corso ? '#3ddc97' : '#7d8c99'));
    ci_testo($im, 'sansb', 12, $X + 20, 86, $corso ? '#3ddc97' : '#9aa9b7', $corso ? t('Passaggio in corso') : t('Passaggio concluso'), $W - 20);
    // Cartina
    $mappa = cs_cartina($campo, $p);
    imagecopy($im, $mappa, 0, CS_TESTA, 0, 0, CS_ML, CS_MA);
    imagefilledrectangle($im, CS_ML, CS_TESTA, CS_ML + 2, CS_TESTA + CS_MA - 1, ci_colore($im, '#f2a33a'));
    // Pannello: che cosa ha fatto, poi la telemetria
    $y = CS_TESTA + 26;
    $u = end($p['punti']);
    $tipo = $corso && $u[3] !== null && cs_dentro($campo, $u) ? t('Dentro la zona')         // che cosa fara' non si sa ancora
          : ($p['certo'] ? '' : '≈ ') . (campo_tipi()[$p['tipo']][1] ?? $p['tipo']) . ($p['pista'] ? ' · ' . t('pista') . ' ' . $p['pista'] : '');
    ci_testo($im, 'sansb', cs_corpo('sansb', $tipo, 20, 12, $W), $X, $y, '#e8eef3', $tipo, $W);
    $y += 30;
    $fondo = CS_TESTA + CS_MA;
    $foto = cs_modello((string)$p['model_t']);
    $righe = campo_scheda_righe($p);
    if ($v = campo_scheda_visite_testo($p['visite'])) array_splice($righe, 1, 0, [[t('Presenza sul campo'), $v]]);
    $manovre = array_slice($p['manovre'], 0, 9);
    foreach ($manovre as $n => $m) {
        if ($n >= 5) { ci_testo($im, 'sans', 11, $X + 30, $y + 2, '#9aa9b7', t('e altre %d', count($manovre) - 5), $W); $y += 24; break; }
        cs_numero($im, $n + 1, $X + 11, $y - 3);
        $testo = ($m['certo'] ? '' : '≈ ') . str_replace(t('Avvicinamento interrotto o passaggio basso'), t('Passaggio basso'), campo_manovra_testo($m));
        ci_testo($im, 'sans', cs_corpo('sans', $testo, 11.5, 9, $W - 30), $X + 30, $y + 2, '#e8eef3', $testo, $W - 30);
        $y += 27;
    }
    if ($manovre) $y += 4;
    $meta = intdiv($W, 2) - 8;                              // due valori brevi di fila stanno sulla stessa riga
    $breve = fn(?array $r) => $r && cs_corpo('sansb', $r[1], 12, 12, $meta, true) && cs_corpo('sans', mb_strtoupper($r[0]), 9, 9, $meta, true);
    for ($i = 0; $i < count($righe) && $y + 34 <= $fondo; $i++) {
        imagefilledrectangle($im, $X, $y - 12, $X + $W, $y - 12, ci_colore($im, '#1c2733'));
        $fila = $breve($righe[$i]) && $breve($righe[$i + 1] ?? null) ? [$righe[$i], $righe[++$i]] : [$righe[$i]];
        foreach ($fila as $n => [$et, $val]) {
            $x = $X + $n * ($meta + 16);
            ci_testo($im, 'sans', 9, $x, $y + 3, '#7d8c99', mb_strtoupper($et), $W);
            ci_testo($im, 'sansb', cs_corpo('sansb', $val, 12, 10, $W), $x, $y + 22, '#e8eef3', $val, $W);
        }
        $y += 41;
    }
    $nota = campo_scheda_nota($p['tel']);
    if ($nota !== '' && $y + 20 < $fondo) ci_testo($im, 'sans', cs_corpo('sans', $nota, 9.5, 8, $W), $X, $y + 4, '#7d8c99', $nota, $W);
    // Profili: quota e velocita', stesso asse del tempo
    $t0 = $p['punti'][0][0]; $t1 = max($t0 + 60, end($p['punti'])[0]);
    $zona = [];
    foreach ($p['punti'] as $i => $x) {
        if (!cs_dentro($campo, $x)) continue;
        if ($zona && $i && cs_dentro($campo, $p['punti'][$i - 1])) $zona[count($zona) - 1][1] = $x[0];
        else $zona[] = [$x[0], $x[0]];
    }
    $gx = 84; $gw = ($foto ? CS_ML : CS_L - 28) - $gx; $gy = CS_TESTA + CS_MA + 64;
    if ($foto) {                                            // la foto del modello, accanto ai profili
        [$src, $did, $fonte] = $foto;
        $k = min($W / imagesx($src), 346 / imagesy($src));
        $w2 = (int)(imagesx($src) * $k); $h2 = (int)(imagesy($src) * $k);
        imagecopyresampled($im, $src, $X, $gy, 0, 0, $w2, $h2, imagesx($src), imagesy($src));
        ci_testo($im, 'sans', 9.5, $X, $gy + $h2 + 18, '#9aa9b7', "$did {$p['model_t']}, " . t('non l\'esemplare') . " · © $fonte", $W);
    }
    cs_profilo($im, array_map(fn($x) => [$x[0], $x[3] === null ? $campo['quota'] : max(0, $x[3]), $x[3] === null], $p['punti']), $gx, $gy, $gw, 170, CS_QUOTA,
        t('Quota sul mare, ft') . ($p['qnh'] ? '' : ' (' . t('non corretta per la pressione') . ')'), $t0, $t1, $zona, $manovre, false);
    $gy2 = $gy + 170 + 50;
    cs_profilo($im, array_map(fn($x) => [$x[0], $x[4], $x[3] === null], $p['punti']), $gx, $gy2, $gw, 130, CS_VELOCITA, t('Velocità al suolo, kt'), $t0, $t1, $zona, $manovre, true);
    $prima = -99;
    foreach ($manovre as $n => $m) {                        // i numeri in cima al primo riquadro, senza sovrapporsi
        $x = max($gx + ($m['t'] - $t0) / ($t1 - $t0) * $gw, $prima + 25);
        cs_numero($im, $n + 1, $prima = $x, $gy - 2);
    }
    ci_testo($im, 'sans', 10, $gx, $gy2 + 130 + 40, '#7d8c99', t('Fascia azzurra: dentro la zona. Cerchi vuoti: a terra. ≈ probabile.'), $gw);
    // da riga di comando l'indirizzo del sito non si sa, salvo quello degli avvisi
    $sito = rtrim(PHP_SAPI !== 'cli' ? condividi_base() : (defined('TELEGRAM_URL_SITO') ? (string)TELEGRAM_URL_SITO : ''), '/');
    ci_testo($im, 'mono', 10, 28, CS_A - 14, '#7d8c99', ($sito !== '' ? preg_replace('#^https?://#', '', $sito) . '/campo.php · ' : '') . t('dati ADS-B pubblici') . ' (adsb.fi) · ' . t('manovre ricavate dalla traccia, non certe'), CS_L - 56);
    return $im;
}

function campo_scheda_png(array $campo, array $p): string {
    ob_start();
    imagepng(campo_scheda_immagine($campo, $p), null, 6);
    return (string)ob_get_clean();
}
