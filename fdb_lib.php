<?php
// fdb_lib.php - Le «foto reali» dei velivoli: la foto di QUEL velivolo, presa da
// FlightDB. Usata dal giro notturno (download_fdb_photos.php) e dal recupero
// immediato dalla tabella (fetch_assets_now.php).
//
// Prima le due copie di questa logica avevano un ripiego: se la pagina di
// FlightDB non aveva il collegamento alla foto, si seguiva «il primo
// collegamento con un'immagine» e si salvava la prima immagine trovata li'. Da
// quando FlightDB carica le foto di Planespotters dal browser, quel primo
// collegamento e' la bandiera del paese: nella colonna «Foto reale» finivano
// bandiere e silhouette generiche (209 file su 1058, dicembre 2026), e una
// silhouette di C-130 accanto a un Airbus.
//
// Ora vale una regola sola: si salva un'immagine soltanto se viene dalla foto
// che FlightDB collega per quell'hex (airport-data.com) ed e' davvero una
// fotografia. Niente ripieghi: meglio nessuna foto che la foto sbagliata.

const FDB_LATO_MINIMO = [200, 120];   // larghezza e altezza minime di una foto

/** Scarica un indirizzo; false se non risponde 200. */
function fdb_scarica(string $url, int $timeout = 20) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
    ]);
    $dati = curl_exec($ch);
    $codice = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return ($dati === false || $codice !== 200) ? false : $dati;
}

/**
 * E' una fotografia? Un JPEG vero, non troppo piccolo. Bandiere, silhouette e
 * loghi sono PNG, SVG o miniature: qui non passano, qualunque nome abbiano.
 */
function fdb_e_foto($dati): bool {
    if (!is_string($dati) || strlen($dati) < 1000) return false;
    $info = @getimagesizefromstring($dati);
    return $info !== false && $info[2] === IMAGETYPE_JPEG
        && $info[0] >= FDB_LATO_MINIMO[0] && $info[1] >= FDB_LATO_MINIMO[1];
}

/** Il file salvato e' una fotografia? (per riconoscere e togliere quelli sbagliati) */
function fdb_file_valido(string $file): bool {
    return is_file($file) && fdb_e_foto(@file_get_contents($file));
}

/** L'indirizzo e' di airport-data.com (o di un suo sottodominio)? */
function fdb_di_airport_data(string $url): bool {
    $host = strtolower((string)parse_url($url, PHP_URL_HOST));
    return $host === 'airport-data.com' || str_ends_with($host, '.airport-data.com');
}

/** Rende assoluto un indirizzo trovato in una pagina. */
function fdb_assoluto(string $url, string $pagina): string {
    if (preg_match('#^https?://#i', $url)) return $url;
    if (str_starts_with($url, '//')) return 'https:' . $url;
    return 'https://' . parse_url($pagina, PHP_URL_HOST) . '/' . ltrim($url, '/');
}

/**
 * La foto di un hex: ['dati' => il JPEG, 'url' => da dove viene], oppure null
 * se FlightDB non ne collega una. Si prova la foto a piena misura e, se non si
 * trova, la miniatura che FlightDB stesso mostra.
 */
function fdb_foto(string $hex): ?array {
    $hex = strtoupper(trim($hex));
    if (!preg_match('/^[0-9A-F]{6}$/', $hex)) return null;

    $html = fdb_scarica('https://www.flightdb.net/aircraft.php?modes=' . $hex);
    if ($html === false || $html === '') return null;
    $dom = new DOMDocument();
    libxml_use_internal_errors(true);
    $dom->loadHTML($html);
    libxml_clear_errors();
    $xp = new DOMXPath($dom);

    // Solo il collegamento alla foto di questo velivolo su airport-data.com
    $a = $xp->query("//a[contains(@href, 'airport-data.com/aircraft/photo')][img]")->item(0);
    if (!$a) return null;
    $paginaFoto = fdb_assoluto($a->getAttribute('href'), 'https://www.flightdb.net/');
    if (!fdb_di_airport_data($paginaFoto)) return null;
    $img = $xp->query('.//img', $a)->item(0);
    $miniatura = $img ? fdb_assoluto($img->getAttribute('src'), 'https://www.flightdb.net/') : '';

    $candidati = [];
    $htmlFoto = fdb_scarica($paginaFoto);
    if ($htmlFoto !== false && $htmlFoto !== '') {
        $d2 = new DOMDocument();
        libxml_use_internal_errors(true);
        $d2->loadHTML($htmlFoto);
        libxml_clear_errors();
        $x2 = new DOMXPath($d2);
        foreach ($x2->query("//meta[@property='og:image']/@content | //img/@src") as $n) {
            $u = fdb_assoluto($n->nodeValue, $paginaFoto);
            // la foto a piena misura sta in /aircraft/NNN.jpg; miniature e grafica del sito no
            if (fdb_di_airport_data($u) && preg_match('#/aircraft/[^/]+\.jpe?g$#i', (string)parse_url($u, PHP_URL_PATH))
                && stripos($u, 'thumbnail') === false) {
                $candidati[$u] = true;
            }
        }
    }
    if ($miniatura !== '' && fdb_di_airport_data($miniatura)) $candidati[$miniatura] = true;

    foreach (array_keys($candidati) as $u) {
        $dati = fdb_scarica($u);
        if (fdb_e_foto($dati)) return ['dati' => $dati, 'url' => $u];
    }
    return null;
}
