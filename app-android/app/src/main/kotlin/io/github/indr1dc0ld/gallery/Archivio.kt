package io.github.indr1dc0ld.gallery

import android.content.Context
import android.graphics.ImageDecoder
import android.graphics.drawable.Drawable
import android.util.LruCache
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableLongStateOf
import androidx.compose.runtime.mutableStateListOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.graphics.ImageBitmap
import androidx.compose.ui.graphics.asAndroidBitmap
import androidx.compose.ui.graphics.asImageBitmap
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.Job
import kotlinx.coroutines.cancelAndJoin
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext
import org.json.JSONArray
import org.json.JSONObject
import java.io.File
import java.io.IOException
import java.nio.ByteBuffer
import java.time.OffsetDateTime
import kotlin.math.sqrt

enum class Vista { TUTTE, PRIVATE, CESTINO }

/** Che cosa si sta guardando. [album]: null = tutti, vuoto = le immagini senza album. */
data class Filtro(val testo: String = "", val album: String? = null, val etichetta: String = "", val vista: Vista = Vista.TUTTE) {
    /** Dopo una modifica l'immagine sta ancora qui? Il testo non si ricontrolla: lo sa solo il server. */
    fun tiene(i: Immagine) = (vista == Vista.CESTINO) == i.cestinata && (vista != Vista.PRIVATE || i.privata) &&
        (album == null || i.album == album) && (etichetta.isEmpty() || i.etichette.any { it.equals(etichetta, true) })

    /** Senza rete cerca il telefono, alla buona: ogni parola cercata deve cominciarne una dell'immagine. */
    fun trova(i: Immagine): Boolean {
        val parole = Regex("[^\\p{L}\\p{N}]+"); val ci = (listOf(i.titolo, i.descrizione, i.album) + i.etichette).flatMap { it.lowercase().split(parole) }
        val cerco = testo.lowercase().split(Regex("\\s+")).flatMap { it.substringAfter(':').split(parole) }.filter { it.isNotEmpty() }
        return tiene(i) && (testo.trim() == i.codice || cerco.all { c -> ci.any { it.startsWith(c) } })
    }
}

data class Immagine(
    val codice: String, val url: String, val versione: String, val versioneMini: String, val titolo: String, val descrizione: String,
    val album: String, val etichette: List<String>, val larga: Int, val alta: Int, val mime: String, val byte: Long, val data: Long,
    val privata: Boolean, val cestinata: Boolean,
) {
    companion object {
        fun da(j: JSONObject) = Immagine(j.str("id"), j.str("url"), j.str("version"), j.str("thumb").substringAfter("v=", ""), j.str("title"), j.str("alt"),
            j.str("folder"), j.arr("tags").stringhe(), j.optInt("width"), j.optInt("height"), j.str("mime"), j.optLong("size"), istante(j.str("created_at")),
            j.optBoolean("private"), j.optBoolean("trashed"))
    }
}

fun istante(iso: String): Long = try { OffsetDateTime.parse(iso).toInstant().toEpochMilli() } catch (_: Exception) { 0 }

data class Link(val token: String, val url: String, val stato: String, val scade: Long)
/** Cio' che l'elenco non dice: dove e' usata e i link a scadenza. */
data class Dettaglio(val codice: String, val viste: Int, val giorni: Int, val contate: Boolean, val citata: List<Pair<String, String>>, val link: List<Link>) {
    companion object {
        fun da(j: JSONObject): Dettaglio {
            val u = j.obj("usage")
            return Dettaglio(j.str("id"), u.optInt("views"), u.optInt("days"), u.optBoolean("stats"),
                j.arr("cited_in").oggetti().map { it.str("title").ifEmpty { it.str("url") } to it.str("url") },
                j.arr("shares").oggetti().map { Link(it.str("token"), it.str("url"), it.str("state"), istante(it.str("expires_at"))) })
        }
    }
}

/**
 * L'elenco dell'archivio sul telefono, per quando il server non risponde: tutto tranne il cestino,
 * riscritto a ogni lettura riuscita. Sta fra i file privati dell'app e si cancella scollegando.
 */
object Copia {
    private const val TETTO = 2000
    private fun file(ctx: Context) = File(ctx.filesDir, "archivio.json")

    @Synchronized fun salva(ctx: Context, immagini: List<JSONObject>) {
        // «delete» e' un indirizzo che elimina senza chiedere altro: non serve e non si conserva
        val j = JSONObject().put("quando", System.currentTimeMillis()).put("immagini", JSONArray(immagini.take(TETTO).onEach { it.remove("delete") }))
        val tmp = File(ctx.filesDir, "archivio.json.tmp"); tmp.writeText(j.toString()); tmp.renameTo(file(ctx))
    }

