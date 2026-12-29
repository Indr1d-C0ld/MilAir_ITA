package it.milairita.app

import android.Manifest
import android.content.Intent
import android.graphics.Color
import android.os.Build
import android.os.Bundle
import android.os.SystemClock
import android.view.WindowManager
import androidx.activity.SystemBarStyle
import androidx.activity.compose.setContent
import androidx.activity.enableEdgeToEdge
import androidx.activity.result.contract.ActivityResultContracts
import androidx.activity.viewModels
import androidx.biometric.BiometricManager
import androidx.biometric.BiometricManager.Authenticators.BIOMETRIC_WEAK
import androidx.biometric.BiometricManager.Authenticators.DEVICE_CREDENTIAL
import androidx.biometric.BiometricPrompt
import androidx.core.content.ContextCompat
import androidx.core.view.WindowCompat
import androidx.core.view.WindowInsetsCompat
import androidx.core.view.WindowInsetsControllerCompat
import androidx.fragment.app.FragmentActivity
import it.milairita.app.ui.MilAir
import it.milairita.app.ui.theme.MilAirITATheme

class MainActivity : FragmentActivity() {
  private val c: Centro by viewModels()
  private var fermataAlle = 0L
  private val chiediNotifiche = registerForActivityResult(ActivityResultContracts.RequestPermission()) {}

  override fun onCreate(savedInstanceState: Bundle?) {
    super.onCreate(savedInstanceState)
    enableEdgeToEdge(SystemBarStyle.dark(Color.TRANSPARENT), SystemBarStyle.dark(Color.TRANSPARENT))
    Avvisatore.canali(this)
    Avvisatore.programma(this)
    if (savedInstanceState == null) {
      if (c.prefs.biometric && puoSbloccare()) c.bloccato = true
      leggi(intent)
    }
    setContent { MilAirITATheme { MilAir(c, this) } }
  }

  override fun onNewIntent(intent: Intent) {
    super.onNewIntent(intent)
    leggi(intent)
  }

  private fun leggi(intent: Intent?) {
    val d = intent?.getStringExtra(Avvisatore.EXTRA_DEST) ?: return
    intent.removeExtra(Avvisatore.EXTRA_DEST)
    Dest.esterna(d)?.let { if (c.configurato) c.apri(it) }
  }

  override fun onStart() {
    super.onStart()
    if (c.prefs.biometric && fermataAlle > 0 && SystemClock.elapsedRealtime() - fermataAlle > c.prefs.lockMinutes * 60_000L && puoSbloccare()) c.bloccato = true
    c.aggiornaStato()
    schermoAcceso(c.prefs.keepScreenOn || c.monitor)
  }

  override fun onStop() {
    super.onStop()
    fermataAlle = SystemClock.elapsedRealtime()
  }

  fun chiediPermessoNotifiche() {
    if (Build.VERSION.SDK_INT >= 33 && c.prefs.notify && !Avvisatore.permesso(this)) chiediNotifiche.launch(Manifest.permission.POST_NOTIFICATIONS)
  }

  fun schermoAcceso(si: Boolean) =
    if (si) window.addFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON) else window.clearFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON)

  /** Contenuto nascosto nelle app recenti e negli screenshot quando c'è lo sblocco. */
  fun riservato(si: Boolean) =
    if (si) window.addFlags(WindowManager.LayoutParams.FLAG_SECURE) else window.clearFlags(WindowManager.LayoutParams.FLAG_SECURE)

  fun barreDiSistema(visibili: Boolean) {
    val ctl = WindowCompat.getInsetsController(window, window.decorView)
    ctl.systemBarsBehavior = WindowInsetsControllerCompat.BEHAVIOR_SHOW_TRANSIENT_BARS_BY_SWIPE
    if (visibili) ctl.show(WindowInsetsCompat.Type.systemBars()) else ctl.hide(WindowInsetsCompat.Type.systemBars())
  }

  fun puoSbloccare(): Boolean = BiometricManager.from(this).canAuthenticate(BIOMETRIC_WEAK or DEVICE_CREDENTIAL) == BiometricManager.BIOMETRIC_SUCCESS

  fun sblocca() {
    if (!puoSbloccare()) { c.bloccato = false; return }   // l'utente ha tolto il blocco schermo: non c'è con che verificare
    BiometricPrompt(this, ContextCompat.getMainExecutor(this), object : BiometricPrompt.AuthenticationCallback() {
      override fun onAuthenticationSucceeded(result: BiometricPrompt.AuthenticationResult) { c.bloccato = false }
    }).authenticate(BiometricPrompt.PromptInfo.Builder().setTitle(t("Sblocca MilAir ITA")).setAllowedAuthenticators(BIOMETRIC_WEAK or DEVICE_CREDENTIAL).build())
  }
}
