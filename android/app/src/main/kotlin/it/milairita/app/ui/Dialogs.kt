package it.milairita.app.ui

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.imePadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.safeDrawingPadding
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.text.KeyboardActions
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.FilterChip
import androidx.compose.material3.FilterChipDefaults
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Slider
import androidx.compose.material3.Surface
import androidx.compose.material3.Switch
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.material3.TopAppBar
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableFloatStateOf
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.focus.FocusRequester
import androidx.compose.ui.focus.focusRequester
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import androidx.compose.ui.window.Dialog
import androidx.compose.ui.window.DialogProperties
import it.milairita.app.AlertWorker
import it.milairita.app.AppController
import it.milairita.app.Lingua
import it.milairita.app.t
import it.milairita.app.AppIcons
import it.milairita.app.BuildConfig
import it.milairita.app.Pages
import it.milairita.app.Prefs
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext
import java.net.HttpURLConnection
import java.net.URL
import java.net.URLEncoder
import kotlin.math.roundToInt

// ------------------------------------------------------------------ verifica server

private sealed interface Check {
  data object Idle : Check
  data object Running : Check
  data class Ok(val url: String) : Check
  data class Fail(val url: String, val msg: String) : Check
}

/** Controlla che all'indirizzo risponda davvero MilAir_ITA (login.php). */
private suspend fun checkServer(base: String): Check = withContext(Dispatchers.IO) {
  try {
    val conn = URL(base + "login.php").openConnection() as HttpURLConnection
    try {
      conn.connectTimeout = 8_000
      conn.readTimeout = 8_000
      val code = conn.responseCode
      val body = if (code == 200) conn.inputStream.bufferedReader().use { it.readText() } else ""
      when {
        code != 200 -> Check.Fail(base, t("Il server risponde HTTP %s su login.php.", code))
        !body.contains("milair", ignoreCase = true) -> Check.Fail(base, t("Il server risponde, ma non sembra MilAir_ITA."))
        else -> Check.Ok(base)
      }
    } finally {
      conn.disconnect()
    }
  } catch (e: javax.net.ssl.SSLException) {
    Check.Fail(base, t("Errore HTTPS: %s", e.message))
  } catch (e: Exception) {
    Check.Fail(base, t("Non raggiungibile: %s", "${e.javaClass.simpleName} ${e.message.orEmpty()}"))
  }
}

@Composable
private fun ServerField(c: AppController, initial: String, onSaved: () -> Unit, compact: Boolean) {
  var text by remember { mutableStateOf(initial) }
  var check by remember { mutableStateOf<Check>(Check.Idle) }
  val scope = rememberCoroutineScope()
  val norm = Prefs.normalizeBaseUrl(text)

  Column(verticalArrangement = Arrangement.spacedBy(8.dp)) {
    OutlinedTextField(
      value = text,
      onValueChange = { text = it; check = Check.Idle },
      label = { Text(t("Indirizzo di MilAir_ITA")) },
      placeholder = { Text("https://server.esempio.it/milair_ita/") },
      singleLine = true,
      keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Uri, imeAction = ImeAction.Done),
      modifier = Modifier.fillMaxWidth(),
      supportingText = { if (norm.isNotEmpty() && norm != text.trim()) Text(t("Userò: %s", norm)) },
    )
    when (val ch = check) {
      is Check.Running -> Row(verticalAlignment = Alignment.CenterVertically) {
        CircularProgressIndicator(Modifier.padding(end = 8.dp).height(20.dp))
        Text(t("Verifica in corso…"))
      }
      is Check.Fail -> Text("⚠️ ${ch.msg}", color = MaterialTheme.colorScheme.error)
      is Check.Ok -> Text(t("✅ MilAir_ITA trovato."))
      Check.Idle -> Unit
    }
    Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
      Button(
        enabled = norm.isNotEmpty() && check !is Check.Running,
        onClick = {
          check = Check.Running
          scope.launch {
            val r = checkServer(norm)
            check = r
            if (r is Check.Ok) {
              c.setServer(norm); onSaved()
            }
          }
        },
      ) { Text(if (compact) t("Verifica e salva") else t("Collega")) }
      if (check is Check.Fail) {
        OutlinedButton(onClick = { c.setServer(norm); onSaved() }) { Text(t("Salva comunque")) }
      }
    }
  }
}

