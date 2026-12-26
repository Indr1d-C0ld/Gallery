package io.github.indr1dc0ld.gallery

import android.content.ClipData
import android.content.ClipboardManager
import android.content.Context
import android.content.Intent
import android.os.Build
import android.widget.Toast
import org.json.JSONArray
import org.json.JSONObject
import java.net.URI
import java.net.URLDecoder
import java.time.Instant
import java.time.LocalDate
import java.time.ZoneId
import java.time.format.DateTimeFormatter
import java.util.Locale

/* ------------------------------------------------------------------ JSON */

fun JSONObject.str(k: String, d: String = ""): String = if (has(k) && !isNull(k)) optString(k, d) else d
fun JSONObject.obj(k: String): JSONObject = optJSONObject(k) ?: JSONObject()
fun JSONObject.arr(k: String): JSONArray = optJSONArray(k) ?: JSONArray()
fun JSONArray.oggetti(): List<JSONObject> = (0 until length()).mapNotNull { optJSONObject(it) }
fun JSONArray.stringhe(): List<String> = (0 until length()).map { optString(it) }

/* ------------------------------------------------------------------ formati */

fun peso(b: Long): String = if (b < 1048576) "${maxOf(1, b / 1024)} KB" else "%.1f MB".format(Locale.ITALY, b / 1048576.0)

/** «1 foto», «3 foto»: foto non cambia, il resto della frase si'. */
fun quante(n: Int, una: String, tante: String): String = if (n == 1) una else tante.replace("#", "$n")

/** Confronta versioni «1.10.2»; quella illeggibile vale zero. */
fun almeno(versione: String, minima: String): Boolean {
    fun n(s: String) = s.split('.').map { it.toIntOrNull() ?: 0 }.let { v -> List(3) { v.getOrElse(it) { 0 } } }
    val a = n(versione); val b = n(minima)
    return (0..2).firstOrNull { a[it] != b[it] }?.let { a[it] > b[it] } ?: true
}

/** «viaggi, Roma ,viaggi» -> [viaggi, Roma]: senza vuoti ne' doppioni, maiuscole a parte. */
fun etichette(s: String): List<String> = s.split(',').map { it.trim().trimStart('#').replace(Regex("\\s+"), " ") }.filter { it.isNotEmpty() }.distinctBy { it.lowercase() }

/** «14:40» oggi, «ieri 14:40», «21 dic 14:40», «21/12/2025». */
fun quando(ms: Long, oggi: LocalDate = LocalDate.now()): String {
    val t = Instant.ofEpochMilli(ms).atZone(ZoneId.systemDefault()); val g = t.toLocalDate()
    fun f(p: String) = t.format(DateTimeFormatter.ofPattern(p, Locale.ITALY))
    return when {
        g == oggi -> f("HH:mm"); g == oggi.minusDays(1) -> "ieri " + f("HH:mm")
        g.year == oggi.year -> f("d MMM HH:mm"); else -> f("dd/MM/yyyy")
    }
}

/* ------------------------------------------------------------------ indirizzo e collegamento */

private val IN_CASA = setOf("localhost", "127.0.0.1", "10.0.2.2")

/**
 * Dall'indirizzo scritto a mano alla cartella di Gallery: aggiunge https://, toglie la pagina
 * («…/gallery/admin/index.php») e la barra finale. In chiaro (http) solo verso questo stesso
 * dispositivo, per le prove: il token non deve viaggiare leggibile. Null se non va bene.
 */
fun normalizzaServer(s: String): String? {
    var u = s.trim()
    if (u.isEmpty()) return null
    if (!u.contains("://")) u = "https://$u"
    u = u.substringBefore('#').substringBefore('?').trimEnd('/')
    if (u.substringAfterLast('/').endsWith(".php")) u = u.substringBeforeLast('/').trimEnd('/')
    if (u.endsWith("/admin")) u = u.removeSuffix("/admin").trimEnd('/')
    val uri = try { URI(u) } catch (_: Exception) { return null }
    if (uri.host.isNullOrEmpty() || uri.userInfo != null) return null
    return if (uri.scheme == "https" || uri.scheme == "http" && uri.host in IN_CASA) u else null
}

/** Cio' che il pannello passa all'app: dove sta Gallery e il token di questo telefono. */
data class Richiesta(val server: String, val token: String)

private val TOKEN = Regex("[A-Za-z0-9_-]{16,128}")
fun tokenValido(t: String) = TOKEN.matches(t)

/** «gallery-app://collega?u=…&t=…»; null se manca qualcosa o l'indirizzo non va bene. */
fun leggiCollegamento(dati: String?): Richiesta? {
    if (dati == null || !dati.startsWith("gallery-app://collega?")) return null
    val p = dati.substringAfter('?').substringBefore('#').split('&').associate {
        it.substringBefore('=') to try { URLDecoder.decode(it.substringAfter('=', ""), "UTF-8") } catch (_: Exception) { "" }
    }
    val server = normalizzaServer(p["u"].orEmpty()) ?: return null
    val token = p["t"].orEmpty()
    return if (tokenValido(token)) Richiesta(server, token) else null
}

/* ------------------------------------------------------------------ preferenze */

object Preferenze {
    private fun p(ctx: Context) = ctx.getSharedPreferences("preferenze", Context.MODE_PRIVATE)

    fun server(ctx: Context): String = p(ctx).getString("server", null) ?: normalizzaServer(BuildConfig.SERVER) ?: ""
    fun server(ctx: Context, s: String) { p(ctx).edit().putString("server", s).apply() }

    /** L'ultima risposta di ?what=info: permessi, limiti, album. Serve anche senza rete. */
    fun info(ctx: Context): Info? = p(ctx).getString("info", null)?.let { try { Info.da(JSONObject(it)) } catch (_: Exception) { null } }
    fun info(ctx: Context, j: JSONObject?) { p(ctx).edit().putString("info", j?.toString()).apply() }

    /** L'ultimo album scelto, riproposto alla volta dopo. */
    fun album(ctx: Context): String = p(ctx).getString("album", "")!!
    fun album(ctx: Context, a: String) { p(ctx).edit().putString("album", a).apply() }

    fun chieste(ctx: Context): Boolean = p(ctx).getBoolean("notifiche_chieste", false)
    fun segnaChieste(ctx: Context) { p(ctx).edit().putBoolean("notifiche_chieste", true).apply() }

    /** La versione nuova dell'app a cui si e' risposto «Non ora»: si riparla della successiva. */
    fun saltata(ctx: Context): String = p(ctx).getString("saltata", "")!!
    fun saltata(ctx: Context, v: String) { p(ctx).edit().putString("saltata", v).apply() }

    fun dimentica(ctx: Context) { p(ctx).edit().remove("info").remove("album").apply() }
}

/* ------------------------------------------------------------------ copia e condividi */

fun copia(ctx: Context, testo: String) {
    ctx.getSystemService(ClipboardManager::class.java).setPrimaryClip(ClipData.newPlainText("Gallery", testo))
    // da Android 13 il sistema mostra gia' da se' che cosa e' stato copiato
    if (Build.VERSION.SDK_INT < 33) Toast.makeText(ctx, "Copiato", Toast.LENGTH_SHORT).show()
}

fun condividi(testo: String): Intent = Intent.createChooser(
    Intent(Intent.ACTION_SEND).setType("text/plain").putExtra(Intent.EXTRA_TEXT, testo), null)
