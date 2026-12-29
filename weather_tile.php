<?php
require_once __DIR__ . '/percorsi.php';
// Proxy per le tile meteo OpenWeather: nasconde la API key lato server e mette in
// cache su disco per non consumare quota ad ogni richiesta (le mappe OpenWeather si
// aggiornano circa ogni 10 minuti, non serve rinfrescare più spesso).
if (!is_file(__DIR__ . '/map_secrets.php')) { http_response_code(503); exit; }   // livello non configurato
require __DIR__ . '/map_secrets.php';

$allowedLayers = ['clouds_new', 'precipitation_new', 'wind_new', 'temp_new', 'pressure_new'];
$layer = $_GET['layer'] ?? '';
if (!in_array($layer, $allowedLayers, true)) {
    http_response_code(400);
    exit;
}
$z = (int)($_GET['z'] ?? -1);
$x = (int)($_GET['x'] ?? -1);
$y = (int)($_GET['y'] ?? -1);
if ($z < 0 || $z > 18 || $x < 0 || $y < 0 || $x >= 2 ** $z || $y >= 2 ** $z) {   // fuori dalla griglia: niente quota ne' cache
    http_response_code(400);
    exit;
}

$cacheDir = MILAIR_RAM . "/cache/weather/$layer/$z/$x";
$cacheFile = "$cacheDir/$y.png";
$maxAge = 600; // 10 minuti

if (file_exists($cacheFile) && (time() - filemtime($cacheFile)) < $maxAge) {
    header('Content-Type: image/png');
    header('Cache-Control: public, max-age=' . $maxAge);
    readfile($cacheFile);
    exit;
}

// Oltre questo punto la richiesta consuma quota OpenWeather. L'endpoint è
// deliberatamente pubblico (la mappa è consultabile senza login e i layer meteo
// sono offerti anche agli anonimi), quindi va protetto dall'abuso: senza limite
// chiunque conosca l'URL potrebbe prosciugare la quota dell'account iterando
// z/x/y. Le tile già in cache sono servite sopra e non contano nel limite.
// Il piano gratuito di OpenWeather ha un milione di chiamate al mese: 30.000 al giorno in tutto.
if (!quota_servizio('weather', 1500, 30000)) {
    http_response_code(429);
    header('Retry-After: 3600');
    exit;
}

// La cache in RAM entro un tetto, una volta ogni 10 tile nuove: la scadenza da sola non bastava,
// 1500 tile all'ora per visitatore la riempivano prima. (cache_contieni() in percorsi.php)
if (random_int(1, 10) === 1) cache_contieni(MILAIR_RAM . '/cache/weather', 12 * 1048576, 604800);

$url = "https://tile.openweathermap.org/map/$layer/$z/$x/$y.png?appid=" . OPENWEATHER_API_KEY;
$ctx = stream_context_create(['http' => ['timeout' => 10, 'ignore_errors' => true]]);
$data = @file_get_contents($url, false, $ctx);

if ($data === false || !str_starts_with($data, "\x89PNG")) {   // solo un PNG: mai un errore in cache
    if (file_exists($cacheFile)) {
        header('Content-Type: image/png');
        readfile($cacheFile);
        exit;
    }
    http_response_code(502);
    exit;
}

if (!is_dir($cacheDir)) {
    mkdir($cacheDir, 0775, true);
}
file_put_contents($cacheFile, $data);

header('Content-Type: image/png');
header('Cache-Control: public, max-age=' . $maxAge);
echo $data;
