<?php
/**
 * tests/settings.test.php — setting the AI up from the Studio.
 *
 * This screen holds the organisation's API keys, so the tests are mostly about
 * what must NOT happen:
 *
 *   1. A stored key is never returned to the browser. describe() feeds the
 *      Studio, and a secret must not appear in it anywhere — only a masked tail.
 *   2. A key is never written to the database in plain text, and if it cannot be
 *      encrypted the save is REFUSED rather than downgraded.
 *   3. Submitting the masked placeholder does not wipe the stored key — otherwise
 *      editing the model name beside it would silently destroy the credential.
 *   4. A Studio value actually reaches every consumer, including the ones that
 *      read a bare getenv(), and clearing it falls back to the environment.
 *
 * Run via tests/run.php (provides ck() and reset_users()).
 */
declare(strict_types=1);

require_once AV_ROOT . '/lib/AvSettings.php';
require_once AV_ROOT . '/lib/AttendeeBot.php';
require_once AV_ROOT . '/lib/AiCompat.php';

/**
 * Clear the store AND the process environment.
 *
 * apply() publishes settings with putenv(), which outlives a row delete — so a
 * key saved here would still be visible to test files that run later and expect
 * an unconfigured provider. Unsetting the registry keys keeps this file from
 * leaking into the rest of the suite.
 */
$setreset = static function (): void {
    AvSettings::ensure();
    try { Database::pdo()->exec('DELETE FROM av_settings'); } catch (Throwable $e) {}
    AvSettings::flush();
    foreach (AvSettings::keys() as $k) { putenv($k); unset($_ENV[$k], $_SERVER[$k]); }
    putenv('AV_INDEXNOW=0');   // tests/run.php's: the suite never pings the search engines
};

$setreset();
$SECRET = 'AIza-test-secret-value-abcdef123456';

/* ---- The registry ---- */
ck('settings: the registry is populated', count(AvSettings::keys()) >= 15);
ck('settings: an API key is marked secret', AvSettings::isSecret('ANTHROPIC_API_KEY'));
ck('settings: a model name is not secret', !AvSettings::isSecret('AV_AI_MODEL'));
ck('settings: unknown keys are not defined', !AvSettings::defined('SOMETHING_ELSE'));
// The suite sets APP_KEY, so encryption must be available.
ck('settings: crypto is available under APP_KEY', !empty(AvSettings::cryptoStatus()['ok']));

/* ---- Round trip ---- */
$setreset();
$r = AvSettings::save(['AV_GEMINI_API_KEY' => $SECRET], 'test-admin');
ck('settings: a secret saves', !empty($r['ok']) && $r['saved'] === 1);
ck('settings: it reads back in full server-side', AvSettings::get('AV_GEMINI_API_KEY') === $SECRET);
ck('settings: Config sees it', Config::str('AV_GEMINI_API_KEY') === $SECRET);
// apply() publishes into the environment, which is how bare-getenv consumers work.
ck('settings: it reaches getenv()', getenv('AV_GEMINI_API_KEY') === $SECRET);
ck('settings: the provider class sees it', Gemini::configured());

/* ---- Never in plain text ---- */
$row = Database::pdo()->query("SELECT value, is_secret FROM av_settings WHERE setting_key='AV_GEMINI_API_KEY'")->fetch(PDO::FETCH_ASSOC);
ck('settings: stored as a secret', (int) $row['is_secret'] === 1);
ck('settings: the stored value is not the key', strpos((string) $row['value'], $SECRET) === false);
ck('settings: the stored value is a known ciphertext form',
    strncmp((string) $row['value'], 's1:', 3) === 0 || strncmp((string) $row['value'], 'o1:', 3) === 0);

