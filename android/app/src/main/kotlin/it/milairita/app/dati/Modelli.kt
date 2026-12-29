package it.milairita.app.dati

import kotlinx.serialization.SerialName
import kotlinx.serialization.Serializable
import kotlinx.serialization.json.JsonElement

// Le risposte di api.php. I nomi seguono la strategia snake_case di [Api.json]: `ftMax` è `ft_max`.
// Le misure sono Double perché il server manda 369 o 369.0 secondo l'archivio. Un campo in più
// nel JSON non dà fastidio, uno in meno prende il valore scritto qui.

@Serializable data class Busta(val ok: Boolean = false, val dati: JsonElement? = null, val codice: String? = null, val errore: String? = null)

@Serializable data class Utente(val nome: String = "", val ruolo: String = "") {
  val admin get() = ruolo == "admin"
}
@Serializable data class Accesso(val token: String, val utente: Utente)
@Serializable data class Raccolta(val ultimo: Long? = null, val oggi: Int = 0, val inVolo: Int = 0)
@Serializable data class CampoNome(val icao: String, val nome: String)
@Serializable data class Moduli(val campo: CampoNome? = null, val stazione: Boolean = false, val foto: Boolean = false)
@Serializable data class Lista(val nome: String, val etichetta: String, val natura: String = "", val colore: String? = null, val fascia: Int = 2, val attiva: Boolean = true)
@Serializable data class Stato(
  val versione: Int = 0, val ora: Long = 0, val utente: Utente? = null, val raccolta: Raccolta = Raccolta(),
  val avvisiNonLetti: Int = 0, val moduli: Moduli = Moduli(), val liste: List<Lista> = emptyList(),
)

// --- Mappa ---

@Serializable data class Contatto(
  val hex: String, val cs: String? = null, val reg: String? = null, val modello: String? = null,
  val lat: Double, val lon: Double, val ft: Double? = null, val kt: Double? = null, val prua: Double? = null,
  val terra: Boolean = false, val squawk: String? = null, val ultimo: Long = 0, val paese: String = "ZZ",
  val rarita: String = "Common", val lista: String? = null, val interesse: Boolean = false, val vivo: Boolean = false,
  val csVecchio: Boolean = false, val categoria: String? = null,
) {
  val nome get() = cs ?: reg ?: hex.uppercase()
}
@Serializable data class Mappa(val ora: Long = 0, val contatti: List<Contatto> = emptyList())
@Serializable data class Vivi(val ora: Long = 0, val pos: Map<String, List<Double?>> = emptyMap())
@Serializable data class TracciaGrezza(val punti: List<List<Double?>> = emptyList(), val mescolata: Boolean = false)

@Serializable data class AreaNotam(
  val id: Int = 0, val tipo: String = "circle", val lat: Double? = null, val lon: Double? = null, val raggioNm: Double? = null, val poligono: List<List<Double>>? = null,
  val sigla: String? = null, val significato: String? = null, val testo: String? = null, val validita: String? = null, val daFl: String? = null, val aFl: String? = null,
)
@Serializable data class Notam(val ultimo: Long? = null, val aree: List<AreaNotam> = emptyList())
@Serializable data class Calore(val passo: Double = 0.1, val celle: List<List<Double>> = emptyList())

// --- Contatti e scheda ---

@Serializable data class Riga(
  val hex: String, val cs: String? = null, val reg: String? = null, val modello: String? = null, val primo: Long? = null, val ultimo: Long? = null,
  val giorni: Int = 0, val paese: String = "ZZ", val operatore: String? = null, val categoria: String? = null, val rarita: String = "Common",
  val lista: String? = null, val interesse: Boolean = false, val squawk: String? = null, val emergenza: Boolean = false, val segno: String? = null,
  val nota: String? = null, val preferito: Boolean = false, val nuovo: Boolean = false, val corretto: Boolean = false,
) {
  val nome get() = cs ?: reg ?: hex.uppercase()
}
@Serializable data class PaginaContatti(val totale: Int = 0, val pagina: Int = 1, val pagine: Int = 1, val paesi: List<String> = emptyList(), val righe: List<Riga> = emptyList())

