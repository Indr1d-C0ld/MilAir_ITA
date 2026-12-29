package it.milairita.app.ui

import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ExperimentalLayoutApi
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.selection.toggleable
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Button
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.ModalBottomSheet
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Switch
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.derivedStateOf
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.Path
import androidx.compose.ui.graphics.PathEffect
import androidx.compose.ui.graphics.StrokeCap
import androidx.compose.ui.graphics.drawscope.DrawScope
import androidx.compose.ui.graphics.drawscope.Stroke
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.text.TextMeasurer
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.drawText
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.rememberTextMeasurer
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import it.milairita.app.AppIcons
import it.milairita.app.Carico
import it.milairita.app.Centro
import it.milairita.app.Fuoco
import it.milairita.app.RARITA
import it.milairita.app.bandiera
import it.milairita.app.dati.ApiErrore
import it.milairita.app.dati.AreaNotam
import it.milairita.app.dati.Basi
import it.milairita.app.dati.Calore
import it.milairita.app.dati.Contatto
import it.milairita.app.dati.Gps
import it.milairita.app.dati.Mappa
import it.milairita.app.dati.Notam
import it.milairita.app.dati.Schemi
import it.milairita.app.dati.TracciaGrezza
import it.milairita.app.dati.Vivi
import it.milairita.app.distanza
import it.milairita.app.fa
import it.milairita.app.mappa.Cartina
import it.milairita.app.mappa.Punto
import it.milairita.app.mappa.Quadro
import it.milairita.app.mappa.Sagome
import it.milairita.app.mappa.StatoCartina
import it.milairita.app.mappa.Traccia
import it.milairita.app.mappa.Vista
import it.milairita.app.nomeSchema
import it.milairita.app.nomePaese
import it.milairita.app.numero
import it.milairita.app.ora
import it.milairita.app.quando
import it.milairita.app.quota
import it.milairita.app.senzaTag
import it.milairita.app.t
import it.milairita.app.ui.theme.Colori
import it.milairita.app.ui.theme.Mono
import it.milairita.app.velocita
import kotlin.math.hypot
import kotlin.math.sqrt
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Job
import kotlinx.coroutines.launch

/** Una traccia pronta da disegnare; [soloPunti] per gli indirizzi condivisi, dove una linea unirebbe velivoli diversi. */
class TracciaPronta(val punti: List<Punto>, val soloPunti: Boolean) {
  val tratti = if (soloPunti) emptyList() else Traccia.tratti(punti)
}

class ModelloMappa(val c: Centro, private val ambito: CoroutineScope) {
  var giorni by mutableStateOf(c.prefs.mappaGiorni)
  var chi by mutableStateOf("tutti")
  var strati by mutableStateOf(c.prefs.mappaStrati)
  val stato = StatoCartina(Vista.leggi(c.prefs.mappaVista) ?: Vista.ITALIA)

  val mappa = Carico(ambito, c) { c.api.leggi<Mappa>("mappa", "giorni" to giorni) }
  val schemi = Carico(ambito, c) { c.api.leggi<Schemi>("schemi", "giorni" to 7) }
  val notam = Carico(ambito, c) { c.api.leggi<Notam>("notam") }
  val basi = Carico(ambito, c) { c.api.leggi<Basi>("basi", "giorni" to 30) }
  val gps = Carico(ambito, c) { c.api.leggi<Gps>("gps", "giorni" to 7) }
  val calore = Carico(ambito, c) { c.api.leggi<Calore>("calore", "giorni" to giorni.coerceAtLeast(0)) }

