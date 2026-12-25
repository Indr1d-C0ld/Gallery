<?php
/* Aggiungere una passkey dal pannello, Accessi. JSON, solo POST con il token
 * CSRF e solo dopo la password (password.php).
 *   action=options   parametri con una sfida nuova
 *   action=register  registra la passkey appena creata */
require_once __DIR__ . "/../config.php";
require_once __DIR__ . "/../_images.php";
require_once __DIR__ . "/../_access.php";

require_login();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); header('Allow: POST'); exit("si usa dal pannello, Accessi\n"); }
csrf_check();
if (!password_is_fresh()) access_json(403, ['ok' => false, 'error' => 'È passato troppo tempo: ricarica la pagina e conferma la password.']);
$user = (string) current_user();
try {
  switch (post_str('action')) {
    case 'options':  access_json(200, ['ok' => true, 'options' => passkey_create_options($user)]);
    case 'register':
      $name = passkey_register($user, $_POST, post_str('name'));
      $_SESSION['flash'] = "Passkey «{$name}» aggiunta: la prossima volta puoi entrare con quella";
      access_json(200, ['ok' => true]);
  }
  access_json(400, ['ok' => false, 'error' => 'Richiesta non valida.']);
} catch (AccessError $e) {
  access_json(400, ['ok' => false, 'error' => $e->getMessage()]);
}