    @Synchronized fun leggi(ctx: Context): Pair<Long, List<Immagine>>? = try { JSONObject(file(ctx).readText()).let { it.optLong("quando") to it.arr("immagini").oggetti().map(Immagine::da) } } catch (_: Exception) { null }
    @Synchronized fun butta(ctx: Context) { file(ctx).delete() }
}

/** Una domanda da fare prima di procedere: il server dice che l'immagine e' in uso. */
class Domanda(val titolo: String, val testo: String, val tasto: String, val si: () -> Unit)

class Archivio(private val app: Context, private val scope: CoroutineScope, private val avvisa: (String) -> Unit, private val cambiato: () -> Unit) {
    var filtro by mutableStateOf(Filtro())
        private set
    val immagini = mutableStateListOf<Immagine>()
    var totale by mutableIntStateOf(0)
        private set
    var carico by mutableStateOf(false)
        private set
    var errore by mutableStateOf("")
        private set
    var finite by mutableStateOf(false)
        private set
    /** Il codice dell'immagine a schermo intero, e di quella con la scheda aperta. */
    var aperta by mutableStateOf<String?>(null)
    var scheda by mutableStateOf<Immagine?>(null)
        private set
    var dettaglio by mutableStateOf<Dettaglio?>(null)
        private set
    /** Perche' il dettaglio non c'e'. */
    var senzaDettaglio by mutableStateOf("")
        private set
    /** Il server non risponde: si guarda la copia sul telefono, di questo momento. 0 = si legge dal server. */
    var copiaDel by mutableLongStateOf(0L)
        private set
    /** La scheda ha modifiche da salvare. */
    var daSalvare by mutableStateOf(false)
    var scelte by mutableStateOf(emptySet<String>())
    /** Modifiche in corso: i tasti aspettano. */
    var lavoro by mutableStateOf(false)
        private set
    var domanda by mutableStateOf<Domanda?>(null)

    private var giro = 0
    private var lettura: Job? = null
    private var copiatura: Job? = null
    private var viste = -1        // foto caricate quando si e' letto l'elenco
    private val server get() = Preferenze.server(app)
    private fun token() = Segreti.token(app) ?: throw ApiErrore(401, "Telefono non collegato.")

    /* ---------------------------------------------------------- elenco */

    /** Aprendo la pagina: si legge la prima volta e quando nel frattempo si e' caricato qualcosa. */
    fun entra() { val n = caricate(); if (viste != n) aggiorna() }
    private fun caricate() = Coda.voci.value.count { it.stato == Stato.FATTA }

    fun cerca(f: Filtro) {
        if (f == filtro) return
        filtro = f; scelte = emptySet(); immagini.clear(); totale = 0; finite = false
        leggi(daCapo = true)
    }

    fun aggiorna() { cambiato(); leggi(daCapo = true) }
    fun altre() { if (!carico && !finite && errore.isEmpty()) leggi(daCapo = false) }
    fun riprova() = leggi(daCapo = immagini.isEmpty() || copiaDel > 0)

    private fun leggi(daCapo: Boolean) {
        lettura?.cancel()
        val g = ++giro; val f = filtro
        carico = true; errore = ""
        if (daCapo) viste = caricate()
        lettura = scope.launch {
            try {
                // Si riparte da quante se ne hanno: se qualcuna e' stata tolta le pagine sono scalate,
                // e la stessa pagina riletta porta quelle nuove senza saltarne.
                var p = if (daCapo) 1 else immagini.size / PER + 1
                while (true) {
                    val j = Api.cerca(server, token(), f, p, PER)
                    val lette = j.arr("images").oggetti().map(Immagine::da)
                    totale = j.optInt("total")
                    if (daCapo) { immagini.clear(); scelte = scelte intersect lette.map { it.codice }.toSet() }
                    val gia = immagini.mapTo(HashSet()) { it.codice }
                    val nuove = lette.filter { it.codice !in gia }
                    immagini += nuove
                    finite = p >= j.optInt("pages", 1); copiaDel = 0
                    if (finite || nuove.isNotEmpty()) break
                    p++
                }
                if (daCapo) copia()
            } catch (e: ApiErrore) {
                val c = if (g == giro && daCapo && e.http == 0 && f.vista != Vista.CESTINO) withContext(Dispatchers.IO) { Copia.leggi(app) } else null
                if (g == giro) {
                    if (daCapo) viste = -1
                    if (c == null) errore = e.message!!
                    else { immagini.clear(); immagini += c.second.filter(f::trova); totale = immagini.size; finite = true; copiaDel = c.first; scelte = scelte intersect immagini.map { it.codice }.toSet() }
                }
            } finally { if (g == giro) carico = false }
        }
    }