@Serializable data class Aeroporto(val icao: String, val nome: String = "", val lat: Double? = null, val lon: Double? = null)
@Serializable data class VoceWatchlist(val gruppo: String = "", val operatore: String? = null, val tipo: String? = null, val note: String? = null, val daVerificare: Boolean = false, val link: String? = null)
@Serializable data class Immagine(val nome: String, val url: String)
@Serializable data class Volante(val t: Long = 0, val lat: Double? = null, val lon: Double? = null, val ft: Double? = null, val kt: Double? = null, val prua: Double? = null)
@Serializable data class Registrazione(
  val t: Long? = null, val cs: String? = null, val lat: Double? = null, val lon: Double? = null, val ft: Double? = null, val kt: Double? = null,
  val squawk: String? = null, val terra: Boolean = false,
)
@Serializable data class Identita(val cs: String? = null, val reg: String? = null, val modello: String? = null, val primo: Long? = null, val ultimo: Long? = null)
@Serializable data class Volo(
  val inizio: Long, val fine: Long, val punti: Int = 0, val da: Aeroporto? = null, val daCerto: Boolean = false,
  val a: Aeroporto? = null, val aCerto: Boolean = false, val nostriMin: Int? = null,
)
@Serializable data class SchemaScheda(
  val tipo: String, val nome: String = "", val t: Long? = null, val lat: Double? = null, val lon: Double? = null, val raggioNm: Double? = null,
  val minuti: Double? = null, val ft: Double? = null, val zona: String? = null,
)
@Serializable data class AvvisoScheda(val t: Long? = null, val tipo: String = "", val titolo: String = "", val letto: Boolean = false)
@Serializable data class AnomaliaScheda(val t: Long? = null, val tipo: String = "", val nome: String = "", val motivo: String = "")
@Serializable data class Scheda(
  val hex: String, val nome: String = "", val condiviso: Boolean = false, val cs: String? = null, val reg: String? = null, val modello: String? = null,
  val corretto: Boolean = false, val paese: String = "ZZ", val operatore: String? = null, val operatoreOrigine: String? = null, val logo: String? = null,
  val rarita: String = "Common", val raritaSpiegazione: String = "", val squawk: String? = null, val emergenza: String? = null, val segno: String? = null,
  val preferito: Boolean = false, val nota: String? = null, val noteAuto: List<String> = emptyList(), val lista: String? = null, val listaEtichetta: String? = null,
  val interesse: Boolean = false, val listaPerche: String? = null, val watchlist: List<VoceWatchlist> = emptyList(), val immagini: List<Immagine> = emptyList(),
  val primo: Long? = null, val ultimo: Long? = null, val giorniVisti: Int = 0, val giorniDiFila: Int = 0, val registrazioni: Int = 0,
  val ftMax: Double? = null, val ktMax: Double? = null, @SerialName("giorni_attivi_90") val giorniAttivi90: Int = 0,
  val perOra: List<Int> = emptyList(), val perGiorno: Map<String, Int> = emptyMap(), val lat: Double? = null, val lon: Double? = null, val prua: Double? = null,
  val inVolo: Volante? = null, val ultime: List<Registrazione> = emptyList(), val identita: List<Identita> = emptyList(), val voliTotali: Int = 0,
  val voli: List<Volo> = emptyList(), val schemi: List<SchemaScheda> = emptyList(), val avvisi: List<AvvisoScheda> = emptyList(),
  val anomalie: List<AnomaliaScheda> = emptyList(), val pagina: String = "",
)
@Serializable data class Foto(val thumb: String? = null, val thumbLarge: String? = null, val link: String? = null, val fotografo: String? = null, val fonte: String? = null)

/** condividi.php/LINGUA/GIORNI/HEX?dati=1: testi, link e immagini pronti, per numero di giorni. */
@Serializable data class DatiCondivisione(
  val nome: String = "", val link: Map<String, String> = emptyMap(), val img: Map<String, String> = emptyMap(),
  val periodo: Map<String, String> = emptyMap(), val testo: Map<String, String> = emptyMap(),
)

// --- Elenchi ---

@Serializable data class RigaSchema(
  val id: Int = 0, val t: Long? = null, val hex: String, val tipo: String, val lat: Double? = null, val lon: Double? = null, val raggioNm: Double? = null,
  val minuti: Double? = null, val ft: Double? = null, val zona: String? = null, val nota: String? = null, val cs: String? = null, val reg: String? = null,
  val modello: String? = null, val operatore: String? = null, val lista: String? = null,
)
@Serializable data class Posto(val n: Int, val velivoli: Int = 0, val lat: Double, val lon: Double)
@Serializable data class Schemi(val conta: Map<String, Int> = emptyMap(), val velivoli: Int = 0, val troppi: Boolean = false, val posti: List<Posto> = emptyList(), val righe: List<RigaSchema> = emptyList())

