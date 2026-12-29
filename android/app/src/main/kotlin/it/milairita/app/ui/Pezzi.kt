package it.milairita.app.ui

import androidx.compose.material3.DropdownMenuItem
import androidx.compose.material3.DropdownMenu
import android.content.ActivityNotFoundException
import android.content.Context
import android.content.Intent
import android.net.Uri
import androidx.browser.customtabs.CustomTabColorSchemeParams
import androidx.browser.customtabs.CustomTabsIntent
import androidx.compose.foundation.Image
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.horizontalScroll
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.ExperimentalLayoutApi
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.RowScope
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.LazyListScope
import androidx.compose.foundation.lazy.LazyListState
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.FilterChip
import androidx.compose.material3.FilterChipDefaults
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Text
import androidx.compose.material3.pulltorefresh.PullToRefreshBox
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.ImageBitmap
import androidx.compose.ui.graphics.toArgb
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.compose.LocalLifecycleOwner
import androidx.lifecycle.repeatOnLifecycle
import it.milairita.app.AppIcons
import it.milairita.app.Carico
import it.milairita.app.Centro
import it.milairita.app.app
import it.milairita.app.bandiera
import it.milairita.app.nomePaese
import it.milairita.app.ora
import it.milairita.app.t
import it.milairita.app.ui.theme.Colori
import it.milairita.app.ui.theme.Mono
import kotlinx.coroutines.delay

// I pezzi con cui sono fatte tutte le pagine.

val BORDO = RoundedCornerShape(6.dp)

@Composable
fun Testata(titolo: String, sotto: String? = null, indietro: (() -> Unit)? = null, azioni: @Composable RowScope.() -> Unit = {}) {
  Row(Modifier.fillMaxWidth().background(Colori.Pannello).padding(start = if (indietro == null) 16.dp else 4.dp, end = 4.dp).heightIn(min = 56.dp), verticalAlignment = Alignment.CenterVertically) {
    if (indietro != null) Icona(AppIcons.Back, t("Indietro"), indietro)
    Column(Modifier.weight(1f).padding(vertical = 6.dp)) {
      Text(titolo, Modifier.semantics { heading() }, color = Colori.Titolo, fontSize = 19.sp, fontWeight = FontWeight.SemiBold, maxLines = 1, overflow = TextOverflow.Ellipsis)
      if (sotto != null) Text(sotto, color = Colori.Tenue, fontSize = 12.sp, lineHeight = 15.sp, maxLines = 1, overflow = TextOverflow.Ellipsis)
    }
    azioni()
  }
}

@Composable
fun Icona(icona: ImageVector, descrizione: String, onClick: () -> Unit, colore: Color = Colori.Testo, attiva: Boolean = true) =
  IconButton(onClick, enabled = attiva) { Icon(icona, descrizione, tint = if (attiva) colore else Colori.BordoForte) }

/** I tre puntini e il loro menu, che si apre sotto l'icona perché sta nella stessa scatola. A ogni voce il menu si chiude. */
@Composable
fun MenuAzioni(voci: @Composable (voce: @Composable (String, () -> Unit) -> Unit) -> Unit) = Box {
  var aperto by remember { mutableStateOf(false) }
  Icona(AppIcons.More, t("Altre azioni"), { aperto = true })
  DropdownMenu(aperto, { aperto = false }, containerColor = Colori.Pannello2) {
    voci { nome, f -> DropdownMenuItem({ Text(nome) }, { aperto = false; f() }) }
  }
}

