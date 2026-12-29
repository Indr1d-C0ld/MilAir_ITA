package it.milairita.app.ui

import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.items
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.derivedStateOf
import androidx.compose.runtime.getValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import it.milairita.app.AppIcons
import it.milairita.app.Carico
import it.milairita.app.Centro
import it.milairita.app.Pagina
import it.milairita.app.RARITA
import it.milairita.app.dati.Avvisi
import it.milairita.app.dati.Contatto
import it.milairita.app.dati.Mappa
import it.milairita.app.fa
import it.milairita.app.giornoDi
import it.milairita.app.numero
import it.milairita.app.quando
import it.milairita.app.quota
import it.milairita.app.t
import it.milairita.app.tipoAvviso
import it.milairita.app.ui.theme.Colori
import it.milairita.app.velocita
import kotlinx.coroutines.CoroutineScope

class ModelloAdesso(val c: Centro, ambito: CoroutineScope) {
  val mappa = Carico(ambito, c) { c.api.leggi<Mappa>("mappa", "giorni" to 7) }
  val avvisi = Carico(ambito, c) { c.api.leggi<Avvisi>("avvisi", "letti" to "unread") }
  val inVolo by derivedStateOf { mappa.dati?.contatti?.filter { it.vivo }?.sortedByDescending { peso(it) }.orEmpty() }
  val notevoli by derivedStateOf {
    val oggi = giornoDi(System.currentTimeMillis() / 1000)
    mappa.dati?.contatti?.filter { !it.vivo && giornoDi(it.ultimo) == oggi && peso(it) > 0 }?.sortedWith(compareByDescending<Contatto> { peso(it) }.thenByDescending { it.ultimo })?.take(20).orEmpty()
  }
  fun carica() { mappa.carica(); if (c.utente != null) avvisi.carica(); c.aggiornaStato() }
  /** Prima chi conta: emergenze, liste d'interesse, rarità. */
  private fun peso(x: Contatto) = (if (emergenza(x.squawk)) 100 else 0) + (if (x.lista != null) 10 else 0) + RARITA.indexOf(x.rarita).coerceAtLeast(0).let { if (it >= 2) it * 4 else 0 }
}
fun emergenza(squawk: String?) = squawk in setOf("7500", "7600", "7700")

@Composable
fun SchermoAdesso(c: Centro, m: ModelloAdesso) {
  Ogni(60_000) { m.carica() }
  LaunchedEffect(c.utente != null) { if (c.utente != null) m.avvisi.caricaSeServe() }
  val s = c.stato
  Elenco(m.mappa, "MilAir ITA", s?.raccolta?.ultimo?.let { t("ultimo contatto registrato %s", fa(it)) }, azioni = {
    Icona(AppIcons.Search, t("Cerca"), { c.apri(Pagina.CONTATTI) })
    Icona(AppIcons.Refresh, t("Aggiorna"), { m.carica() })
  }) { _ ->
    item(key = "numeri") {
      Riquadro {
        Row(Modifier.fillMaxWidth()) {
          Numero(numero(m.inVolo.size), t("in volo adesso"), Modifier.weight(1f), if (m.inVolo.isNotEmpty()) Colori.Verde else Colori.Titolo)
          Numero(numero(s?.raccolta?.oggi ?: 0), t("velivoli oggi"), Modifier.weight(1f))
          if (c.utente != null) Numero(numero(c.nonLetti), t("avvisi da leggere"), Modifier.weight(1f), if (c.nonLetti > 0) Colori.Ambra else Colori.Titolo)
        }
      }
    }
    if (c.erroreStato != null && m.mappa.errore == null) item(key = "statoKo") { Avvertenza(c.erroreStato?.message ?: "") }
    item(key = "t1") { Titoletto(t("In volo adesso"), t("Sulla mappa")) { c.apri(Pagina.MAPPA) } }
    if (m.inVolo.isEmpty()) item(key = "v0") { Vuoto(t("Nessun velivolo seguito in questo momento.")) }
    items(m.inVolo, key = { "v" + it.hex }) { x -> RigaContatto(c, x) }
    if (m.notevoli.isNotEmpty()) {
      item(key = "t2") { Titoletto(t("Da notare oggi")) }
      items(m.notevoli, key = { "n" + it.hex }) { x -> RigaContatto(c, x) }
    }
    val a = m.avvisi.dati
    if (c.utente != null && a != null && a.righe.isNotEmpty()) {
      item(key = "t3") { Titoletto(t("Ultimi avvisi"), t("Tutti")) { c.apri(Pagina.AVVISI) } }
      items(a.righe.take(5), key = { "a${it.id}" }) { x -> RigaAvviso(x) { val h = x.hex; if (h != null) c.scheda(h) else c.apri(Pagina.AVVISI) } }
    }
  }
}

@Composable
fun Titoletto(testo: String, azione: String? = null, onClick: () -> Unit = {}) = Row(Modifier.fillMaxWidth().padding(top = 6.dp), verticalAlignment = androidx.compose.ui.Alignment.CenterVertically) {
  Text(testo, Modifier.weight(1f), color = Colori.Titolo, fontSize = 16.sp, fontWeight = FontWeight.SemiBold)
  if (azione != null) TextButton(onClick) { Text(azione) }
}

@Composable
fun RigaContatto(c: Centro, x: Contatto) = RigaVelivolo(
  x.nome, x.paese, listOf(x.reg.takeIf { it != x.nome }, x.modello, if (x.terra) t("a terra") else quota(x.ft), velocita(x.kt)),
  destra = if (x.vivo) t("in volo") else quando(x.ultimo), vivo = x.vivo,
  pillole = if (x.lista == null && x.rarita == "Common" && !emergenza(x.squawk)) null else ({
    Pillole { if (emergenza(x.squawk)) Pillola("SQUAWK ${x.squawk}", Colori.Rosso, pieno = true); PillolaLista(c, x.lista, x.interesse); PillolaRarita(x.rarita) }
  }),
) { c.scheda(x.hex) }

@Composable
fun RigaAvviso(a: it.milairita.app.dati.Avviso, onClick: () -> Unit) {
  val (icona, tipo) = tipoAvviso(a.tipo)
  RigaVelivolo(a.titolo, null, listOf(a.dettaglio), destra = quando(a.t), sigla = false, pillole = { Pillole { Pillola("$icona $tipo", if (a.tipo == "emergency_squawk") Colori.Rosso else if (a.letto) Colori.Tenue else Colori.Ambra); if (a.nota != null) Pillola("📝 " + a.nota.take(40)) } }, onClick = onClick)
}