@Serializable data class Base(
  val icao: String, val nome: String = "", val lat: Double? = null, val lon: Double? = null,
  val partenze: Int = 0, val arrivi: Int = 0, val velivoli: Int = 0, val certi: Int = 0,
)
@Serializable data class Rotta(val da: Aeroporto, val a: Aeroporto, val n: Int = 0, val velivoli: Int = 0, val certi: Int = 0)
@Serializable data class VoloBase(
  val hex: String, val cs: String? = null, val reg: String? = null, val modello: String? = null, val lista: String? = null, val inizio: Long, val fine: Long,
  val da: Aeroporto? = null, val daCerto: Boolean = false, val a: Aeroporto? = null, val aCerto: Boolean = false,
)
@Serializable data class Basi(
  val base: Aeroporto? = null, val voli: Int = 0, val conPartenza: Int = 0, val conArrivo: Int = 0, val locali: Int = 0, val velivoli: Int = 0,
  val basi: List<Base> = emptyList(), val rotte: List<Rotta> = emptyList(), val ultimi: List<VoloBase> = emptyList(),
)
@Serializable data class EpisodioGps(val t: Long, val lat: Double, val lon: Double, val aerei: Int = 0, val scarsi: Int = 0, val persi: Int = 0, val livello: Int = 0)
@Serializable data class Gps(
  val ore: Int = 0, val passaggi: Int = 0, val scarsi: Int = 0, val dal: Long? = null, val celle: List<List<Double>> = emptyList(),
  val episodi: List<EpisodioGps> = emptyList(), val troppi: Boolean = false,
)

@Serializable data class Avviso(
  val id: Int, val t: Long? = null, val tipo: String = "", val hex: String? = null, val titolo: String = "", val dettaglio: String? = null,
  val letto: Boolean = false, val nota: String? = null, val notaDi: String? = null,
)
@Serializable data class Avvisi(val totale: Int = 0, val pagina: Int = 1, val pagine: Int = 1, val nonLetti: Int = 0, val righe: List<Avviso> = emptyList())
@Serializable data class AvvisiNuovi(val ultimoId: Int = 0, val nonLetti: Int = 0, val totale: Int = 0, val righe: List<Avviso> = emptyList())
@Serializable data class NonLetti(val nonLetti: Int = 0)

@Serializable data class Anomalia(
  val t: Long? = null, val tipo: String = "", val nome: String = "", val hex: String? = null, val cs: String? = null, val operatore: String? = null,
  val motivo: String = "", val reg: String? = null, val modello: String? = null,
)
@Serializable data class Anomalie(val conta: Map<String, Int> = emptyMap(), val tipi: Map<String, String> = emptyMap(), val troppe: Boolean = false, val righe: List<Anomalia> = emptyList())

@Serializable data class Preferito(
  val hex: String, val nota: String? = null, val cs: String? = null, val reg: String? = null, val modello: String? = null,
  val primo: Long? = null, val ultimo: Long? = null, val rarita: String = "Common",
)
@Serializable data class Preferiti(val righe: List<Preferito> = emptyList())
@Serializable data class Dispositivo(val id: Int, val nome: String = "", val creato: Long = 0, val usato: Long = 0, val questo: Boolean = false)
@Serializable data class Dispositivi(val righe: List<Dispositivo> = emptyList())

// --- Diario ---

