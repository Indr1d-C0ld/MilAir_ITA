package it.milairita.app.ui

import android.view.ViewGroup
import androidx.activity.compose.BackHandler
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.gestures.detectHorizontalDragGestures
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxWithConstraints
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.horizontalScroll
import androidx.compose.foundation.layout.navigationBarsPadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.safeDrawing
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.windowInsetsPadding
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Badge
import androidx.compose.material3.BadgedBox
import androidx.compose.material3.Button
import androidx.compose.material3.Checkbox
import androidx.compose.material3.DropdownMenu
import androidx.compose.material3.DropdownMenuItem
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.FilledTonalIconButton
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.IconButtonDefaults
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.ListItem
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.ModalBottomSheet
import androidx.compose.material3.NavigationBar
import androidx.compose.material3.NavigationBarItem
import androidx.compose.material3.NavigationRail
import androidx.compose.material3.NavigationRailItem
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.material3.TopAppBar
import androidx.compose.material3.TopAppBarDefaults
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.platform.LocalConfiguration
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import androidx.compose.ui.viewinterop.AndroidView
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.compose.LocalLifecycleOwner
import androidx.lifecycle.repeatOnLifecycle
import it.milairita.app.AppController
import it.milairita.app.Lingua
import it.milairita.app.t
import it.milairita.app.AppIcons
import it.milairita.app.Page
import it.milairita.app.Pages
import it.milairita.app.WebPane
import kotlinx.coroutines.delay

@Composable
fun MilAirApp(c: AppController) {
  Surface(Modifier.fillMaxSize(), color = MaterialTheme.colorScheme.background) {
    when {
      c.baseUrl.isBlank() -> SetupScreen(c)
      else -> MainScreen(c)
    }
    if (c.showSettings) SettingsDialog(c)
    if (c.locked) LockScreen(c)
  }
}

@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun MainScreen(c: AppController) {
  val cfg = LocalConfiguration.current
  val useRail = cfg.screenWidthDp >= 600 && cfg.screenHeightDp >= 480
  val canSplit = cfg.screenWidthDp >= 720
  val split = canSplit && c.splitEnabled
  c.splitActive = split

  LaunchedEffect(c.baseUrl) { c.ensureStarted() }
  LaunchedEffect(c.site.loggedIn) { if (c.site.loggedIn) c.activity.requestNotificationPermissionIfNeeded() }
  LaunchedEffect(split) { if (split) c.ensureSecondaryLoaded() }
  LaunchedEffect(c.keepScreenOn, c.fullscreen) { c.activity.setKeepScreenOn(c.keepScreenOn || c.fullscreen) }
  LaunchedEffect(c.fullscreen) { c.activity.setMonitorMode(c.fullscreen) }

  // Badge alert aggiornato ogni minuto mentre l'app è in primo piano.
  val lifecycle = LocalLifecycleOwner.current.lifecycle
  LaunchedEffect(c.baseUrl, c.site.loggedIn) {
    lifecycle.repeatOnLifecycle(Lifecycle.State.STARTED) {
      while (true) {
        delay(60_000)
        if (c.site.loggedIn) c.refreshAlerts()
      }
    }
  }

  BackHandler(enabled = c.fullscreen || c.primary.canGoBack) {
    if (c.fullscreen) c.fullscreen = false else c.primary.goBack()
  }

  var showMore by remember { mutableStateOf(false) }
  val navPages = navPages(useRail, c)
  val current = Pages.byUrl(c.primary.url, c.site)
  val moreSelected = current != null && current !in navPages

  val rootMod = if (c.fullscreen) Modifier.fillMaxSize() else Modifier.fillMaxSize().windowInsetsPadding(WindowInsets.safeDrawing)
  Row(rootMod) {
    if (useRail && !c.fullscreen) {
      NavigationRail(windowInsets = WindowInsets(0)) {
        Column(Modifier.verticalScroll(rememberScrollState()), horizontalAlignment = Alignment.CenterHorizontally) {
          navPages.forEach { p ->
            NavigationRailItem(
              selected = current == p,
              onClick = { c.openPath(p.path) },
              icon = { PageIcon(p, c) },
              label = { Text(Pages.title(p, c.site), maxLines = 1, fontSize = 11.sp) },
            )
          }
          NavigationRailItem(
            selected = moreSelected,
            onClick = { showMore = true },
            icon = { Text("☰", fontSize = 20.sp) },
            label = { Text(t("Altro"), fontSize = 11.sp) },
          )
        }
      }
    }
    Column(Modifier.weight(1f)) {
      if (!c.fullscreen) TopBar(c, current, canSplit)
      val loading = c.primary.progress < 100 || (split && c.secondary.progress < 100)
      if (loading && !c.fullscreen) {
        LinearProgressIndicator(Modifier.fillMaxWidth().height(2.dp))
      } else if (!c.fullscreen) {
        Spacer(Modifier.height(2.dp))
      }
      Box(Modifier.weight(1f).fillMaxWidth()) {
        Panes(c, split)
        if (c.fullscreen) {
          FilledTonalIconButton(
            onClick = { c.fullscreen = false },
            modifier = Modifier.align(Alignment.BottomEnd).padding(16.dp).size(44.dp),
            colors = IconButtonDefaults.filledTonalIconButtonColors(
              containerColor = MaterialTheme.colorScheme.secondaryContainer.copy(alpha = 0.6f)
            ),
          ) { Icon(AppIcons.FullscreenExit, t("Esci da modalità monitor")) }
        }
      }
      if (!useRail && !c.fullscreen) {
        NavigationBar(windowInsets = WindowInsets(0)) {
          navPages.forEach { p ->
            NavigationBarItem(
              selected = current == p,
              onClick = { c.openPath(p.path) },
              icon = { PageIcon(p, c) },
              label = { Text(Pages.title(p, c.site), maxLines = 1, overflow = TextOverflow.Ellipsis, fontSize = 11.sp) },
            )
          }
          NavigationBarItem(
            selected = moreSelected,
            onClick = { showMore = true },
            icon = { BadgedBox(badge = { if (c.alertCount > 0 && Pages.ALERT !in navPages) Badge() }) { Text("☰", fontSize = 20.sp) } },
            label = { Text(t("Altro"), fontSize = 11.sp) },
          )
        }
      }
    }
  }

  if (showMore) MoreSheet(c, navPages, current) { showMore = false }
  if (c.showSearch) SearchDialog(c)
}

