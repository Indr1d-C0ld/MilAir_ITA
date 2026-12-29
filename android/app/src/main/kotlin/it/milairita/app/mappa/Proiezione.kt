package it.milairita.app.mappa

import kotlin.math.PI
import kotlin.math.abs
import kotlin.math.acos
import kotlin.math.atan
import kotlin.math.cos
import kotlin.math.exp
import kotlin.math.ln
import kotlin.math.log2
import kotlin.math.pow
import kotlin.math.sin
import kotlin.math.sinh
import kotlin.math.tan

/** Web Mercator, la proiezione delle tessere: tutto il mondo in un quadrato di lato 1. */
object Mercatore {
  const val LAT_MAX = 85.05112878
  fun x(lon: Double) = (lon + 180) / 360
  fun y(lat: Double): Double {
    val r = lat.coerceIn(-LAT_MAX, LAT_MAX) * PI / 180
    return (1 - ln(tan(r) + 1 / cos(r)) / PI) / 2
  }
  fun lon(x: Double) = x * 360 - 180
  fun lat(y: Double) = atan(sinh(PI * (1 - 2 * y))) * 180 / PI

  /** Miglia nautiche tra due punti, sulla sfera. */
  fun miglia(lat1: Double, lon1: Double, lat2: Double, lon2: Double): Double {
    val a = lat1 * PI / 180; val b = lat2 * PI / 180
    val c = sin(a) * sin(b) + cos(a) * cos(b) * cos((lon2 - lon1) * PI / 180)
    return acos(c.coerceIn(-1.0, 1.0)) * 180 * 60 / PI
  }
}

/**
 * Quello che si vede: il centro in coordinate [Mercatore] e lo zoom (il mondo è largo 256 dp × 2^zoom).
 * Immutabile: ogni gesto ne produce una nuova.
 */
data class Vista(val x: Double, val y: Double, val zoom: Double) {
  /** Pixel di un mondo intero, con [d] pixel per dp. */
  fun mondo(d: Float) = 256.0 * d * 2.0.pow(zoom)

  fun sposta(dxPx: Float, dyPx: Float, d: Float): Vista = copy(x = giro(x - dxPx / mondo(d)), y = (y - dyPx / mondo(d)).coerceIn(0.0, 1.0))

  /** Zoom di un fattore attorno a un punto dello schermo (in pixel dal centro), che resta fermo. */
  fun ingrandisci(fattore: Double, cxPx: Float, cyPx: Float, d: Float): Vista {
    val z = (zoom + log2(fattore)).coerceIn(ZOOM_MIN, ZOOM_MAX)
    val m1 = mondo(d); val m2 = copy(zoom = z).mondo(d)
    return Vista(giro(x + cxPx / m1 - cxPx / m2), (y + cyPx / m1 - cyPx / m2).coerceIn(0.0, 1.0), z)
  }

  val lat get() = Mercatore.lat(y)
  val lon get() = Mercatore.lon(x)
  /** Pixel per miglio nautico alla latitudine data. */
  fun pxPerMiglio(lat: Double, d: Float) = mondo(d) / (360.0 * 60.0 * cos(lat * PI / 180))

  override fun toString() = "%.5f,%.5f,%.2f".format(java.util.Locale.ROOT, lat, lon, zoom)

  companion object {
    const val ZOOM_MIN = 2.0
    const val ZOOM_MAX = 16.0
    val ITALIA = di(41.9, 12.5, 5.0)
    private fun giro(x: Double) = x - kotlin.math.floor(x)
    fun di(lat: Double, lon: Double, zoom: Double) = Vista(giro(Mercatore.x(lon)), Mercatore.y(lat), zoom.coerceIn(ZOOM_MIN, ZOOM_MAX))
    fun leggi(s: String): Vista? = s.split(',').mapNotNull { it.toDoubleOrNull() }.takeIf { it.size == 3 && abs(it[0]) <= 85 && abs(it[1]) <= 180 }?.let { di(it[0], it[1], it[2]) }

    /** La vista più stretta che contiene i punti in un riquadro di [w]×[h] dp, con un margine. */
    fun inquadra(punti: List<Pair<Double, Double>>, w: Float, h: Float, zoomMax: Double = 11.0, margine: Float = 32f): Vista? {
      if (punti.isEmpty() || w <= 0 || h <= 0) return null
      val xs = punti.map { Mercatore.x(it.second) }; val ys = punti.map { Mercatore.y(it.first) }
      val dx = xs.max() - xs.min(); val dy = ys.max() - ys.min()
      val largo = (w - 2 * margine).coerceAtLeast(40f); val alto = (h - 2 * margine).coerceAtLeast(40f)
      val z = minOf(if (dx > 0) log2(largo / (256 * dx)) else 99.0, if (dy > 0) log2(alto / (256 * dy)) else 99.0, zoomMax)
      return Vista(giro((xs.max() + xs.min()) / 2), (ys.max() + ys.min()) / 2, z.coerceIn(ZOOM_MIN, ZOOM_MAX))
    }
  }
}

/** Un punto della traccia (api.php?r=traccia). */
data class Punto(val t: Long, val lat: Double, val lon: Double, val ft: Double?, val kt: Double?, val prua: Double?)

object Traccia {
  private const val BUCO_S = 20 * 60L      // oltre, è un altro volo o un tratto non coperto: niente linea inventata
  private const val KT_MAX = 1500.0        // un salto più veloce di così è un punto sbagliato

  fun punti(grezzi: List<List<Double?>>): List<Punto> = grezzi.mapNotNull { p ->
    val t = p.getOrNull(0) ?: return@mapNotNull null
    val la = p.getOrNull(1) ?: return@mapNotNull null
    val lo = p.getOrNull(2) ?: return@mapNotNull null
    Punto(t.toLong(), la, lo, p.getOrNull(3), p.getOrNull(4), p.getOrNull(5))
  }

  /** I tratti da unire con una linea. */
  fun tratti(p: List<Punto>): List<List<Punto>> {
    val out = mutableListOf<MutableList<Punto>>()
    for (x in p) {
      val u = out.lastOrNull()?.last()
      if (u == null || x.t - u.t > BUCO_S || Mercatore.miglia(u.lat, u.lon, x.lat, x.lon) > KT_MAX * maxOf(x.t - u.t, 20) / 3600.0) out.add(mutableListOf(x))
      else out.last().add(x)
    }
    return out
  }
}

/** Frenata dello scorrimento: quanta strada resta dopo [t] secondi, con velocità iniziale [v]. */
fun inerzia(v: Float, t: Float, attrito: Float = 4.2f): Float = v / attrito * (1 - exp(-attrito * t))
