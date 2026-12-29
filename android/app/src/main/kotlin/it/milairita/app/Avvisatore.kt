package it.milairita.app

import android.Manifest
import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.net.Uri
import android.os.Build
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
import it.milairita.app.dati.ApiErrore
import it.milairita.app.dati.Avviso
import it.milairita.app.dati.AvvisiNuovi
import java.util.concurrent.TimeUnit

/**
 * Le notifiche degli avvisi. Si confronta l'id dell'ultimo avviso, non il numero dei non letti:
 * con il numero, tre avvisi letti dal sito e due nuovi non facevano suonare niente.
 */
object Avvisatore {
  private const val CANALE = "alerts"
  private const val CANALE_EMERGENZE = "emergenze"
  private const val GRUPPO = "avvisi"
  private const val ID_GRUPPO = 1001
  private const val ID_ACCESSO = 1002
  private const val MASSIMO = 6
  const val EXTRA_DEST = "dest"

  /** Quali avvisi notificare e quale id ricordare. Al primo giro si prende solo nota di dove si è arrivati. */
  fun scegli(ultimoVisto: Int, r: AvvisiNuovi, muti: Set<String>): Pair<List<Avviso>, Int> {
    if (ultimoVisto < 0) return emptyList<Avviso>() to r.ultimoId
    // un database ripristinato riparte da id più bassi: si riparte da lì, senza suonare
    if (r.ultimoId < ultimoVisto) return emptyList<Avviso>() to r.ultimoId
    return r.righe.filter { it.id > ultimoVisto && !it.letto && it.tipo !in muti }.sortedBy { it.id } to r.ultimoId
  }

  fun canali(ctx: Context) {
    val m = ctx.getSystemService(NotificationManager::class.java)
    m.createNotificationChannel(NotificationChannel(CANALE, ctx.getString(R.string.channel_alerts), NotificationManager.IMPORTANCE_DEFAULT).apply { description = ctx.getString(R.string.channel_alerts_desc) })
    m.createNotificationChannel(NotificationChannel(CANALE_EMERGENZE, ctx.getString(R.string.channel_emergency), NotificationManager.IMPORTANCE_HIGH).apply { description = ctx.getString(R.string.channel_emergency_desc) })
  }

  fun permesso(ctx: Context): Boolean =
    Build.VERSION.SDK_INT < 33 || ContextCompat.checkSelfPermission(ctx, Manifest.permission.POST_NOTIFICATIONS) == PackageManager.PERMISSION_GRANTED

  private fun apri(ctx: Context, d: Dest): PendingIntent = PendingIntent.getActivity(
    ctx, 0,
    // l'indirizzo distingue un intent dall'altro: senza, tutte le notifiche aprirebbero l'ultimo contatto
    Intent(ctx, MainActivity::class.java).setData(Uri.parse("milair:$d")).putExtra(EXTRA_DEST, d.toString())
      .addFlags(Intent.FLAG_ACTIVITY_SINGLE_TOP or Intent.FLAG_ACTIVITY_CLEAR_TOP),
    PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT,
  )

  private fun base(ctx: Context, canale: String) = NotificationCompat.Builder(ctx, canale).setSmallIcon(R.drawable.ic_stat_alert).setColor(0xFFF2A33A.toInt()).setAutoCancel(true)

  private fun manda(ctx: Context, id: Int, n: Notification) = try { NotificationManagerCompat.from(ctx).notify(id, n) } catch (_: SecurityException) { }

