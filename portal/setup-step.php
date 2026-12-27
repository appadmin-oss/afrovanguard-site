<?php
/**
 * portal/setup-step.php — "Tell us about you": the step every account completes before
 * the portal opens (lib/MemberOnboarding.php, ADRs 0030 and 0079). Included by
 * portal/index.php, which stops after it.
 *
 * Four short parts, one on screen at a time, for an Afrovanguard member: about you,
 * your time and skills, your goal, how you will serve. A learner sees the first part
 * only. Prefilled from what we already know. Everything is sent once, at the end, and
 * the server checks it all before saving; a refusal opens the part to fix.
 *
 * @var array $u  the signed-in account
 */
declare(strict_types=1);
/* Only ever included by portal/index.php: opened directly, it is not a page. */
if (!isset($u) || !is_array($u)) { http_response_code(404); exit; }
require_once AV_ROOT . '/lib/people.php';
$uid = (int) $u['id'];
$org = LmsAuth::isOrgMember($u);
$st = MemberSetup::state($uid);
$team = ProfileAdmin::ownRow(Database::pdo(), (string) ($u['email'] ?? '')) ?? [];
$prof = $st['profession'] !== '' ? $st['profession'] : (string) ($team['profession'] ?? '');
$pre = [
    'profession' => MemberSetup::isProfession($prof) ? $prof : '',
    'location'   => $st['location'] !== '' ? $st['location'] : (string) ($team['location'] ?? ''),
    'about'      => $st['about'] !== '' ? $st['about'] : (string) ($team['bio'] ?? ''),
    'phone'      => $st['phone'],
];
$bday = Birthdays::of($uid);
if ($org) {
    $det = MemberDetails::of($uid);
    $hasGoal = Aspirations::mine($uid) !== [];
    $mine = MemberPicks::forMember($uid);
    $roles = [];
    foreach (MemberPicks::roleChoices() as $r) $roles[$r['section_label']][] = $r;
    $projects = MemberPicks::projectChoices();
}
/* Finished the older profile, short of the essentials: ask for those only (ADR 0107). */
$only = $st['profile_done'] && !$st['complete'];
$parts = $only ? [1 => MemberOnboarding::PARTS[1]] : ($org ? MemberOnboarding::PARTS : [1 => MemberOnboarding::PARTS[1], 2 => MemberOnboarding::PARTS[2]]);
[$firstName, $lastName] = MemberSetup::nameParts($uid, (string) $u['name']);
$first = $firstName !== '' ? $firstName : 'there';
$dob = $st['dob'] !== '' ? array_map('intval', explode('-', $st['dob'])) : [0, $bday ? (int) substr($bday['birthday'], 0, 2) : 0, $bday ? (int) substr($bday['birthday'], 3, 2) : 0];
$nowY = (int) date('Y');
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
  <form class="avp-setup-card" id="avpSetup" data-csrf="<?= e(av_csrf_token()) ?>" data-parts="<?= count($parts) ?>"<?= $only ? ' data-only' : '' ?> novalidate>
    <p class="avp-setup-step" id="avpSetupStep" aria-live="polite">Part <span data-part-n>1</span> of <?= count($parts) ?>: <span data-part-name><?= e($parts[1]) ?></span></p>
<?php if (count($parts) > 1): ?>
    <ol class="avp-setup-dots" aria-hidden="true"><?php foreach ($parts as $n => $name): ?><li data-dot="<?= $n ?>"<?= $n === 1 ? ' class="is-on"' : '' ?>></li><?php endforeach; ?></ol>
<?php endif; ?>

    <fieldset class="avp-part" data-part="1">
<?php if ($only): ?>
      <legend><h1>Welcome back, <?= e($first) ?>. A few details are missing.</h1></legend>
      <p class="avp-setup-lead">We now keep these for every member, so we can reach you and look after you at our activities. It takes a minute, and none of it is ever public.</p>
<?php else: ?>
      <legend><h1>Welcome, <?= e($first) ?>. Tell us who you are.</h1></legend>
      <p class="avp-setup-lead">So we can reach you and look after you at our activities. None of it is ever public.</p>
