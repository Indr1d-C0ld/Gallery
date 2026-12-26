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

    @Test fun versioni() {
        assertTrue(almeno("1.3.0", "1.3.0")); assertTrue(almeno("1.10.0", "1.3.0")); assertTrue(almeno("2.0", "1.3.0"))
        assertTrue(!almeno("1.2.9", "1.3.0")); assertTrue(!almeno("", "1.3.0"))
    }

    @Test fun nomiDiEtichette() {
        assertEquals(listOf("viaggi", "Roma antica"), etichette(" viaggi, #Roma   antica,,VIAGGI"))
        assertEquals(emptyList<String>(), etichette(" , "))
    }

    @Test fun filtri() {
        val i = Immagine("a", "", "", "", "", "", "Viaggi", listOf("Roma"), 1, 1, "", 1, 0, privata = false, cestinata = false)
        assertTrue(Filtro().tiene(i)); assertTrue(Filtro(album = "Viaggi", etichetta = "roma").tiene(i))
        assertTrue(!Filtro(album = "").tiene(i)); assertTrue(!Filtro(vista = Vista.PRIVATE).tiene(i)); assertTrue(!Filtro(vista = Vista.CESTINO).tiene(i))
        assertTrue(!Filtro().tiene(i.copy(cestinata = true))); assertTrue(Filtro(vista = Vista.CESTINO).tiene(i.copy(cestinata = true)))
    }

    @Test fun schermo() {
        assertEquals(1000 to 800, daSchermo(1000, 800))
        val (w, h) = daSchermo(1000, 20000); assertTrue(h <= 8192 && w in 400..410)
        val (a, b) = daSchermo(8000, 6000); assertTrue(a.toLong() * b <= 12_000_000)
    }

    @Test fun data() { assertEquals(1766650000000, istante("2025-12-25T09:06:40+01:00")); assertEquals(0, istante("ieri")) }

    @Test fun ritaglio() {
        val r = Riquadro(.2f, .2f, .8f, .8f)
        fun uguali(a: Riquadro, b: Riquadro) { listOf(a.x0 to b.x0, a.y0 to b.y0, a.x1 to b.x1, a.y1 to b.y1).forEach { assertEquals(it.first, it.second, 1e-4f) } }
        uguali(Riquadro(.1f, .2f, .8f, .8f), r.tira(-1, 0, -.1f, .5f, .1f, .1f))
        uguali(Riquadro(.2f, .2f, 1f, 1f), r.tira(1, 1, 9f, 9f, .1f, .1f))
        uguali(Riquadro(.7f, .2f, .8f, .8f), r.tira(-1, 0, 9f, 0f, .1f, .1f))   // non si rovescia
        uguali(Riquadro(.4f, 0f, 1f, .6f), r.tira(0, 0, 9f, -9f, .1f, .1f))     // spostandosi non cambia misura
        uguali(Riquadro(0f, .3f, .5f, 1f), Riquadro.fra(.5f, 2f, -1f, .3f))
        assertTrue(Ritocco().vuoto); assertTrue(!Ritocco(coperte = listOf(r)).vuoto)
    }

    @Test fun pixelCopertiInFuori() {
        assertEquals(listOf(33, 33, 67, 67), Riquadro(.333f, .333f, .666f, .666f).coperti(100, 100))
        assertEquals(listOf(0, 0, 4000, 3000), Riquadro.TUTTO.coperti(4000, 3000)); assertEquals(listOf(0, 0, 4000, 3000), Riquadro.TUTTO.ritagliati(4000, 3000))
        val (l, a, d, b) = Riquadro(.9999f, .9999f, 1f, 1f).ritagliati(10, 10); assertTrue(d > l && b > a && d <= 10 && b <= 10)
    }

    @Test fun senzaRete() {
        val i = Immagine("abc", "", "", "", "Monte al tramonto", "cielo rosa", "Viaggi", listOf("Roma"), 1, 1, "", 1, 0, privata = false, cestinata = false)
        assertTrue(Filtro("tramonto MONTE").trova(i)); assertTrue(Filtro("tag:roma rosa").trova(i)); assertTrue(Filtro().trova(i))
        assertTrue(Filtro("tram").trova(i)); assertTrue(!Filtro("ramonto").trova(i)); assertTrue(Filtro("abc").trova(i)); assertTrue(!Filtro("tramonto mare").trova(i)); assertTrue(!Filtro("monte", album = "Blog").trova(i))
    }

    @Test fun appNuova() {
        val i = Info("1.4.0", "", emptyList(), 1, 1, emptyList(), app = "1.2.0", appDove = "https://x")
        assertTrue(i.appNuova("1.1.0")); assertTrue(!i.appNuova("1.2.0")); assertTrue(!i.appNuova("1.10.0")); assertTrue(!i.copy(app = "").appNuova("1.1.0"))
    }
}
