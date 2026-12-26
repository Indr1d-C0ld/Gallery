package io.github.indr1dc0ld.gallery

import android.content.Context
import android.os.Build
import android.security.keystore.KeyGenParameterSpec
import android.security.keystore.KeyProperties
import android.util.Base64
import kotlinx.coroutines.suspendCancellableCoroutine
import okhttp3.Cache
import okhttp3.CacheControl
import okhttp3.Call
import okhttp3.Callback
import okhttp3.FormBody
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

/** [http] 0 = non si e' arrivati al server. [uso]: dove e' usata l'immagine, se il server chiede conferma. [riprovabile]: puo' andare bene piu' tardi, senza cambiare niente. */
class ApiErrore(val http: Int, messaggio: String, val uso: String = "") : Exception(messaggio) {
    val riprovabile get() = http == 0 || http == 429 || http >= 500
}

/** I permessi del token, con i nomi che usa il pannello. */
val PERMESSI = mapOf("upload" to "caricare", "read" to "leggere", "edit" to "modificare", "share" to "condividere", "private" to "private")

data class Album(val nome: String, val quante: Int)

/** Chi siamo per il server e che cosa accetta (api/images.php?what=info). */
data class Info(
    val versione: String, val nome: String, val permessi: List<String>,
    val byteMax: Long, val pixelMax: Long, val album: List<Album>, val etichette: List<Album> = emptyList(),
    /** L'ultima versione dell'app che questa Gallery conosce, e dove si scarica. Da Gallery 1.4.0. */
    val app: String = "", val appDove: String = "",
) {
    fun puo(p: String) = p in permessi
    /** C'e' una versione dell'app piu' nuova di [mia]? */
    fun appNuova(mia: String) = app.isNotEmpty() && appDove.isNotEmpty() && !almeno(mia, app)
    /** L'archivio si sfoglia da Gallery 1.3.0: prima l'API non consegnava le immagini. */
    val sfogliabile get() = puo("read") && almeno(versione, "1.3.0")
    companion object {
        fun da(j: JSONObject): Info {
            val t = j.obj("token"); val l = j.obj("limits")
            return Info(j.str("version"), t.str("name"), t.arr("scopes").stringhe(),
                l.optLong("bytes", 20L * 1024 * 1024), l.optLong("pixels", 40_000_000L),
                voci(j, "albums"), voci(j, "tags"),
                j.obj("android").str("version"), j.obj("android").str("url").takeIf { it.startsWith("https://") }.orEmpty())
        }
        private fun voci(j: JSONObject, k: String) = j.arr(k).oggetti().map { Album(it.str("name"), it.optInt("n")) }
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

    private fun immagine(server: String, token: String, codice: String) = richiesta(server, "image.php", token).let { r ->
        r.url(r.build().url.newBuilder().addQueryParameter("c", codice).build())
    }

    /** Annullando la coroutine si interrompe anche la richiesta. */
    private suspend fun esegui(r: Request): JSONObject = chiama(client, r, ::leggi)

    private suspend fun <T> chiama(client: OkHttpClient, r: Request, leggi: (Response) -> T): T = suspendCancellableCoroutine { c ->
        val call = client.newCall(r)
        c.invokeOnCancellation { call.cancel() }
        call.enqueue(object : Callback {
            override fun onFailure(call: Call, e: IOException) { if (c.isActive) c.resumeWithException(ApiErrore(0, "Il server non risponde: controlla la rete.")) }
            override fun onResponse(call: Call, response: Response) {
                val esito = runCatching { response.use(leggi) }.recoverCatching { throw if (it is IOException) ApiErrore(0, "Collegamento interrotto.") else it }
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
        if (!j.optBoolean("ok")) throw ApiErrore(if (rs.isSuccessful) 422 else rs.code, spiega(rs.code, j), j.str("in_use"))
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

    /* ---------------------------------------------------------- archivio */

    suspend fun cerca(server: String, token: String, f: Filtro, pagina: Int, per: Int): JSONObject {
        val r = richiesta(server, "images.php", token)
        val u = r.build().url.newBuilder().addQueryParameter("page", "$pagina").addQueryParameter("per", "$per")
        if (f.testo.isNotBlank()) u.addQueryParameter("q", f.testo.trim())
        if (f.album != null) u.addQueryParameter("folder", f.album)
        if (f.etichetta.isNotEmpty()) u.addQueryParameter("tag", f.etichetta)
        if (f.vista == Vista.PRIVATE) u.addQueryParameter("private", "1")
        if (f.vista == Vista.CESTINO) u.addQueryParameter("trash", "1")
        return esegui(r.url(u.build()).build())
    }

    suspend fun dettaglio(server: String, token: String, codice: String): JSONObject = esegui(immagine(server, token, codice).build())

    suspend fun azione(server: String, token: String, codice: String, campi: Map<String, String>): JSONObject =
        esegui(immagine(server, token, codice).post(FormBody.Builder().apply { campi.forEach { (k, v) -> add(k, v) } }.build()).build())

    @Volatile private var conMemoria: OkHttpClient? = null
    private fun perImmagini(ctx: Context) = conMemoria ?: synchronized(this) {
        conMemoria ?: client.newBuilder().cache(Cache(File(ctx.cacheDir, "immagini"), 150L * 1024 * 1024)).build().also { conMemoria = it }
    }

    /**
     * I byte di un'immagine, anche privata. [versione] sta nell'indirizzo e cambia con il file: cio'
     * che e' gia' sul telefono con quella versione va bene senza richiederlo. [misura]: «thumb=1» o «w=1920».
     */
    suspend fun file(ctx: Context, server: String, token: String, codice: String, versione: String, misura: String): ByteArray {
        val r = immagine(server, token, codice)
        val u = r.build().url.newBuilder().addQueryParameter("file", "1").addQueryParameter(misura.substringBefore('='), misura.substringAfter('=')).addQueryParameter("v", versione)
        r.url(u.build()).header("Accept", "image/*").cacheControl(CacheControl.Builder().maxStale(30, TimeUnit.DAYS).build())
        val leggi = { rs: Response ->
            if (!rs.isSuccessful) throw ApiErrore(rs.code, "Immagine non disponibile (HTTP ${rs.code}).")
            rs.body.bytes()
        }
        return try { chiama(perImmagini(ctx), r.build(), leggi) } catch (e: ApiErrore) {
            // senza rete va bene anche una copia piu' vecchia
            if (e.http != 0) throw e
            try { chiama(perImmagini(ctx), r.cacheControl(CacheControl.FORCE_CACHE).build(), leggi) } catch (_: ApiErrore) { throw e }
        }
    }

    fun dimenticaImmagini(ctx: Context) { try { perImmagini(ctx).cache?.evictAll() } catch (_: IOException) { } }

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
