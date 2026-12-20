<?php

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require 'PHPMailer/src/Exception.php';
require 'PHPMailer/src/PHPMailer.php';
require 'PHPMailer/src/SMTP.php';

require_once('auth.php');

function clean_address_value($value) {
  return preg_replace('/^[\s\x{00A0}\x{200B}-\x{200D}\x{FEFF}]+|[\s\x{00A0}\x{200B}-\x{200D}\x{FEFF}]+$/u', '', (string) $value);
}

// Splits a recipient list on unquoted commas or semicolons.
function split_address_list($raw) {
  $parts = [];
  $current = '';
  $in_quotes = false;
  $escaped = false;
  $len = strlen($raw);
  for ($i = 0; $i < $len; $i++) {
    $ch = $raw[$i];
    if ($escaped) {
      $current .= $ch;
      $escaped = false;
      continue;
    }
    if ($ch === '\\' && $in_quotes) {
      $current .= $ch;
      $escaped = true;
      continue;
    }
    if ($ch === '"') {
      $in_quotes = !$in_quotes;
      $current .= $ch;
      continue;
    }
    if (!$in_quotes && ($ch === ',' || $ch === ';')) {
      $trimmed = clean_address_value($current);
      if ($trimmed !== '') {
        $parts[] = $trimmed;
      }
      $current = '';
      continue;
    }
    $current .= $ch;
  }
  $trimmed = clean_address_value($current);
  if ($trimmed !== '') {
    $parts[] = $trimmed;
  }
  return $parts;
}

// Parses "Name <email>" or a plain address into [email, name].
function parse_mailbox($value) {
  $value = clean_address_value($value);
  if (preg_match('/^(.*)<([^>]+)>$/', $value, $m)) {
    return [clean_address_value($m[2]), trim(clean_address_value($m[1]), " \t\"'")];
  }
  return [$value, ''];
}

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

  $invalid_fields = [];
  $invalid_details = [];

  [$from_email, $from_parsed_name] = parse_mailbox($config['from_email']);
  $from_name = clean_address_value($config['from_name'] !== '' ? $config['from_name'] : $from_parsed_name);
  if (!$mail->setFrom($from_email, $from_name)) {
    $invalid_fields[] = 'from_email';
    $invalid_details[] = "from_email={$from_email}";
  }

  $seen_recipients = [];
  $to_count = 0;
  foreach (['to' => 'addAddress', 'cc' => 'addCC', 'bcc' => 'addBCC'] as $type => $method) {
    $field = $type . '_email';
    if (empty($config[$field])) {
      continue;
    }
    foreach (split_address_list($config[$field]) as $entry) {
      [$address, $name] = parse_mailbox($entry);
      $key = strtolower($address);
      if (isset($seen_recipients[$key])) {
        continue; // avoid PHPMailer returning false on duplicate addresses
      }
      if (!$mail->$method($address, $name)) {
        if (!in_array($field, $invalid_fields, true)) {
          $invalid_fields[] = $field;
        }
        $invalid_details[] = "{$field}={$entry}";
        continue;
      }
      $seen_recipients[$key] = true;
      if ($type === 'to') {
        $to_count++;
      }
    }
  }
  if ($to_count === 0 && !in_array('to_email', $invalid_fields, true)) {
    $invalid_fields[] = 'to_email';
    $invalid_details[] = 'to_email=(empty)';
  }

  if (!empty($config['reply_to_email'])) {
    [$reply_email, $reply_parsed_name] = parse_mailbox($config['reply_to_email']);
    $reply_name = clean_address_value(($config['reply_to_name'] ?? '') !== '' ? $config['reply_to_name'] : $reply_parsed_name);
    if (!$mail->addReplyTo($reply_email, $reply_name)) {
      $invalid_fields[] = 'reply_to_email';
      $invalid_details[] = "reply_to_email={$config['reply_to_email']}";
    }
  }

  if (count($invalid_fields) > 0) {
    http_response_code(400);
    error_log('Mailer error: invalid email address(es): ' . implode(', ', $invalid_details));
    echo 'Invalid email address in field: ' . implode(', ', $invalid_fields);
    return false;
  }

  $sent_recipients = [];
  $failed_recipients = [];
  $mail->action_function = static function ($is_sent, $to, $cc, $bcc, $subject, $body, $from) use (&$sent_recipients, &$failed_recipients) {
    foreach (array_merge((array) $to, (array) $cc, (array) $bcc) as $recipient) {
      $addr = is_array($recipient) ? ($recipient[0] ?? '') : (string) $recipient;
      if ($addr === '') {
        continue;
      }
      if ($is_sent) {
        $sent_recipients[] = $addr;
      } else {
        $failed_recipients[] = $addr;
      }
    }
  };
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
    $log_msg = 'Mailer error: ' . $mail->ErrorInfo;
    if (count($sent_recipients) > 0 || count($failed_recipients) > 0) {
      $log_msg .= ' [accepted: ' . implode(', ', array_unique($sent_recipients))
        . '; rejected: ' . implode(', ', array_unique($failed_recipients))
        . '; from: ' . $from_email . ']';
    }
    error_log($log_msg); // detailed info stays in the server log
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
$allow_from_override = filter_var($ini_config['allow_from_override'] ?? true, FILTER_VALIDATE_BOOLEAN);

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
if (!$allow_from_override) {
  // Keep From locked to config.ini to prevent sender/SPF/DKIM mismatch or spoofing.
  $config_only_keys = array_merge($config_only_keys, ['from_email', 'from_name']);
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
