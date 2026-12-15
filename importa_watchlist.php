#!/usr/bin/env php
<?php
/**
 * Importa la watchlist dei velivoli non militari (vedi watchlist_lib.php).
 *
 *   php importa_watchlist.php lista.csv [curata.json] [--attiva] [--prova]
 *
 * CSV, un velivolo per riga con il suo hex: hex, marche, operatore, tipo,
 *   tipo_icao, gruppo, opaco_occidentale, tag, link (le altre colonne si ignorano).
 * JSON, l'elenco curato a mano: array `velivoli` con categoria, operatore, tipo,
 *   marche e hex (anche piu' d'uno, separati da virgole, o nulli), affidabilita, note.
 *
 * Ogni file sostituisce le voci importate prima dallo stesso tipo di file. Gli
 * hex che il logger ha imparato osservando le marche si conservano.
 * --attiva accende tutti i gruppi (la prima volta); --prova non scrive nulla.
 */
require_once __DIR__ . '/percorsi.php';
if (php_sapi_name() !== 'cli') { http_response_code(403); exit; }
require_once __DIR__ . '/watchlist_lib.php';

// Categorie dell'elenco curato -> gruppi
const CATEGORIE_CURATE = [
    'Opachi occidentali' => 'opachi_occidentali', 'Sorveglianza frontiere' => 'sorveglianza_frontiere',
    'ISR contractor' => 'contractor_militari', 'Guerra elettronica' => 'contractor_militari', 'Supporto' => 'contractor_militari',
    'Ponte aereo' => 'cargo_opachi', 'Voli di Stato' => 'regimi_e_voli_di_stato', 'ONG' => 'ong_ricognizione',
    'Ricerca scientifica' => 'ricerca_scientifica', 'Aerofotografia' => 'rilievi_aerofotografia', 'Radiomisure' => 'rilievi_aerofotografia',
];

function fermati(string $m): never { fwrite(STDERR, "importa_watchlist: $m\n"); exit(1); }
function hex_valido(string $h): string { $h = strtoupper(trim($h)); return preg_match('/^[0-9A-F]{6}$/', $h) ? $h : ''; }
function elenco($v): array { return array_values(array_filter(array_map('trim', explode(',', (string)$v)), fn($x) => $x !== '')); }

$file = []; $attiva = $prova = false;
foreach (array_slice($argv, 1) as $a) {
    if ($a === '--attiva') $attiva = true;
    elseif ($a === '--prova') $prova = true;
    else $file[] = $a;
}
if (!$file) fermati('uso: php importa_watchlist.php lista.csv [curata.json] [--attiva] [--prova]');

$voci = [];   // origine => righe
$righeLog = [];   // si stampa dopo il COMMIT: un output troncato (| head) non deve annullare l'importazione
foreach ($file as $f) {
    $testo = @file_get_contents($f);
    if ($testo === false) fermati("non leggo $f");
    if (str_ends_with(strtolower($f), '.json')) {
        $d = json_decode($testo, true);
        if (!is_array($d['velivoli'] ?? null)) fermati("$f: manca l'array velivoli");
        $voci['curata'] = [];
        foreach ($d['velivoli'] as $v) {
            $gruppo = '';
            foreach (CATEGORIE_CURATE as $inizio => $g) if (str_starts_with((string)($v['categoria'] ?? ''), $inizio)) { $gruppo = $g; break; }
            if ($gruppo === '') { fwrite(STDERR, "categoria sconosciuta, saltata: {$v['categoria']}\n"); continue; }
            $marche = elenco($v['marche'] ?? '');
            $hex = array_map('hex_valido', elenco($v['hex'] ?? ''));
            $accoppiati = count($hex) === count($marche);
            foreach ($marche as $i => $m) {
                $voci['curata'][] = ['hex' => $accoppiati ? $hex[$i] : '', 'reg' => strtoupper($m), 'gruppo' => $gruppo,
                    'operatore' => $v['operatore'] ?? '', 'tipo' => $v['tipo'] ?? '', 'tipo_icao' => '', 'opaco' => $gruppo === 'opachi_occidentali' ? 1 : 0,
                    'affidabilita' => $v['affidabilita'] ?? 'da_verificare', 'note' => $v['note'] ?? '', 'link' => ''];
            }
        }
    } else {
        $h = fopen('php://memory', 'r+'); fwrite($h, preg_replace('/^\xEF\xBB\xBF/', '', $testo)); rewind($h);
        $col = fgetcsv($h, null, ',', '"', '');
        if (!$col || !in_array('hex', $col, true) || !in_array('gruppo', $col, true)) fermati("$f: servono almeno le colonne hex e gruppo");
        $voci['estesa'] = [];
        while (($r = fgetcsv($h, null, ',', '"', '')) !== false) {
            if (count($r) !== count($col)) continue;
            $r = array_combine($col, $r);
            if (hex_valido($r['hex']) === '' || !isset(WATCHLIST_GRUPPI[$r['gruppo']])) continue;
            $voci['estesa'][] = ['hex' => hex_valido($r['hex']), 'reg' => strtoupper(trim($r['marche'] ?? '')), 'gruppo' => $r['gruppo'],
                'operatore' => $r['operatore'] ?? '', 'tipo' => $r['tipo'] ?? '', 'tipo_icao' => $r['tipo_icao'] ?? '',
                'opaco' => ($r['opaco_occidentale'] ?? '') === 'si' ? 1 : 0, 'affidabilita' => 'lista_comunitaria',
                'note' => '', 'link' => preg_match('#^https?://#', $r['link'] ?? '') ? $r['link'] : ''];   // i tag, spesso ironici, non si importano
        }
    }
}

