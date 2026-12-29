package it.milairita.app.dati

import android.content.Context
import androidx.core.content.edit

/** Impostazioni dell'app. La chiave d'accesso non sta qui in chiaro: vedi [Chiavi]. */
class Prefs(ctx: Context) {
  private val sp = ctx.getSharedPreferences("milair", Context.MODE_PRIVATE)

  /** La radice dell'installazione, con la barra finale; "" finché non è configurata. */
  var baseUrl: String
    get() = sp.getString("base_url", "") ?: ""
    set(v) = sp.edit { putString("base_url", v) }

  var notify: Boolean
    get() = sp.getBoolean("notify", true)
    set(v) = sp.edit { putBoolean("notify", v) }

  var notifyMinutes: Int
    get() = sp.getInt("notify_minutes", 15)
    set(v) = sp.edit { putInt("notify_minutes", v) }

  /** I tipi di avviso che non devono suonare; gli altri sì, anche quelli che nasceranno. */
  var tipiMuti: Set<String>
    get() = sp.getStringSet("tipi_muti", TIPI_MUTI) ?: TIPI_MUTI
    set(v) = sp.edit { putStringSet("tipi_muti", v) }

  /** L'id dell'ultimo avviso già notificato o già passato sotto gli occhi: -1 = mai chiesto. */
  var ultimoAvviso: Int
    get() = sp.getInt("ultimo_avviso", -1)
    set(v) = sp.edit { putInt("ultimo_avviso", v) }

  var biometric: Boolean
    get() = sp.getBoolean("biometric", false)
    set(v) = sp.edit { putBoolean("biometric", v) }

  var lockMinutes: Int
    get() = sp.getInt("lock_minutes", 5)
    set(v) = sp.edit { putInt("lock_minutes", v) }

  /** Lingua dell'app e dei testi del server: "auto" (come il telefono), "it", "en". */
  var language: String
    get() = sp.getString("language", "auto") ?: "auto"
    set(v) = sp.edit { putString("language", v) }

  var keepScreenOn: Boolean
    get() = sp.getBoolean("keep_screen_on", false)
    set(v) = sp.edit { putBoolean("keep_screen_on", v) }

  var splitEnabled: Boolean
    get() = sp.getBoolean("split", true)
    set(v) = sp.edit { putBoolean("split", v) }

  var splitRatio: Float
    get() = sp.getFloat("split_ratio", 0.45f)
    set(v) = sp.edit { putFloat("split_ratio", v) }

  /** Metri e km/h al posto di piedi e nodi. */
  var metrico: Boolean
    get() = sp.getBoolean("metrico", false)
    set(v) = sp.edit { putBoolean("metrico", v) }

  var mappaGiorni: Int
    get() = sp.getInt("mappa_giorni", 7)
    set(v) = sp.edit { putInt("mappa_giorni", v) }

  var mappaStrati: Set<String>
    get() = sp.getStringSet("mappa_strati", emptySet()) ?: emptySet()
    set(v) = sp.edit { putStringSet("mappa_strati", v) }

  /** Dove si era lasciata la mappa: "lat,lon,zoom". */
  var mappaVista: String
    get() = sp.getString("mappa_vista", "") ?: ""
    set(v) = sp.edit { putString("mappa_vista", v) }

  /** La chiave d'accesso cifrata, come la scrive [Chiavi]. */
  var accessoCifrato: String
    get() = sp.getString("accesso", "") ?: ""
    set(v) = sp.edit { putString("accesso", v) }

  /** Fino alla 1.8 l'app era una WebView: le sue impostazioni e i suoi dati non servono più. */
  fun lasciaLaVersione1(ctx: Context) {
    if (sp.getBoolean("nativa", false)) return
    sp.edit {
      listOf("hide_site_menu", "dark_pages", "text_zoom", "secondary_page", "last_primary", "last_secondary", "last_alert_count").forEach { remove(it) }
      putBoolean("nativa", true)
    }
    java.io.File(ctx.dataDir, "app_webview").deleteRecursively()   // cookie di sessione compresi
  }

  companion object {
    val TIPI_MUTI = setOf("pattern_dubbio")

    /**
     * Porta l'indirizzo scritto dall'utente alla radice dell'installazione: aggiunge https:// se
     * manca, toglie il nome di una pagina e la query, garantisce la barra finale.
     */
    fun normalizeBaseUrl(input: String): String {
      var s = input.trim()
      if (s.isEmpty()) return ""
      if (!s.contains("://")) s = "https://$s"
      s = s.substringBefore('#').substringBefore('?')
      val php = Regex("""/[^/]+\.(php|html)(/.*)?$""", RegexOption.IGNORE_CASE)   // anche condividi.php/it/30/…
      if (s.substringAfter("://").contains('/')) s = s.replace(php, "/")
      return if (s.endsWith("/")) s else "$s/"
    }
  }
}
