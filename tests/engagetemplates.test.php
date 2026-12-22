<?php
/**
 * tests/engagetemplates.test.php — the Studio's message templates (lib/EngageTemplates.php).
 *
 * Every default is seeded once and is usable as written; seeding never undoes
 * a staff edit or a retirement; a template cannot carry a bad placeholder or
 * link; the Studio actions are staff-only, CSRF-guarded and audited; and a
 * broadcast cannot go out with [fill-in] words left in it.
 */
declare(strict_types=1);

$pdo = Database::pdo();
EngageTemplates::ensure();
$sfx = random_int(100000, 999999);
$by = 'tpltest' . $sfx;

/* ── Seeded, and every default is fit to send ──────────────────────────── */
$keys = array_map('strval', $pdo->query('SELECT tkey FROM engage_templates')->fetchAll(PDO::FETCH_COLUMN));
$want = array_merge(...array_map('array_keys', array_values(EngageTemplates::DEFAULTS)));
$want = array_merge($want, array_keys(YearLetter::TEMPLATES));
ck('seed: every everyday and year-end template is in the table', !array_diff($want, $keys) && count($want) >= 18);
$okD = true; $bad = '';
foreach (EngageTemplates::DEFAULTS as $g => $list) foreach ($list as $k => $t) {
    $fits = isset($t['label'], $t['title'], $t['body'], $t['sms'], $t['cta']) && mb_strlen($t['sms']) <= 300
        && str_contains($t['sms'], '{portal}') && str_contains($t['title'] . $t['body'], '{first}')
        && !preg_match('/\{(?!(?:' . implode('|', EngageBroadcasts::PLACEHOLDERS) . ')\})[a-z_]+\}/', $t['title'] . $t['body'] . $t['sms']);
    if (!$fits) { $okD = false; $bad .= $k . ' '; }
}
ck('defaults: each has every field, one short WhatsApp text with the portal link, the member\'s name, and only known placeholders ' . $bad, $okD);
$all = json_encode(EngageTemplates::DEFAULTS);
ck('defaults: none names an amount or shames anyone', !preg_match('/₦|NGN|\bowe|\bfailed|\blazy|\bmissed\b/i', $all));

/* ── Seeding is safe to run again ──────────────────────────────────────── */
$wk = $pdo->query("SELECT id FROM engage_templates WHERE tkey = 'week_ahead'")->fetchColumn();
$pdo->prepare('UPDATE engage_templates SET title = ? WHERE id = ?')->execute(['Edited ' . $sfx, $wk]);
$pdo->prepare("UPDATE engage_templates SET retired = 1 WHERE tkey = 'feedback'")->execute();
$added = EngageTemplates::seed();
ck('seed again: adds nothing, keeps a staff edit, and does not bring back a retired one',
   $added === 0 && $pdo->query("SELECT title FROM engage_templates WHERE id = " . (int) $wk)->fetchColumn() === 'Edited ' . $sfx
   && (int) $pdo->query("SELECT retired FROM engage_templates WHERE tkey = 'feedback'")->fetchColumn() === 1
   && (int) $pdo->query("SELECT COUNT(*) FROM engage_templates WHERE tkey = 'feedback'")->fetchColumn() === 1);
$list = EngageTemplates::all();
ck('the picker: lists what is in use, everyday first and year-end last', !in_array('feedback', array_column($list, 'label'), true)
   && reset($list)['group'] === 'Everyday' && end($list)['group'] === EngageTemplates::YEAR_END);
$pdo->prepare("UPDATE engage_templates SET retired = 0 WHERE tkey = 'feedback'")->execute();
$pdo->prepare('UPDATE engage_templates SET title = ? WHERE id = ?')->execute([EngageTemplates::DEFAULTS['Everyday']['week_ahead']['title'], $wk]);

/* ── Saving and retiring ───────────────────────────────────────────────── */
$form = ['label' => 'Test ' . $sfx, 'title' => 'Hello {first}', 'body' => 'A message long enough to keep, {first}.', 'sms_body' => 'Hi {first}: {portal}', 'url' => '{portal}', 'cta' => 'Open'];
$r = EngageTemplates::save(0, $form, $by);
$tid = (int) ($r['id'] ?? 0);
ck('save: a new template goes into the picker', $r['ok'] && isset($r['templates'][$tid]) && $r['templates'][$tid]['label'] === 'Test ' . $sfx);
ck('save: refuses a placeholder it cannot fill', !EngageTemplates::save(0, ['label' => 'X' . $sfx] + ['title' => 'Hi {nickname}'] + $form, $by)['ok']);
ck('save: refuses a link that is not {portal}, / or https://', !EngageTemplates::save(0, ['label' => 'Y' . $sfx, 'url' => 'javascript:alert(1)'] + $form, $by)['ok']);
ck('save: refuses a second template with the same name', !EngageTemplates::save(0, $form, $by)['ok']);
ck('save: refuses a nameless or empty one', !EngageTemplates::save(0, ['label' => ''] + $form, $by)['ok'] && !EngageTemplates::save(0, ['label' => 'Z' . $sfx, 'body' => 'short'] + $form, $by)['ok']);
$u = EngageTemplates::save($tid, ['title' => 'Changed {first}'] + $form, $by);
ck('save: updating keeps the same template', $u['ok'] && $u['id'] === $tid && $u['templates'][$tid]['title'] === 'Changed {first}');
$aud = (int) $pdo->query("SELECT COUNT(*) FROM lms_audit WHERE action IN ('template.save','template.retire') AND detail LIKE " . $pdo->quote('%' . $sfx))->fetchColumn();
$x = EngageTemplates::retire($tid, $by);
ck('retire: it leaves the picker, and a second retire is refused', $x['ok'] && !isset($x['templates'][$tid]) && !EngageTemplates::retire($tid, $by)['ok']);
ck('save: a retired template cannot be updated', !EngageTemplates::save($tid, $form + ['label' => 'Again ' . $sfx], $by)['ok']);
$aud2 = (int) $pdo->query("SELECT COUNT(*) FROM lms_audit WHERE action IN ('template.save','template.retire') AND detail LIKE " . $pdo->quote('%' . $sfx))->fetchColumn();
ck('audit: every save and retire is logged', $aud === 2 && $aud2 === 3);