  /** I voli in corso con la posizione dell'ultimo giro, chiesta a parte perché pesa pochissimo. */
  private var vivi by mutableStateOf<Vivi?>(null)
  val contatti by derivedStateOf {
    val pos = vivi?.takeIf { it.ora >= (mappa.dati?.ora ?: 0) }?.pos
    mappa.dati?.contatti.orEmpty().map { x ->
      val p = pos?.get(x.hex)
      if (p != null && p.size >= 6 && p[1] != null && p[2] != null) x.copy(lat = p[1]!!, lon = p[2]!!, ft = p[3], kt = p[4], prua = p[5] ?: x.prua, vivo = true, terra = false, ultimo = p[0]?.toLong() ?: x.ultimo) else x
    }.filter {
      when (chi) { "volo" -> it.vivo; "mil" -> !it.interesse; "int" -> it.lista != null; "rari" -> RARITA.indexOf(it.rarita) >= 2; else -> true }
    }.sortedWith(compareBy({ it.vivo }, { it.lista != null }, { it.ultimo })).map { inFondo(it) }      // chi conta si disegna per ultimo, sopra gli altri
  }

  var scelto by mutableStateOf<String?>(null)
  var area by mutableStateOf<AreaNotam?>(null)
  var traccia by mutableStateOf<TracciaPronta?>(null)
  var tracciaDi by mutableStateOf<Fuoco?>(null)
  var ore by mutableStateOf(24)
  private var lavoroTraccia: Job? = null

  /** Chi è scelto, dov'è arrivata la sua traccia: l'archivio registra un contatto ogni tanto, la traccia continua. */
  private fun inFondo(x: Contatto): Contatto {
    val u = traccia?.takeIf { x.hex == scelto && !x.vivo && !it.soloPunti && tracciaDi?.da == 0L }?.punti?.lastOrNull() ?: return x
    return if (u.t <= x.ultimo) x else x.copy(lat = u.lat, lon = u.lon, ft = u.ft ?: x.ft, kt = u.kt ?: x.kt, prua = u.prua ?: x.prua, ultimo = u.t)
  }
  val velivolo get() = scelto?.let { h -> contatti.firstOrNull { it.hex == h } ?: mappa.dati?.contatti?.firstOrNull { it.hex == h }?.let { inFondo(it) } }

  fun periodo(g: Int) { giorni = g; c.prefs.mappaGiorni = g; mappa.carica(); if ("calore" in strati) calore.carica() }
  fun strato(s: String, si: Boolean) { strati = if (si) strati + s else strati - s; c.prefs.mappaStrati = strati; caricaStrati() }
  fun caricaStrati() {
    val di = mapOf("schemi" to schemi, "notam" to notam, "basi" to basi, "gps" to gps, "calore" to calore)
    strati.forEach { di[it]?.caricaSeServe(300_000) }
  }
  fun aggiorna() {
    if (mappa.dati == null || System.currentTimeMillis() - mappa.istante > 120_000) { mappa.carica(); return }
    ambito.launch { try { c.api.leggi<Vivi>("vivi").let { if (!it.copia) vivi = it.dati } } catch (_: ApiErrore) { } }
    if (tracciaDi != null && velivolo?.vivo == true) caricaTraccia(inquadra = false)
  }

  fun scegli(x: Contatto) {
    scelto = x.hex; area = null
    tracciaDi = Fuoco(x.hex, x.nome, x.cs, ore)
    caricaTraccia(inquadra = false)
  }
  fun lascia() { scelto = null; area = null; tracciaDi = null; traccia = null; lavoroTraccia?.cancel() }
  fun oreTraccia(n: Int) { ore = n; tracciaDi = tracciaDi?.copy(ore = n, da = 0, a = 0); caricaTraccia(true) }

  fun metti(f: Fuoco) {
    lascia()
    if (f.hex != null) { scelto = f.hex; tracciaDi = f; if (f.ore > 0) ore = f.ore; caricaTraccia(true) }
    if (f.lat != null && f.lon != null && (f.hex == null || f.da == 0L)) {
      val r = maxOf(f.raggioNm, 15.0) / 60
      stato.inquadra(listOf(f.lat - r to f.lon - r, f.lat + r to f.lon + r))
    }
  }
  private fun caricaTraccia(inquadra: Boolean) {
    val f = tracciaDi ?: return
    lavoroTraccia?.cancel()
    lavoroTraccia = ambito.launch {
      try {
        val (pronta, _) = c.api.traccia(f)
        traccia = pronta
        if (inquadra && pronta.punti.isNotEmpty()) stato.inquadra(pronta.punti.map { it.lat to it.lon })
      } catch (e: ApiErrore) { c.messaggio = e.message }
    }
  }
}

