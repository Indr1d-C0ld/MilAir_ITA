package it.milairita.app.ui.theme

import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Typography
import androidx.compose.material3.darkColorScheme
import androidx.compose.runtime.Composable
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.text.font.FontFamily

/** I colori del tema «sala operativa» del sito (tema.css): app e sito sembrano un pezzo solo. */
object Colori {
  val Fondo = Color(0xFF0A0F14)
  val Pannello = Color(0xFF101820)
  val Pannello2 = Color(0xFF14202B)
  val Bordo = Color(0xFF1E2D3B)
  val BordoForte = Color(0xFF2C4255)
  val Testo = Color(0xFFCDD7E0)
  val Titolo = Color(0xFFEAF0F5)
  val Tenue = Color(0xFF7F94A7)
  val Ambra = Color(0xFFF2A33A)
  val Ciano = Color(0xFF5CC8FF)
  val Verde = Color(0xFF3DDC97)
  val Rosso = Color(0xFFFF5B6E)
  val CartinaVuota = Color(0xFF16181A)

  /** La quota, un colore solo dal buio alla luce (è una grandezza, non una categoria). */
  private val quote = listOf(Color(0xFF1F5E82), Color(0xFF2E86B5), Color(0xFF5CC8FF), Color(0xFFB4E5FF))
  fun quota(ft: Double?): Color {
    if (ft == null) return Tenue
    val p = (ft / 40000.0).coerceIn(0.0, 1.0) * (quote.size - 1)
    val i = p.toInt().coerceAtMost(quote.size - 2)
    return androidx.compose.ui.graphics.lerp(quote[i], quote[i + 1], (p - i).toFloat())
  }

  fun rarita(r: String): Color = when (r) {
    "Mythic" -> Color(0xFFFF4D6D)
    "Legendary" -> Color(0xFFFF9F1C)
    "Epic" -> Color(0xFFB48CFF)
    "Rare" -> Ciano
    "Uncommon" -> Verde
    else -> Color(0xFF9AA9B7)
  }

  fun daTesto(s: String?): Color? = s?.takeIf { Regex("^#[0-9a-fA-F]{6}$").matches(it) }?.let { Color(android.graphics.Color.parseColor(it)) }
}

private val SalaOperativa = darkColorScheme(
  primary = Colori.Ambra, onPrimary = Color(0xFF1A1206), primaryContainer = Color(0xFF33260F), onPrimaryContainer = Colori.Ambra,
  secondary = Colori.Ciano, onSecondary = Colori.Fondo, secondaryContainer = Color(0xFF1B2C3B), onSecondaryContainer = Colori.Titolo,
  tertiary = Colori.Verde, onTertiary = Colori.Fondo,
  background = Colori.Fondo, onBackground = Colori.Testo, surface = Colori.Fondo, onSurface = Colori.Testo,
  surfaceVariant = Colori.Pannello2, onSurfaceVariant = Colori.Tenue,
  surfaceContainerLowest = Colori.Fondo, surfaceContainerLow = Colori.Pannello, surfaceContainer = Colori.Pannello,
  surfaceContainerHigh = Colori.Pannello2, surfaceContainerHighest = Colori.Pannello2,
  outline = Colori.BordoForte, outlineVariant = Colori.Bordo, error = Colori.Rosso, onError = Colori.Fondo,
)

/** Numeri, sigle e nominativi: le cifre restano in colonna. */
val Mono = FontFamily.Monospace

@Composable
fun MilAirITATheme(content: @Composable () -> Unit) = MaterialTheme(colorScheme = SalaOperativa, typography = Typography(), content = content)