$db = new SQLite3(EVENTS_DB_PATH);
$db->enableExceptions(true);
$db->busyTimeout(30000);
$db->exec('BEGIN IMMEDIATE');
watchlist_prepara($db);
foreach ($voci as $origine => $righe) {
    $prima = (int)$db->querySingle("SELECT COUNT(*) FROM watchlist WHERE origine = '$origine'");
    // Un file tronco o vuoto non deve svuotare la lista in uso
    if (count($righe) < max(1, $prima / 2)) { $db->exec('ROLLBACK'); fermati("$origine: " . count($righe) . " voci contro le $prima di prima, non importo"); }
    $imparati = [];
    $res = $db->query("SELECT reg, hex FROM watchlist WHERE origine = '$origine' AND reg != '' AND hex IS NOT NULL");
    while ($r = $res->fetchArray(SQLITE3_ASSOC)) $imparati[$r['reg']] = $r['hex'];
    $res->finalize();
    $db->exec("DELETE FROM watchlist WHERE origine = '$origine'");
    // L'elenco esteso non ripete un velivolo dell'elenco curato (che lo classifica a mano e
    // decide se e' da verificare), ne' se stesso: prima 13 hex stavano due volte nello stesso
    // gruppo, e una voce estesa scavalcava il «da verificare» della curata.
    $curati = [];
    if ($origine === 'estesa') {
        $res = $db->query("SELECT DISTINCT hex FROM watchlist WHERE origine = 'curata' AND hex IS NOT NULL AND hex != ''");
        while ($r = $res->fetchArray(SQLITE3_NUM)) $curati[$r[0]] = true;
        $res->finalize();
    }
    $gia = [];
    $saltate = 0;
    $st = $db->prepare("INSERT INTO watchlist (hex, reg, gruppo, operatore, tipo, tipo_icao, opaco, affidabilita, note, link, origine) VALUES (?,?,?,?,?,?,?,?,?,?,?)");
    foreach ($righe as $v) {
        if ($v['hex'] === '') $v['hex'] = $imparati[$v['reg']] ?? null;
        if ($v['hex'] && (isset($curati[$v['hex']]) || isset($gia[$v['hex'] . ' ' . $v['gruppo']]))) { $saltate++; continue; }
        if ($v['hex']) $gia[$v['hex'] . ' ' . $v['gruppo']] = true;
        foreach ([...array_values($v), $origine] as $k => $x) $st->bindValue($k + 1, $x);
        $st->execute();
        $st->reset();
    }
    $righeLog[] = date('Y-m-d H:i') . " Watchlist $origine: " . (count($righe) - $saltate) . " voci (prima $prima), " . count(array_filter($righe, fn($v) => $v['hex'] === '')) . " da riconoscere dalle marche"
        . ($saltate ? ", $saltate già nell'elenco curato o doppie" : '') . "\n";
}
if ($attiva) $db->exec("UPDATE watchlist_gruppi SET enabled = 1");
$res = $db->query("SELECT g.label, g.natura, g.enabled, g.notify, (SELECT COUNT(*) FROM watchlist w WHERE w.gruppo = g.gruppo) AS n FROM watchlist_gruppi g ORDER BY g.ordine");
while ($r = $res->fetchArray(SQLITE3_ASSOC)) $righeLog[] = sprintf("  %-22s %-22s %5d  %s%s\n", $r['natura'], $r['label'], $r['n'], $r['enabled'] ? 'attivo' : 'spento', $r['notify'] ? ', avvisa' : '');
$res->finalize();
$db->exec($prova ? 'ROLLBACK' : 'COMMIT');
echo implode('', $righeLog), $prova ? "prova: niente scritto\n" : '';
