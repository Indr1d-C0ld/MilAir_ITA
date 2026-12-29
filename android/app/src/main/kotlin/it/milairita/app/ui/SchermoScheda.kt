package it.milairita.app.ui

import android.content.ClipData
import android.content.ClipboardManager
import android.content.Context
import android.content.Intent
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.horizontalScroll
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ExperimentalLayoutApi
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.aspectRatio
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.lazy.LazyListScope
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
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import it.milairita.app.AppIcons
import it.milairita.app.Carico
import it.milairita.app.Centro
import it.milairita.app.Fuoco
import it.milairita.app.bandiera
import it.milairita.app.dati.ApiErrore
import it.milairita.app.dati.DatiCondivisione
import it.milairita.app.dati.Foto
import it.milairita.app.dati.Letto
import it.milairita.app.dati.Scheda
import it.milairita.app.dati.Volo
import it.milairita.app.distanza
import it.milairita.app.durata
import it.milairita.app.fa
import it.milairita.app.giorni
import it.milairita.app.giornoBreve
import it.milairita.app.mappa.Cartina
import it.milairita.app.mappa.Sagome
import it.milairita.app.mappa.StatoCartina
import it.milairita.app.nomePaese
import it.milairita.app.nomeSchema
import it.milairita.app.numero
import it.milairita.app.ora
import it.milairita.app.quando
import it.milairita.app.quanti
import it.milairita.app.quota
import it.milairita.app.t
import it.milairita.app.tipoAvviso
import it.milairita.app.ui.theme.Colori
import it.milairita.app.ui.theme.Mono
import it.milairita.app.velocita
import java.io.File
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.Job
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext
import kotlinx.serialization.json.JsonElement

class ModelloScheda(val c: Centro, private val ambito: CoroutineScope, val hex: String) {
  val scheda = Carico(ambito, c) { c.api.leggi<Scheda>("contatto", "hex" to hex) }
  // la foto reale la cerca il server da un servizio di altri: può metterci secondi, la scheda non aspetta
  val foto = Carico(ambito, c) { c.api.leggi<Foto?>("foto", "hex" to hex) }
  var ore by mutableStateOf(24)
    private set
  var cs by mutableStateOf<String?>(null)
    private set
  var traccia by mutableStateOf<TracciaPronta?>(null)
    private set
  val cartina = StatoCartina()
  private var lavoro: Job? = null

  fun carica() { scheda.carica(); caricaTraccia() }
  fun periodo(o: Int) { ore = o; caricaTraccia() }
  fun nominativo(s: String?) { cs = s; caricaTraccia() }
  /** Quante posizioni ha il periodo scelto; null finché non si sa. */
  var posizioni by mutableStateOf<Int?>(null)
    private set
  fun caricaTraccia() {
    lavoro?.cancel()
    posizioni = null
    lavoro = ambito.launch {
      try {
        val (p, _) = c.api.traccia(Fuoco(hex, ore = ore, cs = cs))
        traccia = p; posizioni = p.punti.size
        cartina.inquadra(p.punti.map { it.lat to it.lon }.ifEmpty { scheda.dati?.let { s -> if (s.lat != null && s.lon != null) listOf(s.lat to s.lon) else null } ?: listOf(41.9 to 12.5) }, 9.0)
      } catch (_: ApiErrore) { traccia = TracciaPronta(emptyList(), false) }
    }
  }
  fun scrivi(risorsa: String, vararg campi: Pair<String, Any?>) = c.fai({ scheda.carica() }) { c.api.scrivi<JsonElement>(risorsa, "hex" to hex, *campi) }
}

private enum class Finestra { NOTA, SEGNO, CORREZIONE, CONDIVIDI }

