package it.milairita.app

import android.Manifest
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.os.Build
import android.webkit.CookieManager
import androidx.core.app.NotificationCompat
import androidx.core.app.NotificationManagerCompat
import androidx.core.content.ContextCompat
import androidx.work.Constraints
import androidx.work.CoroutineWorker
import androidx.work.ExistingPeriodicWorkPolicy
import androidx.work.NetworkType
import androidx.work.OneTimeWorkRequestBuilder
import androidx.work.PeriodicWorkRequestBuilder
import androidx.work.WorkManager
import androidx.work.WorkerParameters
import org.json.JSONObject
import java.net.HttpURLConnection
import java.net.URL
import java.util.concurrent.TimeUnit

/**
 * Conteggio degli alert non letti tramite alerts_count.php, usando il cookie di
 * sessione (MILAIRSESSID) della WebView. Endpoint riservato a collaboratore/admin:
 * senza sessione valida risponde 401/403 e qui si restituisce null.
 */
object AlertsApi {
  fun unreadCount(baseUrl: String): Int? {
    if (baseUrl.isBlank()) return null
    return try {
      val url = URL(baseUrl + "alerts_count.php")
      val cookie = CookieManager.getInstance().getCookie(url.toString())
      if (cookie.isNullOrEmpty()) return null
      val conn = url.openConnection() as HttpURLConnection
      try {
        conn.connectTimeout = 10_000
        conn.readTimeout = 10_000
        conn.instanceFollowRedirects = false
        conn.setRequestProperty("Cookie", cookie)
        conn.setRequestProperty("Accept", "application/json")
        conn.setRequestProperty("User-Agent", "MilAirApp/${BuildConfig.VERSION_NAME} (Android)")
        if (conn.responseCode != 200) return null
        val body = conn.inputStream.bufferedReader().use { it.readText() }
        JSONObject(body).optInt("count", -1).takeIf { it >= 0 }
      } finally {
        conn.disconnect()
      }
    } catch (_: Exception) {
      null
    }
  }
}

object AlertNotifier {
  const val CHANNEL = "alerts"
  private const val ID = 1001

  fun ensureChannel(ctx: Context) {
    val ch = NotificationChannel(CHANNEL, ctx.getString(R.string.channel_alerts), NotificationManager.IMPORTANCE_HIGH)
    ch.description = ctx.getString(R.string.channel_alerts_desc)
    ctx.getSystemService(NotificationManager::class.java).createNotificationChannel(ch)
  }

  fun canPost(ctx: Context): Boolean =
    Build.VERSION.SDK_INT < 33 ||
      ContextCompat.checkSelfPermission(ctx, Manifest.permission.POST_NOTIFICATIONS) == PackageManager.PERMISSION_GRANTED

  fun post(ctx: Context, count: Int, newOnes: Int) {
    if (!canPost(ctx)) return
    ensureChannel(ctx)
    val intent = Intent(ctx, MainActivity::class.java)
      .putExtra(MainActivity.EXTRA_PATH, Pages.ALERT.path)
      .addFlags(Intent.FLAG_ACTIVITY_SINGLE_TOP or Intent.FLAG_ACTIVITY_CLEAR_TOP)
    val pi = PendingIntent.getActivity(ctx, 0, intent, PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT)
    Lingua.applica(Prefs(ctx).language)   // il worker gira anche ad app chiusa
    val title = if (newOnes == 1) t("1 nuovo alert MilAir") else t("%d nuovi alert MilAir", newOnes)
    val n = NotificationCompat.Builder(ctx, CHANNEL)
      .setSmallIcon(R.drawable.ic_stat_alert)
      .setColor(0xFFF2A33A.toInt())
      .setContentTitle(title)
      .setContentText(t("Non letti in totale: %d — tocca per aprire le notifiche", count))
      .setNumber(count)
      .setContentIntent(pi)
      .setAutoCancel(true)
      .setCategory(NotificationCompat.CATEGORY_MESSAGE)
      .build()
    try {
      NotificationManagerCompat.from(ctx).notify(ID, n)
    } catch (_: SecurityException) {
    }
  }

  fun cancel(ctx: Context) = NotificationManagerCompat.from(ctx).cancel(ID)
}

class AlertWorker(ctx: Context, params: WorkerParameters) : CoroutineWorker(ctx, params) {
  override suspend fun doWork(): Result {
    val prefs = Prefs(applicationContext)
    if (!prefs.notify) return Result.success()
    val count = AlertsApi.unreadCount(prefs.baseUrl) ?: return Result.success()
    val last = prefs.lastAlertCount.coerceAtLeast(0)
    if (count > last) AlertNotifier.post(applicationContext, count, count - last)
    prefs.lastAlertCount = count
    return Result.success()
  }

  companion object {
    private const val NAME = "milair-alerts"

    /** Controllo immediato (pulsante nelle impostazioni). */
    fun runNow(ctx: Context) {
      WorkManager.getInstance(ctx).enqueue(OneTimeWorkRequestBuilder<AlertWorker>().build())
    }

    fun schedule(ctx: Context, prefs: Prefs) {
      val wm = WorkManager.getInstance(ctx)
      if (!prefs.notify || prefs.baseUrl.isBlank()) {
        wm.cancelUniqueWork(NAME)
        return
      }
      val req = PeriodicWorkRequestBuilder<AlertWorker>(prefs.notifyMinutes.toLong().coerceAtLeast(15), TimeUnit.MINUTES)
        .setConstraints(Constraints.Builder().setRequiredNetworkType(NetworkType.CONNECTED).build())
        .build()
      wm.enqueueUniquePeriodicWork(NAME, ExistingPeriodicWorkPolicy.UPDATE, req)
    }
  }
}
