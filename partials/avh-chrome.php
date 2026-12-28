<?php
/**
 * partials/avh-chrome.php — the Home page's nav, drawer and footer, shared.
 *
 * PAGES.md "Shared across pages": every marketing page uses the Home nav
 * (mega menu ≥ 1180px, drawer below) and footer, reused from the row-4 markup
 * instead of re-written. This file is that markup, verbatim from index.html;
 * styles in assets/site/avh.css, behaviour in assets/site/avh.js.
 *
 *   PHP pages:    require partials/avh-chrome.php; avh_nav(); … avh_footer();
 *   Static pages: tools/build-avh-chrome.php splices the same markup between
 *                 <!-- avh:nav --> … <!-- /avh:nav --> and
 *                 <!-- avh:foot --> … <!-- /avh:foot -->.
 *
 * index.html keeps its own copy (it is the drop-in); this file must match it:
 * tests/avhchrome.test.php fails on drift.
 */
declare(strict_types=1);
if (!class_exists('A11y', false)) require_once __DIR__ . '/../lib/A11y.php';
if (!class_exists('SiteSearch', false)) require_once __DIR__ . '/../lib/SiteSearch.php';
if (!class_exists('SiteLanguages', false)) require_once __DIR__ . '/../lib/SiteLanguages.php';

/**
 * Nav + backdrop + drawer. $current is the path of the page being drawn: its
 * links are marked aria-current="page" (avh_mark_current). '' marks nothing —
 * the shared markup the static pages and index.html are checked against.
 */
