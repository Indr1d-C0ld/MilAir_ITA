package it.milairita.app.ui

import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyListScope
import androidx.compose.foundation.lazy.items
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateListOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.graphics.Path
import androidx.compose.ui.graphics.StrokeCap
import androidx.compose.ui.graphics.drawscope.Stroke
import androidx.compose.ui.text.AnnotatedString
import androidx.compose.ui.text.SpanStyle
import androidx.compose.ui.text.buildAnnotatedString
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.withStyle
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import it.milairita.app.Carico
import it.milairita.app.Centro
import it.milairita.app.Fuoco
import it.milairita.app.Pagina
import it.milairita.app.Voce
import it.milairita.app.dati.Aeroporto
import it.milairita.app.dati.Anomalie
import it.milairita.app.dati.ApiErrore
import it.milairita.app.dati.Basi
import it.milairita.app.dati.Campo
import it.milairita.app.dati.Diario
import it.milairita.app.dati.GiornoDiario
import it.milairita.app.dati.Gps
import it.milairita.app.dati.Letto
import it.milairita.app.dati.Passaggio
import it.milairita.app.dati.Preferiti
import it.milairita.app.dati.Primato
import it.milairita.app.dati.Rotte
import it.milairita.app.dati.Schemi
import it.milairita.app.dati.Statistiche
import it.milairita.app.dati.Stazione
import it.milairita.app.dati.VeloDiario
import it.milairita.app.dati.VoceDiario
import it.milairita.app.data
import it.milairita.app.decimale
import it.milairita.app.distanza
import it.milairita.app.durata
import it.milairita.app.giorni
import it.milairita.app.giornoBreve
import it.milairita.app.giornoLungo
import it.milairita.app.hexDi
import it.milairita.app.mappa.Cartina
import it.milairita.app.mappa.StatoCartina
import it.milairita.app.nomePaese
import it.milairita.app.nomeSchema
import it.milairita.app.numero
import it.milairita.app.numeroCorto
import it.milairita.app.ora
import it.milairita.app.quando
import it.milairita.app.quanti
import it.milairita.app.quota
import it.milairita.app.t
import it.milairita.app.ui.theme.Colori
import it.milairita.app.velocita
import kotlin.math.sqrt
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.launch

/** Un elenco con uno o due filtri a scelta: cambiandoli si ricarica. */
class ConFiltri<T>(ambito: CoroutineScope, c: Centro, a: Any, b: Any = "", prendi: suspend (Any, Any) -> Letto<T>) {
  var a by mutableStateOf(a); private set
  var b by mutableStateOf(b); private set
  val carico = Carico(ambito, c) { prendi(this.a, this.b) }
  val cartina = StatoCartina()
  fun scegliA(x: Any) { a = x; carico.carica() }
  fun scegliB(x: Any) { b = x; carico.carica() }
}

// --- Diario ---

class ModelloDiario(val c: Centro, private val ambito: CoroutineScope) {
  val righe = mutableStateListOf<GiornoDiario>()
  private var pagina = 1
  private var altre = false
  val prima = Carico(ambito, c) { c.api.leggi<Diario>("diario").also { righe.clear(); righe.addAll(it.dati.righe); pagina = 1 } }
  fun ancora() {
    if (altre || pagina >= (prima.dati?.pagine ?: 1)) return
    altre = true
    ambito.launch {
      try { val l = c.api.leggi<Diario>("diario", "pagina" to pagina + 1); pagina++; val gia = righe.mapTo(HashSet()) { it.giorno }; righe.addAll(l.dati.righe.filter { it.giorno !in gia }) } catch (e: ApiErrore) { c.messaggio = e.message }
      altre = false
    }
  }
}

@Composable
fun SchermoDiario(c: Centro, m: ModelloDiario, indietro: (() -> Unit)?) = Elenco(m.prima, t("Diario"), m.prima.dati?.let { t("%d giorni raccontati", it.totale) }, indietro) { d ->
  if (m.righe.isEmpty()) item { Vuoto(t("Il Diario è ancora vuoto.")) }
  items(m.righe, key = { it.giorno }) { g ->
    RigaVelivolo(giornoLungo(g.giorno), null, listOf(quanti(g.contatti, t("contatto"), t("contatti")), quanti(g.velivoli, t("velivolo"), t("velivoli"))), sigla = false, pillole = {
      Pillole {
        if (!g.pubblicato) Pillola(t("bozza"), Colori.Ambra, pieno = true)
        if (g.emergenze > 0) Pillola("🚨 ${g.emergenze}", Colori.Rosso)
        if (g.rari > 0) Pillola("✨ " + quanti(g.rari, t("raro"), t("rari")), Colori.rarita("Legendary"))
        if (g.interesse > 0) Pillola("◆ " + t("%d d'interesse", g.interesse), Colori.Ciano)
        if (g.schemi > 0) Pillola("🌀 " + quanti(g.schemi, t("schema"), t("schemi")))
        if (g.testo) Pillola("✍ " + t("raccontato"), Colori.Verde)
      }
    }) { c.apri(Pagina.GIORNO, g.giorno) }
  }
  if (m.righe.size < d.totale && m.righe.isNotEmpty()) item(key = "ancora") { LaunchedEffect(m.righe.size) { m.ancora() }; Attesa() }
}

