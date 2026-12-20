# Mailer - PHP API

Send emails using an HTTP PHP API using PHPMailer.

## Installation

- Just copy the `www` folder to your webserver.
- Rename `config.template.ini` to `config.ini` and set the fields. Put `config.ini` **next to the `www` folder, outside your web root** — the API reads it from the parent directory of `www/`. Never place it inside the web root.
- Set `allowed_ips` in `config.ini` to a comma-separated list of IP addresses allowed to use the API (matched against `REMOTE_ADDR`; leave empty to allow all). `X-Forwarded-For` is never trusted — if the API sits behind a reverse proxy, whitelist the proxy's IP or make sure the proxy sets `REMOTE_ADDR` correctly.
- The bundled `.htaccess` gives extra protection on Apache (allows only `index.php`); it is not needed for the config file anymore since that lives outside the web root.
- Set `use_smtp = false` in `config.ini` to send through PHP's default `mail()` instead of SMTP (like WordPress's default). The `smtp_*` fields are then not required.
- Set `allow_from_override = false` in `config.ini` to always send using `from_email` / `from_name` from `config.ini` (prevents sender/SPF/DKIM mismatch or same-domain spoofing).
- SMTP settings (`smtp_*`) are always read from `config.ini` and cannot be overridden per request.

## WordPress plugin

A companion plugin (`wp-mailer-api`) overrides WordPress's `wp_mail()` and sends all
WordPress emails through this API over HTTPS — useful when the WordPress server's
SMTP ports are blocked. Configure the API URL and token under **Settings → Mailer API**,
and make sure your WordPress server's IP is listed in `allowed_ips`.

## Request fields

- `to_email`, `cc_email`, and `bcc_email` accept comma- or semicolon-separated addresses (including `"Name <email>"` format). Invalid recipient addresses return HTTP `400` before sending instead of being silently skipped.
- Send `message_plain` without `message_html` for a plain-text email, or both for a multipart (HTML + plain) email. At least one of the two is required.
- `from_email` / `from_name` override the defaults from `config.ini` when provided.
- Attachments can be uploaded as `attachment` (single file) or `attachment[]` (multiple files) using `multipart/form-data`.
- Optional additional fields: `cc_email` / `bcc_email` (comma-separated), `reply_to_email` / `reply_to_name`, and `custom_headers` (one `Name: value` header per line).

## Usage examples

### PHP
```php
$headers = [
    'Content-type: application/x-www-form-urlencoded',
    "Authorization: Bearer API_TOKEN_GOES_HERE",
];

$data = http_build_query([
    'to_email' => 'john.doe@example.com',
    'subject' => 'Test email',
    'message_html' => 'HTML message body',
]);

$context = stream_context_create([
  'http' => [
      'method' => 'POST',
      'header' => implode("\r\n", $headers),
      'content' => $data,
  ],
]);

$response = file_get_contents('https://example.com/mailer/', FALSE, $context);

if ($response === FALSE) {
  die('Error: Unable to send the request.');
}
```

### JavaScript

```javascript
const options = {
  method: 'POST',
  headers: {
    'Content-Type': 'application/x-www-form-urlencoded',
    Authorization: 'Bearer API_TOKEN_GOES_HERE'
  },
  body: new URLSearchParams({
    to_email: 'john.doe@example.com',
    subject: 'Test email',
    message_html: 'HTML message body',
  })
};

fetch('https://example.com/mailer/', options)
  .then(response => response.json())
  .then(response => console.log(response))
  .catch(err => console.error(err));
```

### Python

```python
import http.client

conn = http.client.HTTPSConnection("example.com")

payload = "to_email=john.doe@example.com&subject=Test%20email&message_html=HTML%20message%20body"

headers = {
    'Content-Type': "application/x-www-form-urlencoded",
    'Authorization': "Bearer API_TOKEN_GOES_HERE"
    }

conn.request("POST", "/mailer/", payload, headers)

res = conn.getresponse()
data = res.read()

print(data.decode("utf-8"))
```

## License

LGPL-2.1 — see `LICENSE`. You may use, modify and redistribute this code under the
terms of the LGPL (keep license and copyright notices, and share derivative works
under the same license). The bundled PHPMailer (7.4.1) is also LGPL-2.1; its license
and notices are kept in `www/PHPMailer/`.