@Composable
fun SchermoScheda(c: Centro, m: ModelloScheda, indietro: (() -> Unit)?) {
  val ctx = LocalContext.current
  LaunchedEffect(Unit) { if (m.traccia == null) m.caricaTraccia(); if (c.stato?.moduli?.foto != false) m.foto.caricaSeServe(3_600_000) }
  if (m.scheda.dati?.inVolo != null) Ogni(30_000) { m.carica() }
  var finestra by remember { mutableStateOf<Finestra?>(null) }
  val s = m.scheda.dati

  Elenco(m.scheda, s?.nome ?: m.hex.uppercase(), s?.let { listOfNotNull(it.modello, nomePaese(it.paese)).joinToString(" · ") }, indietro, azioni = {
    if (s != null) {
      if (c.utente != null) Icona(if (s.preferito) AppIcons.Star else AppIcons.StarOff, if (s.preferito) t("Togli dai preferiti") else t("Aggiungi ai preferiti"), { m.scrivi("preferito", "si" to if (s.preferito) 0 else 1) }, if (s.preferito) Colori.Ambra else Colori.Testo)
      Icona(AppIcons.Share, t("Condividi"), { finestra = Finestra.CONDIVIDI })
      MenuAzioni { voce ->
        voce(t("Aggiorna")) { m.carica() }
        if (c.utente != null) {
          voce(t("Nota…")) { finestra = Finestra.NOTA }
          voce(t("Contrassegno…")) { finestra = Finestra.SEGNO }
          voce(t("Correggi marche e modello…")) { finestra = Finestra.CORREZIONE }
        }
        voce("adsb.fi") { apriWeb(ctx, "https://globe.adsb.fi/?icao=${m.hex}") }
        s.cs?.let { voce("Flightradar24") { apriWeb(ctx, "https://www.flightradar24.com/" + java.net.URLEncoder.encode(it, "UTF-8")) } }
        s.reg?.let { voce("JetPhotos") { apriWeb(ctx, "https://www.jetphotos.com/photo/keyword/" + java.net.URLEncoder.encode(it, "UTF-8")) } }
        if (s.pagina.isNotEmpty()) voce(t("Pagina sul sito")) { apriWeb(ctx, s.pagina) }
      }
    }
  }) { d -> contenutoScheda(c, m, d) }

  if (s != null) when (finestra) {
    Finestra.NOTA -> FinestraNota(s.nota ?: "", { finestra = null }) { m.scrivi("nota", "nota" to it) }
    Finestra.SEGNO -> FinestraSegno(s.segno, { finestra = null }) { m.scrivi("segno", "emoji" to it) }
    Finestra.CORREZIONE -> FinestraCorrezione(s, { finestra = null }, { reg, cs, mod -> m.scrivi("correzione", "reg" to reg, "cs" to cs, "modello" to mod) }) { m.scrivi("correzione", "togli" to 1) }
    Finestra.CONDIVIDI -> FoglioCondividi(c, m, s) { finestra = null }
    null -> {}
  }
}

