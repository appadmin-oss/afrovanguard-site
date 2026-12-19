<?php
/**
 * partner/index.php — ask to partner with Afrovanguard, at /partner/ (ADR 0048).
 *
 * Replaces the "email us about partnering" links: an enquiry sent here lands in the Studio's
 * Partnerships inbox, where somebody takes it, answers it and closes it, instead of in a
 * mailbox nobody owns. A plain form post: it works without script, on any phone. Every rule
 * is in lib/Partnerships.php; this page reads the request and answers.
 *
 *   ?initiative=<slug>   preselects one of the seven (links from a project's page do this).
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';
require_once AV_ROOT . '/lib/partials.php';

header('Cache-Control: no-store, private');
$S = defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : 'https://afrovanguard.org.ng';
$e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$inits = Partnerships::initiatives();
$in = ['org' => '', 'org_kind' => '', 'name' => '', 'role' => '', 'email' => '', 'phone' => '', 'website' => '',
       'initiative' => isset($inits[(string) ($_GET['initiative'] ?? '')]) ? (string) $_GET['initiative'] : 'any', 'ways' => [], 'message' => ''];
$done = ''; $err = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    foreach (array_keys($in) as $k) if (isset($_POST[$k])) $in[$k] = $k === 'ways' ? array_map('strval', (array) $_POST[$k]) : (string) $_POST[$k];
    if (!av_csrf_valid((string) ($_POST['csrf'] ?? ''))) $err = 'This page had been open a while. Please send it again.';
    elseif (!av_rate_ok('partnership', 6, 3600)) $err = 'Several enquiries came from here in the last hour. Please try again later.';
    else {
        $r = Partnerships::submit($in + ['hp' => (string) ($_POST['company_site'] ?? ''), 'ms' => $_POST['av_ms'] ?? null,
                                         'turnstile' => (string) ($_POST['cf-turnstile-response'] ?? '')]);
        if (!empty($r['ok'])) $done = (string) $r['ref']; else $err = (string) $r['error'];
    }
}
$csrf = av_csrf_token();

render_head([
    'title' => 'Partner with Afrovanguard: send an enquiry',
    'desc' => 'Tell Afrovanguard who you are and how you would like to partner: funding, equipment, skills, a venue, media or a programme together. A member of the team answers.',
    'canonical' => $S . '/partner/', 'css' => ['/assets/site/records.css', '/assets/site/partner.css'],
    'jsonld' => [schema_org(), schema_breadcrumb([['name' => 'Home', 'url' => $S . '/'], ['name' => 'Projects', 'url' => $S . '/expressions/'], ['name' => 'Partner with us']])],
]);
render_nav('');
$field = static function (string $name, string $label, string $control, string $hint = '', bool $optional = false) use ($e): string {
    return '<div class="pn-field"><label for="pn-' . $name . '">' . $e($label) . ($optional ? '<span class="pn-opt">optional</span>' : '') . '</label>' . $control
         . ($hint !== '' ? '<p class="pn-hint" id="pn-' . $name . '-h">' . $e($hint) . '</p>' : '') . '</div>';
};
$text = static function (string $name, string $type, int $max, string $auto, bool $req = true, string $hint = '') use ($e, $in): string {
    return '<input id="pn-' . $name . '" name="' . $name . '" type="' . $type . '" maxlength="' . $max . '" autocomplete="' . $auto . '" value="' . $e((string) $in[$name]) . '"'
         . ($req ? ' required' : '') . ($hint !== '' ? ' aria-describedby="pn-' . $name . '-h"' : '') . ' />';
};
?>
<main id="main" tabindex="-1" class="pr">
  <section class="pl" aria-labelledby="pn-h">
    <div class="pl-in">
      <nav class="ph-crumbs" aria-label="Breadcrumb"><ol class="av-crumbs"><li><a href="/">Home</a><span aria-hidden="true">›</span></li><li><a href="/expressions/">Expressions</a><span aria-hidden="true">›</span></li><li><span aria-current="page">Partner with us</span></li></ol></nav>
      <div class="pn-grid" style="margin-top:24px">
        <div class="pn-aside">
          <p class="pr-eye">Partnerships</p>
          <h1 class="pr-h2" id="pn-h">Partner with Afrovanguard</h1>
          <p class="pr-lead">Funders, brands, schools, media and people who want to build something with young Africans in Alimosho and beyond. Tell us who you are and what you have in mind.</p>
          <ol class="pn-steps">
            <li><b>You send this form.</b> You get a reference by email straight away.</li>
            <li><b>A named person takes it.</b> Usually within five working days, they write back to plan it with you.</li>
            <li><b>We keep the record.</b> What we do together goes on the public record, the way every project's does.</li>
          </ol>
          <p class="pn-hint">Want to see that record first? <a class="pr-link" href="/projects/partners/">Read Afrovanguard for partners</a>.</p>
        </div>
        <div class="pn-card">
<?php if ($done !== ''): ?>
          <div class="pn-done" role="status" tabindex="-1" id="pn-done" autofocus>
            <p class="pr-eye">Sent</p>
            <h2>Thank you. We have your enquiry.</h2>
            <p>Your reference is <span class="pn-ref"><?= $e($done) ?></span>. We have emailed it to you too. Quote it if you write to us about this.</p>
            <p>A member of the team will answer you, usually within five working days.</p>
            <p><a class="pr-btn pr-btn--ghost" href="/expressions/">See our expressions</a></p>
          </div>
<?php else: ?>
          <form class="pn-form" method="post" action="/partner/<?= $in['initiative'] !== 'any' ? '?initiative=' . $e(rawurlencode($in['initiative'])) : '' ?>" data-shield novalidate>
            <input type="hidden" name="csrf" value="<?= $e($csrf) ?>" />
            <div class="pn-hp" aria-hidden="true"><label for="pn-cs">Company website</label><input id="pn-cs" name="company_site" type="text" tabindex="-1" autocomplete="off" /></div>
<?php if ($err !== ''): ?>
            <p class="pn-msg" role="alert" id="pn-err" tabindex="-1" autofocus><?= $e($err) ?></p>
<?php endif; ?>
            <fieldset>
              <legend>About you</legend>
              <div class="pn-row">
                <?= $field('org', 'Organisation', $text('org', 'text', 160, 'organization', true, 'x'), 'Or your own name, if it is just you.') ?>
                <?= $field('org_kind', 'What kind of organisation', '<select id="pn-org_kind" name="org_kind" required><option value="">Choose one</option>'
                      . implode('', array_map(static fn($k, $v) => '<option value="' . $e($k) . '"' . ($in['org_kind'] === $k ? ' selected' : '') . '>' . $e($v) . '</option>', array_keys(Partnerships::KINDS), Partnerships::KINDS)) . '</select>') ?>
              </div>
              <div class="pn-row">
                <?= $field('name', 'Your name', $text('name', 'text', 80, 'name')) ?>
                <?= $field('role', 'Your role', $text('role', 'text', 80, 'organization-title', false), '', true) ?>
              </div>
              <div class="pn-row">
                <?= $field('email', 'Email', $text('email', 'email', 191, 'email', true, 'x'), 'We answer you here. It is never shown.') ?>
                <?= $field('phone', 'Phone', $text('phone', 'tel', 20, 'tel', false), '', true) ?>
              </div>
              <?= $field('website', 'Website', $text('website', 'url', 200, 'url', false, 'x'), 'The full address, starting with https://', true) ?>
            </fieldset>
            <fieldset>
              <legend>The partnership</legend>
              <?= $field('initiative', 'Which expression', '<select id="pn-initiative" name="initiative">'
                    . implode('', array_map(static fn($k, $v) => '<option value="' . $e($k) . '"' . ($in['initiative'] === $k ? ' selected' : '') . '>' . $e($v) . '</option>', array_keys($inits), $inits)) . '</select>') ?>
              <div class="pn-ways" role="group" aria-labelledby="pn-ways-l">
                <p id="pn-ways-l">How would you like to partner? <span class="pn-opt">tick all that fit</span></p>
                <div class="pn-checks">
<?php foreach (Partnerships::WAYS as $k => $v): ?>
                  <label><input type="checkbox" name="ways[]" value="<?= $e($k) ?>"<?= in_array($k, $in['ways'], true) ? ' checked' : '' ?> /><span><?= $e($v) ?></span></label>
<?php endforeach; ?>
                </div>
              </div>
              <?= $field('message', 'What do you have in mind?', '<textarea id="pn-message" name="message" rows="7" minlength="' . Partnerships::MESSAGE_MIN . '" maxlength="' . Partnerships::MESSAGE_MAX . '" required aria-describedby="pn-message-h">' . $e($in['message']) . '</textarea>',
                    'What you would like to do, for whom, and roughly when. A budget or the help you can give, if you know it.') ?>
            </fieldset>
            <div class="pn-send">
              <button type="submit" class="pr-btn pr-btn--gold">Send enquiry</button>
              <p class="pn-hint">We use these details only to answer you and to plan the partnership. See our <a class="pr-link" href="/privacy-policy/">privacy policy</a>.</p>
            </div>
          </form>
<?php endif; ?>
        </div>
      </div>
    </div>
  </section>
</main>
<script src="<?= $e(av_asset('/assets/site/avshield.js')) ?>" defer></script>
<?php render_footer(); ?>
