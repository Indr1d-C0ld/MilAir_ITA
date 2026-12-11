<?php
/**
 * Watchlist dei velivoli non militari, divisa in gruppi per natura e tipologia.
 *
 * Completa le regole d'interesse (interest_rules: pattern scritti a mano) con un
 * elenco di singoli velivoli, per hex o per marche. Il logger la rilegge da solo
 * quando cambia; un contatto in lista si registra come volo d'interesse, con il
 * nome del gruppo in events.interest e aircraft.interest: distintivo, rombo,
 * filtri, diario, schemi e avvisi sono quelli dei voli d'interesse.
 *
 * Le voci non stanno nel codice: si importano con importa_watchlist.php. I
 * gruppi si accendono e spengono in rules.php.
 */
require_once __DIR__ . '/geo_lib.php';

// Stesso schema in flight_mil_ita.py
const WATCHLIST_SCHEMA = "CREATE TABLE IF NOT EXISTS watchlist (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    hex TEXT, reg TEXT, gruppo TEXT NOT NULL,
    operatore TEXT, tipo TEXT, tipo_icao TEXT,
    opaco INTEGER NOT NULL DEFAULT 0,
    affidabilita TEXT, note TEXT, link TEXT,
    origine TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_watchlist_hex ON watchlist(hex);
CREATE INDEX IF NOT EXISTS idx_watchlist_reg ON watchlist(reg);
CREATE TABLE IF NOT EXISTS watchlist_gruppi (
    gruppo TEXT PRIMARY KEY, label TEXT NOT NULL, natura TEXT NOT NULL,
    colore TEXT NOT NULL, ordine INTEGER NOT NULL DEFAULT 0,
    enabled INTEGER NOT NULL DEFAULT 0, notify INTEGER NOT NULL DEFAULT 0
)";

/**
 * I gruppi: id => [nome della lista, natura, colore, avvisa]. Gli ultimi tre non
 * hanno voci: li riempie il logger (segnalazioni di adsb.fi, operatori USA che
 * chiedono riservatezza, voli che girano a lungo sullo stesso posto).
 */
const WATCHLIST_GRUPPI = [
    'regimi_e_voli_di_stato'        => ['Voli di Stato',          'Istituzionali',       '#f2c14e', 1],
    'organizzazioni_internazionali' => ['Organizzazioni int.',    'Istituzionali',       '#9ad1ff', 1],
    'intelligence_isr_coperture'    => ['Intelligence e ISR',     'Sicurezza e difesa',  '#ff5b6e', 1],
    'opachi_occidentali'            => ['Opachi occidentali',     'Sicurezza e difesa',  '#c77dff', 1],
    'contractor_militari'           => ['Contractor militari',    'Sicurezza e difesa',  '#ff8c42', 1],
    'sorveglianza_frontiere'        => ['Sorveglianza frontiere', 'Sicurezza e difesa',  '#4cc9f0', 1],
    'frontiere_ed_espulsioni_usa'   => ['Frontiere USA',          'Sicurezza e difesa',  '#6c8ebf', 1],
    'cargo_opachi'                  => ['Cargo sorvegliati',      'Cargo',               '#d9a066', 1],
    'ong_ricognizione'              => ['ONG ricognizione',       'Civili specializzati', '#3ddc97', 1],
    'ricerca_scientifica'           => ['Ricerca scientifica',    'Civili specializzati', '#2ec4b6', 0],
    'rilievi_aerofotografia'        => ['Rilievi aerei',          'Civili specializzati', '#b8d96e', 0],
    'oligarchi_ed_elite'            => ['Grandi patrimoni',       'Jet privati',         '#ff9ecb', 0],
    'jet_corporate_vip'             => ['Jet VIP',                'Jet privati',         '#e0b1ff', 0],
    'segnalati_adsbfi'              => ['Segnalati adsb.fi',      'Rilevati da MilAir',  '#cdd7e0', 0],
    'riservati_usa'                 => ['Riservati USA',          'Rilevati da MilAir',  '#a3b1c2', 0],
    'comportamento'                 => ['Voli in cerchio',        'Rilevati da MilAir',  '#ffd166', 0],
];
const WATCHLIST_COLORE = '#5cc8ff';   // le liste scritte a mano in rules.php

/** Il nome di una lista nella lingua della pagina (le liste scritte a mano restano come sono). */
function watchlist_etichetta(?string $lista): string {
    switch ((string)$lista) {
        case 'Voli di Stato':          return t('Voli di Stato');
        case 'Organizzazioni int.':    return t('Organizzazioni int.');
        case 'Intelligence e ISR':     return t('Intelligence e ISR');
        case 'Opachi occidentali':     return t('Opachi occidentali');
        case 'Contractor militari':    return t('Contractor militari');
        case 'Sorveglianza frontiere': return t('Sorveglianza frontiere');
        case 'Frontiere USA':          return t('Frontiere USA');
        case 'Cargo sorvegliati':      return t('Cargo sorvegliati');
        case 'ONG ricognizione':       return t('ONG ricognizione');
        case 'Ricerca scientifica':    return t('Ricerca scientifica');
        case 'Rilievi aerei':          return t('Rilievi aerei');
        case 'Grandi patrimoni':       return t('Grandi patrimoni');
        case 'Jet VIP':                return t('Jet VIP');
        case 'Segnalati adsb.fi':      return t('Segnalati adsb.fi');
        case 'Riservati USA':          return t('Riservati USA');
        case 'Voli in cerchio':        return t('Voli in cerchio');
    }
    return (string)$lista;
}

