<?php
// api.php - I dati della piattaforma in JSON, per l'app Android: api.php?r=RISORSA. Le funzioni
// sono quelle delle pagine (*_lib.php); qui si sceglie solo che cosa mandare e a chi.
//
//   risposta   {"ok":true,"dati":...} oppure {"ok":false,"codice":"...","errore":"..."}
//   istanti    secondi dal 1970 (UTC); la lingua dei testi segue Accept-Language
//   accesso    intestazione X-MilAir-Token, la chiave data da `accedi` (token_lib.php). Mai il
//              cookie del sito: cosi' una pagina di altri non puo' far scrivere nulla (niente CSRF)
//   app        X-MilAir-App e' obbligatoria: un browser non la manda da solo a un altro sito
//   risorse    API_LETTURE (GET) e API_SCRITTURE (POST), in fondo: `diario_cartina`, per dire, da'
//              i voli di un giorno del Diario con i loro tratti, gli stessi della pagina e del canale
declare(strict_types=1);
require_once __DIR__ . '/percorsi.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/token_lib.php';
require_once __DIR__ . '/geo_lib.php';
require_once __DIR__ . '/watchlist_lib.php';

const API_VERSIONE = 1;
const API_RICHIESTE_MINUTO = 240;        // per visitatore, tutte le risorse insieme
const API_PER_PAGINA = 50;
const API_PER_PAGINA_MAX = 200;

final class ApiErrore extends RuntimeException {
    public function __construct(public readonly int $stato, public readonly string $codice, string $messaggio) { parent::__construct($messaggio); }
}

// ---------------------------------------------------------------------------
// Ingresso
// ---------------------------------------------------------------------------

/** Parametro GET o POST come testo; un array vale come assente. */
function api_testo(string $nome, string $altrimenti = ''): string {
    $v = $_POST[$nome] ?? $_GET[$nome] ?? null;
    return is_string($v) ? trim($v) : $altrimenti;
}
function api_scelta(string $nome, array $ammessi, string|int $altrimenti): string|int {
    $v = api_testo($nome);
    foreach ($ammessi as $a) if ((string)$a === $v) return $a;
    return $altrimenti;
}
function api_hex(): string {
    $h = strtolower(api_testo('hex'));
    if (!preg_match('/^[0-9a-f]{6}$/', $h)) throw new ApiErrore(400, 'hex', t('Indirizzo ICAO non valido.'));
    return $h;
}
function api_pagina(): int {
    return max(1, (int)api_testo('pagina', '1'));
}
function api_richiedi(string $ruolo): void {
    if ((ROLE_RANK[current_role()] ?? 0) >= ROLE_RANK[$ruolo]) return;
    if (!is_logged_in()) throw new ApiErrore(401, 'accesso', t('Serve l\'accesso.'));
    throw new ApiErrore(403, 'permessi', t('Permessi insufficienti.'));
}

/** events.db in sola lettura, una volta per richiesta. */
function api_db(): SQLite3 {
    static $db = null;
    if (!$db) {
        $db = new SQLite3(EVENTS_DB_PATH, SQLITE3_OPEN_READONLY);
        $db->enableExceptions(true);
        $db->busyTimeout(5000);
    }
    return $db;
}
function api_epoch(?string $utc): ?int {
    if (!$utc) return null;
    $t = strtotime(str_replace(' UTC', '', $utc) . ' UTC');
    return $t === false ? null : $t;
}
function api_num(mixed $v): int|float|null {
    return is_int($v) || is_float($v) ? $v : (is_numeric($v) ? $v + 0 : null);
}
function api_vuoto(mixed $v): ?string {
    $v = trim((string)$v);
    return $v === '' ? null : $v;
}
/** In archivio «a terra» e' il testo True o False: (bool)'False' in PHP e' vero. */
function api_a_terra(mixed $v): bool {
    return in_array(strtolower((string)$v), ['true', '1'], true);
}
/** Un oggetto JSON anche quando e' vuoto. */
function api_mappa(array $a): object {
    return (object)$a;
}
/** Senza le chiavi nulle: una lista di migliaia di contatti pesa molto meno. */
function api_snello(array $a): array {
    return array_filter($a, fn($v) => $v !== null && $v !== false);
}
function api_aeroporto(?string $icao): ?array {
    if (!$icao) return null;
    $a = aeroporti()[$icao] ?? null;
    return ['icao' => $icao, 'nome' => base_nome($icao), 'lat' => $a ? (float)$a[4] : null, 'lon' => $a ? (float)$a[5] : null];
}

// ---------------------------------------------------------------------------
// Letture
// ---------------------------------------------------------------------------

function api_stato(): array {
    require_once __DIR__ . '/mappa_lib.php';
    require_once __DIR__ . '/ps_lib.php';
    $s = stato_raccolta();
    $u = current_user();
    $campo = campo_conf();
    $db = api_db();
    $liste = [];
    foreach (watchlist_gruppi($db) as $g) {
        $liste[] = ['nome' => $g['label'], 'etichetta' => watchlist_etichetta($g['label']), 'natura' => watchlist_natura($g['natura']),
                    'colore' => $g['colore'], 'fascia' => (int)($g['fascia'] ?? WATCHLIST_FASCIA), 'attiva' => (bool)$g['enabled']];
    }
    return [
        'versione' => API_VERSIONE,
        'ora' => time(),
        'utente' => $u ? ['nome' => $u['display_name'], 'ruolo' => $u['role']] : null,
        'raccolta' => ['ultimo' => api_epoch($s['ultimo']), 'oggi' => $s['oggi'], 'in_volo' => count(posizioni_vive())],
        'avvisi_non_letti' => $u ? get_unread_alert_count() : 0,
        'moduli' => ['campo' => $campo ? ['icao' => $campo['icao'], 'nome' => $campo['nome']] : null,
                     'stazione' => stazione_visibile(), 'foto' => ps_attivo()],
        'liste' => $liste,
    ];
}