function avh_nav(string $current = ''): void
{
    /* The nav's language, search and accessibility controls need their styles: a page whose head left
       them out gets them here, so the nav never shows browser-default buttons. */
    if (empty($GLOBALS['avh_building']) && class_exists('A11y')) echo A11y::head(); // head() runs once per page
    ob_start();
?>
<header class="avh-head">
<nav class="avh-nav" aria-label="Main" data-avh-nav>
  <div class="avh-nav-in avh-pad">
    <a class="avh-brand" href="/" data-avh-close><img src="/assets/site/av-seal-96.png" alt="" width="40" height="40"><span class="notranslate">Afrovanguard</span></a>
    <div class="avh-wide">
        <button type="button" class="avh-navbtn" data-avh-menu="about" aria-expanded="false" aria-controls="avh-mega-about">About<svg viewBox="0 0 10 10" aria-hidden="true"><path d="M2 3.5 5 6.5 8 3.5" fill="none" stroke="currentColor" stroke-width="1.3"/></svg></button>
        <button type="button" class="avh-navbtn" data-avh-menu="academy" aria-expanded="false" aria-controls="avh-mega-academy">Academy<svg viewBox="0 0 10 10" aria-hidden="true"><path d="M2 3.5 5 6.5 8 3.5" fill="none" stroke="currentColor" stroke-width="1.3"/></svg></button>
        <button type="button" class="avh-navbtn" data-avh-menu="projects" aria-expanded="false" aria-controls="avh-mega-projects">Expressions<svg viewBox="0 0 10 10" aria-hidden="true"><path d="M2 3.5 5 6.5 8 3.5" fill="none" stroke="currentColor" stroke-width="1.3"/></svg></button>
        <button type="button" class="avh-navbtn" data-avh-menu="involved" aria-expanded="false" aria-controls="avh-mega-involved">Get involved<svg viewBox="0 0 10 10" aria-hidden="true"><path d="M2 3.5 5 6.5 8 3.5" fill="none" stroke="currentColor" stroke-width="1.3"/></svg></button>
        <button type="button" class="avh-navbtn" data-avh-menu="diary" aria-expanded="false" aria-controls="avh-mega-diary">Diary<svg viewBox="0 0 10 10" aria-hidden="true"><path d="M2 3.5 5 6.5 8 3.5" fill="none" stroke="currentColor" stroke-width="1.3"/></svg></button>
      <?= SiteSearch::trigger('icon') ?><?= SiteLanguages::trigger() ?>
      <a class="avh-signin" href="/login" data-avh-close data-avh-guest data-avh-login>Sign in</a><a class="avh-signin avh-member" href="/portal/" data-avh-close>My portal</a>
      <div class="avh-acct" data-avh-acct>
        <button type="button" class="avh-acct-btn" data-avh-acct-btn data-avh-close aria-expanded="false" aria-controls="avh-acct-menu"><span class="avh-av" data-avh-me-initial aria-hidden="true">M</span><span class="avh-acct-t"><b data-avh-me-name>Member</b><small aria-hidden="true">Your account</small></span><span class="av-sr">, your account</span><svg viewBox="0 0 10 10" aria-hidden="true"><path d="M1.5 3.5 5 7l3.5-3.5" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg></button>
        <div class="avh-acct-menu" id="avh-acct-menu" data-avh-acct-menu hidden>
          <div class="avh-acct-head"><span class="avh-av avh-av--lg" data-avh-me-initial aria-hidden="true">M</span><span class="avh-acct-id"><span class="avh-acct-name" data-avh-me-name>Member</span><span class="avh-acct-email" data-avh-me-email hidden></span></span></div>
          <a class="avh-acct-cta" href="/portal/">Your portal<span aria-hidden="true">→</span></a>
          <div class="avh-acct-links"><a href="/academy/">Academy</a><a href="/diary/">The Diary</a><a href="/community/">Community</a></div>
          <button type="button" class="avh-acct-out" data-avh-logout>Sign out</button>
        </div>
      </div>
      <div class="avh-ctas">
        <a class="avh-join" href="https://cacentre.afrovanguard.org.ng/volunteer" data-avh-close data-avh-guest>Join the Movement</a>
        <a class="avh-donate" href="/donate.html" data-avh-close>Donate</a>
      </div>
    </div>
    <div class="avh-narrow">
      <?= SiteSearch::trigger('icon') ?><?= SiteLanguages::trigger() ?>
      <a class="avh-join" href="https://cacentre.afrovanguard.org.ng/volunteer" data-avh-guest>Join the Movement</a><a class="avh-join avh-member" href="/portal/">My portal</a>
      <a class="avh-acct-mini" href="/portal/" aria-label="Your portal"><span class="avh-av" data-avh-me-initial aria-hidden="true">M</span></a>
      <button type="button" class="avh-burger" data-avh-burger aria-label="Open menu" aria-expanded="false" aria-controls="avh-drawer"><span></span><span></span><span></span></button>
    </div>
  </div>
  <div class="avh-mega" id="avh-mega-about" data-avh-panel="about" hidden>
    <div class="avh-mega-in avh-pad">
      <div class="avh-mega-intro"><div>About</div><p>One million incorruptible leaders by 2040: the vision, values and creed behind everything we build.</p><a href="/ethos/">Read the ethos <span aria-hidden="true">→</span></a></div>
      <div class="avh-mega-col"><div>Who we are</div><a href="/about.html">About us</a><a href="/how-it-works">How it works</a><a href="/philosophy/">Afrovanguardism</a><a href="/ethos/">Our ethos</a><a href="/ethos/#leadership">Leadership &amp; model</a><a href="/anthem/">Anthem &amp; creed</a></div>
      <div class="avh-mega-col"><div>People &amp; contact</div><a href="/people/">Our people</a><a href="/people/organogram/">Organogram</a><a href="/reports/">Reports</a><a href="/events/">Events</a><a href="/contact.html">Contact us</a></div>
      <a class="avh-feat" href="/ethos/"><img src="/Images/alimosho.jpg" alt="An Alimosho community celebration of Nigeria at 60" loading="lazy"><span>Our mission</span><b>One million incorruptible leaders by 2040</b></a>
    </div>
  </div>
  <div class="avh-mega" id="avh-mega-academy" data-avh-panel="academy" hidden>
    <div class="avh-mega-in avh-pad">
      <div class="avh-mega-intro"><div>Academy</div><p>Where Vanguards are made, through structured leadership formation, practical training and doctrine.</p><a href="/academy/">All programmes <span aria-hidden="true">→</span></a></div>
      <div class="avh-mega-col"><div>Learn</div><a href="/academy/">All programmes</a><a href="/academy/ngv/">NextGen Vanguard</a><a href="/academy/dns/">D'Vanguard National Summit</a><a href="/IQ/">IQ: quizzes &amp; games</a><a href="/verify/">Verify a document</a></div>
      <div class="avh-mega-col"><div>Members</div><a href="/academy/#membership">Become a member</a><a href="/login">Create an account</a><a href="/portal/">Member portal</a><a href="/academy/teach/">Teach with us</a></div>
      <a class="avh-feat" href="/academy/ngv/"><img class="avh-feat-poster" src="/assets/site/ngv/ngv-flyer.png" alt="NextGen Vanguard: learn and earn in six months" loading="lazy"><span>Flagship programme</span><b>NextGen Vanguard: learn, earn &amp; lead</b></a>
    </div>
  </div>
  <div class="avh-mega" id="avh-mega-projects" data-avh-panel="projects" hidden>
    <div class="avh-mega-in avh-pad">
      <div class="avh-mega-intro"><div>Expressions</div><p>Seven expressions of Afrovanguard: technology, creative, leadership and enterprise work across Lagos and beyond.</p><a href="/expressions/">See all expressions <span aria-hidden="true">→</span></a></div>
      <div class="avh-mega-col"><div>Our expressions</div><a href="/projects/sts/">Street-To-Stardom</a><a class="avh-child" href="/projects/sts/lcasp/">LCASP 2027</a><a href="/projects/techhome/">Techome</a><a href="/projects/mediapro/">MediaPro</a><a href="/projects/bec/">Business Executive Club</a><a href="/projects/career-hub/">Career Hub</a><a href="/projects/kap/">Kingdom Advancement Project</a><a href="/projects/africa-gates/">Africa GATES</a><a href="https://next.afrovanguard.org.ng/" target="_blank" rel="noopener">Next Generation Genius<span class="avh-ext" aria-hidden="true"> ↗</span><span class="av-sr"> (opens in a new tab)</span></a></div>
      <div class="avh-mega-col"><div>Record &amp; partners</div><a href="/expressions/">All expressions</a><a href="/projects/records/">Every project</a><a href="/projects/across/">Across Afrovanguard</a><a href="/projects/partners/">Our record, for partners</a><a href="/partner/">Partner with us</a><a href="/gallery/">Gallery</a></div>
      <a class="avh-feat" href="https://next.afrovanguard.org.ng/" target="_blank" rel="noopener"><img src="/assets/ngg/p04.jpeg" alt="Next Generation Genius" loading="lazy"><span>A Street-To-Stardom programme</span><b>Next Generation Genius</b></a>
    </div>
  </div>
  <div class="avh-mega" id="avh-mega-involved" data-avh-panel="involved" hidden>
    <div class="avh-mega-in avh-pad">
      <div class="avh-mega-intro"><div>Get involved</div><p>Every live appeal says what it is for, how far along it is and what a given amount pays for.</p><a href="/donate.html">See live appeals <span aria-hidden="true">→</span></a></div>
      <div class="avh-mega-col"><div>Give</div><a href="/give/">Live appeals</a><a href="/donate.html">Donate</a><a href="/academy/#membership">Become a member</a></div>
      <div class="avh-mega-col"><div>Give your time &amp; grow</div><a href="/coi/start/">Join a Circle of Influence</a><a href="https://cacentre.afrovanguard.org.ng/volunteer" target="_blank" rel="noopener">Volunteer<span class="avh-ext" aria-hidden="true"> ↗</span><span class="av-sr"> (opens in a new tab)</span></a><a href="/coi/become-a-mentor/">Become a mentor</a><a href="/partner/">Partner with us</a><a href="/franchise">Franchise a CACENTRE</a><a href="https://cacentre.afrovanguard.org.ng" target="_blank" rel="noopener">Visit CACENTRE<span class="avh-ext" aria-hidden="true"> ↗</span><span class="av-sr"> (opens in a new tab)</span></a></div>
      <a class="avh-feat" href="/give/"><img src="/Images/storm2.jpg" alt="Students and volunteers at a School Storm outreach in a Lagos secondary school" loading="lazy"><span>Stand with us</span><b>See exactly what we need</b></a>
    </div>
  </div>
  <div class="avh-mega" id="avh-mega-diary" data-avh-panel="diary" hidden>
    <div class="avh-mega-in avh-pad">
      <div class="avh-mega-intro"><div>Diary</div><p>Field notes and methodology, published as we build the movement.</p><a href="/diary/">Read the Diary <span aria-hidden="true">→</span></a></div>
      <div class="avh-mega-col"><div>Browse</div><a href="/diary/">All entries</a><a href="/diary/?q=Technology">Technology</a><a href="/diary/?q=Creative">Creative</a><a href="/diary/?q=Leadership">Leadership</a></div>
      <div class="avh-mega-col"><div>Follow the Diary</div><a href="/diary/#subscribe">Subscribe by email</a><a href="https://afrovanguard.org.ng/diary/feed.xml">RSS feed</a></div>
      <a class="avh-feat" href="/diary/"><img src="/Images/bootcamp1.png" alt="Children at an Afrovanguard community programme in Alimosho" loading="lazy"><span>The Afrovanguard Diary</span><b>Field notes from a youth movement</b></a>
    </div>
  </div>
</nav>
</header>

<div class="avh-backdrop" data-avh-backdrop hidden></div>
<div class="avh-drawer" id="avh-drawer" role="dialog" aria-modal="true" aria-label="Menu" data-avh-drawer hidden>
  <div class="avh-drawer-top"><a class="avh-brand avh-drawer-brand" href="/"><img src="/assets/site/av-seal-96.png" alt="" width="32" height="32"><span class="notranslate">Afrovanguard</span></a><span class="avh-drawer-tools"><?= SiteSearch::trigger('icon') ?><?= SiteLanguages::trigger() ?><button type="button" class="avh-x" data-avh-drawer-close aria-label="Close menu"><span></span><span></span></button></span></div>
  <nav class="avh-drawer-body" aria-label="Site menu">
      <div class="avh-drawer-me"><span class="avh-av avh-av--lg" data-avh-me-initial aria-hidden="true">M</span><span class="avh-acct-id"><span class="avh-acct-name" data-avh-me-name>Member</span><span class="avh-acct-email" data-avh-me-email hidden></span></span><a class="avh-drawer-portal" href="/portal/">Your portal<span aria-hidden="true">→</span></a></div>
      <div class="avh-acc">
        <button type="button" data-avh-acc aria-expanded="false" aria-controls="avh-acc-about"><span class="avh-acc-t"><span class="avh-acc-back" aria-hidden="true">All sections</span><span class="avh-acc-name">About</span></span><span class="avh-plus" aria-hidden="true"></span></button>
        <div class="avh-acc-links" id="avh-acc-about" hidden><a href="/about.html">About us</a><a href="/how-it-works">How it works</a><a href="/philosophy/">Afrovanguardism</a><a href="/ethos/">Our ethos</a><a href="/ethos/#leadership">Leadership &amp; model</a><a href="/anthem/">Anthem &amp; creed</a><a href="/people/">Our people</a><a href="/people/organogram/">Organogram</a><a href="/reports/">Reports</a><a href="/events/">Events</a><a href="/contact.html">Contact us</a></div>
      </div>
      <div class="avh-acc">
        <button type="button" data-avh-acc aria-expanded="false" aria-controls="avh-acc-academy"><span class="avh-acc-t"><span class="avh-acc-back" aria-hidden="true">All sections</span><span class="avh-acc-name">Academy</span></span><span class="avh-plus" aria-hidden="true"></span></button>
        <div class="avh-acc-links" id="avh-acc-academy" hidden><a href="/academy/">All programmes</a><a href="/academy/ngv/">NextGen Vanguard</a><a href="/academy/dns/">D'Vanguard National Summit</a><a href="/IQ/">IQ: quizzes &amp; games</a><a href="/verify/">Verify a document</a><a href="/academy/#membership">Become a member</a><a href="/login">Create an account</a><a href="/portal/">Member portal</a><a href="/academy/teach/">Teach with us</a></div>
      </div>
      <div class="avh-acc">
        <button type="button" data-avh-acc aria-expanded="false" aria-controls="avh-acc-projects"><span class="avh-acc-t"><span class="avh-acc-back" aria-hidden="true">All sections</span><span class="avh-acc-name">Expressions</span></span><span class="avh-plus" aria-hidden="true"></span></button>
        <div class="avh-acc-links" id="avh-acc-projects" hidden><a href="/projects/sts/">Street-To-Stardom</a><a class="avh-child" href="/projects/sts/lcasp/">LCASP 2027</a><a href="/projects/techhome/">Techome</a><a href="/projects/mediapro/">MediaPro</a><a href="/projects/bec/">Business Executive Club</a><a href="/projects/career-hub/">Career Hub</a><a href="/projects/kap/">Kingdom Advancement Project</a><a href="/projects/africa-gates/">Africa GATES</a><a href="https://next.afrovanguard.org.ng/" target="_blank" rel="noopener">Next Generation Genius<span class="avh-ext" aria-hidden="true"> ↗</span><span class="av-sr"> (opens in a new tab)</span></a><a href="/expressions/">All expressions</a><a href="/projects/records/">Every project</a><a href="/projects/across/">Across Afrovanguard</a><a href="/projects/partners/">Our record, for partners</a><a href="/partner/">Partner with us</a><a href="/gallery/">Gallery</a></div>
      </div>
      <div class="avh-acc">
        <button type="button" data-avh-acc aria-expanded="false" aria-controls="avh-acc-involved"><span class="avh-acc-t"><span class="avh-acc-back" aria-hidden="true">All sections</span><span class="avh-acc-name">Get involved</span></span><span class="avh-plus" aria-hidden="true"></span></button>
        <div class="avh-acc-links" id="avh-acc-involved" hidden><a href="/give/">Live appeals</a><a href="/donate.html">Donate</a><a href="/academy/#membership">Become a member</a><a href="/coi/start/">Join a Circle of Influence</a><a href="https://cacentre.afrovanguard.org.ng/volunteer" target="_blank" rel="noopener">Volunteer<span class="avh-ext" aria-hidden="true"> ↗</span><span class="av-sr"> (opens in a new tab)</span></a><a href="/coi/become-a-mentor/">Become a mentor</a><a href="/partner/">Partner with us</a><a href="/franchise">Franchise a CACENTRE</a><a href="https://cacentre.afrovanguard.org.ng" target="_blank" rel="noopener">Visit CACENTRE<span class="avh-ext" aria-hidden="true"> ↗</span><span class="av-sr"> (opens in a new tab)</span></a></div>
      </div>
      <div class="avh-acc">
        <button type="button" data-avh-acc aria-expanded="false" aria-controls="avh-acc-diary"><span class="avh-acc-t"><span class="avh-acc-back" aria-hidden="true">All sections</span><span class="avh-acc-name">Diary</span></span><span class="avh-plus" aria-hidden="true"></span></button>
        <div class="avh-acc-links" id="avh-acc-diary" hidden><a href="/diary/">All entries</a><a href="/diary/?q=Technology">Technology</a><a href="/diary/?q=Creative">Creative</a><a href="/diary/?q=Leadership">Leadership</a><a href="/diary/#subscribe">Subscribe by email</a><a href="https://afrovanguard.org.ng/diary/feed.xml">RSS feed</a></div>
      </div>
    <a class="avh-drawer-signin" href="/login" data-avh-guest data-avh-login>Sign in</a><a class="avh-drawer-signin avh-member" href="/portal/">My portal</a>
    <button type="button" class="avh-drawer-out" data-avh-logout>Sign out</button>
    <button type="button" class="avh-drawer-ask" data-chioma-open hidden>Ask Chioma, our assistant</button>
  </nav>
  <div class="avh-drawer-ctas"><a href="https://cacentre.afrovanguard.org.ng/volunteer" data-avh-guest>Join the Movement</a><a href="/donate.html">Donate</a></div>
</div>
<?php
    echo avh_mark_current((string) ob_get_clean(), $current);
}

