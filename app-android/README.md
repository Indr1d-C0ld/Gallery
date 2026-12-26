# Gallery per Android

![L'app](../docs/img/app.webp)

Le foto condivise da un'altra app, scelte o scattate finiscono in Gallery, e il link è pronto da incollare.
Kotlin e Compose, da Android 9, senza servizi esterni. Per caricare serve Gallery 1.2.0 sul server, per l'archivio la 1.3.0, per l'avviso di versione nuova la 1.4.0.

- **Collegarla:** dal telefono, pannello di Gallery → Strumenti → «Collega questo telefono». Il token è cifrato sul telefono e si revoca dal pannello; la password non passa dall'app.
- **Inviare:** album, titolo, privata; fino a 50 foto per volta. L'invio prosegue ad app chiusa e riprende quando torna la rete.
- **Ritoccare:** il segno del ritaglio accanto a ogni foto. Si tirano i bordi, si coprono zone, due dita ingrandiscono. Il file si riscrive da capo: sotto il nero non resta nulla e spariscono anche i dati nascosti, come la posizione. L'originale sul telefono non cambia. Le GIF non si ritoccano.
- **Scorciatoie:** tenendo premuta l'icona, «Scatta», «Scegli foto» e «Cerca».
- **Formati:** HEIC e AVIF si convertono sul telefono; le foto oltre i limiti del server si riducono.

## L'archivio

![L'archivio](../docs/img/archivio.webp)

- **Sfogliare:** griglia, ricerca, album, etichette, private, cestino; a schermo intero si scorre e si ingrandisce, e le GIF si muovono.
- **Modificare:** titolo, descrizione, album, etichette, privata. Con una pressione lunga se ne scelgono più d'una.
- **Condividere:** link normale, oppure a scadenza, che si revoca dalla scheda.
- **Cestino:** se l'immagine è in uso l'app dice dove e chiede conferma. Per sempre si elimina solo dal pannello.
- **Senza rete:** si consulta l'ultima copia dell'elenco (fino a 2000 immagini, cestino escluso), con le immagini già viste. La copia sta nella memoria privata dell'app e si cancella scollegando.
- **Sul tablet:** la scheda si apre di fianco alla griglia; la foto si tocca per lo schermo intero.
- **Permessi:** l'app mostra solo quello che il token consente; quali sono si legge in fondo alla pagina «Carica». Se il token viene revocato, l'app lo dice e porta al pannello.

![Il ritocco, l'archivio senza rete, il tablet](../docs/img/ritocco.webp)

## Compilare

La versione sta in `app/build.gradle.kts` e in `ANDROID_APP_VERSION` (`_migrations.php`), da cui l'app sa se ce n'è una più nuova: il banco controlla che coincidano.

`./compila.sh --chiave` crea la chiave di firma in `~/.config/gallery-android/` (conservala: senza, gli aggiornamenti non si installano).
`./compila.sh` produce l'APK con l'indirizzo in `GALLERY_SERVER`; `./compila.sh --pubblica` quello senza indirizzo.