class ModelloGiorno(ambito: CoroutineScope, c: Centro, giorno: String) {
  val voce = Carico(ambito, c) { c.api.leggi<VoceDiario>("diario", "giorno" to giorno) }
  val rotte = Carico(ambito, c) { c.api.leggi<Rotte>("diario_cartina", "giorno" to giorno) }.also { c.rotteViste = giorno to it }
}

@Composable
fun SchermoGiorno(c: Centro, v: Voce, indietro: (() -> Unit)?) {
  val m = v.modello { a -> ModelloGiorno(a, c, v.dest.arg) }
  val k = m.voce
  Elenco(k, giornoLungo(v.dest.arg), t("Diario"), indietro) { d ->
    val s = d.sintesi
    if (!d.pubblicato) item { Avvertenza(t("Bozza: la vede solo l'amministratore.")) }
    if (s != null) item { Riquadro { Numeri(t("contatti") to numero(s.totals.events), t("velivoli militari") to numero(s.totals.distinctHex), t("d'interesse") to numero(s.totals.interest), t("schemi di volo") to numero(s.totals.patterns), t("rari") to numero(s.totals.rare), t("emergenze") to numero(s.totals.emergencies)) } }
    item(key = "rotte") { AnteprimaRotte(c, v.dest.arg, m.rotte) }
    d.testo?.let { x -> item { Riquadro { Text(marcato(x), color = Colori.Testo, fontSize = 15.sp, lineHeight = 23.sp); if (d.modello != null) Nota(t("Testo scritto con l'aiuto di un modello: %s.", d.modello), Modifier.padding(top = 8.dp)) } } }
    if (s == null) { item { Vuoto(t("Nessun dato per questo giorno.")) }; return@Elenco }
    if (s.emergencies.isNotEmpty()) item { Riquadro("🚨 " + t("Emergenze")) { s.emergencies.forEach { e -> RigaDato("${e.callsign ?: e.hex?.uppercase() ?: "—"} · ${e.squawk} ${e.label ?: ""}", e.oraIt ?: "") { e.hex?.let { c.scheda(it) } } } } }
    if (s.byHour.size == 24) item { Riquadro(t("Ora per ora")) { Colonne(s.byHour, { "%02d".format(it) }, 3, t("Contatti per ora")) } }
    velivoliDiario(c, t("Contatti rari"), s.rareContacts)
    velivoliDiario(c, t("Voli d'interesse"), s.interest?.contacts.orEmpty())
    velivoliDiario(c, t("Militari in watchlist"), s.watchlist)
    if (s.patterns.isNotEmpty()) item { Riquadro(t("Schemi di volo")) { s.patterns.forEach { x -> RigaDato(listOfNotNull(x.callsign ?: x.hex?.uppercase(), nomeSchema(x.type) + (x.area?.let { " «$it»" } ?: ""), x.minutes?.let { "${it.toInt()} min" }, quota(x.altFt)).joinToString(" · "), x.time ?: "") { x.hex?.let { c.scheda(it) } } } } }
    velivoliDiario(c, t("I più presenti"), s.repeatAircraft)
    if (s.byOperator.isNotEmpty()) item { Riquadro(t("Operatori")) { val r = s.byOperator.filter { it.operator != null }; Classifica(r.map { it.operator!! to it.n }) { i -> c.cerca(r[i].operator!!) } } }
    if (s.byCountry.isNotEmpty()) item { Riquadro(t("Paesi")) { Classifica(s.byCountry.map { nomePaese(it.country) to it.n }) } }
    if (s.byModel.isNotEmpty()) item { Riquadro(t("Modelli")) { val r = s.byModel.filter { it.modelT != null }; Classifica(r.map { it.modelT!! to it.n }) { i -> c.cerca(r[i].modelT!!) } } }
  }
}

