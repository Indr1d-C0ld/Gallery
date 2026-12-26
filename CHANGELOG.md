# Changelog

Dalla 1.0.0 le versioni hanno un numero, `X.Y.Z`: cambia **X** quando per
aggiornare bisogna fare qualcosa a mano, **Y** quando arrivano novità, **Z**
quando ci sono solo correzioni. Prima le voci portavano la data.

## 1.4.0 — 2026-12-26 — Rifiniture dell'app

**Novità.** L'app per Android (1.2.0), prima di mandare una foto, la ritaglia e ne
copre le parti che non si devono leggere: il file si riscrive, sotto il nero non
resta nulla. Senza rete l'archivio si consulta lo stesso, da una copia
dell'elenco e dalle immagini già viste. Tenendo premuta l'icona si scatta, si
scelgono foto o si cerca. Sul tablet la scheda sta di fianco alla griglia.

**Avviso di versione.** L'app dice quando ne è uscita una più nuova. Lo chiede
alla tua Gallery, a nessun altro.

**API.** `images.php?what=info` porta anche `android`: ultima versione dell'app e
dove si scarica.

**Da fare all'aggiornamento.** Nulla.

**Banco.** 676 prove, 675 sull'archivio di esempio.

## 1.3.0 — 2026-12-26 — L'archivio sul telefono

**Novità.** L'app per Android (1.1.0) sfoglia l'archivio: griglia, ricerca,
album ed etichette, private e cestino, immagine a schermo intero. Cambia titolo,
descrizione, album, etichette e stato di privata, anche su più immagini insieme;
sposta nel cestino e ripristina; crea e revoca i link a scadenza.

**API.** `image.php?c=CODICE&file=1` consegna l'immagine (con `thumb=1` o
`w=LARGHEZZA` quella ridotta) con gli stessi permessi del dettaglio, quindi anche
le private. Non conta come immagine in uso. Il campo `version` cambia quando il
file viene sostituito.

**Correzioni.** L'elenco ha un ordine certo anche fra immagini con la stessa data:
sfogliando le pagine nessuna si salta o si ripete.

**Da fare all'aggiornamento.** Nulla.

**Banco.** 674 prove, 673 sull'archivio di esempio.

## 1.2.0 — 2026-12-25 — App per Android

**Novità.** Un'app nativa per Android (`app-android/`): le foto condivise da
un'altra app, scelte o scattate finiscono in Gallery, e il link è pronto da
incollare. HEIC e AVIF si convertono sul telefono. L'invio prosegue in
sottofondo e riprende quando torna la rete.

**Collegarla.** Nel pannello, Strumenti, «Collega questo telefono»: un token
solo suo, che si revoca da lì. La password non passa dal telefono.

**API.** `images.php?what=info`: nome e permessi del token, limiti dei file,
album ed etichette. Il nome di un album tutto privato lo vede solo chi ha il
permesso «private».

**Da fare all'aggiornamento.** Nulla.

**Banco.** 667 prove, 666 sull'archivio di esempio. Le immagini private di un
archivio vero ora devono risultare non servite in pubblico.

## 1.1.0 — 2026-12-25 — Accesso con passkey

**Novità.** Si può entrare con l'impronta, il volto o il PIN del dispositivo,
accanto alla password. Nel pannello, la nuova vista Accessi aggiunge e toglie le
passkey, mostra le sessioni aperte (30 giorni, si chiudono una per una o tutte) e
un registro di 180 giorni. Con almeno una passkey, al posto della finestra del
browser compare una pagina d'ingresso con i due modi di entrare.

**Come funziona.** La porta resta di Apache, che accetta la password oppure una
sessione aperta da una passkey; scadenza e revoca le ricontrolla l'app. Per
aggiungere una passkey serve la password: una sessione rubata non basta. Nessuna
libreria: la firma la verifica `openssl`.

**Sicurezza.** `current_user()` si fida solo del nome che Apache ha verificato
(`REMOTE_USER`), non più di quello mandato dal browser.

**Da fare all'aggiornamento.** Nulla per continuare con la sola password. Per
usare le passkey: rifare `config.php` da `config.sample.php` e rilanciare
`sudo bash apply_root_tasks.sh --yes --host tuo-dominio.tld`. Per tornare
indietro basta rimettere la conf di Apache salvata dallo script.

**Schema.** v9: `passkeys`, `access_sessions`, `access_log`.

**Banco.** 662 prove, 661 sull'archivio di esempio.

## 1.0.0 — 2026-12-25 — Prima versione numerata

Raccoglie tutto ciò che c'è nelle voci qui sotto.

**Novità.** Il numero di versione si vede in fondo al pannello e nel Cruscotto,
non sulle pagine aperte a tutti. `live_check.sh` lo riporta.

**Da fare all'aggiornamento.** Nulla.