private fun LazyListScope.contenutoScheda(c: Centro, m: ModelloScheda, s: Scheda) {
  s.emergenza?.let { e -> item(key = "emergenza") { Avvertenza("🚨 Squawk ${s.squawk}: $e") } }
  item(key = "testa") { Testa(c, m, s) }
  if (s.nota != null || s.noteAuto.isNotEmpty()) item(key = "note") {
    Riquadro(t("Note")) {
      s.nota?.let { Text(it, color = Colori.Testo, lineHeight = 21.sp) }
      s.noteAuto.forEach { Nota("⚙ $it", Modifier.padding(top = 4.dp)) }
    }
  }
  item(key = "traccia") { DoveHaVolato(c, m, s) }
  item(key = "numeri") {
    Riquadro(t("In numeri")) {
      Numeri(t("giorni visto") to numero(s.giorniVisti), t("di fila, al massimo") to numero(s.giorniDiFila), t("registrazioni") to numero(s.registrazioni), t("quota massima") to quota(s.ftMax), t("velocità massima") to velocita(s.ktMax), t("attivo negli ultimi 90 g") to giorni(s.giorniAttivi90))
      Nota(t("Prima volta %s, ultima %s.", quando(s.primo), quando(s.ultimo)))
    }
  }
  if (s.watchlist.isNotEmpty()) item(key = "watchlist") {
    val ctx = LocalContext.current
    Riquadro(t("Nella watchlist")) {
      s.listaPerche?.let { Nota(it) }
      s.watchlist.forEach { w ->
        Column(Modifier.fillMaxWidth().then(if (w.link != null) Modifier.clickable { apriWeb(ctx, w.link) } else Modifier).padding(vertical = 5.dp)) {
          Text(listOfNotNull(w.gruppo, w.operatore, w.tipo).joinToString(" · "), color = if (w.link != null) Colori.Ciano else Colori.Testo, fontSize = 14.sp)
          if (w.note != null || w.daVerificare) Nota(listOfNotNull(if (w.daVerificare) t("attribuzione da verificare") else null, w.note).joinToString(" — "))
        }
      }
    }
  }
  if (s.perGiorno.isNotEmpty()) item(key = "attivita") {
    Riquadro(t("Attività")) {
      val g = remember(s) { s.perGiorno.toList() }
      Nota(t("Contatti al giorno, ultimi 90 giorni"))
      Colonne(g.map { it.second }, { giornoBreve(g[it].first) }, 15, t("Contatti al giorno"))
      if (s.perOra.size == 24) {
        Nota(t("Contatti per ora italiana, da sempre"), Modifier.padding(top = 12.dp))
        Colonne(s.perOra, { "%02d".format(it) }, 3, t("Contatti per ora"))
      }
    }
  }
  if (s.voli.isNotEmpty()) item(key = "voli") {
    Riquadro(t("Voli") + " · " + numero(s.voliTotali)) { s.voli.forEach { v -> RigaVolo(v) { c.suMappa(Fuoco(m.hex, s.nome, da = v.inizio - 60, a = v.fine + 60, ore = 0, cs = m.cs)) } } }
  }
  if (s.schemi.isNotEmpty()) item(key = "schemi") {
    Riquadro(t("Schemi di volo")) {
      s.schemi.forEach { x -> RigaDato(nomeSchema(x.tipo) + (x.zona?.let { " «$it»" } ?: "") + (x.minuti?.let { " · ${it.toInt()} min" } ?: "") + (x.raggioNm?.let { " · " + distanza(it) } ?: ""), quando(x.t)) { if (x.lat != null) c.suMappa(Fuoco(lat = x.lat, lon = x.lon, raggioNm = x.raggioNm ?: 5.0)) } }
    }
  }
  if (s.avvisi.isNotEmpty()) item(key = "avvisi") { Riquadro(t("Avvisi")) { s.avvisi.forEach { a -> RigaDato(tipoAvviso(a.tipo).let { (i, n) -> "$i $n" }, quando(a.t)) } } }
  if (s.anomalie.isNotEmpty()) item(key = "anomalie") {
    Riquadro(t("Comportamenti insoliti")) { s.anomalie.forEach { a -> Column(Modifier.padding(vertical = 4.dp)) { RigaDato(a.nome, quando(a.t)); Nota(a.motivo) } } }
  }
  if (s.identita.size > 1) item(key = "identita") {
    Riquadro(t("Identità usate")) { s.identita.forEach { i -> RigaDato(listOfNotNull(i.cs ?: t("senza nominativo"), i.reg, i.modello).joinToString(" · "), quando(i.ultimo)) } }
  }
  if (s.ultime.isNotEmpty()) item(key = "ultime") {
    Riquadro(t("Ultime registrazioni")) {
      s.ultime.forEach { r -> RigaDato(listOfNotNull(r.cs ?: "—", if (r.terra) t("a terra") else quota(r.ft), velocita(r.kt), r.squawk).joinToString(" · "), quando(r.t)) }
    }
  }
}

