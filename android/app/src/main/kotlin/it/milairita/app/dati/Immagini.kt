package it.milairita.app.dati

import android.content.Context
import android.graphics.Bitmap
import android.graphics.BitmapFactory
import android.util.LruCache
import androidx.compose.ui.graphics.ImageBitmap
import androidx.compose.ui.graphics.asImageBitmap
import it.milairita.app.BuildConfig
import java.io.File
import java.util.concurrent.TimeUnit
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import okhttp3.Cache
import okhttp3.Dispatcher
import okhttp3.OkHttpClient
import okhttp3.Request

/**
 * Immagini del server, foto reali e tessere della cartina. Un client a parte: la chiave d'accesso
 * non esce mai verso siti di altri. Le copie sul telefono seguono le regole di chi le pubblica.
 */
class Immagini(ctx: Context, private val api: Api) {
  val http: OkHttpClient = OkHttpClient.Builder()
    .cache(Cache(File(ctx.cacheDir, "immagini"), 96L * 1024 * 1024))
    .dispatcher(Dispatcher().apply { maxRequestsPerHost = 8 })
    .connectTimeout(12, TimeUnit.SECONDS).readTimeout(20, TimeUnit.SECONDS).callTimeout(40, TimeUnit.SECONDS)
    .addInterceptor { it.proceed(it.request().newBuilder().header("User-Agent", "MilAirApp/${BuildConfig.VERSION_NAME} (Android)").build()) }
    .build()

  private val pronte = object : LruCache<String, Bitmap>(24 * 1024 * 1024) {
    override fun sizeOf(k: String, v: Bitmap) = v.byteCount
  }

  /** null se non c'è o non è un'immagine. [lato] = quanti pixel servono al massimo: non si decodifica di più. */
  suspend fun prendi(url: String, lato: Int): ImageBitmap? {
    val u = api.assoluto(url) ?: return null
    val chiave = "$lato $u"
    pronte.get(chiave)?.let { return it.asImageBitmap() }
    val b = scarica(u) ?: return null
    return withContext(Dispatchers.Default) { decodifica(b, lato) }?.also { pronte.put(chiave, it) }?.asImageBitmap()
  }

  suspend fun scarica(url: String): ByteArray? = try {
    val r = http.newCall(Request.Builder().url(url).build()).aspetta()
    withContext(Dispatchers.IO) { r.use { x -> if (x.isSuccessful && x.body.contentLength() <= MASSIMO) x.body.bytes() else null } }
  } catch (e: CancellationException) {
    throw e
  } catch (_: Exception) {
    null
  }

  private fun decodifica(b: ByteArray, lato: Int): Bitmap? {
    val o = BitmapFactory.Options().apply { inJustDecodeBounds = true }
    BitmapFactory.decodeByteArray(b, 0, b.size, o)
    if (o.outWidth <= 0) return null
    var s = 1
    while (maxOf(o.outWidth, o.outHeight) / (s * 2) >= lato) s *= 2
    return BitmapFactory.decodeByteArray(b, 0, b.size, BitmapFactory.Options().apply { inSampleSize = s })
  }

  private companion object { const val MASSIMO = 15L * 1024 * 1024 }
}
