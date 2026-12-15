<?php
// lingua_lib.php - Le due lingue delle pagine pubbliche: italiano e inglese.
//
// Le frasi si scrivono in italiano dentro t('...'); la versione inglese sta in
// lingua_en.php, un array frase italiana => frase inglese. Una frase senza
// traduzione esce in italiano: `php controlla_traduzioni.php` le elenca.
//
// Quale lingua: il cookie `milair_lang`, che imposta il pulsante IT/EN della
// testata (lingua.php); senza cookie decide il browser (Accept-Language:
// italiano se la prima lingua e' l'italiano, altrimenti inglese). E' un cookie
// di sola preferenza: niente sessione, niente scritture sul server.
//
// Restano in italiano le pagine riservate (regole, alert, utenti, richieste
// ricevute, filtro geografico), i testi scritti dagli analisti (note, regole,
// sintesi del diario) e gli alert, che nascono dal logger senza un visitatore.

const MILAIR_LINGUE = ['it', 'en'];
const MILAIR_COOKIE_LINGUA = 'milair_lang';

/** La lingua della pagina: 'it' o 'en'. */
function milair_lingua(): string {
    static $lingua = null;
    if ($lingua !== null) return $lingua;
    // le pagine di condivisione hanno la lingua nell'indirizzo (condividi_lib.php)
    if (defined('MILAIR_LINGUA_FORZATA') && in_array(MILAIR_LINGUA_FORZATA, MILAIR_LINGUE, true)) return $lingua = MILAIR_LINGUA_FORZATA;
    if (PHP_SAPI === 'cli') return $lingua = 'it';
    $c = $_COOKIE[MILAIR_COOKIE_LINGUA] ?? '';
    if (is_string($c) && in_array($c, MILAIR_LINGUE, true)) return $lingua = $c;
    // «it-IT,it;q=0.9,en;q=0.8» -> it; «en-US,en» -> en; niente -> it
    $al = strtolower(trim((string)($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '')));
    if ($al === '' || $al === '*') return $lingua = 'it';
    return $lingua = str_starts_with(trim(explode(',', $al)[0]), 'it') ? 'it' : 'en';
}

function milair_en(): bool {
    return milair_lingua() === 'en';
}

/**
 * La frase nella lingua della pagina. Con argomenti, la frase (tradotta) fa da
 * formato per sprintf: t('%d contatti', $n). Le frasi finiscono nell'HTML cosi'
 * come sono: nel dizionario si scrivono gia' adatte (&amp;, niente virgolette
 * doppie in quelle usate dentro un attributo).
 */
function t(string $it, mixed ...$argomenti): string {
    static $dizionario = null;
    $s = $it;
    if (milair_en()) {
        $dizionario ??= (array)(require __DIR__ . '/lingua_en.php');
        $s = $dizionario[$it] ?? $it;
    }
    return $argomenti ? vsprintf($s, $argomenti) : $s;
}

/** Le frasi che servono a uno script della pagina: {"frase italiana": "frase nella lingua"}. */
function t_js(array $frasi): string {
    $out = [];
    foreach ($frasi as $f) $out[$f] = t($f);
    return json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE);
}

/** Il «locale» per toLocaleString() negli script: date e numeri come li scrive la lingua. */
function milair_locale(): string {
    return milair_en() ? 'en-GB' : 'it-IT';
}

/** Un numero con i separatori della lingua: 1.234,5 oppure 1,234.5. */
function milair_nf(float|int|null $n, int $decimali = 0): string {
    if ($n === null) return '—';
    return milair_en() ? number_format((float)$n, $decimali, '.', ',') : number_format((float)$n, $decimali, ',', '.');
}

/**
 * Per gli script di una pagina: il dizionario TR delle frasi che usano, il
 * locale di date e numeri, e tr('frase', valori...) che la restituisce nella
 * lingua della pagina sostituendo i %s.
 */
function lingua_script(array $frasi): string {
    return '<script>const TR = ' . t_js($frasi) . '; const LOCALE = ' . json_encode(milair_locale()) . ';'
         . "function tr(s){var x=TR[s]||s;for(var i=1;i<arguments.length;i++){x=x.replace('%s',arguments[i]);}return x;}</script>\n";
}