/* ---- Never sent to the browser ---- */
$d = AvSettings::describe();
$json = (string) json_encode($d);
ck('settings: describe() does not contain the secret', strpos($json, $SECRET) === false);
$field = null;
foreach ($d['groups'] as $g) foreach ($g['fields'] as $f) if ($f['key'] === 'AV_GEMINI_API_KEY') $field = $f;
ck('settings: the secret field is reported as set', $field && $field['is_set'] === true);
ck('settings: its value is blank in the payload', $field && $field['value'] === '');
ck('settings: a masked preview is offered instead', $field && $field['preview'] !== '' && $field['preview'] !== $SECRET);
ck('settings: the preview keeps only the tail', $field && substr($field['preview'], -4) === substr($SECRET, -4));
ck('settings: the source reads as studio', $field && $field['source'] === 'studio');

// A non-secret DOES come back, because there is nothing to protect and an
// administrator needs to see what a model name currently is.
AvSettings::save(['AV_AI_MODEL' => 'claude-haiku-4-5'], 'test-admin');
$model = null;
foreach (AvSettings::describe()['groups'] as $g) foreach ($g['fields'] as $f) if ($f['key'] === 'AV_AI_MODEL') $model = $f;
ck('settings: a non-secret value is returned', $model && $model['value'] === 'claude-haiku-4-5');
ck('settings: a non-secret has no mask', $model && $model['preview'] === '');

/* ---- The masked placeholder must not destroy the key ---- */
$before = AvSettings::get('AV_GEMINI_API_KEY');
AvSettings::save(['AV_GEMINI_API_KEY' => AvSettings::MASK], 'test-admin');
ck('settings: submitting the mask leaves the key alone', AvSettings::get('AV_GEMINI_API_KEY') === $before);
AvSettings::save(['AV_GEMINI_API_KEY' => 'AIza-t…3456'], 'test-admin');
ck('settings: submitting a preview leaves the key alone', AvSettings::get('AV_GEMINI_API_KEY') === $before);

/* ---- Clearing ---- */
ck('settings: clear removes the override', AvSettings::clear('AV_GEMINI_API_KEY', 'test-admin') && AvSettings::get('AV_GEMINI_API_KEY') === null);
ck('settings: an empty value also clears', (function () {
    AvSettings::save(['AV_AI_MODEL' => 'x-model'], 't');
    AvSettings::save(['AV_AI_MODEL' => ''], 't');
    return AvSettings::get('AV_AI_MODEL') === null;
})());
ck('settings: undo dispatch clears', (function () {
    AvSettings::save(['AV_AI_MODEL' => 'y-model'], 't');
    return AvSettings::applyUndo('setting_clear', ['key' => 'AV_AI_MODEL']) && AvSettings::get('AV_AI_MODEL') === null;
})());
ck('settings: undo rejects an unknown op', !AvSettings::applyUndo('nope', ['key' => 'AV_AI_MODEL']));

/* ---- Validation happens before storage ---- */
$setreset();
$bad = AvSettings::save(['AV_BRAVE_API_KEY' => 'key with spaces'], 't');
ck('settings: a key with spaces is refused', empty($bad['ok']) && isset($bad['errors']['AV_BRAVE_API_KEY']));
ck('settings: the refusal explains itself', strpos((string) $bad['errors']['AV_BRAVE_API_KEY'], 'spaces') !== false);
ck('settings: nothing was stored', AvSettings::get('AV_BRAVE_API_KEY') === null);

$quoted = AvSettings::save(['AV_BRAVE_API_KEY' => '"sk-quoted"'], 't');
ck('settings: a quoted key is refused', empty($quoted['ok']));

$enum = AvSettings::save(['AV_MEET_BOT_PROVIDER' => 'nonsense'], 't');
ck('settings: an unknown enum value is refused', empty($enum['ok']));
ck('settings: the refusal lists the options', strpos((string) $enum['errors']['AV_MEET_BOT_PROVIDER'], 'attendee') !== false);
ck('settings: a valid enum value is accepted', !empty(AvSettings::save(['AV_MEET_BOT_PROVIDER' => 'none'], 't')['ok']));
// Recall and the custom recorder were retired, so they are no longer choices.
ck('settings: a retired notetaker is refused', empty(AvSettings::save(['AV_MEET_BOT_PROVIDER' => 'recall'], 't')['ok']));
ck('settings: the retired recorder URL is no longer a setting', empty(AvSettings::save(['AV_MEET_BOT_JOIN_URL' => 'https://recorder.example/join'], 't')['ok']));
ck('settings: no Recall key is offered', empty(AvSettings::save(['AV_RECALL_API_KEY' => 'abc123'], 't')['ok']));

