package io.github.indr1dc0ld.gallery

import android.app.Application
import android.content.Intent
import android.net.Uri
import android.provider.OpenableColumns
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableLongStateOf
import androidx.compose.runtime.mutableStateListOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.core.content.IntentCompat
import androidx.lifecycle.AndroidViewModel
import androidx.lifecycle.viewModelScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.channels.Channel
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext
import java.io.File
import java.util.UUID

/** Una foto scelta e non ancora mandata: gia' copiata nell'app, perche' il permesso di chi la condivide scade. */
class Foto(val id: String, val nome: String, byte: Long, nota: String, val leggibile: Boolean, val ferma: Boolean) {
    var byte by mutableLongStateOf(byte)
    var nota by mutableStateOf(nota)
    /** Ritaglio e zone coperte, e quante volte il file e' stato riscritto. */
    var ritocco by mutableStateOf(Ritocco())
    var giro by mutableIntStateOf(0)
    var titolo by mutableStateOf("")
    var alt by mutableStateOf("")
}

class Gallery(private val app: Application) : AndroidViewModel(app) {
    var collegato by mutableStateOf(Segreti.token(app) != null && Preferenze.server(app).isNotEmpty())
        private set
    var info by mutableStateOf(Preferenze.info(app))
        private set
    /** Il server rifiuta il token (revocato o scaduto): perche'. Vuoto se va bene. */
    var rifiutato by mutableStateOf("")
        private set
    /** Un collegamento arrivato dal pannello, da confermare. */
    var richiesta by mutableStateOf<Richiesta?>(null)
    var collegando by mutableStateOf(false)
        private set
    var erroreCollega by mutableStateOf("")

    val bozza = mutableStateListOf<Foto>()
    var daPreparare by mutableIntStateOf(0)
        private set
    var album by mutableStateOf(Preferenze.album(app))
    var privata by mutableStateOf(false)
    val avvisi = Channel<String>(Channel.BUFFERED)
    val server get() = Preferenze.server(app)
    val archivio = Archivio(app, viewModelScope, { avvisi.trySend(it) }, ::aggiornaInfo)
    /** Quale delle due pagine si vede: false = caricare, true = l'archivio. */
    var sfoglia by mutableStateOf(false)

    init {
        Coda.carica(app); Invio.canali(app)
        if (Coda.voci.value.any { it.stato == Stato.ATTESA }) Invio.programma(app, subito = false)
    }

    /* ---------------------------------------------------------- collegamento */

    fun collega(server: String, token: String) {
        val s = normalizzaServer(server); val t = token.trim()
        erroreCollega = when {
            s == null -> "L'indirizzo non va bene: deve cominciare con https://"
            !tokenValido(t) -> "Il token non è completo: copialo dal pannello di Gallery."
            else -> ""
        }
        if (s == null || erroreCollega.isNotEmpty() || collegando) return
        collegando = true
        viewModelScope.launch {
            try {
                val j = Api.info(s, t)
                val i = Info.da(j)
                if (!i.puo("upload")) throw ApiErrore(403, "Questo token non ha il permesso di caricare.")
                // un'altra Gallery: cio' che era in coda non e' per lei
                if (collegato && s != this@Gallery.server) { Invio.ferma(app); Coda.svuota(app); bozza.clear(); daRitoccare = null; album = "" }
                archivio.dimentica()
                Preferenze.server(app, s); Segreti.token(app, t); Preferenze.info(app, j)
                info = i; collegato = true; richiesta = null; rifiutato = ""
                avvisi.trySend("Collegato a Gallery")
            } catch (e: ApiErrore) { erroreCollega = e.message!! } finally { collegando = false }
        }
    }

