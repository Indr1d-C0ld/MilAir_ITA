package it.milairita.app

import it.milairita.app.dati.Rotte
import it.milairita.app.dati.VoloGiorno
import it.milairita.app.mappa.Mercatore
import it.milairita.app.mappa.Tessere
import it.milairita.app.mappa.Punto
import it.milairita.app.mappa.Quadro
import it.milairita.app.mappa.Traccia
import it.milairita.app.mappa.Vista
import it.milairita.app.ui.vicina
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

class MappaTest {
  @Test fun andataERitorno() { for (la in listOf(-60.0, 0.0, 41.9, 80.0)) assertEquals(la, Mercatore.lat(Mercatore.y(la)), 1e-9); assertEquals(12.5, Mercatore.lon(Mercatore.x(12.5)), 1e-9) }
  @Test fun zeroSullEquatore() { assertEquals(0.5, Mercatore.x(0.0), 1e-12); assertEquals(0.5, Mercatore.y(0.0), 1e-12) }
  @Test fun miglia() = assertEquals(60.0, Mercatore.miglia(41.0, 12.0, 42.0, 12.0), 0.01)
  @Test fun zoomTieneFermoIlPuntoSottoLeDita() {
    val v = Vista.di(41.9, 12.5, 6.0); val q1 = Quadro(v, 1000f, 2000f, 2f)
    val p = q1.punto(45.0, 9.0)
    val q2 = Quadro(v.ingrandisci(3.0, p.x - 500, p.y - 1000, 2f), 1000f, 2000f, 2f)
    assertEquals(p.x, q2.punto(45.0, 9.0).x, 0.5f); assertEquals(p.y, q2.punto(45.0, 9.0).y, 0.5f)
  }
  @Test fun spostaDiQuantoIlDito() { val v = Vista.di(41.9, 12.5, 6.0); assertEquals(500f + 40, Quadro(v.sposta(40f, 0f, 2f), 1000f, 1000f, 2f).punto(41.9, 12.5).x, 0.1f) }
  @Test fun limiti() { val v = Vista.di(41.9, 12.5, 6.0); assertEquals(Vista.ZOOM_MAX, v.ingrandisci(1e9, 0f, 0f, 2f).zoom, 0.0); assertEquals(Vista.ZOOM_MIN, v.ingrandisci(1e-9, 0f, 0f, 2f).zoom, 0.0) }
  @Test fun inquadraTuttiIPunti() {
    val punti = listOf(37.0 to 7.0, 47.0 to 18.5)
    val v = Vista.inquadra(punti, 360f, 600f)!!; val q = Quadro(v, 720f, 1200f, 2f)
    punti.forEach { (la, lo) -> q.punto(la, lo).let { assertTrue("$it", it.x in 0f..720f && it.y in 0f..1200f) } }
    assertEquals(11.0, Vista.inquadra(listOf(41.9 to 12.5), 360f, 600f)!!.zoom, 0.0)
    assertNull(Vista.inquadra(emptyList(), 360f, 600f))
  }
  @Test fun attornoAllAntimeridiano() { val q = Quadro(Vista.di(0.0, 179.0, 5.0), 1000f, 1000f, 1f); assertTrue(q.punto(0.0, -179.0).x in 500f..600f) }
  @Test fun vistaSalvata() { val v = Vista.di(41.9, 12.5, 6.25); val r = Vista.leggi(v.toString()); assertNotNull(r); assertEquals(v.x, r!!.x, 1e-6); assertNull(Vista.leggi("x,y")); assertNull(Vista.leggi("999,0,5")) }

  private fun p(t: Long, la: Double, lo: Double) = Punto(t, la, lo, null, null, null)
  @Test fun laTracciaSiSpezzaDoveMancanoDati() = assertEquals(listOf(2, 1), Traccia.tratti(listOf(p(0, 41.0, 12.0), p(60, 41.1, 12.0), p(4000, 42.0, 12.0))).map { it.size })
  @Test fun nessunaLineaPerUnSaltoImpossibile() = assertEquals(2, Traccia.tratti(listOf(p(0, 41.0, 12.0), p(60, 45.0, 9.0))).size)
  @Test fun dueCartineNonSiAnnullanoLeTessere() {
    assertEquals(listOf(3), Tessere.superflue(setOf(1, 2, 3), listOf(setOf(1), setOf(2, 9))))
    assertEquals(listOf(1, 2), Tessere.superflue(setOf(1, 2), emptyList()).sorted())
  }
  @Test fun siSceglieLaTracciaSottoIlDito() {
    val q = Quadro(Vista.di(42.0, 12.0, 6.0), 1000f, 1000f, 2f)
    fun volo(h: String, lat: Double, lista: String? = null) = VoloGiorno(h, lista = lista, tratti = listOf(listOf(listOf(lat, 10.0), listOf(lat, 14.0))))
    val r = Rotte(listOf(volo("aaaaaa", 42.0), volo("bbbbbb", 43.0, "Jet")))
    assertEquals("bbbbbb", (vicina(r, q, q.punto(43.02, 12.0)) as VoloGiorno).hex)     // a metà fra due posizioni lontane
    assertNull(vicina(r, q, q.punto(43.02, 12.0), setOf("Jet")))
    assertNull(vicina(r, q, q.punto(47.0, 12.0)))
  }
  @Test fun puntiIncompletiSaltati() = assertEquals(1, Traccia.punti(listOf(listOf(1.0, 41.0, 12.0, null, null, null, 1.0), listOf(2.0, null, 12.0))).size)
}
