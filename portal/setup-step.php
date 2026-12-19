<?php
/**
 * portal/setup-step.php — "Tell us about you": the step every account completes before
 * the portal opens (lib/MemberSetup.php, ADR 0030). Included by portal/index.php, which
 * stops after it. Prefilled from what we already know: the account's profile, then their
 * People profile when they have one.
 *
 * @var array $u  the signed-in account
 */
declare(strict_types=1);
/* Only ever included by portal/index.php: opened directly, it is not a page. */
if (!isset($u) || !is_array($u)) { http_response_code(404); exit; }
require_once AV_ROOT . '/lib/people.php';
$st = MemberSetup::state((int) $u['id']);
$team = ProfileAdmin::ownRow(Database::pdo(), (string) ($u['email'] ?? '')) ?? [];
$pre = [
    'profession' => $st['profession'] !== '' ? $st['profession'] : (string) ($team['profession'] ?? ''),
    'location'   => $st['location'] !== '' ? $st['location'] : (string) ($team['location'] ?? ''),
    'about'      => $st['about'] !== '' ? $st['about'] : (string) ($team['bio'] ?? ''),
    'phone'      => $st['phone'],
];
$first = explode(' ', trim((string) $u['name']))[0] ?: 'there';
render_head([
    'title' => 'Tell us about you — Afrovanguard',
    'desc' => 'Complete your member profile.',
    'canonical' => rtrim(SITE_URL, '/') . '/portal/',
    'robots' => 'noindex, nofollow',
    'body_class' => 'portal-app avp avp-setup',
    'css' => ['/assets/site/av-tokens.css', '/portal/avp.css'],
    'chrome' => 'app',
]);
?>
<main class="avp-setup-main" id="main-content" tabindex="-1">
  <form class="avp-setup-card" id="avpSetup" data-csrf="<?= e(av_csrf_token()) ?>" novalidate>
    <p class="avp-setup-step">One step before your portal</p>
    <h1>Welcome, <?= e($first) ?>. Tell us about you.</h1>
    <p class="avp-setup-lead">Everyone at Afrovanguard has a profile. It helps us match you to the right work, people and opportunities. It stays private: your public People page is a separate choice.</p>
    <label class="avp-fld"><span>Your profession <strong class="ppl-imp">Important</strong></span>
      <input name="profession" required maxlength="120" autocomplete="organization-title" value="<?= e($pre['profession']) ?>" placeholder="e.g. Civil engineer, nurse, lawyer, student of economics" /></label>
    <label class="avp-fld"><span>Where you are</span>
      <input name="location" required maxlength="120" autocomplete="address-level2" value="<?= e($pre['location']) ?>" placeholder="e.g. Ikeja, Lagos" /></label>
    <label class="avp-fld"><span>A few lines about you</span>
      <textarea name="about" required rows="5" maxlength="<?= Bio::MAX ?>" data-bio placeholder="What you do, what you care about, what you hope to give and gain here."><?= e($pre['about']) ?></textarea></label>
    <label class="avp-fld"><span>Phone (optional)</span>
      <input name="phone" type="tel" maxlength="24" autocomplete="tel" value="<?= e($pre['phone']) ?>" /></label>
    <p class="avp-msg" id="avpSetupMsg" role="alert" hidden></p>
    <button class="btn btn-primary" type="submit">Save my profile and continue</button>
    <p class="avp-setup-out"><button type="button" class="btn btn-ghost btn-sm" id="avpSetupOut">Sign out</button></p>
  </form>
</main>
<script src="<?= e(av_asset('/assets/site/bio-count.js')) ?>" defer></script>
<script>
(function () {
  var f = document.getElementById('avpSetup'), msg = document.getElementById('avpSetupMsg');
  document.getElementById('avpSetupOut').addEventListener('click', function () {
    fetch('/academy/api.php?action=logout', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: '{}' })
      .finally(function () { location.href = '/'; });
  });
  f.addEventListener('submit', function (e) {
    e.preventDefault();
    var b = f.querySelector('button'); b.disabled = true; msg.hidden = true;
    var body = { profession: f.elements.profession.value, location: f.elements.location.value, about: f.elements.about.value, phone: f.elements.phone.value };
    fetch('/portal/profile-setup.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': f.getAttribute('data-csrf') }, body: JSON.stringify(body) })
      .then(function (r) { return r.json(); })
      .then(function (d) { if (d.ok && d.complete) { location.reload(); return; } msg.textContent = d.error || 'Not saved.'; msg.hidden = false; b.disabled = false; })
      .catch(function () { msg.textContent = 'Not saved: network error. Try again.'; msg.hidden = false; b.disabled = false; });
  });
})();
</script>
<?php render_footer(); ?>