// ---------------------------------------------------------------------- setup

@Composable
fun SetupScreen(c: AppController) {
  Column(
    Modifier.fillMaxSize().safeDrawingPadding().imePadding().verticalScroll(rememberScrollState()).padding(24.dp),
    horizontalAlignment = Alignment.CenterHorizontally,
    verticalArrangement = Arrangement.Center,
  ) {
    Column(Modifier.widthIn(max = 520.dp), verticalArrangement = Arrangement.spacedBy(12.dp)) {
      Text("✈️", fontSize = 56.sp, modifier = Modifier.align(Alignment.CenterHorizontally))
      Text("MilAir ITA", style = MaterialTheme.typography.headlineMedium, modifier = Modifier.align(Alignment.CenterHorizontally))
      Text(
        t("Inserisci l'indirizzo con cui raggiungi la tua installazione di MilAir_ITA (la cartella che contiene index.php). ") +
          t("Funziona anche via VPN o rete locale, purché in HTTPS."),
        textAlign = TextAlign.Center,
        style = MaterialTheme.typography.bodyMedium,
      )
      Spacer(Modifier.height(8.dp))
      ServerField(c, "", onSaved = {}, compact = false)
    }
  }
}

// ---------------------------------------------------------------- impostazioni

@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun SettingsDialog(c: AppController) {
  val p = c.prefs
  var notify by remember { mutableStateOf(p.notify) }
  var notifyMin by remember { mutableIntStateOf(p.notifyMinutes) }
  var bio by remember { mutableStateOf(p.biometric) }
  var lockMin by remember { mutableIntStateOf(p.lockMinutes) }
  var hideMenu by remember { mutableStateOf(p.hideSiteMenu) }
  var dark by remember { mutableStateOf(p.darkPages) }
  var zoom by remember { mutableFloatStateOf(p.textZoom.toFloat()) }
  var lingua by remember { mutableStateOf(p.language) }
  var confirmClear by remember { mutableStateOf(false) }
  val bioAvailable = remember { c.activity.canAuthenticate() }

  fun close() {
    val webChanged = hideMenu != p.hideSiteMenu || dark != p.darkPages || zoom.roundToInt() != p.textZoom || lingua != p.language
    if (lingua != p.language) { p.language = lingua; c.syncLanguage() }
    p.notify = notify
    p.notifyMinutes = notifyMin
    p.biometric = bio && bioAvailable
    p.lockMinutes = lockMin
    p.hideSiteMenu = hideMenu
    p.darkPages = dark
    p.textZoom = zoom.roundToInt()
    AlertWorker.schedule(c.activity, p)
    if (notify) c.activity.requestNotificationPermissionIfNeeded()
    if (webChanged) c.applySettings()
    c.showSettings = false
  }

  Dialog(onDismissRequest = ::close, properties = DialogProperties(usePlatformDefaultWidth = false, decorFitsSystemWindows = false)) {
    Surface(Modifier.fillMaxSize(), color = MaterialTheme.colorScheme.background) {
      Column(Modifier.safeDrawingPadding()) {
        TopAppBar(
          title = { Text(t("Impostazioni")) },
          navigationIcon = { IconButton(onClick = ::close) { Icon(AppIcons.Back, t("Chiudi")) } },
        )
        Column(
          Modifier.verticalScroll(rememberScrollState()).imePadding().padding(horizontal = 20.dp, vertical = 8.dp)
            .widthIn(max = 640.dp),
          verticalArrangement = Arrangement.spacedBy(10.dp),
        ) {
          Section(t("Server"))
          ServerField(c, c.baseUrl, onSaved = { c.toast(t("Server aggiornato")) }, compact = true)

          HorizontalDivider()
          Section(t("Notifiche alert"))
          SwitchRow(t("Notifica i nuovi alert"), t("Watchlist, squawk di emergenza, contatti rari. Serve un account collaboratore o admin."), notify) { notify = it }
          if (notify) {
            Text(t("Controlla ogni"), style = MaterialTheme.typography.bodyMedium)
            Choice(listOf(15, 30, 60), notifyMin, { "$it min" }) { notifyMin = it }
            OutlinedButton(onClick = { AlertWorker.runNow(c.activity); c.toast(t("Controllo alert avviato")) }) {
              Text(t("Controlla alert adesso"))
            }
          }

          HorizontalDivider()
          Section(t("Sicurezza"))
          SwitchRow(
            t("Blocco con impronta / PIN"),
            if (bioAvailable) t("Chiede lo sblocco all'apertura e dopo un periodo in background.") else t("Nessun blocco schermo configurato sul dispositivo."),
            bio && bioAvailable, enabled = bioAvailable,
          ) { bio = it }
          if (bio && bioAvailable) {
            Text(t("Blocca dopo"), style = MaterialTheme.typography.bodyMedium)
            Choice(listOf(0, 1, 5, 15, 60), lockMin, { if (it == 0) t("subito") else "$it min" }) { lockMin = it }
          }

          HorizontalDivider()
          Section(t("Lingua"))
          Choice(listOf("auto", "it", "en"), lingua, { when (it) { "it" -> "Italiano"; "en" -> "English"; else -> t("Come il telefono") } }) {
            lingua = it
            Lingua.applica(it)   // l'interfaccia cambia subito; le pagine alla chiusura
          }
          Text(t("Vale per l'app e per le pagine del sito."), style = MaterialTheme.typography.bodySmall)

          HorizontalDivider()
          Section(t("Pagine"))
          SwitchRow(t("Nascondi il menu del sito"), t("Il menu nativo dell'app lo sostituisce; restano campanella e accedi/esci."), hideMenu) { hideMenu = it }
          SwitchRow(t("Scurisci le pagine chiare"), t("Applica un tema scuro automatico alle pagine che non ne hanno uno."), dark) { dark = it }
          Text(t("Dimensione testo: %s%%", zoom.roundToInt()), style = MaterialTheme.typography.bodyMedium)
          Slider(value = zoom, onValueChange = { zoom = (it / 5).roundToInt() * 5f }, valueRange = 70f..160f)

          HorizontalDivider()
          Section(t("Sessione"))
          OutlinedButton(onClick = { confirmClear = true }) { Text(t("Cancella sessione e cache")) }

          Spacer(Modifier.height(8.dp))
          Text(
            t("MilAir ITA per Android %s · client per la piattaforma MilAir_ITA", BuildConfig.VERSION_NAME),
            style = MaterialTheme.typography.bodySmall,
          )
          Spacer(Modifier.height(24.dp))
        }
      }
    }
  }

  if (confirmClear) {
    AlertDialog(
      onDismissRequest = { confirmClear = false },
      title = { Text(t("Cancellare la sessione?")) },
      text = { Text(t("Verranno eliminati cookie, dati locali e cache delle pagine. Dovrai accedere di nuovo.")) },
      confirmButton = { TextButton(onClick = { confirmClear = false; c.clearSession() }) { Text(t("Cancella")) } },
      dismissButton = { TextButton(onClick = { confirmClear = false }) { Text(t("Annulla")) } },
    )
  }
}

