package it.milairita.app.dati

import android.content.Context
import it.milairita.app.BuildConfig
import it.milairita.app.Lingua
import it.milairita.app.t
import java.io.File
import java.io.IOException
import java.util.concurrent.TimeUnit
import javax.net.ssl.SSLException
import kotlin.coroutines.resume
import kotlin.coroutines.resumeWithException
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.suspendCancellableCoroutine
import kotlinx.coroutines.withContext
import kotlinx.serialization.DeserializationStrategy
import kotlinx.serialization.ExperimentalSerializationApi
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonNamingStrategy
import kotlinx.serialization.serializer
import okhttp3.Cache
import okhttp3.CacheControl
import okhttp3.Call
import okhttp3.Callback
import okhttp3.FormBody
import okhttp3.HttpUrl
import okhttp3.HttpUrl.Companion.toHttpUrlOrNull
import okhttp3.OkHttpClient
import okhttp3.Request
import okhttp3.Response

/** Un errore da mostrare: [codice] è quello di api.php, oppure «rete», «tls», «risposta», «indirizzo». */
class ApiErrore(val codice: String, messaggio: String, val stato: Int = 0) : Exception(messaggio)

/** Una risposta e l'istante (ms) in cui è arrivata; [copia] = la rete non c'è, è quella salvata sul telefono. */
data class Letto<T>(val dati: T, val istante: Long, val copia: Boolean = false)

/** Il client di api.php: una funzione per leggere, una per scrivere. */
class Api(ctx: Context, private val prefs: Prefs, val chiavi: Chiavi) {
  /** Copie delle risposte sul telefono: con l'ETag quasi sempre basta un 304, e senza rete si mostra l'ultima. */
  private val cache = Cache(File(ctx.cacheDir, "api"), 24L * 1024 * 1024)

  val http: OkHttpClient = OkHttpClient.Builder()
    .cache(cache)
    .connectTimeout(12, TimeUnit.SECONDS).readTimeout(30, TimeUnit.SECONDS).callTimeout(45, TimeUnit.SECONDS)
    // la chiave d'accesso va solo all'indirizzo scritto dall'utente: un rimando non la porta altrove
    .followRedirects(false).followSslRedirects(false)
    .addNetworkInterceptor { giro ->
      // «no-cache» del server vieta di usare la copia senza chiedere: max-age=0 vuol dire lo stesso,
      // ma lascia servire quella vecchia quando la rete non c'è
      val r = giro.proceed(giro.request())
      if (r.header("ETag") == null && r.code != 304) r else r.newBuilder().header("Cache-Control", "private, max-age=0").build()
    }
    .build()

  fun radice(): HttpUrl? = prefs.baseUrl.toHttpUrlOrNull()

  /** Un indirizzo relativo del server (photos/C130.jpg?v=1) o già completo. */
  fun assoluto(url: String): String? = radice()?.resolve(url)?.toString()

  suspend inline fun <reified T> leggi(risorsa: String, vararg parametri: Pair<String, Any?>): Letto<T> =
    leggi(risorsa, parametri.asList(), serializer<T>(), if (T::class == Statistiche::class) jsonPiano else json)

  suspend fun <T> leggi(risorsa: String, parametri: List<Pair<String, Any?>>, forma: DeserializationStrategy<T>, formato: Json): Letto<T> {
    val richiesta = richiesta(indirizzo(risorsa, parametri))
    return try {
      chiedi(richiesta).usa { interpreta(it, forma, formato) }
    } catch (e: IOException) {
      val salvata = runCatching { chiedi(richiesta.newBuilder().cacheControl(CacheControl.FORCE_CACHE).build()).usa { if (it.code == 504) null else interpreta(it, forma, formato).copy(copia = true) } }.getOrNull()
      salvata ?: throw diRete(e)
    }
  }

  suspend inline fun <reified T> scrivi(risorsa: String, vararg campi: Pair<String, Any?>): T = scrivi(risorsa, campi.asList(), serializer<T>())

  suspend fun <T> scrivi(risorsa: String, campi: List<Pair<String, Any?>>, forma: DeserializationStrategy<T>): T {
    val corpo = FormBody.Builder().apply { campi.forEach { (k, v) -> if (v != null) add(k, v.toString()) } }.build()
    return try {
      chiedi(richiesta(indirizzo(risorsa, emptyList())).newBuilder().post(corpo).build()).usa { interpreta(it, forma, json).dati }
    } catch (e: IOException) {
      throw diRete(e)
    }
  }

