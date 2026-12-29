package it.milairita.app.ui

import android.content.Context
import android.content.Intent
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.text.KeyboardActions
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Button
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.ModalBottomSheet
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.OutlinedTextFieldDefaults
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateListOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.runtime.snapshotFlow
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalSoftwareKeyboardController
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.input.KeyboardCapitalization
import androidx.compose.ui.unit.dp
import androidx.core.content.FileProvider
import it.milairita.app.AppIcons
import it.milairita.app.Carico
import it.milairita.app.Centro
import it.milairita.app.RARITA
import it.milairita.app.bandiera
import it.milairita.app.dati.ApiErrore
import it.milairita.app.dati.PaginaContatti
import it.milairita.app.dati.Riga
import it.milairita.app.giorni
import it.milairita.app.hexDi
import it.milairita.app.nomePaese
import it.milairita.app.numero
import it.milairita.app.quando
import it.milairita.app.t
import it.milairita.app.ui.theme.Colori
import java.io.File
import java.time.Instant
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.collectLatest
import kotlinx.coroutines.flow.distinctUntilChanged
import kotlinx.coroutines.flow.drop
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext

/** I filtri della tabella: gli stessi di index.php, perché li applica la stessa funzione sul server. */
data class Filtri(
  val q: String = "", val periodo: String = "all", val tipo: String = "", val paese: String = "", val rarita: String = "", val categoria: String = "",
  val ordine: String = "ident_last_seen", val verso: String = "desc", val preferiti: Boolean = false,
) {
  fun parametri(): Array<Pair<String, Any?>> = arrayOf(
    "q" to q, "periodo" to periodo, "tipo" to tipo, "country" to paese, "rarity" to rarita, "category" to categoria, "sort" to ordine, "order" to verso, "preferiti" to if (preferiti) 1 else null,
  )
  val attivi get() = listOf(tipo, paese, rarita, categoria).count { it.isNotEmpty() } + if (preferiti) 1 else 0
}

class ModelloContatti(val c: Centro, private val ambito: CoroutineScope) {
  var testo by mutableStateOf("")
  var f by mutableStateOf(Filtri())
    private set
  val righe = mutableStateListOf<Riga>()
  val prima = Carico(ambito, c) {
    c.api.leggi<PaginaContatti>("contatti", *f.parametri()).also { righe.clear(); righe.addAll(it.dati.righe); pagina = 1 }
  }
  private var pagina = 1
  var altre by mutableStateOf(false)
    private set
  /** Righe già scritte nel CSV, o -1. */
  var esporta by mutableStateOf(-1)
    private set

  init {
    ambito.launch { snapshotFlow { testo }.drop(1).distinctUntilChanged().collectLatest { delay(350); cambia(f.copy(q = it.trim())) } }
  }
  fun cambia(n: Filtri) { if (n != f) { f = n; prima.carica() } }

  fun ancora() {
    val p = prima.dati ?: return
    if (altre || prima.inCorso || pagina >= p.pagine) return
    altre = true
    val conF = f
    ambito.launch {
      try {
        val l = c.api.leggi<PaginaContatti>("contatti", *conF.parametri(), "pagina" to pagina + 1)
        if (conF == f) {
          pagina++
          val gia = righe.mapTo(HashSet()) { chiave(it) }     // tra una pagina e l'altra può essere arrivato un volo
          righe.addAll(l.dati.righe.filter { chiave(it) !in gia })
        }
      } catch (e: ApiErrore) { c.messaggio = e.message; c.guarda(e) }
      altre = false
    }
  }

  fun csv(ctx: Context) {
    if (esporta >= 0) return
    esporta = 0
    ambito.launch {
      try {
        val file = File(File(ctx.cacheDir, "condivisi").apply { mkdirs() }, "milair-contatti.csv")
        val tutte = mutableListOf<Riga>()
        var n = 1
        do {
          val l = c.api.leggi<PaginaContatti>("contatti", *f.parametri(), "per" to 200, "pagina" to n).dati
          tutte += l.righe; esporta = tutte.size; n++
        } while (n <= l.pagine)
        withContext(Dispatchers.IO) { file.writeText(contattiCsv(tutte)) }
        condividiFile(ctx, file, "text/csv")
      } catch (e: ApiErrore) { c.messaggio = e.message; c.guarda(e) }
      esporta = -1
    }
  }
}

fun chiave(r: Riga) = "${r.hex} ${r.cs} ${r.reg}"

