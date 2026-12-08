package it.milairita.app

import android.app.DownloadManager
import android.content.ActivityNotFoundException
import android.content.Intent
import android.net.Uri
import android.os.Environment
import android.print.PrintAttributes
import android.print.PrintManager
import android.webkit.CookieManager
import android.webkit.URLUtil
import android.webkit.WebStorage
import android.widget.Toast
import androidx.browser.customtabs.CustomTabsIntent
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableFloatStateOf
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.core.net.toUri
import androidx.lifecycle.lifecycleScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext

/** Stato globale dell'app e logica di instradamento tra i due riquadri. */
class AppController(val activity: MainActivity) {
  val prefs = Prefs(activity)

  var baseUrl by mutableStateOf(prefs.baseUrl)
    private set
  var site by mutableStateOf(SiteState())
    private set
  var alertCount by mutableIntStateOf(0)
    private set
  var splitEnabled by mutableStateOf(prefs.splitEnabled)
  var splitRatio by mutableFloatStateOf(prefs.splitRatio)
  var fullscreen by mutableStateOf(false)
  var keepScreenOn by mutableStateOf(prefs.keepScreenOn)
  var locked by mutableStateOf(false)
  var showSettings by mutableStateOf(false)
  var showSearch by mutableStateOf(false)

  /** Aggiornato dalla UI a ogni composizione: true se i due riquadri sono affiancati. */
  var splitActive = false

  private var started = false
  private var pendingPath: String? = null

  val primary: WebPane by lazy { WebPane(this, isPrimary = true) }
  val secondary: WebPane by lazy { WebPane(this, isPrimary = false) }

  val origin: String?
    get() {
      val u = baseUrl.toUri()
      val host = u.host ?: return null
      return "${u.scheme}://$host" + (if (u.port != -1) ":${u.port}" else "")
    }

  fun url(path: String) = baseUrl + path.removePrefix("/")

  /**
   * Passa al sito la lingua dell'app con il cookie di preferenza `milair_lang`
   * (lo stesso che imposta il pulsante IT/EN del sito, qui nascosto).
   */
  fun syncLanguage() {
    Lingua.applica(prefs.language)
    if (baseUrl.isBlank()) return
    val u = baseUrl.toUri()
    val percorso = (u.path ?: "/").let { if (it.endsWith("/")) it else "$it/" }
    val sicuro = if (u.scheme == "https") "; Secure" else ""
    CookieManager.getInstance().setCookie(baseUrl, "milair_lang=${Lingua.codice}; Max-Age=31536000; Path=$percorso; SameSite=Lax$sicuro")
    CookieManager.getInstance().flush()
  }

  fun isInternal(uri: Uri): Boolean {
    val base = baseUrl.toUri()
    return uri.host != null && uri.host.equals(base.host, ignoreCase = true) &&
      (uri.scheme == "https" || uri.scheme == "http")
  }

  // ---------------------------------------------------------------- avvio

  /** Primo caricamento dei riquadri (alla prima composizione della schermata principale). */
  fun ensureStarted() {
    if (started || baseUrl.isBlank()) return
    started = true
    syncLanguage()
    val path = pendingPath
    pendingPath = null
    val last = prefs.lastPrimaryUrl
    primary.load(
      when {
        path != null -> url(path)
        last.isNotEmpty() && isInternal(last.toUri()) -> last
        else -> url(Pages.TABELLA.path)
      }
    )
  }

  fun ensureSecondaryLoaded() {
    if (secondary.url.isNotEmpty()) return
    val last = prefs.lastSecondaryUrl
    secondary.load(if (last.isNotEmpty() && isInternal(last.toUri())) last else url(prefs.secondaryPage))
  }

  fun openPath(path: String) {
    if (!started) {
      pendingPath = path
      ensureStarted()
    } else {
      primary.load(url(path))
    }
  }

  fun setServer(raw: String) {
    val norm = Prefs.normalizeBaseUrl(raw)
    if (norm == baseUrl) return
    prefs.baseUrl = norm
    prefs.lastPrimaryUrl = ""
    prefs.lastSecondaryUrl = ""
    prefs.lastAlertCount = -1
    baseUrl = norm
    syncLanguage()
    site = SiteState()
    alertCount = 0
    AlertWorker.schedule(activity, prefs)
    if (started) {
      primary.applySettings()
      primary.load(url(Pages.TABELLA.path))
      if (secondary.url.isNotEmpty()) {
        secondary.applySettings()
        secondary.load(url(prefs.secondaryPage))
      }
    }
  }

  fun applySettings() {
    if (!started) return
    primary.applySettings()
    secondary.applySettings()
    primary.reload()
    if (secondary.url.isNotEmpty()) secondary.reload()
  }

  /** I timer JS sono globali a tutte le WebView: basta un riquadro qualsiasi. */
  fun setWebTimers(running: Boolean) {
    if (!started) return
    if (running) {
      primary.webView.resumeTimers(); primary.webView.onResume(); secondary.webView.onResume()
    } else {
      primary.webView.onPause(); secondary.webView.onPause(); primary.webView.pauseTimers()
    }
  }

  fun saveState() {
    if (!started) return
    if (primary.url.isNotEmpty() && isInternal(primary.url.toUri())) prefs.lastPrimaryUrl = primary.url
    if (secondary.url.isNotEmpty() && isInternal(secondary.url.toUri())) prefs.lastSecondaryUrl = secondary.url
    prefs.splitRatio = splitRatio
    prefs.splitEnabled = splitEnabled
    CookieManager.getInstance().flush()
  }

  // --------------------------------------------------------- navigazione