@OptIn(ExperimentalLayoutApi::class)
@Composable
private fun Testa(c: Centro, m: ModelloScheda, s: Scheda) = Riquadro {
  val ctx = LocalContext.current
  val f = m.foto.dati
  val modello = s.immagini.firstOrNull()
  if (f?.thumbLarge != null || f?.thumb != null) {
    FotoWeb(f.thumbLarge ?: f.thumb, t("Foto di %s", s.nome), Modifier.fillMaxWidth().heightIn(max = 280.dp).aspectRatio(1.5f).clip(BORDO).clickable { f.link?.let { apriWeb(ctx, it) } }, 700.dp, ContentScale.Crop)
    // la foto è del fotografo: nome e link sempre, e nessuna copia nostra
    Text("© ${f.fotografo ?: ""} · ${f.fonte ?: "planespotters.net"} ↗", Modifier.fillMaxWidth().clickable { f.link?.let { apriWeb(ctx, it) } }.padding(vertical = 6.dp), color = Colori.Ciano, fontSize = 12.sp)
  } else if (modello != null) {
    FotoWeb(modello.url, modello.nome, Modifier.fillMaxWidth().height(if (modello.url.startsWith("photos")) 190.dp else 90.dp).clip(BORDO), 700.dp)
    // le immagini di riferimento hanno la loro fonte, come sul sito (scheda.php)
    val fonte = if (modello.url.startsWith("silhouettes")) "flightdb.net" else "doc8643.com"
    Text("${modello.nome} · © $fonte ↗", Modifier.fillMaxWidth().clickable { apriWeb(ctx, "https://$fonte/") }.padding(top = 6.dp), color = Colori.Ciano, fontSize = 12.sp)
    Nota(t("Immagine di riferimento per il modello %s, non di questo esemplare.", s.modello ?: "?"), Modifier.padding(bottom = 6.dp))
  }
  Row(verticalAlignment = Alignment.CenterVertically) {
    Text(bandiera(s.paese), Modifier.padding(end = 10.dp), fontSize = 26.sp)
    Column(Modifier.weight(1f)) {
      Text(listOfNotNull(s.segno, s.nome).joinToString(" "), color = Colori.Titolo, fontFamily = Mono, fontSize = 20.sp, fontWeight = FontWeight.Bold)
      Text(listOfNotNull(s.reg?.takeIf { it != s.nome }, s.modello, s.hex.uppercase()).joinToString(" · "), Modifier.clickable { copia(ctx, s.hex.uppercase()); c.messaggio = t("Hex copiato") }, color = Colori.Tenue, fontSize = 14.sp)
    }
    if (s.logo != null) FotoWeb(s.logo, s.operatore, Modifier.size(84.dp, 22.dp), 170.dp)
  }
  Pillole {
    s.inVolo?.let { Pillola(listOfNotNull(t("in volo"), quota(it.ft), velocita(it.kt)).joinToString(" · "), Colori.Verde) } ?: Pillola(t("visto %s", fa(s.ultimo)))
    PillolaLista(c, s.lista, s.interesse)
    Pillola(s.rarita, Colori.rarita(s.rarita))
    s.squawk?.let { Pillola("squawk $it", if (s.emergenza != null) Colori.Rosso else Colori.Tenue) }
    if (s.corretto) Pillola("✎ " + t("corretto a mano"))
  }
  s.operatore?.let { o -> RigaDato(t("Operatore"), o) { c.cerca(o) }; s.operatoreOrigine?.takeIf { it.isNotBlank() }?.let { Nota(it) } }
  s.modello?.let { x -> RigaDato(t("Modello"), x) { c.cerca(x) } }
  Nota(s.raritaSpiegazione, Modifier.padding(top = 4.dp))
  if (s.condiviso) Nota(t("Indirizzo condiviso: lo usano velivoli diversi, distinguibili solo dal nominativo."), Modifier.padding(top = 4.dp))
}

