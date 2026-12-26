package io.github.indr1dc0ld.gallery

import android.Manifest
import android.content.ActivityNotFoundException
import android.content.Intent
import android.content.pm.PackageManager
import android.graphics.BitmapFactory
import android.os.Build
import android.os.Bundle
import androidx.activity.ComponentActivity
import androidx.activity.compose.BackHandler
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.compose.setContent
import androidx.activity.enableEdgeToEdge
import androidx.activity.result.PickVisualMediaRequest
import androidx.activity.result.contract.ActivityResultContracts
import androidx.activity.viewModels
import androidx.compose.foundation.BorderStroke
import androidx.compose.foundation.Image
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.horizontalScroll
import androidx.compose.foundation.layout.*
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.selection.selectable
import androidx.compose.foundation.selection.toggleable
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.outlined.Close
import androidx.compose.material.icons.outlined.ContentCopy
import androidx.compose.material.icons.outlined.Crop
import androidx.compose.material.icons.outlined.FileDownload
import androidx.compose.material.icons.outlined.FileUpload
import androidx.compose.material.icons.outlined.Link
import androidx.compose.material.icons.outlined.Lock
import androidx.compose.material.icons.outlined.PhotoCamera
import androidx.compose.material.icons.outlined.PhotoLibrary
import androidx.compose.material.icons.outlined.Refresh
import androidx.compose.material.icons.outlined.Share
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.saveable.rememberSaveableStateHolder
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.drawBehind
import androidx.compose.ui.draw.rotate
import androidx.compose.ui.graphics.ImageBitmap
import androidx.compose.ui.graphics.asImageBitmap
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.input.KeyboardCapitalization
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.text.input.PasswordVisualTransformation
import androidx.compose.ui.text.input.VisualTransformation
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.core.content.ContextCompat
import androidx.core.content.FileProvider
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import java.io.File
import java.net.URI

class MainActivity : ComponentActivity() {
    private val vm: Gallery by viewModels()

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        enableEdgeToEdge()
        if (savedInstanceState == null) accogli(intent)
        setContent { GalleryTema { Impalcatura(vm) } }
    }

    override fun onNewIntent(intent: Intent) { super.onNewIntent(intent); accogli(intent) }

    /** Riaprendo l'app dalle recenti Android ripresenta l'ultimo intento: quelle foto sono gia' state trattate. */
    private fun accogli(i: Intent) {
        if (i.flags and Intent.FLAG_ACTIVITY_LAUNCHED_FROM_HISTORY == 0) vm.intento(i)
        setIntent(Intent())
    }

    override fun onResume() { super.onResume(); inPrimoPiano = true; vm.aggiornaInfo() }
    override fun onPause() { inPrimoPiano = false; super.onPause() }

    companion object { @Volatile var inPrimoPiano = false }
}

@Composable
private fun Impalcatura(vm: Gallery) {
    val t = LocalTema.current
    val avvisi = remember { SnackbarHostState() }
    LaunchedEffect(Unit) { for (a in vm.avvisi) { avvisi.currentSnackbarData?.dismiss(); avvisi.showSnackbar(a) } }
    val libera = vm.bozza.isEmpty() && vm.daPreparare == 0 && vm.collegato
    Box(Modifier.fillMaxSize().carta(t).safeDrawingPadding(), Alignment.TopCenter) {
        // testi e moduli non oltre una riga comoda; l'archivio usa tutto lo schermo
        Box((if (libera) Modifier else Modifier.widthIn(max = 720.dp)).fillMaxSize()) {
            when {
                !vm.collegato -> Collega(vm)
                !libera -> vm.daRitoccare?.let { Ritocca(vm, it) } ?: Componi(vm)
                else -> Pagine(vm)
            }
        }
    }
    if (libera) Sopra(vm)
    Box(Modifier.fillMaxSize().safeDrawingPadding(), Alignment.BottomCenter) { SnackbarHost(avvisi, Modifier.padding(bottom = 64.dp)) }
    vm.richiesta?.let { Conferma(vm, it) }
}