suspend fun it.milairita.app.dati.Api.traccia(f: Fuoco): Pair<TracciaPronta, Long> {
  val l = leggi<TracciaGrezza>("traccia", "hex" to f.hex, "ore" to if (f.da > 0) null else f.ore, "da" to f.da.takeIf { it > 0 }, "a" to f.a.takeIf { it > 0 }, "cs" to f.cs)
  return TracciaPronta(Traccia.punti(l.dati.punti), l.dati.mescolata) to l.istante
}

fun coloreDi(c: Centro, x: Contatto): Color = when {
  emergenza(x.squawk) -> Colori.Rosso
  x.lista != null -> Colori.daTesto(c.liste.firstOrNull { it.nome == x.lista }?.colore) ?: Colori.Ciano
  else -> Colori.rarita(x.rarita)
}

@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun SchermoMappa(c: Centro, m: ModelloMappa, indietro: (() -> Unit)?) {
  LaunchedEffect(Unit) { m.mappa.caricaSeServe(); m.caricaStrati() }
  Ogni(20_000) { m.aggiorna() }
  LaunchedEffect(c.fuocoMappa) { c.fuocoMappa?.let { m.metti(it); c.fuocoMappa = null } }
  DisposableEffect(m) { onDispose { c.prefs.mappaVista = m.stato.vista.toString() } }
  var pannello by remember { mutableStateOf(false) }
  val misura = rememberTextMeasurer()

  Column(Modifier.fillMaxSize()) {
    if (!c.monitor) {
      val n = m.contatti.count { it.vivo }
      Testata(t("Mappa"), t("%d in volo, %d sulla mappa", n, m.contatti.size) + if (m.mappa.copia) " · " + t("copia delle %s", ora(m.mappa.istante / 1000)) else "", indietro) {
        Icona(AppIcons.Fullscreen, t("Modalità monitor: schermo intero e sempre acceso"), { c.monitor = true })
        Icona(AppIcons.Layers, t("Strati e filtri"), { pannello = true }, if (m.strati.isNotEmpty() || m.chi != "tutti") Colori.Ambra else Colori.Testo)
      }
    }
    SottileAttesa(m.mappa.inCorso)
    Box(Modifier.weight(1f)) {
      Cartina(m.stato, t("Mappa con %d velivoli. L'elenco è nella pagina Contatti.", m.contatti.size), Modifier.fillMaxSize(), tocco = { p, q -> tocca(m, p, q) }) { q ->
        strati(m, q)
        m.traccia?.let { traccia(it, q) }
        velivoli(c, m, q, misura)
      }
      Column(Modifier.align(Alignment.TopEnd).padding(8.dp), verticalArrangement = Arrangement.spacedBy(6.dp)) {
        if (c.monitor) Tondo(AppIcons.FullscreenExit, t("Esci da modalità monitor")) { c.monitor = false }
        Tondo(AppIcons.Plus, t("Ingrandisci")) { m.stato.vista = m.stato.vista.ingrandisci(1.8, 0f, 0f, 1f) }
        Tondo(AppIcons.Minus, t("Rimpicciolisci")) { m.stato.vista = m.stato.vista.ingrandisci(1 / 1.8, 0f, 0f, 1f) }
        Tondo(AppIcons.Target, t("Torna sull'Italia")) { m.stato.vista = Vista.ITALIA }
      }
      m.mappa.errore?.let { Box(Modifier.align(Alignment.TopStart).padding(8.dp).widthIn(max = 300.dp)) { Avvertenza(it.message ?: "", t("Riprova")) { m.mappa.carica() } } }
      Box(Modifier.align(Alignment.BottomCenter).padding(8.dp, 8.dp, 8.dp, 16.dp).widthIn(max = 520.dp)) {
        val x = m.velivolo; val a = m.area
        if (a != null) CartellinoNotam(a) { m.lascia() } else if (m.scelto != null) CartellinoVelivolo(c, m, x)
      }
    }
  }
  if (pannello) ModalBottomSheet({ pannello = false }, containerColor = Colori.Pannello) { Pannello(m) }
}

