<?php
// lingua.php - Il pulsante IT/EN della testata: ricorda la lingua scelta in un
// cookie di sola preferenza e torna alla pagina da cui si e' partiti. La lingua
// non viaggia negli indirizzi delle pagine: cosi' le combinazioni di filtri
// restano le stesse, e chi condivide un collegamento non impone la sua lingua.
require_once __DIR__ . '/percorsi.php';
require_once __DIR__ . '/auth.php';   // safe_local_url() e lingua_lib.php; nessuna sessione

$l = $_GET['l'] ?? '';
if (is_string($l) && in_array($l, MILAIR_LINGUE, true)) {
    setcookie(MILAIR_COOKIE_LINGUA, $l, [
        'expires'  => time() + 365 * 86400,
        'path'     => rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/') . '/',
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}
header('Cache-Control: no-store');
header('Location: ' . safe_local_url($_GET['next'] ?? null));