/** Caricare e sfogliare: due pagine, con le linguette in basso. L'archivio solo se il token puo' leggere. */
@Composable
private fun Pagine(vm: Gallery) {
    val t = LocalTema.current
    val due = vm.info?.puo("read") == true
    val pagine = rememberSaveableStateHolder()
    BackHandler(due && vm.sfoglia && vm.archivio.scelte.isEmpty()) { vm.sfoglia = false }
    Column(Modifier.fillMaxSize()) {
        Box(Modifier.weight(1f)) { pagine.SaveableStateProvider(due && vm.sfoglia) { if (due && vm.sfoglia) Sfoglia(vm) else Box(Modifier.fillMaxSize(), Alignment.TopCenter) { Box(Modifier.widthIn(max = 720.dp)) { Foglio(vm) } } } }
        if (due && vm.archivio.scelte.isEmpty()) {
            HorizontalDivider(color = t.bordo)
            Row(Modifier.fillMaxWidth().background(t.cornice)) {
                listOf(Triple(false, "Carica", Icons.Outlined.FileUpload), Triple(true, "Archivio", Icons.Outlined.PhotoLibrary)).forEach { (quale, nome, icona) ->
                    val qui = vm.sfoglia == quale; val colore = if (qui) t.accento else t.tenue
                    Row(Modifier.weight(1f).selectable(qui, role = Role.Tab) { vm.sfoglia = quale }.drawBehind { if (qui) drawRect(colore, size = size.copy(height = 3.dp.toPx())) }.heightIn(min = 54.dp),
                        Arrangement.Center, Alignment.CenterVertically) {
                        Icon(icona, null, Modifier.size(20.dp), colore); Spacer(Modifier.width(8.dp))
                        Text(nome, color = colore, style = MaterialTheme.typography.labelLarge)
                    }
                }
            }
        }
    }
}

/* ------------------------------------------------------------------ pezzi comuni */

@Composable
internal fun Testata(sotto: String? = null, timbro: String? = null) {
    val t = LocalTema.current
    Column(Modifier.fillMaxWidth().padding(top = 18.dp)) {
        Row(verticalAlignment = Alignment.CenterVertically) {
            Text("GALLERY", Modifier.weight(1f).semantics { heading() }, style = MaterialTheme.typography.headlineMedium)
            if (timbro != null) Text(timbro.uppercase(), Modifier.rotate(-1.2f).border(1.5.dp, t.matita, RoundedCornerShape(3.dp)).padding(8.dp, 4.dp),
                color = t.matita, style = MaterialTheme.typography.labelSmall, maxLines = 1, overflow = TextOverflow.Ellipsis)
        }
        if (sotto != null) Text(sotto, color = t.tenue, style = MaterialTheme.typography.labelMedium)
        HorizontalDivider(Modifier.padding(top = 10.dp), 2.dp, t.inchiostro)
    }
}

@Composable
internal fun Cornice(modifier: Modifier = Modifier, contenuto: @Composable ColumnScope.() -> Unit) {
    val t = LocalTema.current
    Column(modifier.fillMaxWidth().background(t.cornice, RoundedCornerShape(3.dp)).border(1.dp, t.bordo, RoundedCornerShape(3.dp)).padding(14.dp), content = contenuto)
}

@Composable
internal fun Tasto(testo: String, modifier: Modifier = Modifier, icona: ImageVector? = null, pieno: Boolean = false, attivo: Boolean = true, azione: () -> Unit) {
    val t = LocalTema.current
    val dentro: @Composable RowScope.() -> Unit = {
        if (icona != null) { Icon(icona, null, Modifier.size(18.dp)); Spacer(Modifier.width(8.dp)) }
        Text(testo, style = MaterialTheme.typography.labelLarge, maxLines = 1)
    }
    val forma = RoundedCornerShape(3.dp); val m = modifier.heightIn(min = 48.dp)
    if (pieno) Button(azione, m, attivo, forma, contentPadding = PaddingValues(14.dp, 8.dp), content = dentro)
    else OutlinedButton(azione, m, attivo, forma, border = BorderStroke(1.dp, t.tenue), contentPadding = PaddingValues(14.dp, 8.dp), content = dentro)
}

@Composable
internal fun Icona(i: ImageVector, nome: String, azione: () -> Unit) = IconButton(azione) { Icon(i, nome, tint = LocalTema.current.tenue) }