function api_mappa_contatti(): array {
    require_once __DIR__ . '/mappa_lib.php';
    require_once __DIR__ . '/table_lib.php';
    [$g] = api_scelte('mappa');
    $da = $g ? time() - $g * 86400 : 0;
    $righe = [];
    foreach (mappa_contatti(api_db()) as $m) {
        $ultimo = api_epoch($m['last_seen_utc']) ?? 0;
        if ($ultimo < $da) continue;
        $righe[] = api_snello([
            'hex' => $m['hex'], 'cs' => api_vuoto($m['callsign']), 'reg' => api_vuoto($m['reg']), 'modello' => api_vuoto($m['model_t']),
            'lat' => round((float)$m['lat'], 5), 'lon' => round((float)$m['lon'], 5), 'ft' => api_num($m['alt_ft']), 'kt' => api_num($m['gs_kt']),
            'prua' => api_num($m['track']), 'terra' => api_a_terra($m['ground']), 'squawk' => api_vuoto($m['squawk']), 'ultimo' => $ultimo,
            'paese' => $m['country'], 'rarita' => $m['rarity'], 'lista' => api_vuoto($m['interest']) ?? ($m['wl']['lista'] ?? null),
            'interesse' => !empty($m['interest']), 'vivo' => (bool)$m['live'], 'cs_vecchio' => (bool)$m['cs_vecchio'],
            'categoria' => ($c = getAircraftCategory($m['model_t'])) === 'aereo' ? null : $c,   // per la sagoma: elicottero, drone o niente
        ]);
    }
    return ['ora' => time(), 'contatti' => $righe];
}

/** Le sole posizioni dei voli in corso, da chiedere spesso: [epoch, lat, lon, ft, kt, prua]. */
function api_vivi(): array {
    require_once __DIR__ . '/mappa_lib.php';
    return ['ora' => time(), 'pos' => api_mappa(array_filter(posizioni_vive(), fn($p) => is_array($p) && time() - (int)$p[0] < 300))];
}

/** Punti [epoch, lat, lon, ft, kt, prua, fitta]. */
function api_traccia(): array {
    require_once __DIR__ . '/condividi_lib.php';
    $hex = api_hex();
    $ore = max(0, min(24 * 3660, (int)api_testo('ore', '24')));
    $da = (int)api_testo('da');
    $a = (int)api_testo('a');
    $cs = nominativo_valido(api_testo('cs'));
    $punti = [];
    foreach (traccia_punti(api_db(), $hex, $da > 0 ? $da : ($ore ? time() - $ore * 3600 : 0), hex_condiviso($hex) ? $cs : null) as $p) {
        if ($a > 0 && $p['t'] > $a) break;
        $punti[] = [$p['t'], round((float)$p['lat'], 5), round((float)$p['lon'], 5), api_num($p['alt_ft']), api_num($p['gs_kt']), api_num($p['track']), $p['fitta']];
    }
    // mescolata: un indirizzo condiviso senza nominativo mette insieme velivoli diversi, da non unire con una linea
    return ['punti' => $punti, 'mescolata' => hex_condiviso($hex) && $cs === null];
}

/** La tabella: gli stessi filtri di index.php (table_params), una pagina alla volta. */
function api_contatti(): array {
    require_once __DIR__ . '/table_lib.php';
    $get = array_merge($_GET, ($p = api_testo('periodo')) !== '' && in_array($p, ['today', 'week', 'month', 'year', 'all'], true) ? [$p => '1'] : []);
    $dati = table_load(api_db(), table_params($get));
    // ricerca libera, comoda da telefono: nominativo, marche, hex, modello, operatore o nota
    $righe = $dati['rows'];
    if (($q = api_testo('q')) !== '') {
        $righe = array_values(array_filter($righe, function ($r) use ($q) {
            foreach (['hex', 'callsign', 'reg', 'model_t', 'operator'] as $c) if (stripos((string)($r[$c] ?? ''), $q) === 0) return true;
            return stripos($r['combined_note'], $q) !== false;
        }));
    }
    $preferiti = array_flip($dati['favoritesHex']);
    if (api_testo('preferiti') === '1') $righe = array_values(array_filter($righe, fn($r) => isset($preferiti[$r['hex']])));
    $per = max(10, min(API_PER_PAGINA_MAX, (int)api_testo('per', (string)API_PER_PAGINA)));
    $pagine = max(1, (int)ceil(count($righe) / $per));
    $pagina = min(api_pagina(), $pagine);
    $out = [];
    foreach (array_slice($righe, ($pagina - 1) * $per, $per) as $r) {
        $out[] = api_snello([
            'hex' => $r['hex'], 'cs' => api_vuoto($r['callsign']), 'reg' => api_vuoto($r['reg']), 'modello' => api_vuoto($r['model_t']),
            'primo' => api_epoch($r['ident_first_seen']), 'ultimo' => api_epoch($r['ident_last_seen']),
            'giorni' => (int)$r['total_days'], 'paese' => $r['country'], 'operatore' => $r['operator'], 'categoria' => $r['category'],
            'rarita' => $r['rarity'] ?: 'Common', 'lista' => $r['interest'] ?? ($r['watch']['lista'] ?? null), 'interesse' => $r['interest'] !== null,
            'squawk' => api_vuoto($r['last_squawk']), 'emergenza' => $r['squawk_is_emergency'], 'segno' => api_vuoto($r['marker_emoji']),
            'nota' => api_vuoto($r['combined_note']), 'preferito' => isset($preferiti[$r['hex']]), 'nuovo' => $r['is_new_today'], 'corretto' => $r['has_override'],
        ]);
    }
    return ['totale' => count($righe), 'pagina' => $pagina, 'pagine' => $pagine, 'paesi' => array_values($dati['availableCountries']), 'righe' => $out];
}

