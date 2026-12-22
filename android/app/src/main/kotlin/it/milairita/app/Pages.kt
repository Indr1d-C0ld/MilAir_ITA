package it.milairita.app

import android.net.Uri

/** Una pagina della piattaforma MilAir_ITA, come nel menu del sito (render_nav). */
data class Page(
  val path: String,
  val label: String,
  val emoji: String,
  val needsLogin: Boolean = false,
  val adminOnly: Boolean = false,
  val guestOnly: Boolean = false,
  /** C'è solo se chi gestisce il sito l'ha configurata: si mostra solo quando il menu del sito la elenca. */
  val optional: Boolean = false,
)

/** Stato dell'utente ricavato dall'ultima pagina caricata (menu del sito). */
data class SiteState(
  val known: Boolean = false,
  val loggedIn: Boolean = false,
  val admin: Boolean = false,
  val userLabel: String = "",
  /** Voci del menu del sito (file .php → etichetta), nell'ordine del sito. */
  val navLinks: List<Pair<String, String>> = emptyList(),
)

object Pages {
  val TABELLA = Page("index.php", "Tabella", "📋")
  val MAPPA = Page("map.php", "Mappa", "🗺️")
  val HEATMAP = Page("heatmap.php", "Heatmap", "🔥")
  val STATS = Page("stats.php", "Statistiche", "📊")
  val DIARIO = Page("diary.php", "Diario", "📓")
  val SCHEMI = Page("schemi.php", "Schemi", "🌀")
  val BASI = Page("basi.php", "Basi", "🛬")
  val GPS = Page("gps.php", "GPS", "📡")
  val METODO = Page("metodo.php", "Metodo", "ℹ️")
  val ANOMALIE = Page("anomalie.php", "Anomalie", "🔎", needsLogin = true)
  /** L'aeroporto osservato: il nome lo decide il sito, vedi [title]. */
  val CAMPO = Page("campo.php", "Aeroporto", "🛩️", optional = true)
  val STAZIONE = Page("stazione.php", "Stazione", "📶", optional = true)
  val ANALISI = Page("analisi.php", "Analisi", "🧠", needsLogin = true)
  val FAVORITI = Page("favorites.php", "Favoriti", "⭐")
  val NOTIZIE = Page("news.php", "Notizie", "📰")
  val ALERT = Page("alerts.php", "Alert", "🔔", needsLogin = true)
  val REGOLE = Page("rules.php", "Regole", "🛠️", needsLogin = true)
  val GEOFILTRO = Page("geofilter.php", "Filtro geografico", "🌍", needsLogin = true)
  val RICHIESTE = Page("richieste.php", "Richieste", "✉️", guestOnly = true)
  val ADMIN_UTENTI = Page("admin_users.php", "Utenti", "👤", adminOnly = true)
  val ADMIN_LOG = Page("admin_access_log.php", "Log accessi", "📜", adminOnly = true)
  val ADMIN_STATS = Page("admin_access_stats.php", "Statistiche accessi", "📈", adminOnly = true)
  val ADMIN_RICHIESTE = Page("admin_richieste.php", "Richieste ricevute", "📬", adminOnly = true)
  val ADMIN_FEED = Page("admin_feeds.php", "Feed RSS", "🗞️", adminOnly = true)

  /** La scheda di un contatto (scheda.php?hex=…): non è una voce di menu, ci si arriva dai link. */
  val SCHEDA = Page("scheda.php", "Scheda del contatto", "🪪")

  val ALL = listOf(
    TABELLA, MAPPA, HEATMAP, STATS, DIARIO, SCHEMI, BASI, CAMPO, GPS, FAVORITI, METODO, NOTIZIE, ALERT,
    ANOMALIE, ANALISI, STAZIONE, REGOLE, GEOFILTRO, RICHIESTE,
    ADMIN_UTENTI, ADMIN_LOG, ADMIN_STATS, ADMIN_RICHIESTE, ADMIN_FEED,
  )

  /** Pagine adatte al pannello destro su tablet. */
  val SECONDARY = listOf(MAPPA, HEATMAP, STATS, ALERT, NOTIZIE)

  /**
   * Una pagina si mostra se compare nel menu del sito: così l'app segue da sola
   * le versioni della piattaforma (pagine aggiunte o tolte). Prima di aver letto
   * il menu, o per gli alert (che stanno nella campanella), vale il ruolo.
   */
  fun visible(p: Page, s: SiteState): Boolean = when {
    p == ALERT -> s.loggedIn
    s.navLinks.isNotEmpty() -> s.navLinks.any { it.first == p.path }
    p.optional -> false
    p.adminOnly -> s.admin
    p.needsLogin -> s.loggedIn
    p.guestOnly -> !s.loggedIn
    else -> true
  }

  /** Il nome da mostrare: quello dell'app, tradotto; per l'aeroporto osservato quello che gli dà il sito. */
  fun title(p: Page, s: SiteState): String =
    s.navLinks.takeIf { p == CAMPO }?.firstOrNull { it.first == p.path }?.second?.ifBlank { null } ?: t(p.label)

  /** Voci del menu del sito che l'app non conosce: compaiono in "Altro". */
  fun extras(s: SiteState): List<Page> =
    s.navLinks.filter { (path, _) -> ALL.none { it.path == path } }
      .map { (path, label) -> Page(path, label.ifBlank { path.removeSuffix(".php") }, "•") }

  fun fileName(url: String?): String {
    if (url.isNullOrEmpty()) return ""
    val path = runCatching { Uri.parse(url).path }.getOrNull() ?: return ""
    val name = path.substringAfterLast('/')
    return name.ifEmpty { "index.php" }
  }

  fun byUrl(url: String?, s: SiteState? = null): Page? {
    val f = fileName(url)
    if (f == SCHEDA.path) return SCHEDA
    return ALL.firstOrNull { it.path == f } ?: s?.let { extras(it).firstOrNull { e -> e.path == f } }
  }

  /** Pagine con mappa Leaflet: lì il pull-to-refresh ruberebbe i gesti di pan. */
  fun isMapLike(url: String?): Boolean = fileName(url).let { it == MAPPA.path || it == HEATMAP.path || it == GEOFILTRO.path }
}