/** La natura di un gruppo, nella lingua della pagina. */
function watchlist_natura(string $n): string {
    switch ($n) {
        case 'Istituzionali':        return t('Istituzionali');
        case 'Sicurezza e difesa':   return t('Sicurezza e difesa');
        case 'Cargo':                return t('Cargo');
        case 'Civili specializzati': return t('Civili specializzati');
        case 'Jet privati':          return t('Jet privati');
        case 'Rilevati da MilAir':   return t('Rilevati da MilAir');
    }
    return $n;
}

/** Crea le tabelle e i gruppi mancanti, spenti: nessuno si accende da solo. */
function watchlist_prepara(SQLite3 $db): void {
    $db->exec(WATCHLIST_SCHEMA);
    $st = $db->prepare("INSERT OR IGNORE INTO watchlist_gruppi (gruppo, label, natura, colore, ordine, enabled, notify) VALUES (?, ?, ?, ?, ?, 0, ?)");
    $i = 0;
    foreach (WATCHLIST_GRUPPI as $id => [$label, $natura, $colore, $avvisa]) {
        foreach ([$id, $label, $natura, $colore, $i++, $avvisa] as $k => $v) $st->bindValue($k + 1, $v);
        $st->execute();
        $st->reset();
    }
}

/** I gruppi nel database, nell'ordine in cui si mostrano ([] se la watchlist non c'e'). */
function watchlist_gruppi(SQLite3 $db): array {
    $out = [];
    $res = @$db->query("SELECT * FROM watchlist_gruppi ORDER BY ordine");
    while ($res && ($r = $res->fetchArray(SQLITE3_ASSOC))) $out[$r['gruppo']] = $r;
    return $out;
}

/** lista => colore del rombo sulla mappa. */
function watchlist_colori(SQLite3 $db): array {
    return array_column(watchlist_gruppi($db), 'colore', 'label');
}

/**
 * Le liste d'interesse con contatti in archivio, per natura: per i filtri di
 * tabella e mappa. ['Istituzionali' => ['Voli di Stato', ...], ...]; quelle
 * scritte a mano in rules.php stanno sotto «Liste».
 */
