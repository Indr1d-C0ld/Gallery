package io.github.indr1dc0ld.gallery

import androidx.activity.compose.BackHandler
import androidx.compose.foundation.Canvas
import androidx.compose.foundation.background
import androidx.compose.foundation.gestures.awaitEachGesture
import androidx.compose.foundation.gestures.awaitFirstDown
import androidx.compose.foundation.gestures.calculateCentroid
import androidx.compose.foundation.gestures.calculatePan
import androidx.compose.foundation.gestures.calculateZoom
import androidx.compose.foundation.layout.*
import androidx.compose.foundation.systemGestureExclusion
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clipToBounds
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Rect
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.geometry.isSpecified
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.FilterQuality
import androidx.compose.ui.graphics.ImageBitmap
import androidx.compose.ui.graphics.drawscope.Stroke
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.IntOffset
import androidx.compose.ui.unit.IntSize
import androidx.compose.ui.unit.dp
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import kotlin.math.abs
import kotlin.math.ceil
import kotlin.math.floor
import kotlin.math.roundToInt

/** Un rettangolo sull'immagine, in frazioni dei lati: vale a qualsiasi misura. */
data class Riquadro(val x0: Float, val y0: Float, val x1: Float, val y1: Float) {
    fun contiene(x: Float, y: Float) = x in x0..x1 && y in y0..y1

    /**
     * Il riquadro dopo aver trascinato un lato o un angolo ([h], [v]: -1 il primo lato, 1 il secondo,
     * 0 fermo; tutti e due 0 = si sposta intero). Non esce dall'immagine e non si rovescia.
     */
    fun tira(h: Int, v: Int, dx: Float, dy: Float, minX: Float, minY: Float): Riquadro {
        if (h == 0 && v == 0) {
            val x = dx.coerceIn(-x0, 1 - x1); val y = dy.coerceIn(-y0, 1 - y1)
            return Riquadro(x0 + x, y0 + y, x1 + x, y1 + y)
        }
        return Riquadro(
            if (h < 0) (x0 + dx).coerceIn(0f, maxOf(0f, x1 - minX)) else x0, if (v < 0) (y0 + dy).coerceIn(0f, maxOf(0f, y1 - minY)) else y0,
            if (h > 0) (x1 + dx).coerceIn(minOf(1f, x0 + minX), 1f) else x1, if (v > 0) (y1 + dy).coerceIn(minOf(1f, y0 + minY), 1f) else y1)
    }

    /** Sinistra, alto, destra, basso in pixel. Per coprire si arrotonda in fuori: nessun bordo deve restare leggibile. */
    fun coperti(w: Int, h: Int) = listOf(floor(x0 * w).toInt().coerceIn(0, w), floor(y0 * h).toInt().coerceIn(0, h), ceil(x1 * w).toInt().coerceIn(0, w), ceil(y1 * h).toInt().coerceIn(0, h))
    fun ritagliati(w: Int, h: Int): List<Int> {
        val l = (x0 * w).roundToInt().coerceIn(0, w - 1); val a = (y0 * h).roundToInt().coerceIn(0, h - 1)
        return listOf(l, a, (x1 * w).roundToInt().coerceIn(l + 1, w), (y1 * h).roundToInt().coerceIn(a + 1, h))
    }

    companion object {
        val TUTTO = Riquadro(0f, 0f, 1f, 1f)
        /** Da un punto all'altro, in qualsiasi verso, dentro l'immagine. */
        fun fra(ax: Float, ay: Float, bx: Float, by: Float) = Riquadro(minOf(ax, bx).coerceIn(0f, 1f), minOf(ay, by).coerceIn(0f, 1f), maxOf(ax, bx).coerceIn(0f, 1f), maxOf(ay, by).coerceIn(0f, 1f))
    }
}

/** Che cosa cambia prima di mandare la foto. Le zone coperte valgono sull'immagine intera, prima del ritaglio. */
data class Ritocco(val taglio: Riquadro = Riquadro.TUTTO, val coperte: List<Riquadro> = emptyList()) {
    val vuoto get() = this == Ritocco()
}

/**
 * Ritagliare e coprire. Un dito tira i bordi o disegna una zona, due ingrandiscono e spostano.
 * Il file si riscrive solo con «Fatto»: al server arriva quello, l'originale resta sul telefono.
 */