private fun LazyListScope.velivoliDiario(c: Centro, titolo: String, v: List<VeloDiario>) {
  if (v.isEmpty()) return
  item(key = titolo) {
    Riquadro(titolo) {
      v.forEach { x ->
        val nome = listOfNotNull(x.callsign ?: x.reg ?: x.hex?.uppercase(), x.modelT, x.list?.let { l -> c.liste.firstOrNull { it.nome == l }?.etichetta ?: l } ?: x.operator).joinToString(" · ")
        RigaDato((if (x.new) "🆕 " else "") + nome, if (x.first != null) x.first + (if (x.last != null && x.last != x.first) "–${x.last}" else "") else if (x.n > 1) "×${x.n}" else "") { x.hex?.let { c.scheda(it) } }
      }
    }
  }
}

/** Il poco Markdown dei testi del Diario: titoli, grassetti, elenchi. */
fun marcato(s: String): AnnotatedString = buildAnnotatedString {
  s.trim().lines().forEachIndexed { i, riga ->
    if (i > 0) append("\n")
    val titolo = Regex("^#{1,6}\\s+(.*)$").find(riga)
    val testo = titolo?.groupValues?.get(1) ?: riga.replace(Regex("^\\s*[-*]\\s+"), "• ")
    val pezzi = testo.split("**")
    pezzi.forEachIndexed { k, p -> if (titolo != null || (k % 2 == 1 && k < pezzi.size - 1)) withStyle(SpanStyle(Colori.Titolo, fontWeight = FontWeight.SemiBold)) { append(p) } else append(p) }
  }
}

// --- Statistiche ---

@Composable
fun SchermoStatistiche(c: Centro, v: Voce, indietro: (() -> Unit)?) {
  val m = v.modello { a -> ConFiltri(a, c, "mil") { tipo, _ -> c.api.leggi<Statistiche>("statistiche", "tipo" to tipo) } }
  Elenco(m.carico, t("Statistiche"), null, indietro, filtri = { if (m.carico.dati?.haInteresse == true) Scelte(listOf<Pair<Any, String>>("mil" to t("Militari"), "int" to t("Liste d'interesse"), "tutti" to t("Tutti")), m.a, Modifier.padding(top = 6.dp)) { m.scegliA(it) } }) { s ->
    item { Riquadro { Numeri(t("registrazioni") to numero(s.numEvents), t("velivoli") to numero(s.numAircraft), t("identità") to numero(s.numIdentities), t("giorni di raccolta") to numero(s.numActiveDays)); s.busiestDay?.let { Nota(t("Il giorno più intenso: %s, %s velivoli.", giornoLungo(it.day), numero(it.cnt))) } } }
    if (s.dates.size > 1) item { Riquadro(t("Ultimi 30 giorni")) { Colonne(s.dates.map { it.cnt }, { giornoBreve(s.dates[it].day) }, 7, t("Contatti al giorno")) } }
    if (s.heatmapMatrix.isNotEmpty()) item {
      // il server parte dalla domenica; qui la settimana comincia di lunedì
      val ordine = if (s.heatmapMatrix.size == 7) listOf(1, 2, 3, 4, 5, 6, 0) else s.heatmapMatrix.indices.toList()
      Riquadro(t("Quando volano")) { Matrice(ordine.map { s.heatmapMatrix[it] }, ordine.map { s.heatmapDayNames.getOrElse(it) { "" } }, t("Contatti per giorno della settimana e ora")) { "%02d".format(it) } }
    }
    item {
      Riquadro(t("Primati")) {
        @Composable fun primato(nome: String, p: Primato?, valore: String?) { if (p != null && valore != null) RigaDato("$nome\n${listOfNotNull(p.callsign ?: p.hex.uppercase(), p.modello).joinToString(" · ")}", valore) { c.scheda(p.hex) } }
        primato(t("Più in alto"), s.recordAlt, quota(s.recordAlt?.ft)); primato(t("Più veloce"), s.recordSpeed, velocita(s.recordSpeed?.kt))
        primato(t("Più giorni di fila"), s.recordStreak, s.recordStreak?.diFila?.let { numero(it) }); primato(t("Più assiduo"), s.recordConsistency, s.recordConsistency?.giorni?.let { giorni(it) })
      }
    }
    if (s.emergencySquawks.isNotEmpty()) item { Riquadro("🚨 " + t("Squawk d'emergenza")) { s.emergencySquawks.forEach { e -> RigaDato("${e.squawk} · ${e.callsign ?: e.reg ?: e.hex.uppercase()}" + (e.modello?.let { " · $it" } ?: ""), giornoBreve(e.quando.take(10))) { c.scheda(e.hex) } } } }
    item { Riquadro(t("Rarità")) { Classifica(s.rarity.map { it.rarity to it.cnt }, colore = { Colori.rarita(it) }) } }
    item { Riquadro(t("Velivoli più visti")) { Classifica(s.topHexes.map { (it.callsign ?: it.hex.uppercase()) to it.cnt }) { i -> c.scheda(s.topHexes[i].hex) } } }
    item { Riquadro(t("Operatori")) { val o = s.topOperators.toList(); Classifica(o) { i -> c.cerca(o[i].first) } } }
    item { Riquadro(t("Modelli")) { val o = s.models.filter { it.modello != null }; Classifica(o.map { it.modello!! to it.cnt }) { i -> c.cerca(o[i].modello!!) } } }
    item { Riquadro(t("Paesi")) { Classifica(s.countryLabels.zip(s.countryValues).take(15).map { (p, n) -> nomePaese(p) to n }) } }
    item { Riquadro(t("Quote")) { Classifica(s.altBins.toList()); Nota(t("Migliaia di piedi, ultima quota di ogni velivolo.")) } }
    item { Riquadro(t("Squawk più usati")) { Classifica(s.squawkTop.filter { it.squawk != null }.map { it.squawk!! to it.cnt }) } }
  }
}

