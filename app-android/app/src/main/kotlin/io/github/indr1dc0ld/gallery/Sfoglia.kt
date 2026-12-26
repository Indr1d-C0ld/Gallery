package io.github.indr1dc0ld.gallery

import android.content.ActivityNotFoundException
import android.content.Intent
import android.graphics.drawable.Animatable
import android.graphics.drawable.Drawable
import android.widget.ImageView
import androidx.activity.compose.BackHandler
import androidx.activity.compose.LocalActivity
import androidx.compose.foundation.ExperimentalFoundationApi
import androidx.compose.foundation.Image
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.combinedClickable
import androidx.compose.foundation.gestures.awaitEachGesture
import androidx.compose.foundation.gestures.awaitFirstDown
import androidx.compose.foundation.gestures.calculateCentroid
import androidx.compose.foundation.gestures.calculatePan
import androidx.compose.foundation.gestures.calculateZoom
import androidx.compose.foundation.gestures.detectTapGestures
import androidx.compose.foundation.horizontalScroll
import androidx.compose.foundation.layout.*
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.grid.GridCells
import androidx.compose.foundation.lazy.grid.GridItemSpan
import androidx.compose.foundation.lazy.grid.LazyVerticalGrid
import androidx.compose.foundation.lazy.grid.items
import androidx.compose.foundation.lazy.grid.rememberLazyGridState
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.pager.HorizontalPager
import androidx.compose.foundation.pager.rememberPagerState
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.selection.toggleable
import androidx.compose.foundation.text.KeyboardActions
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.outlined.Label
import androidx.compose.material.icons.outlined.*
import androidx.compose.material3.*
import androidx.compose.material3.pulltorefresh.PullToRefreshBox
import androidx.compose.runtime.*
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clipToBounds
import androidx.compose.ui.focus.FocusRequester
import androidx.compose.ui.focus.focusRequester
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.isSpecified
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.ImageBitmap
import androidx.compose.ui.graphics.graphicsLayer
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.input.pointer.positionChanged
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.platform.LocalConfiguration
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalFocusManager
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.selected
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.compose.ui.viewinterop.AndroidView
import androidx.core.net.toUri
import androidx.core.view.WindowCompat
import kotlinx.coroutines.delay

private val DURATE = listOf(3600L to "1 ora", 86400L to "1 giorno", 604800L to "7 giorni", 2592000L to "30 giorni")
private fun nome(i: Immagine) = i.titolo.ifEmpty { "Senza titolo" }

/* ------------------------------------------------------------------ la griglia */

@Composable
internal fun Sfoglia(vm: Gallery) {
    val a = vm.archivio; val t = LocalTema.current; val info = vm.info
    if (info != null && !info.sfogliabile) return Column(Modifier.padding(horizontal = 18.dp)) {
        Testata("l'archivio"); Spacer(Modifier.height(18.dp))
        Cornice { Text("Per sfogliare l'archivio serve Gallery 1.3.0 o più recente: sul server c'è la ${info.versione}. Caricare funziona lo stesso.") }
    }
    val due = dueColonne()
    Row(Modifier.fillMaxSize()) {   // la griglia resta sempre al suo posto: aprendo la scheda non perde il punto
        Griglia(vm, Modifier.weight(1f))
        if (due) a.scheda?.let { VerticalDivider(color = t.bordo); Box(Modifier.weight(1.15f)) { key(it.codice) { Scheda(vm, it, true) } } }
    }
}

/** Sul tablet la scheda sta di fianco alla griglia, dritto o coricato; sul telefono le passa sopra. */
@Composable
private fun dueColonne() = LocalConfiguration.current.smallestScreenWidthDp >= 600

