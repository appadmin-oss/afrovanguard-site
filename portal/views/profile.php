<?php
/**
 * portal/views/profile.php — Your profile (ADR 0146): the member's own details, edited in one
 * form. A change of name, place or "About you" is read by the AI before it is saved
 * (lib/ProfileReview.php); numbers and list choices are saved at once. The date of birth is
 * shown, not edited: the office corrects it. Hook: #profileForm (portal/profile.js).
 */
declare(strict_types=1);
$pfS = MemberSetup::state((int) $u['id']);
$pfWait = class_exists('ProfileReview') ? ProfileReview::pending((int) $u['id']) : null;
$pfLabel = ['first_name' => 'first name', 'last_name' => 'last name', 'gender' => 'gender', 'phone' => 'phone', 'profession' => 'profession', 'location' => 'place',
            'about' => 'about you', 'ec_name' => 'emergency contact', 'ec_relation' => 'emergency contact', 'ec_phone' => 'emergency contact'];
?>
      <section class="pview avp-view avp-profile" id="view-profile" data-view="profile" hidden aria-labelledby="avpProfH">
        <div class="avp-view-head"><h1 class="avp-h1" id="avpProfH">Your profile</h1></div>
        <p class="avp-req-intro">Your details, as Afrovanguard has them. A new name, place or "About you" is checked before it is saved.</p>
        <form class="avp-stack pf-form" id="profileForm" data-csrf="<?= e(av_csrf_token()) ?>" novalidate>
          <p class="pf-wait" data-pf-wait role="status"<?= $pfWait ? '' : ' hidden' ?>><?php if ($pfWait): ?>Your change to <?= e(implode(', ', array_unique(array_map(static fn($k) => $pfLabel[$k] ?? $k, $pfWait['changed'])))) ?> is waiting for <?= $pfWait['waits_for'] === 'office' ? 'the office' : 'a check' ?>. The details below are the ones saved now.<?php endif; ?></p>

          <section class="avp-card" aria-labelledby="pfYouH">
            <div class="pcard-head"><h2 id="pfYouH">About you</h2></div>
            <div class="pcard-body pf-grid">
              <label class="avp-fld"><span>First name</span><input name="first_name" autocomplete="given-name" maxlength="<?= MemberSetup::NAME_MAX ?>" value="<?= e($pfS['first_name']) ?>" required></label>
              <label class="avp-fld"><span>Last name</span><input name="last_name" autocomplete="family-name" maxlength="<?= MemberSetup::NAME_MAX ?>" value="<?= e($pfS['last_name']) ?>" required></label>
              <label class="avp-fld"><span>Gender</span><select name="gender"><?php foreach (MemberSetup::GENDERS as $k => $l): ?><option value="<?= e($k) ?>"<?= $pfS['gender'] === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
              <div class="avp-fld"><span>Date of birth</span><p class="pf-fixed"><?= e($pfS['dob'] !== '' ? date('j F Y', strtotime($pfS['dob'])) : 'Not given') ?> <small>The office corrects this.</small></p></div>
              <label class="avp-fld"><span>Profession</span><select name="profession"><?php if (!MemberSetup::isProfession($pfS['profession'])): ?><option value="" selected>Choose one</option><?php endif; foreach (MemberSetup::PROFESSIONS as $pr): ?><option<?= $pfS['profession'] === $pr ? ' selected' : '' ?>><?= e($pr) ?></option><?php endforeach; ?></select></label>
              <label class="avp-fld"><span>Where you live</span><input name="location" autocomplete="address-level2" maxlength="120" value="<?= e($pfS['location']) ?>" placeholder="Town or city, state"></label>
              <label class="avp-fld pf-wide"><span>About you</span><textarea name="about" rows="4" maxlength="<?= Bio::MAX ?>"><?= e($pfS['about']) ?></textarea><small class="pf-hint">Other members read this. No phone numbers or emails.</small></label>
            </div>
          </section>

          <section class="avp-card" aria-labelledby="pfReachH">
            <div class="pcard-head"><h2 id="pfReachH">Phone and emergency contact</h2></div>
            <div class="pcard-body pf-grid">
              <label class="avp-fld"><span>Your phone (WhatsApp)</span><input name="phone" type="tel" autocomplete="tel" inputmode="tel" value="<?= e($pfS['phone']) ?>"></label>
              <div class="avp-fld"><span>Email</span><p class="pf-fixed"><?= e((string) $u['email']) ?></p></div>
              <label class="avp-fld"><span>Emergency contact's name</span><input name="ec_name" maxlength="120" value="<?= e($pfS['ec_name']) ?>"></label>
              <label class="avp-fld"><span>How they are related to you</span><select name="ec_relation"><?php foreach (MemberSetup::RELATIONS as $rl): ?><option<?= $pfS['ec_relation'] === $rl ? ' selected' : '' ?>><?= e($rl) ?></option><?php endforeach; ?></select></label>
              <label class="avp-fld"><span>Their phone</span><input name="ec_phone" type="tel" inputmode="tel" value="<?= e($pfS['ec_phone']) ?>"></label>
              <p class="pcard-note pf-wide">Only the office sees your phone numbers and your emergency contact.</p>
            </div>
          </section>

          <div class="pf-actions">
            <button type="submit" class="btn btn-primary" data-pf-save>Save my profile</button>
            <p class="avp-msg" data-pf-msg role="status" aria-live="polite" hidden></p>
          </div>
        </form>
      </section>
