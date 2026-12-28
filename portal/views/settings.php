<?php
/**
 * portal/views/settings.php — Settings (ADR 0096).
 *
 * How the portal looks, which reminders are emailed, messages from
 * Afrovanguard, taking a break, the People profile and your data. These were
 * the second half of Membership, and the menu's "Settings" link opened
 * Membership; now Settings is a page of its own and Membership is about the
 * membership. The cards and their scripts moved unchanged, ids included.
 */
declare(strict_types=1);
?>
      <section class="pview avp-view avp-settings" id="view-settings" data-view="settings" hidden aria-labelledby="avpSetH">
        <div class="avp-view-head"><h1 class="avp-h1" id="avpSetH">Settings</h1></div>
        <div class="avp-stack">
          <!-- How the portal looks: the same switch as the phone's More sheet
               (portal/shell.js, window.avpSetTheme). -->
          <section class="avp-card" id="appearanceCard" aria-labelledby="avpLookH">
            <div class="pcard-head"><h2 id="avpLookH">Appearance and accessibility</h2></div>
            <div class="pcard-body">
              <p class="pcard-note">Light, dark, or follow your phone or computer. Text size, contrast, motion and reading aids are in the accessibility settings.</p>
              <div class="avm-segs avp-set-segs" role="radiogroup" aria-label="Appearance" data-mode="<?= e($ptheme) ?>"><span class="avm-thumb" aria-hidden="true"></span><?php foreach (['light' => 'Light', 'dark' => 'Dark', 'auto' => 'Auto'] as $mv => $ml): ?><button type="button" class="avm-seg" role="radio" data-mode="<?= $mv ?>" aria-checked="<?= $ptheme === $mv ? 'true' : 'false' ?>"><?= $ml ?></button><?php endforeach; ?></div>
              <p><button type="button" class="btn btn-outline btn-sm" data-a11y-open>Open accessibility settings</button></p>
            </div>
          </section>

<?php if (class_exists('MemberSetup')): $tNow = MemberSetup::state((int) $u['id'])['title']; ?>
          <!-- How we greet you in messages (ADR 0137): an optional title, used only in the season's
               greeting and gift reminders, never on the portal. portal/title-pref.js. -->
          <section class="avp-card" id="titleCard" data-csrf="<?= e(av_csrf_token()) ?>" aria-labelledby="avpTitH">
            <div class="pcard-head"><h2 id="avpTitH">How we greet you</h2></div>
            <div class="pcard-body">
              <p class="pcard-note">A title we put before your first name in some messages, like “Ms. Ada”. Optional.</p>
              <label class="avp-fld"><span>Title</span>
                <select name="title" data-tit-sel><option value="">No title</option><?php foreach (MemberSetup::TITLES as $k => $label): ?><option value="<?= e($k) ?>"<?= $tNow === $k ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></label>
              <p><button type="button" class="btn btn-outline btn-sm" data-tit-save>Save my title</button></p>
              <p class="avp-msg" data-tit-msg role="status" hidden></p>
            </div>
          </section>
          <script src="<?= e(av_asset('/portal/title-pref.js')) ?>" defer></script>
<?php endif; ?>

<?php if (class_exists('Nudges')): ?>
          <!-- Which reminders are emailed (lib/Nudges.php). The bell always rings;
               deadline reminders are always emailed. -->
          <section class="avp-card" id="reminderPrefs" data-csrf="<?= e(av_csrf_token()) ?>" aria-labelledby="avpRemH">
            <div class="pcard-head"><h2 id="avpRemH">Reminders</h2></div>
            <div class="pcard-body">
              <p class="pcard-note">Reminders always appear in your bell. Choose which are emailed as well.</p>
<?php foreach (Nudges::prefs((int) $u['id']) as $np): ?>
              <label class="avp-chk"><input type="checkbox" data-nudge="<?= e($np['key']) ?>"<?= $np['email'] ? ' checked' : '' ?><?= $np['locked'] ? ' disabled' : '' ?>> <?= e($np['label']) ?></label>
<?php endforeach; ?>
              <p class="avp-msg" data-nudge-msg role="status" hidden></p>
            </div>
          </section>
          <script src="/portal/reminder-prefs.js" defer></script>
