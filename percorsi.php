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
    /** Chi e' il velivolo: l'hex o, per un indirizzo condiviso, hex/nominativo (chiave_velivolo() nel logger). */
    function chiave_velivolo(string $hex, ?string $callsign): string {
        return hex_condiviso($hex) ? $hex . '/' . trim((string)$callsign) : $hex;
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

/** Un parametro GET come testo: un array (?x[]=1) vale come assente, invece di fermare la pagina. */
if (!function_exists('get_testo')) {
    function get_testo(string $nome, string $altrimenti = ''): string {
        return is_string($_GET[$nome] ?? null) ? $_GET[$nome] : $altrimenti;
    }

    /**
     * Un contatore con un tetto, su file in RAM: true e +$quanti se ci sta. Lettura e scrittura
     * sotto lo stesso lock: prima 8 processi insieme passavano 3.200 volte un limite di 500.
     * Se il conto non si puo' scrivere (memoria piena) si passa lo stesso, e il servizio non si
     * ferma; con $chiuso invece si rifiuta: e' per cio' che costa, quote a pagamento e memoria,
     * dove senza conto non ci sarebbe piu' un limite.
     */
    function contatore_sotto(string $file, int $max, int $quanti = 1, bool $chiuso = false): bool {
        $dir = dirname($file);
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        $h = @fopen($file, 'c+');
        if (!$h) return !$chiuso;
        flock($h, LOCK_EX);
        $n = (int)stream_get_contents($h);
        $ok = $n + $quanti <= $max;
        if ($ok) {
            // sopra il numero di prima, che non e' mai piu' lungo: svuotando il file, a memoria
            // piena il conto tornava a zero
            rewind($h);
            $s = (string)($n + $quanti);
            if (@fwrite($h, $s) !== strlen($s)) $ok = !$chiuso;
        }
        flock($h, LOCK_UN);
        fclose($h);
        return $ok;
    }

    /**
     * Tiene una cartella della RAM sotto un tetto: via i file scaduti ($eta secondi), poi i piu'
     * vecchi finche' non ci sta. MILAIR_RAM e' piccola e ci scrive anche il logger: senza un tetto
     * le cache, che chiunque puo' far crescere, gli toglievano il posto. I file che cominciano con
     * un punto sono contatori e non si toccano. Restituisce i byte rimasti.
     */
    function cache_contieni(string $dir, int $tetto, int $eta, bool $sottocartelle = true): int {
        if (!is_dir($dir) || !is_readable($dir)) return 0;
        $giro = new FilesystemIterator($dir, FilesystemIterator::SKIP_DOTS);
        if ($sottocartelle) $giro = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST, RecursiveIteratorIterator::CATCH_GET_CHILD);
        $file = []; $tot = 0; $ora = time();
        foreach ($giro as $f) {
            $p = $f->getPathname();
            if ($f->isDir()) { if ($sottocartelle) @rmdir($p); continue; }      // riesce solo se e' vuota
            if (str_starts_with($f->getFilename(), '.') || !($s = @stat($p))) continue;     // tolto intanto da un'altra richiesta
            if ($ora - $s['mtime'] > $eta) { @unlink($p); continue; }
            $file[$p] = [$s['mtime'], $b = 4096 * (int)ceil($s['size'] / 4096)];    // in tmpfs si occupano pagine intere
            $tot += $b;
        }
        if ($tot > $tetto) {
            asort($file);
            // un po' sotto il tetto, per non rifarlo a ogni file nuovo
            foreach ($file as $p => [, $b]) { if ($tot <= $tetto * 0.9) break; @unlink($p); $tot -= $b; }
        }
        return $tot;
    }

    /** Il visitatore come chiave dei limiti (mai l'indirizzo in chiaro); in IPv6 il /64. */
    function chiave_visitatore(): string {
        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'cli');
        if (str_contains($ip, ':') && ($b = @inet_pton($ip)) !== false && strlen($b) === 16) $ip = bin2hex(substr($b, 0, 8));
        return substr(hash('sha256', $ip), 0, 24);
    }

    /**
     * Un conto a due tetti: $ora richieste all'ora per visitatore e $giorno al giorno in tutto. Il
     * secondo protegge le quote dei servizi esterni: con il primo soltanto una persona sola, o
     * qualcuna insieme, le finiva. Se il conto non si puo' scrivere si rifiuta.
     */
    function quota_servizio(string $servizio, int $ora, int $giorno): bool {
        $dir = MILAIR_RAM . '/cache/ratelimit';
        if (random_int(1, 200) === 1) foreach (glob("$dir/*") ?: [] as $f) {
            if (is_file($f) && time() - filemtime($f) > (str_starts_with(basename($f), 'giorno_') ? 172800 : 7200)) @unlink($f);
        }
        return contatore_sotto("$dir/{$servizio}_" . date('YmdH') . '_' . chiave_visitatore(), $ora, 1, true)
            && contatore_sotto("$dir/giorno_{$servizio}_" . date('Ymd'), $giorno, 1, true);
    }

    /**
     * L'indirizzo pubblico della piattaforma, con la barra finale. Se c'e' MILAIR_DATI/base_url
     * vale quello: l'intestazione Host la scrive chi visita, e finiva nei link e nelle immagini
     * in cache mostrate a tutti.
     */
    function base_pubblica(): string {
        static $b = null;
        if ($b !== null) return $b;
        $u = trim((string)@file_get_contents(MILAIR_DATI . '/base_url'));
        if (preg_match('#^https?://[A-Za-z0-9.\-]+(:\d+)?(/[A-Za-z0-9._/\-]*)?$#', $u)) return $b = rtrim($u, '/') . '/';
        $https = ($_SERVER['HTTPS'] ?? '') === 'on' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https' || ($_SERVER['SERVER_PORT'] ?? '') === '443';
        $host = preg_replace('/[^A-Za-z0-9.\-:\[\]]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
        $dir = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');
        return $b = ($https ? 'https' : 'http') . '://' . $host . $dir . '/';
    }
}