$url = AvSettings::save(['AV_ATTENDEE_BASE_URL' => 'not-a-url'], 't');
ck('settings: a malformed URL is refused', empty($url['ok']));
ck('settings: an https URL is accepted', !empty(AvSettings::save(['AV_ATTENDEE_BASE_URL' => 'https://meetbot.example.org'], 't')['ok']));
AvSettings::clear('AV_ATTENDEE_BASE_URL', 't');
putenv('AV_ATTENDEE_BASE_URL');

$unknown = AvSettings::save(['NOT_A_SETTING' => 'x'], 't');
ck('settings: an unknown key is refused', empty($unknown['ok']) && isset($unknown['errors']['NOT_A_SETTING']));

// A batch reports per-key errors and still saves the good ones — losing valid
// input because one field was wrong is how people give up on a settings screen.
$setreset();
$mixed = AvSettings::save(['AV_AI_MODEL' => 'good-model', 'AV_MEET_BOT_PROVIDER' => 'rubbish'], 't');
ck('settings: a mixed batch reports the bad key', isset($mixed['errors']['AV_MEET_BOT_PROVIDER']));
ck('settings: a mixed batch still saves the good key', AvSettings::get('AV_AI_MODEL') === 'good-model');

/* ---- A Studio value reaches a bare getenv() consumer ---- */
$setreset();
AvSettings::save(['AV_MEET_BOT_PROVIDER' => 'attendee'], 't');
// Meetings::botProvider() reads getenv() directly and was never modified.
ck('settings: an unmodified getenv() consumer sees it', Meetings::botProvider() === 'attendee');
AvSettings::clear('AV_MEET_BOT_PROVIDER', 't');
putenv('AV_MEET_BOT_PROVIDER');

/* ---- Clearing a key must withdraw it from the process too ----
   apply() publishes with putenv(). If it only ever ADDS, clearing a key in the
   Studio leaves the old value live for the rest of the request — so the Setup
   screen says "unset" while the provider it belongs to still reports itself
   configured. That is the confusing kind of wrong. ---- */
$setreset();
AvSettings::save(['AV_ATTENDEE_API_KEY' => 'att-key-not-real'], 't');
ck('settings: a saved key reaches the provider class', AttendeeBot::configured());
AvSettings::save(['AV_ATTENDEE_API_KEY' => ''], 't');
ck('settings: clearing withdraws it from getenv()', getenv('AV_ATTENDEE_API_KEY') === false || getenv('AV_ATTENDEE_API_KEY') === '');
ck('settings: the provider class sees it gone', !AttendeeBot::configured());

// Clearing must hand the key BACK to the environment, not delete a value we
// never owned.
$_SERVER['AV_ATTENDEE_API_KEY'] = 'from-the-server-env';
putenv('AV_ATTENDEE_API_KEY=from-the-server-env');
AvSettings::save(['AV_ATTENDEE_API_KEY' => 'studio-wins'], 't');
ck('settings: the Studio value takes over', getenv('AV_ATTENDEE_API_KEY') === 'studio-wins');
AvSettings::save(['AV_ATTENDEE_API_KEY' => ''], 't');
ck('settings: clearing restores the environment value', getenv('AV_ATTENDEE_API_KEY') === 'from-the-server-env');
unset($_SERVER['AV_ATTENDEE_API_KEY']);
putenv('AV_ATTENDEE_API_KEY');
$setreset();

/* ---- Source reporting ---- */
$setreset();
ck('settings: an unset key reports unset', AvSettings::sourceOf('AV_TAVILY_API_KEY')['source'] === 'unset');
AvSettings::save(['AV_TAVILY_API_KEY' => 'tvly-abc123'], 't');
ck('settings: a stored key reports studio', AvSettings::sourceOf('AV_TAVILY_API_KEY')['source'] === 'studio');

