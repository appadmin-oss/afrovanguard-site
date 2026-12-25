<?php
/**
 * portal/views/growth.php — My growth: the member's own goals for the year, the
 * roles they hold, and the details that help match them to work (ADR 0060).
 *
 * My special days (ADR 0126): anniversaries, graduations and other dates, each shared
 * with the people near the member only when they tick it. Hook: #grDays (portal/occasions.js).
 *
 * Goals are private unless the member shares one with their mentors and circle
 * lead; staff only ever see counts. Hook: #growthApp (portal/growth.js).
 */
declare(strict_types=1);
?>
      <section class="pview avp-view avp-growth" id="view-growth" data-view="growth" hidden aria-labelledby="avpGrowH">
        <div class="avp-view-head"><h1 class="avp-h1" id="avpGrowH">My growth</h1></div>
        <p class="avp-req-intro">What you want to become this year, in your own words, and what helps us match you to roles, projects and mentors. Your goals are yours: nobody else reads them unless you share one with your mentors and circle lead.</p>
        <div class="avp-stack" id="growthApp" data-csrf="<?= e(av_csrf_token()) ?>">

          <section class="avp-card" aria-labelledby="grGoalsH">
            <div class="pcard-head"><h2 id="grGoalsH">My goals for <span data-gr-year></span></h2></div>
            <div class="pcard-body">
              <div data-gr-goals aria-live="polite"><p class="pcard-note">Loading…</p></div>
              <form class="gr-form" data-gr-add novalidate>
                <h3 class="gr-h3">Add a goal</h3>
                <label class="gr-wide">What do you want to achieve?
                  <textarea name="text" rows="2" maxlength="600" required placeholder="e.g. Finish my diploma in accounting"></textarea></label>
                <label>Kind of goal <select name="category" data-gr-cats></select></label>
                <label>Who can read it
                  <select name="share"><option value="private">Only me</option><option value="mentor">Me, my mentors and my circle lead</option></select></label>
                <p class="gr-wide"><button type="submit" class="btn btn-primary">Add goal</button></p>
              </form>
            </div>
          </section>

          <section class="avp-card" aria-labelledby="grRolesH">
            <div class="pcard-head"><h2 id="grRolesH">My roles</h2></div>
            <div class="pcard-body"><div data-gr-roles aria-live="polite"></div></div>
          </section>

          <section class="avp-card" aria-labelledby="grServeH">
            <div class="pcard-head"><h2 id="grServeH">How I serve</h2></div>
            <div class="pcard-body">
              <p class="pcard-note">Ask for a role and choose your project for this session. Staff confirm, and you hear back in your bell. Your project stays the same until the session ends.</p>
              <div data-gr-picks aria-live="polite"></div>
              <details class="gr-idea"><summary>Share an idea</summary>
                <form class="gr-form" data-gr-idea novalidate>
                  <label class="gr-wide">It is <select name="kind">
<?php foreach (MemberPicks::IDEA_KINDS as $k => $label): ?>                    <option value="<?= e($k) ?>"><?= e($label) ?></option>
<?php endforeach; ?>                  </select></label>
                  <label class="gr-wide">Its name <input name="title" maxlength="120" required></label>
                  <label class="gr-wide">What it would change, and for whom <textarea name="summary" rows="3" maxlength="1000" required></textarea></label>
                  <p class="gr-wide"><button type="submit" class="btn btn-primary btn-sm">Send my idea</button></p>
                </form>
              </details>
              <p class="pcard-note" data-gr-pickmsg role="status" hidden></p>
            </div>
          </section>

          <section class="avp-card" aria-labelledby="grMeH">
            <div class="pcard-head"><h2 id="grMeH">About me</h2></div>
            <div class="pcard-body">
              <p class="pcard-note" data-gr-complete></p>
              <form class="gr-form" data-gr-details novalidate>
                <label class="gr-wide">My vision <span class="pcard-note">What exactly must change about your life this year?</span>
                  <textarea name="vision" rows="3" maxlength="600" placeholder="The person you are becoming, and what will be different by December"></textarea></label>
                <label class="gr-wide">Education <input name="education" maxlength="300" placeholder="e.g. BSc Microbiology, University of Ibadan, 2024" /></label>
                <label class="gr-wide">Qualifications and certifications <input name="qualifications" maxlength="300" placeholder="e.g. ICAN (2023), Google Project Management Certificate" /></label>
                <fieldset class="gr-wide"><legend>Days you can usually give time</legend><div class="gr-chips" data-gr-days></div></fieldset>
                <label>Hours a week <select name="hours" data-gr-hours></select></label>
                <label>In person or online <select name="mode" data-gr-modes></select></label>
                <label class="gr-wide">What you have done before <textarea name="history" rows="3" maxlength="600" placeholder="Volunteering, jobs, clubs, things you have led"></textarea></label>
                <fieldset class="gr-wide"><legend>Skills you could be asked for <span class="pcard-note" data-gr-skillmax></span></legend><div class="gr-chips" data-gr-skills></div></fieldset>
                <fieldset class="gr-wide"><legend>What interests you</legend><div class="gr-chips" data-gr-interests></div></fieldset>
                <fieldset class="gr-wide" id="grPotential"><legend>Discover my potential: what others would say you are good at <span class="pcard-note">(up to 5)</span></legend><div class="gr-chips" data-gr-strengths></div></fieldset>
                <fieldset class="gr-wide"><legend>What I want to develop this year <span class="pcard-note">(up to 3)</span></legend><div class="gr-chips" data-gr-develop></div></fieldset>
                <details class="gr-wide gr-biz" data-gr-biz><summary>My business <span class="pcard-note">(if you run one)</span></summary>
                  <div class="gr-form gr-form--inner">
                    <label>Its name <input name="business_name" maxlength="120" /></label>
                    <label>Sector <select name="business_sector" data-gr-sector></select></label>
                    <label class="gr-wide">What it does <input name="business_about" maxlength="300" placeholder="What you sell or do, and where" /></label>
                    <label class="gr-check gr-wide"><input type="checkbox" name="business_listed" /> List it in the members’ business directory, so other members can patronise it</label>
                  </div>
                </details>
                <label>Who sees your birthday <select name="birthday_show" data-gr-bday></select></label>
                <div class="gr-wide gr-consent" data-gr-consent>
                  <p class="pcard-note" data-gr-consent-text></p>
                  <label class="gr-check"><input type="checkbox" name="consent" /> I agree to Afrovanguard keeping these details</label>
                </div>
                <p class="gr-wide"><button type="submit" class="btn btn-primary">Save details</button> <button type="button" class="btn btn-outline" data-gr-clear>Clear my details</button></p>
              </form>
              <p class="pcard-note" data-gr-msg role="status" hidden></p>
            </div>
          </section>