@Composable
private fun DoveHaVolato(c: Centro, m: ModelloScheda, s: Scheda) = Riquadro(t("Dove ha volato"), azione = { TextButton({ c.suMappa(Fuoco(m.hex, s.nome, ore = m.ore, cs = m.cs)) }) { Text(t("Apri la mappa")) } }) {
  if (s.condiviso) Scelte(listOf<Pair<String?, String>>(null to t("Tutti")) + s.identita.mapNotNull { it.cs }.distinct().take(20).map { it to it }, m.cs, rientro = 0) { m.nominativo(it) }
  Scelte(listOf(24 to t("24 ore"), 168 to t("7 giorni"), 720 to t("30 giorni"), 8760 to t("1 anno"), 0 to t("Sempre")), m.ore, rientro = 0) { m.periodo(it) }
  val tr = m.traccia
  Cartina(m.cartina, t("Posizioni di %s nel periodo", s.nome), Modifier.fillMaxWidth().height(230.dp).padding(top = 8.dp).clip(BORDO), ferma = true, tocco = { _, _ -> c.suMappa(Fuoco(m.hex, s.nome, ore = m.ore, cs = m.cs)) }) { q ->
    if (tr != null) traccia(tr, q)
    val p = s.inVolo?.takeIf { it.lat != null && it.lon != null && !s.condiviso }
    if (p != null) with(Sagome) { velivolo(q.punto(p.lat!!, p.lon!!), p.prua, Colori.Ambra, null, 28.dp.toPx()) }
    else tr?.punti?.lastOrNull()?.takeIf { !tr.soloPunti }?.let { u -> with(Sagome) { velivolo(q.punto(u.lat, u.lon), u.prua, Colori.Ambra, null, 24.dp.toPx()) } }
  }
  if (tr != null) Row(Modifier.padding(top = 6.dp), verticalAlignment = Alignment.CenterVertically) {
    Nota(if (tr.punti.isEmpty()) t("Nessuna posizione nel periodo.") else quanti(tr.punti.size, t("posizione"), t("posizioni")) + if (tr.soloPunti) " · " + t("senza linea: sono velivoli diversi") else "", Modifier.weight(1f))
    if (!tr.soloPunti && tr.punti.isNotEmpty()) LegendaQuota()
  }
}

@Composable
private fun LegendaQuota() = Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(4.dp)) {
  Nota("0"); listOf(0.0, 13000.0, 27000.0, 40000.0).forEach { Box(Modifier.size(12.dp, 5.dp).background(Colori.quota(it))) }; Nota(quota(40000.0) ?: "")
}

@Composable
fun RigaVolo(v: Volo, onClick: () -> Unit) = Column(Modifier.fillMaxWidth().clickable(onClick = onClick).padding(vertical = 6.dp)) {
  @Composable fun nome(a: it.milairita.app.dati.Aeroporto?, certo: Boolean) = if (a == null) "?" else (if (certo) "" else "≈ ") + a.nome.ifEmpty { a.icao }
  Row { Text(nome(v.da, v.daCerto) + "  →  " + nome(v.a, v.aCerto), Modifier.weight(1f), color = Colori.Ciano, fontSize = 14.sp); Text(quando(v.inizio), color = Colori.Tenue, fontSize = 13.sp) }
  Nota(listOfNotNull("${ora(v.inizio)}–${ora(v.fine)}", durata(v.fine - v.inizio), quanti(v.punti, t("posizione"), t("posizioni")), v.nostriMin?.let { t("%d min dalla nostra stazione", it) }).joinToString(" · "))
}

fun copia(ctx: Context, testo: String) = ctx.getSystemService(ClipboardManager::class.java).setPrimaryClip(ClipData.newPlainText("MilAir", testo))

// --- Finestre dell'analista ---