function liste_interesse(SQLite3 $db): array {
    if (!interesse_disponibile($db)) return [];
    $natura = array_column(watchlist_gruppi($db), 'natura', 'label');
    $presenti = [];
    $res = $db->query("SELECT DISTINCT interest FROM main.aircraft WHERE interest IS NOT NULL AND interest != '' ORDER BY interest");
    while ($r = $res->fetchArray(SQLITE3_ASSOC)) $presenti[] = $r['interest'];
    // ... e quelle dei contatti militari che stanno nella watchlist
    $res = @$db->query("SELECT DISTINCT g.label FROM main.aircraft a JOIN watchlist w ON w.hex = upper(a.hex)
                        JOIN watchlist_gruppi g ON g.gruppo = w.gruppo AND g.enabled = 1");
    while ($res && ($r = $res->fetchArray(SQLITE3_ASSOC))) if (!in_array($r['label'], $presenti, true)) $presenti[] = $r['label'];
    $out = [];
    foreach ($natura as $label => $n) if (in_array($label, $presenti, true)) $out[$n][] = $label;
    foreach ($presenti as $label) if (!isset($natura[$label])) $out['Liste'][] = $label;
    return $out;
}

/** Le <option> di un filtro per lista, raggruppate per natura. */
function liste_interesse_opzioni(SQLite3 $db, string $scelta = '', string $prefisso = ''): string {
    $h = '';
    foreach (liste_interesse($db) as $natura => $liste) {
        $h .= '<optgroup label="' . htmlspecialchars($natura === 'Liste' ? t('Liste') : watchlist_natura($natura)) . '">';
        foreach ($liste as $l) {
            $h .= '<option value="' . htmlspecialchars($prefisso . $l) . '"' . ($l === $scelta ? ' selected' : '') . '>◆ ' . htmlspecialchars(watchlist_etichetta($l)) . '</option>';
        }
        $h .= '</optgroup>';
    }
    return $h;
}

/** Cosa dice la watchlist di un velivolo: le voci per hex o per marche, la curata a mano per prima. */
function watchlist_voci(SQLite3 $db, string $hex, ?string $reg): array {
    $out = [];
    $st = @$db->prepare("SELECT w.*, g.label, g.natura FROM watchlist w LEFT JOIN watchlist_gruppi g ON g.gruppo = w.gruppo
                         WHERE w.hex = :h OR (:r != '' AND w.reg = :r) ORDER BY w.origine = 'curata' DESC, w.id");
    if (!$st) return $out;
    $st->bindValue(':h', strtoupper($hex));
    $st->bindValue(':r', strtoupper(trim((string)$reg)));
    $res = $st->execute();
    while ($res && ($r = $res->fetchArray(SQLITE3_ASSOC))) $out[] = $r;
    return $out;
}

/** true se la watchlist conosce il velivolo solo per voci non ancora verificate: niente avvisi automatici. */
function watchlist_da_verificare(SQLite3 $db, string $hex, ?string $reg): bool {
    $voci = watchlist_voci($db, $hex, $reg);
    foreach ($voci as $v) if ($v['affidabilita'] !== 'da_verificare') return false;
    return (bool)$voci;
}

/** Perche' un gruppo interessa: la frase che si mostra accanto al distintivo. */
function watchlist_perche(?string $lista): string {
    switch ((string)$lista) {
        case 'Voli di Stato':          return t('Aereo di uno Stato, di un governo, di una casa reale o di un capo di Stato: si muove con visite ufficiali, vertici e crisi.');
        case 'Organizzazioni int.':    return t('Organizzazione internazionale o ente multilaterale: missioni umanitarie, di osservazione o istituzionali.');
        case 'Intelligence e ISR':     return t('Ricognizione, intelligence, forze speciali o supporto nucleare: la sua presenza indica una zona o un momento sotto osservazione.');
        case 'Opachi occidentali':     return t('Operatore civile che fonti aperte collegano a servizi o forze speciali occidentali: attribuzione spesso presunta.');
        case 'Contractor militari':    return t('Società privata che lavora per forze armate: sorveglianza, guerra elettronica, rifornimento, trasporto.');
        case 'Sorveglianza frontiere': return t('Sorveglianza di mare e confini, per Frontex o per autorità nazionali.');
        case 'Frontiere USA':          return t('Agenzie statunitensi di frontiera e voli di espulsione.');
        case 'Cargo sorvegliati':      return t('Cargo che fonti aperte collegano a trasporti militari, sanzioni o zone di conflitto.');
        case 'ONG ricognizione':       return t('Ricognizione civile di organizzazioni non governative, spesso sul Mediterraneo centrale.');
        case 'Ricerca scientifica':    return t('Aereo da ricerca: atmosfera, mare, telerilevamento.');
        case 'Rilievi aerei':          return t('Aerofotografia, cartografia o radiomisure: rotte a pettine e quota costante.');
        case 'Grandi patrimoni':       return t('Jet riconducibile a un grande patrimonio privato.');
        case 'Jet VIP':                return t('Jet aziendale o charter di alto livello.');
        case 'Segnalati adsb.fi':      return t('La rete adsb.fi lo segnala come interessante.');
        case 'Riservati USA':          return t('Marche statunitensi il cui operatore ha chiesto riservatezza (LADD o PIA), su un tipo usato anche per ricognizione. Da solo non prova nulla: molti sono normali jet privati.');
        case 'Voli in cerchio':        return t('Ha girato per un\'ora a quota costante sullo stesso posto.');
    }
    return '';
}

/**
 * La watchlist attiva come mappa, per segnalare anche i contatti militari che vi
 * compaiono: la loro lista d'interesse resta vuota (sono militari per adsb.fi),
 * ma si mostra a quale gruppo appartengono e perche'. Chiave: hex in minuscolo,
 * o 'r:MARCHE'; l'elenco curato a mano prevale.
 */
function watchlist_mappa(SQLite3 $db): array {
    $out = [];
    $res = @$db->query("SELECT w.hex, w.reg, g.label, g.colore FROM watchlist w JOIN watchlist_gruppi g ON g.gruppo = w.gruppo
                        WHERE g.enabled = 1 ORDER BY w.origine = 'curata' DESC, w.id");
    while ($res && ($r = $res->fetchArray(SQLITE3_ASSOC))) {
        $k = $r['hex'] ? strtolower($r['hex']) : 'r:' . strtoupper((string)$r['reg']);
        $out[$k] ??= ['lista' => $r['label'], 'colore' => $r['colore']];
    }
    return $out;
}

/** La voce di watchlist_mappa() per un contatto, o null. */
function watchlist_di(array $mappa, ?string $hex, ?string $reg): ?array {
    $reg = strtoupper(trim((string)$reg));
    return ($reg !== '' ? ($mappa['r:' . $reg] ?? null) : null) ?? $mappa[strtolower(trim((string)$hex))] ?? null;
}

/** Il distintivo di un contatto militare che sta nella watchlist. */
function watchlist_distintivo(array $w, bool $link = true): string {
    $testo = '◈ ' . htmlspecialchars(watchlist_etichetta($w['lista']));
    $attr = ' class="distintivo-interesse distintivo-mil" style="--lista:' . htmlspecialchars($w['colore']) . '" title="'
          . htmlspecialchars(t('Militare, in watchlist: %s', watchlist_perche($w['lista']))) . '"';
    return $link ? '<a href="index.php?' . htmlspecialchars(http_build_query(['tipo' => 'lista:' . $w['lista']])) . '"' . $attr . '>' . $testo . '</a>'
                 : '<span' . $attr . '>' . $testo . '</span>';
}