/** Una pagina a elenco: testata, trascina per aggiornare, attesa ed errori già gestiti. */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun <T> Elenco(
  carico: Carico<T>, titolo: String, sotto: String? = null, indietro: (() -> Unit)? = null, azioni: @Composable RowScope.() -> Unit = {},
  filtri: (@Composable () -> Unit)? = null, stato: LazyListState = rememberLazyListState(), contenuto: LazyListScope.(T) -> Unit,
) {
  LaunchedEffect(Unit) { carico.caricaSeServe() }
  Column(Modifier.fillMaxSize()) {
    Testata(titolo, sotto, indietro, azioni)
    filtri?.invoke()
    SottileAttesa(carico.inCorso && carico.dati != null)
    PullToRefreshBox(isRefreshing = false, onRefresh = { carico.carica() }, Modifier.weight(1f)) {
      val d = carico.dati
      LazyColumn(Modifier.fillMaxSize(), stato, contentPadding = PaddingValues(12.dp, 10.dp, 12.dp, 24.dp), verticalArrangement = Arrangement.spacedBy(10.dp)) {
        carico.errore?.let { e -> item(key = "errore") { Avvertenza(e.message ?: "", t("Riprova")) { carico.carica() } } }
        if (carico.copia) item(key = "copia") { Avvertenza(t("Il server non risponde: questa è la copia delle %s.", ora(carico.istante / 1000)), t("Riprova")) { carico.carica() } }
        if (d == null && carico.errore == null) item(key = "attesa") { Attesa() }
        if (d != null) contenuto(d)
      }
    }
  }
}

@Composable
fun SottileAttesa(si: Boolean) =
  if (si) LinearProgressIndicator(Modifier.fillMaxWidth().height(2.dp), color = Colori.Ambra, trackColor = Color.Transparent) else Spacer(Modifier.height(2.dp))

@Composable
fun Attesa() = Box(Modifier.fillMaxWidth().padding(48.dp), Alignment.Center) { CircularProgressIndicator(Modifier.size(32.dp).semantics { contentDescription = t("Caricamento") }, color = Colori.Ambra, strokeWidth = 3.dp) }

@Composable
fun Avvertenza(testo: String, bottone: String? = null, onClick: () -> Unit = {}) =
  Row(Modifier.fillMaxWidth().clip(BORDO).background(Color(0xFF2A2012)).border(1.dp, Color(0xFF6B4A1B), BORDO).padding(12.dp, 8.dp), verticalAlignment = Alignment.CenterVertically) {
    Text(testo, Modifier.weight(1f), color = Color(0xFFF6D9A8), fontSize = 13.sp, lineHeight = 18.sp)
    if (bottone != null) OutlinedButton(onClick, Modifier.padding(start = 8.dp)) { Text(bottone, color = Colori.Ambra) }
  }

@Composable
fun Vuoto(testo: String) = Text(testo, Modifier.fillMaxWidth().padding(24.dp), color = Colori.Tenue, fontSize = 14.sp, textAlign = TextAlign.Center)

/** Un riquadro con il suo titolo. */
@Composable
fun Riquadro(titolo: String? = null, modifier: Modifier = Modifier, azione: (@Composable () -> Unit)? = null, contenuto: @Composable ColumnScope.() -> Unit) =
  Column(modifier.fillMaxWidth().clip(BORDO).background(Colori.Pannello).border(1.dp, Colori.Bordo, BORDO).padding(12.dp)) {
    if (titolo != null) Row(Modifier.fillMaxWidth().padding(bottom = 8.dp), verticalAlignment = Alignment.CenterVertically) {
      Text(titolo, Modifier.weight(1f).semantics { heading() }, color = Colori.Titolo, fontSize = 15.sp, fontWeight = FontWeight.SemiBold)
      azione?.invoke()
    }
    contenuto()
  }

@Composable
fun Nota(testo: String, modifier: Modifier = Modifier) = Text(testo, modifier, color = Colori.Tenue, fontSize = 12.sp, lineHeight = 16.sp)

/** Un numero con la sua etichetta. */
@Composable
fun Numero(valore: String, etichetta: String, modifier: Modifier = Modifier, colore: Color = Colori.Titolo) =
  Column(modifier.padding(end = 14.dp, bottom = 6.dp)) {
    Text(valore, color = colore, fontSize = 20.sp, lineHeight = 24.sp, fontWeight = FontWeight.SemiBold, maxLines = 1)
    Text(etichetta, color = Colori.Tenue, fontSize = 12.sp, lineHeight = 15.sp)
  }

@OptIn(ExperimentalLayoutApi::class)
@Composable
fun Numeri(vararg n: Pair<String, String?>) = FlowRow(Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.spacedBy(10.dp), verticalArrangement = Arrangement.spacedBy(6.dp)) {
  n.forEach { (e, v) -> if (v != null) Numero(v, e, Modifier.width(100.dp)) }
}

