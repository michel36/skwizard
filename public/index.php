<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

$token = SkWizard\Settings::load()['token'];
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="skw-token" content="<?= htmlspecialchars($token) ?>">
<title>SK-Wizard</title>
<link rel="stylesheet" href="assets/app.css">
</head>
<body>
<header>
  <div class="brand">SK-Wizard</div>
  <nav>
    <button data-tab="send" class="active">Send</button>
    <button data-tab="smtp">SMTP Servers</button>
    <button data-tab="settings">Settings</button>
    <button data-tab="history">History</button>
  </nav>
</header>
<main>
  <section id="tab-send" class="tab active">
    <div class="grid2">
      <div class="card">
        <h3>Sender</h3>
        <label>Sender name <input id="sender-name" data-setting="sender.name" placeholder="Your Company"></label>
        <label>Sender email <input id="sender-email" data-setting="sender.email" placeholder="news@yourdomain.com"></label>
        <label>Reply-to (optional) <input data-setting="sender.reply_to" placeholder="support@yourdomain.com"></label>
        <h3>Message</h3>
        <label>Subject <input id="subject" data-draft="subject" placeholder="Hello {{name|there}}"></label>
        <label>Message (HTML or plain text) <textarea id="html" data-draft="html" rows="12" placeholder="<p>Hi {{name|there}},</p>"></textarea></label>
        <div class="row"><button id="btn-preview" class="ghost">Preview</button><input id="test-to" placeholder="your@email.com"><button id="btn-test-send" class="ghost">Send test</button></div>
        <p class="hint">Placeholders: {{email}}, {{name}}, any CSV column, {{unsubscribe_url}}. Fallback: {{name|friend}}.</p>
      </div>
      <div class="card">
        <h3>Recipients</h3>
        <div class="row"><input type="file" id="file" accept=".csv,.txt"><span id="rcpt-stats" class="hint"></span></div>
        <textarea id="recipients" data-draft="recipients" rows="8" placeholder="one per line: email, or email,name, or a CSV with an email column"></textarea>
        <h3>Sending options</h3>
        <div class="grid3">
          <label>Threads <input type="number" min="1" max="200" data-setting="sending.threads"></label>
          <label>Change SMTP every N emails <input type="number" min="0" data-setting="sending.rotate_every" title="0 = use all SMTPs together"></label>
          <label>Recipients per email (BCC) <input type="number" min="1" max="500" data-setting="sending.bcc_per_email"></label>
          <label>Pause after every N emails <input type="number" min="0" data-setting="sending.batch_size" title="0 = never pause"></label>
          <label>Pause length (seconds) <input type="number" min="0" data-setting="sending.batch_pause"></label>
          <label>Start time (optional) <input type="datetime-local" id="start-at" data-draft="start_at"></label>
        </div>
        <p class="hint">0 = off. With BCC above 1, personal placeholders and unsubscribe links are not used.</p>
        <div class="row actions">
          <button id="btn-send" class="primary">Send</button>
          <button id="btn-pause" disabled>Pause</button>
          <button id="btn-resume" disabled>Continue</button>
          <button id="btn-stop" class="danger" disabled>Stop</button>
        </div>
      </div>
    </div>
    <div class="card" id="progress-card" hidden>
      <div class="row"><strong id="p-title"></strong><span id="p-state" class="badge"></span><span id="p-note" class="hint"></span></div>
      <div class="bar"><div id="p-bar"></div></div>
      <div class="stats" id="p-stats"></div>
      <table id="p-smtps"><thead><tr><th>SMTP</th><th>Sent</th><th>Failed</th><th>Deferred</th><th>Today / limit</th><th>Status</th></tr></thead><tbody></tbody></table>
      <details><summary>Live log</summary><table id="p-log"><tbody></tbody></table></details>
    </div>
  </section>

  <section id="tab-smtp" class="tab">
    <div class="card">
      <div class="row"><h3>SMTP Servers</h3><button id="btn-add-smtp" class="primary">Add SMTP</button><button id="btn-import-smtp" class="ghost">Bulk import</button></div>
      <table id="smtp-table"><thead><tr><th>On</th><th>Name</th><th>Host</th><th>Port</th><th>Security</th><th>User</th><th>Per sec</th><th>Daily</th><th>Warm-up</th><th></th></tr></thead><tbody></tbody></table>
      <p class="hint">Per sec / Daily: 0 = no limit. Warm-up starts a new SMTP at a low daily volume that grows every day.</p>
    </div>
  </section>

  <section id="tab-settings" class="tab">
    <div class="grid2">
      <div class="card">
        <h3>Protection</h3>
        <label class="check"><input type="checkbox" data-setting="sending.suppress_bounces"> Add hard bounces to the unsubscribe list</label>
        <label class="check"><input type="checkbox" data-setting="sending.skip_roles"> Skip abuse@, postmaster@, noreply@ ...</label>
        <label class="check"><input type="checkbox" data-setting="sending.bounce_guard"> Pause when more than 10% bounce</label>
        <div class="grid3">
          <label>Pause SMTP on throttling (min) <input type="number" min="0" data-setting="sending.throttle_pause_min"></label>
          <label>Pause SMTP on blocking (min) <input type="number" min="0" data-setting="sending.block_pause_min"></label>
          <label>Retries <input type="number" min="0" max="10" data-setting="sending.max_retries"></label>
          <label>Timeout (s) <input type="number" min="5" data-setting="sending.timeout"></label>
          <label>Return-Path (optional) <input data-setting="sender.return_path"></label>
          <label>BCC visible To: <input data-setting="sending.bcc_to" placeholder="sender email"></label>
        </div>
        <h3>Unsubscribe</h3>
        <label>Unsubscribe URL (optional) <input data-setting="unsubscribe.url" placeholder="https://yourdomain.com/unsubscribe?e={{email_b64}}"></label>
        <label>Unsubscribe email <input data-setting="unsubscribe.mailto" placeholder="unsubscribe@yourdomain.com"></label>
        <label>Unsubscribed / bounced addresses (<span id="supp-count">0</span>) <textarea id="suppression" rows="6"></textarea></label>
        <button id="btn-save-supp" class="ghost">Save list</button>
      </div>
      <div class="card">
        <h3>DKIM</h3>
        <div class="grid3"><label>Domain <input id="dkim-domain" data-setting="dkim.domain" placeholder="yourdomain.com"></label><label>Selector <input id="dkim-selector" data-setting="dkim.selector"></label><label class="check"><input type="checkbox" data-setting="dkim.enabled"> Sign emails</label></div>
        <button id="btn-dkim" class="ghost">Generate DKIM key</button>
        <pre id="dkim-out" hidden></pre>
        <h3>DNS check</h3>
        <div class="grid3"><label>Domain <input id="dns-domain"></label><label>Server IP (optional) <input id="dns-ip"></label><label>&nbsp;<button id="btn-dns" class="ghost">Check SPF / DKIM / DMARC</button></label></div>
        <ul id="dns-out" class="checks"></ul>
        <p class="hint" id="data-dir"></p>
      </div>
    </div>
  </section>

  <section id="tab-history" class="tab">
    <div class="card"><table id="jobs"><thead><tr><th>Date</th><th>Subject</th><th>Total</th><th>Sent</th><th>Failed</th><th>Status</th><th></th></tr></thead><tbody></tbody></table></div>
  </section>