// --- Analisi ---

@Composable
fun SchermoSchemi(c: Centro, v: Voce, indietro: (() -> Unit)?) {
  val m = v.modello { a -> ConFiltri(a, c, 7, "") { g, tp -> c.api.leggi<Schemi>("schemi", "giorni" to g, "tipo" to tp) } }
  Elenco(m.carico, t("Schemi di volo"), m.carico.dati?.let { t("%s, %s", quanti(it.righe.size, t("schema"), t("schemi")), quanti(it.velivoli, t("velivolo"), t("velivoli"))) }, indietro, filtri = {
    Scelte(periodi(7, 30, 90, 0).map { (g, n) -> (g as Any) to n }, m.a, Modifier.padding(top = 6.dp)) { m.scegliA(it) }
    Scelte(listOf<Pair<Any, String>>("" to t("Tutti")) + listOf("orbita", "circuito", "pettine", "area").map { x -> x to nomeSchema(x) + (m.carico.dati?.conta?.get(x)?.let { " $it" } ?: "") }, m.b) { m.scegliB(it) }
  }) { d ->
    item(key = "cartina") {
      LaunchedEffect(d) { m.cartina.inquadra(d.righe.mapNotNull { if (it.lat != null && it.lon != null) it.lat to it.lon else null }.ifEmpty { listOf(41.9 to 12.5) }, 7.0) }
      Cartina(m.cartina, t("Mappa degli schemi di volo"), Modifier.fillMaxWidth().height(230.dp).clip(BORDO), ferma = true, tocco = { _, _ -> c.prefs.mappaStrati += "schemi"; c.apri(Pagina.MAPPA) }) { q ->
        d.righe.forEach { s -> if (s.lat != null && s.lon != null) drawCircle(Colori.Ciano, maxOf(q.raggio(s.raggioNm ?: 3.0, s.lat), 4.dp.toPx()), q.punto(s.lat, s.lon), alpha = 0.7f, style = Stroke(1.5.dp.toPx())) }
      }
    }
    if (d.troppi) item(key = "troppi") { Nota(t("Ci sono solo i più recenti: accorcia il periodo per vederli tutti.")) }
    if (d.righe.isEmpty()) item { Vuoto(t("Nessuno schema nel periodo.")) }
    items(d.righe, key = { it.id }) { s ->
      RigaVelivolo(s.cs ?: s.reg ?: s.hex.uppercase(), null, listOf(nomeSchema(s.tipo) + (s.zona?.let { " «$it»" } ?: ""), s.modello, s.operatore, s.minuti?.let { "${it.toInt()} min" }, s.raggioNm?.let { distanza(it) }, quota(s.ft)), destra = quando(s.t),
        pillole = if (s.lista == null && s.nota == null) null else ({ Pillole { PillolaLista(c, s.lista); s.nota?.let { Pillola(it) } } })) { c.suMappa(Fuoco(s.hex, s.cs ?: s.hex.uppercase(), s.cs, ore = 0, da = (s.t ?: 0) - 4 * 3600, a = (s.t ?: 0) + 4 * 3600)) }
    }
  }
}

