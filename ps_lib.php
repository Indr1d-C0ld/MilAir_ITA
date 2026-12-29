<?php
/**
 * Foto reali dei contatti da Planespotters.net e, dove non ne ha, da
 * Airport-Data.com. La regola e' quella delle condizioni d'uso dell'API di
 * Planespotters (https://www.planespotters.net/photo/api), applicata a
 * entrambe le fonti:
 *
 *  - qui si chiede solo il JSON, presentandosi con nome e contatto
 *    (PLANESPOTTERS_CONTATTO, in planespotters_secrets.php: vuoto = spento);
 *  - la risposta resta in RAM al massimo 24 ore, anche quando dice «nessuna
 *    foto», cosi' ogni hex costa a ciascuna fonte al piu' una richiesta al giorno;
 *  - le immagini NON si scaricano e NON si salvano: le pagine passano al
 *    browser gli indirizzi cosi' come arrivano, e la miniatura e' un link alla
 *    pagina della foto, con accanto il nome del fotografo.
 */
require_once __DIR__ . '/percorsi.php';
if (is_file(__DIR__ . '/planespotters_secrets.php')) require_once __DIR__ . '/planespotters_secrets.php';

const PS_VERSIONE = '1.1';
const PS_CACHE = 2;               // cambia quando cambia la forma della risposta in RAM: le vecchie si ignorano
const PS_DURATA = 86400;          // massimo consentito per le risposte dell'API
const PS_RITENTA_ERRORE = 900;    // un errore di rete non vale un giorno intero
const PS_MAX_ORA = 400;           // richieste all'ora verso le due fonti, in tutto: «reasonable limits»

function ps_attivo(): bool {
    return defined('PLANESPOTTERS_CONTATTO') && trim((string)PLANESPOTTERS_CONTATTO) !== '' && function_exists('curl_init');
}

/**
 * Un indirizzo che arriva da un'API si usa solo se e' https e di una delle due
 * fonti: planespotters.net, plnspttrs.net (da cui serve le miniature),
 * airport-data.com.
 */
function ps_url_valido($url): bool {
    if (!is_string($url) || strlen($url) > 400) return false;
    $p = parse_url($url);
    $host = strtolower($p['host'] ?? '');
    if (($p['scheme'] ?? '') !== 'https') return false;
    foreach (['planespotters.net', 'plnspttrs.net', 'airport-data.com'] as $d) {
        if ($host === $d || str_ends_with($host, '.' . $d)) return true;
    }
    return false;
}

function ps_file_cache(string $hex): string {
    return MILAIR_RAM . '/cache/planespotters/' . $hex . '.json';
}

/** Non piu' di PS_MAX_ORA richieste nuove all'ora verso l'API, chiunque le provochi. */
function ps_sotto_il_limite(): bool {
    $dir = MILAIR_RAM . '/cache/planespotters';
    $ora = gmdate('YmdH');
    if (random_int(1, 50) === 1) {
        foreach (glob("$dir/.ora-*") ?: [] as $v) if (!str_contains($v, "-$ora")) @unlink($v);
        cache_contieni($dir, 8 * 1048576, PS_DURATA);      // le risposte scadute, e un tetto
    }
    // un visitatore da solo non esaurisce le richieste di tutti
    return contatore_sotto("$dir/.ora-$ora-" . chiave_visitatore(), intdiv(PS_MAX_ORA, 2), 1, true) && contatore_sotto("$dir/.ora-$ora", PS_MAX_ORA, 1, true);
}

/** Una richiesta a una delle due API: [stato HTTP, JSON decodificato o null]. */
function ps_chiedi(string $url): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_USERAGENT => 'MilAirITA/' . PS_VERSIONE . ' (+' . trim((string)PLANESPOTTERS_CONTATTO) . ')',
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
    ]);
    $corpo = curl_exec($ch);
    $stato = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$stato, $corpo === false ? null : json_decode($corpo, true)];
}

/** Planespotters.net: [foto o null, true se la risposta e' definitiva]. */
function ps_da_planespotters(string $hex): array {
    [$stato, $dati] = ps_chiedi('https://api.planespotters.net/pub/photos/hex/' . $hex);
    if ($stato !== 200 || !is_array($dati) || !isset($dati['photos']) || !is_array($dati['photos'])) return [null, false];
    $p = $dati['photos'][0] ?? null;
    if (!is_array($p) || !ps_url_valido($p['thumbnail']['src'] ?? null) || !ps_url_valido($p['link'] ?? null)) return [null, true];
    $grande = $p['thumbnail_large']['src'] ?? null;
    return [[
        'thumb' => $p['thumbnail']['src'],
        'thumb_large' => ps_url_valido($grande) ? $grande : $p['thumbnail']['src'],
        'link' => $p['link'],
        'fotografo' => mb_substr(trim((string)($p['photographer'] ?? '')), 0, 80),
        'fonte' => 'Planespotters.net',
    ], true];
}

