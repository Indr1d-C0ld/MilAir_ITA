package it.milairita.app

import it.milairita.app.dati.Api
import it.milairita.app.dati.Basi
import it.milairita.app.dati.Calore
import it.milairita.app.dati.Diario
import it.milairita.app.dati.Gps
import it.milairita.app.dati.Mappa
import it.milairita.app.dati.Notam
import it.milairita.app.dati.PaginaContatti
import it.milairita.app.dati.Preferiti
import it.milairita.app.dati.Rotte
import it.milairita.app.dati.Scheda
import it.milairita.app.dati.Schemi
import it.milairita.app.dati.Statistiche
import it.milairita.app.dati.Stato
import it.milairita.app.dati.TracciaGrezza
import it.milairita.app.dati.VoceDiario
import kotlinx.serialization.descriptors.SerialDescriptor
import kotlinx.serialization.descriptors.StructureKind
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonArray
import kotlinx.serialization.json.JsonElement
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.serializer
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * I modelli dell'app contro risposte con la forma di quelle vere di api.php
 * (src/test/resources/risposte.json: identità, note e liste sono inventate).
 */
class ModelliTest {
  private val risposte = Json.parseToJsonElement(checkNotNull(javaClass.getResource("/risposte.json")).readText()).jsonObject
  private fun dati(nome: String) = risposte.getValue(nome).jsonObject.getValue("dati")
  private inline fun <reified T> leggi(nome: String, json: Json = Api.json): T = json.decodeFromJsonElement(serializer<T>(), dati(nome))

  /** Un campo del modello che il server non manda mai è un nome sbagliato: qui salta fuori. */
  @OptIn(kotlinx.serialization.ExperimentalSerializationApi::class)
  private fun ignoti(d: SerialDescriptor, x: JsonElement, piano: Boolean, su: String): List<String> = when {
    d.kind == StructureKind.LIST && x is JsonArray -> x.flatMap { ignoti(d.getElementDescriptor(0), it, piano, "$su[]") }.distinct()
    d.kind == StructureKind.CLASS && x is JsonObject -> (0 until d.elementsCount).flatMap { i ->
      val nome = d.getElementName(i).let { if (piano) it else it.replace(Regex("([A-Z])")) { m -> "_" + m.value.lowercase() } }
      if (nome !in x) listOf("$su.$nome") else ignoti(d.getElementDescriptor(i), x.getValue(nome), piano, "$su.$nome")
    }
    else -> emptyList()
  }
  private inline fun <reified T> ignoti(nome: String, piano: Boolean = false) = ignoti(serializer<T>().descriptor, dati(nome), piano, nome)

  /**
   * api.php tace nelle righe i campi vuoti o falsi (api_snello): nell'esempio possono mancare.
   * Devono però esistere davvero, e si controlla nel sorgente del server.
   */
  @Test fun nomiDeiCampi() {
    val mancanti = ignoti<Stato>("stato") + ignoti<Mappa>("mappa") + ignoti<PaginaContatti>("contatti") + ignoti<Scheda>("contatto") + ignoti<Schemi>("schemi") +
      ignoti<Notam>("notam") + ignoti<Basi>("basi") + ignoti<Gps>("gps") + ignoti<Calore>("calore") + ignoti<Diario>("diario") + ignoti<VoceDiario>("giorno") + ignoti<Rotte>("rotte") +
      ignoti<Preferiti>("preferiti") + ignoti<TracciaGrezza>("traccia") + ignoti<Statistiche>("statistiche", piano = true)
    val server = java.io.File("../..").listFiles { f -> f.name == "api.php" || f.name.endsWith("_lib.php") }!!.joinToString("\n") { it.readText() }
    // un primato ha solo il suo valore (quota, velocità, giorni): [Primato] li raccoglie tutti
    assertEquals(emptyList<String>(), mancanti.filter { !it.startsWith("statistiche.record") && ("[]" !in it || !Regex("['\"]${it.substringAfterLast('.')}['\"]\\s*(=>|\\])").containsMatchIn(server)) })
  }
  @Test fun contenuti() {
    assertEquals("LIPZ", leggi<Stato>("stato").moduli.campo?.icao)
    val s = leggi<Scheda>("contatto"); assertEquals(24, s.perOra.size); assertTrue(s.giorniVisti > 0 && s.registrazioni > 0 && s.primo != null)
    assertTrue(leggi<PaginaContatti>("contatti").let { it.totale > 0 && it.righe.isNotEmpty() })
    assertTrue(leggi<Statistiche>("statistiche", Api.jsonPiano).let { it.numEvents > 0 && it.altBins.isNotEmpty() && it.heatmapMatrix.all { r -> r.size == 24 } })
    assertTrue(leggi<VoceDiario>("giorno").sintesi!!.totals.events > 0)
    leggi<Rotte>("rotte").let { assertEquals(2, it.voli[0].tratti.size); assertEquals("PROVA01", it.voli[0].nome); assertEquals("33FF02", it.voli[1].nome); assertEquals(6.5, it.schemi[0].raggioNm, 0.0) }
    assertTrue(leggi<TracciaGrezza>("traccia").punti.all { it.size >= 3 })
  }
}