// A real deployment sets variables into $_SERVER (SetEnv, or the .env loader).
$_SERVER['AV_SERPER_API_KEY'] = 'from-the-server-env';
ck('settings: an environment value is reported as env', AvSettings::sourceOf('AV_SERPER_API_KEY')['source'] === 'env');
AvSettings::save(['AV_SERPER_API_KEY' => 'set-in-the-studio'], 't');
$src = AvSettings::sourceOf('AV_SERPER_API_KEY');
ck('settings: the Studio wins over the environment', $src['source'] === 'studio');
// Silent overrides are the confusing kind, so this must be surfaced.
ck('settings: shadowing is reported', $src['shadowing'] === 'env');
ck('settings: the Studio value is the one in force', Config::str('AV_SERPER_API_KEY') === 'set-in-the-studio');
AvSettings::clear('AV_SERPER_API_KEY', 't');
unset($_SERVER['AV_SERPER_API_KEY']);
putenv('AV_SERPER_API_KEY');

/* ---- Only registry keys are ever published to the environment ---- */
$setreset();
try {
    Database::pdo()->prepare('INSERT INTO av_settings (setting_key, value, is_secret, updated_by, updated_at) VALUES (?,?,0,?,?)')
        ->execute(['EVIL_INJECTED_VAR', 'pwned', 'attacker', gmdate('c')]);
} catch (Throwable $e) {}
AvSettings::flush();
AvSettings::apply();
ck('settings: a row outside the registry is never published', getenv('EVIL_INJECTED_VAR') === false);
ck('settings: get() refuses a key outside the registry', AvSettings::get('EVIL_INJECTED_VAR') === null);

/* ---- Connection tests ---- */
$setreset();
$t = AvSettings::testable();
$testKeys = array_column($t, 'key');
ck('settings: every provider is testable', $testKeys === ['anthropic', 'gemini', 'openai', 'attendee', 'search', 'apps_script', 'google_signin', 'google_workspace', 'route']);
$notReady = true;
foreach ($t as $x) if ($x['key'] === 'anthropic' && $x['ready']) $notReady = false;
ck('settings: an unconfigured provider is not offered as ready', $notReady);
$res = AvSettings::test('anthropic');
ck('settings: testing an unconfigured provider fails cleanly', empty($res['ok']) && $res['detail'] !== '');
ck('settings: the test is timed', ($res['ms'] ?? -1) >= 0);
ck('settings: an unknown test is refused', empty(AvSettings::test('nope')['ok']));

/* ── Every provider you can SELECT, you can also CONFIGURE ─────────────────
 *
 * Three lists have to agree, and nothing used to make them: the AV_AGENT_PROVIDER
 * enum (what an admin can pick), AiCompat's preset table (what the code can talk
 * to), and the settings registry (what an admin can actually type a key into).
 * `together` was selectable and fully wired in AiCompat, but had no field — so on
 * a deployment where the Studio is the only way to set a credential, choosing it
 * pinned routing to a provider that could never authenticate.
 *
 * The env-var contract is AiCompat's own: <VENDOR>_API_KEY for the key, and
 * AV_<HANDLE>_MODEL for the model override, which the help text tells admins to
 * set — so the field has to exist for that instruction to be true.
 */
$setreset();
$regKeys = AvSettings::keys();
$defs    = (new ReflectionClass('AvSettings'))->getConstant('DEFS');
$enum    = array_values(array_filter((array) ($defs['AV_AGENT_PROVIDER']['options'] ?? [])));

ck('settings: the provider enum is not empty', $enum !== []);
$unsettable = [];
foreach ($enum as $h) {
    if (!AiCompat::knows($h)) continue;            // core providers key off their own fields
    $primary = AiCompat::primaryKeyName($h);       // '' for a keyless local server
    if ($primary !== '' && !in_array($primary, $regKeys, true)) $unsettable[] = $h . ':' . $primary;
}
ck('settings: every selectable support-tier provider has a key field'
   . ($unsettable ? ' (missing ' . implode(', ', $unsettable) . ')' : ''), $unsettable === []);

