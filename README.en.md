# Gallery

[![Tests](https://github.com/Indr1d-C0ld/Gallery/actions/workflows/prove.yml/badge.svg?branch=main)](https://github.com/Indr1d-C0ld/Gallery/actions/workflows/prove.yml)

[Italiano](README.md) · **English**

A personal image host in plain PHP + SQLite: uploads with automatic thumbnails,
albums, full-text search (FTS5), Markdown/BBCode snippets ready for forums, an
admin panel, and a photographic "contact sheet" theme, light or dark (automatic
or chosen by hand).

No framework, no database server, no build step. It is made for a single user,
who signs in with a password or a passkey: only the images are publicly reachable (hotlinks), so
they can be pasted into forums and other sites. If you want, an album can be
shared with a link and an image can have its own page.

**The interface is in Italian only**, and so are the code comments, the script
messages and the changelog. This page gives the Italian name of a button or view
where it helps.

![The gallery: albums, tags, search, upload box and images laid out like a contact sheet](docs/img/galleria.webp)

| | |
|---|---|
| ![The panel: a grid of images with the side card of the selected one](docs/img/pannello.webp) | ![The editor: a screenshot being cropped, with three fields covered in black](docs/img/editor.webp) |
| **Panel.** The worksheet, with the side card: how often an image is viewed and which pages mention it. | **Editor.** Crop an image or cover parts of it, keeping the same link. |
| ![The dashboard: totals and the most viewed images](docs/img/cruscotto.webp) | ![On a phone: a shared album, the page of an image, a search in the dark theme](docs/img/telefono.webp) |
| **Dashboard.** Space, usage and the most viewed images. | **On a phone.** A shared album, the page of an image, a search in the dark theme. |

<sub>The screenshots come from a test archive: drawn images, invented data.</sub>

## Try it without installing

With PHP and the commands listed under [Tests](#tests), this starts a Gallery
with sample images on your own computer. It deletes everything when you stop it:

```bash
git clone https://github.com/Indr1d-C0ld/Gallery.git
cd Gallery
bash bench/run.sh --sample --serve
```

## Components

| Path | Role |
|---|---|
| `index.php` | the gallery: contact sheet grid, albums (with overview and covers), tags, search, lightbox, upload (several files, paste, drag and drop) |
| `admin/index.php` | the panel: worksheet grid with a side card, actions on several images and usage of each one, albums (description, cover, order, rename/merge, sharing), tags, expiring links, dashboard, tools, access, trash; warns before deleting an image that is still in use |
| `admin/tools.php` | ready-made configurations, each with its own token: ShareX (`.sxcu`) and a script for Flameshot |
| `admin/passkey.php` | adds a passkey, after confirming the password |
| `entra.php` / `password.php` | entry page with passkey sign-in; sign-in with the password only |
| `upload.php` / `api/upload.php` | upload from the form (session + CSRF) and through the API (token in a header); hidden data removed, duplicates recognised |
| `api/images.php` / `api/image.php` | JSON API: list and search; details, editing, trash, restore, expiring links; `?what=info` returns token scopes, limits, albums and the app version; `&file=1` returns the file (`thumb=1` or `w=` for a smaller one), private ones too if the token allows it |
| `api/telegram.php` | Telegram bot webhook: a photo sent to the bot comes back as a link |
| `i.php` | serves the image, the thumbnail (`/t/`), smaller versions (`?w=`) and expiring links (`/i/TOKEN`), with ETag/Cache-Control |
| `album.php` | shared album (`/a/TOKEN`): page, images, password, ZIP |
| `page.php` | public page of an image (`/p/CODE`), with a preview for chats and social networks |
| `view.php` | delivery behind login, for private images and those in the trash |
| `delete.php` | moves an image to the trash with its deletion key (a capability, no login needed) |
| `_images.php` | the single image pipeline: thumbnails, smaller versions, EXIF orientation, removal of hidden data, snippets |
| `_archive.php` | albums, tags, trash, search (FTS5 or LIKE), private images, expiring links |
| `_ingest.php` | intake of an image (upload and bot): checks, removal of hidden data, duplicates, saving; replacement, cropping and covered areas with the link unchanged |
| `_panel.php` | the panel worksheet: tiles, side card, JSON replies to actions |
| `_editor.php` | the card's editor: cropping and covered areas |
| `_public.php` | album links, passwords, ZIP, public pages |
| `_access.php` | passkeys, sessions and the access log |
| `_api.php` / `_telegram.php` | tokens with permissions and the API's JSON; Telegram bot (webhook, pairing with a code) |
| `stats_update.php` | nightly job (cron): reads the Apache access logs and updates usage statistics in `stats/stats.db` |
| `check_files.php` | nightly check (cron): are the originals still the ones uploaded? Recovers damaged ones from a backup |
| `find_refs.php` | hourly search (cron): which texts of a site (a Hugo blog, for example) mention the images |
| `_stats.php` | usage statistics: parsing of log lines, sources (pages, apps, services, bots), queries for the panel |
| `_migrations.php` | schema migrations, applied by the app at the first request |
| `_theme.php` | shared theme: token-based CSS (light/dark), lightbox, snippet formats |
| `migrate.php` | migration status (`--status`) and applying them from the command line |
| `bench/` | isolated test bench (`run.sh`; `--serve` for the browser, `--sample` without real data) and a check of the installation (`live_check.sh`) |
| `apply_root_tasks.sh` | installs the Apache configuration, generates the API token, runs `migrate.php`, verifies |

## How it treats images

**Hidden data.** Of each uploaded image only the pixels, the colour profile, the
orientation and the animation are kept. Everything else is removed: GPS
position, author, camera model and serial number, IPTC, XMP, comments, embedded
thumbnails and whatever follows the end of the image, such as the video of a
"motion photo" or an HDR map (the photo stays, in its standard version). The
cleaning does not recompress: the compressed data stay identical. Only a file
whose structure the program does not recognise is saved again. The upload reply
says so: `location_removed` and `metadata_removed`.

**Thumbnails and smaller versions.** They are WebP. Pages offer the browser
several widths (`srcset`), so the grid is sharp on dense screens too. If a
smaller version would weigh as much as the original or more, the original is
served: an empty file stays in `thumbs/` as a marker. GIFs are never resized.

**Albums.** Names accept letters of any alphabet, accented ones included, digits,
spaces and `_ - ' ’ . &`, up to 64 characters.

**Search.** Every word must be there, but the beginning of each is enough:

| Search | Finds |
|---|---|
| `tram` | "Tramonto", in title, alternative text, album or tags |
| `"tramonto sul mare"` | the exact phrase |
| `title:mare` · `folder:Viaggi` · `alt:molo` | only in that field |
| `tag:"vacanza al sole"` | a tag |
| `id:CODE` | one specific image |

**Worksheet** (*Foglio di lavoro*). The panel shows the images in a grid; a click
opens the card with title, alternative text, album, tags, links, replacement and
trash. Saving does not reload the page. The filter for images without
alternative text (*senza alt*), together with *Salva e successiva* (save and
next, Ctrl+Enter), is there to write the texts one after the other; the arrows
save by themselves, Esc closes and warns if something is unsaved. After moving
an image to the trash there is an undo. Without JavaScript the card opens inside
the page and the forms work the same way.

**Replacing an image.** From the card you can upload a new file in place of the
current one: link, title, text, album, tags and expiring links stay. The new file
goes through the same checks as an upload. The previous version is no longer
public but is kept for 30 days, one per image: you can put it back or delete it
right away. Two limits:

- someone who has already seen the image may still see the old one from the
  browser's cache, normally for a day (up to a year if they saw it before the
  update of 25 December 2026);
- if the size changes, it may look distorted where it was pasted with a fixed
  width and height: the panel points this out.

**Keyboard.** Tab moves through the grid; Enter or Space open the image, the
arrows change it, Esc closes it and goes back to where you were.

**Cropping and covering.** *Apri l'editor* (open the editor), in the card, keeps
only part of an image or hides areas of it, a name in a screenshot for example.
You drag on the image with the mouse or a finger; the result replaces it at the
same link.

- **Covered pixels are really gone.** The server rewrites them in solid black and
  saves a new file: no blurring or pixelation, from which text can be
  reconstructed.
- **The original.** If there are covered areas it is deleted right away, after a
  confirmation, together with any previous version. If you only crop, it stays
  for 30 days as with a replacement. The checkbox *Conserva l'originale* (keep
  the original) changes this.
- **What it cannot reach.** Copies in the browser cache of people who have
  already seen it, those saved by others and server backups made earlier. A
  password or key that ended up in a public screenshot must be changed anyway.
- **Formats.** PNG and lossless WebP stay lossless, and outside the covered areas
  the pixels are identical. JPEG and lossy WebP are recompressed at quality 92.
  The RGB colour profile is kept. Still GIFs become PNG; animated images cannot
  be edited.
- **Keyboard.** *Riquadro* (box) adds one in the centre; arrows move it, Shift and
  arrows resize it, with Ctrl one pixel at a time, Delete removes it, Ctrl+Z
  undoes. The editor needs JavaScript.

**Sharing an album.** In the Album view, *Crea il link* (create the link) gives an
address (`/a/TOKEN`) to send to whoever you want, which opens without the panel's
password. You choose how long it lasts (from one day to 90, or no expiry), a
password, whether everything can be downloaded as a ZIP and whether to show
private images too, which are otherwise hidden. An album can have several links,
each with its own conditions; they are revoked from the same view or from Link.

- **It follows the album.** Whoever has the link sees name, description, titles
  and texts, and also images added later. If the album is renamed the link still
  works; if it is merged into another or dissolved, the link is revoked.
- **The expiry is real.** In the album, images have addresses that belong to that
  link and do not reveal the permanent one, `/i/CODE`: when the link ends, they
  end too. What remains are copies already downloaded and, for up to an hour,
  those in the browser's cache.
- **Password.** Only its hash is stored, so it cannot be read back. After ten
  mistakes the link accepts no more attempts for a quarter of an hour; whoever
  was already in carries on.
- **ZIP.** The originals, named after their titles, without temporary files on the
  server; up to 2 GB.

**The page of an image.** From the card you can turn on `/p/CODE`: the image with
its title and alternative text. Pasted into a chat or a social network it shows a
preview. It is off until you turn it on, because someone who only knows
`/i/CODE` must not be able to read the title. Private images cannot have one.

**API tokens.** In *Strumenti* (tools) you create a token for each program or
computer, with a name, only the permissions it needs and an optional expiry. If
one is lost you revoke that one, and the others keep working.

| Permission | What it allows |
|---|---|
| upload (*caricare*) | adding images |
| read (*leggere*) | list, search and details of public images |
| edit (*modificare*) | titles, texts, albums, tags, trash and restore (includes reading) |
| share (*condividere*) | creating, viewing and revoking expiring links (includes reading) |
| private (*private*) | the allowed actions also apply to private images |

- The token is shown only once, when it is created: the database keeps only its
  hash. The list shows the last four characters and the last use.
- When a permission is missing, the API answers 403 and says which one in
  `scope`. Without "private", those images appear not to exist (404).
- The deletion key (`delete`) is returned only for what has just been uploaded,
  or with the permission to edit.
- The files for ShareX and Flameshot are created with a new token, which can only
  upload.
- `API_TOKEN` in `secret.php` still works, with every permission. The panel shows
  when it was last used: once nobody uses it any more, it can be emptied.

**Signing in with a passkey.** The panel's *Accessi* (access) view adds a
passkey: from then on you sign in with the fingerprint, face or PIN of your
device, and an entry page replaces the browser's password window.

- The password stays valid as a fallback: whoever knows it still gets in.
- Adding a passkey requires the password. Someone who stole an open session could
  not create another way in.
- A session lasts 30 days. You close it from the panel, alone or with all the
  others; removing a passkey also closes its sessions.
- A passkey only works for the domain where it was created, and only over HTTPS.
- The log keeps sign-ins, failed attempts and changes for 180 days, with IP
  address and browser. Whoever sends the password directly is only in Apache's
  logs.

**Where they are mentioned.** Statistics only know who has looked at an image
recently. `find_refs.php` instead reads the texts of a site, Markdown sources or
HTML pages, and records which pages contain it, drafts included. The card lists
them, the filter *citate* (mentioned) collects them, and before trashing a
mentioned image, deleting it or making it private the panel warns you (the API
answers 409). The trash does not delete it by itself. The dashboard lists the
mentioned images that readers cannot see: missing, in the trash or private. In
the API it is `cited_in`, in `image.php`.

```bash
php find_refs.php --dry-run --name Blog --url https://example.com/blog/ /path/to/blog/content
```

Page addresses follow Hugo's default rules. An image pasted into a forum or into
someone else's site is not covered: there, the statistics apply.

**Integrity of the originals.** The database keeps the SHA-256 hash of every
uploaded file. Each night `check_files.php` computes it again, for the trash and
previous versions too, and checks the database. If an original is missing or has
changed by even a single bit, a warning appears throughout the panel and the
dashboard lists the files. The check only reads.

```bash
php check_files.php                                          # check now
sudo php check_files.php --from /path/to/backups             # what can be recovered, and from where
sudo php check_files.php --from /path/to/backups --restore   # put the files back
```

Only files with the right hash are accepted from the backups; the damaged one
stays next to it, with `.rovinato-DATE` in its name. The check finds the damage
but does not make backups: you still need those, and it is best to recover soon,
before the oldest ones are deleted.

## Tests

```bash
bash bench/run.sh            # isolated copy, automatic tests, real data never touched
bash bench/run.sh --serve    # the same copy running, to try in the browser
bash bench/run.sh --sample   # without an installation: sample archive created on the spot
bash bench/run.sh --sample --path /photos   # the same tests at another address
```

To try new code on the data of an existing installation:
`--code /path/to/copy --data /path/to/installation`.

At every push to `main` and every pull request the same tests run on GitHub
(`.github/workflows/prove.yml`), on Debian 13 and with `--sample`: no real data
and no secrets, also with Gallery at another address and on a domain of its own.
`--sample` also works with `--serve`, to see Gallery without
installing it. You need PHP with the extensions listed under
[Requirements](#requirements) plus `curl`, and the commands `sqlite3`, `rsync`,
`curl` and `unzip`.

## Security

- The whole app sits behind **Apache**, which asks for the password (Basic Auth)
  or a session opened with a passkey; only `i.php` (and the routes
  `/i/` and `/t/`) stay public for hotlinking, see `deploy/gallery.conf.sample`.
  Also public are `/a/TOKEN` (shared albums, 22 random characters) and `/p/CODE`
  (only for images whose page is turned on).
- **Passkey sessions**: a random 256-bit cookie, `HttpOnly` and `SameSite`. Apache
  checks that the session exists (an empty file named after the cookie's hash,
  next to the database), the app that it has not expired or been revoked. Only
  `entra.php` is public; `password.php` accepts nothing but the password.
- **CSRF** protection on uploads and admin actions; **CSP**/`X-Frame-Options`/
  `nosniff` on the application pages; `uploads/` and `thumbs/` do not execute PHP.
- MIME type validated with `finfo` (jpeg/png/gif/webp allowlist, no SVG); random
  short codes and deletion keys, compared with `hash_equals`.
- The API stays off (503) until there is a token: create one in the panel, under
  *Strumenti*, or write it in `secret.php` (`API_TOKEN`, with every permission).
  The token goes **only** in the `X-Api-Token` header, never in the address (it
  would end up in the logs). With the configuration installed by
  `apply_root_tasks.sh` the four scripts in `api/` do not ask for Basic Auth: the
  token is the only key (for Telegram, the webhook secret).
- **Private** images: `/i/` answers 404; they are shared with expiring links
  (`/i/TOKEN`, 22 random characters, revocable).

## Android app

![The app: photos about to be sent, the list of uploads, the dark theme](docs/img/app.webp)

Photos shared from the phone go to Gallery, HEIC and AVIF included, and the link is ready to paste.
The app also browses and organises the archive: search, albums, tags, private images, trash, expiring links.

![The archive: the grid, a full-screen picture, its details, the dark theme](docs/img/archivio.webp)

Before sending, photos can be cropped and parts that must not be read covered. Offline, a copy of the list stays available with the pictures already seen. On tablets the grid and the details sit side by side.

![Covered areas before sending, the archive offline, grid and details on a tablet](docs/img/ritocco.webp)

Pair it from the panel: Strumenti, «Collega questo telefono». Sources and build: [app-android](app-android/README.md) (in Italian).

## Installation

The commands are for Debian and its derivatives, with Gallery in the folder
`/var/www/html/gallery` and at the address `/gallery/`. To put it elsewhere, see
[Another path](#another-path).

```bash
sudo git clone https://github.com/Indr1d-C0ld/Gallery.git /var/www/html/gallery
cd /var/www/html/gallery

# 1. Configuration: in secret.php, your domain (ALLOWED_HOSTS) and
#    'DB_PATH' => '/var/lib/gallery/gallery.db'
sudo cp config.sample.php config.php
sudo cp secret.sample.php secret.php
sudo chown root:www-data secret.php && sudo chmod 640 secret.php
sudoedit secret.php

# 2. Folders the web server writes to
sudo mkdir -p uploads thumbs
sudo install -d -o www-data -g www-data -m 750 /var/lib/gallery
sudo chown www-data:www-data uploads thumbs

# 3. Apache, password and database: answer "y" when it asks about the password of "admin"
sudo a2enmod rewrite headers
sudo bash apply_root_tasks.sh --host your-domain.tld

# 4. Telegram bot (optional): token from @BotFather in secret.php
#    ('TELEGRAM_BOT_TOKEN' => '…'), then in the panel: Strumenti → Collega il webhook

# 5. Usage statistics (optional): the web server reads them, it does not write them
sudo chown "$USER":www-data stats && sudo chmod 2750 stats
crontab -e    # as a user in the adm group, which can read the Apache logs:
# 50 1 * * * umask 027; /usr/bin/php /path/to/gallery/stats_update.php --quiet >> /path/to/gallery/stats/update.log 2>&1

# 6. Integrity of the originals (optional, recommended): same crontab
# 55 1 * * * umask 027; /usr/bin/php /path/to/gallery/check_files.php --quiet >> /path/to/gallery/stats/files.log 2>&1

# 7. Images mentioned in the texts of a site (optional): crontab of a user who can read them
# 10 * * * * umask 027; /usr/bin/php /path/to/gallery/find_refs.php --quiet --name Blog --url https://example.com/blog/ /path/to/blog/content >> /path/to/gallery/stats/refs.log 2>&1
```

`apply_root_tasks.sh` installs the Apache configuration (with a backup,
`configtest` and automatic rollback if it fails), creates `secret.php` with a
strong `API_TOKEN` if the file is missing (if it exists, it is left alone), runs
`migrate.php` as the web user and checks with `curl` that the gallery is
protected and the images are public.

Usage statistics come from the Apache logs, read at night by `stats_update.php`:
nothing is written while serving public images and no IP address is kept. Without
the job the panel still works, only without usage data.

### Another path

The folder is wherever you clone the repo. The address is chosen in
`secret.php`, before running `apply_root_tasks.sh`:

| `BASE_PATH` | Address |
|---|---|
| missing | `https://your-domain.tld/gallery/` |
| `'/photos'` | `https://your-domain.tld/photos/` |
| `'/'` | `https://photos.your-domain.tld/`, a domain of its own |

- `apply_root_tasks.sh` writes the Apache configuration for that folder and path,
  with an `Alias` if needed. With `--print-conf` it only shows it, without sudo.
- With a domain of its own, the site's `DocumentRoot` must be the Gallery folder:
  you set that by hand.
- Changing it later breaks the links already given out, and the usage statistics
  only count the new path.
- In an installation older than this option, `config.php` must be made again from
  `config.sample.php`.

### Updating

```bash
cd /var/www/html/gallery
sudo git pull --ff-only
bash bench/live_check.sh      # checks the installation, writes nothing
```

The database adapts by itself at the first request. Versions have a number,
`X.Y.Z`: if the first part changes there is something to do by hand, and the
[changelog](CHANGELOG.md) (in Italian) says what. Before updating it is wise to
copy the database and `uploads/`.

**To use passkeys, from a version earlier than 1.1.0:** make `config.php` again
(`sudo cp config.sample.php config.php`: the secrets are in `secret.php`) and
install the new Apache configuration with
`sudo bash apply_root_tasks.sh --yes --host your-domain.tld`. Without this you
keep signing in with the password. The previous configuration stays next to it as
`gallery.conf.bak.DATE`: to go back, restore it and reload Apache.

**From a version earlier than 2026-12-25 (10):** shared albums and image
pages need the new Apache configuration. Just run
`sudo bash apply_root_tasks.sh --yes --host your-domain.tld` again; until then,
whoever opens those links is asked for the password, and the panel says so.

## Requirements

PHP 8.1+ with `pdo_sqlite`, `gd`, `fileinfo`, `openssl`; Apache with `mod_rewrite` and
`mod_headers`; SQLite built with FTS5 (optional: without it, search falls back to
`LIKE`).

## Licence

GPL-3.0, see [`LICENSE`](LICENSE).
