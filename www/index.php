<?php

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require 'PHPMailer/src/Exception.php';
require 'PHPMailer/src/PHPMailer.php';
require 'PHPMailer/src/SMTP.php';

require_once('auth.php');

function send_email($config, $use_smtp) {
  // echo print_r($config, true);
  $mail = new PHPMailer;
  if ($use_smtp) {
    $mail->isSMTP();
    $mail->SMTPDebug = 0; // 0 = off (for production use) - 1 = client messages - 2 = client and server messages
    $mail->Host = $config['smtp_host']; // use $mail->Host = gethostbyname('smtp.gmail.com'); // if your network does not support SMTP over IPv6
    $mail->Port = $config['smtp_port']; // TLS only
    $mail->SMTPSecure = 'tls'; // ssl is depracated
    $mail->SMTPAuth = true;
    $mail->Username = $config['smtp_user'];
    $mail->Password = $config['smtp_pass'];
  } else {
    $mail->isMail(); // send via PHP's default mail()
  }
  $mail->setFrom($config['from_email'], $config['from_name']);
  foreach (explode(',', $config['to_email']) as $address) {
    $address = trim($address);
    if ($address !== '') {
      $mail->addAddress($address);
    }
  }
  foreach (['cc' => 'addCC', 'bcc' => 'addBCC'] as $type => $method) {
    if (!empty($config[$type . '_email'])) {
      foreach (explode(',', $config[$type . '_email']) as $address) {
        $address = trim($address);
        if ($address !== '') {
          $mail->$method($address);
        }
      }
    }
  }
  if (!empty($config['reply_to_email'])) {
    $mail->addReplyTo($config['reply_to_email'], $config['reply_to_name'] ?? '');
  }
  if (!empty($config['custom_headers'])) {
    foreach (preg_split('/\r\n|\r|\n/', $config['custom_headers']) as $header) {
      if (trim($header) !== '') {
        $mail->addCustomHeader(trim($header));
      }
    }
  }
  $mail->Subject = $config['subject'];
  if (!empty($config['message_html'])) {
    $mail->msgHTML($config['message_html']); //$mail->msgHTML(file_get_contents('contents.html'), __DIR__); //Read an HTML message body from an external file, convert referenced images to embedded,
    if (!empty($config['message_plain'])) {
      $mail->AltBody = $config['message_plain'];
    }
  } else {
    $mail->Body = $config['message_plain']; // plain-text only message
  }
  if (isset($_FILES['attachment'])) {
    $files = $_FILES['attachment'];
    if (is_array($files['name'])) {
      foreach ($files['name'] as $i => $name) {
        if ($files['error'][$i] === UPLOAD_ERR_OK) {
          $mail->addAttachment($files['tmp_name'][$i], $name, 'base64', $files['type'][$i]);
        }
      }
    } else {
      $mail->addAttachment($files['tmp_name'], $files['name'], 'base64', $files['type']);
    }
  }

  $success = $mail->send();
  if (!$success) {
    http_response_code(400);
    error_log('Mailer error: ' . $mail->ErrorInfo); // detailed info stays in the server log
    echo 'Mailer Error: unable to send email';
  }
  return $success;
}

// Config lives outside the web root (parent directory of www/).
$config_filename = dirname(__DIR__) . '/config.ini';
$ini_config = @parse_ini_file($config_filename, FALSE); // suppressed: a warning would leak the server path and prevent the 500 status
if ($ini_config === FALSE) {
  http_response_code(500);
  exit;
}

if (!isset($ini_config['api_token'])) {
  http_response_code(500);
  exit;
}

// IP whitelist: when allowed_ips is set, only those addresses may use the API.
// Relies on REMOTE_ADDR only; X-Forwarded-For is never trusted (spoofable).
$allowed_ips = array_filter(array_map('trim', explode(',', $ini_config['allowed_ips'] ?? '')));
if (count($allowed_ips) > 0 && !in_array($_SERVER['REMOTE_ADDR'] ?? '', $allowed_ips, true)) {
  http_response_code(403);
  exit;
}

$bearer_token = get_bearer_token();
if (!is_string($bearer_token) || !hash_equals((string) $ini_config['api_token'], $bearer_token)) {
  http_response_code(401);
  exit;
}

$use_smtp = filter_var($ini_config['use_smtp'] ?? true, FILTER_VALIDATE_BOOLEAN);

$mail_config_keys = [
  'to_email',
  'subject',
  'message_html',
  'message_plain',
  'from_email',
  'from_name',
  'cc_email',
  'bcc_email',
  'reply_to_email',
  'reply_to_name',
  'custom_headers',
];

$config_only_keys = [];
if ($use_smtp) {
  // SMTP connection settings are read from config.ini only, never from the request.
  $config_only_keys = ['smtp_host', 'smtp_user', 'smtp_pass', 'smtp_port'];
  $mail_config_keys = array_merge($mail_config_keys, $config_only_keys);
}

$mail_config = [];
$missing_field_names = [];

$optional_keys = ['message_html', 'message_plain', 'cc_email', 'bcc_email', 'reply_to_email', 'reply_to_name', 'custom_headers'];

foreach ($mail_config_keys as $key) {
  if (in_array($key, $optional_keys, true) && !isset($_POST[$key]) && !isset($ini_config[$key])) {
    continue; // optional; at least one body field is required, checked below
  }
  if (in_array($key, $config_only_keys, true)) {
    if (!isset($ini_config[$key])) {
      $missing_field_names[] = $key;
    } else {
      $mail_config[$key] = trim($ini_config[$key]);
    }
    continue;
  }
  if (!isset($_POST[$key]) && !isset($ini_config[$key])) {
    $missing_field_names[] = $key;
    continue;
  }
  $mail_config[$key] = trim($_POST[$key] ?? $ini_config[$key]);
}

if (sizeof($missing_field_names) > 0) {
  $missing_field_names_str = implode(', ', $missing_field_names);
  http_response_code(400);
  echo "Missing field names: '{$missing_field_names_str}'";
  exit;
}

if (empty($mail_config['message_html']) && empty($mail_config['message_plain'])) {
  http_response_code(400);
  echo "Missing field names: 'message_html or message_plain'";
  exit;
}

if (send_email($mail_config, $use_smtp)) {
  http_response_code(200);
}