/** Voci fisse della barra: poche su telefono, quasi tutte sulla rail del tablet. */
private fun navPages(rail: Boolean, c: AppController): List<Page> {
  val s = c.site
  val list = if (rail) {
    listOf(Pages.TABELLA, Pages.MAPPA, Pages.HEATMAP, Pages.STATS, Pages.DIARIO, Pages.SCHEMI, Pages.FAVORITI, Pages.NOTIZIE, Pages.ALERT)
  } else {
    val fourth = listOf(Pages.ALERT, Pages.NOTIZIE, Pages.HEATMAP).first { Pages.visible(it, s) }
    listOf(Pages.TABELLA, Pages.MAPPA, Pages.STATS, fourth)
  }
  return list.filter { Pages.visible(it, s) }
}

@Composable
private fun PageIcon(p: Page, c: AppController) {
  BadgedBox(badge = {
    if (p == Pages.ALERT && c.alertCount > 0) Badge { Text(if (c.alertCount > 99) "99+" else "${c.alertCount}") }
  }) {
    Text(p.emoji, fontSize = 20.sp)
  }
}

@OptIn(ExperimentalMaterial3Api::class)
@Composable
private fun TopBar(c: AppController, current: Page?, canSplit: Boolean) {
  var menu by remember { mutableStateOf(false) }
  val title = current?.let { "${it.emoji} ${Pages.title(it, c.site)}" } ?: c.primary.title.ifBlank { "MilAir ITA" }
  TopAppBar(
    windowInsets = WindowInsets(0),
    colors = TopAppBarDefaults.topAppBarColors(
      containerColor = MaterialTheme.colorScheme.surface,
      titleContentColor = MaterialTheme.colorScheme.onSurface,
      navigationIconContentColor = MaterialTheme.colorScheme.onSurface,
      actionIconContentColor = MaterialTheme.colorScheme.onSurface,
    ),
    title = {
      Column {
        Text(title, maxLines = 1, overflow = TextOverflow.Ellipsis, fontSize = 18.sp)
        if (c.site.loggedIn && c.site.userLabel.isNotBlank()) {
          Text(
            c.site.userLabel.replace("🚪", "").replace("Esci", "").replace("Sign out", "").trim().trimStart('·', '(', ' ').removeSuffix(")").trim(),
            fontSize = 11.sp, maxLines = 1,
          )
        }
      }
    },
    navigationIcon = {
      if (c.primary.canGoBack) IconButton(onClick = { c.primary.goBack() }) { Icon(AppIcons.Back, t("Indietro")) }
    },
    actions = {
      IconButton(onClick = { c.showSearch = true }) { Icon(AppIcons.Search, t("Cerca")) }
      IconButton(onClick = { c.primary.reload() }) { Icon(AppIcons.Refresh, t("Ricarica")) }
      if (canSplit) {
        IconButton(onClick = { c.splitEnabled = !c.splitEnabled; c.prefs.splitEnabled = c.splitEnabled }) {
          Icon(AppIcons.Split, if (c.splitEnabled) t("Pannello singolo") else t("Doppio pannello"))
        }
      }
      IconButton(onClick = { c.fullscreen = true }) { Icon(AppIcons.Fullscreen, t("Modalità monitor")) }
      IconButton(onClick = { menu = true }) { Icon(AppIcons.More, t("Altro")) }
      DropdownMenu(expanded = menu, onDismissRequest = { menu = false }) {
        DropdownMenuItem(text = { Text(t("Condividi link")) }, onClick = { menu = false; c.share(c.primary) })
        DropdownMenuItem(text = { Text(t("Apri nel browser")) }, onClick = { menu = false; c.openInBrowser(c.primary) })
        DropdownMenuItem(text = { Text(t("Stampa / salva PDF")) }, onClick = { menu = false; c.print(c.primary) })
        DropdownMenuItem(
          text = { Text(t("Schermo sempre acceso")) },
          trailingIcon = { Checkbox(checked = c.keepScreenOn, onCheckedChange = null) },
          onClick = { c.keepScreenOn = !c.keepScreenOn; c.prefs.keepScreenOn = c.keepScreenOn },
        )
        HorizontalDivider()
        if (c.site.loggedIn) {
          DropdownMenuItem(text = { Text(t("🚪 Esci")) }, onClick = { menu = false; c.logout() })
        } else {
          DropdownMenuItem(text = { Text(t("🔑 Accedi")) }, onClick = { menu = false; c.login() })
        }
        DropdownMenuItem(text = { Text(t("⚙️ Impostazioni")) }, onClick = { menu = false; c.showSettings = true })
      }
    },
  )
}

