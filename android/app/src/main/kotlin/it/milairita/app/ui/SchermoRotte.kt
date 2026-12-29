package it.milairita.app.ui

import androidx.compose.foundation.horizontalScroll
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.selection.toggleable
import androidx.compose.material3.Button
import androidx.compose.material3.OutlinedButton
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
import androidx.compose.ui.draw.alpha
import androidx.compose.ui.draw.clip
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.Path
import androidx.compose.ui.graphics.StrokeCap
import androidx.compose.ui.graphics.StrokeJoin
import androidx.compose.ui.graphics.drawscope.DrawScope
import androidx.compose.ui.graphics.drawscope.Stroke
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import it.milairita.app.AppIcons
import it.milairita.app.Carico
import it.milairita.app.Centro
import it.milairita.app.Fuoco
import it.milairita.app.Pagina
import it.milairita.app.Voce
import it.milairita.app.dati.PuntoGiorno
import it.milairita.app.dati.Rotte
import it.milairita.app.dati.VoloGiorno
import it.milairita.app.giornoLungo
import it.milairita.app.mappa.Cartina
import it.milairita.app.mappa.Quadro
import it.milairita.app.mappa.StatoCartina
import it.milairita.app.ora
import it.milairita.app.quanti
import it.milairita.app.t
import it.milairita.app.ui.theme.Colori
import it.milairita.app.ui.theme.Mono
import kotlinx.coroutines.CoroutineScope

/** L'Italia e i mari attorno, sempre uguale: un giorno si confronta con l'altro (come diario_immagine.php). */
private val CORNICE = listOf(36.3 to 6.2, 47.2 to 19.0)

private fun colore(c: Centro, lista: String?): Color =
  if (lista == null) Colori.Ambra else c.liste.firstOrNull { it.nome == lista }?.colore?.let { Colori.daTesto(it) } ?: Colori.Ciano

/** Tutte le tracce del giorno: i militari sottili, sopra le liste dalla fascia più bassa alla più grave. */
private fun DrawScope.rotte(c: Centro, r: Rotte, q: Quadro, scelta: Any?, spente: Set<String?>) {
  for (s in r.schemi) drawCircle(Colori.Ciano, maxOf(q.raggio(s.raggioNm, s.lat), 3.dp.toPx()), q.punto(s.lat, s.lon), alpha = 0.55f, style = Stroke(1.dp.toPx()))
  fun via(v: VoloGiorno) = Path().apply { v.tratti.forEach { tr -> tr.forEachIndexed { i, p -> q.punto(p[0], p[1]).let { if (i == 0) moveTo(it.x, it.y) else lineTo(it.x, it.y) } } } }
  val altro = scelta != null
  for (v in r.voli) if (v !== scelta && v.lista !in spente) drawPath(via(v), colore(c, v.lista), alpha = (if (v.lista == null) 0.5f else 0.9f) * if (altro) 0.35f else 1f, style = Stroke((if (v.lista == null) 1.2f else 2f).dp.toPx(), cap = StrokeCap.Round, join = StrokeJoin.Round))
  for (p in r.punti) if (p.lista !in spente) drawCircle(colore(c, p.lista), (if (p === scelta) 6 else 2).dp.toPx(), q.punto(p.lat, p.lon), alpha = if (altro && p !== scelta) 0.3f else 0.8f)
  if (scelta is VoloGiorno) { drawPath(via(scelta), Colori.Fondo, style = Stroke(6.dp.toPx(), cap = StrokeCap.Round, join = StrokeJoin.Round)); drawPath(via(scelta), colore(c, scelta.lista), style = Stroke(3.dp.toPx(), cap = StrokeCap.Round, join = StrokeJoin.Round)) }
}

private fun ordinate(c: Centro, r: Rotte): Rotte {
  val fascia = c.liste.associate { it.nome to it.fascia }
  return r.copy(voli = r.voli.sortedBy { if (it.lista == null) 0 else fascia[it.lista] ?: 1 })
}

fun riassunto(r: Rotte): String {
  val mil = r.voli.count { it.lista == null }
  return when {
    r.voli.isNotEmpty() -> listOfNotNull(quanti(mil, t("volo militare"), t("voli militari")), (r.voli.size - mil).takeIf { it > 0 }?.let { t("%d della watchlist", it) }).joinToString(", ") + "."
    r.punti.isNotEmpty() -> t("Di questo giorno l'archivio ha solo le posizioni dei contatti, una ogni tanto: sono punti e non si uniscono con una linea.")
    else -> t("Nessuna posizione per questo giorno.")
  }
}

/** Nella pagina del giorno: la cartina ferma, che toccata si apre grande. */
@Composable
fun AnteprimaRotte(c: Centro, giorno: String, k: Carico<Rotte>) = Riquadro(t("Le rotte del giorno"), azione = { TextButton({ c.apri(Pagina.ROTTE, giorno) }) { Text(t("Apri la mappa")) } }) {
  LaunchedEffect(k) { k.caricaSeServe(3_600_000) }
  val stato = remember { StatoCartina().apply { inquadra(CORNICE) } }
  val r = remember(k.dati, c.liste) { k.dati?.let { ordinate(c, it) } }
  Cartina(stato, t("Tutte le tracce del giorno"), Modifier.fillMaxWidth().height(320.dp).clip(BORDO), ferma = true, tocco = { _, _ -> c.apri(Pagina.ROTTE, giorno) }) { q -> if (r != null) rotte(c, r, q, null, emptySet()) }
  Nota(k.errore?.message ?: r?.let { riassunto(it) } ?: t("Caricamento"), Modifier.padding(top = 6.dp))
}

