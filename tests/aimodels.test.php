<?php
/**
 * tests/aimodels.test.php — retired models are never sent, and a model a provider calls gone is
 * swapped for its successor on the same call (lib/AiModels.php, ADR 0123).
 *
 * The wire is real: a fake OpenAI-wire provider (tests/fixtures/fake-ai.php) is served with
 * php -S and Groq's base URL pointed at it. Run via tests/run.php.
 */
declare(strict_types=1);

AiModels::reset();
try { Database::pdo()->exec('DELETE FROM ai_models_gone'); } catch (Throwable $e) {}

/* ══ The lists ══ */
ck('aimodels: Groq’s shut-down default is never sent', AiModels::pick('groq', 'llama-3.3-70b-versatile') === 'openai/gpt-oss-120b');
ck('aimodels: …nor Gemini’s', AiModels::pick('gemini', 'gemini-2.0-flash') === 'gemini-3.6-flash');
ck('aimodels: a current model someone set is kept', AiModels::pick('gemini', 'gemini-2.5-pro') === 'gemini-2.5-pro');
ck('aimodels: the shipped defaults are current', AiCompat::setModel('groq') === 'openai/gpt-oss-120b' && Gemini::DEFAULT_MODEL === 'gemini-3.6-flash');
ck('aimodels: no retired model is anyone’s successor', (function () {
    foreach (AiModels::NEXT as $h => $list) foreach ($list as $m) if (in_array($m, AiModels::RETIRED[$h] ?? [], true)) return false;
    return true; })());
foreach (['The model `llama-3.3-70b-versatile` has been decommissioned and is no longer supported.',
          'models/gemini-2.0-flash is not found for API version v1beta, or is not supported for generateContent.',
          'The model `gpt-4o-mini` does not exist or you do not have access to it.'] as $e)
    ck('aimodels: read as a gone model: ' . mb_substr($e, 0, 50), AiModels::gone($e));
foreach (['Groq is not configured.', 'Rate limit reached for requests', 'Service unavailable.', 'Invalid API Key', 'AI assistance is switched off in the Studio rules.'] as $e)
    ck('aimodels: not a gone model (no swap, no memory): ' . $e, !AiModels::gone($e));

/* ══ The wire ══ */
$port = 18000 + random_int(0, 900);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, AV_ROOT . '/tests/fixtures/fake-ai.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
$log = sys_get_temp_dir() . '/av-fake-ai.log';
$was = ['GROQ_API_KEY' => getenv('GROQ_API_KEY'), 'AV_GROQ_BASE_URL' => getenv('AV_GROQ_BASE_URL'), 'AV_GROQ_MODEL' => getenv('AV_GROQ_MODEL')];
putenv('GROQ_API_KEY=test-key');
try {
    /* Someone set the shut-down model by hand: it is not sent at all. */
    putenv('AV_GROQ_MODEL=llama-3.3-70b-versatile'); putenv("AV_GROQ_BASE_URL=http://127.0.0.1:$port/ok");
    @unlink($log); AiModels::reset();
    $r = AvRouter::callOne('groq', 'Say ok', ['max_tokens' => 8]);
    ck('aimodels wire: a hand-set retired model is replaced before sending, and answers', !empty($r['ok']) && $r['text'] === 'ok from openai/gpt-oss-120b');
    ck('aimodels wire: …the retired name never went out', !str_contains((string) @file_get_contents($log), 'llama-3.3-70b-versatile'));

    /* The provider retires the successor too: learned on the call, the next one answers the same call. */
    putenv("AV_GROQ_BASE_URL=http://127.0.0.1:$port/gone120");
    @unlink($log); AiModels::reset();
    $r = AvRouter::callOne('groq', 'Say ok', ['max_tokens' => 8]);
    ck('aimodels wire: a model the provider calls gone is swapped on the same call', !empty($r['ok']) && $r['text'] === 'ok from openai/gpt-oss-20b');
    ck('aimodels wire: …and the swap is said', str_contains((string) ($r['note'] ?? ''), 'openai/gpt-oss-120b is retired'));
    ck('aimodels wire: …and remembered, so the next call does not try it again', (function () use ($port, $log) {
        @unlink($log); AiModels::reset();   // reloaded from the table, as a new request would
        AvRouter::callOne('groq', 'Say ok', ['max_tokens' => 8]);
        return trim((string) @file_get_contents($log)) === 'openai/gpt-oss-20b'; })());
    ck('aimodels wire: what was learned is listed for System → AI', in_array('openai/gpt-oss-120b', array_column(AiModels::goneList(), 'model'), true));

    /* A provider that is merely down: no swap, nothing remembered. */
    Database::pdo()->exec('DELETE FROM ai_models_gone'); AiModels::reset();
    putenv("AV_GROQ_BASE_URL=http://127.0.0.1:$port/busy"); putenv('AV_GROQ_MODEL=');
    @unlink($log);
    $r = AvRouter::callOne('groq', 'Say ok', ['max_tokens' => 8]);
    ck('aimodels wire: an outage is not a retirement (one try, nothing marked gone)', empty($r['ok']) && count(file($log)) === 1 && AiModels::goneList() === []);

    /* Through the router, as member-message drafting calls it. */
    putenv("AV_GROQ_BASE_URL=http://127.0.0.1:$port/ok"); putenv('AV_GROQ_MODEL=llama-3.3-70b-versatile'); AiModels::reset();
    $r = AvRouter::complete(AvRouter::JOB_BULK, 'Say ok', ['max_tokens' => 8, 'actor' => 'test']);
    ck('aimodels wire: the bulk route (member messages) answers again', !empty($r['ok']) && $r['provider'] === 'groq');
} finally {
    foreach ($was as $k => $v) putenv($v === false ? $k : "$k=$v");
    proc_terminate($proc); proc_close($proc); @unlink($log);
    try { Database::pdo()->exec('DELETE FROM ai_models_gone'); } catch (Throwable $e) {}
    AiModels::reset();
}