$noModel = [];
foreach (AiCompat::handles() as $h) {
    $mk = 'AV_' . strtoupper($h) . '_MODEL';
    if (!in_array($mk, $regKeys, true)) $noModel[] = $mk;
}
ck('settings: every support-tier provider has a model override field'
   . ($noModel ? ' (missing ' . implode(', ', $noModel) . ')' : ''), $noModel === []);

/* A key typed into the Studio must actually reach AiCompat — the registry
 * carrying the field is only half of it. */
$setreset();
AvSettings::save(['TOGETHER_API_KEY' => 'tok-parity-value'], 'test-admin');
AvSettings::flush();
AvSettings::apply();
ck('settings: a support-tier key set in the Studio reaches AiCompat',
   AiCompat::apiKey('together') === 'tok-parity-value');
ck('settings: and marks that provider configured', AiCompat::configured('together'));
AvSettings::save(['AV_TOGETHER_MODEL' => 'meta-llama/Llama-3.3-70B-Instruct-Lite'], 'test-admin');
AvSettings::flush();
AvSettings::apply();
ck('settings: a model override set in the Studio is the one used',
   AiCompat::model('together') === 'meta-llama/Llama-3.3-70B-Instruct-Lite');

/* The local server takes no key, so the model field is the ONLY thing that can
 * mark it available when the endpoint is left at its default. */
$setreset();
ck('settings: a local server with nothing set is not configured', !AiCompat::configured('local'));
AvSettings::save(['AV_LOCAL_MODEL' => 'llama3.1'], 'test-admin');
AvSettings::flush();
AvSettings::apply();
ck('settings: setting only the local model marks it available', AiCompat::configured('local'));

/* ── .env.example documents the keys the registry accepts ───────────────────
 *
 * The file is how a deployment that manages config as code discovers a setting
 * exists at all, and it has drifted twice: a batch of provider keys landed in the
 * registry with no mention here. Every provider credential and model override
 * must appear, commented out, so nothing is configurable-but-undiscoverable.
 */
$envFile = @file_get_contents(AV_ROOT . '/.env.example');
ck('settings: .env.example is readable', is_string($envFile) && $envFile !== '');
if (is_string($envFile) && $envFile !== '') {
    $undocumented = [];
    foreach (AiCompat::handles() as $h) {
        $want = array_filter([AiCompat::primaryKeyName($h), 'AV_' . strtoupper($h) . '_MODEL']);
        foreach ($want as $k) {
            // Commented or live, either counts as documented; a bare mention in
            // prose does not — it has to be an assignment an admin can uncomment.
            if (!preg_match('/^#?\s*' . preg_quote($k, '/') . '=/m', $envFile)) $undocumented[] = $k;
        }
    }
    ck('settings: .env.example documents every support-tier key'
       . ($undocumented ? ' (missing ' . implode(', ', $undocumented) . ')' : ''), $undocumented === []);

    // The Chat bot refuses every request without its audience, so an admin who
    // never learns the key exists gets a bot that silently answers nothing.
    $chatMissing = [];
    foreach (['AV_CHAT_AUDIENCE', 'AV_CHAT_CERTS_URL'] as $k) {
        if (!preg_match('/^#?\s*' . preg_quote($k, '/') . '=/m', $envFile)) $chatMissing[] = $k;
    }
    ck('settings: .env.example documents the Chat bot keys'
       . ($chatMissing ? ' (missing ' . implode(', ', $chatMissing) . ')' : ''), $chatMissing === []);
}