@Serializable data class GiornoDiario(
  val giorno: String, val pubblicato: Boolean = true, val testo: Boolean = false, val contatti: Int = 0, val velivoli: Int = 0,
  val interesse: Int = 0, val schemi: Int = 0, val rari: Int = 0, val emergenze: Int = 0,
)
@Serializable data class Diario(val totale: Int = 0, val pagina: Int = 1, val pagine: Int = 1, val righe: List<GiornoDiario> = emptyList())
@Serializable data class VoceDiario(val giorno: String, val pubblicato: Boolean = true, val testo: String? = null, val modello: String? = null, val sintesi: Sintesi? = null)
@Serializable data class Totali(val events: Int = 0, val distinctHex: Int = 0, val rare: Int = 0, val emergencies: Int = 0, val interest: Int = 0, val patterns: Int = 0)
@Serializable data class VoloGiorno(
  val hex: String, val cs: String? = null, val modello: String? = null, val lista: String? = null, val inizio: Long = 0, val fine: Long = 0,
  val tratti: List<List<List<Double>>> = emptyList(),
) { val nome get() = cs ?: hex.uppercase() }
@Serializable data class PuntoGiorno(val hex: String, val cs: String? = null, val modello: String? = null, val lista: String? = null, val t: Long = 0, val lat: Double, val lon: Double) { val nome get() = cs ?: hex.uppercase() }
@Serializable data class SchemaGiorno(val tipo: String = "", val lat: Double, val lon: Double, val raggioNm: Double = 0.0)
@Serializable data class Rotte(val voli: List<VoloGiorno> = emptyList(), val punti: List<PuntoGiorno> = emptyList(), val schemi: List<SchemaGiorno> = emptyList())
@Serializable data class PerOperatore(val operator: String? = null, val n: Int = 0)
@Serializable data class PerPaese(val country: String? = null, val n: Int = 0)
@Serializable data class PerModello(val modelT: String? = null, val n: Int = 0)
@Serializable data class VeloDiario(
  val hex: String? = null, val callsign: String? = null, val reg: String? = null, val modelT: String? = null, val operator: String? = null, val n: Int = 0,
  val rarity: String? = null, val list: String? = null, val color: String? = null, val first: String? = null, val last: String? = null, val new: Boolean = false,
)
@Serializable data class InteresseDiario(val contacts: List<VeloDiario> = emptyList())
@Serializable data class SchemaDiario(
  val hex: String? = null, val callsign: String? = null, val type: String = "", val area: String? = null, val radiusNm: Double? = null,
  val minutes: Double? = null, val altFt: Double? = null, val time: String? = null,
)
@Serializable data class EmergenzaDiario(val oraIt: String? = null, val hex: String? = null, val callsign: String? = null, val squawk: String? = null, val label: String? = null)
@Serializable data class Sintesi(
  val totals: Totali = Totali(), val byHour: List<Int> = emptyList(), val byOperator: List<PerOperatore> = emptyList(), val byCountry: List<PerPaese> = emptyList(),
  val byModel: List<PerModello> = emptyList(), val repeatAircraft: List<VeloDiario> = emptyList(), val rareContacts: List<VeloDiario> = emptyList(),
  val emergencies: List<EmergenzaDiario> = emptyList(), val interest: InteresseDiario? = null, val patterns: List<SchemaDiario> = emptyList(),
  val watchlist: List<VeloDiario> = emptyList(),
)

// --- Statistiche: le chiavi sono quelle di stats_dati(), senza snake_case (vedi [Api.jsonPiano]) ---

@Serializable data class ModelloConta(@SerialName("model_t") val modello: String? = null, val cnt: Int = 0)
@Serializable data class RaritaConta(val rarity: String = "", val cnt: Int = 0)
@Serializable data class VelocitaModello(@SerialName("model_t") val modello: String? = null, @SerialName("avg_speed") val kt: Double = 0.0)
@Serializable data class GiornoConta(val day: String = "", val cnt: Int = 0)
@Serializable data class HexConta(val hex: String = "", val callsign: String? = null, val cnt: Int = 0)
@Serializable data class NominativoConta(val callsign: String? = null, val cnt: Int = 0)
@Serializable data class MarcheConta(val reg: String? = null, val cnt: Int = 0)
@Serializable data class SquawkConta(val squawk: String? = null, val cnt: Int = 0)
@Serializable data class Primato(
  val hex: String = "", val callsign: String? = null, @SerialName("model_t") val modello: String? = null, @SerialName("alt_ft") val ft: Double? = null, @SerialName("gs_kt") val kt: Double? = null,
  @SerialName("max_consecutive_days") val diFila: Int? = null, @SerialName("seen_count") val giorni: Int? = null,
)
@Serializable data class Emergenza(
  @SerialName("first_seen_utc") val quando: String = "", val hex: String = "", val callsign: String? = null, val reg: String? = null,
  @SerialName("model_t") val modello: String? = null, val squawk: String = "",
)
@Serializable data class Statistiche(
  val haInteresse: Boolean = false, val dbSize: String = "", val numEvents: Int = 0, val numAircraft: Int = 0, val numIdentities: Int = 0, val numActiveDays: Int = 0,
  val altBins: Map<String, Int> = emptyMap(), val models: List<ModelloConta> = emptyList(), val rarity: List<RaritaConta> = emptyList(),
  val speedData: List<VelocitaModello> = emptyList(), val dates: List<GiornoConta> = emptyList(), val topHexes: List<HexConta> = emptyList(),
  val countryLabels: List<String> = emptyList(), val countryValues: List<Int> = emptyList(), val topOperators: Map<String, Int> = emptyMap(),
  val topCallsigns: List<NominativoConta> = emptyList(), val topRegs: List<MarcheConta> = emptyList(),
  val recordAlt: Primato? = null, val recordSpeed: Primato? = null, val recordStreak: Primato? = null, val recordConsistency: Primato? = null, val busiestDay: GiornoConta? = null,
  val heatmapDayNames: List<String> = emptyList(), val heatmapMatrix: List<List<Int>> = emptyList(), val heatmapMax: Int = 0,
  val squawkTop: List<SquawkConta> = emptyList(), val emergencySquawks: List<Emergenza> = emptyList(),
)