  /** I testi e le immagini da condividere li prepara già il sito (condividi.php). */
  suspend fun condivisione(hex: String, cs: String?): DatiCondivisione {
    val u = (radice() ?: throw ApiErrore("indirizzo", t("Indirizzo non valido."))).newBuilder()
      .addPathSegments("condividi.php/${Lingua.codice}/1/$hex").apply { cs?.let { addPathSegment(it) } }.addQueryParameter("dati", "1").build()
    return try {
      chiedi(richiesta(u, conChiave = false)).usa { r ->
        if (!r.isSuccessful) throw ApiErrore("risposta", t("Il server non ha dato i testi da condividere."), r.code)
        json.decodeFromString(DatiCondivisione.serializer(), r.body.string())
      }
    } catch (e: IOException) {
      throw diRete(e)
    }
  }

  suspend fun svuota() = withContext(Dispatchers.IO) { runCatching { cache.evictAll() } }

  // ---

  private fun indirizzo(risorsa: String, parametri: List<Pair<String, Any?>>): HttpUrl =
    (radice() ?: throw ApiErrore("indirizzo", t("Indirizzo non valido."))).newBuilder().addPathSegment("api.php").addQueryParameter("r", risorsa)
      .apply { parametri.forEach { (k, v) -> if (v != null && v != "") addQueryParameter(k, v.toString()) } }.build()

  private fun richiesta(u: HttpUrl, conChiave: Boolean = true) = Request.Builder().url(u)
    .header("X-MilAir-App", BuildConfig.VERSION_NAME)
    .header("User-Agent", "MilAirApp/${BuildConfig.VERSION_NAME} (Android)")
    .header("Accept-Language", Lingua.codice)
    .apply { if (conChiave) chiavi.token?.let { header("X-MilAir-Token", it) } }
    .build()

  private suspend fun chiedi(r: Request): Response = http.newCall(r).aspetta()

  private suspend fun <T> Response.usa(f: (Response) -> T): T = withContext(Dispatchers.IO) { use(f) }

  private fun <T> interpreta(r: Response, forma: DeserializationStrategy<T>, formato: Json): Letto<T> {
    val testo = r.body.string()
    val b = runCatching { json.decodeFromString(Busta.serializer(), testo) }.getOrNull()
      ?: throw ApiErrore("risposta", rispostaEstranea(r.code), r.code)
    if (!b.ok || b.dati == null) throw ApiErrore(b.codice ?: "interno", b.errore ?: t("Errore del server."), r.code)
    return try {
      Letto(formato.decodeFromJsonElement(forma, b.dati), r.receivedResponseAtMillis)
    } catch (e: IllegalArgumentException) {
      throw ApiErrore("risposta", t("Risposta del server non riconosciuta: forse l'app va aggiornata."), r.code)
    }
  }

  private fun rispostaEstranea(codice: Int) = when (codice) {
    404 -> t("A questo indirizzo non c'è una piattaforma MilAir ITA con le API per l'app (serve api.php).")
    in 300..399 -> t("Il server rimanda a un altro indirizzo: controlla quello scritto nelle impostazioni.")
    403 -> t("Il server rifiuta la richiesta (403).")
    else -> t("Il server non risponde come una piattaforma MilAir ITA (%d).", codice)
  }

  private fun diRete(e: IOException) = when (e) {
    is SSLException -> ApiErrore("tls", t("Connessione sicura non riuscita: il certificato del server non è valido per questo telefono."))
    else -> ApiErrore("rete", t("Il server non risponde: controlla la connessione."))
  }

  companion object {
    @OptIn(ExperimentalSerializationApi::class)
    val json = Json { ignoreUnknownKeys = true; coerceInputValues = true; explicitNulls = false; namingStrategy = JsonNamingStrategy.SnakeCase }
    val jsonPiano = Json { ignoreUnknownKeys = true; coerceInputValues = true; explicitNulls = false }
  }
}

/** Una chiamata OkHttp che si annulla con la coroutine. */
suspend fun Call.aspetta(): Response = suspendCancellableCoroutine { c ->
  c.invokeOnCancellation { cancel() }
  enqueue(object : Callback {
    override fun onFailure(call: Call, e: IOException) { if (!c.isCancelled) c.resumeWithException(e) }
    override fun onResponse(call: Call, response: Response) = c.resume(response) { _, r, _ -> r.close() }
  })
}
