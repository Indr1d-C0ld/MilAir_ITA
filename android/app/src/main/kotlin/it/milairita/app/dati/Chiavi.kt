package it.milairita.app.dati

import android.security.keystore.KeyGenParameterSpec
import android.security.keystore.KeyProperties
import android.util.Base64
import java.security.KeyStore
import javax.crypto.Cipher
import javax.crypto.KeyGenerator
import javax.crypto.SecretKey
import javax.crypto.spec.GCMParameterSpec

/**
 * La chiave d'accesso data dal server (mai la password), cifrata con una chiave AES che resta
 * nel Keystore di Android: fuori da questo telefono il testo salvato non serve a niente.
 */
class Chiavi(private val prefs: Prefs) {
  @Volatile private var inChiaro: String? = null
  @Volatile private var letta = false

  val token: String?
    @Synchronized get() {
      if (!letta) {
        inChiaro = prefs.accessoCifrato.takeIf { it.isNotEmpty() }?.let { decifra(it) }
        letta = true
      }
      return inChiaro
    }

  @Synchronized fun salva(token: String?) {
    prefs.accessoCifrato = token?.let { cifra(it) } ?: ""
    inChiaro = token
    letta = true
  }

  /** Rilegge dalle impostazioni alla prossima richiesta. */
  @Synchronized fun dimenticaMemoria() { letta = false }

  private fun chiave(): SecretKey {
    val ks = KeyStore.getInstance(DEPOSITO).apply { load(null) }
    (ks.getKey(NOME, null) as? SecretKey)?.let { return it }
    return KeyGenerator.getInstance(KeyProperties.KEY_ALGORITHM_AES, DEPOSITO).apply {
      init(
        KeyGenParameterSpec.Builder(NOME, KeyProperties.PURPOSE_ENCRYPT or KeyProperties.PURPOSE_DECRYPT)
          .setBlockModes(KeyProperties.BLOCK_MODE_GCM)
          .setEncryptionPaddings(KeyProperties.ENCRYPTION_PADDING_NONE)
          .setKeySize(256)
          .build()
      )
    }.generateKey()
  }

  private fun cifra(testo: String): String {
    val c = Cipher.getInstance(CIFRARIO).apply { init(Cipher.ENCRYPT_MODE, chiave()) }
    return Base64.encodeToString(c.iv + c.doFinal(testo.toByteArray()), Base64.NO_WRAP)
  }

  /** null se la chiave del Keystore non c'è più (dati ripristinati, blocco schermo azzerato): si rientra. */
  private fun decifra(testo: String): String? = try {
    val b = Base64.decode(testo, Base64.NO_WRAP)
    val c = Cipher.getInstance(CIFRARIO).apply { init(Cipher.DECRYPT_MODE, chiave(), GCMParameterSpec(128, b, 0, 12)) }
    String(c.doFinal(b, 12, b.size - 12))
  } catch (_: Exception) {
    null
  }

  private companion object {
    const val DEPOSITO = "AndroidKeyStore"
    const val NOME = "milair-accesso"
    const val CIFRARIO = "AES/GCM/NoPadding"
  }
}