@Composable
fun SchermoBasi(c: Centro, v: Voce, indietro: (() -> Unit)?) {
  val m = v.modello { a -> ConFiltri(a, c, 30, "mil") { g, tp -> c.api.leggi<Basi>("basi", "giorni" to g, "tipo" to tp, "base" to v.dest.arg) } }
  val b = m.carico.dati?.base
  Elenco(m.carico, if (v.dest.arg.isEmpty()) t("Basi e rotte") else b?.nome ?: v.dest.arg, if (v.dest.arg.isEmpty()) null else v.dest.arg, indietro, filtri = {
    Scelte(periodi(7, 30, 90, 0).map { (g, n) -> (g as Any) to n }, m.a, Modifier.padding(top = 6.dp)) { m.scegliA(it) }
    Scelte(listOf<Pair<Any, String>>("mil" to t("Militari"), "int" to t("Liste d'interesse"), "tutti" to t("Tutti")), m.b) { m.scegliB(it) }
  }) { d ->
    item { Riquadro { Numeri(t("voli seguiti") to numero(d.voli), t("con partenza nota") to numero(d.conPartenza), t("con arrivo noto") to numero(d.conArrivo), t("partiti e tornati") to numero(d.locali), t("velivoli") to numero(d.velivoli)); Nota(t("Partenze e arrivi si deducono da dove la traccia comincia e finisce: «≈» vuol dire probabile.")) } }
    if (d.base == null) item(key = "cartina") {
      LaunchedEffect(d) { m.cartina.inquadra(d.basi.take(40).mapNotNull { if (it.lat != null && it.lon != null) it.lat to it.lon else null }.ifEmpty { listOf(41.9 to 12.5) }, 6.0) }
      Cartina(m.cartina, t("Mappa delle basi"), Modifier.fillMaxWidth().height(240.dp).clip(BORDO), ferma = true, tocco = { _, _ -> c.prefs.mappaStrati += "basi"; c.apri(Pagina.MAPPA) }) { q ->
        val max = d.basi.maxOfOrNull { it.partenze + it.arrivi }?.coerceAtLeast(1) ?: 1
        d.basi.forEach { x -> if (x.lat != null && x.lon != null) { val r = (3 + 12 * sqrt((x.partenze + x.arrivi).toFloat() / max)).dp.toPx(); q.punto(x.lat, x.lon).let { drawCircle(Colori.Verde, r, it, alpha = 0.22f); drawCircle(Colori.Verde, r, it, alpha = 0.85f, style = Stroke(1.2.dp.toPx())) } } }
      }
    }
    if (d.base == null && d.basi.isNotEmpty()) item { Riquadro(t("Basi più usate")) { val r = d.basi.take(25); Classifica(r.map { "${it.nome.ifEmpty { it.icao }} · ${it.icao}" to it.partenze + it.arrivi }) { i -> c.apri(Pagina.BASI, r[i].icao) }; Nota(t("Partenze più arrivi. Toccane una per i suoi voli.")) } }
    if (d.rotte.isNotEmpty()) item { Riquadro(t("Rotte più frequenti")) { d.rotte.take(20).forEach { r -> RigaDato("${r.da.nome.ifEmpty { r.da.icao }} → ${r.a.nome.ifEmpty { r.a.icao }}", "×${r.n}") } } }
    if (d.ultimi.isNotEmpty()) item(key = "tl") { Titoletto(t("Ultimi voli")) }
    items(d.ultimi, key = { "${it.hex} ${it.inizio}" }) { x ->
      fun nome(a: Aeroporto?, certo: Boolean) = if (a == null) "?" else (if (certo) "" else "≈ ") + a.nome.ifEmpty { a.icao }
      RigaVelivolo(x.cs ?: x.reg ?: x.hex.uppercase(), null, listOf("${nome(x.da, x.daCerto)} → ${nome(x.a, x.aCerto)}", x.modello), destra = quando(x.inizio), destraSotto = durata(x.fine - x.inizio),
        pillole = x.lista?.let { l -> { Pillole { PillolaLista(c, l) } } }) { c.suMappa(Fuoco(x.hex, x.cs ?: x.hex.uppercase(), x.cs, ore = 0, da = x.inizio - 60, a = x.fine + 60)) }
    }
  }
}

