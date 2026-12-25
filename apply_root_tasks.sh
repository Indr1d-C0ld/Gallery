#!/usr/bin/env bash
# =============================================================================
#  apply_root_tasks.sh  —  esegue i passi "che restano da fare (serve root)"
#  della revisione Gallery 2026-09, aggiornato per la Tranche 5 (2026-10).
#
#    1. installa la nuova gallery.conf  (hotlink pubblico solo su i.php / i/ / t/;
#       dalla Tranche 5 anche l'API, che si apre con il solo token)
#    2. crea gallery/secret.php con un API_TOKEN forte  (se non c'è già)
#    3. (opzionale) reimposta la password Basic Auth dell'utente admin
#    4. lancia  php migrate.php  come utente web
#    5. verifica: galleria protetta, immagini pubbliche
#
#  Uso:
#    sudo ./apply_root_tasks.sh                 # interattivo
#    sudo ./apply_root_tasks.sh --yes           # nessuna domanda, salta il passo 3
#    sudo ./apply_root_tasks.sh --skip-apache   # salta il passo 1
#    sudo ./apply_root_tasks.sh --host esempio.tld
#
#  Rollback passo 1:  il file preesistente viene salvato in
#    /etc/apache2/conf-available/gallery.conf.bak.<timestamp>
# =============================================================================
set -euo pipefail

# ---- parametri -------------------------------------------------------------
ASSUME_YES=0
SKIP_APACHE=0
SKIP_VERIFY=0
PRINT_CONF=0
WANT_BASE=""
HOST=""                       # senza --host: il primo di ALLOWED_HOSTS in secret.php
WEB_USER="www-data"
WEB_GROUP="www-data"

while [ $# -gt 0 ]; do
  case "$1" in
    --yes|-y)       ASSUME_YES=1 ;;
    --skip-apache)  SKIP_APACHE=1 ;;
    --skip-verify)  SKIP_VERIFY=1 ;;
    --print-conf)   PRINT_CONF=1 ;;
    --path)         WANT_BASE="${2:?}"; shift ;;
    --path=*)       WANT_BASE="${1#*=}" ;;
    --host)         HOST="${2:?}"; shift ;;
    --host=*)       HOST="${1#*=}" ;;
    -h|--help)      sed -n '2,25p' "$0"; exit 0 ;;
    *) echo "opzione sconosciuta: $1" >&2; exit 2 ;;
  esac
  shift
done

GALLERY_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
CONF_LINK="/etc/apache2/conf-enabled/gallery.conf"
CONF_FILE="$(readlink -f "$CONF_LINK" 2>/dev/null || echo /etc/apache2/conf-available/gallery.conf)"
HTPASSWD_FILE="/etc/apache2/.htpasswd-gallery"
SECRET_FILE="$GALLERY_DIR/secret.php"
TS="$(date +%Y%m%d-%H%M%S)"

# Il database puo' stare fuori dal docroot (chiave DB_PATH in secret.php):
# lo si chiede all'app invece di codificarlo, cosi' lo script segue la
# configurazione reale qualunque essa sia.
DB_PATH="$(php -r '
  $s = @include $argv[1];
  $d = dirname($argv[1]);
  echo (is_array($s) && !empty($s["DB_PATH"])) ? $s["DB_PATH"] : $d . "/gallery.db";
' "$SECRET_FILE" 2>/dev/null)"
[ -n "$DB_PATH" ] || DB_PATH="$GALLERY_DIR/gallery.db"
[ -n "$HOST" ] || HOST="$(php -r '$s = @include $argv[1]; echo is_array($s) ? (string) ($s["ALLOWED_HOSTS"][0] ?? "") : "";' "$SECRET_FILE" 2>/dev/null || true)"
[ -n "$HOST" ] || HOST="tuo-dominio.tld"

# Percorso nell'indirizzo: comanda BASE_PATH in secret.php; --path serve solo
# alla prima installazione, quando secret.php non c'e' ancora.
BASE="$(php -r '$s = @include $argv[1]; echo is_array($s) && isset($s["BASE_PATH"]) ? "/" . trim((string) $s["BASE_PATH"], "/") : "";' "$SECRET_FILE" 2>/dev/null || true)"
if [ -n "$WANT_BASE" ]; then
  WANT_BASE="/$(printf '%s' "$WANT_BASE" | sed 's#^/*##; s#/*$##')"
  if [ -f "$SECRET_FILE" ] && [ "$WANT_BASE" != "${BASE:-/gallery}" ]; then
    echo "secret.php dice ${BASE:-/gallery}, --path dice $WANT_BASE: scrivi 'BASE_PATH' => '$WANT_BASE' in $SECRET_FILE e rilancia senza --path" >&2; exit 2
  fi
  BASE="$WANT_BASE"