</main>

<dialog id="smtp-dialog">
  <form method="dialog" id="smtp-form">
    <h3>SMTP server</h3>
    <div class="grid2">
      <label>Name <input name="label" placeholder="e.g. Gmail 1"></label>
      <label>Host <input name="host" required placeholder="smtp.example.com"></label>
      <label>Port <input name="port" type="number" value="587"></label>
      <label>Security <select name="encryption"><option value="tls">STARTTLS (587)</option><option value="ssl">SSL/TLS (465)</option><option value="none">None (25)</option></select></label>
      <label>Username <input name="username" autocomplete="off"></label>
      <label>Password <input name="password" type="password" autocomplete="new-password"></label>
      <label>Max emails per second <input name="per_second" type="number" min="0" step="0.1" value="0"></label>
      <label>Max emails per day <input name="daily_limit" type="number" min="0" value="0"></label>
      <label class="check"><input name="warmup" type="checkbox"> Warm-up</label>
      <label>Warm-up: day 1 emails <input name="warmup_start" type="number" min="1" value="50"></label>
      <label>Warm-up: increase per day % <input name="warmup_increase" type="number" min="0" value="30"></label>
      <label>HELO hostname (optional) <input name="helo"></label>
    </div>
    <p id="smtp-test-out" class="hint"></p>
    <div class="row actions"><button type="button" id="btn-smtp-test" class="ghost">Test connection</button><span class="spacer"></span><button value="cancel" formnovalidate>Cancel</button><button value="save" class="primary">Save</button></div>
  </form>
</dialog>

<dialog id="import-dialog">
  <form method="dialog">
    <h3>Bulk import SMTPs</h3>
    <p class="hint">One per line: host|port|username|password|security (security: tls, ssl or none)</p>
    <textarea id="import-text" rows="10" cols="70"></textarea>
    <div class="row actions"><span class="spacer"></span><button value="cancel">Cancel</button><button value="ok" class="primary">Import</button></div>
  </form>
</dialog>

<dialog id="preview-dialog"><form method="dialog"><iframe id="preview-frame" sandbox=""></iframe><pre id="preview-headers"></pre><div class="row actions"><span class="spacer"></span><button>Close</button></div></form></dialog>
<div id="toast" hidden></div>
<script src="assets/app.js"></script>
</body>
</html>