function api_contatto(): array {
    require_once __DIR__ . '/scheda_lib.php';
    $hex = api_hex();
    $s = scheda_dati(api_db(), $hex, false);
    if (!$s) throw new ApiErrore(404, 'assente', t('Contatto non in archivio.'));
    $a = $s['a'];
    $voci = watchlist_voci(api_db(), $hex, $a['reg'] ?? null);
    $lista = api_vuoto($a['interest'] ?? null) ?? ($voci[0]['label'] ?? null);
    $icona = array_values($s['immagini'])[0] ?? null;
    return [
        'hex' => $hex, 'nome' => $s['nome'], 'condiviso' => hex_condiviso($hex), 'cs' => api_vuoto($a['callsign']), 'reg' => api_vuoto($a['reg']), 'modello' => api_vuoto($a['model_t']),
        'corretto' => $s['corretto'], 'paese' => $s['paese'], 'operatore' => $s['operatore'], 'operatore_origine' => $s['operatore'] ? operatorOriginLabel((string)$s['operatoreOrigine']) : null,
        'logo' => $s['logoOperatore'], 'rarita' => $s['rarita'], 'rarita_spiegazione' => rarita_spiegazione($s['rarita']),
        'squawk' => api_vuoto($s['squawk']), 'emergenza' => isset(SCHEDA_SQUAWK_EMERGENZA[$s['squawk']]) ? t(SCHEDA_SQUAWK_EMERGENZA[$s['squawk']]) : null,
        'segno' => $s['contrassegno'], 'preferito' => $s['preferito'] !== null, 'nota' => api_vuoto($s['nota']), 'note_auto' => $s['noteAuto'],
        'lista' => $lista, 'lista_etichetta' => $lista ? watchlist_etichetta($lista) : null, 'interesse' => !empty($a['interest']), 'lista_perche' => api_vuoto(watchlist_perche($lista)),
        // attribuzioni, spesso presunte, solo per gli analisti: a chi non ha un account la prima voce e il suo gruppo, come in scheda.php
        'watchlist' => array_map(fn($v) => !is_logged_in() ? ['gruppo' => watchlist_etichetta($v['label'])] : ['gruppo' => watchlist_etichetta($v['label']), 'operatore' => api_vuoto($v['operatore']), 'tipo' => api_vuoto($v['tipo']),
            'note' => api_vuoto($v['note']), 'da_verificare' => $v['affidabilita'] === 'da_verificare',
            'link' => preg_match('#^https?://#i', (string)$v['link']) ? $v['link'] : null], is_logged_in() ? $voci : array_slice($voci, 0, 1)),
        'immagini' => array_map(fn($n, $u) => ['nome' => $n, 'url' => $u], array_keys($s['immagini']), array_values($s['immagini'])), 'icona' => $icona,
        'primo' => $s['primo'] ?: null, 'ultimo' => $s['ultimo'] ?: null, 'giorni_visti' => (int)$a['seen_count'], 'giorni_di_fila' => (int)$a['max_consecutive_days'],
        'registrazioni' => (int)$s['tot']['n'], 'ft_max' => api_num($s['tot']['alt']), 'kt_max' => api_num($s['tot']['gs']),
        'giorni_attivi_90' => $s['giorniAttivi90'], 'per_ora' => $s['perOra'], 'per_giorno' => api_mappa($s['giorni']),
        'lat' => api_num($s['datiMappa']['lat']), 'lon' => api_num($s['datiMappa']['lon']), 'prua' => api_num($s['datiMappa']['prua']),
        'in_volo' => $s['inVolo'] ? ['t' => $s['inVolo']['t'], 'lat' => $s['inVolo']['lat'], 'lon' => $s['inVolo']['lon'], 'ft' => $s['inVolo']['alt'], 'kt' => $s['inVolo']['gs'], 'prua' => $s['inVolo']['prua']] : null,
        'ultime' => array_map(fn($r) => ['t' => api_epoch($r['first_seen_utc']), 'cs' => api_vuoto($r['callsign']), 'lat' => api_num($r['lat']), 'lon' => api_num($r['lon']),
            'ft' => api_num($r['alt_ft']), 'kt' => api_num($r['gs_kt']), 'squawk' => api_vuoto($r['squawk']), 'terra' => api_a_terra($r['ground'])], $s['ultime']),
        'identita' => array_map(fn($r) => ['cs' => api_vuoto($r['callsign']), 'reg' => api_vuoto($r['reg']), 'modello' => api_vuoto($r['model_t']),
            'primo' => api_epoch($r['first_seen_utc']), 'ultimo' => api_epoch($r['last_seen_utc'])], $s['identita']),
        'voli_totali' => $s['numVoli'],
        'voli' => array_map(fn($r) => ['inizio' => (int)$r['inizio'], 'fine' => (int)$r['fine'], 'punti' => (int)$r['punti'],
            'da' => api_aeroporto($r['da'] ?? null), 'da_certo' => (bool)($r['da_certo'] ?? 0), 'a' => api_aeroporto($r['a'] ?? null), 'a_certo' => (bool)($r['a_certo'] ?? 0),
            'nostri_min' => $s['daNoi'][(int)$r['inizio']] ?? null], $s['voli']),
        'schemi' => array_map(fn($r) => ['tipo' => $r['tipo'], 'nome' => $s['nomiSchema'][$r['tipo']] ?? $r['tipo'], 't' => api_epoch($r['rilevato_utc']), 'lat' => api_num($r['lat']), 'lon' => api_num($r['lon']),
            'raggio_nm' => api_num($r['raggio_nm']), 'minuti' => api_num($r['minuti']), 'ft' => api_num($r['quota_ft']), 'zona' => api_vuoto($r['zona'])], $s['schemi']),
        'avvisi' => array_map(fn($r) => ['t' => api_epoch($r['created_at']), 'tipo' => $r['alert_type'], 'titolo' => $r['title'], 'letto' => (bool)$r['is_read']], $s['alert']),
        'anomalie' => array_map(fn($r) => ['t' => api_epoch($r['rilevata_utc']), 'tipo' => $r['tipo'], 'nome' => anomalie_tipo($r['tipo']), 'motivo' => anomalie_motivo($r['motivo'])], $s['anomalie']),
        'pagina' => base_pubblica() . 'scheda.php?hex=' . $hex,
    ];
}

/** La foto reale: l'app la scarica dalla fonte, con il nome del fotografo e il link (ps_lib.php). */
function api_foto(): ?array {
    require_once __DIR__ . '/ps_lib.php';
    return ps_foto_contatto(api_hex());
}