fi
BASE="${BASE:-/gallery}"
[ "$BASE" != / ] || BASE=""          # dominio tutto suo
[[ "$BASE" =~ ^(/[A-Za-z0-9_-]+)*$ ]] || { echo "percorso non valido: $BASE (solo lettere, cifre, _ e -)" >&2; exit 2; }
[[ "$GALLERY_DIR" =~ ^[A-Za-z0-9._/-]+$ ]] || { echo "la cartella $GALLERY_DIR contiene caratteri che Apache leggerebbe male" >&2; exit 2; }

SESS="$(dirname "$DB_PATH")/.sessions"      # come sessions_dir() in _access.php
[[ "$SESS" =~ ^/[A-Za-z0-9._/-]+$ ]] || { echo "la cartella del database ($SESS) deve essere un percorso assoluto, senza spazi ne' caratteri speciali" >&2; exit 2; }

c_ok(){   printf '  \033[32m✓\033[0m %s\n' "$*"; }
c_info(){ printf '  \033[36m·\033[0m %s\n' "$*"; }
c_warn(){ printf '  \033[33m!\033[0m %s\n' "$*"; }
c_err(){  printf '  \033[31m✗\033[0m %s\n' "$*" >&2; }
step(){   printf '\n\033[1m[%s]\033[0m %s\n' "$1" "$2"; }

[ "$PRINT_CONF" -eq 1 ] || [ "$(id -u)" -eq 0 ] || { c_err "Esegui con sudo/root."; exit 1; }
[ -d "$GALLERY_DIR" ] || { c_err "cartella gallery non trovata"; exit 1; }
[ "$PRINT_CONF" -eq 1 ] || command -v apache2ctl >/dev/null || { c_err "apache2ctl assente"; exit 1; }

# ------------------------------------------------------------------ contenuti
read -r -d '' NEW_CONF <<'EOF' || true
# /etc/apache2/conf-available/gallery.conf
# Revisione 2026-09: l'endpoint immagini (i.php, /i/, /t/) è pubblico per
# consentire l'hotlink da forum/siti esterni; tutto il resto resta dietro Basic Auth.
# Tranche 5 (2026-10): anche gli script dell'API sono fuori dalla Basic Auth,
# perche' ShareX, Flameshot e il webhook di Telegram non hanno la password:
# ognuno verifica da se' il suo token in intestazione (X-Api-Token, oppure
# X-Telegram-Bot-Api-Secret-Token). Solo questi quattro file, per nome.
# 2026-12: pubblici anche gli album condivisi (/a/TOKEN) e le pagine delle
# immagini (/p/CODICE), che si accendono una per una dal pannello.
# 1.1.0: si entra con la password OPPURE con una sessione aperta da una passkey.
# Apache controlla che esista il file della sessione; scadenza e revoca le
# ricontrolla l'app (_access.php).

