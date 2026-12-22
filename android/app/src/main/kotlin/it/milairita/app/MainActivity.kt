package it.milairita.app

import android.Manifest
import android.content.Intent
import android.content.pm.ApplicationInfo
import android.graphics.Color
import android.net.Uri
import android.os.Build
import android.os.Bundle
import android.os.SystemClock
import android.view.WindowManager
import android.webkit.ValueCallback
import android.webkit.WebChromeClient
import android.webkit.WebView
import androidx.activity.compose.setContent
import androidx.activity.SystemBarStyle
import androidx.activity.enableEdgeToEdge
import androidx.activity.result.contract.ActivityResultContracts
import androidx.biometric.BiometricManager
import androidx.biometric.BiometricManager.Authenticators.BIOMETRIC_WEAK
import androidx.biometric.BiometricManager.Authenticators.DEVICE_CREDENTIAL
import androidx.biometric.BiometricPrompt
import androidx.core.content.ContextCompat
import androidx.core.view.WindowCompat
import androidx.core.view.WindowInsetsCompat
import androidx.core.view.WindowInsetsControllerCompat
import androidx.fragment.app.FragmentActivity
import it.milairita.app.ui.MilAirApp
import it.milairita.app.ui.theme.MilAirITATheme

class MainActivity : FragmentActivity() {
  lateinit var c: AppController
    private set

  private var fileCallback: ValueCallback<Array<Uri>>? = null
  private var stoppedAt = 0L

  private val fileChooser = registerForActivityResult(ActivityResultContracts.StartActivityForResult()) { r ->
    fileCallback?.onReceiveValue(WebChromeClient.FileChooserParams.parseResult(r.resultCode, r.data))
    fileCallback = null
  }

  private val notifPermission = registerForActivityResult(ActivityResultContracts.RequestPermission()) {}

  override fun onCreate(savedInstanceState: Bundle?) {
    super.onCreate(savedInstanceState)
    // tema scuro fisso: icone chiare nelle barre di sistema
    enableEdgeToEdge(SystemBarStyle.dark(Color.TRANSPARENT), SystemBarStyle.dark(Color.TRANSPARENT))
    if (applicationInfo.flags and ApplicationInfo.FLAG_DEBUGGABLE != 0) WebView.setWebContentsDebuggingEnabled(true)

    c = AppController(this)
    Lingua.applica(c.prefs.language)
    AlertNotifier.ensureChannel(this)
    AlertWorker.schedule(this, c.prefs)
    if (c.prefs.biometric && canAuthenticate()) c.locked = true
    handleIntent(intent)

    setContent {
      MilAirITATheme { MilAirApp(c) }
    }
  }

  override fun onNewIntent(intent: Intent) {
    super.onNewIntent(intent)
    handleIntent(intent)
  }

  private fun handleIntent(intent: Intent?) {
    val path = intent?.getStringExtra(EXTRA_PATH) ?: return
    intent.removeExtra(EXTRA_PATH)
    // L'attivita' e' esportata: un'altra app potrebbe chiederci qualsiasi pagina con la sessione
    // aperta (logout.php). Solo le destinazioni delle scorciatoie e della notifica.
    if (path !in setOf("map.php", "index.php?today=1", Pages.ALERT.path)) return
    if (c.baseUrl.isNotBlank()) c.openPath(path)
  }

  override fun onStart() {
    super.onStart()
    if (c.prefs.biometric && stoppedAt > 0 && canAuthenticate() &&
      SystemClock.elapsedRealtime() - stoppedAt > c.prefs.lockMinutes * 60_000L
    ) {
      c.locked = true
    }
    c.setWebTimers(running = true)
    c.refreshAlerts()
  }

  override fun onStop() {
    super.onStop()
    stoppedAt = SystemClock.elapsedRealtime()
    c.saveState()
    // In background niente auto-refresh di tabella/mappa: risparmio batteria e
    // dati. Gli alert li controlla il worker.
    c.setWebTimers(running = false)
  }

  override fun onPause() {
    super.onPause()
    c.saveState()
  }

  fun requestNotificationPermissionIfNeeded() {
    if (Build.VERSION.SDK_INT >= 33 && c.prefs.notify && !AlertNotifier.canPost(this)) {
      notifPermission.launch(Manifest.permission.POST_NOTIFICATIONS)
    }
  }

  fun showFileChooser(callback: ValueCallback<Array<Uri>>, params: WebChromeClient.FileChooserParams): Boolean {
    fileCallback?.onReceiveValue(null)
    fileCallback = callback
    return try {
      fileChooser.launch(params.createIntent())
      true
    } catch (_: Exception) {
      fileCallback = null
      false
    }
  }

  fun setKeepScreenOn(on: Boolean) {
    if (on) window.addFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON)
    else window.clearFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON)
  }

  fun setMonitorMode(on: Boolean) {
    val ctl = WindowCompat.getInsetsController(window, window.decorView)
    if (on) {
      ctl.systemBarsBehavior = WindowInsetsControllerCompat.BEHAVIOR_SHOW_TRANSIENT_BARS_BY_SWIPE
      ctl.hide(WindowInsetsCompat.Type.systemBars())
    } else {
      ctl.show(WindowInsetsCompat.Type.systemBars())
    }
  }

  fun canAuthenticate(): Boolean =
    BiometricManager.from(this).canAuthenticate(BIOMETRIC_WEAK or DEVICE_CREDENTIAL) == BiometricManager.BIOMETRIC_SUCCESS

  fun unlock() {
    if (!canAuthenticate()) {
      c.locked = false
      return
    }
    val prompt = BiometricPrompt(this, ContextCompat.getMainExecutor(this), object : BiometricPrompt.AuthenticationCallback() {
      override fun onAuthenticationSucceeded(result: BiometricPrompt.AuthenticationResult) {
        c.locked = false
      }
    })
    prompt.authenticate(
      BiometricPrompt.PromptInfo.Builder()
        .setTitle(t("Sblocca MilAir ITA"))
        .setAllowedAuthenticators(BIOMETRIC_WEAK or DEVICE_CREDENTIAL)
        .build()
    )
  }

  companion object {
    const val EXTRA_PATH = "path"
  }
}