@Composable
fun Pillola(testo: String, colore: Color = Colori.Tenue, pieno: Boolean = false) =
  Text(testo, Modifier.clip(RoundedCornerShape(4.dp)).background(if (pieno) colore else colore.copy(alpha = 0.14f)).padding(6.dp, 1.dp), color = if (pieno) Colori.Fondo else colore, fontSize = 11.sp, lineHeight = 15.sp, fontWeight = FontWeight.Medium, maxLines = 1, overflow = TextOverflow.Ellipsis)

@Composable
fun PillolaRarita(r: String) { if (r != "Common") Pillola(r, Colori.rarita(r)) }

/** La lista d'interesse di un velivolo, nel colore che ha sul sito. */
@Composable
fun PillolaLista(c: Centro, lista: String?, interesse: Boolean = true) {
  if (lista == null) return
  val l = c.liste.firstOrNull { it.nome == lista }
  Pillola((if (interesse) "◆ " else "◈ ") + (l?.etichetta ?: lista), Colori.daTesto(l?.colore) ?: Colori.Ciano)
}

/** Scelta unica in una riga che scorre: periodi, tipi, ordini. */
@Composable
fun <T> Scelte(voci: List<Pair<T, String>>, scelta: T, modifier: Modifier = Modifier, rientro: Int = 12, onScelta: (T) -> Unit) =
  Row(modifier.horizontalScroll(rememberScrollState()).padding(horizontal = rientro.dp), horizontalArrangement = Arrangement.spacedBy(6.dp)) {
    voci.forEach { (v, nome) -> Chip(nome, v == scelta) { onScelta(v) } }
  }

@Composable
fun Chip(testo: String, acceso: Boolean, onClick: () -> Unit) = FilterChip(
  acceso, onClick, { Text(testo, fontSize = 13.sp) }, shape = BORDO,
  colors = FilterChipDefaults.filterChipColors(containerColor = Colori.Pannello, labelColor = Colori.Testo, selectedContainerColor = Color(0xFF33260F), selectedLabelColor = Colori.Ambra),
  border = FilterChipDefaults.filterChipBorder(true, acceso, borderColor = Colori.Bordo, selectedBorderColor = Color(0xFF6B4A1B), selectedBorderWidth = 1.dp),
)

/** Un colore e il suo significato: le legende della cartina. */
@Composable
fun VoceLegenda(colore: Color, testo: String) = Row(verticalAlignment = Alignment.CenterVertically) {
  Box(Modifier.size(10.dp).clip(RoundedCornerShape(2.dp)).background(colore)); Text(testo, Modifier.padding(start = 6.dp, end = 12.dp), color = Colori.Tenue, fontSize = 12.sp)
}

fun periodi(vararg g: Int): List<Pair<Int, String>> = g.map { it to when (it) { 0 -> t("Sempre"); 1 -> t("24 ore"); 365 -> t("1 anno"); else -> t("%d giorni", it) } }

/**
 * La riga di un velivolo, uguale ovunque: chi è, cosa si sa, quando. Il nome prende tutto lo
 * spazio che c'è; bandiera, marche e modello stanno sotto.
 */
@Composable
fun RigaVelivolo(
  nome: String, paese: String?, dettagli: List<String?>, destra: String? = null, destraSotto: String? = null, vivo: Boolean = false, segno: String? = null, sigla: Boolean = true,
  pillole: (@Composable () -> Unit)? = null, onClick: () -> Unit,
) = Row(
  Modifier.fillMaxWidth().clip(BORDO).background(Colori.Pannello).border(1.dp, Colori.Bordo, BORDO).clickable(onClick = onClick).padding(12.dp, 9.dp), verticalAlignment = Alignment.CenterVertically,
) {
  if (paese != null) Text(bandiera(paese), Modifier.padding(end = 10.dp).semantics { contentDescription = nomePaese(paese) }, fontSize = 20.sp)
  Column(Modifier.weight(1f), verticalArrangement = Arrangement.spacedBy(2.dp)) {
    Row(verticalAlignment = Alignment.CenterVertically) {
      if (sigla) Text(nome, color = Colori.Titolo, fontFamily = Mono, fontSize = 15.sp, fontWeight = FontWeight.Bold, maxLines = 1, overflow = TextOverflow.Ellipsis)
      else Text(nome, color = Colori.Titolo, fontSize = 14.sp, lineHeight = 18.sp, fontWeight = FontWeight.SemiBold, maxLines = 2, overflow = TextOverflow.Ellipsis)
      if (segno != null) Text(" $segno", fontSize = 13.sp)
    }
    Text(dettagli.filterNot { it.isNullOrEmpty() }.joinToString(" · "), color = Colori.Tenue, fontSize = 13.sp, lineHeight = 17.sp, maxLines = 2, overflow = TextOverflow.Ellipsis)
    pillole?.invoke()
  }
  Column(Modifier.padding(start = 8.dp), horizontalAlignment = Alignment.End) {
    if (destra != null) Text(destra, color = if (vivo) Colori.Verde else Colori.Testo, fontSize = 13.sp, fontWeight = if (vivo) FontWeight.SemiBold else FontWeight.Normal)
    if (destraSotto != null) Text(destraSotto, color = Colori.Tenue, fontSize = 12.sp)
  }
}