<Directory @DIR@>
    Options -Indexes -MultiViews
    AllowOverride All

    RewriteEngine On
    RewriteBase @BASE@/
    RewriteRule ^i/([A-Za-z0-9_-]+)$ i.php?c=$1 [L,QSA]
    RewriteRule ^t/([A-Za-z0-9_-]+)$ i.php?c=$1&thumb=1 [L,QSA]
    RewriteRule ^a/([A-Za-z0-9_-]{22})$ album.php?k=$1 [L,QSA]
    RewriteRule ^a/([A-Za-z0-9_-]{22})/(zip|o)$ album.php?k=$1&m=$2 [L,QSA]
    RewriteRule ^a/([A-Za-z0-9_-]{22})/([it])/([A-Za-z0-9_-]{12})$ album.php?k=$1&m=$2&f=$3 [L,QSA]
    RewriteRule ^p/([A-Za-z0-9_-]+)$ page.php?c=$1 [L,QSA]
    RewriteRule ^p/([A-Za-z0-9_-]+)\.jpg$ page.php?c=$1&m=o [L,QSA]

    AuthType Basic
    AuthName "Gallery - Accesso riservato"
    AuthUserFile /etc/apache2/.htpasswd-gallery

    <RequireAny>
        # pubblico: la consegna delle immagini (anche i link a scadenza /i/TOKEN)
        Require expr %{REQUEST_URI} =~ m#^@BASE@/(i\.php$|i/[A-Za-z0-9_-]+$|t/[A-Za-z0-9_-]+$)#
        # pubblico: album condivisi (/a/TOKEN) e pagine delle immagini (/p/CODICE);
        # token, scadenza e password li controllano album.php e page.php
        Require expr %{REQUEST_URI} =~ m#^@BASE@/((album|page)\.php$|a/[A-Za-z0-9_-]{22}(/(zip|o|[it]/[A-Za-z0-9_-]{12}))?$|p/[A-Za-z0-9_-]+(\.jpg)?$)#
        # API: niente password, ogni script chiede il suo token in intestazione
        Require expr %{REQUEST_URI} =~ m#^@BASE@/api/(upload|images|image|telegram)\.php$#
        # pagina d'ingresso, con l'accesso con passkey
        Require expr %{REQUEST_URI} =~ m#^@BASE@/entra\.php$#
        # tutto il resto: una sessione aperta con una passkey, o la password
        Require expr "%{HTTP_COOKIE} =~ m#(?:^|; )gallery_s=([a-f0-9]{64})(?:;|$)# && -f '@SESS@/' . sha1($1)"
        Require valid-user
    </RequireAny>

    # Qui solo la password: serve per aggiungere una passkey, una sessione non basta
    <Files "password.php">
        Require valid-user
    </Files>

    # Se c'e' almeno una passkey, al posto della finestra della password compare
    # la pagina d'ingresso; la finestra resta su password.php. (THE_REQUEST:
    # con ErrorDocument REQUEST_URI e' gia' quello di entra.php)
    ErrorDocument 401 @BASE@/entra.php
    Header always unset WWW-Authenticate "expr=-f '@SESS@/attive' && %{THE_REQUEST} !~ m#^[A-Z]+ @BASE@/password\.php[ ?]#"
</Directory>

# Doppio lucchetto: file che non devono mai uscire, anche se raggiunti direttamente
<Files ~ "\.(db|db-wal|db-shm|sqlite|sql|md|log|bak|sh)$">
    Require all denied
</Files>
<Files "secret.php">
    Require all denied
</Files>
EOF

NEW_CONF="${NEW_CONF//@DIR@/"$GALLERY_DIR"}"
NEW_CONF="${NEW_CONF//@BASE@/"$BASE"}"
NEW_CONF="${NEW_CONF//@SESS@/"$SESS"}"
# Cartella che non corrisponde all'indirizzo sotto /var/www/html: serve un Alias.
# Con un dominio tutto suo no: li' la cartella e' il DocumentRoot del sito.
if [ -n "$BASE" ] && [ "$GALLERY_DIR" != "/var/www/html$BASE" ]; then
  NEW_CONF="${NEW_CONF/<Directory /"Alias $BASE $GALLERY_DIR"$'\n\n'"<Directory "}"
fi
if [ "$PRINT_CONF" -eq 1 ]; then printf '%s\n' "$NEW_CONF"; exit 0; fi

# config.php nato prima di BASE_PATH: ignorerebbe il percorso scelto
if [ -f "$GALLERY_DIR/config.php" ] && [ "$BASE" != /gallery ] && ! grep -q BASE_PATH "$GALLERY_DIR/config.php"; then
  c_err "config.php non conosce BASE_PATH: rifallo da config.sample.php (cp config.sample.php config.php) e rilancia"; exit 1
fi

# =========================================================== 1) apache conf
if [ "$SKIP_APACHE" -eq 1 ]; then
  step 1 "Apache — SALTATO (--skip-apache)"
