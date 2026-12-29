package it.milairita.app.ui

import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.selection.toggleable
import androidx.compose.foundation.text.KeyboardActions
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Button
import androidx.compose.material3.Icon
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Switch
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.autofill.ContentType
import androidx.compose.ui.draw.clip
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.contentType
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.input.KeyboardCapitalization
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.text.input.PasswordVisualTransformation
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import it.milairita.app.AppIcons
import it.milairita.app.Avvisatore
import it.milairita.app.BuildConfig
import it.milairita.app.Carico
import it.milairita.app.Centro
import it.milairita.app.MainActivity
import it.milairita.app.Misure
import it.milairita.app.Pagina
import it.milairita.app.TIPI_AVVISO
import it.milairita.app.Voce
import it.milairita.app.dati.Dispositivi
import it.milairita.app.dati.Dispositivo
import it.milairita.app.quando
import it.milairita.app.t
import it.milairita.app.tipoAvviso
import it.milairita.app.ui.theme.Colori
import kotlinx.coroutines.launch
import kotlinx.serialization.json.JsonElement

@Composable
fun SchermoAltro(c: Centro) {
  val ctx = LocalContext.current
  val u = c.utente
  Column(Modifier.fillMaxSize()) {
    Testata(t("Altro"), c.api.radice()?.host)
    Column(Modifier.verticalScroll(rememberScrollState()).padding(12.dp), Arrangement.spacedBy(8.dp)) {
      if (u == null) Riquadro(t("Accesso")) {
        Text(t("Senza account si consulta l'archivio. Con un account arrivano anche avvisi, note, contrassegni e correzioni."), color = Colori.Testo, fontSize = 14.sp, lineHeight = 20.sp)
        Button({ c.apri(Pagina.ACCESSO) }, Modifier.padding(top = 10.dp)) { Text(t("Entra")) }
      }
      Titoletto(t("Archivio"))
      Rigo("📓", t("Diario"), t("Cosa è successo, giorno per giorno")) { c.apri(Pagina.DIARIO) }
      Rigo("📊", t("Statistiche"), t("Classifiche, primati, abitudini")) { c.apri(Pagina.STATISTICHE) }
      Rigo("★", t("Preferiti"), t("I velivoli che seguiamo")) { c.apri(Pagina.PREFERITI) }
      Titoletto(t("Analisi"))
      Rigo("🌀", t("Schemi di volo"), t("Orbite, circuiti, rilievi, ingressi in area")) { c.apri(Pagina.SCHEMI) }
      Rigo("🛬", t("Basi e rotte"), t("Da dove partono e dove arrivano")) { c.apri(Pagina.BASI) }
      Rigo("🛰️", t("Interferenze GPS"), t("Dove gli aerei perdono precisione")) { c.apri(Pagina.GPS) }
      if (u != null) Rigo("🔎", t("Comportamenti insoliti"), t("Contatti diversi dalle abitudini del velivolo")) { c.apri(Pagina.ANOMALIE) }
      c.stato?.moduli?.campo?.let { Rigo("🛫", it.nome, t("Chi arriva, chi parte e cosa fa: %s", it.icao)) { c.apri(Pagina.CAMPO) } }
      if (c.stato?.moduli?.stazione == true) Rigo("📡", t("Stazione"), t("Cosa sente il nostro ricevitore")) { c.apri(Pagina.STAZIONE) }
      Titoletto(t("App"))
      if (u != null) Rigo("👤", u.nome, t("Dispositivi collegati, uscita")) { c.apri(Pagina.DISPOSITIVI) }
      Rigo("⚙️", t("Impostazioni"), t("Notifiche, lingua, unità, blocco, server")) { c.apri(Pagina.IMPOSTAZIONI) }
      val radice = c.api.radice()?.toString()
      if (radice != null) {
        Titoletto(t("Sul sito"))
        Nota(t("Queste pagine si aprono nel browser: servono di rado e lì hanno tutti gli strumenti."))
        Rigo("🧭", t("Come funziona"), t("Metodo, fonti e limiti")) { apriWeb(ctx, radice + "metodo.php") }
        Rigo("✉️", t("Richieste"), t("Segnalare un errore o chiedere una rimozione")) { apriWeb(ctx, radice + "richieste.php") }
        if (u != null) Rigo("🎯", t("Regole e filtro geografico"), t("Con l'accesso del sito")) { apriWeb(ctx, radice + "rules.php") }
        if (u?.admin == true) Rigo("👥", t("Utenti"), t("Con l'accesso del sito")) { apriWeb(ctx, radice + "admin_users.php") }
      }
      Nota("MilAir ITA ${BuildConfig.VERSION_NAME} · GPL-3.0", Modifier.padding(8.dp))
    }
  }
}

