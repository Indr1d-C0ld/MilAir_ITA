package it.milairita.app

import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import java.util.Locale

/**
 * Le due lingue dell'app: italiano e inglese. Le frasi si scrivono in italiano
 * dentro t("…"); la versione inglese sta in Inglese.kt. Una frase senza
 * traduzione esce in italiano.
 *
 * La scelta (impostazioni → Lingua) è «come il telefono», italiano o inglese;
 * l'app la passa al server con Accept-Language, così i testi che arrivano
 * da lì parlano la stessa lingua.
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

  fun frase(it: String): String = if (en) INGLESE[it] ?: it else it
}

/** La frase nella lingua dell'app; con argomenti fa da formato (String.format). */
fun t(it: String, vararg argomenti: Any?): String {
  val s = Lingua.frase(it)
  return if (argomenti.isEmpty()) s else s.format(*argomenti)
}