@Composable
private fun Tondo(icona: androidx.compose.ui.graphics.vector.ImageVector, nome: String, onClick: () -> Unit) =
  Box(Modifier.clip(BORDO).background(Colori.Pannello.copy(alpha = 0.92f)).border(1.dp, Colori.Bordo, BORDO)) { Icona(icona, nome, onClick) }

@Composable
@OptIn(ExperimentalLayoutApi::class)
private fun Pannello(m: ModelloMappa) = Column(Modifier.fillMaxWidth().verticalScroll(rememberScrollState()).padding(bottom = 24.dp)) {
  @Composable fun nome(s: String) = Text(s, Modifier.padding(16.dp, 10.dp, 16.dp, 4.dp), color = Colori.Titolo, fontWeight = FontWeight.SemiBold)
  nome(t("Visti negli ultimi"))
  Scelte(periodi(1, 7, 30, 90, 0), m.giorni) { m.periodo(it) }
  nome(t("Chi mostrare"))
  Scelte(listOf("tutti" to t("Tutti"), "volo" to t("In volo"), "mil" to t("Militari"), "int" to t("Liste d'interesse"), "rari" to t("Rari")), m.chi) { m.chi = it }
  nome(t("Strati"))
  @Composable fun strato(id: String, nome: String, spiega: String, k: Carico<*>) = Row(Modifier.fillMaxWidth().toggleable(id in m.strati, role = Role.Switch) { m.strato(id, it) }.padding(16.dp, 4.dp), verticalAlignment = Alignment.CenterVertically) {
    Column(Modifier.weight(1f)) {
      Text(nome, color = Colori.Testo)
      Nota(k.errore?.message?.takeIf { id in m.strati } ?: spiega)
    }
    Switch(id in m.strati, null)
  }
  strato("schemi", t("Schemi di volo"), t("Orbite, circuiti e rilievi degli ultimi 7 giorni."), m.schemi)
  strato("basi", t("Basi"), t("Dove partono e arrivano i voli militari, ultimi 30 giorni."), m.basi)
  strato("notam", "NOTAM", t("Le aree pubblicate, con il testo toccandole.") + (m.notam.dati?.ultimo?.let { " " + t("Ultima novità: %s.", quando(it)) } ?: ""), m.notam)
  strato("gps", t("Interferenze GPS"), t("Caselle dove molti aerei perdono precisione, ultimi 7 giorni."), m.gps)
  strato("calore", t("Mappa di calore"), t("Dove passano più spesso, nel periodo scelto."), m.calore)
  nome(t("Colori"))
  Nota(t("Una sagoma è in volo adesso, un punto è l'ultima posizione nota. Chi è in una lista prende il colore della lista, gli altri quello della rarità."), Modifier.padding(horizontal = 16.dp))
  FlowRow(Modifier.padding(16.dp, 6.dp)) {
    VoceLegenda(Colori.Rosso, t("Squawk d'emergenza"))
    m.c.liste.filter { it.attiva }.forEach { l -> VoceLegenda(Colori.daTesto(l.colore) ?: Colori.Ciano, l.etichetta) }
    RARITA.forEach { VoceLegenda(Colori.rarita(it), it) }
  }
}

