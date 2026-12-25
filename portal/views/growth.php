<?php
/**
 * portal/views/growth.php — My growth: the member's own goals for the year, the
 * roles they hold, and the details that help match them to work (ADR 0060).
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
              <details class="gr-idea"><summary>Propose a project idea</summary>
                <form class="gr-form" data-gr-idea novalidate>
                  <label class="gr-wide">Its name <input name="title" maxlength="120" required></label>
                  <label class="gr-wide">What it would do, and for whom <textarea name="summary" rows="3" maxlength="1000" required></textarea></label>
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
        </div>
      </section>