<?php endif; ?>

<?php if (class_exists('Engage')):
    $ep = Engage::prefs((int) $u['id']);
    $epSms = EngageChannels::available('sms'); $epWa = EngageChannels::available('whatsapp'); $epPhone = $ep['phone'] !== '';
    $epCh = static fn(string $c): string => in_array($c, $ep['channels'], true) ? ' checked' : ''; ?>
          <!-- Messages from Afrovanguard (lib/Engage.php): the daily affirmation, the weekly
               digest and the welcome series — how they reach you, when, or a pause. -->
<?php if (class_exists('MemberBreak')):
    $brToday = class_exists('Engage') ? Engage::hqToday() : gmdate('Y-m-d');
    $br = MemberBreak::state((int) ($u['id'] ?? 0), $brToday); $brOn = $br['break']; ?>
          <section class="avp-card" id="breakCard" data-csrf="<?= e(av_csrf_token()) ?>" aria-labelledby="avpBrH">
            <div class="pcard-head"><h2 id="avpBrH">Taking a break</h2><?php if ($brOn): ?><span class="avp-chip avp-chip--gold">On a break</span><?php endif; ?></div>
            <div class="pcard-body">
<?php if ($brOn): ?>
              <p><?= $brOn['source'] === 'auto' ? 'We marked you as taking a break after a long quiet spell.' : 'You are taking a break' ?><?= $brOn['until_on'] !== '' ? ' until ' . e(date('j F Y', strtotime($brOn['until_on']))) : '' ?>. Your history is kept, and meetings held while you are away do not count against you.</p>
              <p class="pcard-note">Ready to come back? Start with one small step:</p>
              <ul class="avp-steps"><?php foreach ($br['steps'] as $st): ?><li><a href="<?= e($st['url']) ?>"><?= e($st['label']) ?></a></li><?php endforeach; ?></ul>
              <button type="button" class="pbtn pbtn-gold" data-br-end>End my break</button>
<?php else: ?>
              <p class="pcard-note">Life gets busy. Take a break and nothing is lost: your history stays, meeting invitations pause, and missed meetings do not count against your commitment. Tasks already given to you stay yours. After 90 days with no activity we mark a break for you, after a reminder at 75.</p>
              <label class="avp-fld">Until (optional) <input type="date" name="br_until" min="<?= e(date('Y-m-d', strtotime($brToday . ' +1 day'))) ?>" max="<?= e($br['max_until']) ?>"></label>
              <label class="avp-fld">A note for the team (optional) <input type="text" name="br_note" maxlength="300"></label>
              <button type="button" class="pbtn" data-br-take>Take a break</button>
<?php endif; ?>
              <p class="avp-msg" data-br-msg role="status" hidden></p>
            </div>
          </section>
          <script src="<?= e(av_asset('/portal/break.js')) ?>" defer></script>
<?php endif; ?>
          <section class="avp-card" id="engagePrefs" data-csrf="<?= e(av_csrf_token()) ?>" aria-labelledby="avpEngH">
            <div class="pcard-head"><h2 id="avpEngH">Messages from Afrovanguard</h2></div>
            <div class="pcard-body">
              <p class="pcard-note">Everything below also appears in your portal. Choose what is sent to you as well, and how.</p>
              <fieldset class="avp-fs">
                <legend>What to send me</legend>
                <label class="avp-chk"><input type="checkbox" name="affirm"<?= $ep['affirm'] ? ' checked' : '' ?>> Today’s affirmation, each morning</label>
                <label class="avp-fld avp-fld--inline">At <input type="time" name="affirm_at" value="<?= e($ep['affirm_at']) ?>" step="300" aria-describedby="epTz"> <span id="epTz" class="pcard-note">your time (<?= e($ep['tz']) ?>)</span></label>
                <label class="avp-chk"><input type="checkbox" name="digest"<?= $ep['digest'] ? ' checked' : '' ?>> The weekly digest, on Monday morning</label>
                <label class="avp-chk"><input type="checkbox" name="onboarding"<?= $ep['onboarding'] ? ' checked' : '' ?>> Welcome messages in my first two weeks</label>
              </fieldset>
              <fieldset class="avp-fs">
                <legend>How to reach me</legend>
                <label class="avp-chk"><input type="checkbox" name="channel" value="email"<?= $epCh('email') ?>> Email</label>
                <label class="avp-chk"><input type="checkbox" name="channel" value="sms"<?= $epCh('sms') ?><?= !$epSms || !$epPhone ? ' disabled' : '' ?>> SMS</label>
                <label class="avp-chk"><input type="checkbox" name="channel" value="whatsapp"<?= $epCh('whatsapp') ?><?= !$epWa || !$epPhone ? ' disabled' : '' ?>> WhatsApp</label>
