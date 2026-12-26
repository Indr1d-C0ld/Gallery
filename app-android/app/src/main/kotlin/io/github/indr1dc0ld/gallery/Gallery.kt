package io.github.indr1dc0ld.gallery

import android.app.Application
import android.content.Intent
import android.net.Uri
import android.provider.OpenableColumns
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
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
class Foto(val id: String, val nome: String, val byte: Long, val nota: String, val leggibile: Boolean) {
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
                if (collegato && s != this@Gallery.server) { Invio.ferma(app); Coda.svuota(app); bozza.clear(); album = "" }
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
        archivio.dimentica(); bozza.clear(); info = null; rifiutato = ""; album = ""; sfoglia = false; collegato = false; erroreCollega = ""
    }

    /* ---------------------------------------------------------- foto in arrivo */

    fun intento(i: Intent) {
        when (i.action) {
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
                        val tetto = info?.pixelMax ?: 40_000_000L
                        val nota = when {
                            !ok -> "Il telefono non riesce a leggerla"
                            px > tetto -> "${px / 1_000_000} megapixel: la riduco a ${tetto / 1_000_000}"
                            o.length() > (info?.byteMax ?: Long.MAX_VALUE) -> "Troppo pesante: la comprimo"
                            tipoDa(o) == null -> "Diventa JPEG"
                            else -> ""
                        }
                        if (!ok) o.delete()
                        Foto(id, nome, o.length(), nota, ok)
                    } catch (_: Exception) { o.delete(); null }   // l'altra app l'ha tolta o non la concede piu'
                }
                daPreparare--
                if (f == null) avvisi.trySend("Una foto non si è potuta leggere") else bozza += f
            }
        }
    }

    private fun nomeDi(u: Uri): String = try {
        app.contentResolver.query(u, arrayOf(OpenableColumns.DISPLAY_NAME), null, null, null)?.use { if (it.moveToFirst()) it.getString(0) else null }.orEmpty()
    } catch (_: Exception) { "" }

    fun togliDallaBozza(f: Foto) { bozza -= f; Coda.originale(app, f.id).delete(); Coda.provino(app, f.id).delete() }
    fun annullaBozza() { bozza.toList().forEach(::togliDallaBozza); privata = false }

    fun manda() {
        val lotto = System.currentTimeMillis()
        val a = album.trim()
        val voci = bozza.filter { it.leggibile }.map { Voce(it.id, lotto, it.titolo.trim(), it.alt.trim(), a, privata) }
        if (voci.isEmpty() || daPreparare > 0) return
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

    companion object { const val TETTO = 50 }
}
