<?php
// basi_lib.php - Aeroporti, partenze e arrivi: parti comuni a basi.php e scheda.php.
// I voli li ricava il logger (tabella `voli` di tracce.db); i nomi vengono da aeroporti.json.
require_once __DIR__ . '/percorsi.php';

/** codice => [codice, nome, citta', paese, lat, lon, quota_ft, classe] */
function aeroporti(): array {
    static $a = null;
    if ($a === null) {
        $a = [];
        foreach (json_decode((string)@file_get_contents(__DIR__ . '/aeroporti.json'), true) ?: [] as $r) $a[$r[0]] = $r;
    }
    return $a;
}

/** I nomi d'uso dei posti piu' frequenti: OurAirports li ha in inglese o con la dedica. */
const BASI_NOMI = [
    'LIRA' => 'Roma Ciampino', 'LIRF' => 'Roma Fiumicino', 'LIRU' => 'Roma Urbe', 'LIMC' => 'Milano Malpensa', 'LIML' => 'Milano Linate',
    'LIME' => 'Bergamo Orio al Serio', 'LIMF' => 'Torino Caselle', 'LIMA' => 'Torino Aeritalia', 'LIMJ' => 'Genova', 'LIPZ' => 'Venezia Tessera',
    'LIPX' => 'Verona Villafranca', 'LIPE' => 'Bologna', 'LIPK' => 'Forlì', 'LIPO' => 'Brescia Montichiari', 'LIPR' => 'Rimini', 'LIPU' => 'Padova',
    'LIPY' => 'Ancona Falconara', 'LIPQ' => 'Trieste Ronchi', 'LIPI' => 'Rivolto', 'LIRQ' => 'Firenze Peretola', 'LIRN' => 'Napoli Capodichino',
    'LIRI' => 'Salerno', 'LIRS' => 'Grosseto', 'LIRZ' => 'Perugia', 'LIBV' => 'Gioia del Colle', 'LIBD' => 'Bari', 'LIBF' => 'Foggia',
    'LIBG' => 'Grottaglie', 'LIBN' => 'Lecce Galatina', 'LIBP' => 'Pescara', 'LIBC' => 'Crotone', 'LICA' => 'Lamezia Terme', 'LICC' => 'Catania Fontanarossa',
    'LICJ' => 'Palermo Punta Raisi', 'LICP' => 'Palermo Boccadifalco', 'LICT' => 'Trapani Birgi', 'LIEA' => 'Alghero', 'LIEO' => 'Olbia',
    'LIMG' => 'Albenga', 'LIMS' => 'Piacenza San Damiano', 'LIMW' => 'Aosta', 'LIMZ' => 'Cuneo Levaldigi', 'LIQW' => 'Sarzana Luni', 'LIBJ' => 'Vibo Valentia', 'LIDK' => 'Casarsa',
];

/** Il nome breve di una base: «Pratica di Mare Air Base» -> «Pratica di Mare». */
function base_nome(string $codice): string {
    if (isset(BASI_NOMI[$codice])) return BASI_NOMI[$codice];
    $n = aeroporti()[$codice][1] ?? $codice;
    $breve = trim(preg_replace('/\s+(International Airport|Navy Air Base|Air Base|Airport|Airfield|Heliport)\b.*$/u', '', $n));
    return $breve !== '' ? $breve : $n;
}

/** Cella con la base: ≈ se probabile, — se non determinata. */
function base_html(?string $codice, $certo): string {
    if (!$codice) return '<span class="vuoto-msg" title="' . t('Non determinato: la traccia comincia o finisce lontano da una pista') . '">—</span>';
    $e = fn($s) => htmlspecialchars((string)$s);
    return ((int)$certo ? '' : '<span title="' . t('Probabile: la traccia si perde in salita o in avvicinamento') . '" style="cursor:help">≈</span> ')
        . '<a href="basi.php?' . $e(http_build_query(['base' => $codice])) . '" title="' . $e((aeroporti()[$codice][1] ?? $codice) . ' (' . $codice . ')') . '">' . $e(base_nome($codice)) . '</a>';
}

function voli_disponibili(SQLite3 $db): bool {
    return (bool)$db->querySingle("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'voli'");
}