@Composable
private fun FinestraNota(prima: String, chiudi: () -> Unit, salva: (String) -> Unit) {
  var v by remember { mutableStateOf(prima) }
  AlertDialog(chiudi, containerColor = Colori.Pannello2, title = { Text(t("Nota")) }, text = {
    Column { OutlinedTextField(v, { v = it.take(4000) }, Modifier.fillMaxWidth(), minLines = 4, maxLines = 10); Nota(t("Le note si vedono anche sul sito, nella scheda del contatto."), Modifier.padding(top = 6.dp)) }
  }, confirmButton = { TextButton({ salva(v.trim()); chiudi() }) { Text(t("Salva")) } }, dismissButton = { TextButton(chiudi) { Text(t("Annulla")) } })
}

/** Gli stessi contrassegni del sito (analista_lib.php): il server ne accetta solo questi. */
val CONTRASSEGNI = listOf("🔴", "🟠", "🟡", "🟢", "🔵", "🟣", "⚫", "⚪", "⭐", "💡", "🔥", "❄️", "🚨", "❓", "🚁", "✈️", "🛩️", "🚀", "🛰️", "🌍", "🌎", "🌏", "🔔", "📌", "📎", "🗂️", "🏁", "🚩")

@OptIn(ExperimentalLayoutApi::class)
@Composable
private fun FinestraSegno(prima: String?, chiudi: () -> Unit, salva: (String) -> Unit) =
  AlertDialog(chiudi, containerColor = Colori.Pannello2, title = { Text(t("Contrassegno")) }, text = {
    Column {
      FlowRow { CONTRASSEGNI.forEach { e -> Box(Modifier.size(46.dp).clip(BORDO).then(if (e == prima) Modifier.border(2.dp, Colori.Ambra, BORDO) else Modifier).clickable { salva(e); chiudi() }, Alignment.Center) { Text(e, fontSize = 22.sp) } } }
      Nota(t("❓ vuol dire «da tenere d'occhio»: a ogni nuovo contatto parte un avviso."), Modifier.padding(top = 8.dp))
    }
  }, confirmButton = { if (prima != null) TextButton({ salva(""); chiudi() }) { Text(t("Togli")) } }, dismissButton = { TextButton(chiudi) { Text(t("Annulla")) } })

@Composable
private fun FinestraCorrezione(s: Scheda, chiudi: () -> Unit, salva: (String, String, String) -> Unit, togli: () -> Unit) {
  var reg by remember { mutableStateOf(s.reg ?: "") }
  var cs by remember { mutableStateOf("") }
  var mod by remember { mutableStateOf(s.modello ?: "") }
  AlertDialog(chiudi, containerColor = Colori.Pannello2, title = { Text(t("Correggi")) }, text = {
    Column(Modifier.verticalScroll(rememberScrollState()), Arrangement.spacedBy(8.dp)) {
      Nota(t("Vale in tutta la piattaforma al posto di quello che trasmette il velivolo. I dati ricevuti restano in archivio."))
      OutlinedTextField(reg, { reg = it.uppercase() }, label = { Text(t("Marche")) }, singleLine = true)
      OutlinedTextField(mod, { mod = it.uppercase() }, label = { Text(t("Modello (sigla ICAO)")) }, singleLine = true)
      OutlinedTextField(cs, { cs = it.uppercase() }, label = { Text(t("Nominativo, se non lo trasmette")) }, singleLine = true)
    }
  }, confirmButton = { TextButton({ salva(reg.trim(), cs.trim(), mod.trim()); chiudi() }) { Text(t("Salva")) } },
    dismissButton = { Row { if (s.corretto) TextButton({ togli(); chiudi() }) { Text(t("Togli la correzione")) }; TextButton(chiudi) { Text(t("Annulla")) } } })
}

