<?php
require_once __DIR__ . '/percorsi.php';
// Proxy per tile satellitari Copernicus Sentinel-2 (Sentinel Hub Process API).
// Gestisce OAuth2 (client_credentials) e mette in cache su disco: le immagini
// satellitari non cambiano nel giro di poche ore (rivisitazione Sentinel-2 ~5 giorni),
// quindi cache aggressiva per contenere le chiamate a pagamento/a quota.
if (!is_file(__DIR__ . '/map_secrets.php')) { http_response_code(503); exit; }   // livello non configurato
require __DIR__ . '/map_secrets.php';

$z = (int)($_GET['z'] ?? -1);
$x = (int)($_GET['x'] ?? -1);
$y = (int)($_GET['y'] ?? -1);
// Zoom limitato: oltre serve troppe chiamate Process API per area coperta
if ($z < 4 || $z > 16 || $x < 0 || $y < 0 || $x >= 2 ** $z || $y >= 2 ** $z) {   // fuori dalla griglia: niente quota ne' cache
    http_response_code(400);
    exit;
}

function tileToBBox($z, $x, $y) {
    $n = 2 ** $z;
    $lonMin = $x / $n * 360.0 - 180.0;
    $lonMax = ($x + 1) / $n * 360.0 - 180.0;
    $latFromY = function ($yy) use ($n) {
        return rad2deg(atan(sinh(M_PI * (1 - 2 * $yy / $n))));
    };
    $latMax = $latFromY($y);
    $latMin = $latFromY($y + 1);
    return [$lonMin, $latMin, $lonMax, $latMax];
}

function getSentinelHubToken() {
    // In JSON, non come file PHP da includere: la cache e' scrivibile da Apache,
    // e un file eseguibile li' dentro sarebbe una porta aperta.
    $tokenCacheFile = MILAIR_RAM . '/cache/sentinelhub_token.json';
    if (file_exists($tokenCacheFile)) {
        $cached = json_decode((string)@file_get_contents($tokenCacheFile), true);
        if (is_array($cached) && ($cached['expires_at'] ?? 0) > time() + 30) {
            return $cached['access_token'];
        }
    }
    $ctx = stream_context_create(['http' => [
        'method' => 'POST',
        'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
        'content' => http_build_query([
            'grant_type' => 'client_credentials',
            'client_id' => SENTINELHUB_CLIENT_ID,
            'client_secret' => SENTINELHUB_CLIENT_SECRET,
        ]),
        'timeout' => 15,
        'ignore_errors' => true,
    ]]);
    $resp = @file_get_contents('https://identity.dataspace.copernicus.eu/auth/realms/CDSE/protocol/openid-connect/token', false, $ctx);
    if ($resp === false) return null;
    $data = json_decode($resp, true);
    if (!isset($data['access_token'])) return null;

    $cacheDir = dirname($tokenCacheFile);
    if (!is_dir($cacheDir)) mkdir($cacheDir, 0775, true);
    $payload = json_encode([
        'access_token' => $data['access_token'],
        'expires_at' => time() + (int)($data['expires_in'] ?? 3000),
    ]);
    file_put_contents($tokenCacheFile, $payload);
    @chmod($tokenCacheFile, 0600);
    return $data['access_token'];
}

$cacheDir = MILAIR_RAM . "/cache/satellite/$z/$x";
$cacheFile = "$cacheDir/$y.jpg";
$maxAge = 86400; // 24 ore

if (file_exists($cacheFile) && (time() - filemtime($cacheFile)) < $maxAge) {
    header('Content-Type: image/jpeg');
    header('Cache-Control: public, max-age=' . $maxAge);
    readfile($cacheFile);
    exit;
}

// Oltre questo punto la richiesta consuma quota Sentinel Hub (Process API, a
// consumo). L'endpoint è deliberatamente pubblico — la mappa è consultabile
// senza login e il layer satellitare è offerto anche agli anonimi — quindi va
// protetto dall'abuso: senza limite chiunque conosca l'URL potrebbe prosciugare
// la quota iterando z/x/y. Le tile già in cache sono servite sopra e non contano.
// Soglia più bassa del meteo: qui ogni chiamata è più costosa.
if (!tile_rate_ok('satellite', 500)) {
    http_response_code(429);
    header('Retry-After: 3600');
    exit;
}