function api_schemi(): array {
    require_once __DIR__ . '/elenchi_lib.php';
    [$giorni, $tipo, $q] = api_scelte('schemi');
    $s = schemi_dati(api_db(), $tipo, $giorni, $q);
    return [
        'conta' => api_mappa($s['conta']), 'velivoli' => $s['velivoliTutti'] ?? count($s['velivoli']), 'troppi' => $s['troppi'],
        'posti' => array_values(array_map(fn($p) => ['n' => $p['n'], 'velivoli' => count($p['hex']), 'lat' => $p['lat'] / $p['n'], 'lon' => $p['lon'] / $p['n']], $s['posti'])),
        'righe' => array_map(fn($r) => api_snello(['id' => (int)$r['id'], 't' => api_epoch($r['rilevato_utc']), 'hex' => $r['hex'], 'tipo' => $r['tipo'], 'lat' => api_num($r['lat']), 'lon' => api_num($r['lon']),
            'raggio_nm' => api_num($r['raggio_nm']), 'minuti' => api_num($r['minuti']), 'ft' => api_num($r['quota_ft']), 'zona' => api_vuoto($r['zona']), 'nota' => api_vuoto(schema_nota($r['nota'])),
            'cs' => api_vuoto($r['callsign'] ?: $r['callsign_ora']), 'reg' => api_vuoto($r['reg']), 'modello' => api_vuoto($r['model_t']), 'operatore' => $r['operatore'], 'lista' => api_vuoto($r['interest'])]), $s['righe']),
    ];
}

function api_notam(): array {
    require_once __DIR__ . '/mappa_lib.php';
    $n = mappa_notam(api_db());
    return ['ultimo' => api_epoch($n['ultimo']), 'aree' => array_map(fn($r) => api_snello([
        'id' => (int)$r['id'], 'tipo' => $r['area_type'], 'lat' => api_num($r['lat']), 'lon' => api_num($r['lon']), 'raggio_nm' => api_num($r['radius_nm']), 'poligono' => $r['polygon'] ?? null,
        'sigla' => api_vuoto($r['reference']), 'significato' => api_vuoto($r['meaning']), 'testo' => api_vuoto($r['notam_text']), 'validita' => api_vuoto($r['validity']),
        'da_fl' => api_vuoto($r['fl_lower']), 'a_fl' => api_vuoto($r['fl_upper'])]), $n['aree'])];
}

function api_basi(): array {
    require_once __DIR__ . '/elenchi_lib.php';
    [$giorni, $tipo, $base] = api_scelte('basi');
    $b = basi_dati($giorni, $tipo, $base);
    return [
        'base' => api_aeroporto($base ?: null),
        'voli' => (int)$b['tot']['n'], 'con_partenza' => (int)$b['tot']['da'], 'con_arrivo' => (int)$b['tot']['a'], 'locali' => (int)$b['tot']['loc'], 'velivoli' => (int)$b['tot']['hex'],
        'basi' => array_map(fn($r) => api_aeroporto($r['ap']) + ['partenze' => (int)$r['partenze'], 'arrivi' => (int)$r['arrivi'], 'velivoli' => (int)$r['velivoli'], 'certi' => (int)$r['certi']], array_slice($b['basi'], 0, 150)),
        'rotte' => array_map(fn($r) => ['da' => api_aeroporto($r['da']), 'a' => api_aeroporto($r['a']), 'n' => (int)$r['n'], 'velivoli' => (int)$r['velivoli'], 'certi' => (int)$r['certi']], array_slice($b['rotte'], 0, 150)),
        'ultimi' => array_map(fn($r) => ['hex' => $r['hex'], 'cs' => api_vuoto($r['cs']), 'reg' => api_vuoto($r['reg']), 'modello' => api_vuoto($r['model_t']), 'lista' => api_vuoto($r['interest']),
            'inizio' => (int)$r['inizio'], 'fine' => (int)$r['fine'], 'da' => api_aeroporto($r['da']), 'da_certo' => (bool)$r['da_certo'], 'a' => api_aeroporto($r['a']), 'a_certo' => (bool)$r['a_certo']], array_slice($b['voli'], 0, 100)),
    ];
}

function api_gps(): array {
    require_once __DIR__ . '/elenchi_lib.php';
    $g = gps_dati(...api_scelte('gps'));
    return [
        'ore' => (int)$g['tot']['ore'], 'passaggi' => (int)$g['tot']['passaggi'], 'scarsi' => (int)$g['tot']['scarsi'], 'dal' => $g['tot']['dal'] ? (int)$g['tot']['dal'] * 3600 : null,
        'celle' => $g['celle'],   // [lat, lon, aerei, scarsi, persi, livello]
        'episodi' => array_map(fn($r) => ['t' => (int)$r['ora'] * 3600, 'lat' => api_num($r['lat']), 'lon' => api_num($r['lon']), 'aerei' => (int)$r['aerei'], 'scarsi' => (int)$r['scarsi'], 'persi' => (int)$r['persi'], 'livello' => (int)$r['livello']], $g['episodi']),
        'troppi' => $g['troppi'],
    ];
}