@Composable
private fun CartellinoVelivolo(c: Centro, m: ModelloMappa, x: Contatto?) = Riquadro {
  val f = m.tracciaDi
  Row(verticalAlignment = Alignment.CenterVertically) {
    x?.paese?.let { Text(bandiera(it), Modifier.padding(end = 8.dp), fontSize = 20.sp) }
    Column(Modifier.weight(1f)) {
      Text(x?.nome ?: f?.nome?.ifEmpty { null } ?: m.scelto.orEmpty().uppercase(), color = Colori.Titolo, fontFamily = Mono, fontSize = 17.sp, fontWeight = FontWeight.Bold)
      Nota(listOfNotNull(x?.reg?.takeIf { it != x.nome }, x?.modello, x?.let { nomePaese(it.paese) }).joinToString(" · "))
    }
    Icona(AppIcons.Close, t("Chiudi"), { m.lascia() })
  }
  if (x != null) {
    Pillole {
      if (x.vivo) Pillola(t("in volo"), Colori.Verde) else Pillola(fa(x.ultimo))
      if (emergenza(x.squawk)) Pillola("SQUAWK ${x.squawk}", Colori.Rosso, pieno = true)
      PillolaLista(c, x.lista, x.interesse); PillolaRarita(x.rarita)
    }
    Text(listOfNotNull(if (x.terra) t("a terra") else quota(x.ft), velocita(x.kt), x.prua?.let { "${it.toInt()}°" }, x.squawk?.let { "squawk $it" }).joinToString(" · "), Modifier.padding(top = 6.dp), color = Colori.Testo, fontSize = 14.sp)
  }
  val tr = m.traccia
  if (tr != null) Nota(
    when {
      tr.punti.isEmpty() -> t("Nessuna posizione nel periodo.")
      tr.soloPunti -> t("%d posizioni di un indirizzo condiviso da più velivoli: niente linea.", tr.punti.size)
      f != null && f.da > 0 -> t("Volo delle %s, %d posizioni.", quando(f.da), tr.punti.size)
      else -> t("%d posizioni.", tr.punti.size)
    }, Modifier.padding(top = 4.dp),
  )
  Row(Modifier.fillMaxWidth().padding(top = 8.dp), horizontalArrangement = Arrangement.spacedBy(6.dp), verticalAlignment = Alignment.CenterVertically) {
    Button({ m.scelto?.let { c.scheda(it) } }) { Text(t("Scheda")) }
    listOf(24 to t("24 ore"), 168 to t("7 g"), 720 to t("30 g")).forEach { (o, n) -> Chip(n, m.ore == o && f?.da == 0L) { m.oreTraccia(o) } }
  }
}

@Composable
private fun CartellinoNotam(a: AreaNotam, chiudi: () -> Unit) = Riquadro {
  Row(verticalAlignment = Alignment.CenterVertically) {
    Text("NOTAM ${a.sigla ?: ""}", Modifier.weight(1f), color = Colori.Titolo, fontSize = 16.sp, fontWeight = FontWeight.Bold)
    Icona(AppIcons.Close, t("Chiudi"), chiudi)
  }
  Column(Modifier.heightIn(max = 220.dp).verticalScroll(rememberScrollState())) {
    a.significato?.let { Text(senzaTag(it), color = Colori.Testo, fontSize = 13.sp, lineHeight = 18.sp) }
    a.validita?.let { Nota(senzaTag(it), Modifier.padding(top = 6.dp)) }
    a.testo?.let { Text(senzaTag(it), Modifier.padding(top = 6.dp), color = Colori.Testo, fontFamily = Mono, fontSize = 12.sp, lineHeight = 16.sp) }
  }
}

/** Il velivolo più vicino al dito; se non ce n'è, l'area NOTAM più piccola che contiene il punto. */
private fun tocca(m: ModelloMappa, p: Offset, q: Quadro) {
  val x = m.contatti.map { it to (q.punto(it.lat, it.lon) - p).getDistance() }.filter { it.second < 26 * q.d }.minByOrNull { it.second - if (it.first.vivo) 8 * q.d else 0f }?.first
  if (x != null) { m.scegli(x); return }
  if ("notam" in m.strati) {
    val a = m.notam.dati?.aree.orEmpty().filter { a ->
      if (a.tipo == "polygon") a.poligono != null && dentro(p, a.poligono.map { q.punto(it[0], it[1]) })
      else a.lat != null && a.lon != null && (q.punto(a.lat, a.lon) - p).getDistance() < maxOf(q.raggio(a.raggioNm ?: 0.0, a.lat), 12 * q.d)
    }.minByOrNull { it.raggioNm ?: 50.0 }
    if (a != null) { m.lascia(); m.area = a; return }
  }
  m.lascia()
}
private fun dentro(p: Offset, v: List<Offset>): Boolean {
  var si = false
  var j = v.lastIndex
  for (i in v.indices) {
    if ((v[i].y > p.y) != (v[j].y > p.y) && p.x < (v[j].x - v[i].x) * (p.y - v[i].y) / (v[j].y - v[i].y) + v[i].x) si = !si
    j = i
  }
  return si
}