<?php endif; ?>
      <label class="avp-fld avp-fld--title"><span>Title <small>(optional: only for greeting you in messages)</small></span>
        <select name="title"><option value="">No title</option><?php foreach (MemberSetup::TITLES as $k => $label): ?><option value="<?= e($k) ?>"<?= ($st['title'] ?? '') === $k ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></label>
      <div class="avp-fld-row">
        <label class="avp-fld"><span>First name</span>
          <input name="first_name" required maxlength="<?= MemberSetup::NAME_MAX ?>" autocomplete="given-name" value="<?= e($firstName) ?>" /></label>
        <label class="avp-fld"><span>Last name</span>
          <input name="last_name" required maxlength="<?= MemberSetup::NAME_MAX ?>" autocomplete="family-name" value="<?= e($lastName) ?>" /></label>
      </div>
      <fieldset class="avp-sub avp-gender">
        <legend>Gender</legend>
<?php foreach (MemberSetup::GENDERS as $k => $label): ?>
        <label class="gr-chip"><input type="radio" name="gender" value="<?= e($k) ?>" required<?= $st['gender'] === $k ? ' checked' : '' ?>> <?= e($label) ?></label>
<?php endforeach; ?>
      </fieldset>
      <fieldset class="avp-sub avp-dob">
        <legend>Date of birth</legend>
<?php if ($bday && $st['dob'] === ''): ?>
        <p class="avp-setup-hint" id="avpDobHint">Your birthday is recorded as <?= e(Birthdays::label(['birthday' => $bday['birthday'], 'year' => 0])) ?>. Add the year you were born. If the day is wrong, the office corrects it.</p>
        <input type="hidden" name="dob_month" value="<?= (int) $dob[1] ?>" /><input type="hidden" name="dob_day" value="<?= (int) $dob[2] ?>" />
<?php else: ?>
        <p class="avp-setup-hint" id="avpDobHint">Only the office sees it. We celebrate you on the day.</p>
        <div class="avp-fld-row avp-fld-row--3">
          <label class="avp-fld"><span>Day</span>
            <select name="dob_day" required aria-describedby="avpDobHint"><option value="">Day</option><?php for ($d = 1; $d <= 31; $d++): ?><option value="<?= $d ?>"<?= $dob[2] === $d ? ' selected' : '' ?>><?= $d ?></option><?php endfor; ?></select></label>
          <label class="avp-fld"><span>Month</span>
            <select name="dob_month" required aria-describedby="avpDobHint"><option value="">Month</option><?php for ($m = 1; $m <= 12; $m++): ?><option value="<?= $m ?>"<?= $dob[1] === $m ? ' selected' : '' ?>><?= date('F', mktime(0, 0, 0, $m, 1, 2024)) ?></option><?php endfor; ?></select></label>
<?php endif; ?>
<?php if (!($bday && $st['dob'] === '')): ?>
          <label class="avp-fld"><span>Year</span>
<?php else: ?>
        <div class="avp-fld-row avp-fld-row--3">
          <label class="avp-fld"><span>Year you were born</span>
<?php endif; ?>
            <select name="dob_year" required aria-describedby="avpDobHint"><option value="">Year</option><?php for ($y = $nowY - MemberSetup::AGE[0]; $y >= $nowY - MemberSetup::AGE[1]; $y--): ?><option value="<?= $y ?>"<?= $dob[0] === $y ? ' selected' : '' ?>><?= $y ?></option><?php endfor; ?></select></label>
        </div>
      </fieldset>
      <label class="avp-fld"><span>Phone number (WhatsApp)</span>
        <input name="phone" type="tel" required maxlength="24" autocomplete="tel" inputmode="tel" value="<?= e($pre['phone']) ?>" placeholder="e.g. 0803 123 4567" /></label>
      <fieldset class="avp-sub avp-ec">
        <legend>Emergency contact</legend>
        <p class="avp-setup-hint">Someone we can call if something happens to you at one of our activities.</p>
        <label class="avp-fld"><span>Their full name</span>
          <input name="ec_name" required maxlength="120" autocomplete="off" value="<?= e($st['ec_name']) ?>" /></label>
        <div class="avp-fld-row">
          <label class="avp-fld"><span>How they are related to you</span>
            <select name="ec_relation" required><option value="">Choose</option><?php foreach (MemberSetup::RELATIONS as $r): ?><option<?= $st['ec_relation'] === $r ? ' selected' : '' ?>><?= e($r) ?></option><?php endforeach; ?></select></label>
          <label class="avp-fld"><span>Their phone number</span>
            <input name="ec_phone" type="tel" required maxlength="24" autocomplete="off" inputmode="tel" value="<?= e($st['ec_phone']) ?>" /></label>
        </div>
      </fieldset>
    </fieldset>