@Composable
private fun Rigo(icona: String, nome: String, sotto: String, onClick: () -> Unit) =
  Row(Modifier.fillMaxWidth().clip(BORDO).background(Colori.Pannello).border(1.dp, Colori.Bordo, BORDO).clickable(onClick = onClick).padding(12.dp, 10.dp), verticalAlignment = Alignment.CenterVertically) {
    Text(icona, Modifier.padding(end = 12.dp).widthIn(min = 26.dp), color = Colori.Ambra, fontSize = 19.sp)
    Column(Modifier.weight(1f)) { Text(nome, color = Colori.Titolo, fontSize = 15.sp, fontWeight = FontWeight.Medium); Nota(sotto) }
    Icon(AppIcons.Next, null, tint = Colori.BordoForte)
  }

/** Il primo avvio: l'indirizzo dell'installazione, provato prima di tenerlo. */
@Composable
fun Benvenuto(c: Centro) = Column(Modifier.fillMaxSize().verticalScroll(rememberScrollState()).padding(24.dp), Arrangement.Center, Alignment.CenterHorizontally) {
  Column(Modifier.widthIn(max = 480.dp), Arrangement.spacedBy(14.dp)) {
    Text("MilAir ITA", color = Colori.Titolo, fontSize = 30.sp, fontWeight = FontWeight.Bold)
    Text(t("Il traffico aereo militare sopra l'Italia, da un'installazione di MilAir ITA. Scrivi il suo indirizzo per cominciare."), color = Colori.Testo, lineHeight = 22.sp)
    CampoIndirizzo(c, "", t("Collega")) {}
  }
}

@Composable
private fun CampoIndirizzo(c: Centro, iniziale: String, bottone: String, fatto: () -> Unit) {
  var v by rememberSaveable { mutableStateOf(iniziale) }
  var errore by remember { mutableStateOf<String?>(null) }
  var attesa by remember { mutableStateOf(false) }
  val ambito = rememberCoroutineScope()
  fun prova() {
    if (attesa || v.isBlank()) return
    attesa = true; errore = null
    ambito.launch { errore = c.configura(v)?.message; attesa = false; if (errore == null) fatto() }
  }
  OutlinedTextField(v, { v = it }, Modifier.fillMaxWidth(), label = { Text(t("Indirizzo")) }, placeholder = { Text("https://server.esempio.it/milair_ita/") }, singleLine = true, isError = errore != null,
    supportingText = errore?.let { { Text(it) } }, keyboardOptions = KeyboardOptions(KeyboardCapitalization.None, false, KeyboardType.Uri, ImeAction.Go), keyboardActions = KeyboardActions(onGo = { prova() }))
  Button({ prova() }, enabled = !attesa && v.isNotBlank()) { Text(if (attesa) t("Provo…") else bottone) }
}