/** Condividere: testo, link e immagine li prepara il server, qui si sceglie il periodo e si manda. */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
private fun FoglioCondividi(c: Centro, m: ModelloScheda, s: Scheda, chiudi: () -> Unit) {
  val ctx = LocalContext.current
  val ambito = androidx.compose.runtime.rememberCoroutineScope()
  val dati = remember { Carico(ambito, c) { Letto(c.api.condivisione(m.hex, m.cs), System.currentTimeMillis()) } }
  val giorni = (m.ore / 24).toString()          // lo stesso periodo di «Dove ha volato»
  var attesa by remember { mutableStateOf(false) }
  LaunchedEffect(Unit) { dati.carica() }
  ModalBottomSheet(chiudi, containerColor = Colori.Pannello) {
    Column(Modifier.padding(16.dp, 0.dp, 16.dp, 28.dp).verticalScroll(rememberScrollState()), Arrangement.spacedBy(10.dp)) {
      Text(t("Condividi %s", s.nome), color = Colori.Titolo, fontSize = 18.sp, fontWeight = FontWeight.SemiBold)
      dati.errore?.let { Avvertenza(it.message ?: "", t("Riprova")) { dati.carica() } }
      val d = dati.dati
      if (d == null) { if (dati.errore == null) Attesa(); return@Column }
      Row(Modifier.horizontalScroll(rememberScrollState()), Arrangement.spacedBy(6.dp)) { d.periodo.forEach { (g, n) -> Chip(n, g == giorni) { m.periodo((g.toIntOrNull() ?: 1) * 24) } } }
      FotoWeb(d.img[giorni], t("Immagine da condividere"), Modifier.fillMaxWidth().aspectRatio(1200f / 630f).clip(BORDO), 700.dp, seManca = { Nota(t("L'immagine non è disponibile adesso.")) })
      val testo = testoCondiviso(d, giorni, m.posizioni)
      Text(testo, Modifier.fillMaxWidth().clip(BORDO).background(Colori.Fondo).padding(10.dp), color = Colori.Testo, fontSize = 13.sp, lineHeight = 18.sp)
      Row(Modifier.horizontalScroll(rememberScrollState()), Arrangement.spacedBy(8.dp)) {
        Button({
          attesa = true
          ambito.launch {
            val b = d.img[giorni]?.let { c.app.immagini.scarica(it) }
            attesa = false
            if (b != null) {
              val f = withContext(Dispatchers.IO) { File(File(ctx.cacheDir, "condivisi").apply { mkdirs() }, d.nome.replace(Regex("[^A-Za-z0-9_-]"), "_").take(60) + ".png").apply { writeBytes(b) } }
              condividiFile(ctx, f, "image/png", testo)
            } else mandaTesto(ctx, testo)
          }
        }, enabled = !attesa) { Text(if (attesa) t("Preparo…") else t("Condividi…")) }
        OutlinedButton({ copia(ctx, testo); c.messaggio = t("Testo copiato"); chiudi() }) { Text(t("Copia testo")) }
        OutlinedButton({ copia(ctx, d.link[giorni].orEmpty()); c.messaggio = t("Link copiato"); chiudi() }) { Text(t("Copia link")) }
      }
    }
  }
}
fun mandaTesto(ctx: Context, testo: String) = ctx.startActivity(Intent.createChooser(Intent(Intent.ACTION_SEND).setType("text/plain").putExtra(Intent.EXTRA_TEXT, testo), null))

/** Il testo del server ha due segnaposto: il link e il numero di posizioni, che dipende dal periodo. */
fun testoCondiviso(d: DatiCondivisione, giorni: String, posizioni: Int?): String {
  val testo = d.testo[giorni].orEmpty().replace("%LINK%", d.link[giorni].orEmpty())
  // finché non si sanno, o se non ce ne sono, si fa a meno di quella riga
  return if (posizioni != null && posizioni > 0) testo.replace("%POS%", numero(posizioni)) else testo.lines().filterNot { "%POS%" in it }.joinToString("\n")
}