/** The path of the page this request is drawing, for avh_nav(avh_here()). */
function avh_here(): string
{
    return (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?: '');
}

/** Footer, with the Diary subscribe. */
function avh_footer(): void
{
?>
<footer class="avh-foot">
  <div class="avh-topo" data-avh-topo="light" data-seed="15" aria-hidden="true"></div>
  <div class="avh-foot-in avh-pad">
    <div class="avh-foot-top">
      <div class="avh-foot-brand">
        <a href="/"><img src="/assets/site/av-seal-96.png" alt="" width="36" height="36"><span>Afrovanguard</span></a>
        <p>Force for Good. Ambassadors for Community, Tech &amp; Cultural Advancements, raising 1 million incorruptible African leaders by 2040.</p>
      </div>
      <div class="avh-sub" data-avh-sub>
        <label for="footer-email">Get the Diary: field notes from the movement</label>
        <!-- Same endpoint and payload as repo assets/site/chrome.js (.diary-subscribe): POST JSON {email, hp} → {ok, message|error} -->
        <form data-avh-sub-form method="post" action="/diary/api.php?action=subscribe" novalidate>
          <input id="footer-email" name="email" type="email" required placeholder="you@example.com" autocomplete="email" aria-describedby="avh-sub-err">
          <input class="avh-hp" name="hp" type="text" tabindex="-1" autocomplete="off" aria-hidden="true">
          <button type="submit">Subscribe</button>
        </form>
        <div class="avh-sub-ok" role="status" tabindex="-1" data-avh-sub-ok hidden>✓ You're subscribed to the Diary.</div>
        <p class="avh-sub-err" id="avh-sub-err" role="alert" data-avh-sub-err hidden></p>
      </div>
    </div>
    <nav class="avh-foot-cols" aria-label="Footer">
      <div class="avh-foot-col"><div class="avh-foot-grp" role="group" aria-labelledby="avh-fg-about"><div id="avh-fg-about">About</div><a href="/about.html">About us</a><a href="/people/">Our people</a><a href="/people/organogram/">Organogram</a><a href="/how-it-works">How it works</a><a href="/philosophy/">Afrovanguardism</a><a href="/ethos/">Our ethos</a><a href="/ethos/#leadership">Leadership &amp; model</a><a href="/anthem/">Anthem &amp; creed</a><a href="/reports/">Reports</a></div><div class="avh-foot-grp" role="group" aria-labelledby="avh-fg-connect"><div id="avh-fg-connect">Connect</div><a href="/contact.html">Contact us</a><a href="/events/">Events</a><a href="/events/calendar/">Calendar</a><a href="/login">Sign in</a></div></div>
      <div class="avh-foot-col"><div class="avh-foot-grp" role="group" aria-labelledby="avh-fg-academy"><div id="avh-fg-academy">Academy</div><a href="/academy/">All programmes</a><a href="/academy/ngv/">NextGen Vanguard</a><a href="/academy/dns/">D'Vanguard National Summit</a><a href="/academy/teach/">Teach with us</a><a href="/verify/">Verify a document</a></div><div class="avh-foot-grp" role="group" aria-labelledby="avh-fg-get-started"><div id="avh-fg-get-started">Get started</div><a href="/login">Create an account</a><a href="/portal/">Member portal</a><a href="/IQ/">IQ: quizzes &amp; games</a></div></div>
      <div class="avh-foot-col"><div class="avh-foot-grp" role="group" aria-labelledby="avh-fg-projects"><div id="avh-fg-projects">Expressions</div><a href="/projects/sts/">Street-To-Stardom</a><a href="/projects/techhome/">Techome</a><a href="/projects/mediapro/">MediaPro</a><a href="/projects/africa-gates/">Africa GATES</a><a href="/projects/bec/">Business Executive Club</a><a href="/projects/career-hub/">Career Hub</a><a href="/projects/kap/">Kingdom Advancement Project</a><a href="https://next.afrovanguard.org.ng/" target="_blank" rel="noopener">Next Generation Genius<small aria-hidden="true">↗</small><span class="av-sr"> (opens in a new tab)</span></a><a href="/expressions/">All expressions</a><a href="/projects/records/">Every project</a><a href="/projects/across/">Across Afrovanguard</a><a href="/projects/partners/">For partners</a><a href="/gallery/">Gallery</a></div></div>
      <div class="avh-foot-col"><div class="avh-foot-grp" role="group" aria-labelledby="avh-fg-give"><div id="avh-fg-give">Give</div><a href="/give/">Live appeals</a><a href="/donate.html">Donate</a><a href="/academy/#membership">Become a member</a></div><div class="avh-foot-grp" role="group" aria-labelledby="avh-fg-give-your-time"><div id="avh-fg-give-your-time">Give your time</div><a href="/coi/start/">Join a Circle of Influence</a><a href="https://cacentre.afrovanguard.org.ng/volunteer" target="_blank" rel="noopener">Volunteer<small aria-hidden="true">↗</small><span class="av-sr"> (opens in a new tab)</span></a><a href="/coi/become-a-mentor/">Become a mentor</a><a href="/partner/">Partner with us</a><a href="/franchise">Franchise a CACENTRE</a><a href="https://cacentre.afrovanguard.org.ng" target="_blank" rel="noopener">Visit CACENTRE<small aria-hidden="true">↗</small><span class="av-sr"> (opens in a new tab)</span></a></div></div>
      <div class="avh-foot-col"><div class="avh-foot-grp" role="group" aria-labelledby="avh-fg-the-diary"><div id="avh-fg-the-diary">The Diary</div><a href="/diary/">All entries</a><a href="/diary/?q=Technology">Technology</a><a href="/diary/?q=Creative">Creative</a><a href="/diary/?q=Leadership">Leadership</a><a href="https://afrovanguard.org.ng/diary/feed.xml">RSS feed</a></div><div class="avh-foot-grp" role="group" aria-labelledby="avh-fg-policies"><div id="avh-fg-policies">Policies</div><a href="/privacy-policy/">Privacy Policy</a><a href="/terms/">Terms of Use</a><a href="/accessibility/">Accessibility</a><?= A11y::footerLink() ?><a href="/privacy-policy/#cookies" data-av-consent-open>Cookie settings</a></div></div>
    </nav>
    <div class="avh-foot-bot">
      <div class="avh-socials">
<?php foreach (avh_settings()['social'] as $net => $url): if ($url === '' || !isset(SiteSettings::SOCIALS[$net])) continue; [$label, $icon] = SiteSettings::SOCIALS[$net]; ?>
        <a href="<?= htmlspecialchars($url, ENT_QUOTES) ?>" target="_blank" rel="noopener" aria-label="<?= $label ?> (opens in a new tab)" title="<?= $label ?>"><img src="https://cdn.jsdelivr.net/npm/simple-icons@10.4.0/icons/<?= $icon ?>.svg" alt="" width="18" height="18"></a>
<?php endforeach; ?>
      </div>
      <div class="avh-copy"><span><?= htmlspecialchars(avh_settings()['copyright'], ENT_NOQUOTES) ?></span><a href="#top" data-avh-top>Back to top</a></div>
      <div class="avh-loc"><a href="mailto:<?= htmlspecialchars(avh_settings()['email'], ENT_QUOTES) ?>"><i></i><span class="av-sr">Email us. We are in </span><?= htmlspecialchars(avh_settings()['place'], ENT_NOQUOTES) ?> <span><?= htmlspecialchars(avh_settings()['country'], ENT_NOQUOTES) ?></span></a></div>
    </div>
  </div>
</footer>
<?php
}