/* ── ADR 0110: one place, one order, defaults said out loud ───────────── */
$setreset();
$desc = AvSettings::describe();
$fields = [];
foreach ($desc['groups'] as $g) foreach ($g['fields'] as $f) $fields[$f['key']] = $f + ['group' => $g['group']];
$noDefault = [];
foreach ($fields as $k => $f) {
    if ($f['type'] !== 'enum' || in_array('', $f['options'], true)) continue;
    /* One of its options, or one followed by when it changes ("organiser, or shared when …"). */
    if ($f['default'] === '' || !in_array((string) strtok($f['default'], ','), $f['options'], true)) $noDefault[] = $k;
}
ck('adr0110: every dropdown with no blank option names its default, from its options' . ($noDefault ? ' (' . implode(', ', $noDefault) . ')' : ''), $noDefault === []);
ck('adr0110: member-message AI says its default is personalise', ($fields['AV_ENGAGE_AI']['default'] ?? '') === 'personalise' && ($fields['AV_ENGAGE_AI']['value'] ?? 'x') === '');
$js = (string) file_get_contents(AV_ROOT . '/admin/app.js');
ck('adr0110: the Studio shows "Not set" instead of the first option', str_contains($js, "'>Not set: '") && str_contains($js, "f.options.indexOf('') < 0"));
foreach (['AV_RESEND_KEY', 'AV_ELEVENLABS_API_KEY', 'AV_TTS_API_KEY'] as $k) ck("adr0110: $k is now in the Studio, as a secret", isset($fields[$k]) && $fields[$k]['secret'] === true);
foreach (['AV_TTS_ENGINE', 'AV_TTS_VOICE', 'AV_TTS_VOICE_ID', 'AV_TTS_MODEL', 'AV_REC_AUDIENCE', 'AV_REC_STORAGE', 'AV_REC_RETAIN_DAYS', 'AV_REC_QUOTA_MB', 'AV_REC_TRANSCRIBE_PARTS_DAY', 'AV_REC_VOCAB', 'AV_INDEXNOW', 'AV_INDEXNOW_KEY', 'AV_ANALYTICS_OFF', 'PARTNERS_NOTIFY_EMAIL'] as $k) {
    ck("adr0110: $k is in the Studio", isset($fields[$k]) && $fields[$k]['secret'] === false);
}
/* A number is a number, inside its range. */
ck('adr0110: a number setting refuses anything but digits', isset(AvSettings::save(['AV_REC_QUOTA_MB' => '12abc'], 'test')['errors']['AV_REC_QUOTA_MB']));
$r = AvSettings::save(['AV_REC_RETAIN_DAYS' => '99999'], 'test');
ck('adr0110: …and a number past its limit', empty($r['saved']) && isset($r['errors']['AV_REC_RETAIN_DAYS']));
$r = AvSettings::save(['AV_REC_RETAIN_DAYS' => '14', 'AV_TTS_VOICE' => 'nova'], 'test');
AvSettings::flush(); AvSettings::apply();
ck('adr0110: a value set here reaches the code that reads it at once (recorder, read aloud)', getenv('AV_REC_RETAIN_DAYS') === '14' && Tts::voice() === 'nova');
ck('adr0110: a bad IndexNow key is refused', isset(AvSettings::save(['AV_INDEXNOW_KEY' => 'no spaces!'], 'test')['errors']['AV_INDEXNOW_KEY']));
/* One order everywhere: the Studio, then config.php, then the environment. */
$setreset();
putenv('AV_ENGAGE_AI=off');
ck('adr0110: with nothing in the Studio, the environment applies', EngageAi::mode() === 'off');
AvSettings::save(['AV_ENGAGE_AI' => 'assist'], 'test'); AvSettings::flush();
ck('adr0110: a Studio value wins over the environment for member-message AI, read through Config (Studio, config.php, environment)', EngageAi::mode() === 'assist'
    && str_contains((string) file_get_contents(AV_ROOT . '/lib/EngageAi.php'), "Config::get('AV_ENGAGE_AI', '')"));
