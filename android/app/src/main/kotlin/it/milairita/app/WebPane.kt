package it.milairita.app

import android.annotation.SuppressLint
import android.graphics.Bitmap
import android.net.Uri
import android.net.http.SslError
import android.os.Message
import android.view.ViewGroup
import android.webkit.CookieManager
import android.webkit.SslErrorHandler
import android.webkit.ValueCallback
import android.webkit.WebChromeClient
import android.webkit.WebResourceError
import android.webkit.WebResourceRequest
import android.webkit.WebSettings
import android.webkit.WebView
import android.webkit.WebViewClient
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.swiperefreshlayout.widget.SwipeRefreshLayout
import androidx.webkit.ScriptHandler
import androidx.webkit.WebSettingsCompat
import androidx.webkit.WebViewCompat
import androidx.webkit.WebViewFeature
import org.json.JSONObject

/**
 * Un riquadro di navigazione: WebView dentro uno SwipeRefreshLayout, con lo
 * stato osservabile da Compose (url, titolo, avanzamento, errore).
 * L'app ne usa due: il principale e, su tablet, il pannello affiancato.
 */
@SuppressLint("SetJavaScriptEnabled")
class WebPane(private val c: AppController, val isPrimary: Boolean) {
  companion object {
    /** Il nome con cui la pagina vede il canale verso l'app (window.MilAirAndroid). */
    const val CANALE = "MilAirAndroid"
  }

  var url by mutableStateOf("")
    private set
  var title by mutableStateOf("")
    private set
  var progress by mutableIntStateOf(100)
    private set
  var error by mutableStateOf<String?>(null)
    private set
  var canGoBack by mutableStateOf(false)
    private set

  private var scriptHandler: ScriptHandler? = null
  private var canale: String? = null   // origine per cui e' aperto il canale con la pagina
  private val docStartSupported = WebViewFeature.isFeatureSupported(WebViewFeature.DOCUMENT_START_SCRIPT)