@Composable
fun SchermoAccesso(c: Centro, indietro: (() -> Unit)?) = Column(Modifier.fillMaxSize()) {
  Testata(t("Entra"), c.api.radice()?.host, indietro)
  var nome by rememberSaveable { mutableStateOf("") }
  var password by remember { mutableStateOf("") }          // mai salvata, nemmeno per la rotazione
  var errore by remember { mutableStateOf<String?>(null) }
  var attesa by remember { mutableStateOf(false) }
  val ambito = rememberCoroutineScope()
  fun entra() {
    if (attesa || nome.isBlank() || password.isEmpty()) return
    attesa = true; errore = null
    ambito.launch { errore = c.entra(nome, password)?.message; attesa = false; password = "" }
  }
  Column(Modifier.verticalScroll(rememberScrollState()).padding(16.dp).widthIn(max = 480.dp), Arrangement.spacedBy(12.dp)) {
    OutlinedTextField(nome, { nome = it }, Modifier.fillMaxWidth().semantics { contentType = ContentType.Username }, label = { Text(t("Nome utente")) }, singleLine = true,
      keyboardOptions = KeyboardOptions(KeyboardCapitalization.None, false, KeyboardType.Text, ImeAction.Next))
    OutlinedTextField(password, { password = it }, Modifier.fillMaxWidth().semantics { contentType = ContentType.Password }, label = { Text("Password") }, singleLine = true, visualTransformation = PasswordVisualTransformation(),
      isError = errore != null, supportingText = errore?.let { { Text(it) } }, keyboardOptions = KeyboardOptions(KeyboardCapitalization.None, false, KeyboardType.Password, ImeAction.Go), keyboardActions = KeyboardActions(onGo = { entra() }))
    Button({ entra() }, enabled = !attesa && nome.isNotBlank() && password.isNotEmpty()) { Text(if (attesa) t("Provo…") else t("Entra")) }
    Nota(t("La password non resta sul telefono: il server dà a questo dispositivo una chiave sua, che si può revocare da qui o cambiando la password. Se l'app non si usa per 90 giorni la chiave scade."))
  }
}

@Composable
fun SchermoDispositivi(c: Centro, v: Voce, indietro: (() -> Unit)?) {
  val k = v.modello { a -> Carico(a, c) { c.api.leggi<Dispositivi>("dispositivi") } }
  val ambito = rememberCoroutineScope()
  Elenco(k, c.utente?.nome ?: t("Dispositivi"), when (c.utente?.ruolo) { "admin" -> t("amministratore"); "collaboratore" -> t("collaboratore"); else -> null }, indietro) { d ->
    item { Nota(t("Ogni app collegata ha una chiave sua. Se un telefono si perde, revoca la sua: smette subito di leggere avvisi e di scrivere.")) }
    items(d.righe, key = { it.id }) { r -> RigaDispositivo(r) { c.fai({ k.carica() }) { c.api.scrivi<JsonElement>("revoca", "id" to r.id) } } }
    item { OutlinedButton({ ambito.launch { c.esci() } }, Modifier.padding(top = 8.dp)) { Text(t("Esci da questo telefono")) } }
  }
}
@Composable
private fun RigaDispositivo(r: Dispositivo, revoca: () -> Unit) = Riquadro {
  Row(verticalAlignment = Alignment.CenterVertically) {
    Column(Modifier.weight(1f)) {
      Text(r.nome.ifEmpty { t("Senza nome") }, color = Colori.Titolo, fontWeight = FontWeight.Medium)
      Nota(t("collegato %s, usato %s", quando(r.creato), quando(r.usato)))
    }
    if (r.questo) Pillola(t("questo"), Colori.Verde) else TextButton(revoca) { Text(t("Revoca")) }
  }
}

