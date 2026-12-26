# Gallery per Android

![L'app](../docs/img/app.webp)

Le foto condivise da un'altra app, scelte o scattate finiscono in Gallery, e il link è pronto da incollare.
Kotlin e Compose, da Android 9, senza servizi esterni. Serve Gallery 1.2.0 o più recente sul server.

- **Collegarla:** dal telefono, pannello di Gallery → Strumenti → «Collega questo telefono». Il token è cifrato sul telefono e si revoca dal pannello; la password non passa dall'app.
- **Inviare:** album, titolo, privata; fino a 50 foto per volta. L'invio prosegue ad app chiusa e riprende quando torna la rete.
- **Formati:** HEIC e AVIF si convertono sul telefono; le foto oltre i limiti del server si riducono.

## Compilare

`./compila.sh --chiave` crea la chiave di firma in `~/.config/gallery-android/` (conservala: senza, gli aggiornamenti non si installano).
`./compila.sh` produce l'APK con l'indirizzo in `GALLERY_SERVER`; `./compila.sh --pubblica` quello senza indirizzo.
