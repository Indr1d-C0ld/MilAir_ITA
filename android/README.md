# MilAir ITA per Android

App per telefono e tablet Android (10 o successivo) che rende più comodo usare un'installazione di MilAir ITA.
È un client nativo "ibrido": le pagine restano quelle del server, l'app aggiunge navigazione nativa, doppio
pannello sui tablet, notifiche degli alert e le comodità che il browser non dà. **Non richiede modifiche al server**; dalla 1.2 dà il meglio con una piattaforma che abbia la barra dei controlli della mappa (`mappa_ui.js`) e la scheda del contatto (`scheda.php`).

**Download:** [`MilAir_ITA-Android-1.6.apk`](MilAir_ITA-Android-1.6.apk) · 3,4 MB · versione 1.6 (12/12/2026)

<p><img src="../docs/app-condividi.jpg" alt="La condivisione della scheda nell'app: il pannello di Android con l'immagine e il testo" width="300"></p>
· SHA-256 `b8038d5bb5a74047d18b14a28fdc371f96e5ff921b217ed99d98b41172793dce`

I **sorgenti** (Kotlin, Jetpack Compose) sono in questa stessa cartella: vedi [Compilare](#compilare).

![Tablet: tabella e mappa affiancate](screenshot-tablet.jpg)

![Telefono: tabella, ricerca rapida, mappa](screenshot-telefono.jpg)

<p><img src="../docs/app-mappa.jpg" alt="La mappa a tutto riquadro, con le sagome orientate secondo la prua" width="300"> &nbsp; <img src="../docs/app-scheda.jpg" alt="La scheda del contatto aperta dalla ricerca di un hex" width="300"></p>

## Cosa fa

- **Navigazione nativa**: barra in basso sul telefono, barra laterale sul tablet. Le voci si leggono dal menu del sito, quindi l'app segue da sola le pagine disponibili e il ruolo dell'utente (pubblico, collaboratore, admin).
- **Doppio pannello sui tablet**: tabella a sinistra, mappa/heatmap/statistiche/alert a destra, con divisore trascinabile. 🗺️ e 🔥 dalla tabella aprono a destra; i link della mappa verso la tabella aprono a sinistra.
- **Modalità monitor**: schermo intero e sempre acceso, per tenere la mappa aperta su un tablet.
- **Notifiche degli alert** in background (ogni 15, 30 o 60 minuti) tramite `alerts_count.php`, con il numero sul tab Alert. Servono un account collaboratore o admin.
- **Ricerca rapida** per HEX, callsign, matricola (MM…), modello, operatore o note: apre la tabella già filtrata e riconosce da sola HEX e matricole; con un hex completo apre direttamente la **scheda del contatto**.
- **Mappa a tutto riquadro**: sulle pagine con la cartina la testata del sito non si mostra (la barra dell'app la sostituisce) e i controlli stanno in una barra richiudibile; sulle altre pagine della testata resta solo il cruscotto, su una riga.
- **Due lingue**: l'interfaccia è in italiano o in inglese. In Impostazioni → Lingua si sceglie «come il telefono», italiano o inglese; l'app passa la scelta al sito, così anche le pagine cambiano lingua.
- **Comodità sul telefono**: filtri della tabella chiusi all'apertura (restano aperti se ce n'è uno attivo), pulsanti rapidi compatti, pull-to-refresh fuori dalle mappe.
- **Export CSV** nella cartella Download (con la sessione dell'app), **stampa / salva in PDF** della pagina, link esterni (FlightRadar24, JetPhotos…) in una scheda del browser.
- **Sicurezza**: solo HTTPS (accetta anche una CA privata installata su Android), sblocco opzionale con impronta o PIN, nessuna password salvata dall'app: il login si fa nella pagina del sito, anche con il password manager.
- Tema scuro con i colori del tema «sala operativa», zoom del testo, scorciatoie dall'icona (Mappa, Oggi, Alert), ripresa dall'ultima pagina.

## Installazione

1. Scarica l'APK sul dispositivo e aprilo; Android chiede di consentire l'installazione da quella fonte.
2. Al primo avvio inserisci l'indirizzo della cartella di MilAir ITA, ad esempio `https://server.esempio.it/milair_ita/`. L'app verifica che `login.php` risponda.
3. Per gli alert accedi con un account collaboratore o admin e consenti le notifiche.

Da computer, con il debug USB o wireless attivo: `adb install -r MilAir_ITA-Android-1.6.apk`.

L'APK è firmato con una chiave di sviluppo: per aggiornarlo basta installare sopra la versione nuova pubblicata qui.

## Compilare

Servono JDK 17 o successivo e l'Android SDK (API 37); il wrapper di Gradle scarica il resto.

```bash
cd android
./gradlew assembleRelease      # app/build/outputs/apk/release/app-release.apk
./gradlew --stop
```

La release è firmata con la chiave di debug locale, quindi è installabile subito ma non aggiorna un APK firmato con un'altra chiave. Per una firma propria: crea un keystore con `keytool` e aggiungi un `signingConfigs` in [`app/build.gradle.kts`](app/build.gradle.kts).

La build **debug** permette HTTP in chiaro solo verso `localhost` (`app/src/debug/res/xml/network_security_config.xml`), per provare l'app contro un server locale con `adb reverse tcp:PORTA tcp:PORTA`; la release accetta solo HTTPS.

Dove sta cosa, in `app/src/main/kotlin/it/milairita/app/`:

- `AppController.kt` — stato, instradamento fra i riquadri, download, stampa, sessione
- `WebPane.kt` — WebView con pull-to-refresh, CSS iniettato, lettura del menu e del ruolo dal sito, errori HTTPS
- `Pages.kt` — le pagine della piattaforma che l'app conosce
- `Lingua.kt` — le due lingue: `t("…")` e la tabella delle frasi in inglese
- `Alerts.kt` — `alerts_count.php`, controllo periodico in background, notifiche
- `ui/MainScreen.kt` — layout adattivo, doppio pannello, modalità monitor
- `ui/Dialogs.kt` — configurazione del server, impostazioni, ricerca, blocco

## Versioni

- **1.6** (12/12/2026): condividere la scheda di un velivolo. «Condividi…» apre il pannello di condivisione di Android con l'immagine allegata, «Copia immagine» la mette negli appunti, «Scarica immagine» la salva in Download. Pagina e app parlano su un canale aperto solo per l'indirizzo del sito configurato.
- **1.5** (11/12/2026): la pagina «Schemi» (orbite, circuiti, ingressi in area) ha una voce propria nel menu, con icona e traduzione. Serve la piattaforma con `schemi.php`.
- **1.4** (08/12/2026): interfaccia in italiano e in inglese, con la lingua scelta nelle impostazioni e passata al sito.
- **1.3** (08/12/2026): scheda del contatto (titolo, instradamento fra i riquadri, apertura diretta dalla ricerca di un hex); sorgenti pubblicati.

- **1.2** (08/12/2026): mappa e heatmap a tutto riquadro (la testata del sito non si mostra sulle pagine con la cartina, i controlli stanno in una barra richiudibile), testata compatta sulle altre pagine, filtro «Tipo» per i voli d'interesse.
- **1.1** (25/11/2026): voci di navigazione dal menu del sito, tema scuro allineato al sito, filtri compatti sul telefono, correzioni.
- **1.0** (25/11/2026): prima versione.
