package it.milairita.app

import it.milairita.app.dati.Avviso
import it.milairita.app.dati.AvvisiNuovi
import it.milairita.app.dati.DatiCondivisione
import it.milairita.app.dati.Prefs
import it.milairita.app.dati.Riga
import it.milairita.app.ui.contattiCsv
import it.milairita.app.ui.marcato
import it.milairita.app.ui.testoCondiviso
import java.io.File
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

class IndirizzoTest {
  private fun n(s: String) = Prefs.normalizeBaseUrl(s)
  @Test fun aggiungeHttpsEBarra() { assertEquals("https://casa.it/milair/", n("casa.it/milair")); assertEquals("https://casa.it/", n(" casa.it ")) }
  @Test fun toglieLaPagina() { assertEquals("https://casa.it/milair/", n("https://casa.it/milair/index.php?today=1#x")); assertEquals("https://casa.it/milair/", n("https://casa.it/milair/condividi.php/it/30/33ffea")) }
  @Test fun vuotoRestaVuoto() = assertEquals("", n("  "))
  @Test fun nonToccaLoSchema() = assertEquals("http://10.0.2.2:18099/", n("http://10.0.2.2:18099"))
}

class AvvisiTest {
  private fun a(id: Int, tipo: String = "interest", letto: Boolean = false) = Avviso(id, tipo = tipo, letto = letto)
  @Test fun alPrimoGiroNonSuona() = assertEquals(emptyList<Avviso>() to 9, Avvisatore.scegli(-1, AvvisiNuovi(9, 5, 2, listOf(a(8), a(9))), emptySet()))
  @Test fun soloINuoviInOrdine() = assertEquals(listOf(8, 9), Avvisatore.scegli(7, AvvisiNuovi(9, 5, 2, listOf(a(9), a(8), a(7))), emptySet()).first.map { it.id })
  /** Il difetto della 1.8: due nuovi e tre letti dal sito facevano scendere il conto, e non suonava nulla. */
  @Test fun suonaAncheSeINonLettiCalano() = assertEquals(2, Avvisatore.scegli(7, AvvisiNuovi(9, 1, 2, listOf(a(9), a(8))), emptySet()).first.size)
  @Test fun rispettaITipiMutiELetti() = assertEquals(listOf(10), Avvisatore.scegli(7, AvvisiNuovi(10, 3, 3, listOf(a(8, "pattern_dubbio"), a(9, letto = true), a(10))), setOf("pattern_dubbio")).first.map { it.id })
  @Test fun archivioRipristinato() = assertEquals(emptyList<Avviso>() to 3, Avvisatore.scegli(700, AvvisiNuovi(3, 1, 1, listOf(a(3))), emptySet()))
}

class DestinazioniTest {
  @Test fun andataERitorno() { val d = Dest(Pagina.SCHEDA, "33ffea"); assertEquals(d, Dest.leggi(d.toString())) }
  @Test fun daFuoriSoloLettureInnocue() {
    assertEquals(Dest(Pagina.SCHEDA, "33ffea"), Dest.esterna("SCHEDA|33ffea"))
    for (s in listOf("IMPOSTAZIONI|", "DISPOSITIVI|", "ACCESSO|", "SCHEDA|../logout", "GIORNO|ieri", "MAPPA|x", "boh")) assertNull(s, Dest.esterna(s))
  }
}

class TestiTest {
  @Test fun bandiere() { assertEquals("🇮🇹", bandiera("IT")); assertEquals("🏳️", bandiera("ZZ")); assertEquals("🏳️", bandiera(null)) }
  @Test fun quandoSecondoIlGiornoItaliano() {
    Lingua.applica("it")
    val adesso = 1798560000L                                  // 29/12/2026 17:00 in Italia
    assertEquals("16:00", quando(adesso - 3600, adesso)); assertEquals("ieri 17:00", quando(adesso - 86400, adesso)); assertEquals("—", quando(null, adesso))
    assertEquals("3 h fa", fa(adesso - 3 * 3600 - 5, adesso))
  }
  @Test fun durate() { assertEquals("45 min", durata(45 * 60)); assertEquals("2 h 05", durata(125 * 60)) }
  @Test fun hex() { assertEquals("33ffea", hexDi(" 33FFEA ")); assertNull(hexDi("33ffe")); assertNull(hexDi("33ffeg")) }
  @Test fun notam() = assertEquals("RWY 12\nchiusa & <x", senzaTag("RWY 12<br>chiusa &amp; &lt;x<b></b>"))
  @Test fun markdown() = assertEquals("Titolo\nun volo raro\n• voce", marcato("## Titolo\nun **volo** raro\n- voce").text)
}

class CsvTest {
  @Test fun celleSicure() {
    val s = contattiCsv(listOf(Riga("33ffea", cs = "=1+1", nota = "a;\"b\"\nc")))
    assertTrue(s, "33ffea;'=1+1;" in s); assertTrue(s, "\"a;\"\"b\"\"\nc\"" in s); assertTrue(s.startsWith("\uFEFFhex;"))
  }
}

class CondivisioneTest {
  private val d = DatiCondivisione(link = mapOf("7" to "https://x/7"), testo = mapOf("7" to "A\nPosizioni: %POS%\n%LINK%"))
  @Test fun conLePosizioni() = assertEquals("A\nPosizioni: 12\nhttps://x/7", testoCondiviso(d, "7", 12))
  @Test fun senza() = assertEquals("A\nhttps://x/7", testoCondiviso(d, "7", null))
}

/** Ogni frase dentro t("…") ha la sua versione inglese, con gli stessi segnaposto; e nessuna avanza. */
class LinguaTest {
  private val frasi = File("src/main/kotlin").walk().filter { it.extension == "kt" && it.name !in setOf("Lingua.kt", "Inglese.kt") }
    .flatMap { f -> Regex("""(?<![A-Za-z0-9_.])t\("((?:[^"\\]|\\.)*)"""").findAll(f.readText()).map { it.groupValues[1].replace("\\\"", "\"") } }.toSet()
  private val segnaposto = Regex("%[sd]")
  @Test fun complete() = assertEquals(emptyList<String>(), frasi.filter { it !in INGLESE })
  @Test fun nessunaInPiu() = assertEquals(emptyList<String>(), INGLESE.keys.filter { it !in frasi })
  @Test fun stessiSegnaposto() = assertEquals(emptyList<String>(), INGLESE.filter { (a, b) -> segnaposto.findAll(a).map { it.value }.toList() != segnaposto.findAll(b).map { it.value }.toList() }.keys.toList())
}