**Banco.** 611 prove, 610 sull'archivio di esempio.

## 2026-12-25 (16) — Percorso configurabile

**Novità.** Gallery non è più legata a `/var/www/html/gallery` e a `/gallery/`:
la cartella è quella in cui si clona il repo, l'indirizzo si sceglie con
`BASE_PATH` in `secret.php`, anche `'/'` per un dominio intero.
`apply_root_tasks.sh` genera la conf di Apache di conseguenza (`--print-conf` la
mostra soltanto). `.htaccess` non contiene più il percorso.

**Prove.** `bench/run.sh --path` ripete tutto il banco a un altro indirizzo; su
GitHub girano tre posizioni. `live_check.sh` legge il percorso dall'app.

**Da fare all'aggiornamento.** Nulla per chi resta su `/gallery`: anche il
`config.php` precedente continua a funzionare e la conf di Apache non cambia.

**Banco.** 608 prove, 607 sull'archivio di esempio.

## 2026-12-25 (15) — README in inglese e schermate

**README.** Nuova versione in inglese (`README.en.md`) e schermate in entrambe,
prese da un archivio di prova. In cima c'è come provare Gallery senza
installarla.

**Correzione.** Le istruzioni di installazione non dicevano che la cartella deve
essere `/var/www/html/gallery`, che la password va creata durante
`apply_root_tasks.sh` e quali cartelle devono essere scrivibili dal server web.

**Da fare all'aggiornamento.** Nulla: il codice non cambia.

## 2026-12-25 (14) — Prove automatiche su GitHub

**Prove.** A ogni push su `main` e a ogni pull request GitHub controlla la
sintassi e lancia tutto il banco, in Debian 13. Il banco non ha più bisogno di
un'installazione: `bench/run.sh --sample` prepara un archivio di esempio
(`bench/sample.php`) e alla fine lo cancella.

**Correzione.** Negli album con password circa un accesso su dieci non riusciva:
la password giusta veniva accettata, ma la pagina la chiedeva di nuovo. La
scadenza scritta nel cookie si leggeva male quando la firma cominciava come un
esponente (`3e5…`). L'errore chiudeva a chi aveva diritto, non apriva ad altri.

**Da fare all'aggiornamento.** Nulla: nessuna migrazione, nessuna riga nel
crontab, la conf di Apache non cambia.

**Banco.** 603 prove, 602 sull'archivio di esempio.

## 2026-12-25 (13) — Dove sono citate le immagini

**Ricerca nei testi.** `find_refs.php`, dal crontab, legge i testi di un sito
(Markdown di Hugo o HTML) e segna quali pagine contengono ogni immagine, anche
se nessuno le ha aperte di recente.

**Nel pannello.** La scheda elenca le pagine, un filtro raccoglie le immagini
citate, e l'avviso prima di cestinare, eliminare o rendere privata vale anche per
loro. Il cestino non le elimina da solo. Il Cruscotto mostra quelle citate ma
mancanti, nel cestino o private.

**API.** `image.php` restituisce `cited_in`; il 409 «immagine in uso» vale anche
per le citazioni.

**Da fare all'aggiornamento.** Una riga nel crontab (all'inizio di
`find_refs.php`). Nessuna migrazione, la conf di Apache non cambia.

**Banco.** 602 prove.

## 2026-12-25 (12) — Integrità degli originali

**Controllo.** `check_files.php`, ogni notte dal crontab, ricalcola le impronte
degli originali (cestino e versioni precedenti compresi) e controlla il
database. I file mancanti o alterati si vedono in tutto il pannello e, in
dettaglio, nel Cruscotto; così anche i file che non appartengono a nessuna
immagine.

**Recupero.** `--from CARTELLA` cerca i file rovinati in una copia di sicurezza
e accetta solo quelli identici all'originale; `--restore` li rimette al loro
posto. Da root, in `uploads/` lavora con l'utente del server web.

**Correzione.** Un token revocato mostra la data della revoca, non più «scade
fra 90 giorni».

**Da fare all'aggiornamento.** Una riga nel crontab (all'inizio di
`check_files.php`). Nessuna migrazione, la conf di Apache non cambia.

**Banco.** 582 prove.

## 2026-12-25 (11) — Token dell'API con permessi

**Token.** Nel pannello, Strumenti: un token per ogni programma, con nome,
permessi (caricare, leggere, modificare, condividere, private), scadenza
facoltativa, ultimo uso e revoca. Nel database resta solo l'impronta.
`API_TOKEN` in `secret.php` vale come prima; ora se ne vede l'ultimo uso e si
può togliere quando non serve più.

**ShareX e Flameshot.** Ogni file scaricato ha un token suo, che può solo
caricare, invece di quello principale. Quelli già scaricati continuano a
funzionare.

