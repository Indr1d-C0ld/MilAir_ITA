package it.milairita.app

import android.content.Context
import androidx.core.content.edit

/** Impostazioni persistenti dell'app (SharedPreferences, nessun dato sensibile). */
class Prefs(ctx: Context) {
  private val sp = ctx.getSharedPreferences("milair", Context.MODE_PRIVATE)

  var baseUrl: String
    get() = sp.getString("base_url", "") ?: ""
    set(v) = sp.edit { putString("base_url", v) }

  var notify: Boolean
    get() = sp.getBoolean("notify", true)
    set(v) = sp.edit { putBoolean("notify", v) }

  var notifyMinutes: Int
    get() = sp.getInt("notify_minutes", 15)
    set(v) = sp.edit { putInt("notify_minutes", v) }

  var biometric: Boolean
    get() = sp.getBoolean("biometric", false)
    set(v) = sp.edit { putBoolean("biometric", v) }

  var lockMinutes: Int
    get() = sp.getInt("lock_minutes", 5)
    set(v) = sp.edit { putInt("lock_minutes", v) }

  /** Lingua dell'app e delle pagine: "auto" (come il telefono), "it", "en". */
  var language: String
    get() = sp.getString("language", "auto") ?: "auto"
    set(v) = sp.edit { putString("language", v) }

  var hideSiteMenu: Boolean
    get() = sp.getBoolean("hide_site_menu", true)
    set(v) = sp.edit { putBoolean("hide_site_menu", v) }

  var darkPages: Boolean
    get() = sp.getBoolean("dark_pages", false)
    set(v) = sp.edit { putBoolean("dark_pages", v) }

  var textZoom: Int
    get() = sp.getInt("text_zoom", 100)
    set(v) = sp.edit { putInt("text_zoom", v) }

  var keepScreenOn: Boolean
    get() = sp.getBoolean("keep_screen_on", false)
    set(v) = sp.edit { putBoolean("keep_screen_on", v) }

  var splitEnabled: Boolean
    get() = sp.getBoolean("split", true)
    set(v) = sp.edit { putBoolean("split", v) }

  var splitRatio: Float
    get() = sp.getFloat("split_ratio", 0.55f)
    set(v) = sp.edit { putFloat("split_ratio", v) }

  var secondaryPage: String
    get() = sp.getString("secondary_page", Pages.MAPPA.path) ?: Pages.MAPPA.path
    set(v) = sp.edit { putString("secondary_page", v) }

  var lastPrimaryUrl: String
    get() = sp.getString("last_primary", "") ?: ""
    set(v) = sp.edit { putString("last_primary", v) }

  var lastSecondaryUrl: String
    get() = sp.getString("last_secondary", "") ?: ""
    set(v) = sp.edit { putString("last_secondary", v) }

  /** Ultimo numero di alert non letti visto (dall'app o dal worker): -1 = mai letto. */
  var lastAlertCount: Int
    get() = sp.getInt("last_alert_count", -1)
    set(v) = sp.edit { putInt("last_alert_count", v) }

  companion object {
    /**
     * Normalizza l'indirizzo inserito dall'utente nella radice dell'app:
     * aggiunge https:// se manca, toglie un eventuale nome di pagina .php
     * e query, garantisce la barra finale.
     */
    fun normalizeBaseUrl(input: String): String {
      var s = input.trim()
      if (s.isEmpty()) return ""
      if (!s.contains("://")) s = "https://$s"
      s = s.substringBefore('#').substringBefore('?')
      val afterScheme = s.substringAfter("://")
      if (afterScheme.contains('/')) {
        val last = s.substringAfterLast('/')
        if (last.endsWith(".php", ignoreCase = true) || last.endsWith(".html", ignoreCase = true)) {
          s = s.substringBeforeLast('/')
        }
      }
      if (!s.endsWith("/")) s += "/"
      return s
    }
  }
}