<?php
/* My special days (lib/MemberOccasions.php, ADR 0126): shared only when the member ticks it. */
$grUid = (int) ($u['id'] ?? 0);
$grDays = []; $grBdayShared = false;
try { if ($grUid > 0 && class_exists('MemberOccasions')) { $grDays = MemberOccasions::forMember($grUid); $grBdayShared = BirthdayGifts::shares($grUid); } } catch (Throwable $e) {}
$grMonths = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
?>
          <section class="avp-card" id="grDays" aria-labelledby="grDaysH" data-csrf="<?= e(av_csrf_token()) ?>">
            <div class="pcard-head"><h2 id="grDaysH">My special days</h2></div>
            <div class="pcard-body">
              <p class="pcard-note">On a day you share, your circle, mentors and centre can send you a wish. Anniversaries and graduations can also take gifts into your wallet. Nobody else learns the date.</p>
              <label class="gr-check od-bday"><input type="checkbox" data-od-bday<?= $grBdayShared ? ' checked' : '' ?>> Let my circle, mentors and centre celebrate my birthday with me</label>
<?php if ($grDays): ?>
              <ul class="od-list">
<?php foreach ($grDays as $o): ?>
                <li>
                  <span class="od-what"><b><?= e($o['title'] !== '' ? $o['title'] : $o['label']) ?></b> <span class="pcard-note"><?= (int) $o['day'] ?> <?= e($grMonths[$o['month'] - 1]) ?><?= $o['year'] > 0 ? ' ' . (int) $o['year'] : '' ?><?= $o['title'] !== '' ? ' · ' . e($o['label']) : '' ?></span></span>
                  <label class="gr-check"><input type="checkbox" data-od-share="<?= e((string) json_encode(['id' => $o['id'], 'kind' => $o['kind'], 'title' => $o['title'], 'day' => $o['day'], 'month' => $o['month'], 'year' => $o['year']])) ?>"<?= $o['shared'] ? ' checked' : '' ?>> Shared</label>
                  <button type="button" class="btn btn-outline btn-sm" data-od-remove="<?= (int) $o['id'] ?>" aria-label="Remove <?= e($o['title'] !== '' ? $o['title'] : $o['label']) ?>">Remove</button>
                </li>
<?php endforeach; ?>
              </ul>
<?php endif; ?>
<?php if (count($grDays) < MemberOccasions::MAX): ?>
              <details class="gr-biz"<?= $grDays ? '' : ' open' ?>><summary>Add a special day</summary>
                <form class="gr-form gr-form--inner" novalidate>
                  <label>What it is <select name="kind" required>
<?php foreach (MemberOccasions::KINDS as $k => [$label]): ?>                    <option value="<?= e($k) ?>"><?= e($label) ?></option>
<?php endforeach; ?>                  </select></label>
                  <label>Its name <span class="pcard-note">(optional)</span> <input name="title" maxlength="<?= MemberOccasions::TITLE_MAX ?>" placeholder="e.g. Ada Foods opened" /></label>
                  <label>Day <input name="day" type="number" min="1" max="31" required inputmode="numeric" /></label>
                  <label>Month <select name="month" required>
<?php foreach ($grMonths as $i => $m): ?>                    <option value="<?= $i + 1 ?>"><?= e($m) ?></option>
<?php endforeach; ?>                  </select></label>
                  <label>Year <span class="pcard-note">(optional)</span> <input name="year" type="number" min="1900" max="<?= (int) gmdate('Y') + 1 ?>" inputmode="numeric" /></label>
                  <label class="gr-check gr-wide"><input type="checkbox" name="shared" /> Let my circle, mentors and centre celebrate it with me</label>
                  <p class="gr-wide"><button type="submit" class="btn btn-primary">Add this day</button></p>
                </form>
              </details>
<?php endif; ?>
              <p class="pcard-note" data-od-msg role="status" hidden></p>
            </div>
          </section>
          <script src="<?= e(av_asset('/portal/occasions.js')) ?>" defer></script>
        </div>
      </section>
