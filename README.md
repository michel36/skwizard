# SK-Wizard

Fast, concurrent PHP SMTP mailer built on [PHPMailer](https://github.com/PHPMailer/PHPMailer) 7.x, with the sending practices that decide inbox vs. spam built in.

## Features

**Speed**
- Parallel worker processes (`pcntl_fork`), each with its own persistent keep-alive SMTP connection.
- `TCP_NODELAY` on SMTP sockets (removes the ~40 ms Nagle/delayed-ACK stall per SMTP command, ~12x faster per connection).
- Multiple SMTP servers: workers are spread across them round-robin.
- Recipients interleaved by domain so Gmail/Outlook/Yahoo never get bursts of consecutive messages.
- Per-worker rate limit, retry with exponential backoff for temporary (4xx / network) errors, no retry on permanent 5xx.
- Resume: re-running a campaign skips everyone already sent. Ctrl-C stops cleanly.

**Inbox rate**
- DKIM signing (key generator included), covering the unsubscribe headers.
- `List-Unsubscribe` + `List-Unsubscribe-Post` one-click (RFC 8058), required by Gmail/Yahoo for bulk senders.
- Multipart HTML + plain text (auto-generated if no `body.txt`), UTF-8, quoted-printable.
- Envelope sender (`Return-Path`), `Reply-To`, `Message-ID` on your own domain, `Feedback-ID`, no `X-Mailer`.
- Address validation, de-duplication, suppression list.
- `check-dns.php` checks SPF, DKIM, DMARC, MX and reverse DNS.

## Requirements

PHP 8.1+ CLI with `pcntl`, `posix`, `openssl`, `mbstring`; Composer.

```bash
composer install
cp config/config.example.php config/config.php   # then edit
```

## Usage

```bash
# 1. Check SMTP connectivity/auth (optionally send yourself a test)
php bin/test-smtp.php --to=you@yourdomain.com

# 2. DKIM key + DNS checks
php bin/dkim-keygen.php yourdomain.com mail          # prints the TXT record to publish
php bin/check-dns.php yourdomain.com --selector=mail --ip=YOUR_SERVER_IP

# 3. Preview without sending (writes var/preview-<campaign>.eml)
php bin/send.php --list=lists/subscribers.csv --template=templates/welcome --dry-run

# 4. Send
php bin/send.php --list=lists/subscribers.csv --template=templates/welcome \
    --campaign=dec-newsletter --workers=8 --rate=5
```

Options for `send.php`: `--campaign`, `--workers`, `--rate` (msg/s per worker, 0 = unlimited), `--subject`, `--config`, `--dry-run`, `--yes`.
Results are written to `logs/<campaign>.w<N>.jsonl` (one JSON line per recipient with status, attempts, SMTP code, error).

### Recipient list

CSV with a header row and an `email` column. Every column is available in templates:

```csv
email,first_name,last_name
alice@example.com,Alice,Smith
```

Suppressed addresses (unsubscribes, bounces, complaints) go one per line in `lists/suppression.txt`.

### Templates

A template is a directory with `subject.txt`, `body.html` and optional `body.txt`.
Placeholders: `{{first_name}}`, `{{first_name|fallback}}`, `{{email}}`, `{{unsubscribe_url}}`, `{{campaign}}`, any CSV column.

## Deliverability checklist

Speed only helps if mail lands in the inbox:

1. **SPF**: one TXT record on your domain including your server, ending in `~all` or `-all`.
2. **DKIM**: `bin/dkim-keygen.php`, publish the TXT record, set `dkim.enabled = true`.
3. **DMARC**: start with `v=DMARC1; p=none; rua=mailto:dmarc@yourdomain.com`, tighten later.
4. **Reverse DNS**: server IP PTR must match the `helo` hostname (set it at your VPS provider).
5. **Alignment**: `from`, `return_path` and DKIM domain should all be your domain.
6. **Warm up** a new IP/domain: start at a few hundred per day and grow gradually; keep `rate` low at first.
7. **Only mail opted-in recipients**, honor unsubscribes immediately (add them to the suppression list), remove hard bounces.
8. Include a physical address and a visible unsubscribe link (see `templates/welcome`).
9. Test with [mail-tester.com](https://www.mail-tester.com) and watch [Google Postmaster Tools](https://postmaster.google.com).

## Speed tuning

Throughput = `workers x rate`. Most providers and receiving servers throttle aggressive senders, so raising `workers`
beyond what your SMTP server allows causes 4xx deferrals and hurts reputation. Typical starting point on your own
server: `--workers=8 --rate=5` (~40 msg/s), raise gradually while watching the failure count in the logs.

Measured against a local SMTP sink on an 8 vCPU box, 4,900 messages, DKIM on:

| Workers | Time | Throughput |
|---|---|---|
| 1 | 15.6 s | 314 msg/s |
| 4 | 4.0 s | 1,221 msg/s |
| 8 | 2.7 s | 1,801 msg/s |
| 16 | 2.4 s | 2,014 msg/s |

Real-world speed is capped by your SMTP server and the receiving providers' limits, not by SK-Wizard.
