package it.milairita.app.ui

import androidx.compose.foundation.Canvas
import androidx.compose.foundation.clickable
import androidx.compose.foundation.gestures.detectTapGestures
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.draw.drawBehind
import androidx.compose.ui.geometry.CornerRadius
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Rect
import androidx.compose.ui.geometry.RoundRect
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.Path
import androidx.compose.ui.graphics.StrokeCap
import androidx.compose.ui.graphics.StrokeJoin
import androidx.compose.ui.graphics.drawscope.DrawScope
import androidx.compose.ui.graphics.drawscope.Stroke
import androidx.compose.ui.graphics.lerp
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import it.milairita.app.numero
import it.milairita.app.t
import it.milairita.app.ui.theme.Colori
import kotlin.math.sqrt

// Grafici a un colore solo (le grandezze non sono categorie). Toccando un segno si legge il suo
// valore; la descrizione per il lettore di schermo porta gli stessi numeri.

private val Barra = Colori.Ciano

/** Barre orizzontali con nome e numero: classifiche. */
@Composable
fun Classifica(voci: List<Pair<String, Int>>, massimo: Int = voci.maxOfOrNull { it.second } ?: 1, colore: (String) -> Color = { Barra }, onClick: ((Int) -> Unit)? = null) =
  Column(verticalArrangement = Arrangement.spacedBy(2.dp)) {
    voci.forEachIndexed { i, (nome, n) ->
      Column(Modifier.fillMaxWidth().then(if (onClick != null) Modifier.clickable { onClick(i) } else Modifier).padding(vertical = 4.dp)) {
        Row(Modifier.fillMaxWidth()) {
          Text(nome, Modifier.weight(1f), color = Colori.Testo, fontSize = 13.sp, maxLines = 1, overflow = TextOverflow.Ellipsis)
          Text(numero(n), color = Colori.Titolo, fontSize = 13.sp)
        }
        Box(Modifier.fillMaxWidth().padding(top = 3.dp).height(5.dp).drawBehind {
          drawRoundRect(Colori.Pannello2, cornerRadius = CornerRadius(2.dp.toPx()))
          if (n > 0) drawRoundRect(colore(nome), size = Size((size.width * n / massimo.coerceAtLeast(1)).coerceAtLeast(2.dp.toPx()), size.height), cornerRadius = CornerRadius(2.dp.toPx()))
        })
      }
    }
  }

private fun DrawScope.barra(x: Float, w: Float, h: Float, colore: Color) {
  val r = CornerRadius(minOf(w / 2, 3.dp.toPx()))
  drawPath(Path().apply { addRoundRect(RoundRect(Rect(x, size.height - h, x + w, size.height), topLeft = r, topRight = r)) }, colore)
}

/** Barre verticali: ore del giorno, giorni. [etichette] sotto, a intervalli; il valore toccato sopra. */
@Composable
fun Colonne(valori: List<Int>, nome: (Int) -> String, ogni: Int, descrizione: String, altezza: Int = 72) {
  if (valori.isEmpty()) return
  val max = valori.max().coerceAtLeast(1)
  var scelto by remember(valori) { mutableIntStateOf(-1) }
  Column {
    val i = if (scelto >= 0) scelto else valori.indexOf(valori.max())
    Row(Modifier.fillMaxWidth()) {
      Text((if (scelto >= 0) "" else t("massimo") + " · ") + "${nome(i)}: ${numero(valori[i])}", color = Colori.Tenue, fontSize = 12.sp)
    }
    Canvas(Modifier.fillMaxWidth().padding(top = 4.dp).height(altezza.dp).semantics { contentDescription = descrizione + ": " + valori.indices.filter { valori[it] > 0 }.joinToString { "${nome(it)} ${valori[it]}" } }
      .pointerInput(valori) { detectTapGestures { p -> scelto = (p.x / size.width * valori.size).toInt().coerceIn(valori.indices) } }) {
      val passo = size.width / valori.size
      val spazio = minOf(2.dp.toPx(), passo * 0.3f)
      drawLine(Colori.Bordo, Offset(0f, size.height), Offset(size.width, size.height), 1.dp.toPx())
      valori.forEachIndexed { k, v -> if (v > 0) barra(k * passo + spazio / 2, passo - spazio, (size.height * v / max).coerceAtLeast(2.dp.toPx()), if (k == scelto) Colori.Ambra else Barra) }
    }
    Row(Modifier.fillMaxWidth().padding(top = 3.dp)) {
      for (k in valori.indices step ogni) if (k == 0 || valori.size - k >= ogni) Text(nome(k), Modifier.weight(minOf(ogni, valori.size - k).toFloat()), color = Colori.Tenue, fontSize = 10.sp, maxLines = 1, softWrap = false, overflow = TextOverflow.Visible)
    }
  }
}