/** The shared details (lib/SiteSettings.php); its defaults when it is not loaded (a CLI build). */
function avh_settings(): array
{
    if (!class_exists('SiteSettings', false)) require_once __DIR__ . '/../lib/SiteSettings.php';
    return SiteSettings::live();
}

/** Every static page that carries the shared chrome (marked) or the Home footer (index.html). */
function avh_chrome_pages(string $root): array
{
    $out = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        $p = $f->getPathname();
        // Match the skip list against the path below the root, so a checkout that itself sits under .claude/ (a worktree) still works.
        $sub = substr($p, strlen($root));
        if (!str_ends_with($p, '.html') || str_contains($sub, '/vendor/') || str_contains($sub, '/node_modules/') || str_contains($sub, '/.claude/') || str_contains($sub, '/.git/') || str_contains($sub, '/uploads/')) continue;
        $out[] = $p;
    }
    sort($out);
    return $out;
}

/**
 * $html (nav or footer markup) with every link to $path marked aria-current="page".
 *
 * Where you are has to be said in words, not only by an underline (WCAG 1.3.1,
 * 1.4.1): a screen reader announces "current page" on the marked link. Used by
 * av_site_nav() for PHP pages and by tools/build-avh-chrome.php for static ones,
 * so both mark the same links the same way. '' and '/' mark nothing (the brand
 * link is not a page link a reader would expect marked).
 */