/**
 * Limite di chiamate upstream per IP e per ora, con contatore su file (niente
 * DB: questo endpoint viene invocato a raffica, decine di tile per pannata).
 * Duplicata in weather_tile.php per la stessa ragione delle altre funzioni
 * ripetute nel progetto: nessun include condiviso fra i due proxy.
 */
function tile_rate_ok(string $bucket, int $maxPerHour): bool {
    $dir = MILAIR_RAM . '/cache/ratelimit';
    if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
        return false; // senza un conto non si consuma una quota a pagamento
    }
    $slot = $bucket . '_' . date('YmdH') . '_' . chiave_visitatore();
    $file = "$dir/$slot";

    if (random_int(1, 200) === 1) {
        foreach (glob("$dir/*") ?: [] as $old) {
            if (is_file($old) && (time() - filemtime($old)) > 7200) {
                @unlink($old);
            }
        }
    }

    return contatore_sotto($file, $maxPerHour, 1, true);
}

// La cache in RAM entro un tetto, una volta ogni 10 tile nuove: la scadenza da sola non bastava,
// 500 tile all'ora per visitatore la riempivano prima. (cache_contieni() in percorsi.php)
if (random_int(1, 10) === 1) cache_contieni(MILAIR_RAM . '/cache/satellite', 16 * 1048576, 2592000);

$token = getSentinelHubToken();
if (!$token) {
    if (file_exists($cacheFile)) { header('Content-Type: image/jpeg'); readfile($cacheFile); exit; }
    http_response_code(502);
    exit;
}

[$lonMin, $latMin, $lonMax, $latMax] = tileToBBox($z, $x, $y);

$evalscript = <<<'JS'
//VERSION=3
function setup() {
  return { input: ["B02", "B03", "B04"], output: { bands: 3 } };
}
function evaluatePixel(sample) {
  return [2.5 * sample.B04, 2.5 * sample.B03, 2.5 * sample.B02];
}
JS;

$body = json_encode([
    'input' => [
        'bounds' => [
            'bbox' => [$lonMin, $latMin, $lonMax, $latMax],
            'properties' => ['crs' => 'http://www.opengis.net/def/crs/OGC/1.3/CRS84'],
        ],
        'data' => [[
            'type' => 'sentinel-2-l2a',
            'dataFilter' => [
                'timeRange' => [
                    'from' => gmdate('Y-m-d\TH:i:s\Z', strtotime('-30 days')),
                    'to' => gmdate('Y-m-d\TH:i:s\Z'),
                ],
                'mosaickingOrder' => 'leastCC',
            ],
        ]],
    ],
    'output' => [
        'width' => 256,
        'height' => 256,
        'responses' => [[
            'identifier' => 'default',
            'format' => ['type' => 'image/jpeg'],
        ]],
    ],
    'evalscript' => $evalscript,
]);

$ctx = stream_context_create(['http' => [
    'method' => 'POST',
    'header' => "Content-Type: application/json\r\nAuthorization: Bearer $token\r\n",
    'content' => $body,
    'timeout' => 25,
    'ignore_errors' => true,
]]);
$img = @file_get_contents('https://sh.dataspace.copernicus.eu/api/v1/process', false, $ctx);

if ($img === false || !str_starts_with($img, "\xFF\xD8\xFF")) {   // solo un JPEG: un errore in JSON finiva in cache per un giorno
    if (file_exists($cacheFile)) { header('Content-Type: image/jpeg'); readfile($cacheFile); exit; }
    http_response_code(502);
    exit;
}

if (!is_dir($cacheDir)) {
    mkdir($cacheDir, 0775, true);
}
file_put_contents($cacheFile, $img);

header('Content-Type: image/jpeg');
header('Cache-Control: public, max-age=' . $maxAge);
echo $img;
