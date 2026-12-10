<?php
/**
 * Foto reali da Planespotters.net, secondo le condizioni d'uso della sua API
 * (https://www.planespotters.net/photo/api):
 *
 *  - qui si chiede solo il JSON, presentandosi con nome e contatto
 *    (PLANESPOTTERS_CONTATTO, in planespotters_secrets.php: vuoto = spento);
 *  - la risposta resta in RAM al massimo 24 ore, anche quando dice «nessuna
 *    foto», cosi' ogni hex costa a Planespotters al piu' una richiesta al giorno;
 *  - le immagini NON si scaricano e NON si salvano: le pagine passano al
 *    browser gli indirizzi cosi' come arrivano, e la miniatura e' un link alla
 *    pagina della foto, con accanto il nome del fotografo.
 */
require_once __DIR__ . '/percorsi.php';
if (is_file(__DIR__ . '/planespotters_secrets.php')) require_once __DIR__ . '/planespotters_secrets.php';

const PS_VERSIONE = '1.1';
const PS_DURATA = 86400;          // massimo consentito per le risposte dell'API
const PS_RITENTA_ERRORE = 900;    // un errore di rete non vale un giorno intero
const PS_MAX_ORA = 400;           // richieste nuove all'ora, in tutto: «reasonable limits»

function ps_attivo(): bool {
    return defined('PLANESPOTTERS_CONTATTO') && trim((string)PLANESPOTTERS_CONTATTO) !== '' && function_exists('curl_init');
}

/**
 * Un indirizzo che arriva dall'API si usa solo se e' https e di Planespotters:
 * il sito, oppure plnspttrs.net, il dominio da cui serve le miniature.
 */
function ps_url_valido($url): bool {
    if (!is_string($url) || strlen($url) > 400) return false;
    $p = parse_url($url);
    $host = strtolower($p['host'] ?? '');
    if (($p['scheme'] ?? '') !== 'https') return false;
    foreach (['planespotters.net', 'plnspttrs.net'] as $d) {
        if ($host === $d || str_ends_with($host, '.' . $d)) return true;
    }
    return false;
}

function ps_file_cache(string $hex): string {
    return MILAIR_RAM . '/cache/planespotters/' . $hex . '.json';
}

/** Non piu' di PS_MAX_ORA richieste nuove all'ora verso l'API, chiunque le provochi. */
function ps_sotto_il_limite(): bool {
    $f = MILAIR_RAM . '/cache/planespotters/.ora-' . gmdate('YmdH');
    $n = (int)@file_get_contents($f);
    if ($n >= PS_MAX_ORA) return false;
    if ($n === 0) foreach (glob(MILAIR_RAM . '/cache/planespotters/.ora-*') ?: [] as $vecchio) if ($vecchio !== $f) @unlink($vecchio);
    @file_put_contents($f, (string)($n + 1), LOCK_EX);
    return true;
}

/**
 * La foto di un velivolo: ['thumb','thumb_large','link','fotografo'] oppure
 * null. $soloCache = true non interroga mai l'API (per le pagine che non
 * devono aspettare la rete).
 */
function ps_foto(string $hex, bool $soloCache = false): ?array {
    $hex = strtoupper(trim($hex));
    if (!ps_attivo() || !preg_match('/^[0-9A-F]{6}$/', $hex)) return null;

    $file = ps_file_cache($hex);
    $c = json_decode((string)@file_get_contents($file), true);
    if (is_array($c) && isset($c['quando']) && time() - (int)$c['quando'] < (int)($c['dura'] ?? PS_DURATA)) {
        return $c['foto'] ?? null;
    }
    if ($soloCache || !ps_sotto_il_limite()) return null;

    $ch = curl_init('https://api.planespotters.net/pub/photos/hex/' . $hex);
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

    $foto = null;
    $dura = PS_RITENTA_ERRORE;
    $dati = ($corpo !== false && $stato === 200) ? json_decode($corpo, true) : null;
    if (is_array($dati) && isset($dati['photos']) && is_array($dati['photos'])) {
        $dura = PS_DURATA;
        $p = $dati['photos'][0] ?? null;
        if (is_array($p) && ps_url_valido($p['thumbnail']['src'] ?? null) && ps_url_valido($p['link'] ?? null)) {
            $grande = $p['thumbnail_large']['src'] ?? null;
            $foto = [
                'thumb' => $p['thumbnail']['src'],
                'thumb_large' => ps_url_valido($grande) ? $grande : $p['thumbnail']['src'],
                'link' => $p['link'],
                'fotografo' => mb_substr(trim((string)($p['photographer'] ?? '')), 0, 80),
            ];
        }
    }
    @mkdir(dirname($file), 0775, true);
    @file_put_contents($file, json_encode(['quando' => time(), 'dura' => $dura, 'foto' => $foto]), LOCK_EX);
    return $foto;
}