    private fun copia() {
        copiatura?.cancel()
        copiatura = scope.launch {
            try {
                val tutte = mutableListOf<JSONObject>(); var p = 1
                do { val j = Api.cerca(server, token(), Filtro(), p, 100); tutte += j.arr("images").oggetti() } while (p++ < j.optInt("pages", 1) && p <= 20)
                withContext(Dispatchers.IO) { Copia.salva(app, tutte) }
            } catch (_: ApiErrore) { /* resta quella di prima */ }
        }
    }

    fun scegli(i: Immagine) { scelte = if (i.codice in scelte) scelte - i.codice else scelte + i.codice }
    fun lista() = immagini.filter { it.codice in scelte }

    fun dimentica() {
        lettura?.cancel(); giro++; carico = false; viste = -1
        filtro = Filtro(); immagini.clear(); totale = 0; finite = false; errore = ""; scelte = emptySet()
        aperta = null; scheda = null; dettaglio = null; domanda = null
        copiaDel = 0; daSalvare = false; senzaDettaglio = ""
        Provini.dimentica()
        val c = copiatura
        scope.launch(Dispatchers.IO) { c?.cancelAndJoin(); Copia.butta(app); Api.dimenticaImmagini(app) }
    }

    /* ---------------------------------------------------------- modifiche */

    /**
     * Le stesse modifiche a una o piu' immagini, una per volta. Quelle in uso il server le ferma:
     * si chiede, e con il si' si ripete solo su quelle. [campi] null = questa non cambia.
     */
    fun applica(quali: List<Immagine>, forza: Boolean = false, fatto: String = "", poi: () -> Unit = {}, campi: (Immagine) -> Map<String, String>?) {
        if (lavoro || quali.isEmpty()) return
        lavoro = true
        scope.launch {
            val inUso = mutableListOf<Immagine>(); var uso = ""; var male = 0; var perche = ""; var bene = 0
            try {
                for (i in quali) {
                    val c = campi(i) ?: continue
                    try {
                        rimetti(Immagine.da(Api.azione(server, token(), i.codice, if (forza) c + ("force" to "1") else c).obj("image"))); bene++
                    } catch (e: ApiErrore) {
                        if (e.http == 409 && e.uso.isNotEmpty()) { inUso += i; uso = e.uso }
                        else { male++; perche = e.message!!; if (e.http == 0 || e.http == 401) break }   // inutile insistere con le altre
                    }
                }
            } finally { lavoro = false }
            if (bene > 0) { cambiato(); copia() }
            when {
                male > 0 -> avvisa(if (quali.size == 1) perche else quante(male, "Una non è riuscita: ", "# non sono riuscite: ") + perche)
                inUso.isEmpty() -> { if (fatto.isNotEmpty() && bene > 0) avvisa(fatto); poi() }
            }
            if (inUso.isNotEmpty()) domanda = Domanda(quante(inUso.size, "L'immagine è in uso", "# immagini sono in uso"),
                if (inUso.size == 1) uso.replaceFirstChar { it.uppercase() } + ". Dove è incollata non si vedrà più." else "Dove sono incollate non si vedranno più.",
                "Procedi") { applica(inUso, true, fatto, poi, campi) }
        }
    }

    private fun rimetti(i: Immagine) {
        val k = immagini.indexOfFirst { it.codice == i.codice }
        if (k >= 0) {
            if (filtro.tiene(i)) immagini[k] = i
            else { immagini.removeAt(k); totale = (totale - 1).coerceAtLeast(0); scelte = scelte - i.codice }
        }
        if (scheda?.codice == i.codice) scheda = i
        if (immagini.isEmpty()) { aperta = null; if (!finite) leggi(daCapo = false) }
    }

    /* ---------------------------------------------------------- scheda e link */

    fun apri(i: Immagine) { daSalvare = false; scheda = i; dettaglio = null; senzaDettaglio = ""; rileggi(i.codice) }
    fun chiudiScheda() { scheda = null; dettaglio = null; daSalvare = false }

    /** Di fianco alla griglia: passando a un'altra, le modifiche non salvate si perdono solo se lo si dice. */
    fun affianca(i: Immagine) {
        if (scheda?.codice == i.codice) return
        if (daSalvare) domanda = Domanda("Passare a un'altra?", "Le modifiche alla scheda aperta si perdono.", "Passa all'altra") { apri(i) } else apri(i)
    }