@OptIn(ExperimentalMaterial3Api::class)
@Composable
private fun Griglia(vm: Gallery, modifier: Modifier) {
    val a = vm.archivio; val t = LocalTema.current; val f = a.filtro; val info = vm.info; val due = dueColonne()
    LaunchedEffect(Unit) { a.entra() }
    val griglia = rememberLazyGridState(); val fuoco = LocalFocusManager.current
    var testo by rememberSaveable { mutableStateOf(f.testo) }
    LaunchedEffect(testo) { if (testo.trim() != a.filtro.testo) { delay(450); a.cerca(a.filtro.copy(testo = testo.trim())) } }
    LaunchedEffect(f) { griglia.scrollToItem(0) }
    LaunchedEffect(griglia) {
        snapshotFlow { (griglia.layoutInfo.visibleItemsInfo.lastOrNull()?.index ?: 0) >= griglia.layoutInfo.totalItemsCount - 18 && !a.carico && a.immagini.isNotEmpty() }
            .collect { if (it) a.altre() }
    }
    var elenco by remember { mutableStateOf("") }
    val scelta = a.scelte.isNotEmpty()
    BackHandler(scelta) { a.scelte = emptySet() }
    val cerca = remember { FocusRequester() }
    LaunchedEffect(vm.scorciatoia) {
        if (vm.scorciatoia == Gallery.CERCA) {
            griglia.scrollToItem(0); delay(150); try { cerca.requestFocus() } catch (_: IllegalStateException) { }
            vm.scorciatoia = ""   // per ultima: cambiandola questo blocco si interrompe
        }
    }

    Column(modifier.fillMaxSize()) {
        PullToRefreshBox(a.carico && a.immagini.isNotEmpty() && griglia.firstVisibleItemIndex == 0, { a.aggiorna() }, Modifier.weight(1f)) {
            LazyVerticalGrid(GridCells.Adaptive(if (LocalConfiguration.current.screenWidthDp >= if (due && a.scheda != null) 900 else 600) 150.dp else 104.dp), Modifier.fillMaxSize(), griglia, PaddingValues(18.dp, 0.dp, 18.dp, 18.dp),
                horizontalArrangement = Arrangement.spacedBy(8.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
                item(key = "testa", span = { GridItemSpan(maxLineSpan) }) {
                    Column {
                        Testata(if (a.carico && a.immagini.isEmpty()) "cerco…" else quante(a.totale, "una immagine", "# immagini"), if (f.vista == Vista.CESTINO) "cestino" else if (f.vista == Vista.PRIVATE) "private" else null)
                        OutlinedTextField(testo, { testo = it }, Modifier.fillMaxWidth().padding(top = 8.dp).focusRequester(cerca), label = { Text("Cerca") }, singleLine = true,
                            leadingIcon = { Icon(Icons.Outlined.Search, null) },
                            trailingIcon = if (testo.isEmpty()) null else ({ Icona(Icons.Outlined.Close, "Cancella la ricerca") { testo = "" } }),
                            keyboardOptions = KeyboardOptions(imeAction = ImeAction.Search),
                            keyboardActions = KeyboardActions(onSearch = { fuoco.clearFocus(); a.cerca(f.copy(testo = testo.trim())) }))
                        Row(Modifier.fillMaxWidth().horizontalScroll(rememberScrollState()).padding(top = 4.dp), Arrangement.spacedBy(8.dp)) {
                            Filtra(when (f.album) { null -> "Album"; "" -> "Senza album"; else -> f.album }, f.album != null) { elenco = "album" }
                            if (info?.etichette.orEmpty().isNotEmpty() || f.etichetta.isNotEmpty()) Filtra(if (f.etichetta.isEmpty()) "Etichetta" else "#${f.etichetta}", f.etichetta.isNotEmpty()) { elenco = "etichetta" }
                            fun vista(v: Vista) = a.cerca(f.copy(vista = if (f.vista == v) Vista.TUTTE else v))
                            if (info?.puo("private") == true) Filtra("Private", f.vista == Vista.PRIVATE) { vista(Vista.PRIVATE) }
                            if (info?.puo("edit") == true) Filtra("Cestino", f.vista == Vista.CESTINO) { vista(Vista.CESTINO) }
                        }
                        if (a.copiaDel > 0) Row(Modifier.fillMaxWidth().padding(top = 4.dp), verticalAlignment = Alignment.CenterVertically) {
                            Text("Il server non risponde. Copia sul telefono, aggiornata: ${quando(a.copiaDel)}.", Modifier.weight(1f), color = t.matita, style = MaterialTheme.typography.bodySmall)
                            TextButton({ a.riprova() }) { Text("Riprova") }
                        }
                    }
                }
                items(a.immagini, key = { it.codice }, contentType = { "foto" }) { i ->
                    Casella(i, i.codice in a.scelte, scelta, due && a.scheda?.codice == i.codice, { if (scelta) a.scegli(i) else { fuoco.clearFocus(); if (due) a.affianca(i) else a.aperta = i.codice } }, { a.scegli(i) })
                }
                item(key = "piede", span = { GridItemSpan(maxLineSpan) }) {
                    when {
                        a.errore.isNotEmpty() -> Cornice {
                            Text(a.errore, color = t.matita)
                            Tasto("Riprova", Modifier.padding(top = 10.dp), Icons.Outlined.Refresh) { a.riprova() }
                        }
                        a.carico -> Box(Modifier.fillMaxWidth().padding(24.dp), Alignment.Center) { CircularProgressIndicator(Modifier.size(28.dp)) }
                        a.immagini.isEmpty() -> Cornice {
                            Text(when {
                                f.copy(vista = Vista.TUTTE) != Filtro() -> "Nessuna immagine con questi filtri."
                                f.vista == Vista.CESTINO -> "Il cestino è vuoto."
                                f.vista == Vista.PRIVATE -> "Nessuna immagine privata."
                                else -> "L'archivio è vuoto: le foto caricate compaiono qui."
                            })
                            if (f != Filtro()) TextButton({ testo = ""; a.cerca(Filtro()) }) { Text("Mostra tutto") }
                        }
                        f.vista == Vista.CESTINO -> Text("Dopo 30 giorni il pannello le elimina per sempre.", color = t.tenue, style = MaterialTheme.typography.labelMedium)
                    }
                }
            }
        }
        if (scelta) AzioniScelte(vm)
    }
    when (elenco) {
        "album" -> Elenco("Album", listOf(null to "Tutti", "" to "Senza album") + info?.album.orEmpty().map { it.nome to "${it.nome} · ${it.quante}" }, f.album, { elenco = "" }) { a.cerca(f.copy(album = it)) }
        "etichetta" -> Elenco("Etichetta", listOf("" to "Tutte") + info?.etichette.orEmpty().map { it.nome to "#${it.nome} · ${it.quante}" }, f.etichetta, { elenco = "" }) { a.cerca(f.copy(etichetta = it)) }
    }
}

@Composable
private fun Filtra(testo: String, attivo: Boolean, azione: () -> Unit) = FilterChip(attivo, azione, { Text(testo, style = MaterialTheme.typography.labelMedium, maxLines = 1) })

@Composable
private fun <T> Elenco(titolo: String, voci: List<Pair<T, String>>, ora: T, chiudi: () -> Unit, scegli: (T) -> Unit) = AlertDialog(chiudi,
    title = { Text(titolo, style = MaterialTheme.typography.titleLarge) },
    text = {
        LazyColumn { items(voci) { (v, testo) ->
            Row(Modifier.fillMaxWidth().clickable(role = Role.RadioButton) { chiudi(); scegli(v) }.semantics { selected = v == ora }.heightIn(min = 48.dp), verticalAlignment = Alignment.CenterVertically) {
                Text(testo, Modifier.weight(1f), color = if (v == ora) LocalTema.current.accento else Color.Unspecified)
                if (v == ora) Icon(Icons.Outlined.Check, null, tint = LocalTema.current.accento)
            }
        } }
    },
    confirmButton = { TextButton(chiudi) { Text("Chiudi") } })

@OptIn(ExperimentalFoundationApi::class)
@Composable
private fun Casella(i: Immagine, scelta: Boolean, scegliendo: Boolean, aperta: Boolean, tocca: () -> Unit, tieni: () -> Unit) {
    val t = LocalTema.current; val ctx = LocalContext.current
    val img by produceState(Provini.pronta(i, Provini.MINIATURA), i.codice, i.versioneMini) { if (value == null) value = try { Provini.leggi(ctx, i, Provini.MINIATURA) } catch (_: ApiErrore) { null } }
    Box(Modifier.aspectRatio(1f).background(t.cornice).border(if (scelta || aperta) 3.dp else 1.dp, if (scelta || aperta) t.accento else t.bordo)
        .combinedClickable(onLongClickLabel = "Scegli", onLongClick = tieni, onClick = tocca)
        .semantics { contentDescription = nome(i) + (if (i.privata) ", privata" else ""); if (scegliendo) selected = scelta }) {
        Box(Modifier.fillMaxSize().padding(5.dp).background(t.carta2)) {
            img?.let { Image(it, null, Modifier.fillMaxSize(), contentScale = ContentScale.Crop) }
                ?: Text(i.titolo, Modifier.align(Alignment.Center).padding(4.dp), color = t.tenue, style = MaterialTheme.typography.labelSmall, maxLines = 3, overflow = TextOverflow.Ellipsis)
        }
        @Composable fun segno(ic: ImageVector, dove: Alignment, colore: Color) = Icon(ic, null, Modifier.align(dove).padding(8.dp).background(t.cornice, MaterialTheme.shapes.small).padding(3.dp).size(16.dp), colore)
        if (i.privata) segno(Icons.Outlined.Lock, Alignment.BottomEnd, t.tenue)
        if (scelta) segno(Icons.Outlined.Check, Alignment.TopStart, t.accento)
    }
}

/* ------------------------------------------------------------------ piu' immagini insieme */

@Composable
private fun AzioniScelte(vm: Gallery) {
    val a = vm.archivio; val t = LocalTema.current; val ctx = LocalContext.current
    val quali = a.lista(); val n = quali.size
    val link = quali.filter { !it.privata && !it.cestinata }.joinToString("\n") { it.url }
    var chiede by remember { mutableStateOf("") }
    fun fine() { a.scelte = emptySet() }
    HorizontalDivider(color = t.bordo)
    Row(Modifier.fillMaxWidth().background(t.cornice).heightIn(min = 54.dp).padding(horizontal = 6.dp), verticalAlignment = Alignment.CenterVertically) {
        Icona(Icons.Outlined.Close, "Annulla la scelta") { fine() }
        Text(quante(n, "una", "#"), Modifier.weight(1f), style = MaterialTheme.typography.labelLarge)
        if (a.lavoro) CircularProgressIndicator(Modifier.padding(12.dp).size(22.dp)) else {
            if (link.isNotEmpty()) {
                Icona(Icons.Outlined.ContentCopy, "Copia i link") { copia(ctx, link); fine() }
                Icona(Icons.Outlined.Share, "Condividi i link") { ctx.startActivity(condividi(link)); fine() }
            }
            if (vm.info?.puo("edit") == true) {
                if (quali.any { it.cestinata }) Icona(Icons.Outlined.RestoreFromTrash, "Ripristina") { a.applica(quali, fatto = quante(n, "Ripristinata", "# ripristinate"), poi = ::fine) { mapOf("action" to "restore") } }
                else {
                    Icona(Icons.Outlined.PhotoAlbum, "Sposta in un album") { chiede = "album" }
                    Icona(Icons.AutoMirrored.Outlined.Label, "Aggiungi un'etichetta") { chiede = "etichetta" }
                    Icona(Icons.Outlined.Delete, "Sposta nel cestino") { chiede = "cestino" }
                }
            }
        }
    }
    when (chiede) {
        "album" -> Scrivi("Sposta in un album", "Album", "Vuoto: senza album. Un nome nuovo ne crea uno.", vm.info?.album.orEmpty(), { chiede = "" }) { v ->
            a.applica(quali, fatto = quante(n, "Spostata", "# spostate"), poi = ::fine) { mapOf("action" to "update", "folder" to v.trim()) }
        }
        "etichetta" -> Scrivi("Aggiungi un'etichetta", "Etichette", "Più d'una: separate da virgole. Quelle già presenti restano.", vm.info?.etichette.orEmpty(), { chiede = "" }) { v ->
            if (etichette(v).isNotEmpty()) a.applica(quali, fatto = quante(n, "Etichetta aggiunta", "Etichetta aggiunta a # immagini"), poi = ::fine) { i -> mapOf("action" to "update", "tags" to (i.etichette + etichette(v)).joinToString(",")) }
        }
        "cestino" -> Cestina(n, { chiede = "" }) { a.applica(quali, fatto = quante(n, "Nel cestino", "# nel cestino"), poi = ::fine) { mapOf("action" to "trash") } }
    }
}

@Composable
private fun Cestina(n: Int, chiudi: () -> Unit, si: () -> Unit) = AlertDialog(chiudi,
    title = { Text(quante(n, "Spostare nel cestino?", "Spostarne # nel cestino?"), style = MaterialTheme.typography.titleLarge) },
    text = { Text(quante(n, "Il suo link smette di funzionare. Si ripristina entro 30 giorni.", "I loro link smettono di funzionare. Si ripristinano entro 30 giorni.")) },
    confirmButton = { Tasto("Nel cestino") { chiudi(); si() } }, dismissButton = { TextButton(chiudi) { Text("Annulla") } })

@Composable
private fun Scrivi(titolo: String, campo: String, aiuto: String, nomi: List<Album>, chiudi: () -> Unit, fatto: (String) -> Unit) {
    var v by rememberSaveable { mutableStateOf("") }
    AlertDialog(chiudi, title = { Text(titolo, style = MaterialTheme.typography.titleLarge) },
        text = { Column { Campo(v, { v = it }, campo, aiuto = aiuto); Proposte(nomi.filter { it.nome != v }) { v = it } } },
        confirmButton = { Tasto("Fatto", pieno = true) { chiudi(); fatto(v) } }, dismissButton = { TextButton(chiudi) { Text("Annulla") } })
}

/* ------------------------------------------------------------------ sopra tutto: schermo intero, scheda, domande */

@Composable
internal fun Sopra(vm: Gallery) {
    val a = vm.archivio
    a.aperta?.let { if (a.immagini.isNotEmpty()) SchermoIntero(vm, it) }
    a.scheda?.let { if (!dueColonne()) key(it.codice) { Scheda(vm, it) } }
    a.domanda?.let { d ->
        AlertDialog({ a.domanda = null }, title = { Text(d.titolo, style = MaterialTheme.typography.titleLarge) }, text = { Text(d.testo) },
            confirmButton = { Tasto(d.tasto) { a.domanda = null; d.si() } }, dismissButton = { TextButton({ a.domanda = null }) { Text("Annulla") } })
    }
}

@Composable
private fun SchermoIntero(vm: Gallery, codice: String) {
    val a = vm.archivio; val ctx = LocalContext.current
    val pagine = rememberPagerState(a.immagini.indexOfFirst { it.codice == codice }.coerceAtLeast(0)) { a.immagini.size }
    var barre by rememberSaveable { mutableStateOf(true) }
    var ingrandita by remember { mutableStateOf(false) }
    var chiede by remember { mutableStateOf("") }
    val i = a.immagini.getOrNull(pagine.currentPage) ?: a.immagini.last()
    LaunchedEffect(i.codice) { a.aperta = i.codice }
    LaunchedEffect(pagine.currentPage, a.immagini.size) { if (pagine.currentPage >= a.immagini.size - 5) a.altre() }
    val due = dueColonne()   // la scheda sta gia' sotto, di fianco alla griglia
    val conScheda = a.scheda != null && !due
    BackHandler(!conScheda) { a.aperta = null }
    val finestra = LocalActivity.current?.window; val scuro = LocalTema.current.scuro
    DisposableEffect(scuro, conScheda) {   // icone di sistema chiare sul nero; sotto la scheda, quelle del tema
        val c = finestra?.let { WindowCompat.getInsetsController(it, it.decorView) }
        val nere = conScheda && !scuro; c?.isAppearanceLightStatusBars = nere; c?.isAppearanceLightNavigationBars = nere
        onDispose { c?.isAppearanceLightStatusBars = !scuro; c?.isAppearanceLightNavigationBars = !scuro }
    }
    Box(Modifier.fillMaxSize().background(Color.Black)) {
        HorizontalPager(pagine, Modifier.fillMaxSize(), userScrollEnabled = !ingrandita, key = { a.immagini.getOrNull(it)?.codice ?: it }) { p ->
            a.immagini.getOrNull(p)?.let { img ->
                val qui = p == pagine.currentPage
                Ingrandibile(qui, if (img.alta > 0) img.larga.toFloat() / img.alta else 1f, { barre = !barre }, { if (qui) ingrandita = it }) { Fotografia(img, qui) }
            }
        }
        val velo = Color(0xB3000000); val chiaro = Color(0xFFECE2D0)
        CompositionLocalProvider(LocalContentColor provides chiaro) {
            if (barre) {
                Row(Modifier.align(Alignment.TopCenter).fillMaxWidth().background(velo).windowInsetsPadding(WindowInsets.safeDrawing.only(WindowInsetsSides.Top + WindowInsetsSides.Horizontal)).padding(4.dp), verticalAlignment = Alignment.CenterVertically) {
                    Chiara(Icons.Outlined.Close, "Chiudi") { a.aperta = null }
                    Column(Modifier.weight(1f).padding(horizontal = 6.dp)) {
                        Text(nome(i), style = MaterialTheme.typography.titleSmall, maxLines = 1, overflow = TextOverflow.Ellipsis)
                        Text(listOf("${pagine.currentPage + 1} di ${a.totale}", i.album, if (i.privata) "privata" else "").filter { it.isNotEmpty() }.joinToString(" · "), style = MaterialTheme.typography.labelSmall, maxLines = 1, overflow = TextOverflow.Ellipsis)
                    }
                }
                Row(Modifier.align(Alignment.BottomCenter).fillMaxWidth().background(velo).windowInsetsPadding(WindowInsets.safeDrawing.only(WindowInsetsSides.Bottom + WindowInsetsSides.Horizontal)).padding(4.dp), Arrangement.SpaceEvenly) {
                    val puo = vm.info
                    if (i.cestinata) Chiara(Icons.Outlined.RestoreFromTrash, "Ripristina") { a.applica(listOf(i), fatto = "Ripristinata") { mapOf("action" to "restore") } }
                    else {
                        if (!i.privata) {
                            Chiara(Icons.Outlined.ContentCopy, "Copia il link") { copia(ctx, i.url) }
                            Chiara(Icons.Outlined.Share, "Condividi il link") { ctx.startActivity(condividi(i.url)) }
                        } else if (puo?.puo("share") == true) Chiara(Icons.Outlined.Timer, "Link a scadenza") { chiede = "link" }
                        if (puo?.puo("edit") == true) Chiara(Icons.Outlined.Delete, "Sposta nel cestino") { chiede = "cestino" }
                    }
                    Chiara(Icons.Outlined.Info, "Scheda") { if (due) { a.aperta = null; a.affianca(i) } else a.apri(i) }
                }
            }
        }
    }
    when (chiede) {
        "cestino" -> Cestina(1, { chiede = "" }) { a.applica(listOf(i), fatto = "Nel cestino") { mapOf("action" to "trash") } }
        "link" -> NuovoLink(vm, i) { chiede = "" }
    }
}

@Composable
private fun Chiara(i: ImageVector, nome: String, azione: () -> Unit) = IconButton(azione) { Icon(i, nome) }

/** Due dita per ingrandire, una per spostarsi, due tocchi per entrare e uscire. A misura normale lo scorrere e' delle pagine. */
@Composable
private fun Ingrandibile(qui: Boolean, rapporto: Float, tocco: () -> Unit, ingrandita: (Boolean) -> Unit, contenuto: @Composable () -> Unit) {
    var k by remember { mutableFloatStateOf(1f) }
    var d by remember { mutableStateOf(Offset.Zero) }
    var doppio by remember { mutableStateOf<(Offset) -> Unit>({}) }
    val dillo by rememberUpdatedState(ingrandita); val toccata by rememberUpdatedState(tocco)
    LaunchedEffect(qui) { if (!qui) { k = 1f; d = Offset.Zero } }
    LaunchedEffect(k > 1f, qui) { if (qui) dillo(k > 1f) }
    Box(Modifier.fillMaxSize().clipToBounds()
        .pointerInput(rapporto) {
            // quanto occupa a misura normale, e quanto serve perche' una striscia (uno screenshot lungo) riempia la larghezza
            val largo = minOf(size.width.toFloat(), size.height * rapporto).coerceAtLeast(1f); val alto = minOf(size.height.toFloat(), size.width / rapporto)
            val piena = size.width / largo
            fun verso(nuova: Float, dove: Offset, sposta: Offset) {
                val n = nuova.coerceIn(1f, maxOf(6f, piena * 2)); val c = dove - Offset(size.width / 2f, size.height / 2f)
                val v = (d - c) * (n / k) + c + sposta
                val mx = maxOf(0f, (largo * n - size.width) / 2); val my = maxOf(0f, (alto * n - size.height) / 2)
                d = Offset(v.x.coerceIn(-mx, mx), v.y.coerceIn(-my, my)); k = n
            }
            doppio = { p -> if (k > 1f) verso(1f, p, Offset.Zero) else verso(maxOf(2.5f, piena), p, Offset.Zero) }
            awaitEachGesture {
                awaitFirstDown(requireUnconsumed = false)
                do {
                    val e = awaitPointerEvent()
                    if (e.changes.count { it.pressed } > 1 || k > 1f) {
                        val z = e.calculateZoom(); val p = e.calculatePan(); val c = e.calculateCentroid(useCurrent = true)
                        if (c.isSpecified && (z != 1f || p != Offset.Zero)) { verso(k * z, c, p); e.changes.forEach { if (it.positionChanged()) it.consume() } }
                    }
                } while (e.changes.any { it.pressed })
            }
        }
        .pointerInput(Unit) {
            detectTapGestures(onDoubleTap = { doppio(it) }, onTap = { toccata() })
        }
        .graphicsLayer { scaleX = k; scaleY = k; translationX = d.x; translationY = d.y }, Alignment.Center) { contenuto() }
}

/** Prima la miniatura, gia' in memoria, poi l'immagine vera. */
@Composable
private fun Fotografia(i: Immagine, qui: Boolean) {
    val ctx = LocalContext.current; val gif = i.mime == "image/gif"
    var errore by remember(i.codice, i.versione) { mutableStateOf("") }
    var giro by remember { mutableIntStateOf(0) }
    val intera by produceState<ImageBitmap?>(if (gif) null else Provini.pronta(i, Provini.INTERA), i.codice, i.versione, giro) {
        errore = ""; if (!gif && value == null) value = try { Provini.leggi(ctx, i, Provini.INTERA) } catch (e: ApiErrore) { errore = e.message!!; null }
    }
    val animata by produceState<Drawable?>(null, i.codice, i.versione, giro) { if (gif) { errore = ""; value = try { Provini.animata(ctx, i) } catch (e: ApiErrore) { errore = e.message!!; null } } }
    val descrizione = i.descrizione.ifEmpty { nome(i) }
    val m = Modifier.fillMaxSize()
    val mov = animata
    if (mov != null) {
        AndroidView({ ImageView(it).apply { scaleType = ImageView.ScaleType.FIT_CENTER } }, m) { v ->
            if (v.drawable !== mov) v.setImageDrawable(mov)
            v.contentDescription = descrizione
            (mov as? Animatable)?.let { if (qui) it.start() else it.stop() }
        }
        return
    }
    val img = intera ?: Provini.pronta(i, Provini.MINIATURA)
    if (img != null) Image(img, descrizione, m, contentScale = ContentScale.Fit)
    if (errore.isNotEmpty()) Column(Modifier.background(Color(0xB3000000)).padding(18.dp), horizontalAlignment = Alignment.CenterHorizontally) {
        Text(errore, color = Color.White); TextButton({ giro++ }) { Text("Riprova", color = Color.White) }
    } else if (intera == null) CircularProgressIndicator(color = Color.White)
}

/** Un link che scade: si crea, si copia e si puo' passare subito a un'altra app. */
@Composable
private fun NuovoLink(vm: Gallery, i: Immagine, chiudi: () -> Unit) {
    val a = vm.archivio; val ctx = LocalContext.current; var url by rememberSaveable { mutableStateOf("") }
    AlertDialog(chiudi, title = { Text("Link a scadenza", style = MaterialTheme.typography.titleLarge) },
        text = {
            Column(Modifier.verticalScroll(rememberScrollState())) {
                if (url.isEmpty()) {
                    Text("Chi lo riceve vede solo questa immagine, senza password, finché il link non scade o non lo revochi dalla scheda.")
                    DURATE.forEach { (s, nome) -> Tasto(nome, Modifier.fillMaxWidth().padding(top = 8.dp), attivo = !a.lavoro) { a.creaLink(i, s) { url = it; copia(ctx, it) } } }
                } else { Text("Creato e copiato:"); Text(url, Modifier.padding(top = 8.dp), style = Macchina) }
            }
        },
        confirmButton = { if (url.isNotEmpty()) Tasto("Condividi", icona = Icons.Outlined.Share, pieno = true) { ctx.startActivity(condividi(url)); chiudi() } },
        dismissButton = { TextButton(chiudi) { Text(if (url.isEmpty()) "Annulla" else "Chiudi") } })
}

/* ------------------------------------------------------------------ la scheda */

@Composable
private fun Scheda(vm: Gallery, i: Immagine, fianco: Boolean = false) {
    val a = vm.archivio; val t = LocalTema.current; val ctx = LocalContext.current; val info = vm.info
    val modifica = info?.puo("edit") == true && !i.cestinata
    var titolo by rememberSaveable { mutableStateOf(i.titolo) }
    var descrizione by rememberSaveable { mutableStateOf(i.descrizione) }
    var album by rememberSaveable { mutableStateOf(i.album) }
    var segni by rememberSaveable { mutableStateOf(i.etichette.joinToString(", ")) }
    var privata by rememberSaveable { mutableStateOf(i.privata) }
    var chiede by remember { mutableStateOf("") }
    val cambi = buildMap {
        if (titolo.trim() != i.titolo) put("title", titolo.trim())
        if (descrizione.trim() != i.descrizione) put("alt", descrizione.trim())
        if (album.trim() != i.album) put("folder", album.trim())
        if (etichette(segni).toSet() != i.etichette.toSet()) put("tags", etichette(segni).joinToString(","))
        if (privata != i.privata) put("private", if (privata) "1" else "0")
    }
    val esci = { if (modifica && cambi.isNotEmpty()) chiede = "esci" else a.chiudiScheda() }
    LaunchedEffect(modifica && cambi.isNotEmpty()) { a.daSalvare = modifica && cambi.isNotEmpty() }
    BackHandler { esci() }
    Box(if (fianco) Modifier.fillMaxSize() else Modifier.fillMaxSize().carta(t).pointerInput(Unit) { detectTapGestures { } }.safeDrawingPadding(), Alignment.TopCenter) {
        Column(Modifier.widthIn(max = 720.dp).fillMaxSize()) {
            Column(Modifier.weight(1f).verticalScroll(rememberScrollState()).padding(horizontal = 18.dp), Arrangement.spacedBy(12.dp)) {
                val timbro = if (i.cestinata) "nel cestino" else if (i.privata) "privata" else null
                if (!fianco) Testata("la scheda", timbro)
                if (fianco) Box(Modifier.padding(top = 18.dp).fillMaxWidth().height(340.dp).background(Color.Black).clickable(onClickLabel = "Schermo intero") { a.aperta = i.codice }, Alignment.Center) { Fotografia(i, true) }
                Row(verticalAlignment = Alignment.CenterVertically) {
                    if (!fianco) Box(Modifier.size(96.dp).background(t.cornice).border(1.dp, t.bordo).padding(5.dp)) { Provini.pronta(i, Provini.MINIATURA)?.let { Image(it, null, Modifier.fillMaxSize(), contentScale = ContentScale.Crop) } }
                    Column(Modifier.padding(start = if (fianco) 0.dp else 12.dp)) {
                        Text("${i.larga} × ${i.alta} · ${peso(i.byte)}", style = Macchina)
                        Text(i.mime.substringAfter('/').uppercase() + " · " + quando(i.data) + if (fianco && timbro != null) " · $timbro" else "", style = Macchina, color = t.tenue)
                        Text(i.codice, style = Macchina, color = t.tenue)
                    }
                }
                if (modifica) Cornice {
                    Campo(titolo, { titolo = it }, "Titolo")
                    Campo(descrizione, { descrizione = it }, "Descrizione", Modifier.padding(top = 6.dp), aiuto = "Per chi non può vedere la foto.", righe = 4)
                    Campo(album, { album = it }, "Album", Modifier.padding(top = 6.dp), aiuto = "Vuoto: senza album.")
                    Proposte(info.album.filter { it.nome != album }) { album = it }
                    Campo(segni, { segni = it }, "Etichette", Modifier.padding(top = 6.dp), aiuto = "Separate da virgole.")
                    val messe = etichette(segni).map { it.lowercase() }
                    Proposte(info.etichette.filter { it.nome.lowercase() !in messe }) { segni = (etichette(segni) + it).joinToString(", ") }
                    if (info.puo("private")) Row(Modifier.fillMaxWidth().padding(top = 6.dp).toggleable(privata, role = Role.Switch) { privata = it }, verticalAlignment = Alignment.CenterVertically) {
                        Column(Modifier.weight(1f)) {
                            Text("Privata", style = MaterialTheme.typography.titleSmall)
                            Text("Il link pubblico smette di funzionare.", color = t.tenue, style = MaterialTheme.typography.bodySmall)
                        }
                        Switch(privata, null)
                    }
                } else Cornice {
                    Text(nome(i), style = MaterialTheme.typography.titleMedium)
                    if (i.descrizione.isNotEmpty()) Text(i.descrizione, Modifier.padding(top = 4.dp))
                    if (i.album.isNotEmpty()) Text("Album: ${i.album}", Modifier.padding(top = 4.dp), color = t.tenue)
                    if (i.etichette.isNotEmpty()) Text(i.etichette.joinToString(" ") { "#$it" }, color = t.tenue)
                }
                val d = a.dettaglio
                if (d == null) { if (a.senzaDettaglio.isEmpty()) LinearProgressIndicator(Modifier.fillMaxWidth()) else Cornice { Text("Uso e link a scadenza non si possono leggere. ${a.senzaDettaglio}", color = t.tenue) } }
                else {
                    if (info?.puo("share") == true && !i.cestinata) Cornice {
                        Text("Link a scadenza", Modifier.semantics { heading() }, style = MaterialTheme.typography.titleMedium)
                        if (d.link.isEmpty()) Text("Nessuno.", color = t.tenue)
                        d.link.forEach { l ->
                            Row(Modifier.fillMaxWidth(), verticalAlignment = Alignment.CenterVertically) {
                                val vivo = l.stato == "attivo"
                                Text(if (vivo) "fino a ${quando(l.scade)}" else l.stato, Modifier.weight(1f), style = Macchina, color = if (vivo) t.inchiostro else t.tenue)
                                if (vivo) {
                                    Icona(Icons.Outlined.ContentCopy, "Copia questo link") { copia(ctx, l.url) }
                                    Icona(Icons.Outlined.Share, "Condividi questo link") { ctx.startActivity(condividi(l.url)) }
                                    Icona(Icons.Outlined.LinkOff, "Revoca questo link") { a.revoca(i.codice, l) }
                                }
                            }
                        }
                        Tasto("Nuovo link", Modifier.padding(top = 8.dp), Icons.Outlined.Timer) { chiede = "link" }
                    }
                    Cornice {
                        Text("Dove è usata", Modifier.semantics { heading() }, style = MaterialTheme.typography.titleMedium)
                        if (d.contate) Text(if (d.viste == 0) "Mai vista negli ultimi ${d.giorni} giorni." else "Vista " + quante(d.viste, "una volta", "# volte") + " negli ultimi ${d.giorni} giorni.")
                        if (d.citata.isEmpty()) Text("Nessun articolo noto la contiene.", color = t.tenue)
                        d.citata.forEach { (nome, url) ->
                            val web = url.startsWith("https://") || url.startsWith("http://")
                            Text(nome, Modifier.fillMaxWidth().then(if (web) Modifier.clickable { try { ctx.startActivity(Intent(Intent.ACTION_VIEW, url.toUri())) } catch (_: ActivityNotFoundException) { } } else Modifier).padding(vertical = 10.dp),
                                color = if (web) t.accento else t.inchiostro)
                        }
                    }
                }
                Spacer(Modifier.height(6.dp))
            }
            HorizontalDivider(color = t.bordo)
            Row(Modifier.fillMaxWidth().padding(18.dp, 10.dp), Arrangement.spacedBy(10.dp)) {
                Tasto("Chiudi", if (modifica) Modifier else Modifier.weight(1f)) { esci() }
                if (modifica) Tasto(if (a.lavoro) "Un momento…" else "Salva", Modifier.weight(1f), pieno = true, attivo = cambi.isNotEmpty() && !a.lavoro) {
                    val c = cambi + ("action" to "update")
                    a.applica(listOf(i), fatto = "Salvata", poi = { if (!fianco) a.chiudiScheda() }) { c }
                }
            }
        }
    }
    when (chiede) {
        "link" -> NuovoLink(vm, i) { chiede = "" }
        "esci" -> AlertDialog({ chiede = "" }, title = { Text("Uscire senza salvare?", style = MaterialTheme.typography.titleLarge) }, text = { Text("Le modifiche alla scheda si perdono.") },
            confirmButton = { Tasto("Esci") { chiede = ""; a.chiudiScheda() } }, dismissButton = { TextButton({ chiede = "" }) { Text("Continua") } })
    }
}