/* ── The Studio actions ────────────────────────────────────────────────── */
$api = (string) file_get_contents(AV_ROOT . '/admin/api.php');
ck('Studio: the actions are staff capabilities, POST only, and go through the shared CSRF check',
   str_contains($api, "'engage_tpl_save', 'engage_tpl_retire',") && substr_count($api, "case 'engage_tpl_") === 2
   && preg_match("/case 'engage_tpl_save': \{\s*if \(\\\$method !== 'POST'\)/", $api) === 1 && str_contains($api, 'if ($writing && !av_admin_bearer_ok()) av_csrf_require();'));
$js = (string) file_get_contents(AV_ROOT . '/admin/app.js');
ck('Studio: template names go into the picker as text, never as HTML', str_contains($js, 'o.textContent = list[id].label;') && !preg_match('/engBcTpl[^\n]*innerHTML/', $js));
ck('Studio: the migration and bootstrap load it', is_file(AV_ROOT . '/db/migrations/0056_engage_templates.php') && str_contains((string) file_get_contents(AV_ROOT . '/lib/bootstrap.php'), "require_once __DIR__ . '/EngageTemplates.php';"));

/* ── A broadcast never goes out with [fill-in] words ───────────────────── */
$clean = new ReflectionMethod('EngageBroadcasts', 'clean'); $clean->setAccessible(true);
$e = $clean->invoke(null, ['title' => 'Hi {first}', 'body' => 'We meet today at [time], see you there {first}.', 'list_id' => 0])['err'];
$ok = $clean->invoke(null, ['title' => 'Hi {first}', 'body' => 'We meet today at 4pm, see you there {first}.', 'list_id' => 0])['err'];
ck('broadcast: [brackets] left in are refused; filled in, it passes that check', str_contains($e, 'Fill in [time]') && !str_contains($ok, 'Fill in'));

$pdo->prepare('DELETE FROM engage_templates WHERE label LIKE ?')->execute(['%' . $sfx]);
/* The audit trail is sealed (AdminAudit::seal): its rows stay. */

/* ── WhatsApp (Meta) versions: what Meta rejected (owner, 2026-12-22: "parameters are missing brackets or contain text instead of numerals") ── */
$metaBad = [];
foreach (EngageTemplates::metaAll() as $mt) foreach (EngageTemplates::metaProblems($mt['body'], $mt['samples']) as $pr) $metaBad[] = $mt['name'] . ': ' . $pr;
ck('Meta: every template converts to a body Meta accepts ' . implode('; ', $metaBad), !$metaBad && count(EngageTemplates::metaAll()) >= 19);
ck('Meta: the Studio\'s own template (heading {{1}}, message {{2}}) is accepted too, with two samples', !EngageTemplates::metaProblems(EngageChannels::WA_BODY, EngageChannels::WA_SAMPLES) && count(EngageChannels::WA_SAMPLES) === 2);
$mtA = EngageTemplates::metaAll()['meeting_today'];
ck('Meta: Studio placeholders and [fill-ins] become {{1}}, {{2}} … in order, each with a sample, and {portal} the real link',
   !preg_match('/\{(?!\{)[a-z]|\[/', $mtA['body']) && str_contains($mtA['body'], '{{1}}') && str_contains($mtA['body'], '{{4}}') && count($mtA['samples']) === 4 && str_contains($mtA['body'], EngagePersonal::portalUrl()));
$refused = static fn (string $b, array $s): bool => EngageTemplates::metaProblems($b, $s) !== [];
ck('Meta checker: refuses a Studio placeholder, a single bracket, numbers out of order and a missing sample',
   $refused('Hi {first}, your week is ready for you to see now and act on.', []) && $refused('Hi [name], your week is ready for you to see now and act on.', [])
   && $refused('Hi {{2}} and {{1}}, your week is ready for you to see now and act on today.', ['a', 'b']) && $refused('Hi {{1}}, your week is ready for you to see now and act on.', []));
ck('Meta checker: refuses a body that starts or ends on a parameter, two side by side, or too many for its length',
   $refused('{{1}}, your week is ready for you to see now and act on.', ['a']) && $refused('Your week is ready for you to see now, and act on it {{1}}.', ['a'])
   && $refused('Hi {{1}}, {{2}} is ready for you to see now and to act on it today.', ['a', 'b']) && $refused('Hi {{1}} at {{2}} on {{3}} ok.', ['a', 'b', 'c']));
ck('Meta checker: accepts a well-formed body', !$refused('Hi {{1}}, your week with Afrovanguard is ready for you to see now. Thank you.', ['Amaka']));
exec(PHP_BINARY . ' ' . escapeshellarg(AV_ROOT . '/tools/build-meta-templates.php') . ' --check', $o, $rc);
ck('Meta: the ready-to-submit guide is current (php tools/build-meta-templates.php)', $rc === 0);
$endsOn = EngageTemplates::forMeta('x_test', ['sms' => 'Your week with Afrovanguard is ready to see now, {first}', 'label' => 'x']);
ck('Meta: a message that would end on a parameter gets closing words, so Meta accepts it', !EngageTemplates::metaProblems($endsOn['body'], $endsOn['samples']) && str_ends_with($endsOn['body'], 'Thank you.'));