<?php if (!$only): ?>
    <fieldset class="avp-part" data-part="2" hidden>
      <legend><h2>About you</h2></legend>
      <p class="avp-setup-lead">It helps us match you to the right work, people and opportunities. It stays private: your public People page is a separate choice.</p>
      <label class="avp-fld"><span>What you do</span>
        <select name="profession" required>
          <option value="">Choose the closest one</option>
<?php foreach (MemberSetup::PROFESSIONS as $p): ?>
          <option<?= $p === $pre['profession'] ? ' selected' : '' ?>><?= e($p) ?></option>
<?php endforeach; ?>
        </select></label>
      <label class="avp-fld"><span>Where you are</span>
        <input name="location" required maxlength="120" autocomplete="address-level2" value="<?= e($pre['location']) ?>" placeholder="e.g. Ikeja, Lagos" /></label>
      <label class="avp-fld"><span>A few lines about you</span>
        <textarea name="about" required rows="4" maxlength="<?= Bio::MAX ?>" data-bio placeholder="What you do, what you care about, what you hope to give and gain here."><?= e($pre['about']) ?></textarea></label>
    </fieldset>
<?php endif; ?>

<?php if ($org && !$only): ?>
    <fieldset class="avp-part" data-part="3" hidden>
      <legend><h2>Your time and skills</h2></legend>
      <p class="avp-setup-lead">So we offer you work you can do, when you can do it. You can skip this part and fill it in later under My growth.</p>
      <fieldset class="avp-sub"><legend>Skills you could be asked for (up to <?= MemberDetails::SKILLS_MAX ?>)</legend>
        <div class="gr-chips" data-max="<?= MemberDetails::SKILLS_MAX ?>">
<?php foreach (MemberDetails::SKILLS as $k => $label): ?>
          <label class="gr-chip"><input type="checkbox" name="skills" value="<?= e($k) ?>"<?= in_array($k, $det['skills'], true) ? ' checked' : '' ?>> <?= e($label) ?></label>
<?php endforeach; ?>
        </div></fieldset>
      <fieldset class="avp-sub"><legend>What interests you (up to <?= MemberDetails::INTERESTS_MAX ?>)</legend>
        <div class="gr-chips" data-max="<?= MemberDetails::INTERESTS_MAX ?>">
<?php foreach (Aspirations::CATEGORIES as $k => $label): ?>
          <label class="gr-chip"><input type="checkbox" name="interests" value="<?= e($k) ?>"<?= in_array($k, $det['interests'], true) ? ' checked' : '' ?>> <?= e($label) ?></label>
<?php endforeach; ?>
        </div></fieldset>
      <fieldset class="avp-sub"><legend>Days you can usually give time</legend>
        <div class="gr-chips">
<?php foreach (['mon' => 'Mon', 'tue' => 'Tue', 'wed' => 'Wed', 'thu' => 'Thu', 'fri' => 'Fri', 'sat' => 'Sat', 'sun' => 'Sun'] as $k => $label): ?>
          <label class="gr-chip"><input type="checkbox" name="days" value="<?= $k ?>"<?= in_array($k, $det['days'], true) ? ' checked' : '' ?>> <?= $label ?></label>
<?php endforeach; ?>
        </div></fieldset>
      <label class="avp-fld"><span>Hours a week</span>
        <select name="hours"><option value="">Choose</option><?php foreach (MemberDetails::HOURS as $k => $label): ?><option value="<?= e($k) ?>"<?= $det['hours'] === $k ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></label>
      <label class="avp-fld"><span>In person or online</span>
        <select name="mode"><option value="">Choose</option><?php foreach (MemberDetails::MODES as $k => $label): ?><option value="<?= e($k) ?>"<?= $det['mode'] === $k ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></label>
      <label class="avp-fld"><span>Your education (optional)</span>
        <input name="education" maxlength="<?= MemberDetails::TEXT_MAX ?>" value="<?= e($det['education']) ?>" placeholder="e.g. BSc Microbiology, UNILAG" /></label>
      <label class="avp-chk"><input type="checkbox" name="consent"<?= $det['consented'] ? ' checked' : '' ?>> <?= e(MemberDetails::CONSENT_TEXT) ?></label>
    </fieldset>

    <fieldset class="avp-part" data-part="4" hidden>
      <legend><h2>Your goal for this year</h2></legend>
<?php if ($hasGoal): ?>
      <p class="avp-setup-lead">You have set your goals already. You will find them, with their steps, under My growth.</p>