@Composable
fun SchermoGps(c: Centro, v: Voce, indietro: (() -> Unit)?) {
  val m = v.modello { a -> ConFiltri(a, c, 7) { g, _ -> c.api.leggi<Gps>("gps", "giorni" to g) } }
  Elenco(m.carico, t("Interferenze GPS"), null, indietro, filtri = { Scelte(periodi(1, 7, 30, 90).map { (g, n) -> (g as Any) to n }, m.a, Modifier.padding(top = 6.dp)) { m.scegliA(it) } }) { d ->
    item(key = "cartina") {
      LaunchedEffect(d) { m.cartina.inquadra(d.celle.filter { it.size > 2 }.map { it[0] + 0.5 to it[1] + 0.5 }.ifEmpty { listOf(41.9 to 12.5) }, 6.0) }
      Cartina(m.cartina, t("Caselle con aerei che perdono precisione"), Modifier.fillMaxWidth().height(300.dp).clip(BORDO), ferma = true) { q -> caselleGps(d.celle, q) }
      Row(Modifier.padding(top = 8.dp)) { VoceLegenda(COLORI_GPS[2], t("Probabile disturbo")); VoceLegenda(COLORI_GPS[1], t("Da valutare")); VoceLegenda(COLORI_GPS[0], t("Normale")) }
    }
    item { Riquadro { Numeri(t("ore osservate") to numero(d.ore), t("passaggi") to numero(d.passaggi), t("con precisione scarsa") to numero(d.scarsi)); Nota(t("Una casella è di un grado. Si colora quando nella stessa ora almeno due aerei, e uno su dieci, dichiarano una posizione poco precisa: è un indizio di disturbo, non una prova.")) } }
    if (d.episodi.isNotEmpty()) item { Riquadro(t("Episodi")) { d.episodi.forEach { e -> RigaDato("%d–%d°N %d–%d°E".format(e.lat.toInt(), e.lat.toInt() + 1, e.lon.toInt(), e.lon.toInt() + 1) + " · " + t("%d aerei su %d", e.scarsi + e.persi, e.aerei), quando(e.t)) { c.suMappa(Fuoco(lat = e.lat + 0.5, lon = e.lon + 0.5, raggioNm = 45.0)) } } } }
    else item { Vuoto(t("Nessun episodio nel periodo.")) }
  }
}

@Composable
fun SchermoAnomalie(c: Centro, v: Voce, indietro: (() -> Unit)?) {
  val m = v.modello { a -> ConFiltri(a, c, 30, "") { g, tp -> c.api.leggi<Anomalie>("anomalie", "giorni" to g, "tipo" to tp) } }
  Elenco(m.carico, t("Comportamenti insoliti"), null, indietro, filtri = {
    Scelte(periodi(7, 30, 90, 0).map { (g, n) -> (g as Any) to n }, m.a, Modifier.padding(top = 6.dp)) { m.scegliA(it) }
    Scelte(listOf<Pair<Any, String>>("" to t("Tutti")) + m.carico.dati?.tipi.orEmpty().map { (k, n) -> k to n + (m.carico.dati?.conta?.get(k)?.let { " $it" } ?: "") }, m.b) { m.scegliB(it) }
  }) { d ->
    item { Nota(t("Un contatto si confronta con le abitudini dello stesso velivolo. Insolito non vuol dire sospetto.")) }
    if (d.righe.isEmpty()) item { Vuoto(t("Niente d'insolito nel periodo.")) }
    items(d.righe) { r -> RigaVelivolo(r.cs ?: r.reg ?: r.hex?.uppercase() ?: r.operatore ?: "—", null, listOf(r.motivo, r.modello), destra = quando(r.t), pillole = { Pillole { Pillola(r.nome, Colori.Ambra) } }) { r.hex?.let { c.scheda(it) } ?: r.operatore?.let { c.cerca(it) } } }
  }
}

@Composable
fun SchermoPreferiti(c: Centro, v: Voce, indietro: (() -> Unit)?) {
  val k = v.modello { a -> Carico(a, c) { c.api.leggi<Preferiti>("preferiti") } }
  Elenco(k, t("Preferiti"), k.dati?.let { quanti(it.righe.size, t("velivolo"), t("velivoli")) }, indietro) { d ->
    if (d.righe.isEmpty()) item { Vuoto(t("Nessun preferito: si aggiungono dalla scheda di un velivolo, con la stella.")) }
    items(d.righe, key = { it.hex }) { r -> RigaVelivolo(r.cs ?: r.reg ?: r.hex.uppercase(), null, listOf(r.reg.takeIf { r.cs != null }, r.modello, r.nota), destra = quando(r.ultimo), pillole = if (r.rarita == "Common") null else ({ Pillole { PillolaRarita(r.rarita) } })) { c.scheda(r.hex) } }
  }
}

// --- Aeroporto osservato ---

