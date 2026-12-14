<?php

declare(strict_types=1);

use SkWizard\Control;
use SkWizard\Dkim;
use SkWizard\DnsCheck;
use SkWizard\Job;
use SkWizard\JsonFile;
use SkWizard\Launcher;
use SkWizard\Paths;
use SkWizard\RecipientList;
use SkWizard\Settings;
use SkWizard\SmtpSender;
use SkWizard\SmtpTester;
use SkWizard\Template;

require dirname(__DIR__) . '/vendor/autoload.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
ini_set('display_errors', '0');
set_time_limit(120);

$reply = static function (array $data, int $code = 200): never {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};

try {
    $settings = Settings::load();
    // Custom header: other web pages cannot send it cross-origin, so only our own UI can call the API.
    if (!hash_equals($settings['token'], (string) ($_SERVER['HTTP_X_SKW_TOKEN'] ?? ''))) {
        $reply(['error' => 'Forbidden'], 403);
    }
    $in = json_decode((string) file_get_contents('php://input'), true) ?: [];
    $action = (string) ($_GET['action'] ?? '');
    $draftFile = Paths::data() . '/draft.json';

    $buildMessage = static function (array $d): array {
        return ['subject' => trim((string) ($d['subject'] ?? '')), 'html' => (string) ($d['html'] ?? ''), 'text' => (string) ($d['text'] ?? '')];
    };
    $publicSettings = static function (array $s): array {
        unset($s['token'], $s['app_key']);
        return $s;
    };

    switch ($action) {
        case 'state':
            $reply([
                'settings' => $publicSettings($settings),
                'draft' => JsonFile::read($draftFile),
                'jobs' => Job::all(),
                'data_dir' => Paths::data(),
                'suppressed' => count(RecipientList::loadEmailSet(Settings::suppressionFile())),
            ]);

        case 'save_settings':
            $new = array_replace_recursive($settings, array_intersect_key($in, Settings::defaults()));
            $new['smtps'] = $in['smtps'] ?? $settings['smtps'];
            Settings::save($new);
            $reply(['settings' => $publicSettings(Settings::load())]);

        case 'save_draft':
            JsonFile::write($draftFile, $in);
            $reply(['ok' => true]);

        case 'test_smtp':
            $server = array_merge(Settings::smtpDefaults(), (array) ($in['server'] ?? []));
            $err = SmtpTester::test($server, ['email' => $settings['sender']['email'], 'name' => $settings['sender']['name']], $in['to'] ?? null, $settings['sender']['return_path'] ?: null);
            $reply(['ok' => $err === null, 'error' => $err]);

        case 'analyze':
            $c = RecipientList::clean(RecipientList::parseText((string) ($in['recipients'] ?? '')), RecipientList::loadEmailSet(Settings::suppressionFile()), $settings['sending']['skip_roles']);
            $reply(['stats' => $c['stats']]);

        case 'preview':
            $msg = $buildMessage($in);
            $rows = RecipientList::clean(RecipientList::parseText((string) ($in['recipients'] ?? '')))['recipients'];
            $sender = new SmtpSender($settings, ['host' => 'preview'], new Template($msg['subject'], $msg['html'], $msg['text'] ?: null), 'preview');
            $mime = $sender->send([$rows[0] ?? ['email' => 'someone@example.com', 'name' => 'Someone']], true)['mime'];
            $reply(['mime' => $mime]);

        case 'test_send':
            $msg = $buildMessage($in);
            $smtp = $settings['smtps'][(int) ($in['smtp'] ?? 0)] ?? null;
            if ($smtp === null) {
                throw new RuntimeException('Add an SMTP server first.');
            }
            $sender = new SmtpSender($settings, $smtp, new Template($msg['subject'], $msg['html'], $msg['text'] ?: null), 'test');
            $r = $sender->send([['email' => (string) $in['to'], 'name' => '']]);
            $sender->reset();
            $reply(['ok' => !$r['rejected'], 'error' => $r['rejected'] ? json_encode($r['rejected']) : null]);

        case 'start':
            $msg = $buildMessage($in);
            if ($msg['subject'] === '' || trim($msg['html']) === '') {
                throw new RuntimeException('Subject and message are required.');
            }
            if (!filter_var($settings['sender']['email'], FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('Enter a valid sender email.');
            }
            JsonFile::write($draftFile, $in);
            $c = RecipientList::clean(RecipientList::parseText((string) ($in['recipients'] ?? '')), RecipientList::loadEmailSet(Settings::suppressionFile()), $settings['sending']['skip_roles']);
            $startAt = !empty($in['start_at']) ? strtotime((string) $in['start_at']) : null;
            $dir = Job::create($settings, $msg, $c['recipients'], $c['stats'], $startAt ?: null, !empty($in['dry_run']));
            Launcher::detach([Launcher::php(), Paths::root() . '/bin/job.php', $dir], "{$dir}/coordinator.log");
            $reply(['job' => basename($dir), 'stats' => $c['stats']]);

        case 'status':
            $dir = Job::dir((string) ($_GET['job'] ?? ''));
            $reply(['status' => Job::status($dir)]);

        case 'control':
            $dir = Job::dir((string) ($in['job'] ?? ''));
            $status = Job::status($dir);
            switch ($in['op'] ?? '') {
                case 'pause':
                    Control::pause($dir, 'Paused. Press Continue to resume.');
                    break;
                case 'stop':
                    Control::stop($dir, 'Stopped by you.');
                    break;
                case 'resume':
                    if (Job::isActive($status)) {
                        Control::resume($dir);
                        break;
                    }
                    Control::clear($dir);
                    JsonFile::update("{$dir}/status.json", static function (array &$s): void {
                        $s['state'] = 'starting';
                        $s['note'] = '';
                        $s['updated_at'] = time();
                    });
                    Launcher::detach([Launcher::php(), Paths::root() . '/bin/job.php', $dir], "{$dir}/coordinator.log");
                    break;
                default:
                    throw new RuntimeException('Unknown operation');
            }
            $reply(['ok' => true]);

        case 'delete_job':
            Job::delete((string) ($in['job'] ?? ''));
            $reply(['ok' => true]);

        case 'suppression':
            $file = Settings::suppressionFile();
            if (isset($in['text'])) {
                $emails = array_keys(RecipientList::loadEmailSet(null) + array_fill_keys(array_filter(array_map(
                    static fn ($l) => strtolower(trim($l)),
                    preg_split('/[\s,;]+/', (string) $in['text'])
                ), static fn ($e) => str_contains($e, '@')), true));
                file_put_contents($file, $emails ? implode("\n", $emails) . "\n" : '', LOCK_EX);
            }
            $reply(['text' => is_file($file) ? (string) file_get_contents($file) : '']);

        case 'dkim_generate':
            $domain = strtolower(trim((string) ($in['domain'] ?? '')));
            $selector = preg_replace('/[^a-z0-9-]/', '', strtolower((string) ($in['selector'] ?? 'skw'))) ?: 'skw';
            if (!preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $domain)) {
                throw new RuntimeException('Enter your sending domain, e.g. example.com');
            }
            Paths::ensureDir(Paths::data() . '/dkim');
            $path = Paths::data() . "/dkim/{$domain}.{$selector}.pem";
            $txt = is_file($path) ? Dkim::dnsValue($path) : Dkim::generate($path);
            $settings['dkim'] = ['enabled' => true, 'domain' => $domain, 'selector' => $selector, 'private_key' => $path];
            Settings::save($settings);
            $reply(['name' => "{$selector}._domainkey.{$domain}", 'value' => $txt, 'settings' => $publicSettings(Settings::load())]);

        case 'dns_check':
            $reply(['results' => DnsCheck::run((string) $in['domain'], (string) ($in['selector'] ?? 'skw'), ($in['ip'] ?? '') ?: null)]);

        default:
            $reply(['error' => 'Unknown action'], 404);
    }
} catch (\Throwable $e) {
    $reply(['error' => $e->getMessage()], 400);
}