@Composable
private fun Panes(c: AppController, split: Boolean) {
  if (!split) {
    PaneView(c.primary, Modifier.fillMaxSize())
    return
  }
  BoxWithConstraints(Modifier.fillMaxSize()) {
    val totalPx = constraints.maxWidth.toFloat()
    val leftWidth = with(LocalDensity.current) { (totalPx * c.splitRatio).toDp() }
    Row(Modifier.fillMaxSize()) {
      PaneView(c.primary, Modifier.width(leftWidth).fillMaxHeight())
      // Divisore trascinabile
      Box(
        Modifier
          .width(12.dp)
          .fillMaxHeight()
          .background(MaterialTheme.colorScheme.surfaceVariant)
          .pointerInput(totalPx) {
            detectHorizontalDragGestures(onDragEnd = { c.prefs.splitRatio = c.splitRatio }) { _, dx ->
              c.splitRatio = (c.splitRatio + dx / totalPx).coerceIn(0.25f, 0.75f)
            }
          },
        contentAlignment = Alignment.Center,
      ) {
        Box(
          Modifier.width(4.dp).height(40.dp)
            .background(MaterialTheme.colorScheme.outline, RoundedCornerShape(2.dp))
        )
      }
      Column(Modifier.weight(1f).fillMaxHeight()) {
        SecondaryHeader(c)
        PaneView(c.secondary, Modifier.weight(1f).fillMaxWidth())
      }
    }
  }
}

