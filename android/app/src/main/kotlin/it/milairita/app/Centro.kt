package it.milairita.app

import android.app.Application
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateListOf
import androidx.compose.runtime.mutableStateMapOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.runtime.snapshots.SnapshotStateList
import androidx.lifecycle.AndroidViewModel
import androidx.lifecycle.SavedStateHandle
import androidx.lifecycle.viewModelScope
import it.milairita.app.dati.Rotte
import it.milairita.app.dati.Accesso
import it.milairita.app.dati.ApiErrore
import it.milairita.app.dati.Letto
import it.milairita.app.dati.Lista
import it.milairita.app.dati.Prefs
import it.milairita.app.dati.Stato
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.Job
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.cancel
import kotlinx.coroutines.launch
import kotlinx.serialization.json.JsonElement

enum class Pagina {
  ADESSO, MAPPA, CONTATTI, AVVISI, ALTRO,
  SCHEDA, DIARIO, GIORNO, ROTTE, STATISTICHE, SCHEMI, BASI, GPS, ANOMALIE, CAMPO, STAZIONE, PREFERITI, DISPOSITIVI, IMPOSTAZIONI, ACCESSO;

  companion object { val SCHEDE = listOf(ADESSO, MAPPA, CONTATTI, AVVISI, ALTRO) }
}

/** Una destinazione: la pagina e, se serve, il suo argomento (hex, giorno, icao). */
data class Dest(val pagina: Pagina, val arg: String = "") {
  override fun toString() = "${pagina.name}|$arg"

  companion object {
    fun leggi(s: String): Dest? {
      val (p, a) = s.split('|', limit = 2).let { it[0] to it.getOrElse(1) { "" } }
      return Pagina.entries.firstOrNull { it.name == p }?.let { Dest(it, a) }
    }

    /**
     * Le destinazioni che scorciatoie, notifiche e link possono chiedere. L'attività è esportata:
     * da un'altra app si accettano solo queste, e nessuna scrive o cambia impostazioni.
     */
    fun esterna(s: String): Dest? = leggi(s)?.takeIf {
      when (it.pagina) {
        Pagina.MAPPA, Pagina.CONTATTI, Pagina.AVVISI, Pagina.ADESSO -> it.arg.isEmpty()
        Pagina.SCHEDA -> hexDi(it.arg) != null
        Pagina.GIORNO, Pagina.ROTTE -> Regex("^\\d{4}-\\d{2}-\\d{2}$").matches(it.arg)
        else -> false
      }
    }
  }
}

/** Una pagina aperta: finché resta nella pila tiene il suo modello, e quindi dati e posizione. */
class Voce(val dest: Dest) {
  val ambito = CoroutineScope(SupervisorJob() + Dispatchers.Main.immediate)
  @PublishedApi internal var modello: Any? = null
  inline fun <reified M : Any> modello(crea: (CoroutineScope) -> M): M = modello as? M ?: crea(ambito).also { modello = it }
  fun chiudi() = ambito.cancel()
}

/** Qualcosa che si carica dal server: dati, errore e attesa, pronti per una schermata. */
class Carico<T>(private val ambito: CoroutineScope, private val centro: Centro, private val prendi: suspend () -> Letto<T>) {
  var dati by mutableStateOf<T?>(null)
  var errore by mutableStateOf<ApiErrore?>(null)
    private set
  var inCorso by mutableStateOf(false)
    private set
  /** Quando sono arrivati i dati sullo schermo (ms), e se sono una copia salvata perché manca la rete. */
  var istante by mutableStateOf(0L)
    private set
  var copia by mutableStateOf(false)
    private set
  private var lavoro: Job? = null

  fun carica() {
    lavoro?.cancel()
    lavoro = ambito.launch {
      inCorso = true
      try {
        val l = prendi()
        dati = l.dati; istante = l.istante; copia = l.copia; errore = null
      } catch (e: ApiErrore) {
        errore = e
        centro.guarda(e)
      }
      inCorso = false
    }
  }
  /** Parte da quello che un'altra schermata ha già scaricato. */
  fun riprendi(altro: Carico<T>?) { if (altro?.dati != null) { dati = altro.dati; istante = altro.istante; copia = altro.copia } }
  fun caricaSeServe(vecchioMs: Long = 60_000) {
    if (!inCorso && (dati == null || System.currentTimeMillis() - istante > vecchioMs)) carica()
  }
}