    fun aggiornaInfo() {
        val t = Segreti.token(app) ?: return
        viewModelScope.launch {
            try { val j = Api.info(server, t); if (Segreti.token(app) == t) { Preferenze.info(app, j); info = Info.da(j); rifiutato = "" } }
            catch (e: ApiErrore) { if (e.http == 401 && Segreti.token(app) == t) rifiutato = e.message!! /* altrimenti restano gli album dell'ultima volta */ }
        }
    }

    fun scollega() {
        Invio.ferma(app); Segreti.token(app, null); Preferenze.dimentica(app); Coda.svuota(app)
        archivio.dimentica(); bozza.clear(); daRitoccare = null; info = null; rifiutato = ""; album = ""; sfoglia = false; collegato = false; erroreCollega = ""
    }

    /* ---------------------------------------------------------- foto in arrivo */

    /** Una scorciatoia dell'icona da eseguire appena la sua pagina e' sullo schermo. */
    var scorciatoia by mutableStateOf("")

    private fun esegui(cosa: String) {
        if (!collegato) return
        if (bozza.isNotEmpty() || daPreparare > 0) { avvisi.trySend("Prima manda o annulla le foto già scelte"); return }
        archivio.aperta = null; sfoglia = cosa == CERCA; scorciatoia = cosa
    }

    fun intento(i: Intent) {
        when (i.action) {
            SCATTA, SCEGLI, CERCA -> esegui(i.action!!)
            Intent.ACTION_VIEW -> {
                erroreCollega = ""
                richiesta = leggiCollegamento(i.dataString)
                if (richiesta == null) avvisi.trySend("Collegamento non valido: rifallo dal pannello di Gallery")
            }
            Intent.ACTION_SEND -> arrivate(listOfNotNull(IntentCompat.getParcelableExtra(i, Intent.EXTRA_STREAM, Uri::class.java)))
            Intent.ACTION_SEND_MULTIPLE -> arrivate(IntentCompat.getParcelableArrayListExtra(i, Intent.EXTRA_STREAM, Uri::class.java).orEmpty())
        }
    }

    /**
     * Solo «content:» e mai il nostro stesso fornitore di file: un'altra app potrebbe altrimenti
     * farci caricare i file privati di questa.
     */
    fun arrivate(uri: List<Uri>) {
        val buone = uri.filter { it.scheme == "content" && it.authority?.substringAfterLast('@') != "${app.packageName}.file" }.distinct()
        if (buone.isEmpty()) { avvisi.trySend("Nessuna foto da caricare"); return }
        val posto = (TETTO - bozza.size - daPreparare).coerceAtLeast(0)
        if (buone.size > posto) avvisi.trySend("Si caricano al massimo $TETTO foto per volta")
        prepara(buone.take(posto).map { u -> { dove: File -> app.contentResolver.openInputStream(u)!!.use { i -> dove.outputStream().use { i.copyTo(it) } }; nomeDi(u) } })
    }

    fun scattata(f: File) = prepara(listOf({ dove: File -> f.copyTo(dove, true); f.delete(); "" }))

    private fun prepara(fonti: List<(File) -> String>) {
        daPreparare += fonti.size
        if (collegato) aggiornaInfo()
        viewModelScope.launch {
            for (fonte in fonti) {
                val f = withContext(Dispatchers.IO) {
                    val id = UUID.randomUUID().toString(); val o = Coda.originale(app, id)
                    try {
                        val nome = fonte(o)
                        val px = Immagini.miniatura(o, Coda.provino(app, id)); val ok = px > 0
                        val nota = if (ok) nota(o, px) else "Il telefono non riesce a leggerla"
                        if (!ok) o.delete()
                        Foto(id, nome, o.length(), nota, ok, ok && tipoDa(o) != "image/gif")
                    } catch (_: Exception) { o.delete(); null }   // l'altra app l'ha tolta o non la concede piu'
                }
                daPreparare--
                if (f == null) avvisi.trySend("Una foto non si è potuta leggere") else bozza += f
            }
        }
    }