  /** Decide dove apre un link cliccato in un riquadro. true = gestito qui. */
  fun handleNavigation(from: WebPane, uri: Uri, mainFrame: Boolean): Boolean {
    val scheme = uri.scheme?.lowercase()
    if (scheme != "http" && scheme != "https") {
      if (mainFrame) openSystem(uri)
      return true
    }
    if (!isInternal(uri)) {
      if (mainFrame) openExternal(uri)
      return mainFrame
    }
    return mainFrame && routeToOtherPane(from, uri)
  }

  /** Link aperti con target="_blank" / window.open. */
  fun openFromPopup(from: WebPane, uri: Uri) {
    val scheme = uri.scheme?.lowercase()
    when {
      scheme != "http" && scheme != "https" -> openSystem(uri)
      !isInternal(uri) -> openExternal(uri)
      routeToOtherPane(from, uri) -> Unit
      else -> from.load(uri.toString())
    }
  }

  /**
   * Con i riquadri affiancati: mappa e heatmap aperte dalla tabella finiscono a
   * destra, e i link della mappa verso altre pagine (tabella, schede) a sinistra.
   */
  private fun routeToOtherPane(from: WebPane, uri: Uri): Boolean {
    if (!splitActive) return false
    val target = uri.toString()
    val mapLike = Pages.isMapLike(target) && Pages.fileName(target) != Pages.GEOFILTRO.path
    return if (from.isPrimary && mapLike) {
      secondary.load(target); true
    } else if (!from.isPrimary && !mapLike && Pages.SECONDARY.none { it.path == Pages.fileName(target) }) {
      primary.load(target); true
    } else {
      false
    }
  }

  fun openExternal(uri: Uri) {
    try {
      CustomTabsIntent.Builder().setShowTitle(true).build().launchUrl(activity, uri)
    } catch (_: ActivityNotFoundException) {
      openSystem(uri)
    }
  }

  private fun openSystem(uri: Uri) {
    try {
      activity.startActivity(Intent(Intent.ACTION_VIEW, uri))
    } catch (_: ActivityNotFoundException) {
      toast(t("Nessuna app per aprire questo link"))
    }
  }

  fun openInBrowser(pane: WebPane) {
    if (pane.url.isNotEmpty()) openSystem(pane.url.toUri())
  }

  fun share(pane: WebPane) {
    if (pane.url.isEmpty()) return
    val send = Intent(Intent.ACTION_SEND).setType("text/plain")
      .putExtra(Intent.EXTRA_SUBJECT, pane.title)
      .putExtra(Intent.EXTRA_TEXT, pane.url)
    activity.startActivity(Intent.createChooser(send, t("Condividi pagina")))
  }

  /** Stampa o salva in PDF la pagina corrente (es. la "Versione stampabile"). */
  fun print(pane: WebPane) {
    val pm = activity.getSystemService(PrintManager::class.java)
    val name = "MilAir ITA – " + (pane.title.ifBlank { t("pagina") })
    pm.print(name, pane.webView.createPrintDocumentAdapter(name), PrintAttributes.Builder().build())
  }

  fun download(dlUrl: String, ua: String?, contentDisposition: String?, mime: String?) {
    try {
      val fileName = URLUtil.guessFileName(dlUrl, contentDisposition, mime)
      val req = DownloadManager.Request(dlUrl.toUri())
        .setMimeType(mime)
        .setTitle(fileName)
        .setDescription("MilAir ITA")
        .setNotificationVisibility(DownloadManager.Request.VISIBILITY_VISIBLE_NOTIFY_COMPLETED)
        .setDestinationInExternalPublicDir(Environment.DIRECTORY_DOWNLOADS, fileName)
      CookieManager.getInstance().getCookie(dlUrl)?.let { req.addRequestHeader("Cookie", it) }
      ua?.let { req.addRequestHeader("User-Agent", it) }
      activity.getSystemService(DownloadManager::class.java).enqueue(req)
      toast(t("Download avviato: %s", fileName))
    } catch (e: Exception) {
      toast(t("Download non riuscito: %s", e.message))
    }
  }

  // ------------------------------------------------------- sessione/alert

  fun onSiteState(s: SiteState) {
    site = s
    if (!s.loggedIn) alertCount = 0
  }

  fun onPageFinished(pane: WebPane) {
    if (pane.isPrimary) refreshAlerts()
  }

  fun refreshAlerts() {
    if (baseUrl.isBlank()) return
    val base = baseUrl
    activity.lifecycleScope.launch {
      val n = withContext(Dispatchers.IO) { AlertsApi.unreadCount(base) }
      alertCount = n ?: 0
      if (n != null) {
        prefs.lastAlertCount = n
        if (n == 0) AlertNotifier.cancel(activity)
      }
    }
  }

  fun login() = primary.load(url("login.php"))

  fun logout() {
    primary.load(url("logout.php"))
    site = SiteState(known = true)
    alertCount = 0
  }

  /** Cancella cookie, storage e cache delle WebView: richiede un nuovo accesso. */
  fun clearSession() {
    CookieManager.getInstance().removeAllCookies(null)
    CookieManager.getInstance().flush()
    WebStorage.getInstance().deleteAllData()
    if (started) {
      primary.webView.clearCache(true)
      secondary.webView.clearCache(true)
      primary.webView.clearHistory()
      primary.load(url(Pages.TABELLA.path))
      if (secondary.url.isNotEmpty()) secondary.reload()
    }
    site = SiteState()
    alertCount = 0
    prefs.lastAlertCount = -1
    toast(t("Sessione e cache cancellate"))
  }

  fun toast(msg: String) = Toast.makeText(activity, msg, Toast.LENGTH_SHORT).show()
}