else
  step 1 "Apache — nuova gallery.conf"
  if [ -f "$CONF_FILE" ] && [ "$(cat "$CONF_FILE")" = "$NEW_CONF" ]; then
    c_ok "già aggiornata: $CONF_FILE"
  else
    if [ -f "$CONF_FILE" ]; then
      cp -p "$CONF_FILE" "$CONF_FILE.bak.$TS"
      c_info "backup: $CONF_FILE.bak.$TS"
    fi
    printf '%s\n' "$NEW_CONF" > "$CONF_FILE"
    c_info "scritto: $CONF_FILE"

    if ! apache2ctl configtest >"/tmp/gallery_configtest.$$" 2>&1; then
      c_err "configtest FALLITO:"
      sed 's/^/      /' "/tmp/gallery_configtest.$$" >&2
      rm -f "/tmp/gallery_configtest.$$"
      if [ -f "$CONF_FILE.bak.$TS" ]; then
        cp -p "$CONF_FILE.bak.$TS" "$CONF_FILE"
        c_info "backup ripristinato: $CONF_FILE"
      else
        rm -f "$CONF_FILE"
        c_info "file rimosso (non esisteva prima)"
      fi
      exit 1
    fi
    rm -f "/tmp/gallery_configtest.$$"
    c_ok "configtest: Syntax OK"

    # assicura che la conf sia abilitata (symlink in conf-enabled/)
    if [ ! -e "$CONF_LINK" ] && command -v a2enconf >/dev/null; then
      a2enconf gallery >/dev/null && c_info "a2enconf gallery"
    fi

    if command -v systemctl >/dev/null; then systemctl reload apache2
    else service apache2 reload; fi
    c_ok "apache2 ricaricato"
  fi
fi

# =========================================================== 2) secret.php
step 2 "API token — gallery/secret.php"
have_token=0
if [ -f "$SECRET_FILE" ]; then
  if php -r '$s=@include $argv[1]; exit(is_array($s) && !empty($s["API_TOKEN"]) && strlen($s["API_TOKEN"])>=16 ? 0 : 1);' "$SECRET_FILE"; then
    have_token=1
  fi
fi
if [ "$have_token" -eq 1 ]; then
  c_ok "secret.php già presente con un token valido — lasciato invariato"
elif [ -f "$SECRET_FILE" ]; then
  # senza token principale si usano quelli del pannello; riscrivere il file
  # cancellerebbe DB_PATH, ALLOWED_HOSTS e il bot
  c_ok "secret.php presente senza API_TOKEN — lasciato invariato (i token si creano nel pannello, Strumenti)"
else
  NEWTOK="$(php -r 'echo bin2hex(random_bytes(24));')"
  ( umask 027; cat > "$SECRET_FILE" <<PHP
<?php
// generato da apply_root_tasks.sh il $TS — non committare, non condividere
return [
    'API_TOKEN'     => '$NEWTOK',
    'ALLOWED_HOSTS' => ['$HOST'],
    'BASE_PATH'     => '${BASE:-/}',
];
PHP
  )
  chown root:"$WEB_GROUP" "$SECRET_FILE"
  chmod 640 "$SECRET_FILE"
  c_ok "creato $SECRET_FILE (root:$WEB_GROUP, 640)"
  printf '  \033[1mAPI_TOKEN = %s\033[0m\n' "$NEWTOK"
  c_warn "annota il token adesso: non verrà più mostrato."
fi

# =========================================================== 3) htpasswd
step 3 "Password Basic Auth (utente admin)"
if [ "$ASSUME_YES" -eq 1 ]; then
  c_info "saltato (--yes). Per cambiarla:  sudo htpasswd $HTPASSWD_FILE admin"
else
  read -r -p "  Reimpostare adesso la password di 'admin'? [y/N] " ans || ans=""
  case "$ans" in
    y|Y|s|S)
      [ -f "$HTPASSWD_FILE" ] || : > "$HTPASSWD_FILE"
      htpasswd "$HTPASSWD_FILE" admin
      chown root:"$WEB_GROUP" "$HTPASSWD_FILE"; chmod 640 "$HTPASSWD_FILE"
      c_ok "password aggiornata"
      ;;
    *) c_info "lasciata invariata" ;;
  esac
fi

# =========================================================== 4) migrate
step 4 "Schema + FTS5 — php migrate.php (come $WEB_USER)"
if [ -f "$GALLERY_DIR/migrate.php" ]; then
  if ( cd "$GALLERY_DIR" && sudo -u "$WEB_USER" php migrate.php ) >"/tmp/gallery_migrate.$$" 2>&1; then
    sed 's/^/  /' "/tmp/gallery_migrate.$$"
    c_ok "migrazione completata"
  else
    sed 's/^/  /' "/tmp/gallery_migrate.$$" >&2
    c_warn "migrate.php ha restituito un errore (vedi sopra) — proseguo"
  fi
  rm -f "/tmp/gallery_migrate.$$"
  # eventuali file WAL creati devono restare del web user, ovunque stia il DB
  DBDIR="$(dirname "$DB_PATH")"
  for f in "$(basename "$DB_PATH")" "$(basename "$DB_PATH")-wal" "$(basename "$DB_PATH")-shm"; do
    [ -e "$DBDIR/$f" ] && chown "$WEB_USER":"$WEB_GROUP" "$DBDIR/$f"
  done