    private fun nota(o: File, px: Long): String {
        val tetto = info?.pixelMax ?: PIXEL
        return when {
            px > tetto -> "${px / 1_000_000} megapixel: la riduco a ${tetto / 1_000_000}"
            o.length() > (info?.byteMax ?: Long.MAX_VALUE) -> "Troppo pesante: la comprimo"
            tipoDa(o) == null -> "Diventa JPEG"
            else -> ""
        }
    }

    /** La foto aperta per ritagliarla o coprirne una parte. */
    var daRitoccare by mutableStateOf<Foto?>(null)
    var ritoccando by mutableStateOf(false)
        private set

    /**
     * Si riparte sempre dalla foto com'era. Se qualcosa va storto resta il file di prima e lo si dice,
     * con il ritocco ancora aperto: una zona che si crede coperta non deve partire scoperta.
     */
    fun ritocca(f: Foto, r: Ritocco) {
        if (ritoccando) return
        if (r == f.ritocco) { daRitoccare = null; return }
        ritoccando = true
        viewModelScope.launch {
            val esito = withContext(Dispatchers.IO) {
                val o = Coda.originale(app, f.id); val prima = Coda.prima(app, f.id)
                try {
                    if (!prima.exists()) { val t = File(prima.path + ".tmp"); o.copyTo(t, true); check(t.renameTo(prima)) }
                    if (r.vuoto) { val t = File(o.path + ".tmp"); prima.copyTo(t, true); check(t.renameTo(o)) }
                    else check(Immagini.ritocca(prima, o, r, info?.pixelMax ?: PIXEL))
                    val px = Immagini.miniatura(o, Coda.provino(app, f.id)); check(px > 0)
                    o.length() to nota(o, px)
                } catch (_: Exception) { null }
            }
            ritoccando = false
            if (esito == null) avvisi.trySend("Non sono riuscito a riscrivere la foto: non è cambiata")
            else {
                f.byte = esito.first; f.nota = listOf(if (r.vuoto) "" else "Ritoccata", esito.second).filter { it.isNotEmpty() }.joinToString(" · ")
                f.ritocco = r; f.giro++; daRitoccare = null
            }
        }
    }

    private fun nomeDi(u: Uri): String = try {
        app.contentResolver.query(u, arrayOf(OpenableColumns.DISPLAY_NAME), null, null, null)?.use { if (it.moveToFirst()) it.getString(0) else null }.orEmpty()
    } catch (_: Exception) { "" }

    fun togliDallaBozza(f: Foto) { bozza -= f; Coda.butta(app, f.id) }
    fun annullaBozza() { bozza.toList().forEach(::togliDallaBozza); privata = false }

    fun manda() {
        val lotto = System.currentTimeMillis()
        val a = album.trim()
        val voci = bozza.filter { it.leggibile }.map { Voce(it.id, lotto, it.titolo.trim(), it.alt.trim(), a, privata) }
        if (voci.isEmpty() || daPreparare > 0 || ritoccando) return
        voci.forEach { Coda.prima(app, it.id).delete() }
        Preferenze.album(app, a)
        Coda.aggiungi(app, voci)
        bozza.filter { !it.leggibile }.forEach { Coda.provino(app, it.id).delete() }
        bozza.clear(); privata = false
        Invio.programma(app)
    }

    fun riprova(v: Voce? = null) {
        Coda.segnaTutte(app) { if (it.stato == Stato.ERRORE && (v == null || it.id == v.id)) it.copy(stato = Stato.ATTESA, messaggio = "", tentativi = 0, annunciata = false) else it }
        Invio.programma(app)
    }

    companion object { const val TETTO = 50; const val SCATTA = "io.github.indr1dc0ld.gallery.SCATTA"; const val SCEGLI = "io.github.indr1dc0ld.gallery.SCEGLI"; const val CERCA = "io.github.indr1dc0ld.gallery.CERCA"
        private const val PIXEL = 40_000_000L }
}