<?php if ((!$epSms && !$epWa)): ?>                <p class="pcard-note">SMS and WhatsApp are not available yet.</p>
<?php elseif (!$epPhone): ?>                <p class="pcard-note">To get SMS or WhatsApp, add your phone number: ask an admin in Requests above.</p>
<?php endif; ?>
              </fieldset>
              <label class="avp-fld">Pause everything until <input type="date" name="paused_until" value="<?= e($ep['paused_until']) ?>" min="<?= e(Engage::hqToday()) ?>" aria-describedby="epPauseH"></label>
              <p class="pcard-note" id="epPauseH">Taking a break? Nothing is sent until the day after this. Clear the date to resume.</p>
              <button type="button" class="pbtn pbtn-gold" data-ep-save>Save message settings</button>
              <p class="avp-msg" data-ep-msg role="status" hidden></p>
            </div>
          </section>
          <script src="<?= e(av_asset('/portal/engage-prefs.js')) ?>" defer></script>
<?php endif; ?>

          <!-- Your People profile (portal/people-listing.php, lib/PersonRecord.php): whether you are on the
               public People page, and whether your tasks, projects and journey show on your profile. -->
          <section class="avp-card" id="pplCard" data-csrf="<?= e(av_csrf_token()) ?>" aria-labelledby="avpPplH" hidden>
            <div class="pcard-head"><h2 id="avpPplH">Your People profile</h2></div>
            <div class="pcard-body">
              <p class="pcard-note" data-ppl-state></p>
              <p data-ppl-listing><button class="btn btn-outline btn-sm" type="button" data-ppl-act="on">Show me on the People page</button>
                <button class="btn btn-ghost btn-sm" type="button" data-ppl-act="off">Take me off the People page</button></p>
              <div class="pcard-note" data-ppl-seo hidden>
                <p data-ppl-seo-state></p>
                <ul data-ppl-seo-list></ul>
              </div>
              <p class="pcard-note" data-ppl-held hidden></p>
              <form data-ppl-details>
                <label class="avp-fld"><span>Profession <strong class="ppl-imp">Important</strong></span><input type="text" name="profession" maxlength="120" autocomplete="organization-title" placeholder="e.g. Civil engineer, nurse, lawyer, student of economics" aria-describedby="pplProfH" /></label>
                <p class="pcard-note" id="pplProfH">What you do for a living. It shows under your name on your profile, and people find you by it.</p>
                <label class="avp-fld"><span>Tagline (a short line under your name)</span><input type="text" name="tagline" maxlength="160" autocomplete="off" /></label>
                <label class="avp-fld"><span>Where you are (optional)</span><input type="text" name="location" maxlength="120" autocomplete="off" placeholder="e.g. Ikeja, Lagos" /></label>
                <fieldset class="avp-fld"><legend>Photo on your profile</legend>
                  <label><input type="radio" name="photo" value="keep" checked /> Keep it as it is</label>
                  <label data-ppl-cardphoto><input type="radio" name="photo" value="card" /> Use the photo on my member card</label>
                  <label><input type="radio" name="photo" value="none" /> No photo (your initials show instead)</label>
                </fieldset>
                <p class="pcard-note">Your name and post are set by the Studio. Ask them if either is wrong.</p>
                <button class="btn btn-outline btn-sm" type="submit">Save my details</button>
              </form>
              <form data-ppl-bio>
                <label class="avp-fld"><span>Your bio</span><textarea name="bio" rows="5" maxlength="<?= Bio::MAX ?>" aria-describedby="pplBioH" data-bio></textarea></label>
                <p class="pcard-note" id="pplBioH">A few lines about you, shown on your profile. Leave it empty and your profile shows a sentence about your post instead.</p>
                <div data-ppl-ai hidden>
                  <label class="avp-fld"><span>Anything the draft should mention? (optional)</span><input type="text" name="notes" maxlength="600" autocomplete="off" placeholder="What you do, what you care about, what you studied…" /></label>
                  <p class="pcard-note">The draft uses your post, how long you have been with us, your record if it shows, and what you type here. It only fills the box: nothing shows on your profile until you save.</p>
                  <button class="btn btn-outline btn-sm" type="button" data-ppl-draft>Draft my bio with AI</button>
                </div>
                <button class="btn btn-outline btn-sm" type="submit">Save my bio</button>
              </form>
              <div data-ppl-activity hidden>
                <p class="pcard-note">Your profile fills itself in from your work here: member since, tasks completed, projects executed (led, collaborative and solo), certificates, and your journey. It shows counts, never task or goal names.</p>
                <p><button class="btn btn-outline btn-sm" type="button" data-ppl-act="activity_hide">Hide my activity</button>
                  <button class="btn btn-outline btn-sm" type="button" data-ppl-act="activity_show">Show my activity</button>
                  <a class="btn btn-ghost btn-sm" data-ppl-view href="/people/">View my profile</a></p>
                <form data-ppl-soc>
                  <p class="pcard-note">Your links show on your profile, as icons under your name and in "Get in touch". Leave a box empty to remove it.</p>
