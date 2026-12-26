# Gallery

[![Prove](https://github.com/Indr1d-C0ld/Gallery/actions/workflows/prove.yml/badge.svg?branch=main)](https://github.com/Indr1d-C0ld/Gallery/actions/workflows/prove.yml)

**Italiano** · [English](README.en.md)

Image host personale in PHP puro + SQLite: upload con thumbnail automatica,
album, ricerca full-text (FTS5), snippet Markdown/BBCode pronti per i forum,
pannello di amministrazione, e un tema "provini fotografici / contact sheet"
con supporto a chiaro/scuro (automatico o a scelta manuale).

Nessun framework, nessun database server, nessuna build. Pensato per un
singolo utente, che entra con una password o con una passkey, con le sole immagini pubblicamente
raggiungibili (hotlink) per poterle incollare su forum/siti esterni. A scelta,
un album si condivide con un link e un'immagine può avere una sua pagina.

![La galleria: album, etichette, ricerca, caricamento e immagini disposte come provini](docs/img/galleria.webp)

| | |
|---|---|
| ![Il pannello: griglia di immagini con la scheda di quella scelta](docs/img/pannello.webp) | ![L'editor: una schermata ritagliata, con tre campi coperti in nero](docs/img/editor.webp) |
| **Pannello.** Il foglio di lavoro, con la scheda: quanto è vista un'immagine e quali pagine la citano. | **Editor.** Si ritaglia o si coprono delle zone, e il link resta lo stesso. |
| ![Il cruscotto: totali e immagini più viste](docs/img/cruscotto.webp) | ![Al telefono: un album condiviso, la pagina di un'immagine, una ricerca nel tema scuro](docs/img/telefono.webp) |
| **Cruscotto.** Spazio, uso e immagini più viste. | **Al telefono.** Un album condiviso, la pagina di un'immagine, una ricerca nel tema scuro. |

<sub>Le schermate vengono da un archivio di prova: immagini disegnate, dati inventati.</sub>

## Provarla senza installarla

Con PHP e i comandi elencati in [Prove](#prove), si accende sul proprio computer
una Gallery con immagini di esempio. Quando la si ferma cancella tutto:

```bash
git clone https://github.com/Indr1d-C0ld/Gallery.git
cd Gallery
bash bench/run.sh --sample --serve
```

## Componenti

| Percorso | Ruolo |
|---|---|
| `index.php` | galleria: griglia "contact sheet", album (con panoramica e copertine), etichette, ricerca, lightbox, caricamento (più file, incolla, trascina) |
| `admin/index.php` | pannello: foglio di lavoro a griglia con scheda laterale, azioni su più immagini e uso di ogni immagine, album (descrizione, copertina, ordine, rinomina/unisci, condivisione), etichette, link a scadenza, cruscotto, strumenti, accessi, cestino; avviso prima di eliminare un'immagine ancora in uso |
| `admin/tools.php` | configurazioni pronte, ognuna con un token suo: ShareX (`.sxcu`) e script per Flameshot |
| `admin/passkey.php` | aggiunge una passkey, dopo la conferma della password |
| `entra.php` / `password.php` | pagina d'ingresso con l'accesso con passkey; ingresso con la sola password |
| `upload.php` / `api/upload.php` | upload da form (sessione + CSRF) e via API (token in intestazione); dati nascosti tolti, doppioni riconosciuti |
| `api/images.php` / `api/image.php` | API JSON: elenco e ricerca; dettaglio, modifica, cestino, ripristino, link a scadenza; con `?what=info` permessi del token, limiti, album e versione dell'app; con `&file=1` il file (`thumb=1` o `w=` ridotto), private comprese se il token può |
| `api/telegram.php` | webhook del bot Telegram: una foto mandata al bot torna indietro come link |
| `i.php` | consegna immagine, miniatura (`/t/`), versioni ridotte (`?w=`) e link a scadenza (`/i/TOKEN`), con ETag/Cache-Control |
| `album.php` | album condiviso (`/a/TOKEN`): pagina, immagini, password, ZIP |
| `page.php` | pagina pubblica di un'immagine (`/p/CODICE`), con l'anteprima per chat e social |
| `view.php` | consegna dietro login, per le immagini private e quelle nel cestino |
| `delete.php` | sposta nel cestino via chiave di cancellazione (capability, non richiede login) |
| `_images.php` | pipeline unica delle immagini: miniature, versioni ridotte, orientamento EXIF, pulizia dei dati nascosti, snippet |
| `_archive.php` | album, etichette, cestino, ricerca (FTS5 o LIKE), immagini private, link a scadenza |
| `_ingest.php` | ingresso di un'immagine (upload e bot): controlli, pulizia dei dati nascosti, doppioni, salvataggio; sostituzione, ritaglio e zone coperte a link invariato |
| `_panel.php` | foglio di lavoro del pannello: tessere, scheda laterale, risposte JSON alle azioni |
| `_editor.php` | editor della scheda: ritaglio e zone coperte |
| `_public.php` | link degli album, password, ZIP, pagine pubbliche |
| `_access.php` | passkey, sessioni e registro degli accessi |
| `_api.php` / `_telegram.php` | token con permessi e JSON dell'API; bot Telegram (webhook, collegamento con codice) |
| `stats_update.php` | job notturno (cron): legge i log di accesso di Apache e aggiorna le statistiche d'uso in `stats/stats.db` |
| `check_files.php` | controllo notturno (cron): gli originali sono ancora quelli caricati? Recupera quelli rovinati da una copia di sicurezza |
| `find_refs.php` | ricerca oraria (cron): in quali testi di un sito (per esempio un blog Hugo) sono citate le immagini |
| `_stats.php` | statistiche d'uso: lettura delle righe di log, provenienze (pagine, app, servizi, bot), consultazione per il pannello |
| `_migrations.php` | migrazioni dello schema, applicate dall'app alla prima richiesta |
| `_theme.php` | tema condiviso: CSS a token (chiaro/scuro), lightbox, formati degli snippet |
| `migrate.php` | stato delle migrazioni (`--status`) e applicazione da riga di comando |
| `bench/` | banco di prova isolato (`run.sh`; `--serve` per il browser, `--sample` senza dati veri) e controllo dell'installazione (`live_check.sh`) |
| `apply_root_tasks.sh` | installa la conf Apache, genera l'API token, lancia `migrate.php`, verifica |

## Come tratta le immagini

**Dati nascosti.** Di ogni immagine caricata si tengono solo i pixel, il
profilo colore, l'orientamento e l'animazione. Tutto il resto viene tolto:
posizione GPS, autore, modello e numero di serie della fotocamera, IPTC, XMP,
commenti, miniature incorporate e ciò che segue la fine dell'immagine, come il
video delle «foto in movimento» o la mappa HDR (la foto resta, in versione
normale). La pulizia non ricomprime: i dati compressi restano identici. Solo un
file con una struttura che il programma non riconosce viene risalvato. La
risposta dell'upload lo dice: `location_removed` e `metadata_removed`.

**Miniature e versioni ridotte.** Sono in WebP. Le pagine offrono al browser più
larghezze (`srcset`), così la griglia è nitida anche sugli schermi densi. Se una
versione ridotta pesasse quanto l'originale o di più, si serve l'originale: in
`thumbs/` resta un file vuoto come segno. Le GIF non vengono mai ridotte.

**Album.** I nomi accettano lettere accentate e di qualunque alfabeto, cifre,
spazi e `_ - ' ’ . &`, fino a 64 caratteri.

**Ricerca.** Tutte le parole devono esserci, ma basta l'inizio di ognuna:

| Ricerca | Trova |
|---|---|
| `tram` | «Tramonto», in titolo, testo alternativo, album o etichette |
| `"tramonto sul mare"` | la frase esatta |
| `title:mare` · `folder:Viaggi` · `alt:molo` | solo in quel campo |
| `tag:"vacanza al sole"` | un'etichetta |
| `id:CODICE` | un'immagine precisa |

**Foglio di lavoro.** Il pannello mostra le immagini in una griglia; un clic apre
la scheda con titolo, testo alternativo, album, etichette, link, sostituzione e
cestino. Si salva senza ricaricare la pagina. Il filtro «senza alt» con «Salva e
successiva» (Ctrl+Invio) serve a scrivere i testi alternativi in fila; le frecce
salvano da sole, Esc chiude e avvisa se c'è qualcosa di non salvato. Dopo
«Cestina» c'è «Annulla». Senza JavaScript la scheda si apre dentro la pagina e
i moduli funzionano allo stesso modo.

**Sostituire un'immagine.** Dalla scheda si carica un nuovo file al posto di
quello attuale: link, titolo, testo, album, etichette e link a scadenza restano.
Il nuovo file passa per gli stessi controlli di un caricamento. La versione
precedente non è più pubblica ma si conserva per 30 giorni, una per immagine: si
può rimettere al suo posto o eliminare subito. Due limiti:

- chi ha già visto l'immagine può rivedere la vecchia dalla memoria del browser,
  di norma per un giorno (fino a un anno se l'ha vista prima
  dell'aggiornamento del 25/12/2026);
- se le misure cambiano, dove è incollata con larghezza e altezza fisse può
  apparire deformata: il pannello lo segnala.

**Tastiera.** La griglia si percorre con Tab; Invio o Spazio aprono l'immagine,
le frecce la cambiano, Esc chiude e torna al punto di partenza.

**Ritagliare e coprire.** «Apri l'editor», nella scheda, serve a tenere solo una
parte di un'immagine o a nasconderne delle zone, per esempio un nome in una
schermata. Si trascina sull'immagine con il mouse o con il dito; il risultato la
sostituisce allo stesso link.

- **I pixel coperti si perdono davvero.** Il server li riscrive in nero pieno e
  salva un file nuovo: niente sfocature o quadrettature, da cui un testo si può
  ricostruire.
- **L'originale.** Se ci sono zone coperte viene eliminato subito, dopo una
  conferma, insieme a un'eventuale versione precedente. Se si ritaglia soltanto,
  resta 30 giorni come per una sostituzione. La casella «Conserva l'originale»
  cambia la scelta.
- **Che cosa non raggiunge.** Le copie nella memoria dei browser di chi l'ha già
  vista, quelle salvate da altri e i backup del server fatti prima. Una password
  o una chiave finita in una schermata pubblica va comunque cambiata.
- **Formati.** PNG e WebP senza perdita restano senza perdita, fuori dalle zone
  coperte i pixel sono identici. JPEG e WebP con perdita si ricomprimono a
  qualità 92. Il profilo colore RGB si conserva. Le GIF ferme diventano PNG; le
  immagini animate non si modificano.
- **Tastiera.** «Riquadro» ne aggiunge uno al centro; frecce per spostarlo,
  Maiuscole e frecce per ridimensionarlo, con Ctrl un pixel alla volta, Canc per
  toglierlo, Ctrl+Z per annullare. L'editor richiede JavaScript.

**Condividere un album.** Nella vista Album, «Crea il link» dà un indirizzo
(`/a/TOKEN`) da mandare a chi si vuole, che si apre senza la password del
pannello. Si sceglie la durata (da un giorno a 90, o senza scadenza), una
password, se si può scaricare tutto in ZIP e se mostrare anche le immagini
private, altrimenti nascoste. Un album può avere più link, ognuno con le sue
condizioni; si revocano dalla stessa vista o da Link.

- **Segue l'album.** Chi ha il link vede nome, descrizione, titoli e testi, e
  anche le immagini aggiunte dopo. Se l'album cambia nome il link vale ancora;
  se si unisce a un altro o si scioglie, viene revocato.
- **La scadenza vale davvero.** Nell'album le immagini hanno indirizzi propri di
  quel link, da cui non si risale a quello permanente `/i/CODICE`: finito il
  link, finiscono anche loro. Restano le copie già scaricate, e fino a un'ora
  quelle nella memoria del browser.
- **Password.** Si conserva solo cifrata, quindi non si può rileggere. Dopo dieci
  errori il link non accetta altri tentativi per un quarto d'ora; chi era già
  entrato continua.
- **ZIP.** Gli originali, con il titolo come nome, senza file temporanei sul
  server; fino a 2 GB.

**Pagina di un'immagine.** Dalla scheda si accende `/p/CODICE`: l'immagine con
titolo e testo alternativo. Incollata in una chat o in un social mostra
l'anteprima. È spenta finché non la si accende, perché chi conosce solo
`/i/CODICE` non deve poter leggere il titolo. Le private non possono averla.

**Token dell'API.** In Strumenti si crea un token per ogni programma o computer,
con un nome, i soli permessi che gli servono e una scadenza facoltativa. Se uno
si perde si revoca quello, e gli altri continuano a funzionare.

| Permesso | Che cosa consente |
|---|---|
| caricare | aggiungere immagini |
| leggere | elenco, ricerca e dettagli delle immagini pubbliche |
| modificare | titoli, testi, album, etichette, cestino e ripristino (comprende leggere) |
| condividere | creare, vedere e revocare i link a scadenza (comprende leggere) |
| private | le azioni permesse valgono anche per le immagini private |

- Il token si vede una volta sola, alla creazione: il database ne conserva solo
  l'impronta. L'elenco mostra le ultime quattro lettere e l'ultimo uso.
- Quando un permesso manca, l'API risponde 403 e dice quale in `scope`. Senza
  «private», quelle immagini risultano inesistenti (404).
- La chiave di cancellazione (`delete`) arriva solo per ciò che si è appena
  caricato, o con il permesso di modificare.
- I file per ShareX e Flameshot nascono con un token nuovo, che può solo
  caricare.
- `API_TOKEN` in `secret.php` continua a valere, con tutti i permessi. Il
  pannello ne mostra l'ultimo uso: quando nessuno lo usa più, si può svuotare.

**Accesso con passkey.** Dalla vista Accessi del pannello si aggiunge una passkey:
da lì in poi si entra con l'impronta, il volto o il PIN del dispositivo, e al
posto della finestra del browser compare una pagina d'ingresso.

- La password resta valida, come riserva: chi la conosce entra comunque.
- Per aggiungere una passkey serve la password. Chi rubasse una sessione aperta
  non potrebbe crearsi un altro ingresso.
- Una sessione dura 30 giorni. Si chiude dal pannello, da sola o con tutte le
  altre; togliendo una passkey si chiudono anche le sue.
- Una passkey vale solo per il dominio in cui è nata, e solo in HTTPS.
- Il registro tiene per 180 giorni accessi, tentativi falliti e modifiche, con
  indirizzo IP e browser. Chi manda la password direttamente resta nei log di
  Apache.

**Dove sono citate.** Le statistiche sanno solo chi ha guardato un'immagine di
recente. `find_refs.php` legge invece i testi di un sito, sorgenti Markdown o
pagine HTML, e segna quali pagine la contengono, bozze comprese. La scheda le
elenca, il filtro «citate» le raccoglie, e prima di cestinare un'immagine citata,
eliminarla o renderla privata il pannello avvisa (l'API risponde 409). Il cestino
non la elimina da solo. Il Cruscotto elenca le immagini citate che chi legge non
vede: mancanti, nel cestino o private. Con l'API, `cited_in` in `image.php`.

```bash
php find_refs.php --dry-run --name Blog --url https://esempio.it/blog/ /percorso/blog/content
```

Gli indirizzi delle pagine seguono le regole predefinite di Hugo. Un'immagine
incollata in un forum o in un sito altrui resta fuori: lì valgono le statistiche.

**Integrità degli originali.** Di ogni file caricato il database conserva
l'impronta SHA-256. Ogni notte `check_files.php` la ricalcola, anche per il
cestino e le versioni precedenti, e controlla il database. Se un originale manca
o è cambiato anche di un solo bit, l'avviso compare in tutto il pannello e il
Cruscotto elenca i file. Il controllo legge soltanto.

```bash
php check_files.php                                              # controlla adesso
sudo php check_files.php --from /percorso/delle/copie            # che cosa si può recuperare, e da dove
sudo php check_files.php --from /percorso/delle/copie --restore  # rimette al loro posto i file
```

Dalle copie si accettano solo file con l'impronta giusta; quello rovinato resta
accanto, con `.rovinato-DATA` nel nome. Il controllo trova il danno ma non fa le
copie: quelle servono comunque, e conviene recuperare presto, prima che le più
vecchie vengano cancellate.

## Prove

```bash
bash bench/run.sh            # copia isolata, prove automatiche, dati reali mai toccati
bash bench/run.sh --serve    # la stessa copia accesa, da provare nel browser
bash bench/run.sh --sample   # senza un'installazione: archivio di esempio creato sul momento
bash bench/run.sh --sample --path /foto   # le stesse prove a un altro indirizzo
```

Per provare codice nuovo sui dati di un'installazione esistente:
`--code /percorso/copia --data /percorso/installazione`.

A ogni push su `main` e a ogni pull request le stesse prove girano su GitHub
(`.github/workflows/prove.yml`), in Debian 13 e con `--sample`: nessun dato vero e
nessun segreto, anche con Gallery a un altro indirizzo e su un dominio intero.
`--sample` funziona anche con `--serve`, per vedere Gallery senza
installarla. Servono PHP con le estensioni dei requisiti più `curl`, e i comandi
`sqlite3`, `rsync`, `curl` e `unzip`.

## Sicurezza

- Tutta l'app dietro **Apache**, che chiede la password (Basic Auth) o una
  sessione aperta con una passkey; solo `i.php` (e le route `/i/`, `/t/`)
  restano pubbliche per l'hotlink — vedi `deploy/gallery.conf.sample`. Sono
  pubblici anche `/a/TOKEN` (album condivisi, 22 caratteri casuali) e
  `/p/CODICE` (solo per le immagini che hanno la pagina accesa).
- **Sessioni con passkey**: cookie casuale di 256 bit, `HttpOnly` e `SameSite`.
  Apache controlla che la sessione esista (un file vuoto con l'impronta del
  cookie, accanto al database), l'app che non sia scaduta o revocata. Sono
  pubblici `entra.php` e nient'altro; `password.php` accetta solo la password.
- **CSRF** su upload e azioni admin; **CSP**/`X-Frame-Options`/`nosniff` sulle
  pagine applicative; `uploads/` e `thumbs/` non eseguono PHP.
- MIME validato via `finfo` (whitelist jpeg/png/gif/webp — niente SVG);
  short-code e chiave di cancellazione random, confronto con `hash_equals`.
- L'API resta spenta (503) finché non c'è un token: si crea nel pannello,
  Strumenti, oppure si scrive in `secret.php` (`API_TOKEN`, con tutti i
  permessi). Il token va **solo** nell'intestazione `X-Api-Token`, mai
  nell'indirizzo (finirebbe nei log). Con la conf installata da
  `apply_root_tasks.sh` i quattro script di `api/` non chiedono la Basic
  Auth: il token è l'unica chiave (per Telegram, il segreto del webhook).
- Immagini **private**: `/i/` risponde 404; si condividono con link a
  scadenza (`/i/TOKEN`, 22 caratteri casuali, revocabili).

## App per Android

![L'app: le foto in partenza, l'elenco di quelle caricate, il tema scuro](docs/img/app.webp)

Le foto condivise dal telefono finiscono in Gallery, anche in HEIC e AVIF, e il link è pronto da incollare.
Dall'app si sfoglia e si riordina anche l'archivio: ricerca, album, etichette, private, cestino, link a scadenza.

![L'archivio: la griglia, un'immagine a schermo intero, la sua scheda, il tema scuro](docs/img/archivio.webp)

Prima dell'invio le foto si ritagliano e si copre quello che non si deve leggere. Senza rete resta la copia dell'elenco, con le immagini già viste. Sul tablet griglia e scheda stanno affiancate.

![Le zone coperte prima dell'invio, l'archivio senza rete, griglia e scheda sul tablet](docs/img/ritocco.webp)

Si collega dal pannello, Strumenti, «Collega questo telefono». Sorgenti e compilazione: [app-android](app-android/README.md).

## Installazione

I comandi sono per Debian e derivate, con Gallery nella cartella
`/var/www/html/gallery` e all'indirizzo `/gallery/`. Per metterla altrove, vedi
[Un altro percorso](#un-altro-percorso).

```bash
sudo git clone https://github.com/Indr1d-C0ld/Gallery.git /var/www/html/gallery
cd /var/www/html/gallery

# 1. Configurazione: in secret.php il proprio dominio (ALLOWED_HOSTS) e
#    'DB_PATH' => '/var/lib/gallery/gallery.db'
sudo cp config.sample.php config.php
sudo cp secret.sample.php secret.php
sudo chown root:www-data secret.php && sudo chmod 640 secret.php
sudoedit secret.php

# 2. Cartelle in cui scrive il server web
sudo mkdir -p uploads thumbs
sudo install -d -o www-data -g www-data -m 750 /var/lib/gallery
sudo chown www-data:www-data uploads thumbs

# 3. Apache, password e database: rispondere «y» quando chiede la password di «admin»
sudo a2enmod rewrite headers
sudo bash apply_root_tasks.sh --host tuo-dominio.tld

# 4. Bot Telegram (facoltativo): token da @BotFather in secret.php
#    ('TELEGRAM_BOT_TOKEN' => '…'), poi nel pannello Strumenti → Collega il webhook

# 5. Statistiche d'uso (facoltative): il server web le legge, non le scrive
sudo chown "$USER":www-data stats && sudo chmod 2750 stats
crontab -e    # utente del gruppo adm, che legge i log di Apache:
# 50 1 * * * umask 027; /usr/bin/php /percorso/gallery/stats_update.php --quiet >> /percorso/gallery/stats/update.log 2>&1

# 6. Integrità degli originali (facoltativa, consigliata): stesso crontab
# 55 1 * * * umask 027; /usr/bin/php /percorso/gallery/check_files.php --quiet >> /percorso/gallery/stats/files.log 2>&1

# 7. Immagini citate nei testi di un sito (facoltativa): crontab di chi può leggerli
# 10 * * * * umask 027; /usr/bin/php /percorso/gallery/find_refs.php --quiet --name Blog --url https://esempio.it/blog/ /percorso/blog/content >> /percorso/gallery/stats/refs.log 2>&1
```

`apply_root_tasks.sh` installa la conf Apache (con backup + `configtest` +
rollback automatico se fallisce), crea `secret.php` con un `API_TOKEN` forte se
il file manca (se c'è, non lo tocca),
lancia `migrate.php` come utente web e verifica con `curl` che la galleria
sia protetta e le immagini pubbliche.

Le statistiche d'uso vengono dai log di Apache, letti di notte da
`stats_update.php`: nessuna scrittura nel percorso pubblico delle immagini,
nessun indirizzo IP conservato. Senza il job il pannello funziona lo stesso,
solo senza dati d'uso.

### Un altro percorso

La cartella è quella in cui si clona il repo, qualunque sia. L'indirizzo si
sceglie in `secret.php`, prima di lanciare `apply_root_tasks.sh`:

| `BASE_PATH` | Indirizzo |
|---|---|
| assente | `https://tuo-dominio.tld/gallery/` |
| `'/foto'` | `https://tuo-dominio.tld/foto/` |
| `'/'` | `https://foto.tuo-dominio.tld/`, un dominio tutto suo |

- `apply_root_tasks.sh` scrive la conf di Apache per quella cartella e quel
  percorso, con un `Alias` se serve. Con `--print-conf` la mostra soltanto,
  senza sudo.
- Con un dominio tutto suo il `DocumentRoot` del sito deve essere la cartella di
  Gallery: quello lo si imposta a mano.
- Cambiarlo dopo interrompe i link già distribuiti, e le statistiche d'uso
  contano solo il percorso nuovo.
- In un'installazione precedente a questa opzione, `config.php` va rifatto da
  `config.sample.php`.

### Aggiornare

```bash
cd /var/www/html/gallery
sudo git pull --ff-only
bash bench/live_check.sh      # controlla l'installazione, senza scrivere nulla
```

Il database si adegua da solo alla prima richiesta. Le versioni hanno un numero
`X.Y.Z`: se cambia il primo c'è qualcosa da fare a mano, e il
[CHANGELOG](CHANGELOG.md) dice che cosa. Prima di aggiornare conviene copiare il
database e `uploads/`.

**Per usare le passkey, da una versione precedente alla 1.1.0:** rifare
`config.php` (`sudo cp config.sample.php config.php`: i segreti stanno in
`secret.php`) e installare la nuova conf di Apache con
`sudo bash apply_root_tasks.sh --yes --host tuo-dominio.tld`. Senza, si continua a
entrare con la password. La conf di prima resta accanto, in
`gallery.conf.bak.DATA`: per tornare indietro basta rimetterla e ricaricare Apache.

**Da una versione precedente al 25/12/2026 (10):** gli album
condivisi e le pagine delle immagini richiedono la nuova conf di Apache. Basta
rilanciare `sudo bash apply_root_tasks.sh --yes --host tuo-dominio.tld`; fino
ad allora chi apre quei link si vede chiedere la password, e il pannello lo
segnala.

## Requisiti

PHP 8.1+ con `pdo_sqlite`, `gd`, `fileinfo`, `openssl`; Apache con `mod_rewrite` e
`mod_headers`; SQLite compilato con FTS5 (opzionale — senza, la ricerca
ricade su `LIKE`).

## Licenza

GPL-3.0 — vedi [`LICENSE`](LICENSE).
