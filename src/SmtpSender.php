<?php

declare(strict_types=1);

namespace SkWizard;

use PHPMailer\PHPMailer\PHPMailer;

/**
 * One persistent SMTP connection (keep-alive), reused for many messages.
 */
final class SmtpSender
{
    private PHPMailer $mail;
    private int $sentOnConnection = 0;
    private string $fromDomain;

    public function __construct(
        private readonly array $cfg,
        private readonly array $server,
        private readonly Template $template,
        private readonly string $campaign,
    ) {
        $this->fromDomain = substr(strrchr($cfg['from']['email'], '@'), 1);
        $this->mail = $this->createMailer();
    }

    private function createMailer(): PHPMailer
    {
        $s = $this->server;
        $m = new PHPMailer(true);
        $m->isSMTP();
        $m->Host = $s['host'];
        $m->Port = (int) ($s['port'] ?? 587);
        $m->SMTPAuth = ($s['username'] ?? '') !== '';
        $m->Username = $s['username'] ?? '';
        $m->Password = $s['password'] ?? '';
        switch ($s['encryption'] ?? 'tls') {
            case 'ssl':
                $m->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
                break;
            case 'none':
                $m->SMTPSecure = '';
                $m->SMTPAutoTLS = false;
                break;
            default:
                $m->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        }
        $m->SMTPKeepAlive = true;
        // Disable Nagle: SMTP is a chatty request/response protocol, Nagle + delayed ACK adds ~40ms per command.
        $m->SMTPOptions = array_replace_recursive(['socket' => ['tcp_nodelay' => true]], $s['options'] ?? []);
        $m->Timeout = (int) $this->cfg['sending']['timeout'];
        $m->CharSet = PHPMailer::CHARSET_UTF8;
        $m->Encoding = PHPMailer::ENCODING_QUOTED_PRINTABLE;
        $m->XMailer = ' ';
        if (!empty($s['helo'])) {
            $m->Helo = $s['helo'];
            $m->Hostname = $s['helo'];
        }

        $from = $this->cfg['from'];
        $m->setFrom($from['email'], $from['name'] ?? '', false);
        $m->Sender = $this->cfg['return_path'] ?? $from['email'];

        $dkim = $this->cfg['dkim'] ?? [];
        if (!empty($dkim['enabled'])) {
            if (!is_readable($dkim['private_key'])) {
                throw new \RuntimeException("DKIM private key not readable: {$dkim['private_key']}");
            }
            $m->DKIM_domain = $dkim['domain'];
            $m->DKIM_selector = $dkim['selector'];
            $m->DKIM_private = $dkim['private_key'];
            $m->DKIM_passphrase = $dkim['passphrase'] ?? '';
            $m->DKIM_identity = $from['email'];
            $m->DKIM_copyHeaderFields = false;
            // Gmail/Yahoo require the one-click unsubscribe headers to be covered by DKIM (RFC 8058).
            $m->DKIM_extraHeaders = ['List-Unsubscribe', 'List-Unsubscribe-Post', 'Feedback-ID'];
        }

        return $m;
    }

    public function connect(): void
    {
        if (!$this->mail->smtpConnect()) {
            throw new \RuntimeException('SMTP connect failed');
        }
    }

    /** Builds and sends one message; when $dryRun, builds only and returns the MIME. */
    public function send(array $recipient, bool $dryRun = false): ?string
    {
        $m = $this->mail;
        $m->clearAddresses();
        $m->clearReplyTos();
        $m->clearCustomHeaders();

        $vars = $this->vars($recipient);
        $name = trim(($recipient['first_name'] ?? '') . ' ' . ($recipient['last_name'] ?? '')) ?: ($recipient['name'] ?? '');
        $m->addAddress($recipient['email'], $name);
        if (!empty($this->cfg['reply_to']['email'])) {
            $m->addReplyTo($this->cfg['reply_to']['email'], $this->cfg['reply_to']['name'] ?? '');
        }

        $m->Subject = Template::render($this->template->subject, $vars);
        $m->isHTML(true);
        // CRLF line endings, otherwise quoted-printable turns every bare LF into "=0A".
        $html = Template::render($this->template->html, $vars, true);
        $text = $this->template->text !== null
            ? Template::render($this->template->text, $vars)
            : Template::htmlToText($html);
        $m->Body = PHPMailer::normalizeBreaks($html, "\r\n");
        $m->AltBody = PHPMailer::normalizeBreaks($text, "\r\n");
        $m->MessageID = sprintf('<%s.%s@%s>', bin2hex(random_bytes(12)), dechex(time()), $this->fromDomain);

        $unsub = [];
        if (!empty($vars['unsubscribe_url'])) {
            $unsub[] = '<' . $vars['unsubscribe_url'] . '>';
        }
        if (!empty($this->cfg['unsubscribe']['mailto'])) {
            $unsub[] = '<mailto:' . $this->cfg['unsubscribe']['mailto'] . '?subject=unsubscribe>';
        }
        if ($unsub) {
            $m->addCustomHeader('List-Unsubscribe', implode(', ', $unsub));
        }
        if (!empty($vars['unsubscribe_url'])) {
            $m->addCustomHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
        }
        $m->addCustomHeader('Feedback-ID', "{$this->campaign}:skwizard:{$this->fromDomain}");

        if ($dryRun) {
            $m->preSend();
            return $m->getSentMIMEMessage();
        }

        $m->send();
        $max = (int) ($this->server['max_per_connection'] ?? 100);
        if ($max > 0 && ++$this->sentOnConnection >= $max) {
            $this->reset();
        }
        return null;
    }

    /** SMTP reply code of the last failure (0 if none / network error). */
    public function lastSmtpCode(): int
    {
        $code = (int) ($this->mail->getSMTPInstance()->getError()['smtp_code'] ?? 0);
        return $code >= 200 && $code < 600 ? $code : 0;
    }

    public function reset(): void
    {
        $this->mail->smtpClose();
        $this->sentOnConnection = 0;
    }

    private function vars(array $recipient): array
    {
        $vars = $recipient;
        $vars['campaign'] = $this->campaign;
        $vars['email_b64'] = Unsubscribe::encodeEmail($recipient['email']);
        $vars['unsubscribe_token'] = Unsubscribe::token($recipient['email'], (string) ($this->cfg['app_key'] ?? ''));
        $url = $this->cfg['unsubscribe']['url'] ?? '';
        $vars['unsubscribe_url'] = $url !== '' ? Template::render($url, array_map('rawurlencode', $vars)) : '';
        return $vars;
    }
}
