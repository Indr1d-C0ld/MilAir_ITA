<?php
/**
 * Dove stanno i dati di MILAIR ITA: fuori dal codice.
 *
 *   MILAIR_DATI  i database (events.db, auth.db): disco, scritto solo quando
 *                cambia davvero qualcosa
 *   MILAIR_RAM   sessioni, cache delle tile meteo/satellite, contatori dei
 *                limiti per IP: memoria (tmpfs), si rifanno da soli dopo un
 *                riavvio e non consumano la SSD
 *
 * Si indicano con le variabili d'ambiente omonime; altrimenti valgono
 * /var/lib/milair e /run/milair se esistono, e in mancanza la cartella del
 * codice, come nelle prime versioni del progetto.
 *
 * Incluso da ogni script che apre un database: e' l'unico posto in cui i
 * percorsi sono scritti.
 */
if (!defined('MILAIR_DATI')) {
    define('MILAIR_DATI', rtrim(getenv('MILAIR_DATI') ?: (is_dir('/var/lib/milair') ? '/var/lib/milair' : __DIR__), '/'));
    define('MILAIR_RAM', rtrim(getenv('MILAIR_RAM') ?: (is_dir('/run/milair') ? '/run/milair' : __DIR__), '/'));
    define('EVENTS_DB_PATH', MILAIR_DATI . '/events.db');
    define('AUTH_DB_PATH', MILAIR_DATI . '/auth.db');
    // Tracce fitte (una posizione al minuto): su disco una riga compressa per
    // volo finito; i voli in corso stanno in RAM, in due file che scrive il logger.
    define('TRACKS_DB_PATH', MILAIR_DATI . '/tracce.db');
    define('TRACCE_VIVE_PATH', MILAIR_RAM . '/tracce-vive.json');
    define('POSIZIONI_VIVE_PATH', MILAIR_RAM . '/posizioni-vive.json');
}

/**
 * Indirizzi ICAO segnaposto, condivisi: transponder lasciati sull'indirizzo
 * predefinito. Non sono rumore: 000001 lo usano elicotteri e velivoli militari
 * italiani in esercitazione e a bassa quota (49 nominativi da agosto 2026). Si
 * registrano come gli altri, ma il velivolo e' il nominativo: canale, link
 * condivisi e immagini li trattano per (hex, nominativo). Come HEX_CONDIVISI
 * in flight_mil_ita.py.
 */
if (!defined('HEX_CONDIVISI')) {
    define('HEX_CONDIVISI', ['000000', '000001', 'ffffff']);
}
if (!function_exists('hex_condiviso')) {
    function hex_condiviso(string $hex): bool {
        return in_array(strtolower(trim($hex)), HEX_CONDIVISI, true);
    }
    /** Un nominativo utilizzabile per separare i velivoli di un indirizzo condiviso (niente «@@@@», niente spazi). */
    function nominativo_valido(?string $cs): ?string {
        $cs = strtoupper(trim((string)$cs));
        return preg_match('/^[A-Z0-9]{2,8}$/', $cs) && !preg_match('/^(.)\1+$/', $cs) ? $cs : null;
    }
}

/** Come si presentano gli script quando scaricano da fonti esterne: il nome del progetto e dove trovarlo. */
if (!defined('MILAIR_USER_AGENT')) {
    define('MILAIR_USER_AGENT', 'MilAirITA/1.0 (archivio OSINT; +https://github.com/Indr1d-C0ld/MilAir_ITA)');
}
