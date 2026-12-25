package io.github.indr1dc0ld.gallery

import android.content.Context
import android.os.Build
import android.security.keystore.KeyGenParameterSpec
import android.security.keystore.KeyProperties
import android.util.Base64
import kotlinx.coroutines.suspendCancellableCoroutine
import okhttp3.Call
import okhttp3.Callback
import okhttp3.HttpUrl.Companion.toHttpUrlOrNull
import okhttp3.MediaType
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.MultipartBody
import okhttp3.OkHttpClient
import okhttp3.Request
import okhttp3.RequestBody
import okhttp3.Response
import okio.BufferedSink
import okio.source
import org.json.JSONObject
import java.io.File
import java.io.IOException
import java.security.KeyStore
import java.util.concurrent.TimeUnit
import javax.crypto.Cipher
import javax.crypto.KeyGenerator
import javax.crypto.SecretKey
import javax.crypto.spec.GCMParameterSpec
import kotlin.coroutines.resume
import kotlin.coroutines.resumeWithException

/**
 * Il token di questo telefono, l'unico segreto che l'app conserva: cifrato da una chiave AES del
 * Keystore di Android, che non esce dal dispositivo. I backup dell'app sono disattivati.
 */
object Segreti {
    private const val ALIAS = "gallery-segreti"
    private fun p(ctx: Context) = ctx.getSharedPreferences("segreti", Context.MODE_PRIVATE)

    fun token(ctx: Context): String? = p(ctx).getString("token", null)?.let {
        try { decifra(it) } catch (_: Exception) { null }
    }

    fun token(ctx: Context, v: String?) {
        p(ctx).edit().apply { if (v == null) remove("token") else putString("token", cifra(v)) }.apply()
    }

    private fun chiave(): SecretKey {
        val ks = KeyStore.getInstance("AndroidKeyStore").apply { load(null) }
        (ks.getKey(ALIAS, null) as? SecretKey)?.let { return it }
        val g = KeyGenerator.getInstance(KeyProperties.KEY_ALGORITHM_AES, "AndroidKeyStore")
        g.init(KeyGenParameterSpec.Builder(ALIAS, KeyProperties.PURPOSE_ENCRYPT or KeyProperties.PURPOSE_DECRYPT)
            .setBlockModes(KeyProperties.BLOCK_MODE_GCM)
            .setEncryptionPaddings(KeyProperties.ENCRYPTION_PADDING_NONE)
            .setKeySize(256).build())
        return g.generateKey()
    }

    private fun cifra(testo: String): String {
        val c = Cipher.getInstance("AES/GCM/NoPadding")
        c.init(Cipher.ENCRYPT_MODE, chiave())
        return Base64.encodeToString(c.iv, Base64.NO_WRAP) + ":" +
            Base64.encodeToString(c.doFinal(testo.toByteArray(Charsets.UTF_8)), Base64.NO_WRAP)
    }

    private fun decifra(s: String): String {
        val (iv, dati) = s.split(":", limit = 2).map { Base64.decode(it, Base64.NO_WRAP) }
        val c = Cipher.getInstance("AES/GCM/NoPadding")
        c.init(Cipher.DECRYPT_MODE, chiave(), GCMParameterSpec(128, iv))
        return String(c.doFinal(dati), Charsets.UTF_8)
    }
}

/** [http] 0 = non si e' arrivati al server. [riprovabile]: puo' andare bene piu' tardi, senza cambiare niente. */
class ApiErrore(val http: Int, messaggio: String) : Exception(messaggio) {
    val riprovabile get() = http == 0 || http == 429 || http >= 500
}

data class Album(val nome: String, val quante: Int)

/** Chi siamo per il server e che cosa accetta (api/images.php?what=info). */
data class Info(
    val versione: String, val nome: String, val permessi: List<String>,
    val byteMax: Long, val pixelMax: Long, val album: List<Album>,
) {
    fun puo(p: String) = p in permessi
    companion object {
        fun da(j: JSONObject): Info {
            val t = j.obj("token"); val l = j.obj("limits")
            return Info(j.str("version"), t.str("name"), t.arr("scopes").stringhe(),
                l.optLong("bytes", 20L * 1024 * 1024), l.optLong("pixels", 40_000_000L),
                j.arr("albums").oggetti().map { Album(it.str("name"), it.optInt("n")) })
        }
    }
}

object Api {
    private val client: OkHttpClient by lazy {
        OkHttpClient.Builder()
            .connectTimeout(15, TimeUnit.SECONDS).writeTimeout(60, TimeUnit.SECONDS)
            .readTimeout(120, TimeUnit.SECONDS)   // il server prepara le miniature prima di rispondere
            // Il token va solo al server scelto: un redirect non se lo porta dietro altrove.
            .followRedirects(false).followSslRedirects(false)
            .build()
    }
    private val agente = "GalleryApp/${BuildConfig.VERSION_NAME} (Android ${Build.VERSION.RELEASE})"