/** Le posizioni di ogni registrazione, sommate in caselle: [lat, lon, n]. */
function api_calore(): array {
    [$giorni, $hex] = api_scelte('calore');
    $passo = 0.1;
    $st = api_db()->prepare('SELECT CAST(ROUND(lat / :p) AS INTEGER), CAST(ROUND(lon / :p) AS INTEGER), COUNT(*) FROM main.events
        WHERE lat IS NOT NULL AND lon IS NOT NULL' . ($giorni ? ' AND first_seen_utc >= :da' : '') . ($hex !== '' ? ' AND hex = :h' : '') . ' GROUP BY 1, 2');
    $st->bindValue(':p', $passo);
    if ($giorni) $st->bindValue(':da', gmdate('Y-m-d H:i:s', time() - $giorni * 86400));
    if ($hex !== '') $st->bindValue(':h', $hex);
    $r = $st->execute();
    $celle = [];
    while ($x = $r->fetchArray(SQLITE3_NUM)) $celle[] = [round($x[0] * $passo, 1), round($x[1] * $passo, 1), $x[2]];
    return ['passo' => $passo, 'celle' => $celle];
}

function api_statistiche(): array {
    require_once __DIR__ . '/stats_lib.php';
    $s = stats_dati(api_db(), ...api_scelte('statistiche'));
    unset($s['dbSizeBytes'], $s['hexs'], $s['countryCounts']);
    foreach (['altBins', 'topOperators'] as $k) $s[$k] = api_mappa($s[$k] ?? []);     // oggetti anche quando sono vuoti
    return $s;
}

/** Tutte le tracce di un giorno del Diario, per la cartina (la stessa del portale). */
function api_diario_cartina(): array {
    require_once __DIR__ . '/riepilogo_lib.php';
    $g = api_testo('giorno');
    $r = diary_valid_day($g) && api_db()->querySingle("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'diary_days'") ? diary_get(api_db(), $g) : null;
    if (!$r || (!is_admin_corrente() && !(int)$r['published'])) throw new ApiErrore(404, 'assente', t('Voce non trovata.'));
    $c = riepilogo_cartina(api_db(), $g);
    return ['voli' => array_map('api_snello', $c['voli']), 'punti' => array_map('api_snello', $c['punti']), 'schemi' => $c['schemi']];
}

function api_diario(): array {
    require_once __DIR__ . '/diary_lib.php';
    $db = api_db();
    $tutto = is_admin_corrente();                                  // le bozze solo all'admin
    $ha = (bool)$db->querySingle("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'diary_days'");
    if (($g = api_testo('giorno')) !== '') {
        $r = $ha && diary_valid_day($g) ? diary_get($db, $g) : null;
        if (!$r || (!$tutto && !(int)$r['published'])) throw new ApiErrore(404, 'assente', t('Voce non trovata.'));
        return ['giorno' => $r['day'], 'pubblicato' => (bool)$r['published'], 'testo' => api_vuoto($r['narrative_md'] ?? ''), 'modello' => api_vuoto($r['narrative_model'] ?? ''),
                'sintesi' => json_decode((string)$r['digest_json'], true) ?: null];
    }
    $dove = $tutto ? '' : ' WHERE published = 1';
    $totale = $ha ? (int)$db->querySingle('SELECT COUNT(*) FROM diary_days' . $dove) : 0;
    $pagine = max(1, (int)ceil($totale / API_PER_PAGINA));
    $pagina = min(api_pagina(), $pagine);
    $righe = [];
    $r = $ha ? $db->query("SELECT day, published, digest_json, (narrative_md IS NOT NULL AND narrative_md <> '') AS testo FROM diary_days$dove ORDER BY day DESC LIMIT " . API_PER_PAGINA . ' OFFSET ' . ($pagina - 1) * API_PER_PAGINA) : null;
    while ($r && ($x = $r->fetchArray(SQLITE3_ASSOC))) {
        $t = (json_decode((string)$x['digest_json'], true) ?: [])['totals'] ?? [];
        $righe[] = ['giorno' => $x['day'], 'pubblicato' => (bool)$x['published'], 'testo' => (bool)$x['testo'], 'contatti' => (int)($t['events'] ?? 0), 'velivoli' => (int)($t['distinct_hex'] ?? 0),
                    'interesse' => (int)($t['interest'] ?? 0), 'schemi' => (int)($t['patterns'] ?? 0), 'rari' => (int)($t['rare'] ?? 0), 'emergenze' => (int)($t['emergencies'] ?? 0)];
    }
    return ['totale' => $totale, 'pagina' => $pagina, 'pagine' => $pagine, 'righe' => $righe];
}

function api_avviso(array $r): array {
    return ['id' => (int)$r['id'], 't' => api_epoch($r['created_at']), 'tipo' => $r['alert_type'], 'hex' => api_vuoto($r['hex']), 'titolo' => $r['title'], 'dettaglio' => api_vuoto($r['detail']),
            'letto' => (bool)$r['is_read'], 'nota' => api_vuoto($r['note']), 'nota_di' => api_vuoto($r['note_updated_by_name'] ?? null)];
}

function api_avvisi(): array {
    api_richiedi('collaboratore');
    require_once __DIR__ . '/elenchi_lib.php';
    $a = avvisi_elenco(get_auth_db(), ['type' => api_testo('tipo'), 'read' => api_scelta('letti', ['read', 'unread'], ''), 'search' => mb_substr(api_testo('q'), 0, 80)], api_pagina());
    return ['totale' => $a['totale'], 'pagina' => $a['pagina'], 'pagine' => $a['pagine'], 'non_letti' => get_unread_alert_count(), 'righe' => array_map('api_avviso', $a['righe'])];
}

/** Per le notifiche: gli avvisi non letti con id maggiore di `dopo` (al massimo 20), e l'ultimo id in assoluto. */
function api_avvisi_nuovi(): array {
    api_richiedi('collaboratore');
    require_once __DIR__ . '/elenchi_lib.php';
    $db = get_auth_db();
    $dopo = api_testo('dopo');
    $a = $dopo === '' ? ['righe' => [], 'totale' => 0] : avvisi_elenco($db, ['read' => 'unread', 'dopo' => (int)$dopo], 1, 20);
    return ['ultimo_id' => (int)$db->querySingle('SELECT MAX(id) FROM alerts WHERE ' . alert_visibili()), 'non_letti' => get_unread_alert_count(),
            'totale' => $a['totale'], 'righe' => array_map('api_avviso', $a['righe'])];
}

function api_anomalie(): array {
    api_richiedi('collaboratore');
    require_once __DIR__ . '/elenchi_lib.php';
    $a = anomalie_elenco(get_auth_db(), (string)api_scelta('tipo', array_keys(ANOMALIE_TIPI), ''), (int)api_scelta('giorni', ANOMALIE_PERIODI, 30));
    $db = api_db();
    vista_corretta($db, 'aircraft');
    $sa = $db->prepare('SELECT reg, model_t FROM aircraft WHERE hex = :h');
    $righe = [];
    foreach ($a['righe'] as $r) {
        $sa->bindValue(':h', $r['hex'] ?? '');
        $v = $sa->execute()->fetchArray(SQLITE3_ASSOC) ?: [];
        $sa->reset();
        $righe[] = ['t' => api_epoch($r['rilevata_utc']), 'tipo' => $r['tipo'], 'nome' => anomalie_tipo($r['tipo']), 'hex' => api_vuoto($r['hex']), 'cs' => api_vuoto($r['callsign']),
                    'operatore' => api_vuoto($r['operatore']), 'motivo' => anomalie_motivo($r['motivo']), 'reg' => api_vuoto($v['reg'] ?? null), 'modello' => api_vuoto($v['model_t'] ?? null)];
    }
    return ['conta' => api_mappa($a['conta']), 'tipi' => api_mappa(array_combine(array_keys(ANOMALIE_TIPI), array_map('anomalie_tipo', array_keys(ANOMALIE_TIPI)))), 'troppe' => $a['troppe'], 'righe' => $righe];
}

function api_preferiti(): array {
    require_once __DIR__ . '/elenchi_lib.php';
    $righe = array_map(fn($r) => ['hex' => $r['hex'], 'nota' => api_vuoto($r['fav_note']), 'cs' => api_vuoto($r['callsign']), 'reg' => api_vuoto($r['reg']), 'modello' => api_vuoto($r['model_t']),
        'primo' => api_epoch($r['first_seen_utc']), 'ultimo' => api_epoch($r['last_seen_utc']), 'rarita' => $r['rarity'] ?: 'Common'], preferiti_elenco(api_db()));
    usort($righe, fn($a, $b) => ($b['ultimo'] ?? 0) <=> ($a['ultimo'] ?? 0));
    return ['righe' => $righe];
}

function api_campo(): array {
    require_once __DIR__ . '/osservazione_lib.php';
    if (!($campo = campo_conf())) throw new ApiErrore(404, 'assente', t('Pagina non trovata.'));
    $c = campo_riassunto($campo, (int)api_scelta('giorni', CAMPO_PERIODI, 30), (string)api_scelta('chi', array_keys(CAMPO_CHI), 'mil'));
    $ora = campo_adesso($campo);
    $tipi = campo_tipi();
    $agl = fn($ft) => $ft === null ? null : max(0, (int)$ft - $campo['quota']);
    $manovre = [];
    foreach (campo_manovre() as $k => [$nome, $come]) $manovre[] = ['tipo' => $k, 'nome' => $nome, 'come' => $come, 'certe' => $c['quante'][$k]['c'] ?? 0, 'probabili' => $c['quante'][$k]['p'] ?? 0];
    $abituali = [];
    foreach (array_slice($c['abituali'], 0, 20, true) as $hex => $a) $abituali[] = ['hex' => (string)$hex, 'reg' => api_vuoto($a['reg']), 'cs' => api_vuoto($a['callsign']), 'modello' => api_vuoto($a['model_t']), 'giorni' => $a['giorni'], 'ultimo' => $a['ultimo']];
    return [
        'icao' => $campo['icao'], 'nome' => $campo['nome'], 'lat' => $campo['lat'], 'lon' => $campo['lon'], 'quota' => $campo['quota'], 'raggio_nm' => CAMPO_RAGGIO_NM, 'quota_max' => CAMPO_QUOTA_FT,
        'piste' => array_map(fn($p) => ['nome' => (string)($p['nome'] ?? ''), 'a' => $p['a'], 'b' => $p['b']], $campo['piste']),
        'meteo' => $ora['meteo'] ? ['t' => (int)$ora['meteo'][0], 'qnh' => (int)round((float)$ora['meteo'][1]), 'vento_da' => api_num($ora['meteo'][2] ?? null), 'vento_kt' => api_num($ora['meteo'][3] ?? null)] : null,
        'adesso' => array_map(fn($a) => ['hex' => $a['v']['hex'], 'cs' => api_vuoto($a['v']['callsign'] ?? null), 'reg' => api_vuoto($a['v']['reg'] ?? null), 'modello' => api_vuoto($a['v']['model_t'] ?? null),
            'nm' => round($a['nm'], 1), 'ft' => $agl($a['ft']), 'kt' => api_num($a['gs'])], $ora['adesso']),
        'numeri' => ['passaggi' => count($c['passaggi']), 'velivoli' => count($c['velivoli']), 'giorni' => count($c['giorniVivi']), 'privati' => $c['privati']],
        'per_pista' => api_mappa($c['piste']), 'manovre' => $manovre, 'griglia' => array_values($c['griglia']), 'abituali' => $abituali,
        'dal' => $c['dati']['dal'], 'civili_dal' => $c['dati']['civili_dal'],
        'passaggi' => array_map(fn($p) => ['t' => (int)$p['vic_t'], 'hex' => $p['hex'], 'inizio' => (int)$p['inizio'], 'cs' => api_vuoto($p['callsign'] ?? null), 'reg' => hex_condiviso($p['hex']) ? null : api_vuoto($p['reg'] ?? null),
            'modello' => hex_condiviso($p['hex']) ? null : api_vuoto($p['model_t'] ?? null), 'lista' => api_vuoto($p['interest'] ?? null), 'tipo' => $p['tipo'], 'nome' => $tipi[$p['tipo']][1] ?? $p['tipo'], 'icona' => $tipi[$p['tipo']][0] ?? '',
            'certo' => (bool)$p['certo'], 'pista' => api_vuoto($p['pista'] ?? null), 'nm' => api_num($p['vic_nm']), 'ft_min' => $agl($p['min_ft']), 'qnh' => !empty($p['qnh']),
            'manovre' => array_map(fn($m) => ['t' => (int)$m['t'], 'certo' => (bool)$m['certo'], 'testo' => campo_manovra_testo($m)], $p['manovre']),
            'punti' => array_map(fn($x) => [round((float)$x[1], 5), round((float)$x[2], 5)], $p['punti'])], array_slice($c['passaggi'], 0, 100)),
    ];
}

function api_stazione(): array {
    require_once __DIR__ . '/osservazione_lib.php';
    if (!stazione_visibile()) throw new ApiErrore(404, 'assente', t('Pagina non trovata.'));   // a chi non puo' vederla non si dice nemmeno se c'e'
    $giorni = (int)api_scelta('giorni', STAZIONE_PERIODI, 7);
    [$viva, $adesso, $ultima] = stazione_adesso();
    $s = stazione_dati($giorni);
    return [
        'nome' => stazione_conf()['nome'] ?: t('La nostra stazione'), 'visibile' => stazione_conf()['visibile'], 'viva' => $viva, 'adesso' => $adesso, 'ultima' => $ultima ?: null,
        'passo_ore' => $giorni <= 7 ? 1 : 24, 'ore' => $s['ore'],       // [ora (epoch / 3600), velivoli, militari, segnale, rumore]
        'celle' => $s['celle'],                                         // [lat * 2, lon * 2, passaggi, quota minima]
        'voli_totali' => $s['numVoli'], 'quota_nostri' => $s['seguiti'] ? round(100 * $s['nostri'] / $s['seguiti'], 1) : null,
        'media' => api_num($s['tot']['velivoli'] ?? null), 'insieme' => api_num($s['tot']['insieme'] ?? null), 'messaggi' => api_num($s['tot']['messaggi'] ?? null),
        'segnale' => api_num($s['tot']['segnale'] ?? null), 'rumore' => api_num($s['tot']['rumore'] ?? null),
        'disponibilita' => ($s['tot']['giri'] ?? 0) ? round(100 * $s['tot']['risposte'] / $s['tot']['giri'], 1) : null,
        'voli' => array_map(fn($v, $i) => ['hex' => $v['hex'], 'inizio' => (int)$v['inizio'], 'ultimo' => (int)$v['ultimo'], 'minuti' => (int)$v['giri'], 'fine' => api_num($v['fine']), 'rssi' => api_num($v['rssi']),
            'lista' => api_vuoto($v['interest']), 'cs' => api_vuoto($s['chi'][$i]['callsign'] ?? null), 'modello' => api_vuoto($s['chi'][$i]['model_t'] ?? null)], $s['voli'], array_keys($s['voli'])),
    ];
}

function api_dispositivi(): array {
    api_richiedi('collaboratore');
    $u = current_user();
    return ['righe' => array_map(fn($r) => ['id' => (int)$r['id'], 'nome' => $r['dispositivo'], 'creato' => (int)$r['creato'], 'usato' => (int)$r['usato'], 'questo' => (int)$r['id'] === $u['token']], token_elenco($u['id']))];
}

// ---------------------------------------------------------------------------
// Scritture
// ---------------------------------------------------------------------------

function api_accedi(): array {
    $utente = credenziali_valide(api_testo('utente'), is_string($_POST['password'] ?? null) ? $_POST['password'] : '');
    if (!$utente) throw new ApiErrore(401, 'credenziali', t('Credenziali non valide.'));
    return ['token' => token_crea($utente, api_testo('dispositivo')), 'utente' => ['nome' => $utente['display_name'] ?: $utente['username'], 'ruolo' => $utente['role']]];
}
function api_esci(): array {
    if ($u = current_user()) token_revoca($u['id'], $u['token']);
    return [];
}
function api_revoca(): array {
    api_richiedi('collaboratore');
    if (!token_revoca(current_user()['id'], (int)api_testo('id'))) throw new ApiErrore(404, 'assente', t('Dispositivo non trovato.'));
    return [];
}
function api_avviso_scrivi(): array {
    api_richiedi('collaboratore');
    $id = (int)api_testo('id');
    if (!get_auth_db()->querySingle("SELECT 1 FROM alerts WHERE id = $id AND " . alert_visibili())) throw new ApiErrore(404, 'assente', t('Avviso non trovato.'));
    if (($l = api_testo('letto')) !== '') mark_alert_read($id, $l === '1');
    if (isset($_POST['nota'])) nota_avviso($id, mb_substr(api_testo('nota'), 0, 2000), current_user()['id']);
    return ['non_letti' => get_unread_alert_count()];
}
function api_avvisi_letti(): array {
    api_richiedi('collaboratore');
    mark_all_alerts_read();
    return ['non_letti' => get_unread_alert_count()];
}
/** Le scritture su un contatto passano tutte da qui: hex valido e in archivio, poi la funzione di analista_lib.php. */
function api_scrivi(callable $come): array {
    api_richiedi('collaboratore');
    require_once __DIR__ . '/analista_lib.php';
    $hex = api_hex();
    $db = analista_db();
    $st = $db->prepare('SELECT 1 FROM aircraft WHERE hex = ?');
    $st->bindValue(1, $hex);
    if (!$st->execute()->fetchArray()) throw new ApiErrore(404, 'assente', t('Contatto non in archivio.'));
    try {
        $come($db, $hex);
    } catch (InvalidArgumentException $e) {
        throw new ApiErrore(400, 'valore', $e->getMessage());
    }
    return ['hex' => $hex];
}

const API_LETTURE = [
    'stato' => 'api_stato', 'mappa' => 'api_mappa_contatti', 'vivi' => 'api_vivi', 'traccia' => 'api_traccia', 'contatti' => 'api_contatti', 'contatto' => 'api_contatto', 'foto' => 'api_foto',
    'schemi' => 'api_schemi', 'notam' => 'api_notam', 'basi' => 'api_basi', 'gps' => 'api_gps', 'calore' => 'api_calore', 'statistiche' => 'api_statistiche', 'diario' => 'api_diario',
    'avvisi' => 'api_avvisi', 'avvisi_nuovi' => 'api_avvisi_nuovi', 'anomalie' => 'api_anomalie', 'preferiti' => 'api_preferiti', 'diario_cartina' => 'api_diario_cartina', 'campo' => 'api_campo', 'stazione' => 'api_stazione', 'dispositivi' => 'api_dispositivi',
];
const API_CON_RAM = ['mappa' => 20, 'schemi' => 60, 'notam' => 300, 'basi' => 120, 'gps' => 300, 'calore' => 300, 'statistiche' => 300];   // secondi: uguali per tutti, costano piu' di una lettura

const API_PESO = ['contatti' => 4, 'diario_cartina' => 4, 'campo' => 4, 'contatto' => 2];   // quante richieste vale, nel limite al minuto, una lettura cara che non sta in RAM

/**
 * I parametri di una lettura di API_CON_RAM, gia' ridotti ai valori ammessi: li usano la lettura
 * e la chiave della copia in RAM. Prima la chiave prendeva i valori come arrivavano, e bastavano
 * 40 valori inventati per togliere la copia a tutti. L'ultimo, dove e' libero (ricerca, hex, base), se c'e' non si tiene.
 */
function api_scelte(string $r): array {
    if (in_array($r, ['schemi', 'basi', 'gps'], true)) require_once __DIR__ . '/elenchi_lib.php';
    $chi = fn() => (string)api_scelta('tipo', ['mil', 'int', 'tutti'], 'mil');
    return match ($r) {
        'mappa' => [(int)api_scelta('giorni', [1, 7, 30, 90, 0], 7)],
        'schemi' => [(int)api_scelta('giorni', SCHEMI_PERIODI, 30), (string)api_scelta('tipo', SCHEMI_TIPI, ''), strtoupper(substr(preg_replace('/[^A-Za-z0-9\-]/', '', api_testo('q')), 0, 12))],
        'basi' => [(int)api_scelta('giorni', BASI_PERIODI, 30), $chi(), isset(aeroporti()[$b = strtoupper(api_testo('base'))]) ? $b : ''],
        'gps' => [(int)api_scelta('giorni', GPS_PERIODI, 7)],
        'calore' => [(int)api_scelta('giorni', [1, 7, 30, 90, 365, 0], 30), api_testo('hex') !== '' ? api_hex() : ''],
        'statistiche' => [$chi()],
        'notam' => [],
    };
}

/** Le letture pesanti e uguali per tutti restano un momento in RAM. */
function api_con_ram(string $r, callable $f): mixed {
    $scelte = api_scelte($r);
    if (in_array($r, ['schemi', 'basi', 'calore'], true) && end($scelte) !== '') return $f();
    $dir = MILAIR_RAM . '/cache/api';
    $file = $dir . '/' . $r . '-' . substr(hash('sha256', implode('|', [milair_lingua(), ...$scelte])), 0, 24) . '.json';
    if (is_file($file) && time() - filemtime($file) < API_CON_RAM[$r] && ($j = @file_get_contents($file)) && ($d = json_decode($j)) !== null) return $d;
    $d = $f();
    if (!is_dir($dir)) @mkdir($dir, 0770, true);
    if (random_int(1, 50) === 1) foreach (glob("$dir/*") ?: [] as $v) if (time() - (int)@filemtime($v) > 3600) @unlink($v);
    $j = api_json($d);
    // la RAM di MILAIR_RAM e' poca e la usa anche il logger: le chiavi possibili sono un centinaio, i file piccoli, e solo se ne resta
    if (strlen($j) < 1_000_000 && (@disk_free_space(MILAIR_RAM) ?: 0) > 32 * 1048576) {
        $tmp = "$file." . getmypid() . '.tmp';
        if (@file_put_contents($tmp, $j) !== strlen($j) || !@rename($tmp, $file)) @unlink($tmp);
    }
    return $d;
}

function api_json(mixed $d): string {
    return json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
}

function api_rispondi(int $stato, array $corpo): never {
    $j = api_json($corpo);
    http_response_code($stato);
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-cache');
    header('Vary: Accept-Encoding, Accept-Language, X-MilAir-Token');
    if ($stato === 200 && $_SERVER['REQUEST_METHOD'] === 'GET') {
        $etag = '"' . substr(hash('sha256', $j), 0, 24) . '"';
        header("ETag: $etag");
        if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) { http_response_code(304); exit; }
    }
    if (strlen($j) > 1000 && str_contains($_SERVER['HTTP_ACCEPT_ENCODING'] ?? '', 'gzip') && !ini_get('zlib.output_compression')) {
        header('Content-Encoding: gzip');
        $j = gzencode($j, 5);
    }
    echo $j;
    exit;
}