// --- Disegno ---

val COLORI_GPS = listOf(Color(0xFF3F8F6B), Colori.Ambra, Color(0xFFFF5A4F))

private fun DrawScope.casella(q: Quadro, lat1: Double, lon1: Double, lat2: Double, lon2: Double, colore: Color, alfa: Float) {
  val a = q.punto(lat2, lon1); val b = q.punto(lat1, lon2)
  if (b.x < 0 || b.y < 0 || a.x > size.width || a.y > size.height) return
  drawRect(colore, a, Size(b.x - a.x, b.y - a.y), alpha = alfa)
}

fun DrawScope.caselleGps(celle: List<List<Double>>, q: Quadro) = celle.forEach { r ->
  if (r.size >= 6) { val l = r[5].toInt().coerceIn(0, 2); casella(q, r[0], r[1], r[0] + 1, r[1] + 1, COLORI_GPS[l], if (l > 0) 0.42f else 0.10f) }
}
fun DrawScope.caselleCalore(k: Calore, q: Quadro) {
  val max = k.celle.maxOfOrNull { it[2] } ?: return
  k.celle.forEach { (la, lo, n) -> casella(q, la - k.passo / 2, lo - k.passo / 2, la + k.passo / 2, lo + k.passo / 2, intensita(n.toInt(), max.toInt()), (0.35 + 0.5 * sqrt(n / max)).toFloat()) }
}

private fun DrawScope.strati(m: ModelloMappa, q: Quadro) {
  if ("calore" in m.strati) m.calore.dati?.let { caselleCalore(it, q) }
  if ("gps" in m.strati) m.gps.dati?.let { caselleGps(it.celle, q) }
  if ("notam" in m.strati) m.notam.dati?.aree?.forEach { a ->
    val acceso = m.area?.id == a.id
    val s = Stroke((if (acceso) 2.5f else 1f).dp.toPx())
    if (a.tipo == "polygon" && a.poligono != null) {
      val v = Path().apply { a.poligono.forEachIndexed { i, p -> q.punto(p[0], p[1]).let { if (i == 0) moveTo(it.x, it.y) else lineTo(it.x, it.y) } }; close() }
      drawPath(v, Colori.Ambra, alpha = if (acceso) 0.18f else 0.05f); drawPath(v, Colori.Ambra, alpha = 0.7f, style = s)
    } else if (a.lat != null && a.lon != null) {
      val p = q.punto(a.lat, a.lon); val r = q.raggio(a.raggioNm ?: 1.0, a.lat)
      if (q.dentro(p, r)) { drawCircle(Colori.Ambra, r, p, alpha = if (acceso) 0.18f else 0.05f); drawCircle(Colori.Ambra, r, p, alpha = 0.6f, style = s) }
    }
  }
  if ("basi" in m.strati) {
    val basi = m.basi.dati?.basi.orEmpty()
    val max = basi.maxOfOrNull { it.partenze + it.arrivi }?.coerceAtLeast(1) ?: 1
    basi.forEach { b -> if (b.lat != null && b.lon != null) {
      val p = q.punto(b.lat, b.lon); val r = (4 + 14 * sqrt((b.partenze + b.arrivi).toFloat() / max)).dp.toPx()
      if (q.dentro(p)) { drawCircle(Colori.Verde, r, p, alpha = 0.18f); drawCircle(Colori.Verde, r, p, alpha = 0.8f, style = Stroke(1.2.dp.toPx())) }
    } }
  }
  if ("schemi" in m.strati) m.schemi.dati?.righe?.forEach { s -> if (s.lat != null && s.lon != null) {
    val p = q.punto(s.lat, s.lon); val r = maxOf(q.raggio(s.raggioNm ?: 3.0, s.lat), 4.dp.toPx())
    if (q.dentro(p, r)) drawCircle(Colori.Ciano, r, p, alpha = 0.75f, style = Stroke(1.5.dp.toPx(), pathEffect = PathEffect.dashPathEffect(floatArrayOf(6.dp.toPx(), 4.dp.toPx()))))
  } }
}