**Correzioni.**
- I tempi si arrotondano: un link da 30 giorni appena creato diceva «29 giorni».
- «1 immagine» al posto di «1 immagini».
- Il comando suggerito per aggiornare Apache comprende `--host`; senza,
  `apply_root_tasks.sh` prende il nome del sito da `secret.php`.
- `apply_root_tasks.sh` riscriveva `secret.php` se `API_TOKEN` era vuoto,
  perdendo il percorso del database e il bot: ora lascia il file com'è.

**Migrazione 8:** tabella `api_tokens`. La conf di Apache non cambia.

**Banco.** 559 prove.

## 2026-12-25 (10) — Album condivisi e pagine delle immagini

**Album condivisi.** Un link (`/a/TOKEN`) per far vedere un album a chi non ha
accesso, con scadenza, password e ZIP facoltativi. Le private restano nascoste,
salvo scelta contraria. Le immagini hanno indirizzi validi solo per quel link:
dopo la scadenza o la revoca non si aprono più.

**Pagina di un'immagine.** `/p/CODICE`, da accendere nella scheda: titolo, testo
e anteprima nelle chat e nei social (JPEG da 1200 px).

**Statistiche.** Le viste dalla pagina pubblica contano come uso.

**Da fare all'aggiornamento.** Serve la nuova `gallery.conf`: `sudo bash
apply_root_tasks.sh --yes --host DOMINIO`. **Migrazione 7:** tabella `album_links`
e colonna `images.public_page`.

**Banco.** 531 prove.

## 2026-12-25 (9) — Ritaglio e zone coperte

**Editor.** Dalla scheda si ritaglia un'immagine o se ne coprono delle zone, con
mouse, dito o tastiera; il risultato la sostituisce allo stesso link. Le zone
coperte diventano nero pieno nei pixel del file, sul server.

**Originale.** Con zone coperte si elimina subito, dopo una conferma; con il solo
ritaglio resta 30 giorni. Si può scegliere diversamente.

**Formati.** PNG e WebP senza perdita restano tali, il profilo colore RGB si
conserva, le GIF ferme diventano PNG, le animate si rifiutano.

**Banco.** 473 prove. Nessuna migrazione.

## 2026-12-25 (8) — Pannello a griglia con scheda laterale, sostituzione a link invariato

**Foglio di lavoro.** La tabella diventa una griglia; ogni immagine si apre in
una scheda laterale (a tutto schermo sul telefono) con un indirizzo suo,
`?scheda=CODICE`. Salvataggio, azioni multiple, link a scadenza, cestino e
rigenerazione della miniatura non ricaricano più la pagina. «Annulla» dopo
«Cestina». Senza JavaScript tutto continua a funzionare con i moduli normali.

**Testi alternativi.** Filtro «senza alt» con il conteggio e «Salva e
successiva» (Ctrl+Invio).

**Sostituzione.** Un nuovo file al posto di quello attuale, con lo stesso link.
La versione precedente si conserva per 30 giorni e si può rimettere o eliminare
subito. **Migrazione 6:** tabella `image_previous`.

**Cache.** `/i/CODICE` senza versione vale un giorno invece di un anno, poi il
browser chiede conferma (304). Un anno solo con la `?v=` attuale.

**Banco.** 439 prove.

## 2026-12-24 (7) — Correzioni: dati nascosti, statistiche, ricerca, miniature, tastiera e telefono

**Dati nascosti.** La posizione poteva restare nelle foto in movimento, nelle
immagini in coda al file e nei campi IPTC, e l'EXIF conservava autore e numero
di serie. Ora si tengono solo pixel, profilo colore, orientamento e animazione,
senza ricomprimere. La risposta dell'upload ha il nuovo campo
`metadata_removed`. I doppioni si riconoscono anche dal file com'era prima
della pulizia.

**Statistiche.** Il cruscotto contava come viste anche i 404: ora le richieste
a immagini mancanti sono a parte.

**Album e ricerca.** I nomi degli album conservano gli accenti («Città»
diventava «Citt»). La ricerca trova le parole dall'inizio, cerca anche nelle
etichette, accetta le frasi fra virgolette e ordina per data.

**Miniature.** In WebP, con `srcset`: niente più miniature ingrandite e
sfocate. Una versione ridotta più pesante dell'originale non viene più servita.

**Pannello.** «Salva» e «Rigenera thumb» tornano alla riga dell'immagine e
confermano l'esito.

**Accessibilità e telefono.** Griglia e lightbox usabili da tastiera, contrasto
dei testi secondari e del rosso corretto nel tema chiaro. Sul telefono il
riquadro di caricamento parte chiuso e la prima immagine si vede subito.

**Dopo l'aggiornamento.** `php regen_thumbs.php --all`, come utente web,
converte le miniature esistenti; senza, restano valide nel vecchio formato.

## 2026-10-09 (6) — Collegarla al resto del server: API completa, private, link a scadenza, screenshot, Telegram

**Migrazione 5.** `images.private`, tabelle `shares`, `telegram_users`,
`settings`.

**API completa.** Il token si manda solo nell'intestazione `X-Api-Token`:
`?token=` non è più accettato. `api/images.php` serve elenco e ricerca;
`api/image.php` dettaglio (uso, link), `update`, `trash`/DELETE, `restore`,
`share`, `unshare`. Cestinare o rendere privata un'immagine in uso risponde
409 (`force=1` per farlo comunque). La nuova `gallery.conf` toglie la Basic
Auth ai soli quattro script di `api/`: ognuno verifica il suo token.

**Immagini private e link a scadenza.** Un'immagine privata risponde 404 su
`/i/` e `/t/`; il pannello la mostra tramite `view.php`, dietro login. I link
`/i/TOKEN` valgono anche per le private, durano da 60 secondi a 90 giorni e
si revocano; scaduti rispondono 410. La cache non va mai oltre la scadenza.
Nuova vista «Link» nel pannello.

**Screenshot dal desktop.** Il pannello (Strumenti) offre una
configurazione ShareX (`.sxcu`) e uno script per Flameshot, con il token già
dentro: cattura, carica, link negli appunti.

**Bot Telegram.** Webhook (`api/telegram.php`), senza demone: una foto
mandata al bot finisce nell'album «Telegram» e torna come link, con la
posizione GPS tolta e i doppioni riconosciuti. Ci si collega con un codice
monouso generato nel pannello; il segreto del webhook è un HMAC del token.

**Un solo ingresso.** `_ingest.php` (upload e bot) e `send_image()`
(`i.php`, `view.php`, link a scadenza).

## 2026-10-09 (5) — Sapere dove sono usate: statistiche dai log, avviso prima di eliminare, cruscotto

**Statistiche d'uso.** `stats_update.php`, ogni notte da cron con un utente
che legge i log di Apache, conta le richieste di ogni immagine per giorno e
provenienza. Le provenienze sono: pagine web (indirizzo senza sessioni,
token, email, `utm_*`), senza provenienza, anteprime e servizi (Telegram,
WhatsApp, Gmail, lettori RSS…), galleria/proprietario autenticato, bot.

Le scrive in `stats/stats.db`, che il pannello legge in sola lettura: nessuna
scrittura nel percorso pubblico delle immagini, nessun IP conservato.

Per ogni giorno vince il conteggio più completo, quindi la rotazione dei log
non accorcia lo storico. Lo script è idempotente, riconosce lo stesso log con
due nomi, salta i log illeggibili e ricostruisce un file rovinato.

**Avviso prima di eliminare.** Ogni immagine mostra le viste degli ultimi
30 giorni, con un filtro «in uso / mai viste». Cestinare un'immagine in uso,
o eliminare definitivamente un'immagine del cestino ancora richiesta, chiede
conferma con il numero di viste e le provenienze. L'avviso c'è anche lato
server, quindi funziona pure senza JavaScript. L'eliminazione automatica
dopo 30 giorni salta le immagini ancora richieste.

**Cruscotto.** Spazio occupato e per album, caricamenti per mese, immagini
più viste, viste al giorno, provenienze, richieste a immagini che non ci sono
più. Barre in CSS, senza librerie.

**Ora locale.** Se `php.ini` non imposta `date.timezone`, `config.php` usa
il fuso del sistema: i giorni coincidono con quelli dei log di Apache.

## 2026-10-08 (4) — Organizzare senza fatica: album, etichette, azioni multiple, cestino

**Migrazione 4.** Tabelle `albums` (descrizione, copertina, posizione),
`tags`/`image_tags`, `short_aliases` e colonna `images.deleted_at`. L'album
resta `images.folder`, quindi link e snippet non cambiano. Le copie create
con il vecchio "Copia" (righe duplicate sullo stesso file) vengono fuse nella
più vecchia: l'album della copia diventa un'etichetta, il suo codice un alias
che continua a servire l'immagine.

**Album.** Rinomina e unione in un'azione, descrizione mostrata in galleria,
copertina, ordine delle linguette, panoramica con le copertine.

**Etichette.** Molte per immagine, filtro `?tag=`, ricerca `tag:nome`;
rinomina, unione ed eliminazione dal pannello. Sostituiscono "Copia".

**Azioni su più immagini.** Selezione nel foglio di lavoro: sposta, aggiungi
o togli un'etichetta, sposta nel cestino.

**Cestino.** Eliminare (anche con il link dell'API) sposta nel cestino per 30
giorni: indirizzi pubblici a 404, file conservati, ripristino con un clic;
poi eliminazione definitiva all'apertura del pannello. Ricaricare
un'immagine cestinata la ripristina con i suoi indirizzi.

**Ricerca unica** in `_archive.php` al posto delle due copie di galleria e
pannello.

## 2026-10-08 (3) — Immagini corrette e più leggere: GPS, orientamento, versioni ridotte

**Posizione GPS tolta al caricamento.** Gli originali sono pubblici per
l'hotlink: una foto da telefono rivelerebbe dove è stata scattata. I dati di
posizione vengono tolti dal file temporaneo prima del salvataggio, **sul
posto**: IFD GPS dell'EXIF svuotato (JPEG, PNG `eXIf`, WebP `EXIF`), tag GPS
dell'XMP sostituiti da spazi (anche `drone-dji:Gps…`), chunk testuali PNG con
posizione rimossi. Stessi pixel, stessa compressione, orientamento intatto.
Solo per forme sconosciute l'immagine viene risalvata senza metadati; se non
basta, il caricamento è rifiutato. JSON: `location_removed`.

**Orientamento EXIF.** Miniature e versioni ridotte applicano l'orientamento
(GD lo ignorava: le foto verticali da telefono uscivano coricate); larghezza
e altezza registrate sono quelle mostrate dal browser.

**Versioni ridotte: `/i/CODICE?w=640`.** WebP a larghezze fisse
(`$DERIVED_WIDTHS` in config), generata alla prima richiesta e poi servita dal
disco; mai più larga dell'originale, GIF esclusi, trasparenza conservata. Un
solo lavoro GD alla volta (lock), per non esaurire la memoria con un
endpoint pubblico. Lo snippet HTML usa `srcset`/`sizes`.

**Miniature versionate e cache.** Negli snippet la miniatura porta `?v=`:
rigenerarla cambia l'indirizzo. Originali immutabili per un anno; miniature e
versioni ridotte immutabili solo con versione, altrimenti un giorno.

**Banco.** Prove nuove su tutto quanto sopra, con file sintetici con GPS in
EXIF/XMP/PNG e foto coricate; `live_check.sh` controlla anche che nessun
originale pubblicato contenga una posizione.

## 2026-10-08 (2) — Pubblicare in pochi secondi: incolla, trascina, snippet, doppioni

**Caricamento.** Il riquadro di caricamento accetta più file insieme, uno
screenshot incollato (Ctrl+V in qualunque punto della pagina) e le immagini
trascinate nella finestra. Un file alla volta, con barra di avanzamento; alla
fine i link di tutto il gruppo vanno negli appunti, uno per riga, nel formato
scelto. File non supportati o troppo grandi vengono scartati prima dell'invio.
Senza JavaScript resta il form classico. `upload.php` risponde in JSON (anche
per gli errori) quando la richiesta porta `Accept: application/json`.

**Snippet.** Nove formati definiti in un solo punto (JavaScript del tema):
URL, Markdown link/immagine/miniatura, BBCode e BBCode con miniatura, HTML con
`width`/`height`, Hugo `figure`, URL della miniatura. L'ultimo formato usato
resta salvato nel browser e vale in galleria, nel pannello e nel caricatore.
Copia con la Clipboard API e, se il browser la nega, con il metodo classico.

**Doppioni.** Migrazione 3: colonna `sha256` con l'impronta di ogni originale
(calcolata anche per le immagini già presenti). Caricando un'immagine identica
a una in archivio si riceve il link esistente, senza un secondo file; fra più
righe sullo stesso file vince quella dello stesso album. Anche l'API lo
segnala, con `"duplicate": true`.

**Ricerca `id:`.** Non trovava mai nulla: interrogava una colonna che l'indice
FTS non indicizza. Ora cerca nel nome del file, che contiene il codice.

**Banco.** Prove nuove per tutto quanto sopra; `bench/run.sh --serve` lascia
il banco acceso, già autenticato, per provare l'interfaccia nel browser.

## 2026-10-08 — Fondamenta: banco di prova, migrazioni automatiche, pipeline unica

**Banco di prova (`bench/`).** `bash bench/run.sh` copia per intero
l'installazione (codice, database, immagini, miniature) in una cartella
temporanea, la serve con `php -S` su 127.0.0.1 riproducendo le regole di
Apache da cui l'app dipende, ed esegue `bench/tests.php`: un centinaio di
prove su migrazioni, upload, miniature, API, immagini-bomba, CSRF,
autenticazione, parametri ostili, copia/elimina, permessi simulati e
concorrenza. Il banco ha un `secret.php` proprio (il DB reale non viene mai
aperto in scrittura), confronta l'impronta dei dati reali prima e dopo e si
cancella alla fine. `bash bench/live_check.sh [--write-test]` controlla invece
l'installazione vera senza sudo: permessi calcolati per l'utente del server
web, risposte HTTP senza credenziali, versione dello schema; con
`--write-test` fa eseguire al server web una scrittura reale (rigenera una
miniatura e poi rimette l'originale).

**Migrazioni automatiche (`_migrations.php`).** Con il database in una
cartella scrivibile solo dal server web, `php migrate.php` lanciato dal
proprio utente non può più modificarlo. Ora le migrazioni le applica l'app
alla prima richiesta: tabella `schema_version`, lock di scrittura di SQLite
(`BEGIN IMMEDIATE`) con rilettura della versione sotto il lock, tutte le
migrazioni mancanti in un'unica transazione. `php migrate.php --status`
mostra lo stato in sola lettura.

**Indice di ricerca incompleto: corretto.** Il "backfill" di
`fts5_setup.sql` non inseriva nulla: con `content='images'` anche
`SELECT rowid FROM images_fts` legge dalla tabella `images`, quindi le
immagini caricate prima della creazione dell'indice non vi entravano mai e la
ricerca non le trovava. La migrazione 2 ricostruisce l'indice con
`'rebuild'`.

**Una sola pipeline delle miniature (`_images.php`).** Il codice delle
miniature esisteva in quattro copie già divergenti: `regen_thumbs.php`
calcolava le misure senza il minimo di 1 pixel e su un'immagine molto
allungata andava in errore fatale. Ora c'è un'unica `make_thumb()`, con
controllo dei pixel prima di decodificare, scrittura atomica (file
temporaneo + rename) e nessuna eccezione verso il chiamante.

**Primo avvio concorrente.** `PRAGMA journal_mode = WAL` veniva eseguito a
ogni connessione e prima di `busy_timeout`: su un database nuovo o appena
ripristinato, due richieste contemporanee potevano bloccarsi a vicenda e
ricevere subito `database is locked`. Ora la modalità si imposta solo se
manca, con qualche nuovo tentativo.

## 2026-09-15 (4) — Database fuori dal docroot

La cartella dell'applicazione non deve essere scrivibile dall'utente del
server web: altrimenti qualunque falla che permetta di scrivere un file si
trasforma in una webshell stabile accanto al codice. L'unico ostacolo era il
database, che risiedeva lì dentro.

`config.php` già supportava `DB_PATH` da `secret.php`: ora la scelta è
documentata in `secret.sample.php` con la procedura completa.

> **Attenzione, requisito non ovvio.** SQLite in modalità WAL — attiva per
> impostazione predefinita in `config.php` — deve poter creare
> `gallery.db-wal` e `gallery.db-shm` **nella cartella che contiene il
> database**. Non basta che il file `.db` sia scrivibile: rendendo la cartella
> di sola lettura per il server web si ottiene
> `attempt to write a readonly database` su ogni richiesta, comprese le
> letture. La cartella indicata in `DB_PATH` va quindi assegnata all'utente
> del server web, mentre quella del codice può restare in sola lettura.

Assetto consigliato:

| Percorso | Proprietario | Modo |
|---|---|---|
| cartella dell'applicazione | utente umano : gruppo del server web | `750` |
| `uploads/`, `thumbs/` | server web | `775` |
| cartella di `DB_PATH` | server web | `750` |
| `secret.php` | utente umano : gruppo del server web | `640` |

L'ultima riga merita attenzione: se una modifica a `secret.php` ne cambia il
gruppo, il server web smette di leggerlo e l'applicazione va in errore senza
che il motivo sia evidente.

## 2026-09-15 (3) — Rifiniture dall'audit

**Cartelle nascoste.** `<FilesMatch "^\.">` confronta solo il nome del file,
quindi un file dal nome normale dentro una cartella nascosta gli sfuggiva.
Aggiunta una regola sul percorso in `.htaccess`:
`RedirectMatch 404 ^/gallery/(.*/)?\.(?!well-known/)`, con eccezione per ACME.
Nota: Apache valuta l'autenticazione prima delle riscritture, quindi la regola
protegge le richieste autenticate — le altre sono già fermate dal cancello.

**File orfano su inserimento fallito.** `move_uploaded_file()` precede
l'INSERT: se l'inserimento falliva (disco pieno, database bloccato, collisione
di short-code) il file restava su disco senza riga corrispondente, invisibile
dall'interfaccia ma perenne. L'INSERT è ora in `try/catch`; in caso di errore
il file e l'eventuale miniatura vengono rimossi, l'errore finisce in
`error_log` e si risponde 500.

**`theme_foot()` non stampa più HTML grezzo.** La funzione riceveva il
paginatore già marcato dai chiamanti. Ora accetta dati strutturati
(`['page','pages','prev','next','label']`) e costruisce la marcatura
internamente applicando `htmlspecialchars` a ogni valore.

**Numero di pagina limitato a quelle esistenti.** Nuovo
`page_offset(&$page, $total, $per)` in `config.php`: `?p=99999999` mostra
l'ultima pagina reale invece di produrre un `OFFSET` enorme che fa scorrere
l'intera tabella per restituire zero righe.

**Doppio escape rimosso.** `theme_head()` applicava `htmlspecialchars` a
valori che i chiamanti avevano già filtrato. L'unico punto responsabile è ora
la funzione del tema.

**`X-Powered-By` rimosso** via `.htaccess` (`Header always unset`). Il banner
`Server:` richiede `ServerTokens Prod` nella configurazione del server.

**`$_SERVER['PHP_SELF']` eliminato** da `admin/index.php` — è influenzabile dal
client tramite `PATH_INFO`. Sostituito da un percorso relativo fisso nel
redirect dopo POST e nel collegamento «Reset».

## 2026-09-15 (2) — Ingressi robusti contro parametri di tipo inatteso

Un parametro passato come array — `?q[]=a` invece di `?q=a` — faceva arrivare
un array a `trim()`, con `TypeError` non gestito e risposta 500. Non era
sfruttabile per ottenere dati (nessuna informazione trapela con
`display_errors` disattivato) ma era un crash raggiungibile che sporcava i log.

Tre aiutanti in `config.php` garantiscono ora il tipo atteso a monte:

| Funzione | Garanzia |
|---|---|
| `get_str($k)` / `post_str($k)` | sempre `string`; array, bool, `null` → valore di default |
| `get_int($k, $def, $min, $max)` | sempre `int`, già limitato all'intervallo |

Applicati a `index.php`, `admin/index.php` (tutte le azioni POST comprese),
`delete.php`, `i.php`, `upload.php`, `api/upload.php`. L'unico accesso diretto
rimasto è un `isset($_GET['f'])`, che non converte tipi.

Verificato: `?q[]=` `?f[]=` `?p[]=` `?ok[]=` e loro combinazioni rispondono
200; `delete.php?c[]=&k[]=` risponde 400 invece di 403 con warning;
`i.php?c[]=` risponde 404 pulito. Zero warning nel log. Regressione superata su
ricerca FTS, token `folder:`, paginazione, upload con e senza metadati (i
`NULL` restano `NULL`), tutte le azioni di amministrazione, e CSRF che respinge
anche `csrf[]=x` con 419.

`get_int('p', 1, 1, 100000)` limita anche il numero di pagina: mitiga in parte
il rilievo sull'offset senza tetto, senza chiuderlo — manca il vincolo
all'ultima pagina realmente esistente.

## 2026-09-15 — Audit: due difetti critici corretti

Revisione avversariale integrale del codice: 13 rilievi complessivi, i due
critici corretti e verificati.

### Perdita di dati su copia + elimina

L'azione «Copia» duplica la riga nel database ma **non** il file su disco: più
short-code finiscono per puntare allo stesso `filename`. L'eliminazione faceva
`unlink()` senza verificare se altre righe referenziassero ancora quel file,
quindi cancellare una copia distruggeva anche l'originale — riga ancora in
elenco, immagine 404, file perduto in modo irreversibile.

Nuova funzione `delete_image()` in `config.php`: cancella la riga, poi rimuove
i file solo quando nessun'altra riga li referenzia. Chiamata sia da
`admin/index.php` sia da `delete.php`, che prima contenevano due copie
divergenti della stessa logica.

### Immagine-bomba: esaurimento memoria dell'intera macchina

L'upload limitava la dimensione del file (20 MB) ma non le dimensioni in pixel,
e `imagecreatefromstring()` decodificava prima di qualunque verifica. Un PNG di
poche centinaia di KB che dichiara decine di migliaia di pixel per lato viene
espanso da GD fino a saturare la RAM: su un server condiviso l'OOM killer non
si porta via solo questa applicazione.

Nuovo controllo `$MAX_PIXELS` (40 megapixel di default) in `upload.php`: la
verifica usa `getimagesize()`, che legge solo l'intestazione, e avviene sul file
temporaneo — un file ostile non raggiunge mai `uploads/`.

> **Nota per chi implementa difese analoghe.** Alzare o abbassare
> `memory_limit` non risolve: libgd alloca fuori dalla contabilità di memoria di
> PHP, quindi il limite non la vincola. Misurato: un PNG di 107 KB che dichiara
> 30000×30000 ha portato il processo a **1754 MB di RSS** con `memory_limit`
> impostato a 256M. Il controllo sui pixel prima della decodifica non è la
> difesa preferibile, è l'unica. Il `memory_limit` impostato in `config.php`
> resta utile per le allocazioni lato PHP e il commento ne dichiara i limiti.

Verificato: eliminare una copia lascia intatto l'originale; eliminare l'ultima
riga rimuove file e miniatura senza orfani; chiave di cancellazione errata 403;
bomba palette 900 MP e bomba truecolor 625 MP entrambe respinte con 413;
immagine legittima 800×600 accettata con dimensioni corrette.

### Rilievi minori ancora aperti

Errore 500 su parametri passati come array (`?q[]=`); permessi del docroot;
`Strict-Transport-Security` assente nella configurazione di esempio; regola
sui file nascosti che non copre le cartelle nascoste; file orfano se
l'inserimento nel database fallisce dopo il salvataggio; `theme_foot()` che
stampa il parametro senza escape; numero di pagina senza tetto massimo.

## 2026-09-11 (3) — Mobile & tablet

Un unico blocco `@media (max-width:768px), (pointer:coarse)` in `_theme.php`,
solo additivo — attivo solo su schermi ≤768px o puntatori touch, il desktop a
mouse resta invariato:

- niente zoom automatico di iOS Safari sui campi di testo (font-size 16px
  solo lì dentro — sotto i 16px Safari ingrandisce la pagina al focus);
- bersagli tattili più larghi: tab, pulsanti, toggle tema, azioni admin,
  controlli del lightbox passano da ~26-30px a 34-56px di altezza;
- niente hover "appiccicato" sui provini dopo un tap;
- a 768px la griglia mostra 2 colonne, la tabella admin entra senza
  scorrimento.

Corretti anche due bug di layout non solo mobile:
`<figure>` ereditava il margine di default del browser (16px 40px) —
riduceva silenziosamente ogni provino di 80px anche su desktop; la tabella
admin non aveva un contenitore scorrevole e sotto ~640px faceva scorrere
l'intera pagina invece della sola tabella (ora in `.tbl-scroll`).

## 2026-09-11 (2) — Toggle tema chiaro/scuro

Selettore manuale nella barra di galleria e admin, con precedenza corretta
su tre livelli: preferenza salvata (`localStorage`) > `prefers-color-scheme`
del sistema > default chiaro. Applicato prima del primo paint (script inline
nell'`<head>`) per evitare il flash bianco/nero al caricamento.

## 2026-09-11 (1) — Tema scuro automatico + fix lightbox

- Variante "camera oscura" via `@media (prefers-color-scheme:dark)`: solo
  ridefinizione di token CSS (l'architettura era già tutta a variabili).
  Contrasto verificato: corpo 14:1, tab 10:1, pulsante eliminazione 5.6:1.
- **Fix lightbox**: la freccia "precedente" occupava tutta la larghezza
  dello schermo — una regola generica sui pulsanti del lightbox imponeva
  `right` anche ai controlli di navigazione, sommato al loro `left`. Ora ESC
  e le frecce si posizionano in modo indipendente; nascoste se l'album ha
  una sola immagine.

## 2026-09-10 — Hardening & tema "Contact Sheet"

**Sicurezza**
- CSRF (token di sessione, `SameSite=Strict`) su upload e azioni admin.
- `require_login()` come difesa in profondità lato PHP, oltre all'Auth
  Basic di Apache.
- API token letto da `secret.php`/env; l'endpoint si autodisabilita (503)
  finché non è impostato un token valido — niente più placeholder in chiaro.
- Allowlist esplicita per l'Host header (niente più cache/link poisoning).
- `.htaccess` che nega `.db/.sql/.md/.sh`, `secret.php`, `config.php`;
  `uploads/`/`thumbs/` non eseguono più PHP.
- Header di risposta: `nosniff`, `Referrer-Policy`, `X-Frame-Options`, CSP
  sulle pagine applicative; `Cross-Origin-Resource-Policy` sull'endpoint
  immagini per l'hotlink.
- Script di manutenzione (`init_db.php`, `regen_thumbs.php`) resi CLI-only.
- PDO: WAL, `busy_timeout`, `foreign_keys`.

**Bug corretti**
- La ricerca full-text andava sempre in errore 500: le query usavano
  l'alias di tabella con `MATCH`, non ammesso da SQLite ≥3.46 — corretto
  usando il nome reale della tabella FTS5.
- La home mostrava di default solo le immagini senza album — ora il
  default è "tutti".
- `schema.sql` non era allineato al database reale (mancava `folder`) —
  ora sincronizzato, più `migrate.php` idempotente.
- `alt` delle immagini era sempre vuoto.

**Tema "Contact Sheet"**
- Interfaccia riscritta in `_theme.php`: nessun asset o font remoto.
- Provini con bordo tipo stampa, lightbox integrato (frecce, ESC, tasti
  freccia), pulsanti "copia" per URL/thumbnail/Markdown/BBCode,
  paginazione.

## apply_root_tasks.sh

Script di provisioning idempotente: installa `gallery.conf` (con backup +
`configtest` + rollback automatico), genera l'API token, lancia
`migrate.php` come utente web, verifica via `curl` che la galleria sia
protetta e le immagini pubbliche.
