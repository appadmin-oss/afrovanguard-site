<?php
/**
 * tools/build-meta-templates.php — writes docs/templates/whatsapp-meta-templates.md:
 * every Studio template in the exact shape Meta (WhatsApp) accepts, ready to
 * paste into WhatsApp Manager or Kapso. Refuses to write if any template
 * breaks Meta's rules (lib/EngageTemplates.php::metaProblems).
 *
 *   php tools/build-meta-templates.php          write the file
 *   php tools/build-meta-templates.php --check  exit 1 if the file is out of date
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
require __DIR__ . '/../lib/bootstrap.php';

$md = "# WhatsApp templates for Meta (ready to submit)\n\n"
    . "Built by `php tools/build-meta-templates.php` from lib/EngageTemplates.php. Do not edit by hand.\n\n"
    . "**Why your template was rejected.** Meta only accepts parameters written as two curly brackets around a number: `{{1}}`, `{{2}}`, in order. "
    . "The Studio's own placeholders (`{first}`, `{portal}`, `{year}`) and the `[fill-in]` words are for the Studio only. Never paste them into Meta.\n\n"
    . "**How to submit one** (WhatsApp Manager → Message templates → Create, or Kapso):\n"
    . "1. Category as given below, name exactly as given, language *English*.\n"
    . "2. Paste the body as it is.\n"
    . "3. For each `{{n}}`, Meta asks for a sample: use the samples listed. Samples are only for the reviewers; real messages fill in each member's own.\n\n"
    . "Rules every body below already meets: numbered parameters in order, never at the very start or end, never two side by side, "
    . "enough words for the number of parameters, under 1,024 characters.\n\n---\n\n";

$bad = [];
$check = static function (string $name, string $body, array $samples) use (&$bad): void {
    foreach (EngageTemplates::metaProblems($body, $samples) as $p) $bad[] = $name . ': ' . $p;
};

$md .= "## 1. The one template the Studio sends with\n\n"
    . "Sending from the Studio needs only this one. Its name goes in System → Member messages → WhatsApp template "
    . "(blank means `av_member_love` once Meta approves it, and the first template, `av_member_update`, until then). The Studio puts the heading in `{{1}}` and the message in `{{2}}`. "
    . "The Studio's **Send all templates to Meta** button (Studio → Channels) submits this one and all of section 2 in one go, and shows Meta's decision on each.\n\n"
    . "- **Name:** `av_member_love`\n- **Category:** Marketing\n- **Language:** English (`en`)\n\n"
    . "```\n" . EngageChannels::WA_BODY . "\n```\n\n";
foreach (EngageChannels::WA_SAMPLES as $i => $sm) $md .= '- Sample for `{{' . ($i + 1) . '}}`: ' . $sm . "\n";
$check(EngageChannels::WA_TEMPLATE, EngageChannels::WA_BODY, EngageChannels::WA_SAMPLES);

$md .= "\n---\n\n## 2. One template per message (for sending by hand from WhatsApp Manager or Kapso)\n\n"
    . "Only needed if you send these outside the Studio. Submit the ones you will use.\n";
$group = '';
foreach (EngageTemplates::metaAll() as $t) {
    if ($t['group'] !== $group) { $group = $t['group']; $md .= "\n### " . $group . "\n"; }
    $md .= "\n#### " . $t['label'] . "\n\n- **Name:** `" . $t['name'] . "`\n- **Category:** " . ucfirst(strtolower($t['category'])) . "\n- **Language:** English (`en`)\n\n```\n" . $t['body'] . "\n```\n\n";
    foreach ($t['samples'] as $i => $sm) $md .= '- Sample for `{{' . ($i + 1) . '}}`: ' . $sm . "\n";
    if (!$t['samples']) $md .= "- No parameters.\n";
    $check($t['name'], $t['body'], $t['samples']);
}

if ($bad) { fwrite(STDERR, "Meta would refuse:\n - " . implode("\n - ", $bad) . "\n"); exit(1); }
$file = AV_ROOT . '/docs/templates/whatsapp-meta-templates.md';
if (in_array('--check', $argv, true)) { $same = is_file($file) && file_get_contents($file) === $md; echo $same ? "Meta templates current.\n" : "Out of date: run php tools/build-meta-templates.php\n"; exit($same ? 0 : 1); }
file_put_contents($file, $md);
echo 'Wrote ' . count(EngageTemplates::metaAll()) . " Meta templates (and " . EngageChannels::WA_TEMPLATE . ").\n";