else
  c_warn "migrate.php non trovato — salto"
fi

# =========================================================== 5) verifica
if [ "$SKIP_VERIFY" -eq 1 ]; then
  step 5 "Verifica — SALTATA (--skip-verify)"
else
  step 5 "Verifica su https://$HOST$BASE/  (loopback su 127.0.0.1)"
  RES=(--resolve "$HOST:443:127.0.0.1" --resolve "$HOST:80:127.0.0.1")
  CURL=(curl -sS -k --max-time 15 "${RES[@]}" -o /dev/null -w '%{http_code}')
  SHORT="$(sqlite3 "file:$DB_PATH?immutable=1" 'SELECT short FROM images ORDER BY created_at DESC LIMIT 1' 2>/dev/null || true)"
  fail=0

  code="$("${CURL[@]}" "https://$HOST$BASE/" || true)"
  [ "$code" = "401" ] && c_ok "galleria protetta (HTTP $code)" || { c_err "galleria: atteso 401, ricevuto $code"; fail=1; }

  code="$("${CURL[@]}" "https://$HOST$BASE/admin/" || true)"
  [ "$code" = "401" ] && c_ok "admin protetto (HTTP $code)" || { c_err "admin: atteso 401, ricevuto $code"; fail=1; }

  if [ -n "$SHORT" ]; then
    read -r code ctype < <(curl -sS -k --max-time 15 "${RES[@]}" -o /dev/null \
        -w '%{http_code} %{content_type}' "https://$HOST$BASE/i/$SHORT" || echo "000 -")
    if [ "$code" = "200" ] && printf '%s' "$ctype" | grep -qi '^image/'; then
      c_ok "immagine pubblica senza credenziali (HTTP $code, $ctype)"
    else
      c_err "immagine /i/$SHORT: atteso 200 image/*, ricevuto $code $ctype"; fail=1
    fi
  else
    c_warn "nessuno short nel DB: salto il test hotlink"
  fi

  # API: senza token deve rispondere l'app (401 in JSON), non Apache (401 Basic)
  read -r code auth < <(curl -sS -k --max-time 15 "${RES[@]}" -o /dev/null -D - "https://$HOST$BASE/api/images.php" 2>/dev/null \
      | awk 'NR==1{c=$2} tolower($1)=="www-authenticate:"{a="basic"} END{print c, (a?a:"-")}' || echo "000 -")
  if [ "$code" = "401" ] && [ "$auth" = "-" ]; then c_ok "API raggiungibile con il solo token (senza token: 401 dell'app)"
  elif [ "$auth" = "basic" ]; then c_err "API ancora dietro Basic Auth (passo 1 saltato o conf non ricaricata)"; fail=1
  else c_warn "API: risposta inattesa ($code) — codice della Tranche 5 non ancora installato?"; fi

  code="$("${CURL[@]}" "https://$HOST$BASE/view.php" || true)"
  [ "$code" = "401" ] && c_ok "view.php protetto (HTTP $code)" || { c_err "view.php: atteso 401, ricevuto $code"; fail=1; }

  code="$("${CURL[@]}" "https://$HOST$BASE/entra.php" || true)"
  [ "$code" = "200" ] && c_ok "pagina d'ingresso (HTTP $code)" || { c_err "entra.php: atteso 200, ricevuto $code"; fail=1; }

  code="$("${CURL[@]}" -b "gallery_s=$(printf '0%.0s' {1..64})" "https://$HOST$BASE/admin/" || true)"
  [ "$code" = "401" ] && c_ok "sessione inventata rifiutata (HTTP $code)" || { c_err "sessione inventata: atteso 401, ricevuto $code"; fail=1; }

  echo
  if [ "$fail" -eq 0 ]; then c_ok "TUTTO OK"; else
    c_err "Alcuni controlli sono falliti — vedi sopra."
    c_info "se il passo 1 è stato saltato, gli URL immagine sono ancora sotto auth (normale)."
    exit 1
  fi
fi

echo
c_ok "Fatto."