/** La traccia, colorata con la quota; la freccia della prua la dà la sagoma in cima. */
fun DrawScope.traccia(tr: TracciaPronta, q: Quadro) {
  if (tr.soloPunti) { tr.punti.forEach { p -> q.punto(p.lat, p.lon).let { drawCircle(Colori.Fondo, 4.dp.toPx(), it); drawCircle(Colori.Ambra, 2.8.dp.toPx(), it) } }; return }
  for (t in tr.tratti) {
    if (t.size == 1) { q.punto(t[0].lat, t[0].lon).let { drawCircle(Colori.quota(t[0].ft), 2.5.dp.toPx(), it) }; continue }
    val v = t.map { q.punto(it.lat, it.lon) }
    val via = Path().apply { v.forEachIndexed { i, p -> if (i == 0) moveTo(p.x, p.y) else lineTo(p.x, p.y) } }
    drawPath(via, Colori.Fondo, alpha = 0.7f, style = Stroke(5.dp.toPx(), cap = StrokeCap.Round))
    for (i in 1 until v.size) if (hypot(v[i].x - v[i - 1].x, v[i].y - v[i - 1].y) > 0.5f) drawLine(Colori.quota(t[i].ft), v[i - 1], v[i], 2.5.dp.toPx(), StrokeCap.Round)
  }
}

private fun DrawScope.velivoli(c: Centro, m: ModelloMappa, q: Quadro, misura: TextMeasurer) {
  val visti = m.contatti.filter { q.dentro(q.punto(it.lat, it.lon)) }
  // molti e da lontano: solo un punto per chi non è in volo, le sagome si coprirebbero
  val punti = visti.size > 250 && m.stato.vista.zoom < 7.5
  val nomi = visti.size <= 25 || m.stato.vista.zoom >= 8.5
  val lato = (if (m.stato.vista.zoom < 6) 20 else 26).dp.toPx()
  for (x in visti) {
    val p = q.punto(x.lat, x.lon)
    val colore = coloreDi(c, x)
    val acceso = x.hex == m.scelto
    if (acceso) drawCircle(Colori.Ambra, lato * 0.8f, p, style = Stroke(2.dp.toPx()))
    if (emergenza(x.squawk) && x.vivo) drawCircle(Colori.Rosso, lato * 0.8f, p, alpha = 0.25f)
    if (punti && !x.vivo && !acceso) drawCircle(colore, 2.4.dp.toPx(), p, alpha = 0.75f)
    else with(Sagome) { velivolo(p, x.prua, colore, x.categoria, if (x.vivo || acceso) lato * 1.15f else lato * 0.85f, x.terra, if (x.vivo || acceso) 1f else 0.62f) }
    if ((nomi && (x.vivo || visti.size <= 25)) || acceso) {
      val testo = misura.measure(x.nome, TextStyle(color = if (x.vivo || acceso) Colori.Titolo else Colori.Tenue, fontSize = 10.sp, fontFamily = Mono, fontWeight = FontWeight.SemiBold))
      val dove = Offset(p.x - testo.size.width / 2, p.y + lato * 0.62f)
      drawRect(Colori.Fondo, dove - Offset(2.dp.toPx(), 0f), Size(testo.size.width + 4.dp.toPx(), testo.size.height.toFloat()), alpha = 0.65f)
      drawText(testo, topLeft = dove)
    }
  }
}