@Composable
private fun SecondaryHeader(c: AppController) {
  val current = Pages.byUrl(c.secondary.url, c.site)
  Row(
    Modifier.fillMaxWidth().background(MaterialTheme.colorScheme.surfaceVariant).padding(horizontal = 4.dp),
    verticalAlignment = Alignment.CenterVertically,
  ) {
    Row(Modifier.weight(1f).horizontalScroll(rememberScrollState())) {
      Pages.SECONDARY.filter { Pages.visible(it, c.site) }.forEach { p ->
        TextButton(onClick = { c.prefs.secondaryPage = p.path; c.secondary.load(c.url(p.path)) }) {
          Text(
            "${p.emoji} ${Pages.title(p, c.site)}",
            fontWeight = if (p == current) FontWeight.Bold else FontWeight.Normal,
            fontSize = 13.sp,
          )
        }
      }
    }
    if (c.secondary.canGoBack) IconButton(onClick = { c.secondary.goBack() }) { Icon(AppIcons.Back, t("Indietro")) }
    IconButton(onClick = { c.secondary.reload() }) { Icon(AppIcons.Refresh, t("Ricarica pannello")) }
  }
}

@Composable
private fun PaneView(pane: WebPane, modifier: Modifier) {
  Box(modifier) {
    AndroidView(
      factory = {
        (pane.root.parent as? ViewGroup)?.removeView(pane.root)
        pane.root
      },
      modifier = Modifier.fillMaxSize(),
      // Nessuno stacco al rilascio: quando il layout cambia (doppio pannello ↔
      // singolo) la nuova AndroidView prende la WebView nel factory prima che la
      // vecchia venga rilasciata, e staccarla qui la toglierebbe dal posto nuovo.
      onRelease = {},
    )
    pane.error?.let { err ->
      Surface(Modifier.fillMaxSize(), color = MaterialTheme.colorScheme.background) {
        Column(
          Modifier.fillMaxSize().padding(24.dp),
          verticalArrangement = Arrangement.Center,
          horizontalAlignment = Alignment.CenterHorizontally,
        ) {
          Text("📡", fontSize = 48.sp)
          Text(t("Server non raggiungibile"), style = MaterialTheme.typography.titleLarge, textAlign = TextAlign.Center)
          Spacer(Modifier.height(8.dp))
          Text(err, textAlign = TextAlign.Center, style = MaterialTheme.typography.bodyMedium)
          Spacer(Modifier.height(16.dp))
          Button(onClick = { pane.reload() }) { Text(t("Riprova")) }
        }
      }
    }
  }
}

@OptIn(ExperimentalMaterial3Api::class)
@Composable
private fun MoreSheet(c: AppController, navPages: List<Page>, current: Page?, onDismiss: () -> Unit) {
  ModalBottomSheet(onDismissRequest = onDismiss) {
    Column(Modifier.verticalScroll(rememberScrollState()).navigationBarsPadding().padding(bottom = 16.dp)) {
      val others = Pages.ALL.filter { it !in navPages && Pages.visible(it, c.site) } + Pages.extras(c.site)
      val (admin, normal) = others.partition { it.adminOnly }
      normal.forEach { p -> SheetItem(p, p == current, c) { onDismiss(); c.openPath(p.path) } }
      if (admin.isNotEmpty()) {
        HorizontalDivider(Modifier.padding(vertical = 4.dp))
        Text(t("Amministrazione"), style = MaterialTheme.typography.labelLarge, modifier = Modifier.padding(start = 16.dp, top = 8.dp))
        admin.forEach { p -> SheetItem(p, p == current, c) { onDismiss(); c.openPath(p.path) } }
      }
      HorizontalDivider(Modifier.padding(vertical = 4.dp))
      if (c.site.loggedIn) {
        ListItem(headlineContent = { Text(t("🚪 Esci")) }, modifier = Modifier.clickableRow { onDismiss(); c.logout() })
      } else {
        ListItem(headlineContent = { Text(t("🔑 Accedi")) }, modifier = Modifier.clickableRow { onDismiss(); c.login() })
      }
      ListItem(headlineContent = { Text(t("⚙️ Impostazioni")) }, modifier = Modifier.clickableRow { onDismiss(); c.showSettings = true })
    }
  }
}

@Composable
private fun SheetItem(p: Page, selected: Boolean, c: AppController, onClick: () -> Unit) {
  ListItem(
    headlineContent = { Text(Pages.title(p, c.site), fontWeight = if (selected) FontWeight.Bold else FontWeight.Normal) },
    leadingContent = { PageIcon(p, c) },
    modifier = Modifier.clickableRow(onClick),
  )
}

private fun Modifier.clickableRow(onClick: () -> Unit): Modifier =
  this.fillMaxWidth().clickable(onClick = onClick)
