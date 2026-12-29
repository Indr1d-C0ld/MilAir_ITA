package it.milairita.app.ui

import androidx.activity.compose.BackHandler
import androidx.compose.foundation.background
import androidx.compose.foundation.gestures.Orientation
import androidx.compose.foundation.gestures.draggable
import androidx.compose.foundation.gestures.rememberDraggableState
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxWithConstraints
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.consumeWindowInsets
import androidx.compose.foundation.layout.displayCutout
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.imePadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.safeDrawing
import androidx.compose.foundation.layout.union
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.windowInsetsPadding
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.Badge
import androidx.compose.material3.BadgedBox
import androidx.compose.material3.Button
import androidx.compose.material3.Icon
import androidx.compose.material3.NavigationBar
import androidx.compose.material3.NavigationBarItem
import androidx.compose.material3.NavigationBarItemDefaults
import androidx.compose.material3.NavigationRail
import androidx.compose.material3.NavigationRailItem
import androidx.compose.material3.NavigationRailItemDefaults
import androidx.compose.material3.Scaffold
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableFloatStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveableStateHolder
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import it.milairita.app.AppIcons
import it.milairita.app.Centro
import it.milairita.app.Dest
import it.milairita.app.MainActivity
import it.milairita.app.Pagina
import it.milairita.app.Voce
import it.milairita.app.t
import it.milairita.app.ui.theme.Colori

@Composable
fun MilAir(c: Centro, attivita: MainActivity) {
  val avvisi = remember { SnackbarHostState() }
  LaunchedEffect(c.messaggio) { c.messaggio?.let { m -> c.messaggio = null; avvisi.showSnackbar(m) } }
  LaunchedEffect(c.monitor) { attivita.barreDiSistema(!c.monitor); attivita.schermoAcceso(c.monitor || c.prefs.keepScreenOn) }
  LaunchedEffect(c.bloccato) { attivita.riservato(c.prefs.biometric) }
  LaunchedEffect(c.utente != null) { if (c.utente != null) attivita.chiediPermessoNotifiche() }
  Ogni(60_000) { c.aggiornaStato() }

  if (c.bloccato) { Blocco(attivita); return }
  if (!c.configurato) {
    Scaffold(containerColor = Colori.Fondo, contentWindowInsets = WindowInsets.safeDrawing, snackbarHost = { SnackbarHost(avvisi) }) { p -> Box(Modifier.padding(p).consumeWindowInsets(p).imePadding()) { Benvenuto(c) } }
    return
  }
  BackHandler(enabled = c.puoTornare) { c.indietro() }

  BoxWithConstraints(Modifier.fillMaxSize().background(Colori.Fondo)) {
    val largo = maxWidth >= 840.dp && c.prefs.splitEnabled
    val rotaia = maxWidth >= 600.dp
    Scaffold(
      containerColor = Colori.Fondo, contentWindowInsets = if (c.monitor) WindowInsets.displayCutout else WindowInsets.safeDrawing.union(WindowInsets.displayCutout),
      snackbarHost = { SnackbarHost(avvisi) },
      bottomBar = { if (!rotaia && !c.monitor) BarraSotto(c) },
    ) { p ->
      Row(Modifier.fillMaxSize().padding(p).consumeWindowInsets(p).imePadding()) {
        if (rotaia && !c.monitor) Rotaia(c)
        Pagine(c, attivita, largo, Modifier.weight(1f))
      }
    }
  }
}

/**
 * Le pagine aperte. Sugli schermi larghi due affiancate: l'elenco da cui si viene e quello che si è
 * aperto; con un elenco solo, a destra c'è la mappa.
 */
@Composable
private fun Pagine(c: Centro, attivita: MainActivity, largo: Boolean, modifier: Modifier) {
  val pagine = rememberSaveableStateHolder()
  @Composable fun mostra(v: Voce, solo: Boolean) = key(v) { pagine.SaveableStateProvider("${c.generazione} ${c.scheda} ${v.dest}") { Pagina(c, attivita, v, if (solo && c.puoTornareDa(v)) ({ c.indietro() }) else null) } }
  val pila = c.pila
  val cima = pila.last()
  if (!largo || (pila.size == 1 && cima.dest.pagina == Pagina.MAPPA) || c.monitor) { Box(modifier) { mostra(cima, true) }; return }

  var quota by remember { mutableFloatStateOf(c.prefs.splitRatio) }
  BoxWithConstraints(modifier) {
    val tutto = with(LocalDensity.current) { maxWidth.toPx() }
    Row(Modifier.fillMaxSize()) {
      Box(Modifier.weight(quota).fillMaxHeight()) { mostra(if (pila.size > 1) pila[pila.size - 2] else cima, pila.size > 2) }
      Box(
        Modifier.width(14.dp).fillMaxHeight().background(Colori.Fondo)
          .draggable(rememberDraggableState { quota = (quota + it / tutto).coerceIn(0.28f, 0.72f) }, Orientation.Horizontal, onDragStopped = { c.prefs.splitRatio = quota }),
        Alignment.Center,
      ) { Box(Modifier.width(4.dp).height(44.dp).clip(RoundedCornerShape(2.dp)).background(Colori.BordoForte)) }
      Box(Modifier.weight(1f - quota).fillMaxHeight()) {
        if (pila.size > 1) mostra(cima, true)
        else pagine.SaveableStateProvider("${c.generazione} accanto") { val v = remember(c.generazione) { Voce(Dest(Pagina.MAPPA)) }; SchermoMappa(c, v.modello { ModelloMappa(c, it) }, null) }
      }
    }
  }
}

