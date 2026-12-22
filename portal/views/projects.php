<?php
/**
 * portal/views/projects.php — Projects: start one, add evidence and reports, tag the people
 * involved, and have members recognised in group photos (lib/WorkProjects.php,
 * lib/FaceMatch.php, ADR 0028). Drawn by portal/projects.js from portal/projects.php.
 */
declare(strict_types=1);
/* Every portal lists Projects (lib/PortalNav.php). Who may run them is
   WorkProjects::allowed; anyone else is told why and what opens them,
   rather than finding the section missing (ADR 0058). */
$prjMay = WorkProjects::allowed($u);
$prjDeclined = !$prjMay && class_exists('MemberVerification') && MemberVerification::isDeclined((int) ($u['id'] ?? 0));
?>
      <section class="pview avp-view avp-projects" id="view-projects" data-view="projects" hidden aria-labelledby="avpProjH">
        <div class="avp-view-head"><h1 class="avp-h1" id="avpProjH">Projects</h1></div>
        <p class="prj-intro">Start a project, keep its evidence and reports in one place, and tag the people who took part: it shows on their People profile. A project can sit under one of Afrovanguard's seven expressions, or stand on its own.</p>
<?php if (!$prjMay): ?>
        <section class="avp-card prj-locked" aria-labelledby="prjLockH">
          <div class="avp-card-head"><h2 id="prjLockH"><?= $prjDeclined ? 'Projects are for members' : 'Projects open once your membership is confirmed' ?></h2><?php if (!$prjDeclined): ?><span class="avp-chip avp-chip--gold">Waiting</span><?php endif; ?></div>
          <div class="avp-card-body">
<?php if ($prjDeclined): ?>
            <p class="avp-note">Projects are run by Afrovanguard members, volunteers and NextGen Vanguards. If you believe you should be one of them, tell the office and they will look again.</p>
<?php else: ?>
            <p class="avp-note">Projects are run by Afrovanguard members, volunteers and NextGen Vanguards. Somebody at the office confirms membership; once they have, you can start projects here and be tagged in other people's.</p>
            <p class="avp-note">Volunteering with a team, or a place in NextGen Vanguard, opens them too.</p>
<?php endif; ?>
            <p class="prj-locked-go"><a class="btn btn-outline btn-sm" href="#membership">See your membership</a></p>
          </div>
        </section>
      </section>
<?php return; endif; ?>
        <div id="prjApp" data-csrf="<?= e(av_csrf_token()) ?>" data-me="<?= (int) ($u['id'] ?? 0) ?>" data-models="/assets/vendor/face-api/model">
          <div class="prj-bar">
            <button class="btn btn-primary btn-sm" type="button" data-prj-new>Start a project</button>
          </div>

          <form class="avp-card prj-form" data-prj-create hidden aria-labelledby="prjNewH">
            <div class="pcard-head"><h2 id="prjNewH">Start a project</h2><button class="btn btn-ghost btn-sm" type="button" data-prj-cancel>Close</button></div>
            <div class="pcard-body">
              <fieldset class="prj-set"><legend>Type</legend>
                <div class="prj-types">
                  <label class="prj-type"><input type="radio" name="kind" value="solo" required /><span><strong>Solo</strong><small>I am doing it on my own.</small></span></label>
                  <label class="prj-type"><input type="radio" name="kind" value="collaborative" checked /><span><strong>Collaborative</strong><small>With a team, or partners from outside.</small></span></label>
                  <label class="prj-type"><input type="radio" name="kind" value="general" /><span><strong>General</strong><small>Afrovanguard's own work.</small></span></label>
                </div>
              </fieldset>
              <fieldset class="prj-set"><legend>The basics</legend>
                <label class="avp-fld"><span>Title</span><input type="text" name="title" required minlength="4" maxlength="120" autocomplete="off" placeholder="e.g. Saturday reading drive, Egbeda" /></label>
                <label class="avp-fld"><span>Expression</span><select name="parent_id" data-prj-parents><option value="0">Across Afrovanguard</option></select></label>
              </fieldset>
              <fieldset class="prj-set"><legend>What it is and when</legend>
                <label class="avp-fld"><span>Summary</span><textarea name="summary" rows="4" maxlength="2000" aria-describedby="prjSumHelp" placeholder="What it is, who it is for, and what it will change." data-prj-sum></textarea></label>
                <p class="pcard-note" id="prjSumHelp"><span data-prj-sum-n>0</span> characters. 60 or more, and one event, before you can ask for it to go on the public projects page.</p>
                <div class="prj-row prj-row-3">
                  <label class="avp-fld"><span>Starts</span><input type="date" name="starts_on" /></label>
                  <label class="avp-fld"><span>Ends <small>optional</small></span><input type="date" name="ends_on" /></label>
                  <label class="avp-fld"><span>Where <small>optional</small></span><input type="text" name="location" maxlength="120" autocomplete="off" placeholder="e.g. Ikeja, Lagos" /></label>
                </div>
              </fieldset>
              <p class="pcard-note">You will be its lead. Once it is started you can add the team, partners, events, evidence and reports.</p>
              <div class="prj-actions"><button class="btn btn-primary btn-sm" type="submit">Start project</button> <button class="btn btn-ghost btn-sm" type="button" data-prj-cancel>Cancel</button></div>
            </div>
          </form>

          <!-- Find a project (portal/projects.js): about seventy in one list was 8–10 screens.
               Search, a filter, and the first 20 with "Show more". -->
          <div class="prj-find" data-prj-find hidden>
            <label class="prj-find-q"><span class="prj-sr">Search projects</span><input type="search" data-prj-q placeholder="Search by name, programme or type" autocomplete="off" maxlength="80"></label>
            <label class="prj-find-s"><span class="prj-sr">Which projects</span><select data-prj-show>
              <option value="">All projects</option>
              <option value="mine">Mine</option>
              <option value="active">Under way</option>
              <option value="completed">Completed</option>
            </select></label>
            <p class="prj-find-n" data-prj-count role="status" aria-live="polite"></p>
          </div>
          <div class="prj-list" data-prj-list></div>
          <p class="prj-more-wrap"><button class="btn btn-outline btn-sm" type="button" data-prj-more hidden>Show more projects</button></p>
          <article class="prj-detail" data-prj-detail hidden></article>

          <section class="avp-card prj-faces" data-prj-faces aria-labelledby="prjFacesH">
            <div class="pcard-head"><h2 id="prjFacesH">Being recognised in group photos</h2></div>
            <div class="pcard-body">
              <p class="pcard-note" data-prj-faces-state></p>
              <div data-prj-faces-on hidden>
                <p class="prj-consent" data-prj-consent></p>
                <label class="avp-fld"><span>One to five photos of you, each showing only your face</span><input type="file" accept="image/jpeg,image/png,image/webp" multiple data-prj-selfies /></label>
                <p class="pcard-note">Your photos are read in this browser and are not uploaded. Only the template is sent.</p>
                <label class="prj-check"><input type="checkbox" data-prj-agree /> I agree to the words above.</label>
                <button class="btn btn-outline btn-sm" type="button" data-prj-enrol>Turn on recognition</button>
              </div>
              <button class="btn btn-ghost btn-sm" type="button" data-prj-withdraw hidden>Turn off and delete my template</button>
            </div>
          </section>
          <p class="avp-msg" data-prj-msg role="status" hidden></p>
        </div>
      </section>
