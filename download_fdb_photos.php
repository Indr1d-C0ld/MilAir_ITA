#!/usr/bin/env php
<?php
require_once __DIR__ . '/percorsi.php';
if (php_sapi_name() !== 'cli') { http_response_code(403); exit; }

/**
 * Scarica le foto degli aeromobili da FlightDB per ogni HEX univoco e le salva
 * in fdbphotos/{HEX}.jpg. La regola per riconoscere la foto giusta sta in
 * fdb_lib.php. A ogni giro controlla anche i file gia' presenti: quelli che non
 * sono fotografie (le bandiere e le silhouette salvate per errore fino al
 * dicembre 2026) si tolgono e si cercano di nuovo.
 */

$dbPath = EVENTS_DB_PATH;
$photosDir = __DIR__ . '/fdbphotos';

if (!is_dir($photosDir)) {
    mkdir($photosDir, 0775, true);
}

require_once __DIR__ . '/fdb_lib.php';   // fdb_foto(), fdb_file_valido(): una sola regola, niente ripieghi

// Connessione al database
$db = new SQLite3($dbPath, SQLITE3_OPEN_READONLY);
$db->enableExceptions(true);
$db->busyTimeout(5000);

// Ottieni tutti gli HEX univoci
$res = $db->query("SELECT DISTINCT hex FROM aircraft WHERE hex IS NOT NULL AND hex != '' ORDER BY hex");
$hexes = [];
while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
    $hexes[] = $row['hex'];
}

$total = count($hexes);
$downloaded = 0;
$skipped = 0;
$failed = 0;
$rinviati = 0;
$ripuliti = 0;

// Gli hex che FlightDB non ha: si ritentano dopo RITENTA_GIORNI, non a ogni
// giro. Prima 574 contatti senza foto venivano richiesti a flightdb.net quattro
// volte al giorno, con due richieste ciascuno, e il log cresceva di ~2.300
// righe «Nessuna foto» a giro. La memoria sta accanto alle foto, in un file
// scritto una volta per giro e solo se cambia.
const RITENTA_GIORNI = 30;
$fileMancanti = $photosDir . '/.mancanti.json';
$mancanti = json_decode((string)@file_get_contents($fileMancanti), true);
$mancanti = is_array($mancanti) ? $mancanti : [];
$mancantiPrima = $mancanti;
$oggi = gmdate('Y-m-d');
$soglia = gmdate('Y-m-d', time() - RITENTA_GIORNI * 86400);

foreach ($hexes as $hex) {
    $targetFile = $photosDir . '/' . strtoupper($hex) . '.jpg';

    // Gia' presente: si tiene solo se e' una fotografia
    if (file_exists($targetFile)) {
        if (fdb_file_valido($targetFile)) {
            $skipped++;
            unset($mancanti[$hex]);
            continue;
        }
        @unlink($targetFile);
        unset($mancanti[$hex]);   // va cercata subito, con la regola giusta
        $ripuliti++;
    }
    // Gia' cercata da poco senza successo: si riprova piu' avanti
    if (isset($mancanti[$hex]) && $mancanti[$hex] > $soglia) {
        $rinviati++;
        continue;
    }

    $foto = fdb_foto($hex);
    $imageData = $foto['dati'] ?? false;
    $imageUrl = $foto['url'] ?? '';
    if ($imageData === false) {
        // FlightDB non collega una foto di questo velivolo: niente riga di log
        // per ciascuno, basta il conteggio nel riepilogo
        $mancanti[$hex] = $oggi;
        $failed++;
        continue;
    }

    if (file_put_contents($targetFile, $imageData) === false) {
        echo "Errore scrittura per $hex\n";
        $failed++;
        continue;
    }

    echo "Scaricata foto per $hex da $imageUrl\n";
    unset($mancanti[$hex]);
    $downloaded++;
}

// hex spariti dal database: via anche dalla memoria
$mancanti = array_intersect_key($mancanti, array_flip($hexes));
if ($mancanti !== $mancantiPrima) {
    file_put_contents($fileMancanti . '.tmp', json_encode($mancanti)) !== false && rename($fileMancanti . '.tmp', $fileMancanti);
}

echo date('Y-m-d H:i') . " Foto reali (FlightDB): $total HEX | Scaricate: $downloaded | Già esistenti: $skipped | Non trovate: $failed | Rinviate: $rinviati" . ($ripuliti ? " | Tolte perché non erano foto: $ripuliti" : '') . "\n";
