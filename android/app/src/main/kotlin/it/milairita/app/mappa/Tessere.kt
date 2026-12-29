package it.milairita.app.mappa

import android.graphics.Bitmap
import android.graphics.BitmapFactory
import android.util.LruCache
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.graphics.ImageBitmap
import androidx.compose.ui.graphics.asImageBitmap
import it.milairita.app.dati.aspetta
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.CoroutineStart
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.Job
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext
import okhttp3.OkHttpClient
import okhttp3.Request

/** Le tessere dello sfondo, le stesse del sito: base scura e nomi dei luoghi, due strati separati. */
class Tessere(private val http: OkHttpClient) {
  enum class Strato(val nome: String) { BASE("World_Dark_Gray_Base"), NOMI("World_Dark_Gray_Reference") }
  data class Id(val strato: Strato, val z: Int, val x: Int, val y: Int)

  private val pronte = object : LruCache<Id, Bitmap>(48 * 1024 * 1024) {
    override fun sizeOf(k: Id, v: Bitmap) = v.byteCount
  }
  private val immagini = HashMap<Id, ImageBitmap>()
  private val inArrivo = HashMap<Id, Job>()
  private val fallite = HashMap<Id, Long>()
  private val viste = HashMap<Any, Set<Id>>()
  private val ambito = CoroutineScope(SupervisorJob() + Dispatchers.Main.immediate)

  /** Cambia a ogni tessera arrivata: chi disegna la legge e si ridisegna. */
  var versione by mutableIntStateOf(0)
    private set

  /** Solo dal thread principale. */
  fun prendi(id: Id): ImageBitmap? {
    val b = pronte.get(id) ?: return null
    return immagini.getOrPut(id) { b.asImageBitmap() }
  }

  /**
   * Chiede le tessere che la cartina [chi] ha in vista e lascia perdere quelle che non guarda più nessuno:
   * possono esserci due cartine insieme (tablet), e una non deve annullare le tessere dell'altra.
   */
  fun servono(chi: Any, ids: List<Id>) {
    viste[chi] = ids.toHashSet()
    sfoltisci()
    val ora = System.currentTimeMillis()
    for (id in ids) {
      if (id in inArrivo || pronte.get(id) != null || ora - (fallite[id] ?: 0) < 15_000) continue
      // LAZY: il lavoro si registra prima di partire, perché può anche finire subito
      val j = ambito.launch(start = CoroutineStart.LAZY) {
        val b = try { scarica(id) } catch (e: CancellationException) { throw e } catch (_: Exception) { null }
        if (b != null) { pronte.put(id, b); fallite.remove(id) } else { fallite[id] = System.currentTimeMillis() }
        inArrivo.remove(id)
        if (immagini.size > 600) immagini.keys.retainAll { pronte.get(it) != null }
        versione++
        if (b == null) { delay(15_500); versione++ }     // un altro tentativo, se è ancora in vista
      }
      inArrivo[id] = j
      j.start()
    }
  }

  /** La cartina [chi] non c'è più. */
  fun lascia(chi: Any) { viste.remove(chi); sfoltisci() }

  /** Prima si tolgono dall'elenco e poi si annullano: annullare fa ripartire subito la coroutine. */
  private fun sfoltisci() {
    val via = superflue(inArrivo.keys, viste.values)
    via.mapNotNull { inArrivo.remove(it) }.forEach { it.cancel() }
  }

  private suspend fun scarica(id: Id): Bitmap? {
    val r = http.newCall(Request.Builder().url("https://server.arcgisonline.com/ArcGIS/rest/services/Canvas/${id.strato.nome}/MapServer/tile/${id.z}/${id.y}/${id.x}").build()).aspetta()
    return withContext(Dispatchers.IO) {
      r.use { x ->
        if (!x.isSuccessful) return@use null
        val b = x.body.bytes()
        BitmapFactory.decodeByteArray(b, 0, b.size, BitmapFactory.Options().apply { if (id.strato == Strato.BASE) inPreferredConfig = Bitmap.Config.RGB_565 })
      }
    }
  }

  companion object {
    /** Le tessere in arrivo che nessuna cartina ha più in vista, in un elenco a parte. */
    fun <T> superflue(inArrivo: Set<T>, viste: Collection<Set<T>>): List<T> = inArrivo.filter { x -> viste.none { x in it } }

    const val ZOOM_MAX = 16
    const val CREDITO = "Tiles © Esri — Esri, HERE, Garmin, © OpenStreetMap"
  }
}
