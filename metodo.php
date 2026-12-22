<?php
/**
 * Metodo e fonti: da dove vengono i dati, che cosa coprono e che cosa no, come si
 * leggono, chi va ringraziato, che cosa si conserva di chi visita il sito e come si
 * chiede una rimozione. Una pagina sola, in italiano e in inglese (i testi lunghi
 * stanno qui per intero, non nel dizionario delle frasi).
 */
require_once __DIR__ . '/auth.php';
auth_bootstrap();
$en = milair_en();
?>
<!DOCTYPE html>
<html lang="<?= milair_lingua() ?>">
<head>
    <meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $en ? 'Method and sources – MILAIR ITA' : 'Metodo e fonti – MILAIR ITA' ?></title>
    <meta name="description" content="<?= $en
        ? 'Where MilAir ITA data come from, what they cover, how to read them, credits, privacy and how to ask for a removal.'
        : 'Da dove vengono i dati di MilAir ITA, che cosa coprono, come si leggono, crediti, privacy e come chiedere una rimozione.' ?>">
    <link rel="stylesheet" href="style.css">
    <style>
        .metodo { max-width: 860px; margin: 24px auto 60px; line-height: 1.6; }
        .metodo h2 { margin-top: 1.8em; }
        .metodo dt { font-weight: 700; margin-top: .8em; }
        .metodo dd { margin-left: 1.2em; }
        .metodo .indice { columns: 2; font-size: .95em; }
        @media (max-width: 760px) { .metodo .indice { columns: 1; } }
    </style>