@Composable
fun SchermoCampo(c: Centro, v: Voce, indietro: (() -> Unit)?) {
  val m = v.modello { a -> ConFiltri(a, c, 30, "mil") { g, chi -> c.api.leggi<Campo>("campo", "giorni" to g, "chi" to chi) } }
  var scelto by remember { mutableStateOf<Passaggio?>(null) }
  Ogni(60_000) { m.carico.carica() }
  Elenco(m.carico, m.carico.dati?.nome ?: t("Aeroporto"), m.carico.dati?.icao, indietro, filtri = {
    Scelte(periodi(7, 30, 90, 0).map { (g, n) -> (g as Any) to n }, m.a, Modifier.padding(top = 6.dp)) { m.scegliA(it) }
    Scelte(listOf<Pair<Any, String>>("mil" to t("Militari e d'interesse"), "civ" to t("Civili"), "tutti" to t("Tutti")), m.b) { m.scegliB(it) }
  }) { d ->
    item(key = "adesso") {
      Riquadro(t("Adesso nella zona")) {
        d.meteo?.let { Nota(listOfNotNull("QNH ${it.qnh}", if (it.ventoKt != null) t("vento %s da %s", velocita(it.ventoKt) ?: "", it.ventoDa?.let { x -> "${x.toInt()}°" } ?: t("direzione variabile")) else null, t("METAR delle %s", ora(it.t))).joinToString(" · ")) }
        if (d.adesso.isEmpty()) Nota(t("Nessuno entro %s dal campo.", distanza(d.raggioNm) ?: ""), Modifier.padding(top = 4.dp))
        d.adesso.forEach { a -> RigaDato(listOfNotNull(a.cs ?: a.reg ?: a.hex.uppercase(), a.modello, a.ft?.let { quota(it) + " " + t("sul campo") }, velocita(a.kt)).joinToString(" · "), distanza(a.nm) ?: "") { c.scheda(a.hex) } }
      }
    }
    item(key = "cartina") {
      val r = d.raggioNm / 60
      LaunchedEffect(d.icao) { m.cartina.inquadra(listOf(d.lat - r to d.lon - r, d.lat + r to d.lon + r), 12.5) }
      Cartina(m.cartina, t("Passaggi sul campo"), Modifier.fillMaxWidth().height(300.dp).clip(BORDO), ferma = true) { q ->
        drawCircle(Colori.Ciano, q.raggio(d.raggioNm, d.lat), q.punto(d.lat, d.lon), alpha = 0.35f, style = Stroke(1.dp.toPx()))
        val uno = scelto
        d.passaggi.forEach { p -> if (p.punti.size > 1 && (uno == null || uno.t == p.t)) {
          val via = Path().apply { p.punti.forEachIndexed { i, x -> q.punto(x[0], x[1]).let { if (i == 0) moveTo(it.x, it.y) else lineTo(it.x, it.y) } } }
          drawPath(via, Colori.Ambra, alpha = if (uno == null) 0.35f else 1f, style = Stroke((if (uno == null) 1.2f else 2.5f).dp.toPx(), cap = StrokeCap.Round))
        } }
        d.piste.forEach { p -> if (p.a.size > 1 && p.b.size > 1) drawLine(Colori.Titolo, q.punto(p.a[0], p.a[1]), q.punto(p.b[0], p.b[1]), 3.dp.toPx()) }
      }
      if (scelto != null) Text(t("Mostra tutti i passaggi"), Modifier.clickable { scelto = null }.padding(8.dp), color = Colori.Ciano, fontSize = 13.sp)
    }
    item { Riquadro { Numeri(t("passaggi") to numero(d.numeri.passaggi), t("velivoli") to numero(d.numeri.velivoli), t("giorni con traffico") to numero(d.numeri.giorni), t("privati, solo contati") to numero(d.numeri.privati)); if (d.perPista.isNotEmpty()) Nota(t("Piste usate: %s", d.perPista.toList().joinToString { "${it.first} ×${it.second}" })) } }
    if (d.manovre.any { it.certe + it.probabili > 0 }) item { Riquadro(t("Manovre")) { d.manovre.filter { it.certe + it.probabili > 0 }.forEach { x -> Column(Modifier.padding(vertical = 4.dp)) { RigaDato(x.nome, numero(x.certe) + if (x.probabili > 0) " + ≈ ${x.probabili}" else ""); Nota(x.come) } } } }
    if (d.griglia.size == 7) item { Riquadro(t("Quando")) { Matrice(d.griglia, listOf(t("Lunedì"), t("Martedì"), t("Mercoledì"), t("Giovedì"), t("Venerdì"), t("Sabato"), t("Domenica")), t("Passaggi per giorno e ora")) { "%02d".format(it) } } }
    if (d.abituali.isNotEmpty()) item { Riquadro(t("Gli abituali")) { d.abituali.forEach { a -> RigaDato(listOfNotNull(a.reg ?: a.cs ?: a.hex.uppercase(), a.modello).joinToString(" · "), giorni(a.giorni)) { c.scheda(a.hex) } } } }
    if (d.passaggi.isNotEmpty()) item(key = "tp") { Titoletto(t("Ultimi passaggi")) }
    items(d.passaggi, key = { "${it.hex} ${it.t}" }) { p ->
      RigaVelivolo((p.cs ?: p.reg ?: p.hex.uppercase()), null, listOf("${p.icona} ${if (p.certo) "" else "≈ "}${p.nome}", p.modello, p.pista?.let { t("pista %s", it) }, p.ftMin?.let { t("minimo %s sul campo", quota(it) ?: "") }) + p.manovre.map { it.testo }, destra = quando(p.t),
        pillole = p.lista?.let { l -> { Pillole { PillolaLista(c, l) } } }) { if (scelto?.t == p.t) c.scheda(p.hex) else scelto = p }
    }
    item { Nota(t("Tocca un passaggio per vederlo da solo sulla cartina, toccalo di nuovo per la scheda del velivolo.")) }
  }
}