@Composable
fun SchermoImpostazioni(c: Centro, attivita: MainActivity, indietro: (() -> Unit)?) = Column(Modifier.fillMaxSize()) {
  val p = c.prefs
  Testata(t("Impostazioni"), null, indietro)
  Column(Modifier.verticalScroll(rememberScrollState()).padding(12.dp), Arrangement.spacedBy(10.dp)) {
    Riquadro(t("Notifiche")) {
      if (c.utente == null) Nota(t("Servono un account e l'accesso da questa app."))
      else {
        var si by remember { mutableStateOf(p.notify) }
        var minuti by remember { mutableStateOf(p.notifyMinutes) }
        var muti by remember { mutableStateOf(p.tipiMuti) }
        Interruttore(t("Avvisi in arrivo"), t("Il controllo parte anche ad app chiusa."), si) { si = it; p.notify = it; Avvisatore.programma(attivita); if (it) attivita.chiediPermessoNotifiche() }
        if (si) {
          if (!Avvisatore.permesso(attivita)) Avvertenza(t("Android non permette ancora le notifiche a quest'app."), t("Consenti")) { attivita.chiediPermessoNotifiche() }
          Nota(t("Ogni quanto controllare"), Modifier.padding(top = 6.dp))
          Scelte(listOf(15, 30, 60, 180).map { it to if (it < 60) t("%d minuti", it) else t("%d h", it / 60) }, minuti, rientro = 0) { minuti = it; p.notifyMinutes = it; Avvisatore.programma(attivita) }
          Nota(t("Quali"), Modifier.padding(top = 6.dp))
          TIPI_AVVISO.filter { it != "new_request" || c.utente?.admin == true }.forEach { tp -> tipoAvviso(tp).let { (i, n) -> Interruttore("$i $n", null, tp !in muti) { acceso -> muti = if (acceso) muti - tp else muti + tp; p.tipiMuti = muti } } }
          TextButton({ Avvisatore.subito(attivita); c.messaggio = t("Controllo avviato: se c'è qualcosa di nuovo arriva la notifica.") }) { Text(t("Controlla adesso")) }
        }
      }
    }
    Riquadro(t("Aspetto")) {
      var l by remember { mutableStateOf(p.language) }
      var metrico by remember { mutableStateOf(p.metrico) }
      Nota(t("Lingua"))
      Scelte(listOf("auto" to t("Come il telefono"), "it" to "Italiano", "en" to "English"), l, rientro = 0) { l = it; c.lingua(it) }
      Nota(t("Unità di misura"), Modifier.padding(top = 8.dp))
      Scelte(listOf(false to t("Piedi e nodi"), true to t("Metri e km/h")), metrico, rientro = 0) { metrico = it; p.metrico = it; Misure.metrico = it }
      var acceso by remember { mutableStateOf(p.keepScreenOn) }
      Interruttore(t("Schermo sempre acceso"), t("Finché l'app è aperta."), acceso) { acceso = it; p.keepScreenOn = it; attivita.schermoAcceso(it) }
      var due by remember { mutableStateOf(p.splitEnabled) }
      Interruttore(t("Due pannelli sugli schermi larghi"), t("L'elenco a sinistra, la scheda o la mappa a destra. Vale dalla prossima pagina."), due) { due = it; p.splitEnabled = it }
    }
    Riquadro(t("Blocco")) {
      var b by remember { mutableStateOf(p.biometric) }
      var m by remember { mutableStateOf(p.lockMinutes) }
      val puo = attivita.puoSbloccare()
      Interruttore(t("Impronta, volto o PIN per aprire"), if (puo) t("Nasconde l'app anche nell'elenco delle app recenti.") else t("Prima imposta un blocco schermo nelle impostazioni di Android."), b && puo, puo) { b = it; p.biometric = it; attivita.riservato(it) }
      if (b && puo) { Nota(t("Richiedilo dopo"), Modifier.padding(top = 6.dp)); Scelte(listOf(0 to t("Subito"), 1 to t("1 minuto"), 5 to t("5 minuti"), 30 to t("30 minuti")), m, rientro = 0) { m = it; p.lockMinutes = it } }
    }
    Riquadro(t("Server")) {
      Nota(t("Cambiando installazione si esce dall'account di quella di prima."))
      Column(verticalArrangement = Arrangement.spacedBy(8.dp)) { CampoIndirizzo(c, p.baseUrl, t("Prova e salva")) { c.messaggio = t("Collegato") } }
      val ambito = rememberCoroutineScope()
      TextButton({ ambito.launch { c.api.svuota(); c.messaggio = t("Copie cancellate") } }) { Text(t("Cancella le copie dei dati sul telefono")) }
    }
  }
}

@Composable
private fun ColumnScope.Interruttore(nome: String, sotto: String?, si: Boolean, attivo: Boolean = true, cambia: (Boolean) -> Unit) =
  Row(Modifier.fillMaxWidth().toggleable(si, attivo, Role.Switch, onValueChange = cambia).padding(vertical = 4.dp), verticalAlignment = Alignment.CenterVertically) {
    Column(Modifier.weight(1f)) { Text(nome, color = Colori.Testo, fontSize = 15.sp); if (sotto != null) Nota(sotto) }
    Switch(si, null, enabled = attivo)
  }
