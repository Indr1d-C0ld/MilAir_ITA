package it.milairita.app.mappa

import androidx.compose.animation.core.Animatable
import androidx.compose.animation.core.tween
import androidx.compose.foundation.Canvas
import androidx.compose.foundation.gestures.awaitEachGesture
import androidx.compose.foundation.gestures.awaitFirstDown
import androidx.compose.foundation.gestures.calculateCentroid
import androidx.compose.foundation.gestures.calculatePan
import androidx.compose.foundation.gestures.calculateZoom
import androidx.compose.foundation.gestures.detectTapGestures
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxWithConstraints
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.Stable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clipToBounds
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.FilterQuality
import androidx.compose.ui.graphics.drawscope.DrawScope
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.input.pointer.positionChanged
import androidx.compose.ui.input.pointer.util.VelocityTracker
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.IntOffset
import androidx.compose.ui.unit.IntSize
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import it.milairita.app.app
import it.milairita.app.ui.theme.Colori
import kotlin.math.floor
import kotlin.math.hypot
import kotlin.math.log2
import kotlin.math.pow
import kotlin.math.roundToInt
import kotlinx.coroutines.Job
import kotlinx.coroutines.launch

/** La posizione della cartina, conservata da chi la usa. */
@Stable
class StatoCartina(iniziale: Vista = Vista.ITALIA) {
  var vista by mutableStateOf(iniziale)
  /** Un'inquadratura da applicare appena si sa quanto è grande la cartina. */
  var daInquadrare by mutableStateOf<List<Pair<Double, Double>>?>(null)
  var zoomInquadra = 11.0
  fun inquadra(punti: List<Pair<Double, Double>>, zoomMax: Double = 11.0) { zoomInquadra = zoomMax; daInquadrare = punti }
}

/** Dove cadono sullo schermo le coordinate, durante il disegno. */
class Quadro(val vista: Vista, val w: Float, val h: Float, val d: Float) {
  private val mondo = vista.mondo(d)
  fun punto(lat: Double, lon: Double): Offset {
    var dx = Mercatore.x(lon) - vista.x
    if (dx > 0.5) dx -= 1 else if (dx < -0.5) dx += 1       // la via più corta attorno all'antimeridiano
    return Offset((dx * mondo + w / 2).toFloat(), ((Mercatore.y(lat) - vista.y) * mondo + h / 2).toFloat())
  }
  fun raggio(nm: Double, lat: Double) = (nm * vista.pxPerMiglio(lat, d)).toFloat()
  fun dentro(p: Offset, margine: Float = 40f) = p.x > -margine && p.y > -margine && p.x < w + margine && p.y < h + margine
}

/**
 * La cartina: tessere sotto, [disegna] sopra. Con [ferma] non risponde ai gesti (dentro un elenco
 * che scorre) ma resta toccabile.
 */