/** CSV con il punto e virgola, come lo apre Excel in italiano. Una cella che comincia per = + - @ sarebbe una formula: si neutralizza. */
fun contattiCsv(righe: List<Riga>): String {
  fun cella(s: String?): String {
    var v = s ?: ""
    if (v.isNotEmpty() && v[0] in "=+-@\t\r") v = "'$v"
    return if (v.any { it in ";\"\n\r" }) "\"" + v.replace("\"", "\"\"") + "\"" else v
  }
  val testa = listOf("hex", "nominativo", "marche", "modello", "paese", "operatore", "categoria", "rarita", "lista", "primo_utc", "ultimo_utc", "giorni", "squawk", "nota")
  return "\uFEFF" + (listOf(testa) + righe.map { r ->
    listOf(r.hex, r.cs, r.reg, r.modello, r.paese, r.operatore, r.categoria, r.rarita, r.lista, r.primo?.let { Instant.ofEpochSecond(it).toString() }, r.ultimo?.let { Instant.ofEpochSecond(it).toString() }, r.giorni.toString(), r.squawk, r.nota)
  }).joinToString("\r\n", postfix = "\r\n") { it.joinToString(";") { x -> cella(x) } }
}

fun condividiFile(ctx: Context, file: File, tipo: String, testo: String? = null) {
  val u = FileProvider.getUriForFile(ctx, ctx.packageName + ".file", file)
  val i = Intent(Intent.ACTION_SEND).setType(tipo).putExtra(Intent.EXTRA_STREAM, u).addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION)
  if (testo != null) i.putExtra(Intent.EXTRA_TEXT, testo)
  i.clipData = android.content.ClipData.newRawUri(null, u)
  ctx.startActivity(Intent.createChooser(i, null))
}

private fun ordini() = listOf("ident_last_seen" to t("Ultima volta"), "ident_first_seen" to t("Prima volta"), "total_days" to t("Giorni visti"), "rarity" to t("Rarità"), "callsign" to t("Nominativo"), "reg" to t("Marche"), "model_t" to t("Modello"), "country" to t("Paese"))

@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun SchermoContatti(c: Centro, m: ModelloContatti) {
  val ctx = LocalContext.current
  val tastiera = LocalSoftwareKeyboardController.current
  val lista = rememberLazyListState()
  var pannello by remember { mutableStateOf(false) }
  LaunchedEffect(lista) { snapshotFlow { lista.layoutInfo.visibleItemsInfo.lastOrNull()?.index to m.righe.size }.collect { (i, n) -> if (i != null && n > 0 && i >= n - 12) m.ancora() } }
  LaunchedEffect(c.cercaContatti) { c.cercaContatti?.let { m.testo = it; m.cambia(Filtri(q = it)); c.cercaContatti = null } }
  LaunchedEffect(m.f) { if (lista.firstVisibleItemIndex > 0) lista.scrollToItem(0) }

  Elenco(m.prima, t("Contatti"), m.prima.dati?.let { t("%s con questi filtri", numero(it.totale)) }, stato = lista, azioni = {
    Icona(AppIcons.Tune, t("Filtri"), { pannello = true }, if (m.f.attivi > 0) Colori.Ambra else Colori.Testo)
    MenuAzioni { voce ->
      voce(t("Aggiorna")) { m.prima.carica() }
      if (c.utente != null) voce(if (m.esporta >= 0) t("Esportazione: %d righe…", m.esporta) else t("Esporta questi contatti in CSV")) { m.csv(ctx) }
      voce(t("Togli tutti i filtri")) { m.testo = ""; m.cambia(Filtri()) }
    }
  }, filtri = {
    OutlinedTextField(
      m.testo, { m.testo = it }, Modifier.fillMaxWidth().padding(12.dp, 8.dp, 12.dp, 2.dp), placeholder = { Text(t("Nominativo, marche, hex, modello, nota"), color = Colori.Tenue) }, singleLine = true, shape = BORDO,
      keyboardOptions = KeyboardOptions(capitalization = KeyboardCapitalization.Characters, autoCorrectEnabled = false, imeAction = ImeAction.Search),
      keyboardActions = KeyboardActions(onSearch = { tastiera?.hide(); hexDi(m.testo)?.let { c.scheda(it) } }),      // un hex completo apre la scheda
      trailingIcon = { if (m.testo.isNotEmpty()) Icona(AppIcons.Close, t("Cancella"), { m.testo = "" }) },
      colors = OutlinedTextFieldDefaults.colors(unfocusedContainerColor = Colori.Pannello, focusedContainerColor = Colori.Pannello, unfocusedBorderColor = Colori.Bordo),
    )
    Scelte(listOf("all" to t("Sempre"), "today" to t("Oggi"), "week" to t("Settimana"), "month" to t("Mese"), "year" to t("Anno")), m.f.periodo) { m.cambia(m.f.copy(periodo = it)) }
    if (m.esporta >= 0) Nota(t("Esportazione: %d righe…", m.esporta), Modifier.padding(16.dp, 4.dp))
  }) { d ->
    if (m.righe.isEmpty() && !m.prima.inCorso) item { Vuoto(t("Nessun contatto con questi filtri.")) }
    items(m.righe, key = { chiave(it) }) { r -> RigaTabella(c, r) }
    if (m.altre) item(key = "altre") { Attesa() }
    if (!m.altre && m.righe.size < d.totale && m.righe.isNotEmpty()) item(key = "ancora") { TextButton({ m.ancora() }, Modifier.fillMaxWidth()) { Text(t("Altri contatti")) } }
  }
  if (pannello) ModalBottomSheet({ pannello = false }, containerColor = Colori.Pannello) { Pannello(c, m) { pannello = false } }
}

