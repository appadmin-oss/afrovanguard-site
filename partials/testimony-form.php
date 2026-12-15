<?php
/**
 * partials/testimony-form.php — the "Write a testimony" form (ADR 0039), for Afrovanguard
 * (target org) or one person on the People page (target person). It posts to
 * testimonials/submit.php through assets/site/testimonials.js; every rule is in
 * lib/Testimonials.php. Hidden until the script runs: it needs it to send.
 *
 * Spam protection here: data-shield (assets/site/avshield.js adds av_ms and, when the site
 * has a key, Cloudflare Turnstile), and a honeypot field "company" that people never see.
 */
declare(strict_types=1);

function av_testimony_form(string $target, int $teamId, string $about, string $idp = 'tm'): string
{
    $e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $person = $target === 'person';
    $rel = '';
    foreach (Testimonials::RELATIONS as $k => $v) $rel .= '<option value="' . $e($k) . '">' . $e($v) . '</option>';
    $stars = '';
    for ($i = 5; $i >= 1; $i--) {
        $stars .= '<input type="radio" id="' . $idp . '-r' . $i . '" name="rating" value="' . $i . '" /><label for="' . $idp . '-r' . $i . '" title="' . $i . ' of 5"><span class="av-sr">' . $i . ' of 5</span></label>';
    }
    ob_start(); ?>
<form class="tm-form" data-tm-form data-shield method="post" action="/testimonials/submit.php" enctype="multipart/form-data" novalidate hidden>
  <input type="hidden" name="target" value="<?= $e($person ? 'person' : 'org') ?>" />
  <input type="hidden" name="team_id" value="<?= (int) $teamId ?>" />
  <div class="tm-hp" aria-hidden="true"><label for="<?= $idp ?>-co">Company</label><input id="<?= $idp ?>-co" name="company" type="text" tabindex="-1" autocomplete="off" /></div>
  <div class="tm-field">
    <label for="<?= $idp ?>-body">Your testimony <span class="tm-req">required</span></label>
    <textarea id="<?= $idp ?>-body" name="body" rows="5" minlength="<?= Testimonials::BODY_MIN ?>" maxlength="<?= Testimonials::BODY_MAX ?>" required
      placeholder="<?= $e($person ? 'What did ' . $about . ' do, and what difference did it make to you?' : 'What did Afrovanguard do, and what difference did it make to you?') ?>"></textarea>
    <p class="tm-hint"><span data-tm-count>0</span> of <?= number_format(Testimonials::BODY_MAX) ?> characters. No links.</p>
  </div>
  <fieldset class="tm-rate">
    <legend>Your rating <span class="tm-opt">optional</span></legend>
    <div class="tm-stars"><?= $stars ?></div>
  </fieldset>
  <div class="tm-row">
    <div class="tm-field"><label for="<?= $idp ?>-name">Your name <span class="tm-req">required</span></label>
      <input id="<?= $idp ?>-name" name="name" type="text" maxlength="<?= Testimonials::NAME_MAX ?>" autocomplete="name" required /></div>
    <div class="tm-field"><label for="<?= $idp ?>-email">Your email <span class="tm-req">required</span></label>
      <input id="<?= $idp ?>-email" name="email" type="email" maxlength="191" autocomplete="email" required /></div>
  </div>
  <div class="tm-row">
    <div class="tm-field"><label for="<?= $idp ?>-rel">How you know <?= $e($person ? $about : 'us') ?></label>
      <select id="<?= $idp ?>-rel" name="relation"><?= $rel ?></select></div>
    <div class="tm-field"><label for="<?= $idp ?>-line">About you, in a few words <span class="tm-opt">optional</span></label>
      <input id="<?= $idp ?>-line" name="line" type="text" maxlength="<?= Testimonials::LINE_MAX ?>" placeholder="Parent, NGV 2025" /></div>
  </div>
  <div class="tm-field"><label for="<?= $idp ?>-photo">A picture <span class="tm-opt">optional</span></label>
    <input id="<?= $idp ?>-photo" name="photo" type="file" accept="image/jpeg,image/png,image/webp" />
    <p class="tm-hint">JPEG, PNG or WebP, up to 6 MB. Only a picture you took, and nobody under 18 in it without their parent’s say-so.</p></div>
  <label class="tm-consent"><input type="checkbox" name="consent" value="1" required /> <span>Afrovanguard may publish this on <?= $e($person ? $about . '’s profile and on our website' : 'our website') ?>, with my first name and the first letter of my last name.</span></label>
  <p class="tm-note">Your email is never shown. Every testimony is read before it goes up, by our AI and, when it is unsure, by a person.</p>
  <p class="tm-msg" data-tm-msg role="status" aria-live="polite" hidden></p>
  <button class="tm-btn" type="submit">Send testimony</button>
</form>
<?php return (string) ob_get_clean();
}

/** Testimony cards as list items, the same markup assets/site/testimonials.js builds. Words as text only. */
function av_testimony_cards(array $items): string
{
    $e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $out = '';
    foreach ($items as $t) {
        $ini = implode('', array_map(static fn($p) => mb_strtoupper(mb_substr($p, 0, 1)), array_slice(preg_split('/\s+/u', trim((string) $t['name'])) ?: [], 0, 2)));
        $paras = implode('', array_map(static fn($p) => '<p>' . $e($p) . '</p>', preg_split('/\n{2,}/', trim((string) $t['body'])) ?: []));
        $photo = (string) ($t['photo'] ?? '');
        $photoOk = preg_match('~^(https://[^\s"<>]+|/[A-Za-z0-9._\~%/-]+)$~', $photo) && !str_starts_with($photo, '//');
        $r = (int) ($t['rating'] ?? 0);
        $out .= '<li id="t-' . (int) $t['id'] . '"><article class="tm-card' . (mb_strlen((string) $t['body']) < 120 ? ' tm-card--short' : '') . '">'
            . ($photoOk ? '<img class="tm-card-img" src="' . $e($photo) . '" alt="Picture shared by ' . $e((string) $t['name']) . '" loading="lazy" decoding="async" />' : '')
            . '<div class="tm-card-in">'
            . (!empty($t['about']['name']) ? '<p class="tm-about">About <a href="' . $e((string) $t['about']['url']) . '">' . $e((string) $t['about']['name']) . '</a></p>' : '')
            . ($r > 0 ? '<span class="tm-stars-show" role="img" aria-label="' . $r . ' out of 5 stars">' . str_repeat('★', $r) . ($r < 5 ? '<span class="tm-off">' . str_repeat('★', 5 - $r) . '</span>' : '') . '</span>' : '')
            . '<blockquote class="tm-quote">' . $paras . '</blockquote>'
            . '<p class="tm-who"><span class="tm-ini" aria-hidden="true">' . $e($ini) . '</span><span><b>' . $e((string) $t['name']) . '</b>'
            . $e((string) (($t['line'] ?? '') !== '' ? $t['line'] : ($t['relation'] ?? ''))) . '</span></p>'
            . '</div></article></li>' . "\n";
    }
    return $out;
}
