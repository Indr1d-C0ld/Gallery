package io.github.indr1dc0ld.gallery

import androidx.compose.foundation.background
import androidx.compose.foundation.isSystemInDarkTheme
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.LocalContentColor
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Shapes
import androidx.compose.material3.Typography
import androidx.compose.material3.darkColorScheme
import androidx.compose.material3.lightColorScheme
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.staticCompositionLocalOf
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.drawBehind
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.font.FontFamily
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.em
import androidx.compose.ui.unit.sp

/* Il foglio a contatto della galleria (_theme.php), di giorno e in camera oscura: stessi colori. */
data class Tavolozza(
    val scuro: Boolean, val carta: Color, val carta2: Color, val bordo: Color, val inchiostro: Color, val tenue: Color,
    val cornice: Color, val matita: Color, val accento: Color, val bene: Color, val reticolo: Color,
)

private fun c(v: Long) = Color(0xFF000000 or v)
val GIORNO = Tavolozza(false, c(0xf5f0e4), c(0xefe8d6), c(0xe2d8bf), c(0x2b2620), c(0x6d634e), c(0xfffdf6), c(0xb03325), c(0x1f4e79), c(0xe8f2e2), Color(0x06000000))
val CAMERA_OSCURA = Tavolozza(true, c(0x181410), c(0x211b15), c(0x3b322a), c(0xece2d0), c(0x9c8f79), c(0x241e17), c(0xe26a5b), c(0x8bb6e6), c(0x1d2a1a), Color(0x08FFFFFF))

val LocalTema = staticCompositionLocalOf { GIORNO }
val Macchina = TextStyle(fontFamily = FontFamily.Monospace, fontSize = 12.sp, lineHeight = 17.sp)

@Composable
fun GalleryTema(contenuto: @Composable () -> Unit) {
    val t = if (isSystemInDarkTheme()) CAMERA_OSCURA else GIORNO
    val schema = (if (t.scuro) darkColorScheme() else lightColorScheme()).copy(
        primary = t.accento, onPrimary = t.cornice, primaryContainer = t.carta2, onPrimaryContainer = t.accento,
        secondary = t.tenue, onSecondary = t.cornice, secondaryContainer = t.carta2, onSecondaryContainer = t.inchiostro,
        background = t.carta, onBackground = t.inchiostro, surface = t.cornice, onSurface = t.inchiostro,
        surfaceVariant = t.carta2, onSurfaceVariant = t.tenue, surfaceTint = t.cornice,
        surfaceContainerLowest = t.cornice, surfaceContainerLow = t.cornice, surfaceContainer = t.cornice,
        surfaceContainerHigh = t.cornice, surfaceContainerHighest = t.carta2,
        inverseSurface = t.inchiostro, inverseOnSurface = t.carta, inversePrimary = t.carta2,
        outline = t.tenue, outlineVariant = t.bordo, error = t.matita, onError = t.cornice)
    fun s(sp: Int, riga: Int, peso: FontWeight = FontWeight.Normal, f: FontFamily = FontFamily.Serif, spazio: Double = 0.0) =
        TextStyle(fontFamily = f, fontSize = sp.sp, lineHeight = riga.sp, fontWeight = peso, letterSpacing = spazio.em)
    val mono = FontFamily.Monospace
    val tipi = Typography(
        headlineMedium = s(26, 32, FontWeight.SemiBold, spazio = .14), headlineSmall = s(20, 26, FontWeight.SemiBold),
        titleLarge = s(20, 26, FontWeight.SemiBold), titleMedium = s(17, 23, FontWeight.SemiBold), titleSmall = s(15, 20, FontWeight.SemiBold),
        bodyLarge = s(16, 23), bodyMedium = s(15, 21), bodySmall = s(13, 18),
        labelLarge = s(13, 18, FontWeight.SemiBold, mono), labelMedium = s(12, 16, f = mono), labelSmall = s(11, 15, f = mono, spazio = .04))
    val r = RoundedCornerShape(3.dp)
    MaterialTheme(schema, Shapes(r, r, r, r, RoundedCornerShape(6.dp)), tipi) {
        CompositionLocalProvider(LocalTema provides t, LocalContentColor provides t.inchiostro, content = contenuto)
    }
}

/** La carta quadrettata dello sfondo. */
fun Modifier.carta(t: Tavolozza): Modifier = background(t.carta).drawBehind {
    val p = 44.dp.toPx()
    var x = p; while (x < size.width) { drawLine(t.reticolo, Offset(x, 0f), Offset(x, size.height), density); x += p }
    var y = p; while (y < size.height) { drawLine(t.reticolo, Offset(0f, y), Offset(size.width, y), density); y += p }
}