@Composable
internal fun Campo(v: String, cambia: (String) -> Unit, nome: String, modifier: Modifier = Modifier, tastiera: KeyboardOptions = KeyboardOptions(KeyboardCapitalization.Sentences),
                  aiuto: String? = null, nascosto: Boolean = false, righe: Int = 1) =
    OutlinedTextField(v, cambia, modifier.fillMaxWidth(), label = { Text(nome) }, supportingText = aiuto?.let { { Text(it) } }, keyboardOptions = tastiera,
        singleLine = righe == 1, maxLines = righe, visualTransformation = if (nascosto) PasswordVisualTransformation() else VisualTransformation.None)

/** Nomi gia' usati, da toccare invece di riscriverli. */
@Composable
internal fun Proposte(nomi: List<Album>, scegli: (String) -> Unit) {
    if (nomi.isNotEmpty()) Row(Modifier.horizontalScroll(rememberScrollState()), Arrangement.spacedBy(8.dp)) {
        nomi.take(40).forEach { a -> SuggestionChip({ scegli(a.nome) }, { Text("${a.nome} · ${a.quante}", style = MaterialTheme.typography.labelMedium) }) }
    }
}

@Composable
private fun Provino(id: String, lato: Int, giro: Int = 0) {
    val ctx = LocalContext.current; val t = LocalTema.current
    val img by produceState<ImageBitmap?>(null, id, giro) { value = withContext(Dispatchers.IO) { BitmapFactory.decodeFile(Coda.provino(ctx, id).path)?.asImageBitmap() } }
    Box(Modifier.size(lato.dp).background(t.carta2).border(1.dp, t.bordo)) {
        img?.let { Image(it, null, Modifier.fillMaxSize().padding(3.dp), contentScale = ContentScale.Crop) }
    }
}

/* ------------------------------------------------------------------ collegamento */

@Composable
private fun Collega(vm: Gallery) {
    val t = LocalTema.current
    var aMano by rememberSaveable { mutableStateOf(false) }
    var server by rememberSaveable { mutableStateOf(vm.server) }
    var token by remember { mutableStateOf("") }
    val ctx = LocalContext.current
    Column(Modifier.fillMaxSize().imePadding().verticalScroll(rememberScrollState()).padding(horizontal = 18.dp)) {
        Testata("le foto del telefono, nella tua galleria")
        Spacer(Modifier.height(18.dp))
        Cornice {
            Text("Collega questo telefono", Modifier.semantics { heading() }, style = MaterialTheme.typography.titleLarge)
            Text("Dal telefono apri il pannello di Gallery, poi Strumenti e «Collega questo telefono». Il pannello passa all'app l'indirizzo e un token solo suo: la password resta nel browser.",
                Modifier.padding(vertical = 10.dp))
            if (vm.bozza.isNotEmpty()) Text(quante(vm.bozza.size, "La foto scelta aspetta qui.", "Le # foto scelte aspettano qui."), Modifier.padding(bottom = 10.dp), color = t.tenue, style = MaterialTheme.typography.labelMedium)
            if (vm.server.isNotEmpty()) ApriPannello(vm)
            if (!aMano) TextButton({ aMano = true }, Modifier.align(Alignment.CenterHorizontally)) { Text("Scrivi indirizzo e token a mano") }
            else {
                Spacer(Modifier.height(12.dp))
                Campo(server, { server = it }, "Indirizzo di Gallery", aiuto = "Per esempio https://esempio.org/gallery",
                    tastiera = KeyboardOptions(KeyboardCapitalization.None, false, KeyboardType.Uri, ImeAction.Next))
                Spacer(Modifier.height(6.dp))
                Campo(token, { token = it }, "Token", nascosto = true, tastiera = KeyboardOptions(KeyboardCapitalization.None, false, KeyboardType.Password, ImeAction.Done))
                Spacer(Modifier.height(12.dp))
                Tasto(if (vm.collegando) "Un momento…" else "Collega", Modifier.fillMaxWidth(), attivo = !vm.collegando) { vm.collega(server, token) }
            }
            if (vm.erroreCollega.isNotEmpty() && vm.richiesta == null) Text(vm.erroreCollega, Modifier.padding(top = 10.dp), color = t.matita)
        }
    }
}