    private fun richiesta(server: String, pagina: String, token: String): Request.Builder {
        val u = "$server/api/$pagina".toHttpUrlOrNull() ?: throw ApiErrore(400, "Indirizzo di Gallery non valido.")
        return Request.Builder().url(u).header("User-Agent", agente).header("Accept", "application/json").header("X-Api-Token", token)
    }

    /** Annullando la coroutine si interrompe anche la richiesta. */
    private suspend fun esegui(r: Request): JSONObject = suspendCancellableCoroutine { c ->
        val call = client.newCall(r)
        c.invokeOnCancellation { call.cancel() }
        call.enqueue(object : Callback {
            override fun onFailure(call: Call, e: IOException) { if (c.isActive) c.resumeWithException(ApiErrore(0, "Il server non risponde: controlla la rete.")) }
            override fun onResponse(call: Call, response: Response) {
                val esito = runCatching { response.use(::leggi) }.recoverCatching { throw if (it is IOException) ApiErrore(0, "Collegamento interrotto.") else it }
                if (c.isActive) esito.fold({ c.resume(it) }, { c.resumeWithException(it) })
            }
        })
    }

    private fun leggi(rs: Response): JSONObject {
        val testo = rs.body.string()
        val j = try { JSONObject(testo) } catch (_: Exception) {
            throw ApiErrore(rs.code, when {
                rs.isRedirect -> "Il server rimanda a un altro indirizzo: scrivi quello definitivo."
                rs.code == 401 -> "Il server chiede una password: qui l'API non risponde con il solo token."
                rs.code == 404 -> "A questo indirizzo non c'è Gallery: controlla la cartella."
                rs.code == 413 -> "Il server rifiuta un file così grande."
                else -> "Risposta inattesa dal server (HTTP ${rs.code})."
            }).let { if (rs.isSuccessful) ApiErrore(422, it.message!!) else it }
        }
        if (!j.optBoolean("ok")) throw ApiErrore(if (rs.isSuccessful) 422 else rs.code, spiega(rs.code, j))
        return j
    }

    private fun spiega(codice: Int, j: JSONObject): String = when (codice) {
        403 -> if (j.has("scope")) "Al token manca il permesso «${j.str("scope")}»: collega di nuovo il telefono dal pannello." else j.str("error")
        401 -> "Il token non vale più (${j.str("error", "rifiutato")}): collega di nuovo il telefono dal pannello."
        else -> j.str("error", "Errore $codice")
    }

    suspend fun info(server: String, token: String): JSONObject {
        val j = try { esegui(richiesta(server, "images.php?what=info", token).build()) } catch (e: ApiErrore) {
            // una Gallery che non conosce ?what=info pretende «leggere»
            throw if (e.http == 403) ApiErrore(403, VECCHIA) else e
        }
        if (j.str("app") != "gallery") throw ApiErrore(422, VECCHIA)
        return j
    }

    suspend fun carica(server: String, token: String, file: File, tipo: String, v: Voce, avanzamento: (Float) -> Unit): JSONObject {
        val corpo = MultipartBody.Builder().setType(MultipartBody.FORM)
            .addFormDataPart("title", v.titolo).addFormDataPart("alt", v.alt).addFormDataPart("folder", v.album)
            .addFormDataPart("private", if (v.privata) "1" else "0")
            .addFormDataPart("img", "foto." + tipo.substringAfter('/').replace("jpeg", "jpg"), Contato(file, tipo.toMediaType(), avanzamento))
            .build()
        return esegui(richiesta(server, "upload.php", token).post(corpo).build())
    }

    private const val VECCHIA = "Serve Gallery 1.2.0 o più recente: aggiorna quella sul server."
}

/** Il file che dice a che punto e' l'invio. */
private class Contato(private val f: File, private val tipo: MediaType, private val dillo: (Float) -> Unit) : RequestBody() {
    override fun contentType() = tipo
    override fun contentLength() = f.length()
    override fun writeTo(sink: BufferedSink) {
        val tot = f.length().coerceAtLeast(1); var fatti = 0L; var detto = 0f
        f.source().use { s ->
            while (true) {
                val n = s.read(sink.buffer, 64 * 1024)
                if (n < 0) break
                fatti += n; sink.emitCompleteSegments()
                val q = fatti.toFloat() / tot
                if (q - detto >= .02f || q >= 1f) { detto = q; dillo(q) }
            }
        }
    }
}