private fun Centro.puoTornareDa(v: Voce) = pila.size > 1 && pila.first() !== v

@Composable
private fun Pagina(c: Centro, attivita: MainActivity, v: Voce, indietro: (() -> Unit)?) = when (v.dest.pagina) {
  Pagina.ADESSO -> SchermoAdesso(c, v.modello { ModelloAdesso(c, it) })
  Pagina.MAPPA -> SchermoMappa(c, v.modello { ModelloMappa(c, it) }, indietro)
  Pagina.CONTATTI -> SchermoContatti(c, v.modello { ModelloContatti(c, it) })
  Pagina.AVVISI -> SchermoAvvisi(c, v.modello { ModelloAvvisi(c, it) })
  Pagina.ALTRO -> SchermoAltro(c)
  Pagina.SCHEDA -> SchermoScheda(c, v.modello { ModelloScheda(c, it, v.dest.arg) }, indietro)
  Pagina.DIARIO -> SchermoDiario(c, v.modello { ModelloDiario(c, it) }, indietro)
  Pagina.GIORNO -> SchermoGiorno(c, v, indietro)
  Pagina.ROTTE -> SchermoRotte(c, v, indietro)
  Pagina.STATISTICHE -> SchermoStatistiche(c, v, indietro)
  Pagina.SCHEMI -> SchermoSchemi(c, v, indietro)
  Pagina.BASI -> SchermoBasi(c, v, indietro)
  Pagina.GPS -> SchermoGps(c, v, indietro)
  Pagina.ANOMALIE -> SchermoAnomalie(c, v, indietro)
  Pagina.CAMPO -> SchermoCampo(c, v, indietro)
  Pagina.STAZIONE -> SchermoStazione(c, v, indietro)
  Pagina.PREFERITI -> SchermoPreferiti(c, v, indietro)
  Pagina.DISPOSITIVI -> SchermoDispositivi(c, v, indietro)
  Pagina.IMPOSTAZIONI -> SchermoImpostazioni(c, attivita, indietro)
  Pagina.ACCESSO -> SchermoAccesso(c, indietro)
}

private class VoceBarra(val pagina: Pagina, val nome: String, val icona: androidx.compose.ui.graphics.vector.ImageVector)
private fun vociBarra() = listOf(
  VoceBarra(Pagina.ADESSO, t("Adesso"), AppIcons.Plane), VoceBarra(Pagina.MAPPA, t("Mappa"), AppIcons.Map), VoceBarra(Pagina.CONTATTI, t("Contatti"), AppIcons.List),
  VoceBarra(Pagina.AVVISI, t("Avvisi"), AppIcons.Bell), VoceBarra(Pagina.ALTRO, t("Altro"), AppIcons.Menu),
)

@Composable
private fun IconaBarra(c: Centro, v: VoceBarra) = BadgedBox({
  if (v.pagina == Pagina.AVVISI && c.nonLetti > 0) Badge(containerColor = Colori.Rosso, contentColor = Colori.Fondo) { Text(if (c.nonLetti > 99) "99+" else "${c.nonLetti}") }
}) { Icon(v.icona, null) }

@Composable
private fun BarraSotto(c: Centro) = NavigationBar(containerColor = Colori.Pannello) {
  vociBarra().forEach { v ->
    NavigationBarItem(c.scheda == v.pagina, { c.vai(v.pagina) }, { IconaBarra(c, v) }, label = { Text(v.nome, fontSize = 12.sp, maxLines = 1) },
      colors = NavigationBarItemDefaults.colors(Colori.Ambra, Colori.Ambra, indicatorColor = androidx.compose.ui.graphics.Color(0xFF33260F), unselectedIconColor = Colori.Tenue, unselectedTextColor = Colori.Tenue))
  }
}

@Composable
private fun Rotaia(c: Centro) = NavigationRail(containerColor = Colori.Pannello, windowInsets = WindowInsets(0)) {
  Column(Modifier.fillMaxHeight(), verticalArrangement = Arrangement.spacedBy(6.dp, Alignment.CenterVertically)) {
    vociBarra().forEach { v ->
      NavigationRailItem(c.scheda == v.pagina, { c.vai(v.pagina) }, { IconaBarra(c, v) }, label = { Text(v.nome, fontSize = 12.sp) },
        colors = NavigationRailItemDefaults.colors(Colori.Ambra, Colori.Ambra, indicatorColor = androidx.compose.ui.graphics.Color(0xFF33260F), unselectedIconColor = Colori.Tenue, unselectedTextColor = Colori.Tenue))
    }
  }
}

@Composable
private fun Blocco(attivita: MainActivity) {
  LaunchedEffect(Unit) { attivita.sblocca() }
  Column(Modifier.fillMaxSize().background(Colori.Fondo).windowInsetsPadding(WindowInsets.safeDrawing), Arrangement.Center, Alignment.CenterHorizontally) {
    Text("MilAir ITA", color = Colori.Titolo, fontSize = 24.sp)
    TestoTenue(t("L'app è bloccata."), Modifier.padding(12.dp))
    Button({ attivita.sblocca() }) { Text(t("Sblocca")) }
  }
}
