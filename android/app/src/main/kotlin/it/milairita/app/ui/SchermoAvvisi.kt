package it.milairita.app.ui

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.ModalBottomSheet
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateListOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import it.milairita.app.AppIcons
import it.milairita.app.Avvisatore
import it.milairita.app.Carico
import it.milairita.app.Centro
import it.milairita.app.Pagina
import it.milairita.app.TIPI_AVVISO
import it.milairita.app.dati.ApiErrore
import it.milairita.app.dati.Avvisi
import it.milairita.app.dati.Avviso
import it.milairita.app.dati.NonLetti
import it.milairita.app.quando
import it.milairita.app.quanti
import it.milairita.app.t
import it.milairita.app.tipoAvviso
import it.milairita.app.ui.theme.Colori
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.launch

class ModelloAvvisi(val c: Centro, private val ambito: CoroutineScope) {
  var letti by mutableStateOf("unread")
  var tipo by mutableStateOf("")
  val righe = mutableStateListOf<Avviso>()
  private var pagina = 1
  var altre by mutableStateOf(false)
    private set
  val prima = Carico(ambito, c) {
    c.api.leggi<Avvisi>("avvisi", "letti" to letti, "tipo" to tipo).also { l ->
      righe.clear(); righe.addAll(l.dati.righe); pagina = 1
      c.nonLetti = l.dati.nonLetti
      // chi guarda l'elenco non vuole poi la notifica degli stessi avvisi
      if (!l.copia && letti == "unread" && tipo.isEmpty()) l.dati.righe.maxOfOrNull { it.id }?.let { if (it > c.prefs.ultimoAvviso) c.prefs.ultimoAvviso = it; Avvisatore.togli(c.app) }
    }
  }
  fun filtra(l: String = letti, tp: String = tipo) { letti = l; tipo = tp; prima.carica() }
  fun ancora() {
    if (altre || pagina >= (prima.dati?.pagine ?: 1)) return
    altre = true
    ambito.launch {
      try {
        val l = c.api.leggi<Avvisi>("avvisi", "letti" to letti, "tipo" to tipo, "pagina" to pagina + 1)
        pagina++
        val gia = righe.mapTo(HashSet()) { it.id }
        righe.addAll(l.dati.righe.filter { it.id !in gia })
      } catch (e: ApiErrore) { c.messaggio = e.message; c.guarda(e) }
      altre = false
    }
  }
  fun segna(a: Avviso, letto: Boolean, nota: String? = null) = c.fai {
    val n = c.api.scrivi<NonLetti>("avviso", "id" to a.id, "letto" to if (letto) 1 else 0, "nota" to nota)
    c.nonLetti = n.nonLetti
    val i = righe.indexOfFirst { it.id == a.id }
    if (i >= 0) righe[i] = righe[i].copy(letto = letto, nota = if (nota != null) nota.ifEmpty { null } else righe[i].nota)
  }
  fun tuttiLetti() = c.fai({ prima.carica() }) { c.nonLetti = c.api.scrivi<NonLetti>("avvisi_letti").nonLetti }
}