/** Lo stato dell'app: accesso, navigazione, avvisi non letti. Sopravvive alla rotazione. */
class Centro(application: Application, private val salvato: SavedStateHandle) : AndroidViewModel(application) {
  val app = application.app
  val prefs = app.prefs
  val api = app.api

  var configurato by mutableStateOf(prefs.baseUrl.isNotEmpty())
    private set
  var stato by mutableStateOf<Stato?>(null)
    private set
  var erroreStato by mutableStateOf<ApiErrore?>(null)
    private set
  var nonLetti by mutableIntStateOf(0)
  var bloccato by mutableStateOf(false)
  var monitor by mutableStateOf(false)
  var messaggio by mutableStateOf<String?>(null)
  /** Cresce quando cambia chi è entrato o la lingua: le pagine aperte ripartono. */
  var generazione by mutableIntStateOf(0)
    private set

  val utente get() = stato?.utente
  val liste: List<Lista> get() = stato?.liste ?: emptyList()

  // --- Navigazione: una pila per ogni scheda della barra ---

  private val pile = mutableStateMapOf<Pagina, SnapshotStateList<Voce>>()
  var scheda by mutableStateOf(Pagina.ADESSO)
    private set
  val pila: List<Voce> get() = pilaDi(scheda)

  init {
    Misure.metrico = prefs.metrico
    salvato.get<String>("scheda")?.let { s -> Pagina.SCHEDE.firstOrNull { it.name == s }?.let { scheda = it } }
    for (p in Pagina.SCHEDE) {
      val salvate = salvato.get<ArrayList<String>>("pila_${p.name}")?.mapNotNull { Dest.leggi(it) }.orEmpty()
      pile[p] = mutableStateListOf<Voce>().apply { addAll(salvate.ifEmpty { listOf(Dest(p)) }.map { Voce(it) }) }
    }
  }

  private fun pilaDi(p: Pagina) = pile.getValue(p)
  private fun salva() {
    salvato["scheda"] = scheda.name
    for ((p, v) in pile) salvato["pila_${p.name}"] = ArrayList(v.map { it.dest.toString() })
  }

  fun vai(p: Pagina) {
    if (scheda == p) radice(p) else scheda = p
    salva()
  }
  private fun radice(p: Pagina) {
    val pila = pilaDi(p)
    while (pila.size > 1) pila.removeAt(pila.lastIndex).chiudi()
  }

  fun apri(d: Dest) {
    if (d.pagina in Pagina.SCHEDE) {
      scheda = d.pagina
      radice(d.pagina)
    } else {
      val pila = pilaDi(scheda)
      if (pila.last().dest != d) {
        // sul tablet, da un elenco a sinistra si passa da una scheda all'altra: si sostituisce, non si impila
        if (pila.size > 1 && d.pagina == Pagina.SCHEDA && pila.last().dest.pagina == Pagina.SCHEDA) pila.removeAt(pila.lastIndex).chiudi()
        pila.add(Voce(d))
      }
    }
    salva()
  }
  fun apri(p: Pagina, arg: String = "") = apri(Dest(p, arg))
  fun scheda(hex: String) = apri(Dest(Pagina.SCHEDA, hex.lowercase()))

  /** false se non c'è più niente da chiudere. */
  fun indietro(): Boolean {
    val pila = pilaDi(scheda)
    if (monitor) { monitor = false; return true }
    if (pila.size > 1) { pila.removeAt(pila.lastIndex).chiudi(); salva(); return true }
    if (scheda != Pagina.ADESSO) { scheda = Pagina.ADESSO; salva(); return true }
    return false
  }
  val puoTornare get() = monitor || pilaDi(scheda).size > 1 || scheda != Pagina.ADESSO

  /** Le rotte dell'ultimo giorno del Diario aperto, perché la cartina grande non le riscarichi. */
  var rotteViste: Pair<String, Carico<Rotte>>? = null

  /** Cosa mostrare sulla mappa appena si apre: la traccia di un velivolo, o un punto. */
  var fuocoMappa by mutableStateOf<Fuoco?>(null)
  fun suMappa(f: Fuoco) {
    fuocoMappa = f
    apri(Dest(Pagina.MAPPA))
  }

  /** Un testo da cercare appena si apre l'elenco dei contatti (un operatore, un modello). */
  var cercaContatti by mutableStateOf<String?>(null)
  fun cerca(q: String) {
    cercaContatti = q
    apri(Dest(Pagina.CONTATTI))
  }