try {
    $r = is_string($_GET['r'] ?? null) ? $_GET['r'] : '';
    if (!preg_match('/^\d{1,4}(\.\d{1,4}){0,2}$/', (string)($_SERVER['HTTP_X_MILAIR_APP'] ?? ''))) throw new ApiErrore(403, 'app', 'Solo per l\'app MilAir ITA.');
    if (!contatore_sotto(MILAIR_RAM . '/cache/api-limiti/' . intdiv(time(), 60) . '-' . chiave_visitatore(), API_RICHIESTE_MINUTO, API_PESO[$r] ?? 1)) throw new ApiErrore(429, 'limite', t('Troppe richieste: riprova fra un minuto.'));
    if (random_int(1, 200) === 1) foreach (glob(MILAIR_RAM . '/cache/api-limiti/*') ?: [] as $f) if (time() - (int)@filemtime($f) > 180) @unlink($f);

    $chiave = $_SERVER['HTTP_X_MILAIR_TOKEN'] ?? '';
    if ($chiave !== '' && $r !== 'accedi') {
        $u = token_utente($chiave);
        if (!$u) throw new ApiErrore(401, 'token', t('L\'accesso di questo dispositivo non vale più: entra di nuovo.'));
        $_SESSION['user'] = $u;                                    // solo per questa richiesta: nessuna sessione aperta
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $dati = match ($r) {
            'accedi' => api_accedi(),
            'esci' => api_esci(),
            'revoca' => api_revoca(),
            'avviso' => api_avviso_scrivi(),
            'avvisi_letti' => api_avvisi_letti(),
            'preferito' => api_scrivi(fn($db, $hex) => preferito_imposta($db, $hex, api_testo('si') === '1')),
            'segno' => api_scrivi(fn($db, $hex) => contrassegno_imposta($db, $hex, api_testo('emoji'))),
            'nota' => api_scrivi(fn($db, $hex) => nota_imposta($db, $hex, api_testo('nota'))),
            'correzione' => api_scrivi(fn($db, $hex) => api_testo('togli') === '1' ? correzione_togli($db, $hex)
                : correzione_imposta($db, $hex, ['reg' => api_testo('reg'), 'callsign' => api_testo('cs'), 'model_t' => api_testo('modello')])),
            default => throw new ApiErrore(404, 'risorsa', t('Pagina non trovata.')),
        };
    } elseif ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $f = API_LETTURE[$r] ?? throw new ApiErrore(404, 'risorsa', t('Pagina non trovata.'));
        $dati = isset(API_CON_RAM[$r]) ? api_con_ram($r, $f) : $f();
    } else {
        throw new ApiErrore(405, 'metodo', 'GET o POST.');
    }
    api_rispondi(200, ['ok' => true, 'dati' => $dati]);
} catch (ApiErrore $e) {
    api_rispondi($e->stato, ['ok' => false, 'codice' => $e->codice, 'errore' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('api.php: ' . $e->getMessage() . ' in ' . basename($e->getFile()) . ':' . $e->getLine());
    api_rispondi(500, ['ok' => false, 'codice' => 'interno', 'errore' => t('Errore del server.')]);
}