<?php else: ?>
      <p class="avp-setup-lead">One thing you want to reach. We will break it into small dated steps, point you to free courses and people who can help, and remind you on the day of each step.</p>
      <label class="avp-fld"><span>Kind of goal</span>
        <select name="goal_category"><option value="">Choose</option><?php foreach (Aspirations::CATEGORIES as $k => $label): ?><option value="<?= e($k) ?>"><?= e($label) ?></option><?php endforeach; ?></select></label>
      <label class="avp-fld"><span>Your goal, in your own words</span>
        <textarea name="goal_text" rows="3" maxlength="<?= Aspirations::TEXT_MAX ?>" placeholder="e.g. Learn web design and build my first site by June"></textarea></label>
      <label class="avp-chk"><input type="checkbox" name="goal_share"> Let my mentors and circle lead see it, so they can help</label>
<?php endif; ?>
    </fieldset>

    <fieldset class="avp-part" data-part="5" hidden>
      <legend><h2>How you will serve</h2></legend>
      <p class="avp-setup-lead">Choose a role and the project you will volunteer for. Staff confirm both, and you hear back in your bell.</p>
<?php if ($mine['role'] && $mine['role']['status'] === 'confirmed'): ?>
      <p class="avp-setup-lead">Your role: <strong><?= e($mine['role']['title']) ?></strong> (confirmed).</p>
<?php else: ?>
      <label class="avp-fld"><span>The role you would like</span>
        <select name="role" required>
          <option value="">Choose a role</option>
<?php foreach ($roles as $section => $list): ?>
          <optgroup label="<?= e($section) ?>">
<?php foreach ($list as $r): ?>
            <option value="<?= e($r['key']) ?>"<?= ($mine['role']['role_key'] ?? '') === $r['key'] ? ' selected' : '' ?>><?= e($r['title']) ?>: <?= e($r['duties']) ?></option>
<?php endforeach; ?>
          </optgroup>
<?php endforeach; ?>
        </select></label>
<?php endif; ?>
<?php if ($mine['project']): ?>
      <p class="avp-setup-lead">This session (<?= e($mine['session']['label']) ?>) you volunteer for <strong><?= e($mine['project']['project_name']) ?></strong>.</p>
<?php elseif ($projects): ?>
      <label class="avp-fld"><span>Your project for <?= e($mine['session']['label']) ?></span>
        <select name="project" required>
          <option value="">Choose a project</option>
<?php foreach ($projects as $p): ?>
          <option value="<?= (int) $p['id'] ?>"><?= e($p['name']) ?><?= $p['blurb'] !== '' ? ': ' . e(mb_strimwidth($p['blurb'], 0, 70, '…')) : '' ?></option>
<?php endforeach; ?>
        </select>
        <small>You stay with it until the session ends, so the team can count on you.</small></label>
<?php endif; ?>
      <details class="avp-idea"><summary>Have an idea for a new project? (optional)</summary>
        <label class="avp-fld"><span>Its name</span><input name="idea_title" maxlength="<?= MemberPicks::IDEA_TITLE[1] ?>" /></label>
        <label class="avp-fld"><span>What it would do, and for whom</span><textarea name="idea_summary" rows="3" maxlength="<?= MemberPicks::IDEA_SUMMARY[1] ?>"></textarea></label>
      </details>
    </fieldset>
<?php endif; ?>

    <div class="avp-setup-done" data-done hidden tabindex="-1">
      <h2>You are all set</h2>
      <p class="avp-setup-lead">Here are the first steps towards your goal. You will find them under My growth, and we will remind you on the day.</p>
      <ol class="avp-steps" data-steps></ol>
      <button class="btn btn-primary" type="button" data-open>Open my portal</button>
    </div>

    <p class="avp-msg" id="avpSetupMsg" role="alert" hidden></p>
    <div class="avp-setup-nav" data-nav>
      <button class="btn btn-ghost" type="button" data-back hidden>Back</button>
<?php if ($org && !$only): ?>
      <button class="btn btn-ghost" type="button" data-skip hidden>Skip this part</button>
<?php endif; ?>
      <button class="btn btn-primary" type="submit" data-next><?= count($parts) > 1 ? 'Continue' : 'Save my details and continue' ?></button>
    </div>
    <p class="avp-setup-out"><button type="button" class="btn btn-ghost btn-sm" id="avpSetupOut">Sign out</button></p>
  </form>
</main>
<script src="<?= e(av_asset('/assets/site/bio-count.js')) ?>" defer></script>
<script src="<?= e(av_asset('/portal/setup-step.js')) ?>" defer></script>
<?php render_footer(); ?>