@Composable
internal fun Ritocca(vm: Gallery, f: Foto) {
    val t = LocalTema.current; val ctx = LocalContext.current
    var errore by remember { mutableStateOf(false) }
    val img by produceState<ImageBitmap?>(null, f.id) { value = withContext(Dispatchers.IO) { Immagini.anteprima(Coda.sorgente(ctx, f.id)) }; errore = value == null }
    var r by remember(f.id) { mutableStateOf(f.ritocco) }
    var copre by remember { mutableStateOf(false) }
    var nuova by remember { mutableStateOf<Riquadro?>(null) }
    var k by remember { mutableFloatStateOf(1f) }
    var d by remember { mutableStateOf(Offset.Zero) }
    BackHandler { if (!vm.ritoccando) vm.daRitoccare = null }

    Column(Modifier.fillMaxSize().padding(horizontal = 18.dp)) {
        Testata(if (copre) "copri quello che non si deve leggere" else "ritaglia la foto", "ritocco")
        Box(Modifier.weight(1f).fillMaxWidth().padding(top = 12.dp).background(t.carta2).clipToBounds(), Alignment.Center) {
            val b = img
            if (b == null) { if (errore) Text("Il telefono non riesce a leggerla", color = t.matita) else CircularProgressIndicator() }
            else Canvas(Modifier.fillMaxSize().systemGestureExclusion()
                .semantics { contentDescription = "Foto da ritoccare, ${quante(r.coperte.size, "una zona coperta", "# zone coperte")}" }
                .pointerInput(b, copre) {
                    val presa = 26.dp.toPx(); val margine = MARGINE.toPx()
                    fun posto() = posto(Size(size.width.toFloat(), size.height.toFloat()), b, k, d, margine)
                    fun punto(p: Offset) = posto().let { Offset((p.x - it.left) / it.width, (p.y - it.top) / it.height) }
                    awaitEachGesture {
                        val giu = awaitFirstDown(); val da = punto(giu.position); val prima = r
                        val maniglia = if (copre) null else maniglia(giu.position, posto(), r.taglio, presa)
                        var due = false; var mosso = false
                        do {
                            val e = awaitPointerEvent()
                            if (e.changes.count { it.pressed } > 1) {
                                if (!due) { due = true; r = prima; nuova = null }
                                val c = e.calculateCentroid(useCurrent = true); val n = (k * e.calculateZoom()).coerceIn(1f, 8f)
                                if (c.isSpecified) {
                                    val s = c - Offset(size.width / 2f, size.height / 2f); val q = posto()
                                    val v = (d - s) * (n / k) + s + e.calculatePan()
                                    // si sposta finche' un bordo della foto arriva a meta' schermo
                                    val mx = q.width / k * n / 2; val my = q.height / k * n / 2
                                    d = if (n == 1f) Offset.Zero else Offset(v.x.coerceIn(-mx, mx), v.y.coerceIn(-my, my)); k = n
                                }
                            } else if (!due) {
                                val c = e.changes.first()
                                if (!mosso && (c.position - giu.position).getDistance() > viewConfiguration.touchSlop / 2) mosso = true
                                if (mosso) {
                                    val a = punto(c.position)
                                    if (copre) nuova = Riquadro.fra(da.x, da.y, a.x, a.y)
                                    else if (maniglia != null) { val q = posto()
                                        r = r.copy(taglio = prima.taglio.tira(maniglia.first, maniglia.second, a.x - da.x, a.y - da.y, minOf(1f, presa / q.width), minOf(1f, presa / q.height))) }
                                }
                            }
                            e.changes.forEach { it.consume() }
                        } while (e.changes.any { it.pressed })
                        if (copre && !due) {
                            val n = nuova
                            if (mosso) { if (n != null && n.x1 > n.x0 && n.y1 > n.y0) r = r.copy(coperte = r.coperte + n) }
                            else r.coperte.lastOrNull { it.contiene(da.x, da.y) }?.let { r = r.copy(coperte = r.coperte - it) }   // un tocco la toglie
                        }
                        nuova = null
                    }
                }) {
                val q = posto(size, b, k, d, MARGINE.toPx())
                drawImage(b, dstOffset = IntOffset(q.left.roundToInt(), q.top.roundToInt()), dstSize = IntSize(q.width.roundToInt(), q.height.roundToInt()), filterQuality = FilterQuality.Medium)
                fun su(x: Riquadro) = Rect(q.left + x.x0 * q.width, q.top + x.y0 * q.height, q.left + x.x1 * q.width, q.top + x.y1 * q.height)
                (r.coperte + listOfNotNull(nuova)).forEach { val z = su(it); drawRect(Color.Black, z.topLeft, z.size); drawRect(t.accento, z.topLeft, z.size, style = Stroke(1.5.dp.toPx())) }
                val c = su(r.taglio); val velo = Color(0xA6000000)
                drawRect(velo, q.topLeft, Size(q.width, c.top - q.top)); drawRect(velo, Offset(q.left, c.bottom), Size(q.width, q.bottom - c.bottom))
                drawRect(velo, Offset(q.left, c.top), Size(c.left - q.left, c.height)); drawRect(velo, Offset(c.right, c.top), Size(q.right - c.right, c.height))
                if (!copre) {
                    val riga = Color(0xFFFFF5E0)
                    drawRect(Color.Black, c.topLeft, c.size, style = Stroke(3.dp.toPx())); drawRect(riga, c.topLeft, c.size, style = Stroke(1.5.dp.toPx()))
                    for (n in 1..2) {
                        drawLine(riga.copy(alpha = .4f), Offset(c.left + c.width * n / 3, c.top), Offset(c.left + c.width * n / 3, c.bottom)); drawLine(riga.copy(alpha = .4f), Offset(c.left, c.top + c.height * n / 3), Offset(c.right, c.top + c.height * n / 3))
                    }
                    val l = 13.dp.toPx()
                    for (x in listOf(c.left, c.center.x, c.right)) for (y in listOf(c.top, c.center.y, c.bottom)) if (x != c.center.x || y != c.center.y) {
                        drawRect(Color.Black, Offset(x - l / 2 - 2, y - l / 2 - 2), Size(l + 4, l + 4)); drawRect(riga, Offset(x - l / 2, y - l / 2), Size(l, l))
                    }
                }
            }
        }
        Text(if (copre) "Trascina per coprire una zona, toccala per toglierla. Due dita per ingrandire." else "Trascina i bordi. Due dita per ingrandire.",
            Modifier.padding(top = 8.dp), color = t.tenue, style = MaterialTheme.typography.bodySmall, minLines = 2)
        Row(Modifier.fillMaxWidth(), Arrangement.spacedBy(8.dp), Alignment.CenterVertically) {
            FilterChip(!copre, { copre = false }, { Text("Ritaglia", style = MaterialTheme.typography.labelMedium) })
            FilterChip(copre, { copre = true }, { Text("Copri", style = MaterialTheme.typography.labelMedium) })
            Spacer(Modifier.weight(1f))
            if (!r.vuoto) TextButton({ r = Ritocco(); k = 1f; d = Offset.Zero }, enabled = !vm.ritoccando) { Text("Com'era") }
        }
        Row(Modifier.fillMaxWidth().padding(vertical = 10.dp), Arrangement.spacedBy(10.dp)) {
            Tasto("Annulla", attivo = !vm.ritoccando) { vm.daRitoccare = null }
            Tasto(if (vm.ritoccando) "Un momento…" else "Fatto", Modifier.weight(1f), pieno = true, attivo = img != null && !vm.ritoccando) { vm.ritocca(f, r) }
        }
    }
}

private val MARGINE = 20.dp

/** Dove sta la foto sullo schermo. */
private fun posto(schermo: Size, b: ImageBitmap, k: Float, d: Offset, margine: Float): Rect {
    val s = minOf((schermo.width - margine * 2) / b.width, (schermo.height - margine * 2) / b.height).coerceAtLeast(.001f) * k
    val w = b.width * s; val h = b.height * s
    return Rect(Offset(schermo.width / 2 + d.x - w / 2, schermo.height / 2 + d.y - h / 2), Size(w, h))
}

/** Quale lato o angolo del ritaglio c'e' sotto il dito; 0,0 = dentro, null = altrove. */
private fun maniglia(p: Offset, q: Rect, r: Riquadro, presa: Float): Pair<Int, Int>? {
    val l = q.left + r.x0 * q.width; val a = q.top + r.y0 * q.height; val de = q.left + r.x1 * q.width; val b = q.top + r.y1 * q.height
    if (p.x < l - presa || p.x > de + presa || p.y < a - presa || p.y > b + presa) return null
    fun lato(v: Float, uno: Float, due: Float) = if (minOf(abs(v - uno), abs(v - due)) > presa) 0 else if (abs(v - uno) <= abs(v - due)) -1 else 1
    return lato(p.x, l, de) to lato(p.y, a, b)
}
