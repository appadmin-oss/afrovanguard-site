<?php
/**
 * portal/views/projects.php — Projects: start one, add evidence and reports, tag the people
 * involved, and have members recognised in group photos (lib/WorkProjects.php,
 * lib/FaceMatch.php, ADR 0028). Drawn by portal/projects.js from portal/projects.php.
 */
declare(strict_types=1);
?>
      <section class="pview avp-view avp-projects" id="view-projects" data-view="projects" hidden aria-labelledby="avpProjH">
        <div class="avp-view-head"><h1 class="avp-h1" id="avpProjH">Projects</h1></div>
        <p class="prj-intro">Start a project, keep its evidence and reports in one place, and tag the people who took part: it shows on their People profile. A project can sit under one of Afrovanguard's own projects, or stand on its own.</p>
        <div id="prjApp" data-csrf="<?= e(av_csrf_token()) ?>" data-me="<?= (int) ($u['id'] ?? 0) ?>" data-models="/assets/vendor/face-api/model">
          <div class="prj-bar">
            <button class="btn btn-primary btn-sm" type="button" data-prj-new>Start a project</button>
          </div>

          <form class="avp-card prj-form" data-prj-create hidden>
            <div class="pcard-head"><h2>Start a project</h2></div>
            <div class="pcard-body">
              <label class="avp-fld"><span>Title</span><input name="title" required minlength="4" maxlength="120" autocomplete="off" /></label>
              <label class="avp-fld"><span>Type of project</span><select name="kind" required>
                <option value="solo">Solo: I am doing it on my own</option>
                <option value="collaborative" selected>Collaborative: with a team, or partners from outside</option>
                <option value="general">General: Afrovanguard's own work</option>
              </select></label>
              <label class="avp-fld"><span>Under which Afrovanguard project? (optional)</span><select name="parent_id" data-prj-parents><option value="0">None: it stands on its own</option></select></label>
              <label class="avp-fld"><span>What it is about</span><textarea name="summary" rows="4" maxlength="2000"></textarea></label>
              <div class="prj-row">
                <label class="avp-fld"><span>Starts</span><input type="date" name="starts_on" /></label>
                <label class="avp-fld"><span>Ends (optional)</span><input type="date" name="ends_on" /></label>
              </div>
              <label class="avp-fld"><span>Where (optional)</span><input name="location" maxlength="120" autocomplete="off" /></label>
              <p class="pcard-note">You will be its lead. You can tag the others once it is started.</p>
              <button class="btn btn-primary btn-sm" type="submit">Start project</button>
              <button class="btn btn-ghost btn-sm" type="button" data-prj-cancel>Cancel</button>
            </div>
          </form>

          <div class="prj-list" data-prj-list aria-live="polite"></div>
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
