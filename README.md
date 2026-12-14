# SK-Wizard

Fast bulk email sender for Windows. Install it, add your SMTP servers, sender name and email, paste your recipients, write the message and click **Send**.

Built on PHP 8.3 + [PHPMailer](https://github.com/PHPMailer/PHPMailer) 7.x, packaged as a desktop app with [PHP Desktop](https://github.com/cztomczak/phpdesktop).

## Install (Windows 10/11, 64-bit)

1. Run `SK-Wizard-Setup.exe` (no admin rights needed; installs to `%LOCALAPPDATA%\Programs\SK-Wizard`).
2. Start **SK-Wizard** from the desktop or Start menu.

Your settings, SMTP servers, unsubscribe list and send history are stored in `%APPDATA%\SK-Wizard` and kept on upgrade/uninstall.

## Using it

- **SMTP Servers**: add one or more SMTPs (host, port, security, username, password), or bulk import `host|port|user|pass|tls`. Each SMTP has its own *max per second*, *max per day* and *warm-up*. Use **Test** to check the login.
- **Send**: sender name/email, subject, message (HTML or text), recipients (paste or import CSV/TXT), then **Send**. **Pause**, **Continue** and **Stop** work at any time; stopped or interrupted sends can be continued later from **History** without resending to anyone.

Sending options (all set by you, 0 = off):

| Option | What it does |
|---|---|
| Threads | Parallel SMTP connections |
| Change SMTP every N emails | Send N emails through one SMTP, then move to the next. 0 = use all SMTPs together |
| Recipients per email (BCC) | 1 = one personal email per recipient. Higher = that many recipients in BCC per email (no personal placeholders/unsubscribe links) |
| Pause after every N emails / Pause length | Send N emails, wait, continue automatically |
| Start time | Schedule the send |

### SMTP protection

- Per-SMTP speed and daily limits; **warm-up** starts a new SMTP at a low daily volume and grows it every day.
- If an SMTP answers with throttling (421/450/451 "too many", "rate limit"...) or blocking ("blocked", "spam", "blacklist", Spamhaus...), it is paused automatically for the time set in Settings (longer each time it repeats), its emails move to your other SMTPs, and it resumes later. Wrong passwords and unreachable SMTPs are paused too.
- Hard bounces (550 "user unknown"...) are added to the unsubscribe list; the send pauses itself if more than 10% bounce.
- Invalid, duplicate, unsubscribed and role addresses (abuse@, postmaster@, noreply@...) are removed before sending, and recipients are interleaved by domain so no provider gets bursts.

No software can guarantee an SMTP never gets blacklisted: that depends on sending only to people who opted in, low bounce/complaint rates and correct DNS. These features stop SK-Wizard itself from being the cause.

### Inbox placement

- DKIM signing (generate the key in **Settings**, publish the TXT record it shows), covering the unsubscribe headers.
- `List-Unsubscribe` + one-click `List-Unsubscribe-Post` (required by Gmail/Yahoo for bulk senders).
- HTML + plain-text versions, `Message-ID` on your domain, `Reply-To`, `Return-Path`, `Feedback-ID`, no `X-Mailer`.
- **Settings > DNS check** verifies SPF, DKIM, DMARC, MX and reverse DNS.

Checklist: SPF and DKIM on your sending domain, DMARC (`v=DMARC1; p=none; rua=mailto:...` to start), reverse DNS matching the server hostname, sender/Return-Path/DKIM on the same domain, warm up new SMTPs, only mail opted-in recipients, include a visible unsubscribe link and postal address. Test with [mail-tester.com](https://www.mail-tester.com) and watch [Google Postmaster Tools](https://postmaster.google.com).

Placeholders: `{{email}}`, `{{name}}`, any CSV column (e.g. `{{first_name}}`), fallbacks `{{name|friend}}`, `{{unsubscribe_url}}` (when an unsubscribe URL is set in Settings).

## Speed

Each thread keeps a persistent SMTP connection with `TCP_NODELAY`. Against a local SMTP sink (8 vCPU, DKIM on) it sends ~2,000 emails/second with 16 threads. Real-world speed is limited by your SMTP providers' limits, which is what the per-SMTP limits are for.

## Development

Requires PHP 8.1+ (`openssl`, `mbstring`) and Composer.

```bash
composer install
php -S 127.0.0.1:8080 -t public          # the app UI in a browser
php bin/test-smtp.php [--to=you@x.com]   # test the saved SMTPs
php bin/send.php --list=lists/sample.csv --template=templates/welcome [--dry-run]
php bin/check-dns.php yourdomain.com --selector=skw --ip=1.2.3.4
```

`SKWIZARD_DATA=/some/dir` overrides the data folder (default `~/.skwizard`, `%APPDATA%\SK-Wizard` on Windows).

Build the installer (Linux, needs `composer`, `nsis`, `curl`, `unzip`, `cabextract`):

```bash
./installer/build.sh        # -> dist/SK-Wizard-Setup.exe
```