</head>
<body>
<?php render_nav('metodo.php'); ?>
<main class="metodo">
<?php if (!$en): ?>
    <h1>Metodo e fonti</h1>
    <p>MilAir ITA archivia i velivoli militari, e una watchlist di velivoli non militari d'interesse, che sorvolano l'Italia e i mari attorno, a partire dai dati ADS-B pubblici. Questa pagina spiega da dove vengono i dati, che cosa coprono e che cosa no, come leggerli e come chiedere una rimozione o una rettifica.</p>
    <ul class="indice">
        <li><a href="#fonti">Da dove vengono i dati</a></li>
        <li><a href="#limiti">Copertura e limiti</a></li>
        <li><a href="#glossario">Come si leggono</a></li>
        <li><a href="#crediti">Fonti, crediti e licenze</a></li>
        <li><a href="#avvertenze">Avvertenze</a></li>
        <li><a href="#rimozioni">Rimozioni e rettifiche</a></li>
        <li><a href="#privacy">Privacy e cookie</a></li>
    </ul>

    <h2 id="fonti">Da dove vengono i dati</h2>
    <p>Ogni minuto il sistema interroga le API pubbliche di <a href="https://adsb.fi/" rel="noopener">adsb.fi</a>, una rete di ricevitori ADS-B gestita da volontari: l'elenco dei velivoli che la rete classifica come militari e, per la watchlist, il traffico nelle zone attorno all'Italia. Un velivolo entra in archivio quando è dentro il perimetro di sorveglianza (Italia, Tirreno, Adriatico e parte del Mediterraneo centrale). Nulla viene dedotto da fonti non pubbliche.</p>

    <h2 id="limiti">Copertura e limiti</h2>
    <ul>
        <li><strong>Si vede solo chi trasmette.</strong> Un velivolo con il transponder spento, o che trasmette solo in modo S senza posizione, non compare. L'assenza di un velivolo non prova che non abbia volato.</li>
        <li><strong>Copertura dei ricevitori.</strong> Dove i ricevitori volontari sono pochi (mare aperto, quote basse, alcune zone interne) la traccia ha buchi; alcune posizioni sono calcolate per multilaterazione (MLAT) e sono meno precise.</li>
        <li><strong>Buchi di raccolta.</strong> Se il server o la rete di adsb.fi si fermano, per quelle ore non ci sono dati (il più lungo: dal 18 al 22 ottobre 2026). Nel Diario e nei riepiloghi un giorno senza dati non è un giorno senza traffico.</li>
        <li><strong>Indirizzi condivisi.</strong> Alcuni transponder restano sull'indirizzo predefinito (000001 e simili), usato da velivoli diversi, spesso militari in esercitazione: per questi indirizzi il velivolo è il nominativo.</li>
        <li><strong>Nominativi insoliti.</strong> Nominativi tattici o «paravento» si registrano così come arrivano, anche quando sembrano errori: possono essere essi stessi un'informazione.</li>
        <li><strong>Valori anomali.</strong> I dati grezzi restano come la fonte li ha dati; primati, massimi e medie usano solo valori credibili (per esempio, nessuna velocità oltre il doppio della media del modello).</li>
    </ul>

    <h2 id="glossario">Come si leggono</h2>
    <dl>
        <dt>Contatto (o registrazione)</dt>
        <dd>Una posizione registrata di un velivolo: al massimo una ogni 30 minuti per velivolo, più una subito se dichiara un'emergenza (squawk 7500, 7600, 7700). Le tracce fitte, un punto al minuto, si vedono nella scheda e sulla mappa.</dd>
        <dt>Velivolo</dt>
        <dd>Un indirizzo ICAO a 24 bit (hex). Per gli indirizzi condivisi, la coppia indirizzo e nominativo.</dd>
        <dt>Operatore</dt>
        <dd>Il codice ICAO del nominativo (es. IAM1495 → IAM), oppure quello stabilito da una regola dell'analista, oppure lo storico del velivolo. Un operatore dedotto ha accanto il segno ≈. Le regole valgono prima del nominativo, perché molti nominativi tattici sembrano codici di compagnia.</dd>
        <dt>Nazione</dt>
        <dd>Il blocco ICAO dell'indirizzo, corretto da regole quando l'indirizzo non basta (velivoli NATO, immatricolazioni di altri Stati).</dd>
        <dt>Rarità</dt>
        <dd>Quanto un velivolo è raro nell'archivio militare, in sei fasce da Common a Mythic: conta in quanti giorni è stato visto (peso doppio), quanto è raro il suo operatore e quanto la sua nazione. Misura la rarità nell'archivio di MilAir, non nel mondo.</dd>
        <dt>Watchlist</dt>
        <dd>Velivoli non militari seguiti per scelta, divisi in gruppi (voli di Stato, intelligence, contractor, frontiere, privati…) con un colore che dice la gravità in cinque fasce. ◆ e cornice intera: volo d'interesse; ◈ e cornice tratteggiata: militare che compare anche nella watchlist. Le attribuzioni ai gruppi vengono da elenchi pubblici e possono essere presunte.</dd>
        <dt>Schemi di volo</dt>
        <dd>Orbita (giri entro 10 NM), circuito (più ampio), rilievo «a pettine» (tratti paralleli e alternati), ingresso in un'area sorvegliata. «Voli in cerchio»: un velivolo qualunque che gira per un'ora sullo stesso posto. I casi probabilmente ordinari (un aereo di linea in attesa, un volo scuola sotto 2.000 ft) restano registrati con una nota.</dd>
        <dt>Interferenze GPS</dt>
        <dd>Gli aerei trasmettono anche la qualità della propria posizione (indici NIC e NACp). MilAir conta, per ora e per celle di un grado, quanti aerei di linea e simili scendono sotto il minimo richiesto (NIC 7, NACp 8) per almeno due rilevamenti di fila. «Probabile disturbo»: almeno due hanno perso la precisione in quella cella; «da valutare»: sono degradati, ma lo erano già arrivando. Si conservano solo i conteggi, mai quali aerei fossero.</dd>
        <dt>Campo osservato e manovre</dt>
        <dd>Se chi gestisce la piattaforma sceglie un aeroporto, MilAir ricava dalle tracce chi vi arriva, chi ne parte e che cosa fa: touch and go, giri campo, passaggi bassi, avvicinamenti, stazionari, attese. Sono deduzioni, segnate ≈ quando il contatto con la pista non è dichiarato dal transponder. Le quote sono corrette con la pressione del bollettino meteo (METAR). Dei voli privati si conserva solo il numero per ora; compagnie ed enti civili restano 90 giorni.</dd>
        <dt>Ore</dt>
        <dd>Le pagine mostrano l'ora italiana, salvo dove è scritto Z o UTC (ora universale). Il Diario segue il giorno di calendario italiano.</dd>
    </dl>

    <h2 id="crediti">Fonti, crediti e licenze</h2>
    <ul>
        <li>Dati ADS-B: <a href="https://adsb.fi/" rel="noopener">adsb.fi</a> e i suoi ricevitori volontari.</li>
        <li>Parte della watchlist: <a href="https://github.com/sdr-enthusiasts/plane-alert-db" rel="noopener">plane-alert-db</a>, Open Database License (ODbL); i gruppi di MilAir ne riclassificano le voci.</li>
        <li>Foto reali degli esemplari: <a href="https://www.planespotters.net/" rel="noopener">Planespotters.net</a> e <a href="https://www.airport-data.com/" rel="noopener">Airport-Data.com</a>, sempre con il nome del fotografo e il link: non se ne tengono copie.</li>
        <li>Foto dei modelli e disegni tecnici: <a href="https://doc8643.com/" rel="noopener">doc8643.com</a>. Silhouette: <a href="https://www.flightdb.net/" rel="noopener">FlightDB</a>. Loghi degli operatori: Virtual Radar Server OperatorFlags.</li>
        <li>Aeroporti e basi: <a href="https://ourairports.com/data/" rel="noopener">OurAirports</a>, pubblico dominio. Partenze e arrivi li ricava MilAir dalle tracce: sono deduzioni, non piani di volo.</li>
        <li>NOTAM: <a href="https://notaminfo.com/" rel="noopener">notaminfo.com</a>. Cartografia: Esri, HERE, Garmin, © OpenStreetMap. Immagini satellitari: Copernicus Sentinel-2. Meteo: OpenWeather. METAR: <a href="https://aviationweather.gov/" rel="noopener">aviationweather.gov</a> (NOAA).</li>
        <li>Software: Leaflet, Leaflet.heat, Leaflet.draw, Chart.js, il carattere JetBrains Mono. Il codice di MilAir ITA è libero (GPL-3.0): <a href="https://github.com/Indr1d-C0ld/MilAir_ITA" rel="noopener">github.com/Indr1d-C0ld/MilAir_ITA</a>.</li>
    </ul>

    <h2 id="avvertenze">Avvertenze</h2>
    <ul>
        <li>I dati possono essere incompleti o errati: vanno verificati prima di trarne conclusioni. Operatore, nazione e gruppo della watchlist sono deduzioni; quelle incerte sono segnate (≈, «da verificare»).</li>
        <li>MilAir ITA non è uno strumento per la sicurezza del volo né per il controllo del traffico aereo.</li>
        <li>Per i velivoli privati la piattaforma mostra dove va un aereo, non chi è a bordo, e non accosta dati personali alle tracce. Le posizioni sono già pubbliche sulle reti ADS-B.</li>
    </ul>

    <h2 id="rimozioni">Rimozioni e rettifiche</h2>
    <p>Chi ritiene che un dato sia sbagliato, o ha titolo per chiedere che un velivolo non venga mostrato, può scrivere con il <a href="richieste.php?tipo=removal">modulo delle richieste</a>, scegliendo «Rimozione o rettifica» e indicando l'indirizzo (hex) o le marche e il motivo. Ogni richiesta viene valutata.</p>

    <h2 id="privacy">Privacy e cookie</h2>
    <ul>
        <li><strong>Cookie</strong>: solo tecnici. La sessione (<code>MILAIRSESSID</code>) nasce solo per chi accede o compila un modulo; <code>milair_lang</code> ricorda la lingua; <code>milair_js</code> serve alla verifica contro i programmi automatici. Nessun cookie di profilazione, nessuna statistica di terzi.</li>
        <li><strong>Registro del server</strong>: indirizzo IP e pagine richieste, per la sicurezza, conservati 14 giorni. I tentativi di accesso all'area riservata: 90 giorni.</li>
        <li><strong>Richieste</strong>: nome, email, messaggio e indirizzo IP servono solo a rispondere; si conservano al massimo un anno.</li>
        <li><strong>Risorse di terzi</strong>: mappe (Esri) e foto reali (Planespotters, Airport-Data) vengono caricati dal browser, che comunica a quei servizi l'indirizzo IP di chi visita.</li>
        <li><strong>Copia per IA</strong>: il testo passa solo dagli appunti di chi legge. MilAir non manda niente a ChatGPT, Claude, Gemini o Grok: apre la loro pagina, e basta. Le risposte di quei modelli non sono di MilAir e vanno verificate.</li>
    </ul>