    private fun rileggi(codice: String) {
        scope.launch {
            try { val d = Dettaglio.da(Api.dettaglio(server, token(), codice).obj("image")); if (scheda?.codice == codice) { dettaglio = d; senzaDettaglio = "" } }
            catch (e: ApiErrore) { if (scheda?.codice == codice) senzaDettaglio = e.message!! }
        }
    }

    fun creaLink(i: Immagine, secondi: Long, poi: (String) -> Unit) {
        if (lavoro) return
        lavoro = true
        scope.launch {
            try {
                val url = Api.azione(server, token(), i.codice, mapOf("action" to "share", "seconds" to "$secondi", "note" to "dal telefono")).obj("share").str("url")
                if (scheda?.codice == i.codice) rileggi(i.codice)
                poi(url)
            } catch (e: ApiErrore) { avvisa(e.message!!) } finally { lavoro = false }
        }
    }

    fun revoca(codice: String, l: Link) {
        if (lavoro) return
        lavoro = true
        scope.launch {
            try { Api.azione(server, token(), codice, mapOf("action" to "unshare", "token" to l.token)); avvisa("Link revocato") }
            catch (e: ApiErrore) { avvisa(e.message!!) } finally { lavoro = false }
            rileggi(codice)
        }
    }

    companion object { const val PER = 60 }
}

/** Le misure per lo schermo: nessun lato oltre quello che la scheda grafica disegna, e memoria sotto controllo. */
fun daSchermo(w: Int, h: Int): Pair<Int, Int> {
    val k = minOf(1.0, 8192.0 / maxOf(w, h), sqrt(12_000_000.0 / (w.toDouble() * h)))
    return if (k >= 1) w to h else maxOf(1, (w * k).toInt()) to maxOf(1, (h * k).toInt())
}

/** Le immagini dell'archivio, in memoria e su disco (nella cache privata dell'app, svuotata scollegando). */
object Provini {
    const val MINIATURA = "thumb=1"
    const val INTERA = "w=1920"
    private val memoria = object : LruCache<String, ImageBitmap>((Runtime.getRuntime().maxMemory() / 6).toInt()) {
        override fun sizeOf(key: String, value: ImageBitmap) = value.asAndroidBitmap().allocationByteCount
    }

    private fun chiave(i: Immagine, misura: String) = "${i.codice}|${versione(i, misura)}|$misura"
    private fun versione(i: Immagine, misura: String) = if (misura == MINIATURA) i.versioneMini else i.versione
    fun pronta(i: Immagine, misura: String): ImageBitmap? = memoria.get(chiave(i, misura))
    fun dimentica() = memoria.evictAll()

    private suspend fun byte(ctx: Context, i: Immagine, misura: String): ByteArray {
        val t = Segreti.token(ctx) ?: throw ApiErrore(401, "Telefono non collegato.")
        return Api.file(ctx, Preferenze.server(ctx), t, i.codice, versione(i, misura), misura)
    }
    private fun sorgente(b: ByteArray) = ImageDecoder.createSource(ByteBuffer.wrap(b))
    private val leggera = ImageDecoder.OnHeaderDecodedListener { d, info, _ ->
        val (w, h) = daSchermo(info.size.width, info.size.height)
        if (w < info.size.width) d.setTargetSize(w, h)
    }
    private const val ILLEGGIBILE = "Il telefono non riesce a leggere questa immagine."

    suspend fun leggi(ctx: Context, i: Immagine, misura: String): ImageBitmap = pronta(i, misura) ?: withContext(Dispatchers.IO) {
        val b = byte(ctx, i, misura)
        try { ImageDecoder.decodeBitmap(sorgente(b), leggera).asImageBitmap().also { memoria.put(chiave(i, misura), it) } }
        catch (_: IOException) { throw ApiErrore(422, ILLEGGIBILE) } catch (_: OutOfMemoryError) { memoria.evictAll(); throw ApiErrore(422, "Memoria insufficiente per questa immagine.") }
    }

    /** Le GIF, animate: ognuna ha il suo tempo, quindi niente memoria in comune. */
    suspend fun animata(ctx: Context, i: Immagine): Drawable = withContext(Dispatchers.IO) {
        try { ImageDecoder.decodeDrawable(sorgente(byte(ctx, i, INTERA)), leggera) } catch (_: IOException) { throw ApiErrore(422, ILLEGGIBILE) }
    }
}
