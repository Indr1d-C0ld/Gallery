package io.github.indr1dc0ld.gallery

import android.graphics.Bitmap
import android.graphics.ImageDecoder
import java.io.File
import java.io.IOException
import kotlin.math.sqrt

/** Il tipo dai primi byte, non dal nome ne' da cio' che dichiara l'altra app. Null = non e' uno dei quattro di Gallery. */
fun tipoDa(b: ByteArray): String? {
    fun a(i: Int, s: String) = b.size >= i + s.length && s.indices.all { b[i + it] == s[it].code.toByte() }
    return when {
        b.size >= 3 && b[0] == 0xFF.toByte() && b[1] == 0xD8.toByte() && b[2] == 0xFF.toByte() -> "image/jpeg"
        b.isNotEmpty() && b[0] == 0x89.toByte() && a(1, "PNG") -> "image/png"
        a(0, "GIF8") -> "image/gif"
        a(0, "RIFF") && a(8, "WEBP") -> "image/webp"
        else -> null
    }
}

fun tipoDa(f: File): String? = f.inputStream().use { i -> ByteArray(12).let { b -> val n = i.read(b); tipoDa(if (n <= 0) ByteArray(0) else b.copyOf(n)) } }

/** Le misure ridotte perche' i pixel stiano nel tetto, senza cambiare le proporzioni. */
fun entro(w: Int, h: Int, pixelMax: Long): Pair<Int, Int> {
    val px = w.toLong() * h
    if (px <= pixelMax) return w to h
    val k = sqrt(pixelMax.toDouble() / px)
    return maxOf(1, (w * k).toInt()) to maxOf(1, (h * k).toInt())
}

object Immagini {
    private class Letta(val bmp: Bitmap, val opaca: Boolean)

    /** Decodifica gia' raddrizzata (l'orientamento EXIF lo applica il sistema) e gia' ridotta. */
    private fun leggi(f: File, misura: (Int, Int) -> Pair<Int, Int>): Letta {
        var opaca = true
        val b = ImageDecoder.decodeBitmap(ImageDecoder.createSource(f)) { d, info, _ ->
            d.allocator = ImageDecoder.ALLOCATOR_SOFTWARE
            val (w, h) = misura(info.size.width, info.size.height)
            if (w < info.size.width) d.setTargetSize(w, h)
        }
        if (b.hasAlpha()) opaca = false
        return Letta(b, opaca)
    }

    private fun misure(f: File): Pair<Int, Int> {
        var m = 0 to 0
        // si ferma all'intestazione: la decodifica vera e' ridotta a niente
        ImageDecoder.decodeBitmap(ImageDecoder.createSource(f)) { d, info, _ ->
            m = info.size.width to info.size.height
            d.allocator = ImageDecoder.ALLOCATOR_SOFTWARE
            d.setTargetSize(1, 1)
        }.recycle()
        return m
    }

    /** Scrive il provino da mostrare nell'app e dice quanti pixel ha la foto; 0 se il telefono non sa leggerla. */
    fun miniatura(f: File, dove: File): Long = try {
        var px = 0L
        val l = leggi(f) { w, h -> px = w.toLong() * h; entro(w, h, 480L * 360) }
        dove.outputStream().use { l.bmp.compress(if (l.opaca) Bitmap.CompressFormat.JPEG else Bitmap.CompressFormat.PNG, 85, it) }
        l.bmp.recycle(); px
    } catch (_: IOException) { 0 } catch (_: RuntimeException) { 0 } catch (_: OutOfMemoryError) { 0 }

    /**
     * Il file da mandare. Se il formato e' uno di quelli di Gallery e sta nei limiti si manda com'e';
     * altrimenti (HEIC, AVIF, troppi pixel, troppi byte) si riscrive, in JPEG o, con la trasparenza, in WebP.
     */
    fun pronta(f: File, appoggio: File, byteMax: Long, pixelMax: Long): Pair<File, String> {
        val tipo = tipoDa(f)
        try {
            if (tipo != null && f.length() <= byteMax) {
                val (w, h) = misure(f)
                if (w.toLong() * h <= pixelMax) return f to tipo
            }
            if (tipo == "image/gif") throw ApiErrore(422, "GIF oltre i limiti di Gallery (${peso(byteMax)}): riscriverla perderebbe l'animazione.")
            var tetto = pixelMax
            repeat(4) {
                try {
                    val l = leggi(f) { w, h -> entro(w, h, tetto) }
                    val formato = if (l.opaca) Bitmap.CompressFormat.JPEG else @Suppress("DEPRECATION") Bitmap.CompressFormat.WEBP
                    appoggio.outputStream().use { l.bmp.compress(formato, 92, it) }
                    l.bmp.recycle()
                    if (appoggio.length() <= byteMax) return appoggio to if (l.opaca) "image/jpeg" else "image/webp"
                } catch (_: OutOfMemoryError) { /* piu' piccola */ }
                tetto /= 2
            }
        } catch (_: IOException) { throw ApiErrore(422, "Il telefono non riesce a leggere questa immagine.") }
        throw ApiErrore(422, "Immagine troppo grande per Gallery.")
    }
}