$setreset();
putenv('AV_WS_DRIVE_FOLDER_ID=env-folder');
AvSettings::save(['AV_GDRIVE_FOLDER_ID' => 'studio-folder'], 'test'); AvSettings::flush();
$gw = (string) file_get_contents(AV_ROOT . '/lib/GoogleWorkspace.php');
ck('adr0110: the Drive folder set in the Studio wins over the old environment name', substr_count($gw, "(Config::get('AV_GDRIVE_FOLDER_ID', '') ?: Config::get('AV_WS_DRIVE_FOLDER_ID', ''))") === 2 && substr_count($gw, "Config::get('AV_WS_DRIVE_FOLDER_ID', '') ?:") === 0);
putenv('AV_WS_DRIVE_FOLDER_ID');
if (!defined('AV_NGV_REVIEW_ESCALATE_DAYS_TEST')) {
    putenv('AV_NGV_REVIEW_ESCALATE_DAYS=9');
    ck('adr0110: the NGV escalation days are read through the one order', Sanctions::reviewEscalateDays() === 9 && str_contains((string) file_get_contents(AV_ROOT . '/lib/Sanctions.php'), "Config::get('AV_NGV_REVIEW_ESCALATE_DAYS'"));
    putenv('AV_NGV_REVIEW_ESCALATE_DAYS');
}
$setreset();
putenv('GROQ_API_KEY=gsk_test_only');
$tk = array_column(AvSettings::testable(), null, 'key');
ck('adr0110: Groq, once it has a key, gets its own Test button', isset($tk['compat:groq']) && $tk['compat:groq']['label'] === 'Groq');
ck('adr0110: and there is a test of the AI the way the site uses it', isset($tk['route']));
ck('adr0110: an unknown provider is refused by the test, not sent anywhere', AvSettings::test('compat:nope')['ok'] === false);
putenv('GROQ_API_KEY');
ck('adr0110: no key, no Groq button', !isset(array_column(AvSettings::testable(), null, 'key')['compat:groq']));
ck('adr0110: Setup points to the settings on other screens', str_contains($js, 'SETTINGS_ELSEWHERE') && str_contains($js, "id: 'signin'") && str_contains($js, "sub: 'dues'"));

$setreset();

/* ── ADR 0112: what needs attention, tests remembered, a named person ─── */
$sfx12 = bin2hex(random_bytes(3));
$hk = static fn(): array => array_map(static fn($x) => $x['key'] . '|' . $x['text'], AvSettings::health());
$hasText = static fn(string $needle): bool => (bool) array_filter($hk(), static fn($l) => str_contains($l, $needle));
$aiWasOn = AvRules::bool('ai.enabled');
AvRules::save(['ai.enabled' => '1'], 'test');
ck('adr0112: the AI on with no provider key is a problem on the list', $hasText('no AI provider has a key'));
putenv('GROQ_API_KEY=gsk_test_only');
ck('adr0112: …and leaves the list once one key is set', !$hasText('no AI provider has a key'));
putenv('GROQ_API_KEY');
AvRules::save(['ai.enabled' => '0'], 'test');
ck('adr0112: with the AI switched off, a missing key is not a problem', !$hasText('no AI provider has a key'));
AvRules::save(['ai.enabled' => $aiWasOn ? '1' : '0'], 'test');
AvSettings::save(['AV_SEARCH_PROVIDER' => 'brave'], 'test'); AvSettings::flush();
ck('adr0112: a choice whose key is missing says which, and links to it', in_array('AV_BRAVE_API_KEY|Web search uses Brave, but Brave Search API key is not set.', $hk(), true)
    || (bool) array_filter($hk(), static fn($l) => str_starts_with($l, 'AV_BRAVE_API_KEY|Web search uses Brave, but ')));