  val webView: WebView = WebView(c.activity)
  val root: SwipeRefreshLayout = SwipeRefreshLayout(c.activity).apply {
    addView(webView, ViewGroup.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT))
    setColorSchemeColors(0xFFF2A33A.toInt())
    setOnRefreshListener { reload() }
    // Pull-to-refresh solo a inizio pagina e mai sulle mappe (ruberebbe il pan).
    setOnChildScrollUpCallback { _, _ -> webView.scrollY > 0 || Pages.isMapLike(url) }
  }

  init {
    with(webView.settings) {
      javaScriptEnabled = true
      domStorageEnabled = true
      setSupportMultipleWindows(true)
      javaScriptCanOpenWindowsAutomatically = true
      builtInZoomControls = true
      displayZoomControls = false
      useWideViewPort = true
      loadWithOverviewMode = true
      mixedContentMode = WebSettings.MIXED_CONTENT_NEVER_ALLOW
      allowFileAccess = false
      allowContentAccess = false
      userAgentString = "$userAgentString MilAirApp/${BuildConfig.VERSION_NAME}"
    }
    CookieManager.getInstance().setAcceptCookie(true)
    CookieManager.getInstance().setAcceptThirdPartyCookies(webView, false)
    webView.webViewClient = Client()
    webView.webChromeClient = Chrome()
    webView.setDownloadListener { dlUrl, ua, cd, mime, _ -> c.download(dlUrl, ua, cd, mime) }
    applySettings()
  }

  fun load(target: String) {
    error = null
    webView.loadUrl(target)
  }

  fun reload() {
    error = null
    if (webView.url.isNullOrEmpty() && url.isNotEmpty()) webView.loadUrl(url) else webView.reload()
  }

  fun goBack() = webView.goBack()

  /** Riapplica le impostazioni utente (zoom testo, tema scuro, CSS iniettato). */
  fun applySettings() {
    val p = c.prefs
    webView.settings.textZoom = p.textZoom
    if (WebViewFeature.isFeatureSupported(WebViewFeature.ALGORITHMIC_DARKENING)) {
      WebSettingsCompat.setAlgorithmicDarkeningAllowed(webView.settings, p.darkPages)
    }
    scriptHandler?.remove()
    scriptHandler = null
    val origin = c.origin
    if (docStartSupported && origin != null) {
      scriptHandler = WebViewCompat.addDocumentStartJavaScript(webView, injectedScript(), setOf(origin))
    }
    // Il canale con la pagina (condividere, copiare un'immagine): solo per l'origine
    // del sito configurato, non per le pagine esterne aperte nel riquadro.
    if (WebViewFeature.isFeatureSupported(WebViewFeature.WEB_MESSAGE_LISTENER) && origin != canale) {
      if (canale != null) WebViewCompat.removeWebMessageListener(webView, CANALE)
      canale = null
      if (origin != null) {
        WebViewCompat.addWebMessageListener(webView, CANALE, setOf(origin)) { _, msg, _, isMainFrame, _ ->
          if (isMainFrame) msg.data?.let { c.dallaPagina(it) }
        }
        canale = origin
      }
    }
  }

  private fun injectedScript(): String {
    val css = buildString {
      if (c.prefs.hideSiteMenu) {
        // Il menu nativo sostituisce quello del sito; resta la parte destra
        // (campanella alert, accedi/esci).
        append(".nav-links-primary{display:none!important}")
        append(".nav-links{margin-bottom:10px!important;padding:4px 8px!important;justify-content:flex-end!important}")
      }
      // Mappa e heatmap: la testata del sito (fascia, marchio, cruscotto) è un
      // doppione della barra dell'app e toglie spazio alla cartina. Il menu del
      // sito resta solo se l'utente ha scelto di tenerlo.
      append("body.pagina-mappa .classifica,body.pagina-mappa .milair-testata{display:none!important}")
      if (c.prefs.hideSiteMenu) append("body.pagina-mappa .nav-links{display:none!important}")
      // Altrove: della testata resta solo il cruscotto (ultimo contatto, velivoli
      // di oggi) su una riga; marchio e fascia li fa già la barra dell'app. La
      // riga del menu resta solo se ha la campanella degli alert.
      append(".classifica,.milair-testata .marchio,.cruscotto .orologio-zulu,.cruscotto .orologio-locale{display:none!important}")
      append(".milair-testata{padding:6px 8px!important}")
      if (c.prefs.hideSiteMenu) append(".nav-links:not(:has(.alert-bell)){display:none!important}")
      append("@media (max-width:768px){body:not(.pagina-mappa){padding:6px!important}}")
      append(".table-scroll{-webkit-overflow-scrolling:touch}")
      append("a.copy-btn,a.fav-link{display:inline-block;min-width:24px;text-align:center}")
      append("*{-webkit-tap-highlight-color:rgba(242,163,58,.18)}")
      // La lingua la decide l'app (impostazioni) e la passa al sito con il cookie
      append(".lingue{display:none!important}")
      append(".milair-app-filtri{width:100%;text-align:left;margin:0 0 8px;cursor:pointer}")
      append("@media (max-width:699px){.quick-buttons{display:flex!important;flex-wrap:wrap!important;flex-direction:row!important;gap:6px!important}")
      append(".quick-buttons .btn{width:auto!important;flex:1 1 30%!important;margin:0!important;padding:7px 4px!important;font-size:11px!important}}")
    }
    return """
      (function(){
        if (window.__milairApp) return; window.__milairApp = 1;
        var css = ${JSONObject.quote(css)};
        function add(){
          if (document.getElementById('milair-app-css')) return;
          var s = document.createElement('style'); s.id = 'milair-app-css'; s.textContent = css;
          (document.head || document.documentElement).appendChild(s);
        }
        if (document.documentElement) add(); else document.addEventListener('DOMContentLoaded', add);
        // Su telefono i filtri della tabella partono chiusi: c'è la ricerca nativa,
        // e così la tabella si vede subito. Restano aperti se ce n'è uno attivo.
        function filtri(){
          var fb = document.querySelector('.filter-bar'); if (!fb || fb.dataset.app || window.innerWidth >= 700) return;
          var form = fb.querySelector('form'); if (!form) return;
          fb.dataset.app = 1;
          var q = new URLSearchParams(location.search), n = 0;
          ['hex','callsign','reg','model','operator','note','date_from','date_to','rarity','country','category',
           'markered','manual','squawk_filter','geofilter','tipo'].forEach(function(k){ if (q.get(k)) n++; });
          var b = document.createElement('button'); b.type = 'button'; b.className = 'btn milair-app-filtri';
          function lab(){ b.textContent = (form.style.display === 'none' ? '▸ ' : '▾ ') + ${JSONObject.quote(t("Filtri"))} + (n ? ' (' + n + ' ' + (n === 1 ? ${JSONObject.quote(t("attivo"))} : ${JSONObject.quote(t("attivi"))}) + ')' : ''); }
          if (!n) form.style.display = 'none';
          lab();
          b.onclick = function(){ form.style.display = form.style.display === 'none' ? '' : 'none'; lab(); };
          fb.insertBefore(b, form);
        }
        if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', filtri); else filtri();
        // Condividere e copiare immagini: la WebView non ha la condivisione di sistema,
        // e non sempre copia immagini negli appunti. Le fa l'app, sul canale $CANALE.
        var app = window.$CANALE;
        if (app) {
          function b64(blob){ return new Promise(function(ok){ if (!blob) return ok('');
            var r = new FileReader(); r.onload = function(){ ok(String(r.result).split(',')[1] || ''); }; r.onerror = function(){ ok(''); }; r.readAsDataURL(blob); }); }
          navigator.share = function(d){ d = d || {};
            return b64(d.files && d.files[0]).then(function(img){
              app.postMessage(JSON.stringify({azione: 'condividi', titolo: d.title || '', testo: d.text || '', url: d.url || '', png: img})); }); };
          navigator.canShare = function(){ return true; };
          if (navigator.clipboard && window.ClipboardItem) {
            var scrivi = navigator.clipboard.write ? navigator.clipboard.write.bind(navigator.clipboard) : null;
            navigator.clipboard.write = function(voci){
              var v = voci && voci[0];
              if (!v || v.types.indexOf('image/png') < 0) return scrivi ? scrivi(voci) : Promise.reject(new Error('clipboard'));
              return v.getType('image/png').then(b64).then(function(img){ app.postMessage(JSON.stringify({azione: 'copia', png: img})); });
            };
          }
        }
      })();
    """.trimIndent()
  }

  /** Legge dal menu del sito se l'utente è collegato e con quale ruolo. */
  private fun probeSite() {
    val js = """
      (function(){
        var nav = document.querySelector('.nav-links');
        var out = document.querySelector('a[href="logout.php"]');
        var links = [];
        document.querySelectorAll('.nav-links-primary a[href]').forEach(function(a){
          var h = (a.getAttribute('href') || '').split('?')[0].split('#')[0];
          if (/^[A-Za-z0-9_\-]+\.php$/.test(h)) links.push([h, (a.textContent || '').trim()]);
        });
        return {nav: !!nav, logged: !!out, admin: !!document.querySelector('a[href="admin_users.php"]'),
                user: out ? out.textContent.trim() : '', links: links};
      })()
    """.trimIndent()
    webView.evaluateJavascript(js) { res ->
      try {
        val o = JSONObject(res)
        if (o.optBoolean("nav")) {
          val arr = o.optJSONArray("links")
          val links = buildList {
            if (arr != null) for (i in 0 until arr.length()) {
              val pair = arr.optJSONArray(i) ?: continue
              add(pair.optString(0) to pair.optString(1).replace(Regex("^[^\\p{L}\\p{N}]+"), "").trim())
            }
          }
          c.onSiteState(SiteState(true, o.optBoolean("logged"), o.optBoolean("admin"), o.optString("user"), links))
        }
      } catch (_: Exception) {
      }
    }
  }

  private fun syncNav(newUrl: String?) {
    if (!newUrl.isNullOrEmpty() && !newUrl.startsWith("about:")) url = newUrl
    canGoBack = webView.canGoBack()
  }

  private inner class Client : WebViewClient() {
    override fun shouldOverrideUrlLoading(view: WebView, request: WebResourceRequest): Boolean =
      c.handleNavigation(this@WebPane, request.url, request.isForMainFrame)

    override fun onPageStarted(view: WebView, pageUrl: String?, favicon: Bitmap?) {
      error = null
      syncNav(pageUrl)
    }

    override fun onPageCommitVisible(view: WebView, pageUrl: String?) {
      if (!docStartSupported) view.evaluateJavascript(injectedScript(), null)
    }

    override fun onPageFinished(view: WebView, pageUrl: String?) {
      root.isRefreshing = false
      syncNav(pageUrl)
      if (!docStartSupported) view.evaluateJavascript(injectedScript(), null)
      probeSite()
      CookieManager.getInstance().flush()
      c.onPageFinished(this@WebPane)
    }

    override fun doUpdateVisitedHistory(view: WebView, pageUrl: String?, isReload: Boolean) = syncNav(pageUrl)

    override fun onReceivedError(view: WebView, request: WebResourceRequest, err: WebResourceError) {
      if (request.isForMainFrame) {
        root.isRefreshing = false
        error = t("%s (codice %s)", err.description, err.errorCode)
      }
    }

    override fun onReceivedSslError(view: WebView, handler: SslErrorHandler, err: SslError) {
      // Mai proseguire con un certificato non valido: si mostra il motivo.
      handler.cancel()
      root.isRefreshing = false
      val why = when (err.primaryError) {
        SslError.SSL_UNTRUSTED -> t("emesso da un'autorità non attendibile (se usi una CA privata, installala nelle impostazioni di Android)")
        SslError.SSL_EXPIRED -> t("scaduto")
        SslError.SSL_IDMISMATCH -> t("non corrisponde al nome del server")
        SslError.SSL_NOTYETVALID -> t("non ancora valido")
        else -> t("non valido")
      }
      error = t("Certificato HTTPS %s.", why)
    }
  }

  private inner class Chrome : WebChromeClient() {
    override fun onProgressChanged(view: WebView, newProgress: Int) {
      progress = newProgress
    }

    override fun onReceivedTitle(view: WebView, t: String?) {
      title = t.orEmpty()
    }

    /** target="_blank" e window.open: si cattura l'URL e lo si instrada. */
    override fun onCreateWindow(view: WebView, isDialog: Boolean, isUserGesture: Boolean, resultMsg: Message): Boolean {
      val popup = WebView(view.context)
      var handled = false
      fun take(u: Uri?) {
        if (handled || u == null || u.toString() == "about:blank") return
        handled = true
        c.openFromPopup(this@WebPane, u)
        popup.post { popup.destroy() }
      }
      popup.webViewClient = object : WebViewClient() {
        override fun shouldOverrideUrlLoading(v: WebView, r: WebResourceRequest): Boolean {
          take(r.url); return true
        }

        override fun onPageStarted(v: WebView, u: String?, f: Bitmap?) {
          take(u?.let(Uri::parse)); v.stopLoading()
        }
      }
      (resultMsg.obj as WebView.WebViewTransport).webView = popup
      resultMsg.sendToTarget()
      return true
    }

    override fun onShowFileChooser(view: WebView, callback: ValueCallback<Array<Uri>>, params: FileChooserParams): Boolean =
      c.activity.showFileChooser(callback, params)
  }
}
