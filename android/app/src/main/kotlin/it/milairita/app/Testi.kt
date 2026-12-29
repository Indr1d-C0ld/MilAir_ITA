package it.milairita.app

import java.time.Instant
import java.time.LocalDate
import java.time.ZoneId
import java.time.format.DateTimeFormatter
import java.util.Locale
import kotlin.math.abs
import kotlin.math.roundToInt

// Numeri, misure, date e bandiere come testo. Le ore sono italiane, come sul sito.

val ROMA: ZoneId = ZoneId.of("Europe/Rome")

private val locale: Locale get() = if (Lingua.en) Locale.UK else Locale.ITALY

fun numero(n: Number): String = String.format(locale, "%,d", n.toLong())
fun decimale(n: Double, cifre: Int = 1): String = String.format(locale, "%,.${cifre}f", n)

/** Un numero che deve stare in poco spazio: da dieci milioni in su si scrive «162,3 M», non se ne taglia la coda. */
fun numeroCorto(n: Long): String = if (n < 10_000_000) numero(n) else decimale(n / 1e6) + " M"

/** «1 volo», «3 voli». */
fun quanti(n: Int, uno: String, molti: String): String = numero(n) + " " + if (n == 1) uno else molti

fun giorni(n: Int): String = if (n == 1) t("1 giorno") else t("%d giorni", n)

object Misure { var metrico = false }

fun quota(ft: Double?): String? = ft?.let { if (Misure.metrico) numero((it * 0.3048).roundToInt()) + " m" else numero(it.roundToInt()) + " ft" }
fun velocita(kt: Double?): String? = kt?.let { if (Misure.metrico) numero((it * 1.852).roundToInt()) + " km/h" else numero(it.roundToInt()) + " kt" }
fun distanza(nm: Double?): String? = nm?.let { if (Misure.metrico) decimale(it * 1.852) + " km" else decimale(it) + " NM" }

private fun a(t: Long) = Instant.ofEpochSecond(t).atZone(ROMA)
private fun forma(m: String) = DateTimeFormatter.ofPattern(m, locale)

fun ora(t: Long): String = a(t).format(forma("HH:mm"))
fun data(t: Long): String = a(t).format(forma("d MMM yyyy"))
fun giornoDi(t: Long): LocalDate = a(t).toLocalDate()

/** Compatto: «14:32» se è di oggi, «ieri 14:32», «23 dic 14:32», con l'anno se non è quello corrente. */
fun quando(t: Long?, adesso: Long = System.currentTimeMillis() / 1000): String {
  if (t == null || t <= 0) return "—"
  val g = giornoDi(t)
  val oggi = giornoDi(adesso)
  return when {
    g == oggi -> ora(t)
    g == oggi.minusDays(1) -> t("ieri") + " " + ora(t)
    g.year == oggi.year -> a(t).format(forma("d MMM HH:mm"))
    else -> a(t).format(forma("d MMM yyyy"))
  }
}

/** «adesso», «4 min fa», «3 h fa», «12 g fa». */
fun fa(t: Long?, adesso: Long = System.currentTimeMillis() / 1000): String {
  if (t == null || t <= 0) return "—"
  val s = (adesso - t).coerceAtLeast(0)
  return when {
    s < 60 -> t("adesso")
    s < 3600 -> t("%d min fa", s / 60)
    s < 86400 -> t("%d h fa", s / 3600)
    else -> t("%d g fa", s / 86400)
  }
}

fun durata(secondi: Long): String {
  val m = abs(secondi) / 60
  return if (m < 60) "$m min" else "${m / 60} h ${(m % 60).toString().padStart(2, '0')}"
}

/** «2026-12-27» → «domenica 27 dicembre 2026». */
fun giornoLungo(iso: String): String = runCatching {
  LocalDate.parse(iso).format(forma(if (Lingua.en) "EEEE d MMMM yyyy" else "EEEE d MMMM yyyy")).replaceFirstChar { it.titlecase(locale) }
}.getOrDefault(iso)
fun giornoBreve(iso: String): String = runCatching { LocalDate.parse(iso).format(forma("d MMM")) }.getOrDefault(iso)

/** La bandiera emoji di un codice ISO; ZZ, o altro, è la bandiera bianca. */
fun bandiera(paese: String?): String {
  val p = paese?.uppercase()?.takeIf { it.length == 2 && it != "ZZ" && it.all { c -> c in 'A'..'Z' } } ?: return "🏳️"
  return p.map { String(Character.toChars(0x1F1E6 + (it - 'A'))) }.joinToString("")
}
fun nomePaese(paese: String?): String =
  if (paese == null || paese.length != 2 || paese == "ZZ") t("Nazionalità non nota") else Locale.Builder().setRegion(paese).build().getDisplayCountry(locale).ifEmpty { paese }

/** Un esadecimale ICAO completo, o null. */
fun hexDi(testo: String): String? = testo.trim().lowercase().takeIf { Regex("^~?[0-9a-f]{6}$").matches(it) }

val RARITA = listOf("Common", "Uncommon", "Rare", "Epic", "Legendary", "Mythic")

/** Le etichette dei tipi di avviso (alerts.php). */
fun tipoAvviso(tipo: String): Pair<String, String> = when (tipo) {
  "watchlist" -> "❓" to t("Da tenere d'occhio")
  "new_request" -> "📬" to t("Nuova richiesta")
  "emergency_squawk" -> "🚨" to t("Squawk d'emergenza")
  "rare_contact" -> "✨" to t("Contatto raro")
  "custom_rule" -> "🎯" to t("Regola personalizzata")
  "interest" -> "◆" to t("Volo d'interesse")
  "pattern" -> "🌀" to t("Schema di volo")
  "pattern_dubbio" -> "🌀" to t("Schema probabilmente ordinario")
  "anomalia" -> "🔎" to t("Comportamento insolito")
  else -> "🔔" to tipo
}
val TIPI_AVVISO = listOf("emergency_squawk", "rare_contact", "interest", "watchlist", "pattern", "pattern_dubbio", "anomalia", "custom_rule", "new_request")

fun nomeSchema(tipo: String): String = when (tipo) {
  "orbita" -> t("Orbita")
  "circuito" -> t("Circuito")
  "pettine" -> t("Rilievo a pettine")
  "area" -> t("Ingresso in area")
  else -> tipo.replaceFirstChar { it.uppercase() }
}

/** I testi dei NOTAM arrivano con <br> e poco altro. */
fun senzaTag(s: String): String = s.replace(Regex("<br\\s*/?>", RegexOption.IGNORE_CASE), "\n").replace(Regex("<[^>]{1,80}>"), "")
  .replace("&nbsp;", " ").replace("&lt;", "<").replace("&gt;", ">").replace("&quot;", "\"").replace("&#039;", "'").replace("&amp;", "&").trim()
