<?php
/* Entrare con la password: gallery.conf qui accetta solo quella, mai una
 * sessione con passkey, e il browser mostra la sua finestra. Serve anche a
 * confermare la password prima di aggiungere una passkey. */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/_images.php';
require_once __DIR__ . '/_access.php';

header('Cache-Control: no-store');
$u = apache_user();
if ($u === null) { http_response_code(401); header('WWW-Authenticate: Basic realm="Gallery - Accesso riservato"'); exit("serve la password\n"); }
password_mark();
access_log('password', true, $u);
header('Location: ' . access_next(get_str('next')), true, 303);
