<?php
/* Ingresso: la pagina che Apache mostra a chi non e' entrato (ErrorDocument
 * 401) e, con POST, l'accesso con passkey. Pubblico in gallery.conf: qui non
 * conta nessun nome arrivato con la richiesta. Vedi _access.php.
 *   action=options  parametri con una sfida nuova
 *   action=login    verifica la firma e apre la sessione */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/_images.php';
require_once __DIR__ . '/_access.php';

$direct = parse_url(in_str($_SERVER, 'REQUEST_URI'), PHP_URL_PATH) === base_path() . '/entra.php';
if ($direct && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
  if (access_blocked()) access_json(429, ['ok' => false, 'error' => 'Troppi tentativi: riprova fra un quarto d\'ora, o usa la password.']);
  $act = post_str('action');
  if ($act === 'options') access_json(200, ['ok' => true, 'options' => passkey_get_options()]);
  if ($act !== 'login')   access_json(400, ['ok' => false, 'error' => 'Richiesta non valida.']);
  try {
    $k = passkey_verify($_POST);
    access_session_open($k);
  } catch (AccessError $e) {
    access_log('passkey', false, $e->getMessage());
    access_json(403, ['ok' => false, 'error' => $e->getMessage()]);
  }
  session_regenerate_id(true);
  access_log('passkey', true, (string) $k['name']);
  access_json(200, ['ok' => true]);
}
if ($direct && access_session()) { header('Cache-Control: no-store'); header('Location: ' . $BASE_URL . '/', true, 303); exit; }
access_page();