class ModelloRotte(ambito: CoroutineScope, c: Centro, giorno: String) {
  val rotte = Carico(ambito, c) { c.api.leggi<Rotte>("diario_cartina", "giorno" to giorno) }.apply { riprendi(c.rotteViste?.takeIf { it.first == giorno }?.second) }
  val stato = StatoCartina().apply { inquadra(CORNICE) }
}

/** La cartina grande: si sposta, si ingrandisce, e toccando una traccia si sa di chi è. */
@Composable
fun SchermoRotte(c: Centro, v: Voce, indietro: (() -> Unit)?) = Column(Modifier.fillMaxSize()) {
  val m = v.modello { a -> ModelloRotte(a, c, v.dest.arg) }
  val k = m.rotte
  val stato = m.stato
  LaunchedEffect(k) { k.caricaSeServe(3_600_000) }
  val r = remember(k.dati, c.liste) { k.dati?.let { ordinate(c, it) } }
  var scelta by remember { mutableStateOf<Any?>(null) }
  var spente by remember { mutableStateOf(emptySet<String?>()) }
  Testata(t("Le rotte del giorno"), giornoLungo(v.dest.arg), indietro)
  Box(Modifier.weight(1f)) {
    Cartina(stato, t("Tutte le tracce del giorno"), Modifier.fillMaxSize(), tocco = { p, q -> scelta = r?.let { vicina(it, q, p, spente) } }) { q -> if (r != null) rotte(c, r, q, scelta, spente) }
    Box(Modifier.align(Alignment.BottomCenter).padding(8.dp)) {
      val x = scelta
      when {
        k.errore != null && r == null -> Avvertenza(k.errore?.message ?: "", t("Riprova")) { k.carica() }
        x is VoloGiorno -> Cartellino(c, x.nome, x.modello, x.lista, ora(x.inizio) + "–" + ora(x.fine), x.hex, { c.suMappa(Fuoco(x.hex, x.nome, x.cs, ore = 0, da = x.inizio - 60, a = x.fine + 60)) }) { scelta = null }
        x is PuntoGiorno -> Cartellino(c, x.nome, x.modello, x.lista, ora(x.t), x.hex, null) { scelta = null }
        r != null -> Riquadro {
          Nota(riassunto(r) + if (r.voli.isNotEmpty()) " " + t("Tocca una traccia per sapere di chi è.") else "")
          val gruppi = (r.voli.map { it.lista } + r.punti.map { it.lista }).groupingBy { it }.eachCount().toList().sortedByDescending { it.second }
          // una riga che scorre: la cartina deve restare scoperta. Toccando un gruppo si nasconde o torna
          if (gruppi.size > 1) Row(Modifier.horizontalScroll(rememberScrollState())) {
            gruppi.forEach { (l, n) ->
              val nome = if (l == null) t("Militari") else c.liste.firstOrNull { it.nome == l }?.etichetta ?: l
              Box(Modifier.heightIn(min = 48.dp).toggleable(l !in spente, role = Role.Checkbox, onValueChange = { spente = if (it) spente - l else spente + l }).alpha(if (l in spente) 0.4f else 1f), contentAlignment = Alignment.Center) { VoceLegenda(colore(c, l), "$nome $n") }
            }
          }
        }
        else -> Attesa()
      }
    }
  }
}

@Composable
private fun Cartellino(c: Centro, nome: String, modello: String?, lista: String?, quando: String, hex: String, mappa: (() -> Unit)?, chiudi: () -> Unit) = Riquadro {
  Row(verticalAlignment = Alignment.CenterVertically) {
    Column(Modifier.weight(1f)) {
      Text(nome, color = Colori.Titolo, fontFamily = Mono, fontSize = 17.sp, fontWeight = FontWeight.Bold)
      Nota(listOfNotNull(modello, quando).joinToString(" · "))
    }
    Icona(AppIcons.Close, t("Chiudi"), chiudi)
  }
  if (lista != null) Pillole { PillolaLista(c, lista) }
  Row(Modifier.padding(top = 8.dp)) {
    Button({ c.scheda(hex) }) { Text(t("Scheda")) }
    if (mappa != null) OutlinedButton(mappa, Modifier.padding(start = 8.dp)) { Text(t("Sulla mappa")) }
  }
}

/** La traccia o il punto più vicino al dito, entro 24 dp; a parità vince chi è disegnato sopra. */
fun vicina(r: Rotte, q: Quadro, p: Offset, spente: Set<String?> = emptySet()): Any? {
  var meglio: Any? = null
  var d = 24 * q.d
  for (x in r.punti) if (x.lista !in spente) (q.punto(x.lat, x.lon) - p).getDistance().let { if (it <= d) { d = it; meglio = x } }
  for (v in r.voli) if (v.lista !in spente) for (tr in v.tratti) {
    var a: Offset? = null
    for (y in tr) { val b = q.punto(y[0], y[1]); distanzaDalTratto(p, a ?: b, b).let { if (it <= d) { d = it; meglio = v } }; a = b }
  }
  return meglio
}
fun distanzaDalTratto(p: Offset, a: Offset, b: Offset): Float {
  val ab = b - a; val l = ab.getDistanceSquared()
  if (l == 0f) return (p - a).getDistance()
  val k = (((p.x - a.x) * ab.x + (p.y - a.y) * ab.y) / l).coerceIn(0f, 1f)
  return (p - Offset(a.x + ab.x * k, a.y + ab.y * k)).getDistance()
}
