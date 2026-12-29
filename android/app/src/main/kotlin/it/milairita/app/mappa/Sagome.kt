package it.milairita.app.mappa

import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.Path
import androidx.compose.ui.graphics.PathFillType
import androidx.compose.ui.graphics.StrokeCap
import androidx.compose.ui.graphics.StrokeJoin
import androidx.compose.ui.graphics.drawscope.DrawScope
import androidx.compose.ui.graphics.drawscope.Stroke
import androidx.compose.ui.graphics.drawscope.withTransform
import androidx.compose.ui.graphics.vector.PathParser
import it.milairita.app.ui.theme.Colori

/** Le sagome dei velivoli, viste dall'alto e con il muso a nord, in un quadrato 24×24. */
object Sagome {
  private fun via(d: String) = PathParser().parsePathString(d).toPath().apply { fillType = PathFillType.NonZero }
  private val aereo = via("M12 1.6c.7 0 1.2 1 1.2 2.6v5l8.6 5v2.1l-8.6-2.7v5.2l2.6 1.9v1.6L12 21.2l-3.8 1.1v-1.6l2.6-1.9v-5.2l-8.6 2.7v-2.1l8.6-5v-5C10.800 2.600 11.300 1.600 12 1.600z")
  private val elicottero = via("M12 4.500c1.700 0 2.900 1.600 2.900 4 0 2.200-.9 3.900-2 4.700l-.2 6 1.800.6v1.300l-2.500-.4-2.500.4v-1.300l1.800-.6-.2-6c-1.100-.8-2-2.500-2-4.700 0-2.400 1.200-4 2.900-4z")
  private val drone = via("M12 3.500l1 1.200v5.300l9.500 1.300v1.500l-9.500.2-.3 4.800 2.300 2v1l-3-.7-3 .7v-1l2.300-2-.3-4.800-9.500-.2v-1.500l9.500-1.300v-5.300z")

  private fun di(categoria: String?): Path = when (categoria) { "elicottero" -> elicottero; "drone" -> drone; else -> aereo }

  fun DrawScope.velivolo(p: Offset, prua: Double?, colore: Color, categoria: String?, lato: Float, terra: Boolean = false, alfa: Float = 1f) {
    if (terra || prua == null) {
      // a terra, o senza prua: un cerchio, che non promette una direzione
      drawCircle(Colori.Fondo, lato * 0.30f, p, alpha = alfa)
      drawCircle(colore, lato * 0.24f, p, alpha = alfa, style = Stroke(lato * 0.10f))
      if (!terra) drawCircle(colore, lato * 0.10f, p, alpha = alfa)
      return
    }
    val s = lato / 24f
    withTransform({ translate(p.x - lato / 2, p.y - lato / 2); rotate(prua.toFloat(), Offset(lato / 2, lato / 2)); scale(s, s, Offset.Zero) }) {
      if (categoria == "elicottero") {
        drawLine(Colori.Fondo, Offset(4.5f, 1.5f), Offset(19.5f, 16.5f), 2.6f, StrokeCap.Round, alpha = alfa)
        drawLine(Colori.Fondo, Offset(19.5f, 1.5f), Offset(4.5f, 16.5f), 2.6f, StrokeCap.Round, alpha = alfa)
        drawLine(colore, Offset(4.5f, 1.5f), Offset(19.5f, 16.5f), 1.1f, StrokeCap.Round, alpha = alfa)
        drawLine(colore, Offset(19.5f, 1.5f), Offset(4.5f, 16.5f), 1.1f, StrokeCap.Round, alpha = alfa)
      }
      val via = di(categoria)
      drawPath(via, Colori.Fondo, alpha = alfa, style = Stroke(2.4f, join = StrokeJoin.Round))      // il bordo scuro stacca dallo sfondo e dagli altri
      drawPath(via, colore, alpha = alfa)
    }
  }
}