/** Un sito qualsiasi puo' aprire l'app con un collegamento: a chi si mandano le foto lo decide la persona. */
@Composable
private fun Conferma(vm: Gallery, r: Richiesta) {
    val t = LocalTema.current
    val altra = vm.collegato && r.server != vm.server
    AlertDialog({ if (!vm.collegando) vm.richiesta = null },
        title = { Text("Collegare il telefono?", style = MaterialTheme.typography.titleLarge) },
        text = {
            Column {
                Text("Le foto che carichi andranno a questo indirizzo. Conferma solo se è la tua Gallery.")
                Text(URI(r.server).host, Modifier.padding(top = 12.dp), style = MaterialTheme.typography.titleMedium)
                Text(r.server, color = t.tenue, style = MaterialTheme.typography.labelMedium)
                if (altra) Text("Prende il posto di ${vm.server}: l'elenco dei caricamenti si svuota.", Modifier.padding(top = 12.dp), color = t.matita)
                if (vm.erroreCollega.isNotEmpty()) Text(vm.erroreCollega, Modifier.padding(top = 12.dp), color = t.matita)
            }
        },
        confirmButton = { Tasto(if (vm.collegando) "Un momento…" else "Collega", pieno = true, attivo = !vm.collegando) { vm.collega(r.server, r.token) } },
        dismissButton = { TextButton({ vm.richiesta = null; vm.erroreCollega = "" }, enabled = !vm.collegando) { Text("Annulla") } })
}

/* ------------------------------------------------------------------ prima di mandare */

@Composable
private fun Componi(vm: Gallery) {
    val t = LocalTema.current; val ctx = LocalContext.current
    var lascia by remember { mutableStateOf(false) }
    val buone = vm.bozza.count { it.leggibile }
    val chiedi = rememberLauncherForActivityResult(ActivityResultContracts.RequestPermission()) { vm.manda() }
    BackHandler { lascia = true }
    Column(Modifier.fillMaxSize().imePadding()) {
        LazyColumn(Modifier.weight(1f), contentPadding = PaddingValues(18.dp, 0.dp, 18.dp, 14.dp), verticalArrangement = Arrangement.spacedBy(12.dp)) {
            item(key = "testa") { Testata(if (vm.daPreparare > 0) quante(vm.daPreparare, "ne preparo ancora una…", "ne preparo ancora #…") else quante(buone, "una foto da caricare", "# foto da caricare"), "in partenza") }
            item(key = "album") {
                Cornice {
                    Campo(vm.album, { vm.album = it }, "Album", aiuto = "Vuoto: senza album. Un nome nuovo ne crea uno.")
                    val tutti = vm.info?.album.orEmpty().filter { it.nome != vm.album }
                    Proposte(tutti.filter { it.nome.contains(vm.album.trim(), true) }.ifEmpty { tutti }) { vm.album = it }
                    Row(Modifier.fillMaxWidth().padding(top = 6.dp).toggleable(vm.privata, role = Role.Switch) { vm.privata = it }, verticalAlignment = Alignment.CenterVertically) {
                        Column(Modifier.weight(1f)) {
                            Text(if (vm.bozza.size > 1) "Private" else "Privata", style = MaterialTheme.typography.titleSmall)
                            Text("Si vede solo dal pannello e da qui: niente link pubblico.", color = t.tenue, style = MaterialTheme.typography.bodySmall)
                        }
                        Switch(vm.privata, null)
                    }
                }
            }
            items(vm.bozza, key = { it.id }) { f ->
                Cornice {
                    Row {
                        Provino(f.id, if (vm.bozza.size == 1) 110 else 84, f.giro)
                        Spacer(Modifier.width(12.dp))
                        Column(Modifier.weight(1f)) {
                            Text(f.nome.ifEmpty { "Foto" }, style = MaterialTheme.typography.labelMedium, maxLines = 1, overflow = TextOverflow.MiddleEllipsis)
                            if (f.leggibile) Text(peso(f.byte), color = t.tenue, style = MaterialTheme.typography.labelSmall)
                            if (f.nota.isNotEmpty()) Text(f.nota, color = if (f.leggibile) t.accento else t.matita, style = MaterialTheme.typography.labelSmall)
                            if (f.leggibile) Campo(f.titolo, { f.titolo = it }, "Titolo", Modifier.padding(top = 2.dp))
                        }
                        Column {
                            Icona(Icons.Outlined.Close, "Togli ${f.nome.ifEmpty { "la foto" }}") { vm.togliDallaBozza(f) }
                            if (f.ferma) Icona(Icons.Outlined.Crop, "Ritaglia o copri ${f.nome.ifEmpty { "la foto" }}") { vm.daRitoccare = f }
                        }
                    }
                    if (f.leggibile) {
                        if (vm.bozza.size == 1) Campo(f.alt, { f.alt = it }, "Descrizione", Modifier.padding(top = 6.dp), aiuto = "Per chi non può vedere la foto.", righe = 4)
                    }
                }
            }
        }
        HorizontalDivider(color = t.bordo)
        Row(Modifier.fillMaxWidth().padding(18.dp, 10.dp), Arrangement.spacedBy(10.dp)) {
            Tasto("Annulla") { lascia = true }
            Tasto(if (vm.daPreparare > 0) "Un momento…" else quante(buone, "Carica", "Carica # foto"), Modifier.weight(1f), pieno = true, attivo = buone > 0 && vm.daPreparare == 0) {
                // le notifiche servono da qui in poi: si chiedono una volta sola, e si manda comunque
                if (Build.VERSION.SDK_INT >= 33 && !Preferenze.chieste(ctx) && ContextCompat.checkSelfPermission(ctx, Manifest.permission.POST_NOTIFICATIONS) != PackageManager.PERMISSION_GRANTED) {
                    Preferenze.segnaChieste(ctx); chiedi.launch(Manifest.permission.POST_NOTIFICATIONS)
                } else vm.manda()
            }
        }
    }
    if (lascia) AlertDialog({ lascia = false }, title = { Text("Lasciar perdere?", style = MaterialTheme.typography.titleLarge) },
        text = { Text("Le foto scelte non vengono caricate. Sul telefono restano dove sono.") },
        confirmButton = { Tasto("Lascia perdere", attivo = vm.daPreparare == 0) { lascia = false; vm.annullaBozza() } },
        dismissButton = { TextButton({ lascia = false }) { Text("Continua") } })
}