// --- Stazione ---

@Composable
fun SchermoStazione(c: Centro, v: Voce, indietro: (() -> Unit)?) {
  val m = v.modello { a -> ConFiltri(a, c, 7) { g, _ -> c.api.leggi<Stazione>("stazione", "giorni" to g) } }
  Ogni(60_000) { m.carico.carica() }
  Elenco(m.carico, m.carico.dati?.nome ?: t("Stazione"), m.carico.dati?.let { if (it.viva) t("in ascolto") else t("non risponde") }, indietro, filtri = { Scelte(periodi(1, 7, 30, 90).map { (g, n) -> (g as Any) to n }, m.a, Modifier.padding(top = 6.dp)) { m.scegliA(it) } }) { d ->
    item { Riquadro { Numeri(t("sente adesso") to numero(d.adesso), t("velivoli all'ora") to d.media?.let { decimale(it, 0) }, t("insieme, al massimo") to d.insieme?.let { numero(it) }, t("messaggi") to d.messaggi?.let { numeroCorto(it.toLong()) }, t("segnale") to d.segnale?.let { decimale(it) + " dB" }, t("rumore") to d.rumore?.let { decimale(it) + " dB" }, t("disponibilità") to d.disponibilita?.let { decimale(it) + "%" }, t("dei voli seguiti") to d.quotaNostri?.let { decimale(it) + "%" }); Nota(t("Ultima risposta: %s.", quando(d.ultima))) } }
    if (d.ore.size > 1) item {
      Riquadro(t("Velivoli sentiti")) {
        val nome = { i: Int -> d.ore[i][0]?.toLong()?.let { h -> if (d.passoOre == 1) quando(h * 3600) else data(h * 3600) } ?: "" }
        Linee(listOf(Triple(t("tutti"), Colori.Ciano, d.ore.map { it.getOrNull(1) }), Triple(t("militari"), Colori.Ambra, d.ore.map { it.getOrNull(2) })), nome, t("Velivoli sentiti nel tempo"))
      }
    }
    if (d.celle.isNotEmpty()) item(key = "cartina") {
      LaunchedEffect(d) { m.cartina.inquadra(d.celle.mapNotNull { r -> val a = r.getOrNull(0); val b = r.getOrNull(1); if (a != null && b != null) (a + 0.5) / 2 to (b + 0.5) / 2 else null }, 7.0) }
      Riquadro(t("Fin dove arriva")) {
        Cartina(m.cartina, t("Copertura della stazione"), Modifier.fillMaxWidth().height(300.dp).clip(BORDO), ferma = true) { q ->
          val max = d.celle.maxOf { it.getOrNull(2) ?: 0.0 }.coerceAtLeast(1.0)
          d.celle.forEach { r -> val la = r.getOrNull(0); val lo = r.getOrNull(1); val n = r.getOrNull(2); if (la != null && lo != null && n != null) {
            val a = q.punto((la + 1) / 2, lo / 2); val b = q.punto(la / 2, (lo + 1) / 2)
            drawRect(Colori.Verde, Offset(a.x, a.y), Size(b.x - a.x, b.y - a.y), alpha = (0.1 + 0.55 * sqrt(n / max)).toFloat())
          } }
        }
        Nota(t("Caselle di mezzo grado: più passaggi, più verde."), Modifier.padding(top = 6.dp))
      }
    }
    if (d.voli.isNotEmpty()) item(key = "tv") { Titoletto(t("Voli sentiti da noi") + " · " + numero(d.voliTotali)) }
    items(d.voli, key = { "${it.hex} ${it.inizio}" }) { x -> RigaVelivolo(x.cs ?: x.hex.uppercase(), null, listOf(x.modello, t("%d min di ascolto", x.minuti), x.rssi?.let { decimale(it) + " dB" }), destra = quando(x.ultimo), pillole = x.lista?.let { l -> { Pillole { PillolaLista(c, l) } } }) { hexDi(x.hex)?.let { c.scheda(it) } } }
  }
}