@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun SchermoAvvisi(c: Centro, m: ModelloAvvisi) {
  if (c.utente == null) {
    Column(Modifier.fillMaxSize()) {
      Testata(t("Avvisi"))
      Column(Modifier.padding(24.dp).verticalScroll(rememberScrollState()), Arrangement.spacedBy(14.dp)) {
        Text(t("Gli avvisi sono per chi ha un account: squawk d'emergenza, contatti rari, voli d'interesse, schemi di volo, comportamenti insoliti."), color = Colori.Testo, lineHeight = 22.sp)
        Text(t("Dopo l'accesso arrivano anche come notifiche, con il velivolo e il motivo."), color = Colori.Tenue, lineHeight = 22.sp)
        Button({ c.apri(Pagina.ACCESSO) }) { Text(t("Entra")) }
      }
    }
    return
  }
  var aperto by remember { mutableStateOf<Avviso?>(null) }
  var conferma by remember { mutableStateOf(false) }
  Ogni(60_000) { if (m.letti == "unread" && !m.altre && m.righe.size <= 50) m.prima.carica() }
  Elenco(m.prima, t("Avvisi"), t("Da leggere: %d", c.nonLetti), azioni = {
    if (c.nonLetti > 0) Icona(AppIcons.DoneAll, t("Segna tutti come letti"), { conferma = true })
  }, filtri = {
    Scelte(listOf("unread" to t("Da leggere"), "" to t("Tutti"), "read" to t("Letti")), m.letti, Modifier.padding(top = 6.dp)) { m.filtra(l = it) }
    Scelte(listOf("" to t("Ogni tipo")) + TIPI_AVVISO.filter { it != "new_request" || c.utente?.admin == true }.map { it to tipoAvviso(it).let { (i, n) -> "$i $n" } }, m.tipo) { m.filtra(tp = it) }
  }) { d ->
    if (m.righe.isEmpty()) item { Vuoto(if (m.letti == "unread") t("Niente da leggere.") else t("Nessun avviso.")) }
    items(m.righe, key = { it.id }) { a -> RigaAvviso(a) { aperto = a } }
    if (m.righe.size < d.totale && m.righe.isNotEmpty()) item(key = "ancora") { LaunchedEffect(m.righe.size) { m.ancora() }; Attesa() }
  }
  aperto?.let { a -> ModalBottomSheet({ aperto = null }, containerColor = Colori.Pannello) { Dettaglio(c, m, m.righe.firstOrNull { it.id == a.id } ?: a) { aperto = null } } }
  if (conferma) AlertDialog({ conferma = false }, confirmButton = { TextButton({ conferma = false; m.tuttiLetti() }) { Text(t("Segna letti")) } }, dismissButton = { TextButton({ conferma = false }) { Text(t("Annulla")) } },
    title = { Text(t("Segnare tutti come letti?")) }, text = { Text(t("Vale per tutti gli utenti della piattaforma: %s.", quanti(c.nonLetti, t("avviso"), t("avvisi")))) }, containerColor = Colori.Pannello2)
}

@Composable
private fun Dettaglio(c: Centro, m: ModelloAvvisi, a: Avviso, chiudi: () -> Unit) = Column(Modifier.padding(16.dp, 0.dp, 16.dp, 28.dp).verticalScroll(rememberScrollState()), Arrangement.spacedBy(10.dp)) {
  // aprirlo vuol dire averlo letto
  LaunchedEffect(a.id) { if (!a.letto) m.segna(a, true) }
  var nota by remember(a.id) { mutableStateOf(a.nota ?: "") }
  val (icona, tipo) = tipoAvviso(a.tipo)
  Row(verticalAlignment = Alignment.CenterVertically) { Pillola("$icona $tipo", if (a.tipo == "emergency_squawk") Colori.Rosso else Colori.Ambra); Text("  " + quando(a.t), color = Colori.Tenue, fontSize = 13.sp) }
  Text(a.titolo, color = Colori.Titolo, fontSize = 17.sp, lineHeight = 23.sp, fontWeight = FontWeight.SemiBold)
  a.dettaglio?.let { Text(it, color = Colori.Testo, lineHeight = 21.sp) }
  OutlinedTextField(nota, { nota = it.take(2000) }, Modifier.fillMaxWidth(), label = { Text(t("Nota")) }, supportingText = a.notaDi?.let { { Text(t("ultima modifica di %s", it)) } })
  Row(Modifier.fillMaxWidth(), Arrangement.spacedBy(8.dp)) {
    if (a.hex != null) Button({ chiudi(); c.scheda(a.hex) }) { Text(t("Scheda")) }
    OutlinedButton({ m.segna(a, false); chiudi() }) { Text(t("Da leggere")) }
    if (nota.trim() != (a.nota ?: "")) OutlinedButton({ m.segna(a, true, nota.trim()) }) { Text(t("Salva nota")) }
  }
}
