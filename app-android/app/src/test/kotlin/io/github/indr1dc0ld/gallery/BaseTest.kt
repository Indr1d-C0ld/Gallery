package io.github.indr1dc0ld.gallery

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import java.time.LocalDate
import java.time.ZoneId

class BaseTest {
    private val tok = "gal_" + "a1_-".repeat(8)

    @Test fun indirizzo() {
        for (s in listOf("esempio.org/gallery", " https://esempio.org/gallery/ ", "https://esempio.org/gallery/admin/index.php?v=strumenti#app", "https://esempio.org/gallery/admin/"))
            assertEquals("https://esempio.org/gallery", normalizzaServer(s))
        assertEquals("https://esempio.org", normalizzaServer("esempio.org"))
        assertEquals("http://127.0.0.1:8080/gallery", normalizzaServer("http://127.0.0.1:8080/gallery"))
        for (s in listOf("", "http://esempio.org/gallery", "ftp://esempio.org", "https://utente:pw@esempio.org", "https://", "javascript://x"))
            assertNull(s, normalizzaServer(s))
    }

    @Test fun collegamento() {
        assertEquals(Richiesta("https://esempio.org/mie foto".replace(" ", "%20"), tok), leggiCollegamento("gallery-app://collega?u=https%3A%2F%2Fesempio.org%2Fmie%2520foto&t=$tok"))
        assertNull(leggiCollegamento("gallery-app://collega?u=http%3A%2F%2Fesempio.org&t=$tok"))
        assertNull(leggiCollegamento("gallery-app://collega?u=https%3A%2F%2Fesempio.org&t=corto"))
        assertNull(leggiCollegamento("gallery-app://collega?t=$tok"))
        assertNull(leggiCollegamento("gallery-app://altro?u=https%3A%2F%2Fesempio.org&t=$tok"))
        assertNull(leggiCollegamento(null))
    }

    @Test fun tipi() {
        fun b(vararg v: Int) = ByteArray(v.size) { v[it].toByte() }
        assertEquals("image/jpeg", tipoDa(b(0xFF, 0xD8, 0xFF, 0xE1)))
        assertEquals("image/png", tipoDa(b(0x89, 0x50, 0x4E, 0x47, 0x0D)))
        assertEquals("image/gif", tipoDa("GIF89a".toByteArray()))
        assertEquals("image/webp", tipoDa("RIFFxxxxWEBP".toByteArray()))
        assertNull(tipoDa("....ftypheic".toByteArray())); assertNull(tipoDa("RIFFxxxxWAVE".toByteArray())); assertNull(tipoDa(ByteArray(0)))
    }

    @Test fun misure() {
        assertEquals(4000 to 3000, entro(4000, 3000, 40_000_000))
        val (w, h) = entro(12000, 9000, 40_000_000)
        assertTrue(w.toLong() * h <= 40_000_000 && w > 7200 && kotlin.math.abs(w / h.toDouble() - 4 / 3.0) < .001)
        assertEquals(1, entro(100_000, 1, 1000).second)
    }

    @Test fun parole() {
        assertEquals("una foto", quante(1, "una foto", "# foto")); assertEquals("3 foto", quante(3, "una foto", "# foto"))
        assertEquals("1 KB", peso(10)); assertEquals("2,5 MB", peso(2_621_440))
        val g = LocalDate.of(2026, 12, 25)
        val ms = g.minusDays(1).atTime(14, 40).atZone(ZoneId.systemDefault()).toInstant().toEpochMilli()
        assertEquals("ieri 14:40", quando(ms, g))
    }
}