/* ------------------------------------------------------------------ il foglio: scegliere, e le ultime mandate */

@Composable
private fun ApriPannello(vm: Gallery) {
    val ctx = LocalContext.current
    Tasto("Apri il pannello", Modifier.fillMaxWidth(), Icons.Outlined.Link, pieno = true) {
        try { ctx.startActivity(Intent(Intent.ACTION_VIEW, android.net.Uri.parse(vm.server + "/admin/index.php?v=strumenti#app"))) } catch (_: ActivityNotFoundException) { vm.avvisi.trySend("Nessun browser sul telefono") }
    }
}

@Composable
private fun Foglio(vm: Gallery) {
    val t = LocalTema.current; val ctx = LocalContext.current
    val voci by Coda.voci.collectAsStateWithLifecycle()
    val scegli = rememberLauncherForActivityResult(ActivityResultContracts.PickMultipleVisualMedia(Gallery.TETTO)) { if (it.isNotEmpty()) vm.arrivate(it) }
    var scatto by rememberSaveable { mutableStateOf("") }
    val fotocamera = rememberLauncherForActivityResult(ActivityResultContracts.TakePicture()) { ok ->
        val f = File(File(ctx.cacheDir, "scatti"), scatto)
        if (ok && scatto.isNotEmpty() && f.length() > 0) vm.scattata(f) else f.delete()
    }
    val scatta: () -> Unit = {
        val d = File(ctx.cacheDir, "scatti").apply { mkdirs() }
        scatto = "scatto-${System.currentTimeMillis()}.jpg"
        try { fotocamera.launch(FileProvider.getUriForFile(ctx, "${ctx.packageName}.file", File(d, scatto))) }
        catch (_: ActivityNotFoundException) { vm.avvisi.trySend("Nessuna app per la fotocamera") }
    }
    val prendi = { scegli.launch(PickVisualMediaRequest(ActivityResultContracts.PickVisualMedia.ImageOnly)) }
    LaunchedEffect(vm.scorciatoia) {
        val cosa = vm.scorciatoia
        if (cosa == Gallery.SCATTA || cosa == Gallery.SCEGLI) { vm.scorciatoia = ""; if (cosa == Gallery.SCATTA) scatta() else prendi() }
    }
    var saltata by remember { mutableStateOf(Preferenze.saltata(ctx)) }
    var scollega by remember { mutableStateOf(false) }
    val lotti = voci.groupBy { it.lotto }.toSortedMap(reverseOrder())

    LazyColumn(Modifier.fillMaxSize(), contentPadding = PaddingValues(18.dp, 0.dp, 18.dp, 24.dp), verticalArrangement = Arrangement.spacedBy(10.dp)) {
        item(key = "testa") { Testata(try { URI(vm.server).host } catch (_: Exception) { vm.server }, vm.info?.nome?.ifEmpty { null }) }
        if (vm.rifiutato.isNotEmpty()) item(key = "rifiutato") {
            Cornice {
                Text("Collegamento scaduto", Modifier.semantics { heading() }, style = MaterialTheme.typography.titleLarge)
                Text(vm.rifiutato, Modifier.padding(vertical = 10.dp))
                ApriPannello(vm)
            }
        }
        vm.info?.takeIf { it.appNuova(BuildConfig.VERSION_NAME) && it.app != saltata }?.let { i ->
            item(key = "nuova") {
                Cornice {
                    Text("È uscita la versione ${i.app} dell'app", Modifier.semantics { heading() }, style = MaterialTheme.typography.titleMedium)
                    Text("Si installa sopra questa: collegamento ed elenco restano.", Modifier.padding(vertical = 6.dp))
                    Row(verticalAlignment = Alignment.CenterVertically) {
                        Tasto("Vai a scaricarla", icona = Icons.Outlined.FileDownload) { try { ctx.startActivity(Intent(Intent.ACTION_VIEW, android.net.Uri.parse(i.appDove))) } catch (_: ActivityNotFoundException) { vm.avvisi.trySend("Nessun browser sul telefono") } }
                        TextButton({ Preferenze.saltata(ctx, i.app); saltata = i.app }) { Text("Non ora") }
                    }
                }
            }
        }
        item(key = "tasti") {
            Row(Modifier.padding(top = 8.dp), Arrangement.spacedBy(10.dp)) {
                Tasto("Scegli foto", Modifier.weight(1f), Icons.Outlined.PhotoLibrary, pieno = true, azione = prendi)
                Tasto("Scatta", Modifier.weight(1f), Icons.Outlined.PhotoCamera, azione = scatta)
            }
        }
        if (voci.isEmpty()) item(key = "vuoto") {
            Cornice {
                Text("Ancora niente qui", style = MaterialTheme.typography.titleMedium)
                Text("Scegli le foto da qui, oppure usa «Condividi» in un'altra app e tocca Gallery. Il caricamento prosegue anche ad app chiusa e, se cade la rete, riprende da solo.", Modifier.padding(top = 6.dp))
            }
        }
        val male = voci.count { it.stato == Stato.ERRORE }
        if (male > 1) item(key = "riprova") { Tasto("Riprova le $male non riuscite", Modifier.fillMaxWidth(), Icons.Outlined.Refresh) { vm.riprova() } }
        lotti.forEach { (lotto, sue) ->
            item(key = lotto) {
                val link = sue.filter { it.url.isNotEmpty() && !it.privata }.joinToString("\n") { it.url }
                Row(Modifier.fillMaxWidth().padding(top = 8.dp).heightIn(min = 40.dp), verticalAlignment = Alignment.CenterVertically) {
                    Text(quando(lotto) + " · " + quante(sue.size, "una foto", "# foto"), Modifier.weight(1f).semantics { heading() }, color = t.tenue, style = MaterialTheme.typography.labelMedium)
                    if (link.contains('\n')) {
                        Icona(Icons.Outlined.ContentCopy, "Copia tutti i link") { copia(ctx, link) }
                        Icona(Icons.Outlined.Share, "Condividi tutti i link") { ctx.startActivity(condividi(link)) }
                    }
                }
            }
            items(sue, key = { it.id }) { RigaVoce(vm, it) }
        }
        item(key = "piede") {
            Column(Modifier.fillMaxWidth().padding(top = 18.dp)) {
                HorizontalDivider(color = t.bordo)
                Text("App ${BuildConfig.VERSION_NAME}" + (vm.info?.let { " · Gallery ${it.versione}" } ?: ""), Modifier.padding(top = 10.dp), color = t.tenue, style = MaterialTheme.typography.labelSmall)
                if (vm.rifiutato.isEmpty()) vm.info?.let { Text("Permessi: " + it.permessi.joinToString(", ") { p -> PERMESSI[p] ?: p }, color = t.tenue, style = MaterialTheme.typography.labelSmall) }
                Row {
                    if (voci.any { it.stato == Stato.FATTA }) TextButton({ Coda.togliFatte(ctx) }) { Text("Pulisci l'elenco") }
                    TextButton({ scollega = true }) { Text("Scollega il telefono") }
                }
            }
        }
    }
    if (scollega) AlertDialog({ scollega = false }, title = { Text("Scollegare il telefono?", style = MaterialTheme.typography.titleLarge) },
        text = {
            val n = voci.count { it.stato != Stato.FATTA }
            Text("L'app dimentica token ed elenco. Le foto già caricate restano in Gallery." +
                (if (n > 0) " " + quante(n, "Una foto non ancora caricata si perde dalla coda.", "# foto non ancora caricate si perdono dalla coda.") else "") +
                " Per annullare anche il token, revocalo dal pannello.")
        },
        confirmButton = { Tasto("Scollega") { scollega = false; vm.scollega() } },
        dismissButton = { TextButton({ scollega = false }) { Text("Annulla") } })
}