<?php else: ?>
    <h1>Method and sources</h1>
    <p>MilAir ITA archives the military aircraft, and a watchlist of non-military aircraft of interest, flying over Italy and the surrounding seas, using public ADS-B data. This page explains where the data come from, what they cover and what they do not, how to read them and how to ask for a removal or a correction.</p>
    <ul class="indice">
        <li><a href="#fonti">Where the data come from</a></li>
        <li><a href="#limiti">Coverage and limits</a></li>
        <li><a href="#glossario">How to read them</a></li>
        <li><a href="#crediti">Sources, credits and licences</a></li>
        <li><a href="#avvertenze">Disclaimers</a></li>
        <li><a href="#rimozioni">Removals and corrections</a></li>
        <li><a href="#privacy">Privacy and cookies</a></li>
    </ul>

    <h2 id="fonti">Where the data come from</h2>
    <p>Every minute the system queries the public APIs of <a href="https://adsb.fi/" rel="noopener">adsb.fi</a>, a network of ADS-B receivers run by volunteers: the list of aircraft the network classifies as military and, for the watchlist, the traffic in the areas around Italy. An aircraft enters the archive when it is inside the surveillance perimeter (Italy, the Tyrrhenian and Adriatic seas and part of the central Mediterranean). Nothing is inferred from non-public sources.</p>

    <h2 id="limiti">Coverage and limits</h2>
    <ul>
        <li><strong>Only what transmits can be seen.</strong> An aircraft with its transponder off, or transmitting without a position, does not appear. An aircraft's absence does not prove it did not fly.</li>
        <li><strong>Receiver coverage.</strong> Where volunteer receivers are few (open sea, low altitude, some inland areas) tracks have gaps; some positions are computed by multilateration (MLAT) and are less accurate.</li>
        <li><strong>Collection gaps.</strong> If the server or the adsb.fi network stops, there are no data for those hours (the longest: 18 to 22 October 2026). In the logbook and summaries a day without data is not a day without traffic.</li>
        <li><strong>Shared addresses.</strong> Some transponders are left on the default address (000001 and the like), used by different aircraft, often military ones on exercises: for these addresses the aircraft is the callsign.</li>
        <li><strong>Unusual callsigns.</strong> Tactical or cover callsigns are recorded as they arrive, even when they look like errors: they can be information themselves.</li>
        <li><strong>Anomalous values.</strong> Raw data stay as the source gave them; records, maxima and averages only use credible values (for instance, no speed above twice its model's average).</li>
    </ul>

    <h2 id="glossario">How to read them</h2>
    <dl>
        <dt>Contact (or sighting)</dt>
        <dd>A recorded position of an aircraft: at most one every 30 minutes per aircraft, plus one at once if it declares an emergency (squawk 7500, 7600, 7700). Dense tracks, one point a minute, are on the aircraft page and on the map.</dd>
        <dt>Aircraft</dt>
        <dd>A 24-bit ICAO address (hex). For shared addresses, the pair of address and callsign.</dd>
        <dt>Operator</dt>
        <dd>The ICAO code in the callsign (e.g. IAM1495 → IAM), or the one set by an analyst's rule, or the aircraft's history. An inferred operator is marked ≈. Rules come before the callsign, because many tactical callsigns look like airline codes.</dd>
        <dt>Country</dt>
        <dd>The ICAO block of the address, corrected by rules when the address is not enough (NATO aircraft, registrations of other states).</dd>
        <dt>Rarity</dt>
        <dd>How rare an aircraft is in the military archive, in six tiers from Common to Mythic: it counts on how many days it was seen (double weight), how rare its operator is and how rare its country. It measures rarity in the MilAir archive, not in the world.</dd>
        <dt>Watchlist</dt>
        <dd>Non-military aircraft followed by choice, in groups (state flights, intelligence, contractors, borders, private…) with a colour that tells how serious it is, in five tiers. ◆ and solid frame: flight of interest; ◈ and dashed frame: military aircraft that is also on the watchlist. Group attributions come from public lists and may be presumed.</dd>
        <dt>Flight patterns</dt>
        <dd>Orbit (turns within 10 NM), circuit (wider), «lawnmower» survey (parallel alternating legs), entry into a watched area. «Circling flights»: any aircraft circling over the same place for an hour. Probably ordinary cases (an airliner in a holding, a training flight below 2,000 ft) stay recorded with a note.</dd>
        <dt>GPS interference</dt>
        <dd>Aircraft also broadcast the quality of their own position (the NIC and NACp indicators). For each hour and each one-degree cell, MilAir counts how many airliners and similar aircraft drop below the required minimum (NIC 7, NACp 8) for at least two readings in a row. "Probable interference": at least two lost accuracy in that cell; "to be assessed": they are degraded, but already were on arrival. Only the counts are kept, never which aircraft they were.</dd>
        <dt>Watched airfield and manoeuvres</dt>
        <dd>If whoever runs the platform picks an airport, MilAir works out from the tracks who arrives, who leaves and what they do: touch and go, circuits, low passes, approaches, hovers, holds. They are inferences, marked ≈ when the transponder does not report ground contact. Heights are corrected with the pressure from the weather report (METAR). For private flights only an hourly count is kept; airlines and civil agencies stay for 90 days.</dd>
        <dt>Times</dt>
        <dd>Pages show Italian time, except where Z or UTC is written (universal time). The logbook follows the Italian calendar day.</dd>
    </dl>

    <h2 id="crediti">Sources, credits and licences</h2>
    <ul>
        <li>ADS-B data: <a href="https://adsb.fi/" rel="noopener">adsb.fi</a> and its volunteer receivers.</li>
        <li>Part of the watchlist: <a href="https://github.com/sdr-enthusiasts/plane-alert-db" rel="noopener">plane-alert-db</a>, Open Database License (ODbL); MilAir's groups reclassify its entries.</li>
        <li>Photos of individual aircraft: <a href="https://www.planespotters.net/" rel="noopener">Planespotters.net</a> and <a href="https://www.airport-data.com/" rel="noopener">Airport-Data.com</a>, always with the photographer's name and link: no copies are kept.</li>
        <li>Model photos and technical drawings: <a href="https://doc8643.com/" rel="noopener">doc8643.com</a>. Silhouettes: <a href="https://www.flightdb.net/" rel="noopener">FlightDB</a>. Operator logos: Virtual Radar Server OperatorFlags.</li>
        <li>Airports and bases: <a href="https://ourairports.com/data/" rel="noopener">OurAirports</a>, public domain. MilAir works out departures and arrivals from the tracks: they are inferences, not flight plans.</li>
        <li>NOTAMs: <a href="https://notaminfo.com/" rel="noopener">notaminfo.com</a>. Maps: Esri, HERE, Garmin, © OpenStreetMap. Satellite imagery: Copernicus Sentinel-2. Weather: OpenWeather. METARs: <a href="https://aviationweather.gov/" rel="noopener">aviationweather.gov</a> (NOAA).</li>
        <li>Software: Leaflet, Leaflet.heat, Leaflet.draw, Chart.js, the JetBrains Mono typeface. MilAir ITA's code is free software (GPL-3.0): <a href="https://github.com/Indr1d-C0ld/MilAir_ITA" rel="noopener">github.com/Indr1d-C0ld/MilAir_ITA</a>.</li>
    </ul>

    <h2 id="avvertenze">Disclaimers</h2>
    <ul>
        <li>Data may be incomplete or wrong: check them before drawing conclusions. Operator, country and watchlist group are inferences; uncertain ones are marked (≈, «to be verified»).</li>
        <li>MilAir ITA is not a flight safety or air traffic control tool.</li>
        <li>For private aircraft the platform shows where an aircraft goes, not who is on board, and puts no personal data next to the tracks. The positions are already public on ADS-B networks.</li>
    </ul>

    <h2 id="rimozioni">Removals and corrections</h2>
    <p>Anyone who thinks a piece of data is wrong, or is entitled to ask that an aircraft not be shown, can write through the <a href="richieste.php?tipo=removal">request form</a>, choosing «Removal or correction» and giving the address (hex) or registration and the reason. Every request is assessed.</p>

    <h2 id="privacy">Privacy and cookies</h2>
    <ul>
        <li><strong>Cookies</strong>: technical only. The session (<code>MILAIRSESSID</code>) is created only for those who log in or fill in a form; <code>milair_lang</code> remembers the language; <code>milair_js</code> is used by the check against automated programs. No profiling cookies, no third-party statistics.</li>
        <li><strong>Server log</strong>: IP address and requested pages, for security, kept for 14 days. Login attempts to the reserved area: 90 days.</li>
        <li><strong>Requests</strong>: name, email, message and IP address are used only to reply; they are kept for at most one year.</li>
        <li><strong>Third-party resources</strong>: maps (Esri) and real photos (Planespotters, Airport-Data) are loaded by the browser, which tells those services the visitor's IP address.</li>
        <li><strong>Copy for AI</strong>: the text only goes through the reader's clipboard. MilAir sends nothing to ChatGPT, Claude, Gemini or Grok: it just opens their page. The answers of those models are not MilAir's and must be verified.</li>
    </ul>
<?php endif; ?>
</main>
</body>
</html>