@Composable
private fun Section(t: String) = Text(t, style = MaterialTheme.typography.titleMedium, color = MaterialTheme.colorScheme.primary)

@Composable
private fun SwitchRow(title: String, sub: String, checked: Boolean, enabled: Boolean = true, onChange: (Boolean) -> Unit) {
  Row(verticalAlignment = Alignment.CenterVertically) {
    Column(Modifier.weight(1f).padding(end = 12.dp)) {
      Text(title, style = MaterialTheme.typography.bodyLarge)
      Text(sub, style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
    }
    Switch(checked = checked, onCheckedChange = onChange, enabled = enabled)
  }
}

@Composable
private fun <T> Choice(options: List<T>, selected: T, label: (T) -> String, onPick: (T) -> Unit) {
  FlowRow(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
    options.forEach { o -> FilterChip(selected = o == selected, onClick = { onPick(o) }, label = { Text(label(o)) }, colors = chipColors()) }
  }
}

@Composable
private fun chipColors() = FilterChipDefaults.filterChipColors(
  selectedContainerColor = MaterialTheme.colorScheme.primaryContainer,
  selectedLabelColor = MaterialTheme.colorScheme.primary,
)

// ------------------------------------------------------------------- ricerca

private enum class Field(val label: String, val param: String?) {
  AUTO("Auto", null), HEX("HEX", "hex"), CALLSIGN("Callsign", "callsign"), REG("Reg", "reg"),
  MODEL("Modello", "model"), OPERATOR("Operatore", "operator"), NOTE("Note", "note"),
}

/** Ricerca rapida: apre la tabella (index.php) già filtrata. */
@Composable
fun SearchDialog(c: AppController) {
  var text by remember { mutableStateOf("") }
  var field by remember { mutableStateOf(Field.AUTO) }
  val focus = remember { FocusRequester() }
  LaunchedEffect(Unit) { focus.requestFocus() }

  fun resolved(q: String): Field = when {
    field != Field.AUTO -> field
    Regex("^[0-9a-fA-F]{6}$").matches(q) -> Field.HEX
    Regex("^MM\\d+", RegexOption.IGNORE_CASE).containsMatchIn(q) -> Field.REG
    else -> Field.CALLSIGN
  }

  fun hexCompleto(q: String, f: Field) = f == Field.HEX && Regex("^[0-9a-fA-F]{6}$").matches(q)

  fun go() {
    val q = text.trim()
    if (q.isEmpty()) return
    val f = resolved(q)
    val v = if (f == Field.OPERATOR) q.uppercase().take(3) else q
    c.showSearch = false
    // Un hex completo è un velivolo preciso: si apre la sua scheda, non la tabella filtrata
    if (hexCompleto(q, f)) c.openPath(Pages.SCHEDA.path + "?hex=" + q.lowercase())
    else c.openPath("index.php?${f.param}=" + URLEncoder.encode(v, "UTF-8"))
  }

  AlertDialog(
    onDismissRequest = { c.showSearch = false },
    title = { Text(t("Cerca un contatto")) },
    text = {
      Column(verticalArrangement = Arrangement.spacedBy(8.dp)) {
        OutlinedTextField(
          value = text, onValueChange = { text = it }, singleLine = true,
          placeholder = { Text(t("HEX, callsign, MM…")) },
          keyboardOptions = KeyboardOptions(imeAction = ImeAction.Search),
          keyboardActions = KeyboardActions(onSearch = { go() }),
          modifier = Modifier.fillMaxWidth().focusRequester(focus),
          supportingText = {
            val q = text.trim()
            if (q.isNotEmpty() && hexCompleto(q, resolved(q))) Text(t("Aprirò la scheda del contatto"))
            else if (q.isNotEmpty() && field == Field.AUTO) Text(t("Cercherò per %s", t(resolved(q).label)))
          },
        )
        FlowRow(horizontalArrangement = Arrangement.spacedBy(6.dp)) {
          Field.entries.forEach { f -> FilterChip(selected = f == field, onClick = { field = f }, label = { Text(t(f.label)) }, colors = chipColors()) }
        }
      }
    },
    confirmButton = { TextButton(onClick = ::go, enabled = text.isNotBlank()) { Text(t("Cerca")) } },
    dismissButton = { TextButton(onClick = { c.showSearch = false }) { Text(t("Annulla")) } },
  )
}

// ------------------------------------------------------------------- blocco

@Composable
fun LockScreen(c: AppController) {
  LaunchedEffect(Unit) { c.activity.unlock() }
  Surface(Modifier.fillMaxSize(), color = MaterialTheme.colorScheme.background) {
    Column(
      Modifier.fillMaxSize().safeDrawingPadding(),
      horizontalAlignment = Alignment.CenterHorizontally,
      verticalArrangement = Arrangement.Center,
    ) {
      Text("🔒", fontSize = 56.sp)
      Text(t("MilAir ITA è bloccata"), style = MaterialTheme.typography.titleLarge)
      Spacer(Modifier.height(16.dp))
      Button(onClick = { c.activity.unlock() }) { Text(t("Sblocca")) }
    }
  }
}
