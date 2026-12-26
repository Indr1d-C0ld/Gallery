package io.github.indr1dc0ld.gallery

import android.content.Context
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import org.json.JSONArray
import org.json.JSONObject
import java.io.File

enum class Stato { ATTESA, INVIO, FATTA, ERRORE }

/** Una foto mandata o da mandare. [lotto]: quelle partite insieme. [annunciata]: gia' detta con una notifica. */
data class Voce(
    val id: String, val lotto: Long, val titolo: String, val alt: String, val album: String, val privata: Boolean,
    val stato: Stato = Stato.ATTESA, val messaggio: String = "", val tentativi: Int = 0,
    val url: String = "", val doppione: Boolean = false, val senzaPosizione: Boolean = false, val annunciata: Boolean = false,
) {
    fun json(): JSONObject = JSONObject().put("id", id).put("lotto", lotto).put("titolo", titolo).put("alt", alt).put("album", album)
        .put("privata", privata).put("stato", stato.name).put("messaggio", messaggio).put("tentativi", tentativi).put("url", url)
        .put("doppione", doppione).put("senzaPosizione", senzaPosizione).put("annunciata", annunciata)

    companion object {
        fun da(j: JSONObject) = Voce(j.str("id"), j.optLong("lotto"), j.str("titolo"), j.str("alt"), j.str("album"), j.optBoolean("privata"),
            // un invio rimasto a meta' (telefono spento, app chiusa) si rifa' da capo: il server riconosce i doppioni
            Stato.valueOf(j.str("stato", "ATTESA")).let { if (it == Stato.INVIO) Stato.ATTESA else it },
            j.str("messaggio"), j.optInt("tentativi"), j.str("url"), j.optBoolean("doppione"), j.optBoolean("senzaPosizione"), j.optBoolean("annunciata"))
    }
}

/**
 * Le foto da mandare e le ultime mandate, su file nella cartella privata dell'app: la coda sopravvive
 * alla chiusura dell'app e al riavvio del telefono. L'originale si cancella appena arrivato sul server;
 * resta il provino.
 */
object Coda {
    private const val RICORDATE = 200
    private val stato = MutableStateFlow<List<Voce>>(emptyList())
    val voci: StateFlow<List<Voce>> = stato
    /** Quanto e' stato mandato della foto in corso, da 0 a 1. */
    val avanzamento = MutableStateFlow(0f)
    private var caricata = false

    fun cartella(ctx: Context) = File(ctx.filesDir, "coda").apply { mkdirs() }
    fun originale(ctx: Context, id: String) = File(cartella(ctx), "$id.img")
    fun provino(ctx: Context, id: String) = File(cartella(ctx), "$id.mini")
    /** La foto com'era, finche' non parte: c'e' solo se e' stata ritoccata. */
    fun prima(ctx: Context, id: String) = File(cartella(ctx), "$id.prima")
    fun sorgente(ctx: Context, id: String) = prima(ctx, id).takeIf { it.exists() } ?: originale(ctx, id)
    private fun elenco(ctx: Context) = File(ctx.filesDir, "coda.json")

    @Synchronized fun carica(ctx: Context) {
        if (caricata) return
        caricata = true
        stato.value = try { JSONArray(elenco(ctx).readText()).oggetti().map(Voce::da) } catch (_: Exception) { emptyList() }
        // foto preparate e mai mandate, rimaste da una chiusura improvvisa
        val vive = stato.value.map { it.id }.toSet()
        cartella(ctx).listFiles()?.forEach { if (it.name.substringBefore('.') !in vive || ".prima" in it.name || it.name.endsWith(".tmp")) it.delete() }
    }

    @Synchronized private fun cambia(ctx: Context, f: (List<Voce>) -> List<Voce>) {
        carica(ctx)
        val n = f(stato.value)
        val tmp = File(ctx.filesDir, "coda.json.tmp")
        tmp.writeText(JSONArray(n.map { it.json() }).toString()); tmp.renameTo(elenco(ctx))
        stato.value = n
    }

    fun aggiungi(ctx: Context, nuove: List<Voce>) = cambia(ctx) { v ->
        val tutte = nuove + v
        val via = tutte.filter { it.stato == Stato.FATTA }.drop(RICORDATE).onEach { butta(ctx, it.id) }.map { it.id }.toSet()
        tutte.filter { it.id !in via }
    }

    fun segna(ctx: Context, id: String, f: (Voce) -> Voce) = cambia(ctx) { v -> v.map { if (it.id == id) f(it) else it } }
    fun segnaTutte(ctx: Context, f: (Voce) -> Voce) = cambia(ctx) { v -> v.map(f) }

    /** La piu' vecchia fra quelle in attesa; dentro un lotto, nell'ordine scelto. */
    fun prossima(ctx: Context): Voce? { carica(ctx); return stato.value.filter { it.stato == Stato.ATTESA }.minByOrNull { it.lotto } }

    fun togli(ctx: Context, id: String) { cambia(ctx) { v -> v.filter { it.id != id } }; butta(ctx, id) }
    fun togliFatte(ctx: Context) {
        val via = stato.value.filter { it.stato == Stato.FATTA }.map { it.id }.toSet()
        cambia(ctx) { v -> v.filter { it.id !in via } }; via.forEach { butta(ctx, it) }
    }
    fun svuota(ctx: Context) { cambia(ctx) { emptyList() }; cartella(ctx).listFiles()?.forEach { it.delete() } }

    fun butta(ctx: Context, id: String) { originale(ctx, id).delete(); prima(ctx, id).delete(); provino(ctx, id).delete() }
}