/** Righe × colonne in un colore dal buio alla luce: giorno della settimana per ora. */
@Composable
fun Matrice(righe: List<List<Int>>, nomi: List<String>, descrizione: String, nomeColonna: (Int) -> String = { it.toString() }) {
  val max = righe.maxOfOrNull { r -> r.maxOrNull() ?: 0 }?.coerceAtLeast(1) ?: return
  val colonne = righe.maxOf { it.size }.coerceAtLeast(1)
  var scelto by remember(righe) { mutableIntStateOf(-1) }
  Column {
    val i = if (scelto >= 0) scelto else righe.indices.flatMap { r -> righe[r].indices.map { r * colonne + it } }.maxBy { righe[it / colonne].getOrElse(it % colonne) { 0 } }
    Text((if (scelto >= 0) "" else t("massimo") + " · ") + "${nomi.getOrElse(i / colonne) { "" }} ${nomeColonna(i % colonne)}: ${numero(righe[i / colonne].getOrElse(i % colonne) { 0 })}", color = Colori.Tenue, fontSize = 12.sp)
    Row(Modifier.padding(top = 4.dp)) {
      Column(Modifier.width(34.dp)) { nomi.forEach { Text(it.take(3), Modifier.height(18.dp), color = Colori.Tenue, fontSize = 11.sp, lineHeight = 18.sp) } }
      Canvas(Modifier.weight(1f).height((18 * righe.size).dp).semantics { contentDescription = descrizione }
        .pointerInput(righe) { detectTapGestures { p -> scelto = (p.y / size.height * righe.size).toInt().coerceIn(righe.indices) * colonne + (p.x / size.width * colonne).toInt().coerceIn(0, colonne - 1) } }) {
        val w = size.width / colonne; val h = size.height / righe.size; val s = 1.dp.toPx()
        righe.forEachIndexed { r, riga -> riga.forEachIndexed { c, v ->
          val o = Offset(c * w + s / 2, r * h + s / 2); val q = Size(w - s, h - s)
          drawRoundRect(if (v == 0) Colori.Pannello2 else intensita(v, max), o, q, CornerRadius(2.dp.toPx()))
          if (r * colonne + c == scelto) drawRoundRect(Colori.Ambra, o, q, CornerRadius(2.dp.toPx()), Stroke(1.5.dp.toPx()))
        } }
      }
    }
    Row(Modifier.padding(start = 34.dp, top = 3.dp).fillMaxWidth()) {
      for (k in 0 until colonne step 6) Text(nomeColonna(k), Modifier.weight(1f), color = Colori.Tenue, fontSize = 10.sp)
    }
  }
}

fun intensita(v: Int, max: Int): Color = lerp(Color(0xFF17384C), Color(0xFF9ADDFF), sqrt(v.toFloat() / max.coerceAtLeast(1)))

/** Linee nel tempo, stessa unità per tutte; con due o più serie c'è la legenda. */
@Composable
fun Linee(serie: List<Triple<String, Color, List<Double?>>>, nome: (Int) -> String, descrizione: String, altezza: Int = 110) {
  val n = serie.maxOfOrNull { it.third.size } ?: 0
  if (n < 2) return
  val tutti = serie.flatMap { it.third.filterNotNull() }.ifEmpty { return }
  val max = tutti.max().coerceAtLeast(1.0)
  var scelto by remember(serie) { mutableIntStateOf(n - 1) }
  Column {
    Row(Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.spacedBy(12.dp), verticalAlignment = Alignment.CenterVertically) {
      serie.forEach { (s, c, v) ->
        Row(verticalAlignment = Alignment.CenterVertically) {
          Spacer(Modifier.size(8.dp).clip(BORDO).drawBehind { drawRect(c) })
          Text(" $s ${v.getOrNull(scelto)?.let { numero(Math.round(it)) } ?: "—"}", color = Colori.Testo, fontSize = 12.sp)
        }
      }
      Text(nome(scelto), color = Colori.Tenue, fontSize = 12.sp)
    }
    Canvas(Modifier.fillMaxWidth().padding(top = 6.dp).height(altezza.dp).semantics { contentDescription = descrizione }
      .pointerInput(serie) { detectTapGestures { p -> scelto = Math.round(p.x / size.width * (n - 1)).coerceIn(0, n - 1) } }) {
      for (k in 0..2) drawLine(Colori.Bordo, Offset(0f, size.height * k / 2), Offset(size.width, size.height * k / 2), 1.dp.toPx())
      val xs = { i: Int -> size.width * i / (n - 1) }
      val ys = { v: Double -> (size.height - 2.dp.toPx()) * (1 - v / max).toFloat() + 1.dp.toPx() }
      drawLine(Colori.BordoForte, Offset(xs(scelto), 0f), Offset(xs(scelto), size.height), 1.dp.toPx())
      serie.forEach { (_, c, v) ->
        val via = Path(); var su = false
        v.forEachIndexed { i, y -> if (y == null) su = false else { if (su) via.lineTo(xs(i), ys(y)) else via.moveTo(xs(i), ys(y)); su = true } }
        drawPath(via, c, style = Stroke(2.dp.toPx(), cap = StrokeCap.Round, join = StrokeJoin.Round))
        v.getOrNull(scelto)?.let { drawCircle(Colori.Pannello, 5.dp.toPx(), Offset(xs(scelto), ys(it))); drawCircle(c, 3.5.dp.toPx(), Offset(xs(scelto), ys(it))) }
      }
    }
    Row(Modifier.fillMaxWidth().padding(top = 3.dp)) {
      Text(nome(0), Modifier.weight(1f), color = Colori.Tenue, fontSize = 10.sp)
      Text("max ${numero(Math.round(max))}", Modifier.weight(1f), color = Colori.Tenue, fontSize = 10.sp)
      Text(nome(n - 1), color = Colori.Tenue, fontSize = 10.sp)
    }
  }
}