@Composable
private fun RigaTabella(c: Centro, r: Riga) = RigaVelivolo(
  r.nome, r.paese, listOf(r.reg.takeIf { it != r.nome }, r.modello, r.operatore, if (r.cs != null || r.reg != null) r.hex.uppercase() else null),
  destra = quando(r.ultimo), destraSotto = giorni(r.giorni), segno = listOfNotNull(r.segno, if (r.preferito) "★" else null).joinToString(" ").ifEmpty { null },
  pillole = if (r.lista == null && r.rarita == "Common" && !r.emergenza && !r.nuovo && r.nota == null) null else ({
    Pillole {
      if (r.emergenza) Pillola("SQUAWK ${r.squawk}", Colori.Rosso, pieno = true)
      if (r.nuovo) Pillola(t("nuovo oggi"), Colori.Verde)
      PillolaLista(c, r.lista, r.interesse); PillolaRarita(r.rarita)
      if (r.nota != null) Pillola("📝 " + r.nota.replace('\n', ' ').take(60))
    }
  }),
) { c.scheda(r.hex) }

@Composable
private fun Pannello(c: Centro, m: ModelloContatti, chiudi: () -> Unit) = Column(Modifier.fillMaxWidth().verticalScroll(rememberScrollState()).padding(bottom = 24.dp)) {
  @Composable fun nome(s: String) = Text(s, Modifier.padding(16.dp, 10.dp, 16.dp, 4.dp), color = Colori.Titolo, fontWeight = FontWeight.SemiBold)
  val f = m.f
  nome(t("Ordina per"))
  Scelte(ordini(), f.ordine) { o -> m.cambia(if (o == f.ordine) f.copy(verso = if (f.verso == "desc") "asc" else "desc") else f.copy(ordine = o, verso = if (o in setOf("ident_last_seen", "ident_first_seen", "total_days")) "desc" else "asc")) }
  Row(Modifier.padding(horizontal = 12.dp)) { Chip(if (f.verso == "desc") t("↓ decrescente") else t("↑ crescente"), false) { m.cambia(f.copy(verso = if (f.verso == "desc") "asc" else "desc")) } }
  nome(t("Chi"))
  Scelte(listOf("" to t("Tutti"), "mil" to t("Militari"), "int" to t("Liste d'interesse"), "wl" to t("Militari in watchlist")), if (f.tipo.startsWith("lista:")) "?" else f.tipo) { m.cambia(f.copy(tipo = it)) }
  if (c.liste.any { it.attiva }) Scelte(c.liste.filter { it.attiva }.map { "lista:" + it.nome to it.etichetta }, f.tipo, Modifier.padding(top = 2.dp)) { m.cambia(f.copy(tipo = if (f.tipo == it) "" else it)) }
  nome(t("Categoria"))
  Scelte(listOf("" to t("Tutte"), "aereo" to t("Aerei"), "elicottero" to t("Elicotteri"), "drone" to t("Droni")), f.categoria) { m.cambia(f.copy(categoria = it)) }
  nome(t("Rarità"))
  Scelte(listOf("" to t("Tutte")) + RARITA.map { it to it }, f.rarita) { m.cambia(f.copy(rarita = it)) }
  val paesi = m.prima.dati?.paesi.orEmpty()
  if (paesi.isNotEmpty()) {
    nome(t("Paese"))
    Scelte(listOf("" to t("Tutti")) + paesi.map { it to bandiera(it) + " " + nomePaese(it) }.sortedBy { it.second.substringAfter(' ') }, f.paese) { m.cambia(f.copy(paese = it)) }
  }
  Row(Modifier.padding(12.dp, 10.dp)) { Chip("★ " + t("Solo i preferiti"), f.preferiti) { m.cambia(f.copy(preferiti = !f.preferiti)) } }
  Button(chiudi, Modifier.fillMaxWidth().padding(16.dp, 6.dp)) { Text(m.prima.dati?.let { t("Mostra %s contatti", numero(it.totale)) } ?: t("Chiudi")) }
}