@Composable
fun Cartina(
  stato: StatoCartina,
  descrizione: String,
  modifier: Modifier = Modifier,
  ferma: Boolean = false,
  tocco: (Offset, Quadro) -> Unit = { _, _ -> },
  disegna: DrawScope.(Quadro) -> Unit,
) {
  val tessere = LocalContext.current.app.tessere
  val densita = LocalDensity.current.density
  val ambito = rememberCoroutineScope()
  BoxWithConstraints(modifier.clipToBounds().semantics { contentDescription = descrizione }) {
    val w = constraints.maxWidth.toFloat(); val h = constraints.maxHeight.toFloat()
    LaunchedEffect(stato.daInquadrare, w, h) {
      val p = stato.daInquadrare ?: return@LaunchedEffect
      Vista.inquadra(p, w / densita, h / densita, stato.zoomInquadra)?.let { stato.vista = it }
      stato.daInquadrare = null
    }
    val base = remember(stato.vista, w, h) { visibili(stato.vista, w, h, densita) }
    LaunchedEffect(base, tessere.versione) {
      tessere.servono(stato, base.map { it.id } + base.map { it.id.copy(strato = Tessere.Strato.NOMI) })
    }
    DisposableEffect(stato) { onDispose { tessere.lascia(stato) } }
    var volo by remember { mutableStateOf<Job?>(null) }
    val gesti = if (ferma) Modifier.pointerInput(w, h) { detectTapGestures { tocco(it, Quadro(stato.vista, w, h, densita)) } }
    else Modifier
      .pointerInput(w, h) {
        detectTapGestures(
          onTap = { tocco(it, Quadro(stato.vista, w, h, densita)) },
          onDoubleTap = { p ->
            volo?.cancel()
            volo = ambito.launch {
              val da = stato.vista
              Animatable(0f).animateTo(1f, tween(220)) { stato.vista = da.ingrandisci(2.0.pow(value.toDouble()), p.x - w / 2, p.y - h / 2, densita) }
            }
          },
        )
      }
      .pointerInput(w, h) {
        awaitEachGesture {
          awaitFirstDown(requireUnconsumed = false)
          volo?.cancel()
          val velocita = VelocityTracker()
          var mosso = false
          var strada = Offset.Zero
          var dita = 1
          do {
            val e = awaitPointerEvent()
            val attive = e.changes.count { it.pressed }
            val pan = e.calculatePan()
            val zoom = e.calculateZoom()
            strada += pan
            if (!mosso && (attive > 1 || hypot(strada.x, strada.y) > viewConfiguration.touchSlop)) mosso = true
            if (mosso) {
              val c = e.calculateCentroid(useCurrent = true).takeIf { it != Offset.Unspecified } ?: Offset(w / 2, h / 2)
              var v = stato.vista.sposta(pan.x, pan.y, densita)
              if (zoom != 1f) v = v.ingrandisci(zoom.toDouble(), c.x - w / 2, c.y - h / 2, densita)
              stato.vista = v
              e.changes.forEach { if (it.positionChanged()) it.consume() }
            }
            if (attive != dita) velocita.resetTracking()
            dita = attive
            if (attive == 1) e.changes.firstOrNull { it.pressed }?.let { velocita.addPosition(it.uptimeMillis, it.position) }
          } while (e.changes.any { it.pressed })
          val v = velocita.calculateVelocity()
          if (mosso && hypot(v.x, v.y) > 300 * densita / 2) {
            val da = stato.vista
            volo = ambito.launch {
              val durata = 1.1f
              Animatable(0f).animateTo(durata, tween((durata * 1000).toInt(), easing = { it })) { stato.vista = da.sposta(inerzia(v.x, value), inerzia(v.y, value), densita) }
            }
          }
        }
      }
    Canvas(Modifier.fillMaxSize().then(gesti)) {
      tessere.versione                                    // letta qui: una tessera nuova ridisegna senza ricomporre
      drawRect(Colori.CartinaVuota)
      for (t in base) disegnaTessera(tessere, t, Tessere.Strato.BASE)
      for (t in base) disegnaTessera(tessere, t, Tessere.Strato.NOMI, alfa = 0.8f)
      disegna(Quadro(stato.vista, size.width, size.height, densita))
    }
    Box(Modifier.align(Alignment.BottomEnd).padding(horizontal = 6.dp, vertical = 2.dp)) {
      Text(Tessere.CREDITO, color = Colori.Tenue.copy(alpha = 0.8f), fontSize = 8.sp, lineHeight = 9.sp)
    }
  }
}

private class Visibile(val id: Tessere.Id, val x: Float, val y: Float, val lato: Float)

/** Le tessere che coprono lo schermo, dal centro in fuori. */
private fun visibili(v: Vista, w: Float, h: Float, d: Float): List<Visibile> {
  // sugli schermi fitti si prende un livello più fine, senza rendere illeggibili i nomi
  val z = (v.zoom + log2(d.toDouble()) - 0.8).roundToInt().coerceIn(1, Tessere.ZOOM_MAX)
  val n = 1 shl z
  val lato = v.mondo(d) / n
  val x0 = v.x * n - w / 2 / lato; val y0 = v.y * n - h / 2 / lato
  val out = ArrayList<Visibile>()
  for (ty in floor(y0).toInt()..floor(y0 + h / lato).toInt()) {
    if (ty < 0 || ty >= n) continue
    for (tx in floor(x0).toInt()..floor(x0 + w / lato).toInt()) out.add(Visibile(Tessere.Id(Tessere.Strato.BASE, z, Math.floorMod(tx, n), ty), ((tx - x0) * lato).toFloat(), ((ty - y0) * lato).toFloat(), lato.toFloat()))
  }
  return out.sortedBy { hypot(it.x + it.lato / 2 - w / 2, it.y + it.lato / 2 - h / 2) }
}

private fun DrawScope.disegnaTessera(tessere: Tessere, t: Visibile, strato: Tessere.Strato, alfa: Float = 1f) {
  val x = floor(t.x).toInt(); val y = floor(t.y).toInt()
  val lato = IntSize(floor(t.x + t.lato).toInt() - x, floor(t.y + t.lato).toInt() - y)
  // finché la tessera non arriva si ingrandisce il pezzo giusto di una più larga
  for (su in 0..4) {
    if (t.id.z - su < 1) return
    val b = tessere.prendi(Tessere.Id(strato, t.id.z - su, t.id.x shr su, t.id.y shr su)) ?: continue
    val parte = b.width shr su
    if (parte < 4) return
    val masc = (1 shl su) - 1
    drawImage(b, IntOffset((t.id.x and masc) * parte, (t.id.y and masc) * parte), IntSize(parte, parte), IntOffset(x, y), lato, alpha = alfa, filterQuality = FilterQuality.Low)
    return
  }
}
