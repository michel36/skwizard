<?php

declare(strict_types=1);

namespace SkWizard;

use PHPMailer\PHPMailer\Exception as MailerException;
use PHPMailer\PHPMailer\PHPMailer;

/**
 * One persistent SMTP connection (keep-alive), reused for many messages.
 * $cfg is a job's settings snapshot (sender, dkim, unsubscribe, sending, app_key).
 */
final class SmtpSender
{
    private const MAX_PER_CONNECTION = 100;

    private PHPMailer $mail;
    private RecordingSmtp $smtp;
    private int $sentOnConnection = 0;
    private string $fromDomain;

    public function __construct(
        private readonly array $cfg,
        private readonly array $server,
        private readonly Template $template,
        private readonly string $campaign,
    ) {
        $this->fromDomain = substr((string) strrchr($cfg['sender']['email'], '@'), 1);
        $this->mail = $this->createMailer();
    }

    private function createMailer(): PHPMailer
    {
        $s = $this->server;
        $m = new PHPMailer(true);
        $m->isSMTP();
        $this->smtp = new RecordingSmtp();
        $m->setSMTPInstance($this->smtp);
        $m->Host = (string) ($s['host'] ?? '');
        $m->Port = (int) ($s['port'] ?? 587);
        $m->SMTPAuth = ($s['username'] ?? '') !== '';
        $m->Username = (string) ($s['username'] ?? '');
        $m->Password = (string) ($s['password'] ?? '');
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
        $m->Timeout = (int) ($this->cfg['sending']['timeout'] ?? 30);
        $m->CharSet = PHPMailer::CHARSET_UTF8;
        $m->Encoding = PHPMailer::ENCODING_QUOTED_PRINTABLE;
        $m->XMailer = ' ';
        if (!empty($s['helo'])) {
            $m->Helo = $s['helo'];
            $m->Hostname = $s['helo'];
        }

        $from = $this->cfg['sender'];
        $m->setFrom($from['email'], $from['name'] ?? '', false);
        $m->Sender = ($from['return_path'] ?? '') ?: $from['email'];

        $dkim = $this->cfg['dkim'] ?? [];
        if (!empty($dkim['enabled'])) {
            if (!is_readable((string) $dkim['private_key'])) {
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

    /**
     * Sends one message to one recipient, or to several in BCC.
     *
     * @param list<array<string,string>> $recipients
     * @return array{accepted: list<string>, rejected: array<string, array{code:int, reply:string}>, mime: ?string}
     * @throws SmtpFailure when the whole message failed (connect, auth, MAIL FROM, DATA)
     */
    public function send(array $recipients, bool $dryRun = false): array
    {
        $m = $this->mail;
        $m->clearAllRecipients();
        $m->clearReplyTos();
        $m->clearCustomHeaders();
        $this->smtp->rcpt = [];
        $this->smtp->lastFailure = null;

        $bcc = count($recipients) > 1;
        $first = $recipients[0];
        $vars = $this->vars($bcc ? ['email' => ''] : $first, !$bcc);
        if ($bcc) {
            $m->addAddress(($this->cfg['sending']['bcc_to'] ?? '') ?: $this->cfg['sender']['email']);
            foreach ($recipients as $r) {
                $m->addBCC($r['email'], self::name($r));
            }
        } else {
            $m->addAddress($first['email'], self::name($first));
        }
        if (!empty($this->cfg['sender']['reply_to'])) {
            $m->addReplyTo($this->cfg['sender']['reply_to']);
        }

        $m->Subject = Template::render($this->template->subject, $vars);
        $m->isHTML(true);
        // CRLF line endings, otherwise quoted-printable turns every bare LF into "=0A".
        $html = Template::render($this->template->html, $vars, true);
        $text = ($this->template->text ?? '') !== ''
            ? Template::render((string) $this->template->text, $vars)
            : Template::htmlToText($html);
        $m->Body = PHPMailer::normalizeBreaks($html, "\r\n");
        $m->AltBody = PHPMailer::normalizeBreaks($text, "\r\n");
        $m->MessageID = sprintf('<%s.%s@%s>', bin2hex(random_bytes(12)), dechex(time()), $this->fromDomain);

        $unsub = [];
        if ($vars['unsubscribe_url'] !== '') {
            $unsub[] = '<' . $vars['unsubscribe_url'] . '>';
        }
        if (!empty($this->cfg['unsubscribe']['mailto'])) {
            $unsub[] = '<mailto:' . $this->cfg['unsubscribe']['mailto'] . '?subject=unsubscribe>';
        }
        if ($unsub) {
            $m->addCustomHeader('List-Unsubscribe', implode(', ', $unsub));
        }
        if ($vars['unsubscribe_url'] !== '') {
            $m->addCustomHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
        }
        $m->addCustomHeader('Feedback-ID', "{$this->campaign}:skwizard:{$this->fromDomain}");

        $emails = array_map(static fn ($r) => strtolower($r['email']), $recipients);
        if ($dryRun) {
            $m->preSend();
            return ['accepted' => $emails, 'rejected' => [], 'mime' => $m->getSentMIMEMessage()];
        }

        try {
            $m->send();
        } catch (MailerException $e) {
            $rejected = array_filter($this->smtp->rcpt, static fn ($r) => !$r['ok']);
            if ($e->getCode() !== PHPMailer::STOP_CONTINUE || !$rejected) {
                $f = $this->smtp->lastFailure;
                throw new SmtpFailure($f !== null ? "{$e->getMessage()} ({$f['reply']})" : $e->getMessage(), $f['code'] ?? 0);
            }
        }
        if (++$this->sentOnConnection >= self::MAX_PER_CONNECTION) {
            $this->reset();
        }
        $rejected = [];
        $accepted = [];
        foreach ($emails as $e) {
            $r = $this->smtp->rcpt[$e] ?? ['ok' => false, 'code' => 0, 'reply' => 'not attempted'];
            if ($r['ok']) {
                $accepted[] = $e;
            } else {
                $rejected[$e] = ['code' => $r['code'], 'reply' => $r['reply']];
            }
        }
        return ['accepted' => $accepted, 'rejected' => $rejected, 'mime' => null];
    }

    public function reset(): void
    {
        try {
            $this->mail->smtpClose();
        } catch (\Throwable) {
        }
        $this->sentOnConnection = 0;
    }

    private static function name(array $r): string
    {
        return trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? '')) ?: ($r['name'] ?? '');
    }

    private function vars(array $recipient, bool $personal): array
    {
        $vars = $recipient;
        $vars['name'] ??= self::name($recipient);
        $vars['campaign'] = $this->campaign;
        $vars['email_b64'] = Unsubscribe::encodeEmail($recipient['email']);
        $vars['unsubscribe_token'] = Unsubscribe::token($recipient['email'], (string) ($this->cfg['app_key'] ?? ''));
        $url = (string) ($this->cfg['unsubscribe']['url'] ?? '');
        $vars['unsubscribe_url'] = $personal && $url !== '' ? Template::render($url, array_map('rawurlencode', array_map('strval', $vars))) : '';
        return $vars;
    }
}