@Composable
private fun RigaVoce(vm: Gallery, v: Voce) {
    val t = LocalTema.current; val ctx = LocalContext.current
    Cornice {
        Row(verticalAlignment = Alignment.CenterVertically) {
            Provino(v.id, 64)
            Spacer(Modifier.width(12.dp))
            Column(Modifier.weight(1f)) {
                Text(v.titolo.ifEmpty { "Senza titolo" }, style = MaterialTheme.typography.titleSmall, maxLines = 1, overflow = TextOverflow.Ellipsis)
                if (v.album.isNotEmpty()) Text(v.album, color = t.tenue, style = MaterialTheme.typography.labelSmall, maxLines = 1, overflow = TextOverflow.Ellipsis)
                val (testo, colore) = when (v.stato) {
                    Stato.ATTESA -> (if (v.messaggio.isEmpty()) "in attesa" else "riprovo da solo · ${v.messaggio}") to t.tenue
                    Stato.INVIO -> "carico…" to t.accento
                    Stato.ERRORE -> v.messaggio to t.matita
                    Stato.FATTA -> listOfNotNull(if (v.doppione) "c'era già" else "caricata", if (v.privata) "privata" else null, if (v.senzaPosizione) "posizione tolta" else null).joinToString(" · ") to t.tenue
                }
                Text(testo, color = colore, style = MaterialTheme.typography.labelSmall)
            }
            when {
                v.stato == Stato.FATTA && v.privata -> Icon(Icons.Outlined.Lock, "Privata", Modifier.padding(12.dp), t.tenue)
                v.stato == Stato.FATTA && v.url.isNotEmpty() -> {
                    Icona(Icons.Outlined.ContentCopy, "Copia il link") { copia(ctx, v.url) }
                    Icona(Icons.Outlined.Share, "Condividi il link") { ctx.startActivity(condividi(v.url)) }
                }
                v.stato == Stato.ERRORE -> {
                    Icona(Icons.Outlined.Refresh, "Riprova") { vm.riprova(v) }
                    Icona(Icons.Outlined.Close, "Togli dall'elenco") { Coda.togli(ctx, v.id) }
                }
                v.stato == Stato.ATTESA -> Icona(Icons.Outlined.Close, "Non caricarla") { Coda.togli(ctx, v.id) }
            }
        }
        if (v.stato == Stato.INVIO) {
            val a by Coda.avanzamento.collectAsStateWithLifecycle()
            if (a in .01f..<1f) LinearProgressIndicator({ a }, Modifier.fillMaxWidth().padding(top = 10.dp)) else LinearProgressIndicator(Modifier.fillMaxWidth().padding(top = 10.dp))
        }
    }
}