// --- Aeroporto osservato e stazione ---

@Serializable data class Pista(val nome: String = "", val a: List<Double> = emptyList(), val b: List<Double> = emptyList())
@Serializable data class Meteo(val t: Long = 0, val qnh: Int = 0, val ventoDa: Double? = null, val ventoKt: Double? = null)
@Serializable data class InZona(val hex: String, val cs: String? = null, val reg: String? = null, val modello: String? = null, val nm: Double = 0.0, val ft: Double? = null, val kt: Double? = null)
@Serializable data class NumeriCampo(val passaggi: Int = 0, val velivoli: Int = 0, val giorni: Int = 0, val privati: Int = 0)
@Serializable data class ManovraConta(val tipo: String = "", val nome: String = "", val come: String = "", val certe: Int = 0, val probabili: Int = 0)
@Serializable data class Abituale(val hex: String, val reg: String? = null, val cs: String? = null, val modello: String? = null, val giorni: Int = 0, val ultimo: Long? = null)
@Serializable data class ManovraFatta(val t: Long = 0, val certo: Boolean = false, val testo: String = "")
@Serializable data class Passaggio(
  val t: Long, val hex: String, val inizio: Long = 0, val cs: String? = null, val reg: String? = null, val modello: String? = null, val lista: String? = null,
  val tipo: String = "", val nome: String = "", val icona: String = "", val certo: Boolean = false, val pista: String? = null, val nm: Double? = null, val ftMin: Double? = null,
  val manovre: List<ManovraFatta> = emptyList(), val punti: List<List<Double>> = emptyList(),
)
@Serializable data class Campo(
  val icao: String = "", val nome: String = "", val lat: Double = 0.0, val lon: Double = 0.0, val quota: Double = 0.0, val raggioNm: Double = 5.0, val quotaMax: Double = 0.0,
  val piste: List<Pista> = emptyList(), val meteo: Meteo? = null, val adesso: List<InZona> = emptyList(), val numeri: NumeriCampo = NumeriCampo(),
  val perPista: Map<String, Int> = emptyMap(), val manovre: List<ManovraConta> = emptyList(), val griglia: List<List<Int>> = emptyList(),
  val abituali: List<Abituale> = emptyList(), val passaggi: List<Passaggio> = emptyList(),
)
@Serializable data class VoloStazione(
  val hex: String, val inizio: Long, val ultimo: Long, val minuti: Int = 0, val rssi: Double? = null, val lista: String? = null, val cs: String? = null, val modello: String? = null,
)
@Serializable data class Stazione(
  val nome: String = "", val viva: Boolean = false, val adesso: Int = 0, val ultima: Long? = null, val passoOre: Int = 1, val ore: List<List<Double?>> = emptyList(),
  val celle: List<List<Double?>> = emptyList(), val voliTotali: Int = 0, val quotaNostri: Double? = null, val media: Double? = null, val insieme: Double? = null,
  val messaggi: Double? = null, val segnale: Double? = null, val rumore: Double? = null, val disponibilita: Double? = null, val voli: List<VoloStazione> = emptyList(),
)
