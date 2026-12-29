# MilAir ITA per Android

App nativa per telefono e tablet Android (10 o successivo) per consultare e curare un'installazione di MilAir ITA.
È scritta in Kotlin con Jetpack Compose. **Serve una piattaforma che abbia [`api.php`](../api.php)** (dal 29/12/2026): con una più vecchia l'app lo dice e non va oltre.

**Download:** [`MilAir_ITA-Android-2.0.apk`](MilAir_ITA-Android-2.0.apk) · 4,4 MB · versione 2.0 (29/12/2026)
· SHA-256 `6d6ab27481bb689f0b57f5a247e19e540fd853031c33b1f59e6830d4d274ce6a`

I **sorgenti** (Kotlin, Jetpack Compose) sono in questa stessa cartella: vedi [Compilare](#compilare).

![Tablet: i voli in corso a sinistra, la scheda del contatto a destra](screenshot-tablet.jpg)

![Telefono: Adesso, Contatti, Avvisi](screenshot-telefono.jpg)

<p><img src="../docs/app-mappa.jpg" alt="La mappa con un volo scelto e la sua traccia" width="260"> &nbsp; <img src="../docs/app-scheda.jpg" alt="La scheda del contatto: dove ha volato, i numeri, l'attività" width="260"> &nbsp; <img src="../docs/app-rotte.jpg" alt="Le rotte del giorno, dal Diario" width="260"></p>

![Telefono: un giorno del Diario, le statistiche, basi e rotte](../docs/app-pagine-nuove.jpg)

## Cosa fa

- **Adesso**: chi è in volo in questo momento, i numeri di oggi, gli avvisi da leggere e i contatti da notare.
- **Mappa** disegnata dall'app: posizioni vive, sagome orientate secondo la prua, colori della rarità e della watchlist, traccia di 24 ore, 7 o 30 giorni con la quota nel colore, NOTAM, schemi di volo e mappa di calore, filtri per periodo e tipo. **Modalità monitor**: schermo intero e sempre acceso.
- **Contatti**: ricerca per nominativo, marche, hex, modello o nota, tutti i filtri della tabella del sito, esportazione in CSV per chi ha un account. Un hex completo apre la scheda.
- **Scheda del contatto**: foto con il credito, percorso, numeri, attività, nominativi usati, avvisi. Si condivide con testo, immagine e link. Chi ha un account segna i preferiti, scrive note, mette contrassegni e corregge l'identità.
- **Diario** con le **rotte del giorno**: tutte le tracce su una cartina, gruppo per gruppo; un tocco su una traccia dice di chi è.
- **Schemi di volo, statistiche, basi e rotte, interferenze GPS, preferiti, comportamenti insoliti**; l'aeroporto osservato e la stazione compaiono solo se la piattaforma li ha e se l'utente può vederli.
- **Notifiche degli avvisi** anche ad app chiusa, ogni 15 o 30 minuti, ogni ora o ogni 3 ore, scegliendo quali tipi. Un tocco apre la scheda giusta. Serve un account.
- **Senza rete** restano l'ultima copia dei dati e la sua ora, sempre scritta.
- **Tablet**: barra laterale e due riquadri, elenco e scheda, con il divisore che si trascina.
- **Due lingue**: come il telefono, italiano o inglese; si cambia nelle impostazioni senza perdere la pagina.
- **Sicurezza**: solo HTTPS (accetta anche una CA privata installata su Android); la password non si conserva, al suo posto c'è una chiave del dispositivo cifrata con il Keystore di Android, che si revoca dall'app o cambiando password; blocco con impronta o PIN; con il blocco attivo niente anteprime né schermate.

Restano sul sito, e l'app le apre nel browser: regole, filtro geografico, utenti, richieste di accesso, analisi del modello locale, metodo e fonti.

## Installazione

1. Scarica l'APK sul dispositivo e aprilo; Android chiede di consentire l'installazione da quella fonte.
2. Al primo avvio inserisci l'indirizzo della cartella di MilAir ITA, ad esempio `https://server.esempio.it/milair_ita/`. L'app verifica che `api.php` risponda.
3. Per gli avvisi entra con un account collaboratore o admin (Altro → Entra) e consenti le notifiche.

Da computer, con il debug USB o wireless attivo: `adb install -r MilAir_ITA-Android-2.0.apk`.

**Chi ha la 1.7 o la 1.8** installa la 2.0 sopra: l'indirizzo resta, l'accesso va rifatto una volta, perché ora è una chiave del dispositivo e non più il cookie del sito.

**Chi ha la 1.6 o una versione precedente** deve disinstallarla prima di mettere la 2.0, poi reinserire l'indirizzo e rifare l'accesso: fino alla 1.6 l'APK era firmato con una chiave di sviluppo, e Android non accetta un aggiornamento con una chiave diversa. Succede una volta sola: dalla 1.7 la chiave è quella definitiva e le versioni nuove si installano sopra.

Impronta SHA-256 del certificato, per controllare che un APK venga da qui (`apksigner verify --print-certs`):
`f8d43f7f0da1902a9808dc0d884b43614d95160b464de5fbce5b1acd7ec6fcdb`

## Compilare

Servono JDK 17 o successivo e l'Android SDK (API 37); il wrapper di Gradle scarica il resto.

```bash
cd android
./gradlew testDebugUnitTest    # le prove
./gradlew assembleRelease      # app/build/outputs/apk/release/app-release.apk
./gradlew --stop
```

Senza altro, la release si firma con la chiave di debug locale: si installa subito ma non aggiorna l'APK pubblicato qui, che ha una chiave sua, fuori dal repository. Per una firma propria crea un keystore con `keytool` e un file `~/.android/milair-firma.properties` (o un altro, indicato dalla variabile `MILAIR_FIRMA`) con `storeFile`, `storePassword`, `keyAlias` e `keyPassword`: [`app/build.gradle.kts`](app/build.gradle.kts) lo legge da solo.

La build **debug** permette HTTP in chiaro solo verso `localhost` (`app/src/debug/res/xml/network_security_config.xml`), per provare l'app contro un server locale con `adb reverse tcp:PORTA tcp:PORTA`; la release accetta solo HTTPS.

Dove sta cosa, in `app/src/main/kotlin/it/milairita/app/`:

- `App.kt`, `MainActivity.kt` — avvio, blocco, disposizione su telefono e tablet
- `Centro.kt` — lo stato in comune: server, utente, pagina aperta, posizioni vive
- `Avvisatore.kt` — il controllo degli avvisi in background e le notifiche
- `dati/` — `Api.kt` (le richieste e la copia senza rete), `Modelli.kt` (le risposte), `Chiavi.kt` (la chiave cifrata), `Immagini.kt`, `Prefs.kt`
- `mappa/` — la cartina: proiezione, tile, sagome, disegno e gesti
- `ui/` — una schermata per file; `Pezzi.kt` e `Grafici.kt` hanno le parti comuni
- `Lingua.kt`, `Inglese.kt` — le due lingue: `t("…")` e la tabella delle frasi in inglese

Le prove (`app/src/test`) controllano proiezione e tile, le regole dell'app e la lettura delle risposte del server, da un campione con identità inventate.

## Versioni

- **2.0** (29/12/2026): riscritta da capo, tutta nativa. Prima mostrava le pagine del sito in una WebView, vi iniettava stili e ne leggeva il menu dall'HTML; ora legge i dati da `api.php` e disegna da sé mappa, elenchi, schede e grafici. Notifiche rifatte: prima si fermavano in silenzio quando scadeva la sessione del sito, ora l'accesso è una chiave del dispositivo e ogni avviso porta il suo titolo. Nuove: «Adesso», le rotte del giorno, la copia per quando manca la rete, le prove automatiche.
- **1.8** (23/12/2026): voci proprie per l'aeroporto osservato (`campo.php`), le analisi (`analisi.php`) e la stazione (`stazione.php`). Nella 1.7 si aprivano già, ma stavano in fondo al menu, senza icona. Si installa sopra la 1.7.
- **1.7** (22/12/2026): voci proprie per Basi, GPS, Metodo e, con l'accesso, Anomalie. Corretta una debolezza: un'altra app installata poteva far aprire una pagina qualsiasi del sito con la sessione aperta, per esempio l'uscita; ora si accettano solo le destinazioni delle scorciatoie e della notifica. Chiave di firma definitiva.
- **1.6** (12/12/2026): condividere la scheda di un velivolo. «Condividi…» apre il pannello di condivisione di Android con l'immagine allegata, «Copia immagine» la mette negli appunti, «Scarica immagine» la salva in Download. Pagina e app parlano su un canale aperto solo per l'indirizzo del sito configurato.
- **1.5** (11/12/2026): la pagina «Schemi» (orbite, circuiti, ingressi in area) ha una voce propria nel menu, con icona e traduzione. Serve la piattaforma con `schemi.php`.
- **1.4** (08/12/2026): interfaccia in italiano e in inglese, con la lingua scelta nelle impostazioni e passata al sito.
- **1.3** (08/12/2026): scheda del contatto (titolo, instradamento fra i riquadri, apertura diretta dalla ricerca di un hex); sorgenti pubblicati.

- **1.2** (08/12/2026): mappa e heatmap a tutto riquadro (la testata del sito non si mostra sulle pagine con la cartina, i controlli stanno in una barra richiudibile), testata compatta sulle altre pagine, filtro «Tipo» per i voli d'interesse.
- **1.1** (25/11/2026): voci di navigazione dal menu del sito, tema scuro allineato al sito, filtri compatti sul telefono, correzioni.
- **1.0** (25/11/2026): prima versione.