  /** Le schermate si rifanno da capo; con [resta] si rimane dove si era (cambio di lingua). */
  private fun riparti(resta: Boolean = false) {
    for (p in Pagina.SCHEDE) {
      val pila = pilaDi(p)
      val nuove = (if (resta) pila.map { it.dest } else listOf(Dest(p))).map { Voce(it) }
      pila.forEach { it.chiudi() }
      pila.clear(); pila.addAll(nuove)
    }
    generazione++
    salva()
  }

  // --- Stato e accesso ---

  private var lavoroStato: Job? = null
  fun aggiornaStato() {
    if (!configurato) return
    lavoroStato?.cancel()
    lavoroStato = viewModelScope.launch {
      try {
        val l = api.leggi<Stato>("stato")
        stato = l.dati; nonLetti = l.dati.avvisiNonLetti; erroreStato = null
      } catch (e: ApiErrore) {
        erroreStato = e
        guarda(e)
      }
    }
  }

  /** Una chiave revocata o scaduta: si torna al pubblico, dicendolo. */
  fun guarda(e: ApiErrore) {
    if (e.codice != "token") return
    if (api.chiavi.token == null) return
    api.chiavi.salva(null)
    prefs.ultimoAvviso = -1
    stato = stato?.copy(utente = null)
    nonLetti = 0
    messaggio = e.message
    riparti()
    aggiornaStato()
  }

  /** Prova l'indirizzo prima di tenerlo. L'errore, se c'è, torna a chi lo mostra. */
  suspend fun configura(indirizzo: String): ApiErrore? {
    val prima = prefs.baseUrl
    val nuovo = Prefs.normalizeBaseUrl(indirizzo)
    if (nuovo == prima && configurato) return null
    val accesso = prefs.accessoCifrato
    // la chiave è di un server solo: mentre si prova il nuovo indirizzo non deve partire
    api.chiavi.salva(null)
    prefs.baseUrl = nuovo
    return try {
      val l = api.leggi<Stato>("stato")
      if (l.copia) throw ApiErrore("rete", t("Il server non risponde: controlla la connessione."))
      stato = l.dati; nonLetti = 0; configurato = true; erroreStato = null
      prefs.ultimoAvviso = -1
      riparti()
      null
    } catch (e: ApiErrore) {
      prefs.baseUrl = prima
      if (prima.isNotEmpty()) prefs.accessoCifrato = accesso
      api.chiavi.dimenticaMemoria()
      e
    }
  }

  suspend fun entra(utente: String, password: String): ApiErrore? = try {
    val nome = "${android.os.Build.MANUFACTURER.replaceFirstChar { it.uppercase() }} ${android.os.Build.MODEL}"
    val a = api.scrivi<Accesso>("accedi", "utente" to utente.trim(), "password" to password, "dispositivo" to nome)
    api.chiavi.salva(a.token)
    prefs.ultimoAvviso = -1
    stato = stato?.copy(utente = a.utente)
    riparti()
    aggiornaStato()
    Avvisatore.programma(app)
    null
  } catch (e: ApiErrore) {
    e
  }

  suspend fun esci() {
    // la chiave si revoca sul server; se la rete non c'è si toglie comunque dal telefono
    runCatching { api.scrivi<JsonElement>("esci") }
    api.chiavi.salva(null)
    api.svuota()
    prefs.ultimoAvviso = -1
    stato = stato?.copy(utente = null)
    nonLetti = 0
    Avvisatore.programma(app)
    riparti()
    aggiornaStato()
  }

  fun lingua(scelta: String) {
    prefs.language = scelta
    Lingua.applica(scelta)
    riparti(resta = true)
    aggiornaStato()
  }

  /** Una scrittura con il suo messaggio d'errore; [poi] solo se è andata bene. */
  fun fai(poi: () -> Unit = {}, cosa: suspend () -> Unit) {
    viewModelScope.launch {
      try { cosa(); poi() } catch (e: ApiErrore) { messaggio = e.message; guarda(e) }
    }
  }

  override fun onCleared() = pile.values.forEach { p -> p.forEach { it.chiudi() } }
}

/** Cosa inquadrare sulla mappa: un contatto con la sua traccia, o un punto con un raggio. */
data class Fuoco(val hex: String? = null, val nome: String = "", val cs: String? = null, val ore: Int = 24, val da: Long = 0, val a: Long = 0, val lat: Double? = null, val lon: Double? = null, val raggioNm: Double = 0.0)
