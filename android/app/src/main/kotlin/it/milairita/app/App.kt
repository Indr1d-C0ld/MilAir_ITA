package it.milairita.app

import android.app.Application
import android.content.Context
import it.milairita.app.dati.Api
import it.milairita.app.dati.Chiavi
import it.milairita.app.dati.Immagini
import it.milairita.app.dati.Prefs
import it.milairita.app.mappa.Tessere

/** Quello che vive quanto il processo: impostazioni, accesso, rete, immagini. */
class App : Application() {
  val prefs by lazy { Prefs(this) }
  val chiavi by lazy { Chiavi(prefs) }
  val api by lazy { Api(this, prefs, chiavi) }
  val immagini by lazy { Immagini(this, api) }
  val tessere by lazy { Tessere(immagini.http) }

  override fun onCreate() {
    super.onCreate()
    prefs.lasciaLaVersione1(this)
    Lingua.applica(prefs.language)
  }
}

val Context.app: App get() = applicationContext as App