<?php foreach (AV_TEAM_SOCIALS as $sk => $sn): ?>
                  <label class="avp-fld"><span><?= e($sn) ?></span><input type="text" inputmode="url" spellcheck="false" name="<?= e($sk) ?>" maxlength="300" placeholder="<?= e(in_array($sk, AV_TEAM_OPEN_LINKS, true) ? 'https://…' : 'https://' . AV_TEAM_SOCIAL_HOSTS[$sk][0] . '/…') ?>" autocomplete="off" /></label>
<?php endforeach; ?>
                  <label class="avp-fld"><span>Public email (optional)</span><input type="email" name="email" maxlength="190" autocomplete="off" /></label>
                  <button class="btn btn-outline btn-sm" type="submit">Save my links</button>
                </form>
              </div>
              <p><button class="btn btn-ghost btn-sm" type="button" data-ppl-act="remove">Remove my profile</button></p>
              <p class="avp-msg" data-ppl-msg role="status" hidden></p>
            </div>
          </section>
          <script src="<?= e(av_asset('/portal/people-profile.js')) ?>" defer></script>
          <script src="<?= e(av_asset('/assets/site/bio-count.js')) ?>" defer></script>

<?php if (class_exists('PrivacyRequests')): ?>
          <!-- Your data (audit L6, lib/PrivacyRequests.php): a copy at any time; a correction or erasure is a request we answer within 30 days. -->
          <section class="avp-card" id="privacyCard" data-csrf="<?= e(av_csrf_token()) ?>" aria-labelledby="avpPrivH">
            <div class="pcard-head"><h2 id="avpPrivH">Your data</h2></div>
            <div class="pcard-body">
              <p class="pcard-note">Download everything we hold about you, at any time. Passwords and security codes are never included.</p>
              <p><a class="btn btn-outline btn-sm" href="/portal/privacy.php?download=1" download>Download my data</a></p>
              <form data-priv-kind="correct">
                <label class="avp-fld"><span>Something wrong? Say what, and what it should be.</span><textarea rows="2" maxlength="2000" minlength="10" required></textarea></label>
                <button class="btn btn-outline btn-sm" type="submit">Ask for a correction</button>
              </form>
              <form data-priv-kind="erase">
                <p class="pcard-note">You can ask us to erase your account. We answer within 30 days. Money records stay, without your name, because the law requires them.</p>
                <button class="btn btn-ghost btn-sm" type="submit">Ask to erase my account</button>
              </form>
              <ul data-priv-list hidden></ul>
              <p class="avp-msg" data-priv-msg role="status" hidden></p>
            </div>
          </section>
          <script src="/portal/privacy.js" defer></script>
<?php endif; ?>

        </div>
      </section>