@OptIn(ExperimentalLayoutApi::class)
@Composable
fun Pillole(contenuto: @Composable () -> Unit) = FlowRow(Modifier.padding(top = 2.dp), horizontalArrangement = Arrangement.spacedBy(5.dp), verticalArrangement = Arrangement.spacedBy(4.dp)) { contenuto() }

/** Una riga semplice «cosa — valore», toccabile o no. */
@Composable
fun RigaDato(cosa: String, valore: String, onClick: (() -> Unit)? = null) = Row(
  Modifier.fillMaxWidth().then(if (onClick != null) Modifier.clickable(onClick = onClick) else Modifier).padding(vertical = 5.dp), verticalAlignment = Alignment.CenterVertically,
) {
  Text(cosa, Modifier.weight(1f), color = Colori.Testo, fontSize = 14.sp, lineHeight = 18.sp)
  Text(valore, Modifier.padding(start = 12.dp), color = if (onClick != null) Colori.Ciano else Colori.Titolo, fontSize = 14.sp, textAlign = TextAlign.End)
}

/** Un'immagine dal server o da un sito di foto; niente se non c'è. */
@Composable
fun FotoWeb(url: String?, descrizione: String?, modifier: Modifier = Modifier, lato: Dp = 400.dp, scala: ContentScale = ContentScale.Fit, seManca: @Composable () -> Unit = {}) {
  val ctx = LocalContext.current
  var img by remember(url) { mutableStateOf<ImageBitmap?>(null) }
  var manca by remember(url) { mutableStateOf(url == null) }
  val px = with(androidx.compose.ui.platform.LocalDensity.current) { lato.roundToPx() }
  LaunchedEffect(url) { if (url != null && img == null) { img = ctx.app.immagini.prendi(url, px); manca = img == null } }
  val i = img
  if (i != null) Image(i, descrizione, modifier, contentScale = scala) else if (manca) seManca() else Box(modifier.background(Colori.Pannello2))
}

/** Ripete [cosa] ogni [ogniMs] finché la pagina è davanti agli occhi: in tasca l'app non chiede nulla. */
@Composable
fun Ogni(ogniMs: Long, chiave: Any? = Unit, cosa: () -> Unit) {
  val vita = LocalLifecycleOwner.current.lifecycle
  LaunchedEffect(chiave, ogniMs) { vita.repeatOnLifecycle(Lifecycle.State.RESUMED) { while (true) { delay(ogniMs); cosa() } } }
}

/** Una pagina web in una scheda del browser: solo http e https. */
fun apriWeb(ctx: Context, url: String) {
  val u = Uri.parse(url)
  if (u.scheme != "https" && u.scheme != "http") return
  try {
    CustomTabsIntent.Builder().setDefaultColorSchemeParams(CustomTabColorSchemeParams.Builder().setToolbarColor(Colori.Pannello.toArgb()).build()).setShowTitle(true).build().launchUrl(ctx, u)
  } catch (_: ActivityNotFoundException) {
    runCatching { ctx.startActivity(Intent(Intent.ACTION_VIEW, u)) }
  }
}

@Composable
fun TestoTenue(testo: String, modifier: Modifier = Modifier) = Text(testo, modifier, color = Colori.Tenue, style = MaterialTheme.typography.bodyMedium)
