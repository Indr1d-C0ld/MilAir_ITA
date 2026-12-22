package it.milairita.app

import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import java.util.Locale

/**
 * Le due lingue dell'app: italiano e inglese. Le frasi si scrivono in italiano
 * dentro t("…"); la versione inglese sta nella tabella qui sotto. Una frase
 * senza traduzione esce in italiano.
 *
 * La scelta (impostazioni → Lingua) è «come il telefono», italiano o inglese;
 * l'app la passa anche al sito con il cookie `milair_lang`, così pagine e
 * interfaccia parlano la stessa lingua.
 */
object Lingua {
  /** Stato osservabile: cambiando lingua le schermate si ridisegnano da sole. */
  var en by mutableStateOf(false)
    private set

  val codice: String get() = if (en) "en" else "it"

  /** scelta: "auto" (come il telefono), "it" oppure "en". */
  fun applica(scelta: String) {
    en = when (scelta) {
      "it" -> false
      "en" -> true
      else -> Locale.getDefault().language != "it"
    }
  }

  fun frase(it: String): String = if (en) EN[it] ?: it else it

  private val EN = mapOf(
    // pagine
    "Tabella" to "Table", "Mappa" to "Map", "Heatmap" to "Heatmap", "Statistiche" to "Statistics",
    "Diario" to "Logbook", "Schemi" to "Patterns", "Basi" to "Bases", "Metodo" to "Method", "Anomalie" to "Anomalies",
    "Aeroporto" to "Airport", "Stazione" to "Station", "Analisi" to "Analyses", "Favoriti" to "Favourites", "Notizie" to "News", "Alert" to "Alerts",
    "Regole" to "Rules", "Filtro geografico" to "Geographic filter", "Richieste" to "Requests",
    "Utenti" to "Users", "Log accessi" to "Access log", "Statistiche accessi" to "Access statistics",
    "Richieste ricevute" to "Requests received", "Feed RSS" to "RSS feeds",
    "Scheda del contatto" to "Contact page", "Altro" to "More",
    // schermata principale
    "Esci da modalità monitor" to "Leave monitor mode", "Indietro" to "Back", "Cerca" to "Search",
    "Ricarica" to "Reload", "Pannello singolo" to "Single pane", "Doppio pannello" to "Split view",
    "Modalità monitor" to "Monitor mode", "Condividi link" to "Share link",
    "Apri nel browser" to "Open in browser", "Stampa / salva PDF" to "Print / save as PDF",
    "Schermo sempre acceso" to "Keep screen on", "🚪 Esci" to "🚪 Sign out", "🔑 Accedi" to "🔑 Sign in",
    "⚙️ Impostazioni" to "⚙️ Settings", "Ricarica pannello" to "Reload pane",
    "Server non raggiungibile" to "Server unreachable", "Riprova" to "Try again",
    "Amministrazione" to "Administration",
    // azioni
    "Nessuna app per aprire questo link" to "No app can open this link",
    "Condividi pagina" to "Share page", "Condividi la scheda" to "Share the page", "Immagine copiata" to "Image copied", "Immagine non disponibile" to "Image not available", "pagina" to "page",
    "Download avviato: %s" to "Download started: %s", "Download non riuscito: %s" to "Download failed: %s",
    "Sessione e cache cancellate" to "Session and cache cleared",
    // pagine web
    "%s (codice %s)" to "%s (code %s)",
    "emesso da un'autorità non attendibile (se usi una CA privata, installala nelle impostazioni di Android)" to
      "issued by an untrusted authority (if you use a private CA, install it in Android settings)",
    "scaduto" to "expired", "non corrisponde al nome del server" to "does not match the server name",
    "non ancora valido" to "not yet valid", "non valido" to "invalid",
    "Certificato HTTPS %s." to "HTTPS certificate %s.",
    "Filtri" to "Filters", "attivo" to "active", "attivi" to "active",
    // collegamento al server
    "Il server risponde HTTP %s su login.php." to "The server answers HTTP %s on login.php.",
    "Il server risponde, ma non sembra MilAir_ITA." to "The server answers, but it does not look like MilAir_ITA.",
    "Errore HTTPS: %s" to "HTTPS error: %s", "Non raggiungibile: %s" to "Unreachable: %s",
    "Indirizzo di MilAir_ITA" to "MilAir_ITA address", "Userò: %s" to "I will use: %s",
    "Verifica in corso…" to "Checking…", "✅ MilAir_ITA trovato." to "✅ MilAir_ITA found.",
    "Verifica e salva" to "Check and save", "Collega" to "Connect", "Salva comunque" to "Save anyway",
    "Inserisci l'indirizzo con cui raggiungi la tua installazione di MilAir_ITA (la cartella che contiene index.php). " to
      "Enter the address you use to reach your MilAir_ITA installation (the folder that contains index.php). ",
    "Funziona anche via VPN o rete locale, purché in HTTPS." to "It also works over a VPN or the local network, as long as it is HTTPS.",
    // impostazioni
    "Impostazioni" to "Settings", "Chiudi" to "Close", "Server" to "Server", "Server aggiornato" to "Server updated",
    "Lingua" to "Language", "Come il telefono" to "Same as the phone",
    "Vale per l'app e per le pagine del sito." to "Applies to the app and to the site's pages.",
    "Notifiche alert" to "Alert notifications", "Notifica i nuovi alert" to "Notify new alerts",
    "Watchlist, squawk di emergenza, contatti rari. Serve un account collaboratore o admin." to
      "Watchlist, emergency squawks, rare contacts. A collaborator or admin account is needed.",
    "Controlla ogni" to "Check every", "Controllo alert avviato" to "Alert check started",
    "Controlla alert adesso" to "Check alerts now", "Sicurezza" to "Security",
    "Blocco con impronta / PIN" to "Lock with fingerprint / PIN",
    "Chiede lo sblocco all'apertura e dopo un periodo in background." to "Asks to unlock on opening and after a while in the background.",
    "Nessun blocco schermo configurato sul dispositivo." to "No screen lock is set up on this device.",
    "Blocca dopo" to "Lock after", "subito" to "at once", "Pagine" to "Pages",
    "Nascondi il menu del sito" to "Hide the site menu",
    "Il menu nativo dell'app lo sostituisce; restano campanella e accedi/esci." to
      "The app's own menu replaces it; the bell and sign in/out remain.",
    "Scurisci le pagine chiare" to "Darken light pages",
    "Applica un tema scuro automatico alle pagine che non ne hanno uno." to "Applies an automatic dark theme to pages that have none.",
    "Dimensione testo: %s%%" to "Text size: %s%%", "Sessione" to "Session",
    "Cancella sessione e cache" to "Clear session and cache",
    "MilAir ITA per Android %s · client per la piattaforma MilAir_ITA" to "MilAir ITA for Android %s · client for the MilAir_ITA platform",
    "Cancellare la sessione?" to "Clear the session?",
    "Verranno eliminati cookie, dati locali e cache delle pagine. Dovrai accedere di nuovo." to
      "Cookies, local data and page cache will be deleted. You will have to sign in again.",
    "Cancella" to "Clear", "Annulla" to "Cancel",
    // ricerca
    "Auto" to "Auto", "Modello" to "Model", "Operatore" to "Operator", "Note" to "Notes",
    "Cerca un contatto" to "Search for a contact", "HEX, callsign, MM…" to "HEX, callsign, MM…",
    "Aprirò la scheda del contatto" to "I will open the contact page", "Cercherò per %s" to "I will search by %s",
    // blocco e notifiche
    "MilAir ITA è bloccata" to "MilAir ITA is locked", "Sblocca" to "Unlock", "Sblocca MilAir ITA" to "Unlock MilAir ITA",
    "1 nuovo alert MilAir" to "1 new MilAir alert", "%d nuovi alert MilAir" to "%d new MilAir alerts",
    "Non letti in totale: %d — tocca per aprire le notifiche" to "Unread in total: %d — tap to open the alerts",
  )
}

/** La frase nella lingua dell'app; con argomenti fa da formato (String.format). */
fun t(it: String, vararg argomenti: Any?): String {
  val s = Lingua.frase(it)
  return if (argomenti.isEmpty()) s else s.format(*argomenti)
}