  fun mostra(ctx: Context, avvisi: List<Avviso>, nonLetti: Int) {
    if (avvisi.isEmpty() || !permesso(ctx)) return
    canali(ctx)
    val emergenza = avvisi.any { it.tipo == "emergency_squawk" }
    for (a in avvisi.takeLast(MASSIMO)) {
      val (icona, tipo) = tipoAvviso(a.tipo)
      val dove = a.hex?.let { hexDi(it) }?.let { Dest(Pagina.SCHEDA, it) } ?: Dest(Pagina.AVVISI)
      manda(ctx, 2000 + a.id, base(ctx, if (a.tipo == "emergency_squawk") CANALE_EMERGENZE else CANALE)
        .setContentTitle(a.titolo).setContentText(a.dettaglio ?: tipo).setSubText("$icona $tipo")
        .setStyle(NotificationCompat.BigTextStyle().bigText(a.dettaglio ?: tipo))
        .setWhen((a.t ?: 0) * 1000).setShowWhen(a.t != null)
        .setCategory(if (a.tipo == "emergency_squawk") NotificationCompat.CATEGORY_ALARM else NotificationCompat.CATEGORY_EVENT)
        .setGroup(GRUPPO).setGroupAlertBehavior(NotificationCompat.GROUP_ALERT_SUMMARY)
        .setContentIntent(apri(ctx, dove)).build())
    }
    val stile = NotificationCompat.InboxStyle().also { s -> avvisi.takeLast(MASSIMO).reversed().forEach { s.addLine(tipoAvviso(it.tipo).first + " " + it.titolo) } }
      .setSummaryText(t("Da leggere: %d", nonLetti))
    manda(ctx, ID_GRUPPO, base(ctx, if (emergenza) CANALE_EMERGENZE else CANALE)
      .setContentTitle(if (avvisi.size == 1) t("Un nuovo avviso") else t("%d nuovi avvisi", avvisi.size)).setContentText(t("Da leggere: %d", nonLetti))
      .setStyle(stile).setNumber(nonLetti).setGroup(GRUPPO).setGroupSummary(true).setGroupAlertBehavior(NotificationCompat.GROUP_ALERT_SUMMARY)
      .setContentIntent(apri(ctx, Dest(Pagina.AVVISI))).build())
  }

  /** L'accesso non vale più: senza dirlo le notifiche smetterebbero in silenzio. */
  fun accessoFinito(ctx: Context) {
    if (!permesso(ctx)) return
    canali(ctx)
    manda(ctx, ID_ACCESSO, base(ctx, CANALE).setContentTitle(t("Avvisi fermi: accesso scaduto")).setContentText(t("Apri l'app ed entra di nuovo per riceverli."))
      .setContentIntent(apri(ctx, Dest(Pagina.AVVISI))).build())
  }

  fun togli(ctx: Context) = NotificationManagerCompat.from(ctx).cancelAll()

  private const val LAVORO = "milair-alerts"

  fun programma(ctx: Context) {
    val wm = WorkManager.getInstance(ctx)
    val p = ctx.app.prefs
    if (!p.notify || p.baseUrl.isEmpty() || p.accessoCifrato.isEmpty()) { wm.cancelUniqueWork(LAVORO); return }
    wm.enqueueUniquePeriodicWork(LAVORO, ExistingPeriodicWorkPolicy.UPDATE,
      PeriodicWorkRequestBuilder<ControlloAvvisi>(p.notifyMinutes.toLong().coerceAtLeast(15), TimeUnit.MINUTES)
        .setConstraints(Constraints.Builder().setRequiredNetworkType(NetworkType.CONNECTED).build()).build())
  }
  fun subito(ctx: Context) { WorkManager.getInstance(ctx).enqueue(OneTimeWorkRequestBuilder<ControlloAvvisi>().build()) }
}

class ControlloAvvisi(ctx: Context, p: WorkerParameters) : CoroutineWorker(ctx, p) {
  override suspend fun doWork(): Result {
    val a = applicationContext.app
    if (!a.prefs.notify || a.chiavi.token == null) return Result.success()
    Lingua.applica(a.prefs.language)
    return try {
      val l = a.api.leggi<AvvisiNuovi>("avvisi_nuovi", "dopo" to a.prefs.ultimoAvviso.takeIf { it >= 0 })
      if (l.copia) return Result.retry()
      val (nuovi, ultimo) = Avvisatore.scegli(a.prefs.ultimoAvviso, l.dati, a.prefs.tipiMuti)
      Avvisatore.mostra(applicationContext, nuovi, l.dati.nonLetti)
      a.prefs.ultimoAvviso = ultimo
      Result.success()
    } catch (e: ApiErrore) {
      if (e.codice == "token") {
        a.chiavi.salva(null)
        Avvisatore.accessoFinito(applicationContext)
        Avvisatore.programma(applicationContext)
        Result.success()
      } else if (e.codice == "rete" && runAttemptCount < 3) Result.retry() else Result.success()
    }
  }
}