/** Airport-Data.com (https://airport-data.com/api/doc): stessa forma, miniatura unica. */
function ps_da_airport_data(string $hex): array {
    [$stato, $dati] = ps_chiedi('https://airport-data.com/api/ac_thumb.json?m=' . $hex . '&n=1');
    if ($stato === 404) return [null, true];
    if ($stato !== 200 || !is_array($dati) || !isset($dati['data']) || !is_array($dati['data'])) return [null, false];
    $p = $dati['data'][0] ?? null;
    if (!is_array($p) || !ps_url_valido($p['image'] ?? null) || !ps_url_valido($p['link'] ?? null)) return [null, true];
    return [[
        'thumb' => $p['image'],
        'thumb_large' => $p['image'],
        'link' => $p['link'],
        'fotografo' => mb_substr(trim((string)($p['photographer'] ?? '')), 0, 80),
        'fonte' => 'Airport-Data.com',
    ], true];
}

/** Quello che si sa gia' in RAM: ['foto' => foto o null], oppure null se va chiesto alle fonti. */
function ps_dalla_cache(string $hex): ?array {
    $c = json_decode((string)@file_get_contents(ps_file_cache(strtoupper(trim($hex)))), true);
    return is_array($c) && ($c['v'] ?? 0) === PS_CACHE && isset($c['quando']) && time() - (int)$c['quando'] < (int)($c['dura'] ?? PS_DURATA)
        ? ['foto' => $c['foto'] ?? null] : null;
}

/** Si puo' chiedere la foto di questo contatto? Un indirizzo condiviso (000001...) non e' un esemplare: sarebbe di un altro. */
function ps_ammesso(string $hex): bool {
    return ps_attivo() && preg_match('/^[0-9A-F]{6}$/i', trim($hex)) && !hex_condiviso($hex);
}

/**
 * La foto di un velivolo: ['thumb','thumb_large','link','fotografo','fonte']
 * oppure null. Prima Planespotters, poi Airport-Data se il primo non ne ha.
 * Puo' aspettare la rete fino a 16 secondi: le pagine usano ps_dalla_cache() e il resto lo
 * chiede il browser a foto_ps.php.
 */
function ps_foto(string $hex): ?array {
    $hex = strtoupper(trim($hex));
    if (!ps_ammesso($hex)) return null;
    if ($nota = ps_dalla_cache($hex)) return $nota['foto'];
    if (!ps_sotto_il_limite()) return null;
    $file = ps_file_cache($hex);

    [$foto, $definitiva] = ps_da_planespotters($hex);
    if (!$foto && ps_sotto_il_limite()) {
        [$foto, $def2] = ps_da_airport_data($hex);
        $definitiva = $foto ? true : ($definitiva && $def2);
    } elseif (!$foto) {
        $definitiva = false;
    }
    @mkdir(dirname($file), 0775, true);
    @file_put_contents($file, json_encode(['v' => PS_CACHE, 'quando' => time(), 'dura' => $definitiva ? PS_DURATA : PS_RITENTA_ERRORE, 'foto' => $foto]), LOCK_EX);
    return $foto;
}

/**
 * La foto per chi la chiede da fuori (foto_ps.php, api.php): un hex mai visto si cerca presso le
 * fonti solo se e' un nostro contatto, cosi' nessuno le interroga a piacere con il nostro nome.
 */
function ps_foto_contatto(string $hex): ?array {
    $hex = strtoupper(trim($hex));
    if (!ps_attivo() || !preg_match('/^[0-9A-F]{6}$/', $hex)) return null;
    if (!is_file(ps_file_cache($hex))) {
        try {
            $db = new SQLite3(EVENTS_DB_PATH, SQLITE3_OPEN_READONLY);
            $db->busyTimeout(3000);
            $q = $db->prepare('SELECT 1 FROM aircraft WHERE upper(hex) = :h LIMIT 1');
            $q->bindValue(':h', $hex, SQLITE3_TEXT);
            $noto = (bool)$q->execute()->fetchArray();
            $db->close();
        } catch (Throwable $e) {
            return null;
        }
        if (!$noto) return null;
    }
    return ps_foto($hex);
}
