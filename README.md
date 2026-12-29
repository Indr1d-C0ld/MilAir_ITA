# MilAir ITA

Piattaforma web self-hosted per il monitoraggio in tempo reale del traffico aereo **militare** sopra l'Italia — e, a scelta, di altri **voli d'interesse** — basata su dati ADS-B pubblici. Raccoglie, archivia e mostra su una mappa interattiva i contatti dei velivoli, con le tracce dei voli e la posizione viva, una scheda per ogni contatto, il riconoscimento di orbite e circuiti, regole e alert personalizzabili (anche su Telegram), statistiche, un diario giornaliero, gestione utenti multi-ruolo e un'[app Android](android/).

Il progetto è nato come strumento "per aeroappassionati" (spotting/monitoraggio open-source di traffico aereo militare, pratica comune e basata su dati già pubblici) e viene condiviso qui affinché altri possano installarlo, studiarlo e migliorarlo.

![La mappa sull'ultimo mese: i contatti colorati per rarità e orientati secondo la prua, la watchlist con rombi e cerchi nel colore del gruppo, la legenda che spiega i simboli e i gruppi per fascia, la barra dei controlli](docs/mappa.jpg)

| | |
|---|---|
| [![La tabella dei contatti](docs/tabella.jpg)](docs/tabella.jpg) | [![La scheda di un contatto](docs/scheda.jpg)](docs/scheda.jpg) |
| La tabella: filtri, operatore, silhouette, foto | La scheda del contatto: numeri, tracce, nominativi, attività |
| [![Il diario di una giornata](docs/diario.jpg)](docs/diario.jpg) | [![La heatmap](docs/heatmap.jpg)](docs/heatmap.jpg) |
| Il diario: la sintesi di una giornata | La heatmap delle posizioni |
| [![Le rotte del giorno](docs/diario-rotte.jpg)](docs/diario-rotte.jpg) | [![L'app Android su tablet](android/screenshot-tablet.jpg)](android/) |
| Il diario: tutte le tracce del giorno su una cartina, gruppo per gruppo | L'app Android, su tablet |
| [![Copia per IA](docs/copia-per-ia.jpg)](docs/copia-per-ia.jpg) | [![Una bozza controllata](docs/analisi.jpg)](docs/analisi.jpg) |
| Copia per IA: i dati impaginati per la chat che si preferisce | Analista locale: la bozza, con i punti sospetti evidenziati |
| [![Gli schemi di volo](docs/schemi.jpg)](docs/schemi.jpg) | [![Le statistiche](docs/statistiche.jpg)](docs/statistiche.jpg) |
| Gli schemi di volo: orbite e circuiti riconosciuti, sulla cartina e in elenco | Le statistiche dell'archivio |
| [![La watchlist in tabella](docs/watchlist.jpg)](docs/watchlist.jpg) | [![La watchlist sulla mappa](docs/watchlist-mappa.jpg)](docs/watchlist-mappa.jpg) |
| La watchlist: ogni contatto con la sua natura, voli di Stato o intelligence | Sulla mappa: cerchio tratteggiato per i militari in elenco, rombo per i civili |
| [![Condividere la scheda](docs/condividi.jpg)](docs/condividi.jpg) | [![L'immagine da condividere](docs/condividi-immagine.jpg)](docs/condividi-immagine.jpg) |
| Condividere la scheda: testo con il perché, X, Telegram, appunti | L'immagine che accompagna il link: «Dove ha volato» e i dati |

> ⚠️ Questo repository contiene **solo il codice sorgente**. Database, log, sessioni, cache e immagini scaricate automaticamente (foto/silhouette/disegni) **non sono inclusi**: vengono creati e popolati automaticamente al primo avvio e durante l'uso normale (vedi [Installazione](#installazione)).
>
> Il progetto è pensato per stare leggero su un piccolo server con SSD: i database si scrivono solo quando cambia davvero qualcosa, sessioni e cache stanno in RAM, le visite anonime non scrivono nulla.

---

## Indice

- [Come funziona](#come-funziona)
- [Funzionalità principali](#funzionalità-principali)
- [Architettura](#architettura)
- [App Android](#app-android), con [la sua API](#lapi-dellapp)
- [Struttura del progetto](#struttura-del-progetto)
- [Requisiti](#requisiti)
- [Installazione](#installazione)
- [Configurazione chiavi API opzionali](#configurazione-chiavi-api-opzionali)
- [Automazioni (cron / systemd)](#automazioni-cron--systemd)
- [Ruoli utente e sicurezza](#ruoli-utente-e-sicurezza)
- [Fonti dati e crediti](#fonti-dati-e-crediti)
- [Tradurre](#tradurre)
- [Contribuire](#contribuire)
- [Licenza](#licenza)

---

## Come funziona

Il sistema si basa su una pipeline semplice, pensata per essere robusta anche su un piccolo VPS e per non consumare il disco:

1. **Raccolta e registrazione** — [`flight_mil_ita.py`](flight_mil_ita.py), servizio systemd, interroga ogni minuto l'endpoint pubblico `/v2/mil` di [adsb.fi](https://adsb.fi) (solo velivoli identificati come militari) e, se ci sono regole d'interesse attive, il traffico generale nelle zone che coprono l'Italia (`/v3/lat/…/lon/…/dist/250`), filtra i contatti con il perimetro di [`polygons.json`](polygons.json) (confini Italia, da Natural Earth) e li scrive **direttamente** nel database SQLite `events.db`: evento storico, giorno distinto, riepilogo per hex con la serie di giorni consecutivi, identità. Ogni contatto si scrive una volta, quando arriva, in una sola transazione; lo stesso hex resta poi in silenzio per 30 minuti.
   **Prua e tracce fitte.** Di ogni contatto si registra anche la prua, e sulla mappa le sagome puntano dove punta l'aereo. Finché un contatto resta in vista il logger ne tiene la posizione a ogni giro (una al minuto), ma **in memoria**: lo stato sta in due file in `MILAIR_RAM` (tmpfs), da cui la mappa prende la posizione viva («in volo ora») e la traccia del volo in corso. Su disco, in `tracce.db`, finisce una sola riga compressa per volo, a volo finito, e tutte le righe pronte in un'unica transazione al massimo una volta l'ora (`--tracce-scarico`) o alla chiusura del servizio. Un volo si comincia a seguire sopra l'Italia e si segue finché è in vista, anche fuori. Le tracce fitte si conservano un anno (`--tracce-giorni`); `--no-tracce` le spegne.
2. **Dopo ogni registrazione** — il logger lancia [`update_rarity.php`](update_rarity.php) (rarità composita dei contatti, ispirata ai loot table dei GdR: frequenza avvistamenti, rarità dell'operatore/forza aerea e della nazionalità, in 6 fasce a soglie fisse) e [`alert_scan.php`](alert_scan.php) (notifiche). Rarità e avvisi cambiano solo quando arrivano contatti nuovi, quindi non servono cron che girino a vuoto; la rarità scrive solo le righe cambiate.
3. **Presentazione** — l'applicazione PHP legge `events.db` e mostra i contatti su una mappa [Leaflet](https://leafletjs.com/), con arricchimento in background: foto/silhouette/disegni tecnici del modello (scaricati da fonti pubbliche una volta per notte), overlay meteo/satellite, NOTAM, alert e diario.

Tutta la logica di identificazione "è un velivolo militare" avviene lato adsb.fi; l'applicazione si occupa di storicizzazione, arricchimento, visualizzazione e notifica.

Fino all'ottobre 2026 i contatti passavano da un CSV (`mil.csv`) che `csv_to_db.py` rileggeva per intero ogni 5 minuti: per importare un solo evento nuovo riscriveva migliaia di righe già presenti. La pipeline attuale ha tolto quel passaggio.

## Funzionalità principali

- **Mappa live** ([`map.php`](map.php)) con marker per ogni contatto, traccia storica on-demand ([`track.php`](track.php)) che si aggiorna automaticamente cambiando la fascia temporale, con opzione per isolare sulla mappa il solo contatto tracciato, overlay meteo (OpenWeather) e satellitare (Sentinel Hub) opzionali, NOTAM italiani (con l'avviso se la fonte non ne pubblica di nuovi da due giorni, e senza quelli scaduti), e zone geografiche disegnabili/filtrabili.
  Su telefono la cartina prende tutto lo schermo: i periodi rapidi stanno in una barra in basso e gli altri filtri si aprono a richiesta. Lo stesso nell'[app Android](android/).

  <p><img src="docs/mappa-telefono.jpg" alt="La mappa su telefono, nel browser" width="300"> &nbsp; <img src="docs/app-mappa.jpg" alt="La mappa nell'app Android" width="300"></p>

- **Dashboard principale** ([`index.php`](index.php)) con tabella dei contatti, ricerca, filtri, preferiti ([`favorites.php`](favorites.php)), note e correzioni manuali dell'analista su registrazione/callsign/modello ([`save_identity.php`](save_identity.php)), valide in tutte le pagine: mappa, heatmap, statistiche, Diario, rarità e preferiti leggono gli stessi dati corretti; il nominativo corretto riempie i contatti che non ne hanno (o un velivolo con una sola identità) e non copre mai gli altri nominativi usati. Ogni contatto con callsign riconoscibile (es. `IAM9001`) mostra il codice operatore/forza aerea a 3 lettere derivato automaticamente, col relativo logo se disponibile ([`download_opflags.php`](download_opflags.php)) — badge cliccabile come scorciatoia diretta di ricerca filtrata (`?operator=IAM`, sempre su tutto lo storico). Pulsanti 🔄 in tabella permettono il recupero istantaneo ([`fetch_assets_now.php`](fetch_assets_now.php)) di silhouette/foto del modello/disegni/logo mancanti per un singolo contatto, senza attendere il prossimo ciclo cron; è disponibile anche l'aggiornamento automatico della pagina con intervallo regolabile. Le righe delle tre rarità più alte hanno un velo leggero nel colore della rarità e una riga a sinistra (Mythic rosso, Legendary ambra, Epic viola), senza coprire il colore di una regola. Righe di tabella ad altezza fissa e compatta: le note lunghe vengono troncate su una riga (tooltip al passaggio del mouse per leggerle per intero) e le miniature (silhouette, foto reale, foto modello, disegno tecnico) mostrano un'anteprima ingrandita al passaggio del mouse.
- **Voli d'interesse** (a scelta): contatti che per adsb.fi non sono militari ma interessano per la funzione che svolgono (voli di Stato e di governo, dei servizi, di polizia…). Si definiscono in [`rules.php`](rules.php) come regole su hex, callsign, registrazione o modello, raggruppate in liste. Con almeno una regola attiva il logger interroga anche il traffico generale sopra l'Italia (tre richieste in più al minuto) e registra solo i contatti che corrispondono; senza regole non cambia nulla. In tabella e sulla mappa hanno il distintivo ◆ e il filtro «Tipo»/«Contatti», generano un alert dedicato, hanno la loro sezione nel diario, e restano fuori da statistiche, heatmap e totali del diario salvo scelta diversa.
- **Watchlist dei velivoli non militari**, divisa per natura e tipologia (voli di Stato, intelligence, contractor, frontiere, cargo, ONG, ricerca, rilievi, jet privati…): un elenco di singoli velivoli, riconosciuti dall'hex o dalle marche, che si importa con [`importa_watchlist.php`](importa_watchlist.php) e si accende gruppo per gruppo in [`rules.php`](rules.php). Un velivolo in elenco si comporta come un volo d'interesse: distintivo, rombo sulla mappa nel colore del gruppo, filtri, diario, avvisi. I contatti **militari** che vi compaiono restano militari, ma portano il distintivo `◈ gruppo` (cerchio tratteggiato sulla mappa) con il motivo per cui interessano. I **colori dicono la gravità**, in cinque fasce che vanno dai caldi ai freddi: 5 rosso, magenta e rosa (intelligence, sorveglianza in azione), 4 aranci e pesca (supporto militare, voli in cerchio), 3 giallo, lime, senape e crema (Stato e frontiere), 2 verde, petrolio, acqua e ciano (missioni civili, segnalazioni generiche), 1 blu, lavanda e grigio (privati e rilievi). Dentro una fascia i gruppi cambiano anche tinta e chiarezza, così due gruppi non si confondono (distanza minima 0,11 in OKLab, anche per chi confonde rosso e verde va meglio); un gruppo con un colore di una tavolozza precedente passa da solo a quello nuovo, uno ricolorato a mano resta com'è. La cornice dice la natura, intera (◆) per i voli d'interesse e tratteggiata (◈) per i militari. Dalla fascia 4 il distintivo ha un fondo tinto, e sulla mappa il rombo è più pieno e ha un alone salendo di fascia. La legenda della mappa spiega i simboli presenti (rombo, cerchio tratteggiato, fasce, anello d'emergenza) ed elenca i gruppi in vista divisi per fascia, ognuno con il suo simbolo, nel suo colore e con quanti velivoli ci sono. Il rosso pieno resta alle emergenze. Fascia e colore stanno nella tabella `watchlist_gruppi` e si vedono in [`rules.php`](rules.php). Tre gruppi li riempie il logger: i velivoli segnalati da adsb.fi, quelli statunitensi con richiesta di riservatezza (LADD, PIA), e quelli che girano per un'ora a quota costante sullo stesso posto, compresi i rilievi «a pettine». Il repository non contiene elenchi; un buon punto di partenza è [plane-alert-db](https://github.com/sdr-enthusiasts/plane-alert-db) (ODbL).
- **Scheda del contatto** ([`scheda.php`](scheda.php)): tutto quello che l'archivio sa di un velivolo in una pagina — identità e immagini, primo e ultimo avvistamento, giorni e record, cartina con le tracce del periodo scelto e la posizione viva se è in volo, attività per ora del giorno e negli ultimi 90 giorni, nominativi e marche usati, ultime registrazioni, voli seguiti con la traccia fitta, note (pubbliche: chi le scrive lo legge accanto al campo) e (dopo il login) i suoi alert. La pagina non aspetta le foto: se non le ha già in RAM le chiede il browser. Si apre con 🪪 dalla tabella, dal popup della mappa e dagli avvisi.
- **Schemi di volo**: sulle tracce che tiene in memoria il logger riconosce l'**orbita** (il volo gira in tondo su un punto), il **circuito** (ippodromo più largo: rifornitori, radar volanti, pattugliamenti) e l'**ingresso in un'area sorvegliata** (un profilo geografico di [`geofilter.php`](geofilter.php) con «Avvisa»). Ogni schema si registra una volta per volo (tabella `schemi`, una riga solo quando succede), compare nello strato «Schemi di volo» della mappa e nella scheda del contatto. Gli ingressi nelle aree avvisano sempre; orbite e circuiti solo per voli d'interesse, watchlist e contatti da Rare in su, perché fra addestramento e attese sono frequenti. Le soglie sono costanti `SCHEMA_*` in testa a [`flight_mil_ita.py`](flight_mil_ita.py); `--no-schemi` li spegne.
- **Motore di regole personalizzate** ([`rules.php`](rules.php)) per evidenziare righe, mappare nazionalità, marcare contatti (es. ❓ = in watchlist) e generare note automatiche in base a pattern su hex/reg/callsign/modello. Se più regole dello stesso tipo corrispondono vince la più recente.
- **Operatore anche dove il nominativo non lo dice**: oltre al codice a 3 lettere letto dal nominativo (`IAM1495` → IAM), l'operatore si ricava dalle **regole operatore** dell'analista (in [`rules.php`](rules.php): campo + pattern → codice, per i nominativi tattici o per marche e blocchi di hex) e, in mancanza, dallo **storico dello stesso velivolo**, quando ha volato con nominativi di un solo operatore; se lo storico ne indica più d'uno la cella resta vuota. Un operatore dedotto è segnato con `≈` in tabella e nella scheda, con la spiegazione al passaggio del mouse; filtri, export e classifica delle statistiche usano lo stesso criterio.
- **Schemi di volo in una pagina** ([`schemi.php`](schemi.php)): orbite, circuiti e ingressi nelle aree sorvegliate riconosciuti dal logger, tutti insieme, con filtri per tipo, periodo e contatto, la cartina con i cerchi, i posti dove si gira più spesso e l'elenco con operatore, modello e quota. Pubblica e nelle due lingue, come la tabella.
- **Basi e rotte** ([`basi.php`](basi.php)): da dove partono e dove arrivano i voli, con la cartina, le basi più usate, le rotte più volate e gli ultimi voli; un clic su una base mostra solo i suoi. Il logger confronta il primo e l'ultimo punto della traccia con le piste di [`aeroporti.json`](aeroporti.json): **certo** se è entro 2,5 miglia e 1.000 piedi dalla pista, **probabile** (≈) se è entro 8 miglia in salita o in avvicinamento, altrimenti non determinato. Sono deduzioni, non piani di volo: su 2.837 voli reali, dove il volo successivo riparte da un posto noto questo coincide con l'arrivo 365 volte su 366 (certi) e 112 su 115 (probabili). Un volo si segue da quando entra sull'Italia, quindi gli arrivi noti sono più delle partenze. Partenza e arrivo compaiono anche fra i «Voli seguiti» della scheda.

  <p><img src="docs/basi.jpg" alt="La pagina Basi e rotte" width="640"></p>

- **Condividere la scheda di un velivolo** (pulsante «Condividi» in [`scheda.php`](scheda.php)): un testo ordinato e modificabile, con una presentazione e i motivi per cui il contatto interessa (gruppo della watchlist, rarità, schemi di volo, volo in corso), e un'immagine 1200×630 con la cartina di «Dove ha volato» nel periodo scelto e le immagini del modello ([`condividi_immagine.php`](condividi_immagine.php)). Pulsanti per X e Telegram (che copiano anche l'immagine negli appunti, da incollare nel post), copia del link, del testo o dell'immagine, download dell'immagine e, sul telefono e nell'app Android 1.6, il pannello di condivisione del sistema con l'immagine allegata. Il testo è sempre quello completo, anche per X; si scrive in italiano, in inglese o, come scelta predefinita, nelle due lingue in un post solo (**IT + EN**), con hashtag del contesto; la rarità è spiegata (fascia su sei). Si parte dalle ultime 24 ore. Il link ([`condividi.php`](condividi.php)) è un percorso senza parametri: X e Telegram ne mostrano l'anteprima con l'immagine, chi lo apre arriva sulla scheda. La foto reale dell'esemplare non entra mai nell'immagine (le condizioni delle fonti lo vietano): va nel testo, con il nome del fotografo. Servono GD con FreeType e i caratteri DejaVu (`fonts-dejavu-core`).
- **Interferenze GPS** ([`gps.php`](gps.php)): cartina e tabella delle zone in cui più aerei perdono insieme la precisione della posizione. Il logger legge gli indici `nic` e `nac_p` del traffico generale che già scarica per i voli d'interesse (nessuna richiesta in più; senza regole o gruppi d'interesse attivi non ci sono dati) e scrive una volta l'ora i conteggi per cella di un grado: aerei visti, degradati per almeno due giri di fila, e fra questi quelli che prima avevano la posizione buona. Chi arriva già degradato può aver incontrato il disturbo a migliaia di chilometri: da solo vale «da valutare», non «probabile disturbo». Mai quali aerei fossero. Le soglie (2 aerei e il 10% della cella) sono provvisorie, e non generano avvisi.

  <p><img src="docs/gps.jpg" alt="La pagina Interferenze GPS" width="640"></p>

- **La propria stazione ADS-B** ([`stazione.php`](stazione.php), facoltativa): se si ha un ricevitore con readsb e tar1090, il logger ne legge ogni minuto lo stato e la piattaforma mostra a quali voli dell'archivio ha contribuito (📶 in tabella, i minuti ricevuti nei «Voli seguiti» della scheda), quanto traffico riceve ora per ora, la copertura con la quota più bassa sentita, segnale, rumore e disponibilità. È un ausilio, non una fonte: non aggiunge né modifica contatti. Si accende creando `stazione.json` accanto ai database, senza riavvii: `{"url": "http://IP/tar1090", "nome": "La nostra stazione", "visibile": "admin"}`. **Attenzione alla privacy**: i voli e le zone ricevute rivelano dove sta l'antenna, quindi di base la vedono solo gli amministratori; `"visibile"` può valere anche `utenti` o `tutti`. Agli altri la pagina risponde come se non esistesse.
- **Il campo osservato** ([`campo.php`](campo.php), facoltativo): chi arriva, chi parte e chi si addestra su un aeroporto a scelta, entro 5 miglia e 3.000 piedi. La pagina mostra chi c'è adesso, la cartina delle tracce, i velivoli abituali, i giorni e le ore in cui si vola e le **manovre riconosciute**:

  | Manovra | Come si riconosce |
  |---|---|
  | Touch and go | scende in pista e riparte senza fermarsi: certo se il transponder dichiara il contatto con il suolo, probabile (≈) se arriva sotto i 100 piedi e risale |
  | Giri campo | torna basso sul campo più volte, a 2-15 minuti di distanza, entro 6 miglia |
  | Passaggio basso | scende sotto i 500 piedi e risale senza toccare (anche un avvicinamento interrotto) |
  | Avvicinamento diretto | allineato alla pista da almeno 4 miglia, in discesa regolare |
  | Scalo breve | si ferma a terra, o quasi, e riparte nello stesso volo |
  | Stazionario | quasi fermo in volo per almeno un minuto: solo gli elicotteri |
  | Attesa in volo | almeno un giro e mezzo dalla stessa parte entro 10 miglia |

  Sono indizi ricavati dalla traccia, non dichiarazioni del pilota; non si riconoscono autorotazioni, formazioni e aperture militari sulla pista. La quota trasmessa è riferita a 1013 hPa e su un campo può sbagliare di centinaia di piedi: il logger la corregge con la pressione del METAR ([aviationweather.gov](https://aviationweather.gov/)). Con un punto al minuto un touch and go sfugge: solo mentre un militare o un velivolo seguito è vicino e basso, il logger legge la zona del campo ogni 10 secondi. **Dei voli privati si tiene soltanto il conto per ora**, senza hex, marche né orario preciso; compagnie ed enti civili restano 90 giorni, militari e velivoli seguiti sempre. Al primo avvio i passaggi si ricavano anche dalle tracce già in archivio.

  Si accende creando `campo.json` accanto ai database, senza riavvii; `piste` è facoltativo (soglia del primo numero e soglia opposta) e serve a dire quale pista è stata usata:

  ```json
  {"icao": "LIPZ", "piste": [{"nome": "04R/22L", "a": [45.4941, 12.3377], "b": [45.5162, 12.3660]}]}
  ```

  La pagina è pubblica e un aeroporto vicino a casa dice in che zona si abita: sceglierlo di conseguenza. L'idea della zona attorno a un punto viene da [AboveTustin](https://github.com/kevinabrandon/AboveTustin); il codice è scritto da capo.

  <p><img src="docs/campo.jpg" alt="La pagina del campo osservato, con l'aeroporto di esempio" width="640"></p>

- **La scheda tecnica di chi passa sul campo** ([`campo_scheda.php`](campo_scheda.php), [`campo_avvisa.php`](campo_avvisa.php)): ogni passaggio di un militare o di un velivolo seguito ha un'immagine con la cartina della traccia, le manovre numerate, i profili di quota e velocità e la telemetria che il velivolo ha trasmesso: velocità indicata e vera, Mach, salita e discesa, rollio, vento e temperatura in quota, quota e pressione impostate a bordo, squawk, qualità del segnale. Quello che manca lo dichiara, distinguendo ciò che il velivolo non trasmette dai passaggi registrati prima che la telemetria si raccogliesse. Dice anche quante volte quel velivolo è già passato. Si apre dall'elenco dei passaggi.

  Con `"avvisi": true` in `campo.json` la scheda **arriva da sola su Telegram**: un messaggio quando il velivolo entra nella zona, e lo stesso messaggio si aggiorna quando ne esce e quando il passaggio è finito. Ogni messaggio porta alla traccia di quell'ora su adsb.fi e, se c'è, alla foto reale dell'esemplare, citata con il fotografo e mai copiata. Si può restringere: `"avvisi": {"classi": ["mil"], "salta": ["H500", "IAM12"]}`, dove `classi` sono `mil`, `int` (velivoli seguiti) e `civ`, e `salta` elenca prefissi di hex, nominativo, marche o modello. I privati non si annunciano mai. È l'avviso in diretta per chi amministra: va alla sua chat, non nel canale pubblico.

  Con `"canale": true` la scheda di **ogni passaggio concluso esce anche nel [canale Telegram pubblico](canale_telegram.php)** ([`canale_campo_lib.php`](canale_campo_lib.php)): un post solo, con l'immagine e il testo in italiano e in inglese, dopo la stessa attesa degli altri post contata dalla fine del passaggio, così non dice in diretta chi c'è. Dei velivoli seguiti escono solo quelli di un gruppo che avvisa e con un'attribuzione verificata; se alla cartina manca un pezzo si riprova al giro dopo. Anche qui si può restringere: `"canale": {"classi": ["mil"], "salta": ["H500"], "attesa_min": 45}`. È spento se non lo si chiede: chi osserva un campo vicino a casa dice a tutti dove abita. `php canale_telegram.php --prova HEX-INIZIO` stampa il post di un passaggio senza inviarlo.

  L'immagine la disegna MilAir con GD, **tutta in RAM** e in meno di un secondo: nessun browser aperto a fotografare la mappa di altri. Sul disco va soltanto la telemetria, qualche centinaio di byte per passaggio, nella scrittura oraria che c'era già.

  <p><img src="docs/scheda-campo.jpg" alt="La scheda tecnica di un passaggio: un volo simulato sull'aeroporto di esempio" width="640"></p>

- **Raccolta sorvegliabile**: a ogni giro il logger scrive `raccolta.json` in `MILAIR_RAM`, con l'ora del giro e, per ogni fonte, l'ultima risposta valida e i fallimenti di fila (una risposta vuota dell'elenco militare, che è mondiale, conta come guasto). Ogni cerchio del traffico generale ha il suo conto, e per la fonte vale quello messo peggio. Un velivolo dai dati malformati si salta e si segnala nel registro, senza fermare gli altri; se l'elenco militare non risponde, i militari visti nei cerchi si registrano comunque; contatti e schemi non scritti perché il database è occupato si ritentano al giro dopo. Serve a un controllo esterno per distinguere un guasto da un cielo tranquillo: di notte 3-6 ore senza contatti sono normali.
- **Anomalie** ([`anomalie.php`](anomalie.php), riservata da collaboratore in su): velivoli che fanno qualcosa di diverso dalle loro abitudini, ognuno confrontato solo con la propria storia, con il motivo in chiaro («usa XYZ12; di solito ABC, 74 volte su 74»). Cinque tipi: nominativo con un prefisso mai usato, volo senza nominativo per almeno due rilevamenti di fila, ritorno dopo un'assenza lunga, orario mai visto, picco di velivoli di un operatore. Le soglie sono in testa a [`anomalie_lib.php`](anomalie_lib.php). Sono indizi: nessun contatto viene modificato o nascosto, gli indirizzi condivisi restano fuori, e gli avvisi arrivano nella campanella e nel journal; nel canale Telegram pubblico escono, con il motivo nelle due lingue, solo se la sua configurazione le chiede (tipo `anomalia`). Alla prima esecuzione si ricostruiscono gli ultimi 30 giorni, senza avvisi.
- **Sistema di alert** ([`alert_scan.php`](alert_scan.php), lanciato dal logger dopo ogni registrazione) che genera notifiche per: contatti in watchlist che ricompaiono, squawk di emergenza (7500/7600/7700), schemi di volo (orbite, circuiti, ingressi nelle aree sorvegliate), voli d'interesse, contatti mai visti prima con rarità *Mythic*/*Legendary* ([`update_rarity.php`](update_rarity.php)), comportamenti insoliti, corrispondenze con le regole personalizzate, e regole di notifica su contatti non ancora visti (hex/callsign/reg attesi). La campanella nel menu apre le ultime notifiche, con il titolo per intero; quelle da leggere hanno una riga ambra a sinistra.
- **Canale Telegram automatico** ([`canale_telegram.php`](canale_telegram.php), facoltativo): un post per ogni velivolo d'interesse, al massimo uno al giorno per velivolo, in un canale Telegram di cui un bot è amministratore. Si sceglie con `tipi` quali alert pubblicare: voli d'interesse, watchlist, schemi di volo, contatti rari e squawk di emergenza se non detto; in più, a richiesta, i velivoli fuori dalle loro abitudini (`anomalia`: il post dice che cosa c'è di insolito e ricorda che è un indizio, e se il post del giorno era già uscito ne esce un altro), gli schemi probabilmente ordinari (`pattern_dubbio`, con la nota) e le regole di notifica (`custom_rule`). Le richieste di accesso non si pubblicano mai; il post parte qualche tempo dopo l'alert (45 minuti se non detto), quando la cartina di «Dove ha volato» ha una traccia vera. Il testo è quello del pulsante Condividi della scheda, in italiano e in inglese in un messaggio solo, con il link alla scheda e la sua anteprima grande sopra il testo. Al primo giro si segna l'ora: gli alert precedenti non si pubblicano. Un post non esce due volte: gira un processo alla volta, lo stato si scrive prima della chiamata, e se la risposta di Telegram si perde dopo l'invio non si ripete; un errore di rete invece non conta come tentativo. `--prova` stampa i post invece di inviarli, `--invia HEX` manda subito quello di un velivolo.
- **Riepiloghi nel canale** ([`canale_riepiloghi.php`](canale_riepiloghi.php), facoltativo, con lo stesso canale): ogni mattina il giorno prima, il lunedì la settimana prima, dai riassunti del Diario. Nelle due lingue: velivoli militari e contatti con il confronto (media dei 7 giorni prima, o la settimana prima), ora di punta o giorno più intenso, operatori, nazioni e modelli, ciò che non si vedeva da 14 giorni, contatti rari, la watchlist per fascia di gravità (un quadratino colorato per fascia: Telegram non ha colori), schemi di volo, emergenze. L'anteprima del link è un'immagine 1200×630 ([`diario_immagine.php`](diario_immagine.php)): a sinistra le rotte del periodo sull'Italia, i militari in ambra e la watchlist nel colore del gruppo, gli schemi di volo; a destra la data, i numeri, le ore (o i giorni) e i gruppi della watchlist. Il link ([`diario_condividi.php`](diario_condividi.php), un percorso senza parametri come quello delle schede) porta al Diario. `--prova` stampa il post, `--di-nuovo` lo rimanda.
- **Avvisi sul telefono**: ogni alert lascia una riga `ALERT {json}` nel registro di sistema (identificativo `milair-alert`, `journalctl -t milair-alert`), che un bot già presente sul server può inoltrare; in alternativa MilAir li manda da sé a una chat Telegram, compilando [`telegram_secrets.php`](telegram_secrets.php.example). L'avviso porta titolo, dettaglio e i link a mappa e tabella.
- **Statistiche e heatmap** ([`stats.php`](stats.php), [`heatmap.php`](heatmap.php)) su nazionalità (con bandierine), modelli, frequenza dei contatti, e classifiche (forze aeree/compagnie con logo, callsign, registrazioni). Giorni e ore sono sempre quelli del calendario italiano (Europe/Rome), anche se il database memorizza gli istanti in UTC: il pulsante "Oggi" di tabella, mappa e heatmap copre il giorno di calendario, non le ultime 24 ore.
- **Diario di bordo** ([`diary.php`](diary.php)): una sintesi giornaliera deterministica dei contatti (per ora, per operatore/nazionalità/modello, mezzi ricorrenti, contatti rari, squawk di emergenza, novità rispetto ai 14 giorni precedenti, più una sezione a parte per i voli d'interesse del giorno, lista per lista, e una per gli schemi di volo riconosciuti; i numeri d'insieme restano quelli del traffico militare). Con [`diary_build.php`](diary_build.php) (cron notturno) la voce di ieri viene calcolata e **pubblicata automaticamente**; senza cron resta calcolabile e pubblicabile a mano dall'admin. Pubblica in lettura solo per i giorni effettivamente pubblicati, 60 per pagina. Ogni giorno ha la cartina **«Le rotte del giorno»**: tutte le tracce insieme, i militari in ambra e ogni gruppo della watchlist nel suo colore, da accendere e spegnere; toccando una traccia si legge di chi è e si apre la scheda. È la stessa cartina del riepilogo nel canale Telegram. Dove i dati mancano per più di venti minuti la linea si interrompe, e un contatto di cui c'è solo la posizione resta un punto: nessun tratto è inventato. Rigenerare un giorno chiuso non cambia i suoi contatti rari: restano quelli giudicati allora. Supporta opzionalmente una sintesi narrativa generata da un assistente IA in esecuzione su un server [Ollama](https://ollama.com) nella propria rete locale ([`ai_lib.php`](ai_lib.php), mai un servizio cloud, sempre un passo manuale): la bozza generata va riletta prima di pubblicarla, e la pagina avvisa che il testo viene da un modello.
- **Copia per IA** ([`ia_lib.php`](ia_lib.php), [`ia_copia.js`](ia_copia.js)): su scheda, Diario, schemi, campo osservato e anomalie un pulsante impagina i dati della pagina in un testo pronto da incollare in ChatGPT, Claude, Gemini o Grok. **I numeri li calcola MilAir, il modello li racconta**: picchi, quote e durate stanno già nei «Fatti calcolati», perché è lì che i modelli sbagliano; seguono le tabelle, i limiti dei dati, la domanda (pronta o scritta a mano) e le regole contro le invenzioni. Il testo passa solo dagli appunti: nell'indirizzo del servizio non finisce niente. Watchlist, note, anomalie e stazione restano fuori finché non le si aggiunge, il testo dice che cosa manca, e chi non ha un accesso non le può chiedere.
- **Analista locale** ([`analisi.php`](analisi.php), [`ia_coda.php`](ia_coda.php), [`analista/`](analista/), facoltativo, da collaboratore in su): «Analizza in casa» mette lo stesso testo in coda, e un computer della propria rete con [Ollama](https://ollama.com) lo ritira **via SSH**, lo fa scrivere al modello e riconsegna una bozza. Nessuna porta si apre e il server non deve sapere dove sta quel computer: se è spento, i lavori aspettano. Un **controllo automatico** confronta la bozza con i dati ed evidenzia in rosso codici, sigle e orari che non ci sono, in giallo i numeri senza riscontro, i valori veri presi dalla riga di un altro velivolo o di un altro volo e le parole che interpretano invece di riferire; il modello ha un'occasione per correggersi, poi legge una persona. Solo l'amministratore approva, e la sintesi di una giornata può passare nel Diario. Il controllo non capisce il testo: per questo resta sempre una bozza.
- **Due lingue**: le pagine pubbliche (tabella, mappa, heatmap, statistiche, diario, preferiti, scheda del contatto, richieste, accesso) si leggono in italiano o in inglese. Si sceglie con il pulsante **IT / EN** in testata, che ricorda la scelta in un cookie di sola preferenza; senza scelta decide la lingua del browser. La lingua non viaggia negli indirizzi, quindi i collegamenti restano gli stessi. Restano in italiano le pagine riservate, gli alert e ciò che scrivono gli analisti (note, regole, sintesi del diario). Vedi [Tradurre](#tradurre).
- **Metodo e fonti** ([`metodo.php`](metodo.php)): da dove vengono i dati, che cosa coprono e che cosa no, glossario, crediti e licenze, avvertenze, privacy e cookie, e come chiedere una rimozione o una rettifica (con il modulo delle richieste). È nel menu di ogni pagina.
- **Indirizzi condivisi e nominativi insoliti**: i transponder lasciati sull'indirizzo predefinito (`000001` e simili) li usano velivoli diversi, spesso militari in esercitazione; si registrano come gli altri, ma il velivolo è il nominativo (silenzio, avvisi, tracce, post, link, conteggi del Diario e segni sulla mappa per nominativo). Dove le posizioni restano insieme, nella scheda dell'indirizzo, si disegnano come punti e non come una rotta. I nominativi tattici o «paravento» non si ripuliscono: si registrano come arrivano.
- **Gestione utenti multi-ruolo** ([`admin_users.php`](admin_users.php)) e un modulo di richiesta accesso pubblico con approvazione manuale da parte di un admin ([`richieste.php`](richieste.php) → [`admin_richieste.php`](admin_richieste.php)). Nessun registro di ogni richiesta nel database: le visite si leggono dai log del server web.
- **Export dati** (dopo il login): [`export.php`](export.php) esporta in CSV (o in versione stampabile/PDF dal browser) esattamente le righe che la tabella mostra con gli stessi parametri — filtri, pulsanti rapidi, correzioni manuali, note automatiche e ordinamento, senza paginazione — perché tabella ed export condividono la stessa pipeline ([`table_lib.php`](table_lib.php)); [`export_rules.php`](export_rules.php) esporta le regole in JSON (reimportabili da `rules.php`).

## App Android

Nella cartella [`android/`](android/) c'è un'app per telefono e tablet Android, con l'APK pronto ([`MilAir_ITA-Android-2.0.apk`](android/MilAir_ITA-Android-2.0.apk)) e i **sorgenti** (Kotlin, Jetpack Compose). Dalla 2.0 è **tutta nativa**: niente pagine del sito dentro una finestra, ma schermate proprie, che leggono i dati da [`api.php`](api.php). Mappa con posizioni vive e tracce, elenco dei contatti con ricerca e filtri, scheda, avvisi con notifiche in background, Diario con le rotte del giorno, schemi di volo, statistiche, basi, interferenze GPS; i collaboratori scrivono note, preferiti e correzioni. Due riquadri sui tablet, copia dei dati per quando manca la rete, blocco con impronta, italiano e inglese. Dettagli, installazione e compilazione nel [README dell'app](android/README.md).

<p><img src="docs/app-mappa.jpg" alt="La mappa nell'app Android, con un volo scelto e la sua traccia" width="260"> &nbsp; <img src="docs/app-scheda.jpg" alt="La scheda del contatto nell'app Android" width="260"> &nbsp; <img src="docs/app-rotte.jpg" alt="Le rotte di un giorno del Diario nell'app Android" width="260"></p>

### L'API dell'app

`api.php?r=RISORSA` risponde in JSON, con la stessa logica delle pagine (le librerie `*_lib.php`): una regola sta scritta in un posto solo. Non è un'API pubblica documentata per terzi: segue l'app, e può cambiare con lei.

- Ogni richiesta porta l'intestazione `X-MilAir-App` con la versione: un altro sito non può farla partire dal browser di chi visita, e i cookie del sito non contano.
- Chi ha un account entra con nome e password e riceve una **chiave per dispositivo** (`X-MilAir-Token`), 256 bit casuali. Il server ne conserva solo l'impronta SHA-256. La chiave cade dopo 90 giorni senza uso, dopo un anno, al cambio di password, se l'utente è disattivato o se la si revoca dall'app.
- Gli accessi passano dagli stessi limiti della pagina di login; le letture ne hanno uno per visitatore, al minuto.
- Le scritture vogliono il metodo POST e il ruolo di collaboratore; un avviso, un giorno ritirato del Diario o la stazione che non si possono vedere rispondono 404, come sul sito.

## Architettura

```
┌──────────────────┐   HTTPS    ┌───────────────────┐
│ opendata.adsb.fi │ ─────────▶ │ flight_mil_ita.py │  (systemd, ogni 60 s)
└──────────────────┘            └─────────┬─────────┘
                                          │ solo contatti nuovi, una transazione
                                          ▼
                                  events.db (SQLite)
                                          │ dopo ogni registrazione
                                          ├──▶ update_rarity.php (solo righe cambiate)
                                          └──▶ alert_scan.php    (→ auth.db)

          index.php / map.php / stats.php / heatmap.php / diary.php  (letture)
          api.php (JSON, per l'app Android) ─── stesse librerie *_lib.php
          auth.php → auth.db (utenti, tentativi di login, alert, richieste)
```

Quattro database SQLite, ciascuno con una responsabilità precisa:

| Database | Contenuto |
|---|---|
| `events.db` | Contatti radar storicizzati, regole, preferiti, note, cache rarità, filtri geografici, NOTAM, diario |
| `auth.db` | Utenti, tentativi di login, alert, anomalie, richieste di accesso, impronte delle chiavi dell'app |
| `tracce.db` | Tracce fitte dei voli finiti: una riga compressa per volo (lo scrive solo il logger, al massimo una volta l'ora); tabella `voli` con partenza e arrivo, che resta anche quando la traccia scade; tabella `gps` con i conteggi per ora e cella (90 giorni, sempre se ci sono aerei degradati) |
| `canale_telegram.db` | Stato del canale Telegram facoltativo: post, riepiloghi e schede del campo pubblicati, tentativi |

Tutti vengono creati automaticamente (schema `CREATE TABLE IF NOT EXISTS`) al primo utilizzo — non serve alcuna migrazione manuale.

**Dove stanno i dati** ([`percorsi.php`](percorsi.php), unico posto in cui i percorsi sono scritti): i database in `MILAIR_DATI` (`/var/lib/milair`), sessioni e cache delle tile in `MILAIR_RAM` (`/run/milair`, tmpfs: si ricreano dopo un riavvio). Se quelle cartelle non esistono si usa la cartella del codice, come nelle prime versioni. Il logger segue le stesse regole.

**Cosa scrive, e quando**:
- una visita anonima (tabella, mappa, statistiche, diario) non scrive nulla: niente sessione, niente registro;
- le tracce fitte stanno in RAM finché il volo dura: su disco al massimo una scrittura l'ora, e nessuna se non ha volato nessuno;
- il logger scrive solo quando ci sono contatti nuovi, rarità e NOTAM solo ciò che è cambiato.

La colonna **Foto reale** non conserva copie di fotografie altrui: le foto arrivano da **Planespotters.net** e, dove non ne ha, da **Airport-Data.com**, tramite le loro API pubbliche (facoltativo: si accende copiando [`planespotters_secrets.php.example`](planespotters_secrets.php.example) in `planespotters_secrets.php` e indicando un contatto). La regola è quella delle [condizioni d'uso dell'API di Planespotters](https://www.planespotters.net/photo/api), applicata a entrambe le fonti: il server chiede solo l'indirizzo della foto, presentandosi con nome e contatto, e lo tiene in RAM al massimo 24 ore; l'immagine non viene mai salvata né ridistribuita, la carica il browser di chi guarda direttamente dalla fonte; ogni miniatura porta alla pagina della foto e ha sotto il nome del fotografo. Le richieste partono solo per le righe che entrano nello schermo, solo per hex presenti nel database, e con un tetto orario complessivo.

## Struttura del progetto

```
├── index.php, map.php, stats.php, heatmap.php, scheda.php → pagine principali
├── auth.php, login.php, logout.php, setup.php              → autenticazione e primo avvio
├── admin_*.php                                              → pannelli di amministrazione
├── rules.php, geofilter.php, favorites.php, edit_*.php      → motore regole e personalizzazioni utente
├── alert_scan.php, alerts.php, alerts_count.php             → sistema di notifiche
├── track.php, save_identity.php, toggle_*.php               → API JSON usate via fetch() dal frontend
├── fetch_assets_now.php                                     → recupero istantaneo on-demand di un singolo asset (via fetch() da index.php)
├── download_*.php                                           → script CLI (cron) di arricchimento (foto/silhouette/disegni/loghi operatore)
├── fetch_notams.php                                         → NOTAM per la mappa
├── canale_telegram.php                                      → (cron, facoltativo) post automatici in un canale Telegram
├── canale_campo_lib.php                                    → le schede del campo osservato nel canale
├── canale_riepiloghi.php, canale_lib.php                   → (cron, facoltativo) riepiloghi del giorno e della settimana nel canale; parti comuni
├── riepilogo_lib.php, diario_immagine.php, diario_condividi.php → dati, rotte del giorno, immagine 1200×630 e link con anteprima dei riepiloghi
├── api.php, token_lib.php                                   → i dati in JSON per l'app Android e le chiavi dei suoi dispositivi
├── scheda_lib.php, stats_lib.php, mappa_lib.php,
│   elenchi_lib.php, osservazione_lib.php, analista_lib.php  → i dati delle pagine omonime senza HTML, in comune fra sito e app
├── immagine_lib.php                                         → caratteri, tile Esri e proiezione delle immagini 1200×630
├── geo_lib.php                                              → nazionalità, operatore e pattern matching (definizioni canoniche, usate da tutte le pagine)
├── ps_lib.php, foto_ps.php                                  → foto reali da Planespotters.net e Airport-Data.com: solo il JSON delle API in RAM per 24 ore, le immagini le carica il browser
├── schemi.php                                               → gli schemi di volo riconosciuti (orbite, circuiti, ingressi in area), tutti in una pagina
├── gps.php                                                  → dove gli aerei perdono precisione GPS
├── stazione.php, stazione_lib.php                           → la propria stazione ADS-B: contributo, copertura, telemetrie
├── campo.php, campo_lib.php                                 → il campo osservato: passaggi, manovre, velivoli abituali
├── campo_scheda.php, campo_scheda_lib.php, campo_avvisa.php → la scheda tecnica di un passaggio e il suo annuncio su Telegram
├── ia_lib.php, ia_testo.php, ia_copia.js                   → «Copia per IA»: i dati impaginati, la finestra, il controllo delle risposte
├── analisi.php, ia_coda.php, ia_coda_lib.php                → analisi del modello locale: pagina, coda e comando per chi le ritira
├── analista/                                                → il programma per il computer con Ollama (analista.py) e la sua installazione
├── anomalie.php, anomalie_lib.php                           → velivoli diversi dalle loro abitudini
├── basi.php, basi_lib.php, aeroporti.json                   → basi e rotte dedotte dalle tracce; estratto di OurAirports (codice, nome, posizione, quota)
├── condividi.php, condividi_immagine.php, condividi_lib.php → condivisione della scheda: link con anteprima, immagine con la cartina, testo
├── watchlist_lib.php, importa_watchlist.php                 → watchlist dei velivoli non militari: gruppi, distintivi, importazione da CSV e JSON
├── table_lib.php                                            → pipeline condivisa della tabella contatti (filtri, regole, ordinamento): la usano index.php ed export.php
├── diary.php, diary_lib.php, diary_build.php, ai_lib.php    → Diario di bordo (digest giornaliero, pubblicazione, sintesi IA locale opzionale)
├── satellite_tile.php, weather_tile.php                     → proxy server-side per i layer mappa opzionali (con un tetto per visitatore e uno al giorno in tutto, e cache a scadenza)
├── flight_mil_ita.py                                        → raccolta e registrazione dei contatti
├── percorsi.php                                             → dove stanno database, sessioni e cache; indirizzi condivisi; User-Agent; contatori dei limiti; indirizzo pubblico
├── escape_lib.php                                           → h(), h_js(), json_script(): escape per contesto (HTML, attributi on*, JSON nei <script>)
├── metodo.php                                               → Metodo e fonti: copertura, glossario, crediti, privacy, rimozioni
├── lingua_lib.php, lingua_en.php, lingua.php,
│   controlla_traduzioni.php                                 → le due lingue: t(), dizionario inglese, pulsante IT/EN, controllo
├── map_secrets.php.example, ai_secrets.php.example,
│   telegram_secrets.php.example,
│   planespotters_secrets.php.example                        → template chiavi API (copiare senza ".example")
├── crontab.txt, milair-logger.service, milair-tmpfiles.conf,
│   run-milair.mount, fix_permissions.sh                    → esempi di configurazione per il deploy
├── tests/                                                   → test del logger (test_logger.py), delle pagine e dell'API (test_php.php)
├── vendor/                                                  → Chart.js, servito dal sito (niente CDN)
├── NOTICE.md                                                → componenti di terzi, fonti e licenze
├── mappa_ui.js                                              → barra richiudibile dei controlli di mappa e heatmap
├── style.css, tema.css                                       → stile applicazione; tema.css (tema scuro «sala operativa»,
│                                                              caricato da render_nav() dopo gli stili delle pagine)
├── fonts/                                                   → JetBrains Mono ridotto ai caratteri latini (woff2), per i dati
├── docs/                                                    → immagini di questo README
├── leaflet/                                                 → libreria Leaflet + plugin (draw, heat), self-hosted
├── flags/                                                   → set di bandiere SVG per codice ISO (nazionalità)
├── polygons.json                                            → confini Italia (Natural Earth, per il geofiltro)
└── android/                                                 → app Android: APK pronto da installare, sorgenti (Kotlin/Compose), README
```

Le seguenti cartelle **non sono nel repository** (create automaticamente, vedi `.gitignore`): `drawings/`, `photos/`, `silhouettes/`, `opflags/`, oltre a `*.db` e `*.log`; sessioni e cache stanno in `MILAIR_RAM`.

## Requisiti

- **PHP** ≥ 8.1, da riga di comando e per Apache, con le estensioni `sqlite3`, `gd` (con FreeType: immagini di condivisione), `curl`, `mbstring`, `intl` e `zip` (loghi). Su Debian/Ubuntu: `apt install php php-cli php-sqlite3 php-gd php-curl php-mbstring php-intl php-zip`, più i caratteri `fonts-dejavu-core`
- **Python** 3.8+ con il pacchetto `requests`: su Debian 12 e successive `apt install python3-requests` (`pip install` è bloccato dal sistema, PEP 668)
- **Apache** con `mod_headers` (e `mod_rewrite` se si usa il `.htaccess`), con le regole di [`.htaccess.example`](.htaccess.example): header di sicurezza, accesso negato a segreti, database, librerie e `.git`, limite al corpo delle richieste — su Nginx vanno tradotte le regole equivalenti
- **cron** e/o **systemd**, per l'esecuzione periodica degli script
- **SQLite3** (CLI, opzionale, utile per ispezionare i database)

## Installazione

1. **Clona il repository** nella document root (es. `/var/www/html/milair_ita`):
   ```bash
   git clone <url-del-repo> /var/www/html/milair_ita
   cd /var/www/html/milair_ita
   ```
   La cartella `.git` resta nella document root: le regole del passo 2 la negano (`RedirectMatch 404 /\.git`).

2. **Configura Apache**: copia le regole di [`.htaccess.example`](.htaccess.example) in un `.htaccess` (se il vhost ha `AllowOverride All`) oppure, meglio, in un blocco `<Directory>` della configurazione di Apache. Negano l'accesso a database, segreti, log e librerie, e chiedono ai motori di ricerca di non indicizzare.

3. **Configura le chiavi API opzionali** (vedi [sezione dedicata](#configurazione-chiavi-api-opzionali)) — puoi anche saltare questo passo: l'app funziona comunque, con i soli layer opzionali disattivati.
   ```bash
   cp map_secrets.php.example map_secrets.php
   ```

4. **Cartelle e permessi**: adatta `USER` in [`fix_permissions.sh`](fix_permissions.sh) e in [`milair-tmpfiles.conf`](milair-tmpfiles.conf), poi (con sudo):
   ```bash
   sudo cp milair-tmpfiles.conf /etc/tmpfiles.d/milair.conf
   sudo systemd-tmpfiles --create /etc/tmpfiles.d/milair.conf
   sudo ./fix_permissions.sh
   ```
   In sintesi: i database stanno in `/var/lib/milair` (`2770`, scrivibili da Apache e dal logger), sessioni e cache in `/run/milair` (tmpfs), il codice non è scrivibile da Apache tranne le cartelle degli asset scaricati.

   Consigliato: dare a `/run/milair` un tmpfs proprio, con un tetto, così che sessioni e immagini non possano riempire il `/run` di sistema. In [`run-milair.mount`](run-milair.mount) sostituisci `@UID@` e `@GID@` (uid dell'utente dell'app, gid di Apache), poi:
   ```bash
   sudo cp run-milair.mount /etc/systemd/system/ && sudo systemctl daemon-reload
   sudo systemctl enable --now run-milair.mount && sudo systemd-tmpfiles --create /etc/tmpfiles.d/milair.conf
   ```

5. **Primo avvio**: apri `https://<tuo-dominio>/milair_ita/setup.php` (la cartella in cui hai clonato il repository) nel browser per creare il primo account amministratore. La pagina si autodisabilita in modo permanente subito dopo la creazione del primo utente (stesso pattern di WordPress/Nextcloud) e reindirizza a `login.php`.

6. **Avvia la raccolta dati**: installa il servizio systemd e le voci di cron (vedi sotto).

## Configurazione chiavi API opzionali

Tutte le chiavi sono **facoltative**: senza di esse l'app funziona regolarmente, con le sole funzionalità collegate disabilitate nell'interfaccia.

| File | Chiave | Funzione | Dove ottenerla |
|---|---|---|---|
| `map_secrets.php` | `SENTINELHUB_CLIENT_ID` / `SENTINELHUB_CLIENT_SECRET` | Layer satellitare sulla mappa | [Copernicus Data Space Ecosystem](https://dataspace.copernicus.eu) (gratuito: account, poi un OAuth client in «User settings»; il proxy usa `identity.dataspace.copernicus.eu` e `sh.dataspace.copernicus.eu`) |
| `map_secrets.php` | `OPENWEATHER_API_KEY` | Layer meteo sulla mappa | [openweathermap.org/api](https://openweathermap.org/api) (piano free) |
| `telegram_secrets.php` | `TELEGRAM_BOT_TOKEN` / `TELEGRAM_CHAT_ID` | Avvisi degli alert su Telegram, inviati da MilAir | [@BotFather](https://t.me/BotFather); non serve se un bot sul server inoltra già le righe `milair-alert` del journal |
| `MILAIR_DATI/canale_telegram.json` | `token`, `chat`, `base` (e `tipi`, `attesa_min`, `lingua_link`, `attivo`) | Canale Telegram con i post automatici; il formato è in testa a [`canale_telegram.php`](canale_telegram.php) | [@BotFather](https://t.me/BotFather): un bot amministratore del canale, con il permesso di pubblicare |
| `MILAIR_DATI/base_url` | una riga, es. `https://esempio.it/milair_ita/` | Indirizzo pubblico per i link condivisi e le immagini. Consigliato: senza, si usa l'host scritto nella richiesta di chi visita | Nessuna |
| `ai_secrets.php` | `AI_BASE_URL` | Sintesi narrativa IA nel Diario | Nessuna: indirizzo di un server [Ollama](https://ollama.com) nella propria rete locale, non un servizio cloud |

`canale_telegram.json` sta con i database, fuori dal codice e fuori dalla cartella del sito: va reso leggibile solo dall'utente del cron (`chmod 600`). `map_secrets.php`, `telegram_secrets.php` e `ai_secrets.php` sono esclusi dal repository (`.gitignore`) e negati esplicitamente via `.htaccess`: non vengono mai serviti al browser, solo inclusi lato server.

## Automazioni (cron / systemd)

**Raccolta continua** — installa [`milair-logger.service`](milair-logger.service) come servizio systemd (dopo aver sostituito `User=CHANGEME` con il tuo utente):
```bash
sudo cp milair-logger.service /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now milair-logger
```
Il logger registra i contatti e, dopo ogni registrazione, lancia `update_rarity.php` e `alert_scan.php`: rarità e avvisi non hanno bisogno di cron.

**Job periodici** — aggiungi le voci di [`crontab.txt`](crontab.txt) al crontab reale (`crontab -e`), adattando i percorsi se diversi da `/var/www/html/milair_ita`. I log vanno in `/var/log/milair`, da creare una volta: `sudo install -d -o <utente> -g www-data /var/log/milair`.

| Frequenza | Script | Scopo |
|---|---|---|
| ogni 3 ore (al minuto 25) | `fetch_notams.php` | aggiorna i NOTAM per l'overlay mappa (scrive solo quelli cambiati; un calo oltre il 30% si accetta al terzo giro uguale) |
| ogni notte alle 00:15 | `diary_build.php --publish --quiet` | calcola e pubblica la voce di Diario di ieri; pota i dati di servizio di `auth.db` |
| ogni notte alle 04:30 | `download_silhouettes.php`, `download_photos.php`, `download_drawings.php` | scaricano gli asset visivi mancanti, uno dopo l'altro a priorità minima |
| a scelta, una volta a settimana | `importa_watchlist.php lista.csv` | riallinea la watchlist dei velivoli non militari a un elenco aggiornato (la prima volta con `--attiva`; `--prova` mostra cosa cambierebbe) |
| ogni 5 minuti (facoltativo) | `canale_telegram.php` | pubblica nel canale Telegram i post maturi e, se `campo.json` lo chiede, le schede del campo; senza `canale_telegram.json` non serve |
| ogni mattina dalle 08:00, ogni 20 minuti fino alle 10:40 (facoltativo) | `canale_riepiloghi.php giorno` | il riepilogo del giorno prima nel canale; se è già uscito non fa nulla, se fallisce riprova (fino a 3 tentativi) |
| il lunedì dalle 08:30, fino alle 10:50 (facoltativo) | `canale_riepiloghi.php settimana` | il riepilogo della settimana prima, con gli stessi tentativi |
| la domenica alle 04:50 | `download_opflags.php` | aggiorna i loghi operatore/forza aerea (VRS OperatorFlags) |

### Analista locale (facoltativo)

Sul computer con Ollama, che deve entrare nel server via SSH con una chiave e senza passphrase da digitare, da un clone del repository:

```bash
bash analista/installa.sh NOME-SSH-DEL-SERVER MODELLO
```

Installa un servizio dell'utente (niente `sudo`) che aspetta i lavori con una sola connessione ogni dieci minuti. Sul server l'utente SSH deve poter leggere e scrivere in `MILAIR_DATI`, come quello del logger. Le impostazioni stanno in `~/.config/milair-analista.json`: cartella di MilAir sul server (`cartella`), finestra del modello (`contesto`), memoria video che dev'essere libera (`vram_libera_mb`: se la scheda serve ad altro, i lavori aspettano). Si toglie con `bash analista/installa.sh --rimuovi`.

## Ruoli utente e sicurezza

Tre livelli di accesso, gestiti in [`auth.php`](auth.php):

- **pubblico** — nessun account, sola visione di tabella, mappa, statistiche e diario (l'export richiede il login)
- **collaboratore** — editing completo (regole, note, preferiti, correzioni identità), anomalie, analisi del modello locale (le proprie e quelle approvate)
- **admin** — come collaboratore + pannello utenti, richieste di accesso, approvazione delle analisi

Misure di sicurezza implementate:
- Password con hash tramite `password_hash()`/`password_verify()` di PHP (bcrypt); lunghezza minima definita da `PASSWORD_MIN_LENGTH` in [`auth.php`](auth.php) e applicata sia lato server sia nei form — alzarla è consigliabile se il portale è esposto su internet
- Protezione CSRF su tutte le form (`require_csrf()`/`csrf_field()`)
- Risposta generica e a tempo costante su login falliti (utente inesistente, password errata o account disattivo producono lo stesso esito, per non facilitare l'enumerazione utenti)
- Limite sui tentativi di login per utente **e** per indirizzo IP
- Ruolo e stato dell'account riletti dal database a ogni richiesta: disattivare o retrocedere un utente ha effetto immediato anche sulle sessioni già aperte; lo stesso vale per un cambio o reset della password, che chiude tutte le altre sessioni aperte con la vecchia (utile se un account è compromesso)
- Redirect dopo il login e link di ritorno ("Annulla", `return=`) limitati alle pagine dell'applicazione (`safe_local_url()`): niente open redirect verso siti esterni né link `javascript:`
- Gli endpoint chiamati dal frontend via `fetch()` rispondono `401`/`403` in JSON invece di reindirizzare al login: una scheda rimasta aperta dopo la scadenza della sessione smette di interrogare il server
- Sessioni pigre (nascono solo al login o quando una pagina chiede un gettone CSRF: una visita anonima non apre sessioni), in una directory dedicata in RAM, con garbage collection esplicita e scadenza controllata a ogni richiesta: 12 ore di inattività, 30 giorni dal login in ogni caso; non più di 40 nuove all'ora per visitatore, e quelle senza accesso durano 3 ore; il cookie vale solo per la cartella dell'applicazione (su Debian la pulizia di sistema non vedrebbe una `save_path` impostata a runtime)
- Tentativi di login in `auth.db`, con conservazione limitata nel tempo (vedi le costanti `*_RETENTION_DAYS` in [`auth.php`](auth.php)); nessun registro di ogni richiesta, nessuna geolocalizzazione degli IP presso servizi esterni
- Modulo pubblico di richiesta accesso con honeypot anti-bot e due tetti (5 all'ora per visitatore, in IPv6 per rete; 40 al giorno in tutto), soggetto ad approvazione manuale di un admin
- Proxy dei layer mappa con due tetti, per visitatore e al giorno in tutto (`quota_servizio()` in [`percorsi.php`](percorsi.php)): gli endpoint sono pubblici (la mappa è consultabile senza login) ma non possono essere usati per prosciugare la quota delle API esterne. Il satellite si ferma a 320 tile al giorno, perché un account gratuito di Copernicus ha [10.000 richieste al mese](https://documentation.dataspace.copernicus.eu/Quotas.html); i contatori sono atomici, e se non si possono scrivere (RAM piena) qui si rifiuta invece di lasciar passare; in cache entrano solo immagini valide, e ogni cache in RAM ha un tetto
- Header di sicurezza HTTP (`X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`, `Permissions-Policy`, `Content-Security-Policy: frame-ancestors`); `Strict-Transport-Security` va messo nel vhost HTTPS, se tutto il dominio è servito solo in HTTPS
- Escape per contesto ovunque ([`escape_lib.php`](escape_lib.php)): testo nell'HTML, valori negli attributi `on*`, JSON dentro `<script>` (un byte non valido o un `<!--` non rompono più la pagina)
- Login con limiti per username+IP e per IP (IPv6 per /64), conteggio atomico prima della verifica della password, username fuori formato respinti senza scrivere nulla; sessioni aperte solo se esistono davvero o sulle pagine con un modulo
- Messaggi d'errore generici verso l'utente, dettaglio tecnico solo nel log del server
- Le regole di Apache negano l'accesso HTTP diretto a: file di segreti, database SQLite, file `.json`/`.csv`/`.bak`, log, script CLI e librerie di sole funzioni, e chiedono di non indicizzare (`X-Robots-Tag: noindex, nofollow`): le combinazioni di filtri della tabella sono infinite, e i crawler le percorrevano tutte

## Fonti dati e crediti

- **Dati di volo**: [opendata.adsb.fi](https://adsb.fi) — rete comunitaria di ricevitori ADS-B, endpoint pubblico `/v2/mil`
- **Aeroporti e basi**: [OurAirports](https://ourairports.com/data/) (pubblico dominio)
- **Confini geografici**: [Natural Earth](https://www.naturalearthdata.com/) (dominio pubblico)
- **Foto e disegni tecnici velivoli**: [doc8643.com](https://doc8643.com)
- **Silhouette**: [flightdb.net](https://www.flightdb.net)
- **Watchlist** (facoltativo): nessun elenco incluso; lo script di importazione legge quelli derivati da [plane-alert-db](https://github.com/sdr-enthusiasts/plane-alert-db) (licenza ODbL, da citare)
- **Foto reali dei contatti** (facoltativo): [Planespotters.net](https://www.planespotters.net) e [Airport-Data.com](https://airport-data.com), tramite le loro API pubbliche; le foto restano dei rispettivi fotografi, citati sotto ogni immagine
- **NOTAM Italia**: [notaminfo.com](https://notaminfo.com)
- **Bandiere nazionali**: set di icone SVG per codice ISO 3166
- **Loghi operatore/forza aerea**: [VRS OperatorFlags](https://github.com/rikgale/VRSOperatorFlags) (GPL-3.0)
- **Mappa**: [Leaflet](https://leafletjs.com/) con i plugin [Leaflet.draw](https://github.com/Leaflet/Leaflet.draw) e [Leaflet.heat](https://github.com/Leaflet/Leaflet.heat)
- **Meteo**: [OpenWeather](https://openweathermap.org/) (opzionale)
- **Satellite**: [Copernicus Sentinel-2](https://dataspace.copernicus.eu/) (opzionale)
- **Grafici**: [Chart.js](https://www.chartjs.org/) (MIT), servito dal sito

L'elenco completo dei componenti inclusi, con versioni e licenze, è in [`NOTICE.md`](NOTICE.md); quello per chi visita il sito è nella pagina [`metodo.php`](metodo.php).

Rispettare i termini d'uso e i limiti di frequenza delle richieste (rate limit) di ciascun servizio esterno — gli intervalli di cron di default sono già tarati per restare entro un uso ragionevole (es. NOTAM ogni 3 ore, per rispettare il `Crawl-delay: 10` dichiarato da notaminfo.com).

## Tradurre

Le frasi si scrivono in italiano dentro `t('…')` ([`lingua_lib.php`](lingua_lib.php)); la versione inglese sta in [`lingua_en.php`](lingua_en.php), un elenco *frase italiana ⇒ frase inglese*. Con valori dentro la frase si usa il formato di `sprintf`: `t('%d contatti', $n)`. Negli script delle pagine le frasi arrivano con `lingua_script([...])` e si usano con `tr('…')`; date e numeri seguono `LOCALE`.

```bash
php controlla_traduzioni.php     # quante frasi, quali mancano, quali non servono più
```

Una frase senza traduzione esce in italiano, quindi una pagina non si rompe mai per una traduzione mancante. Prima di un commit il controllo deve dire 0 mancanti. Per aggiungere una lingua: un file `lingua_xx.php`, la sigla in `MILAIR_LINGUE` e il caricamento del dizionario in `t()`.

## Test

```bash
python3 -m unittest discover -s tests -v     # il logger (contatti, regole, poligoni, schemi di volo) e l'analista locale
php tests/test_php.php                       # le pagine: servono sqlite3, gd, curl e python3 con requests
php controlla_traduzioni.php                 # le frasi italiane e inglesi
```

I test del logger usano solo funzioni pure e un database temporaneo. Quelli dell'analista locale girano senza SSH e senza Ollama. Quelli delle pagine creano un'installazione vuota in una cartella temporanea, avviano il server di prova di PHP su `127.0.0.1` e chiamano le pagine vere e l'API dell'app (parametri malformati, permessi, chiavi, limiti, correzioni, avvisi, rotte del giorno). L'app ha i suoi: `cd android && ./gradlew testDebugUnitTest`. Niente dati reali e nessun servizio esterno.

## Contribuire

Pull request e segnalazioni di bug sono benvenute. Alcune aree in cui contribuire è particolarmente utile:
- supporto a Nginx (in alternativa alle regole `.htaccess` per Apache)
- containerizzazione (Docker/docker-compose)
- altri test automatici: il giro completo del logger (`ciclo()`) e le schermate dell'app
- altre lingue oltre a italiano e inglese, e la traduzione delle pagine riservate
- taratura delle soglie degli schemi di volo (costanti `SCHEMA_*` in `flight_mil_ita.py`) su traffico reale

## Licenza

Distribuito con licenza **GNU General Public License v3.0** — vedi [`LICENSE`](LICENSE).
