package it.milairita.app.ui.theme

import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.darkColorScheme
import androidx.compose.runtime.Composable
import androidx.compose.ui.graphics.Color

// Tema scuro fisso, con i colori del tema «sala operativa» di MilAir_ITA (tema.css):
// l'app e il sito sembrano un pezzo solo.
private val Fondo = Color(0xFF0A0F14)
private val Pannello = Color(0xFF101820)
private val Pannello2 = Color(0xFF14202B)
private val Bordo = Color(0xFF1E2D3B)
private val BordoForte = Color(0xFF2C4255)
private val Testo = Color(0xFFCDD7E0)
private val Tenue = Color(0xFF7F94A7)
private val Ambra = Color(0xFFF2A33A)
private val Ciano = Color(0xFF5CC8FF)
private val Verde = Color(0xFF3DDC97)
private val Rosso = Color(0xFFFF5B6E)

private val SalaOperativa = darkColorScheme(
  primary = Ambra,
  onPrimary = Color(0xFF1A1206),
  primaryContainer = Color(0x33F2A33A),
  onPrimaryContainer = Ambra,
  secondary = Ciano,
  onSecondary = Fondo,
  secondaryContainer = Pannello2,
  onSecondaryContainer = Testo,
  tertiary = Verde,
  background = Fondo,
  onBackground = Testo,
  surface = Pannello,
  onSurface = Testo,
  surfaceVariant = Pannello2,
  onSurfaceVariant = Tenue,
  surfaceContainer = Pannello,
  surfaceContainerLow = Pannello,
  surfaceContainerHigh = Pannello2,
  surfaceContainerHighest = Pannello2,
  surfaceContainerLowest = Fondo,
  outline = BordoForte,
  outlineVariant = Bordo,
  error = Rosso,
)

@Composable
fun MilAirITATheme(content: @Composable () -> Unit) {
  MaterialTheme(colorScheme = SalaOperativa, typography = Typography, content = content)
}