AvSettings::save(['AV_BRAVE_API_KEY' => 'BSA-test-' . $sfx12], 'test'); AvSettings::flush();
ck('adr0112: …and is gone once the key is set', !$hasText('Web search uses Brave'));
AvSettings::save(['AV_MAIL_TRANSPORT' => 'gas', 'AV_GAS_URL' => 'https://script.google.com/macros/s/x/exec'], 'test'); AvSettings::flush();
ck('adr0112: two missing pieces are named together; one set is not named', (bool) array_filter($hk(), static fn($l) => str_contains($l, 'Mail is sent only through Apps Script, but ') && !str_contains($l, 'URL')));
ck('adr0112: every rule names settings that exist', !array_filter(AvSettings::NEEDS, static fn($n) => !AvSettings::defined($n[0]) || array_filter($n[2], static fn($k) => !AvSettings::defined($k))));
ck('adr0112: every AI key named exists', !array_filter(AvSettings::AI_KEYS, static fn($k) => !AvSettings::defined($k)));
$setreset();
/* Tests are remembered, and a failed one is on the list. */
try { Database::pdo()->exec('DELETE FROM av_settings_checks'); } catch (Throwable $e) {}
AvSettings::recordTest('search', ['ok' => false, 'detail' => 'No search key ' . $sfx12, 'ms' => 12], 'ada@x');
$lt = AvSettings::lastTests();
ck('adr0112: a test result is kept with who ran it and when', ($lt['search']['by'] ?? '') === 'ada@x' && ($lt['search']['ok'] ?? 1) === 0 && ($lt['search']['label'] ?? '') === 'Web search');
ck('adr0112: a failed last test is on the attention list', (bool) array_filter(AvSettings::health(), static fn($x) => ($x['test'] ?? '') === 'search' && str_contains($x['text'], 'No search key ' . $sfx12)));
AvSettings::recordTest('search', ['ok' => true, 'detail' => 'fine', 'ms' => 9], 'bola@x');
ck('adr0112: a passing test replaces it and leaves the list', (AvSettings::lastTests()['search']['by'] ?? '') === 'bola@x' && !array_filter(AvSettings::health(), static fn($x) => ($x['test'] ?? '') === 'search'));
AvSettings::recordTest('not-a-test-' . $sfx12, ['ok' => false], 'ada@x');
ck('adr0112: a name that is not a test is not kept', !isset(AvSettings::lastTests()['not-a-test-' . $sfx12]));
ck('adr0112: each Test button carries its last result', array_key_exists('last', array_column(AvSettings::testable(), null, 'key')['search'] ?? []));
ck('adr0112: Setup is described with its attention list', array_key_exists('health', AvSettings::describe()));
try { Database::pdo()->exec('DELETE FROM av_settings_checks'); } catch (Throwable $e) {}
$api12 = (string) file_get_contents(AV_ROOT . '/admin/api.php');
ck('adr0112: a setting is saved under the name of who changed it, not "admin"', str_contains($api12, '$res = AvSettings::save($vals, av_admin_actor());') && !str_contains($api12, "AvSettings::save(\$vals, av_admin_role() ?: 'admin')"));
ck('adr0112: a test is recorded under who ran it', str_contains($api12, 'AvSettings::recordTest($what, $res, av_admin_actor());'));
ck('adr0112: migration 0062 makes the table', str_contains((string) file_get_contents(AV_ROOT . '/db/migrations/0062_settings_checks.php'), 'AvSettings::ensure()'));
$js12 = (string) file_get_contents(AV_ROOT . '/admin/app.js');
ck('adr0112: a refused field keeps what was typed, and says why', str_contains($js12, 'renderSetup(d); setupDirty = {}; setupKeep(back, errs);') && str_contains($js12, "'Not saved: ' + errs[k]"));
ck('adr0112: Save says how many changes wait; leaving with any asks first', str_contains($js12, "'Save ' + n + ' change'") && str_contains($js12, "addEventListener('beforeunload'"));
ck('adr0112: the attention list leads Setup, and links to the field', str_contains($js12, "tb0.insertAdjacentHTML('beforebegin', setupHealthHtml(d.health || []))") && str_contains($js12, 'class="setup-jump" data-key='));
ck('adr0112: Rules can be searched, and narrowed to the ones changed', str_contains($js12, 'id="rulesFind"') && str_contains($js12, "row.getAttribute('data-src') === 'studio'"));
$setreset();
