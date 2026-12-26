# Gallery per Android

![L'app](../docs/img/app.webp)

Le foto condivise da un'altra app, scelte o scattate finiscono in Gallery, e il link è pronto da incollare.
Kotlin e Compose, da Android 9, senza servizi esterni. Per caricare serve Gallery 1.2.0 sul server, per l'archivio la 1.3.0.

- **Collegarla:** dal telefono, pannello di Gallery → Strumenti → «Collega questo telefono». Il token è cifrato sul telefono e si revoca dal pannello; la password non passa dall'app.
- **Inviare:** album, titolo, privata; fino a 50 foto per volta. L'invio prosegue ad app chiusa e riprende quando torna la rete.
- **Formati:** HEIC e AVIF si convertono sul telefono; le foto oltre i limiti del server si riducono.

## L'archivio

![L'archivio](../docs/img/archivio.webp)

- **Sfogliare:** griglia, ricerca, album, etichette, private, cestino; a schermo intero si scorre e si ingrandisce, e le GIF si muovono.
- **Modificare:** titolo, descrizione, album, etichette, privata. Con una pressione lunga se ne scelgono più d'una.
- **Condividere:** link normale, oppure a scadenza, che si revoca dalla scheda.
- **Cestino:** se l'immagine è in uso l'app dice dove e chiede conferma. Per sempre si elimina solo dal pannello.
- **Permessi:** l'app mostra solo quello che il token consente; quali sono si legge in fondo alla pagina «Carica». Se il token viene revocato, l'app lo dice e porta al pannello.

## Compilare

`./compila.sh --chiave` crea la chiave di firma in `~/.config/gallery-android/` (conservala: senza, gli aggiornamenti non si installano).
`./compila.sh` produce l'APK con l'indirizzo in `GALLERY_SERVER`; `./compila.sh --pubblica` quello senza indirizzo.