function avh_mark_current(string $html, string $path): string
{
    if ($path === '' || $path === '/') return $html;
    $alts = array_unique([$path, rtrim($path, '/'), rtrim($path, '/') . '/']);
    foreach ($alts as $p) {
        if ($p === '') continue;
        $q = htmlspecialchars($p, ENT_QUOTES);
        $html = str_replace('<a href="' . $q . '">', '<a href="' . $q . '" aria-current="page">', $html);
    }
    return $html;
}

/** The path a static page is served at: about.html → /about.html, expressions/index.html → /projects/. */
function avh_page_path(string $root, string $file): string
{
    $rel = '/' . ltrim(str_replace('\\', '/', substr($file, strlen(rtrim($root, '/')))), '/');
    return (string) preg_replace('~/index\.html$~', '/', $rel);
}

/** $html with the marked nav/foot blocks replaced by $parts (['nav' => …, 'foot' => …]). */
function avh_chrome_splice(string $html, array $parts): string
{
    foreach ($parts as $k => $markup) {
        $html = (string) preg_replace_callback('~(<!-- avh:' . $k . ' -->)(.*?)(<!-- /avh:' . $k . ' -->)~s',
            static fn (array $m): string => $m[1] . "\n" . $markup . "\n" . $m[3], $html);
    }
    return $html;
}

/** The markup as strings (the static-page splicer and the drift test). */
function avh_chrome_html(): array
{
    $GLOBALS['avh_building'] = true; // static pages carry these styles in their own head
    ob_start(); avh_nav(); $nav = ob_get_clean();
    $GLOBALS['avh_building'] = false;
    ob_start(); avh_footer(); $foot = ob_get_clean();
    return ['nav' => rtrim((string) $nav), 'foot' => rtrim((string) $foot)];
}
