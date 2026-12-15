<?php
/**
 * coi/start/index.php — getting started in the Circle of Influence (COI).
 *
 * /coi/ is the signed-in tool. A new member arriving there met a list of
 * circles with nothing explaining what a circle is, what a COI partner does or
 * what the weekly session asks of them. This public page is that explanation,
 * in the order a new member meets things, and it ends by sending them to the
 * tool. Facts come from docs/circle-of-influence-PLAN.md and the live rule
 * (Circles::size), so the seat count shown is the one the site enforces.
 */
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/lib/bootstrap.php';
require_once AV_ROOT . '/lib/partials.php';

$canonical = rtrim(SITE_URL, '/') . '/coi/start/';
$seats = Circles::size();

render_head([
    'title'     => 'Getting started in the Circle of Influence — Afrovanguard',
    'desc'      => 'What a Circle of Influence is, what your COI partner does, what happens in the weekly Influence Session, and how to join your first circle.',
    'canonical' => $canonical,
    'css'       => ['/assets/site/mentor.css'],
    'jsonld'    => [
        '@context' => 'https://schema.org',
        '@type'    => 'WebPage',
        'name'     => 'Getting started in the Circle of Influence',
        'url'      => $canonical,
        'description' => 'How a member joins a Circle of Influence at Afrovanguard: the circle, the COI partner, the weekly session and the safeguards.',
        'isPartOf' => ['@type' => 'WebSite', 'name' => 'Afrovanguard', 'url' => rtrim(SITE_URL, '/') . '/'],
    ],
]);
render_nav('involved');
?>
<main id="main" tabindex="-1" class="mt">

  <header class="avh-mhero">
    <div class="avh-topo" data-avh-topo="light" data-seed="11" aria-hidden="true"></div>
    <div class="avh-mhero-in">
      <nav class="avh-mhero-crumbs" aria-label="Breadcrumb"><ol class="av-crumbs"><li><a href="/">Home</a><span aria-hidden="true">›</span></li><li><a href="/coi/">Circle of Influence</a><span aria-hidden="true">›</span></li><li><span aria-current="page">Getting started</span></li></ol></nav>
      <div class="avh-mhero-grid">
        <h1>Getting started in your Circle of Influence</h1>
        <div class="avh-mhero-side">
          <p>Every member grows inside a small circle: one Lead, a few Vanguards, and a partner who checks in on you each week.</p>
          <div class="avh-mhero-btns">
            <a class="avh-mhero-btn" href="/coi/">Find a circle</a>
            <a class="avh-mhero-btn avh-mhero-btn--line" href="#steps-h">Read the five steps</a>
          </div>
        </div>
      </div>
    </div>
  </header>

  <section class="mt-section" aria-labelledby="what-h">
    <div class="container">
      <p class="mt-kicker">What it is</p>
      <h2 class="mt-h" id="what-h">A circle of <?= (int) $seats + 1 ?></h2>
      <p class="mt-lead">A Circle of Influence (COI) is one Circle Lead and up to <?= (int) $seats ?> Vanguards at the same level.
        The Lead mentors each member. The members hold each other to account.</p>
      <div class="mt-grid mt-grid--2">
        <article class="mt-card">
          <span class="mt-card-n">01</span>
          <h3>Your Circle Lead</h3>
          <p>An approved mentor at least one level above the circle. They run the weekly session, mark the roll,
            help you set each commitment and write your quarterly report with you.</p>
        </article>
        <article class="mt-card">
          <span class="mt-card-n">02</span>
          <h3>Your COI partner</h3>
          <p>Members are paired in the order they joined: first with second, third with fourth, and a fifth makes a
            three with the last pair. Nobody is left without a partner.</p>
          <p>Your partner sees the title and date of your open commitment and presses "I checked in". They cannot
            mark it done for you.</p>
        </article>
      </div>
    </div>
  </section>

  <section class="mt-section mt-section--tint" aria-labelledby="session-h">
    <div class="container">
      <p class="mt-kicker">Every week</p>
      <h2 class="mt-h" id="session-h">The 60-minute Influence Session</h2>
      <p class="mt-lead">One session for the whole circle, on the same agenda each week.</p>
      <div class="mt-tablewrap" tabindex="0" role="region" aria-label="Session agenda table">
        <table class="mt-rank">
          <caption>The agenda, in minutes</caption>
          <thead><tr><th scope="col">Part</th><th scope="col" class="mt-num">Minutes</th></tr></thead>
          <tbody>
            <tr><th scope="row">Thanksgiving and victories</th><td class="mt-num">5</td></tr>
            <tr><th scope="row">Accountability reports</th><td class="mt-num">15</td></tr>
            <tr><th scope="row">The subject of the week</th><td class="mt-num">15</td></tr>
            <tr><th scope="row">An ethical dilemma case</th><td class="mt-num">10</td></tr>
            <tr><th scope="row">Opportunity exchange</th><td class="mt-num">5</td></tr>
            <tr><th scope="row">Commitments</th><td class="mt-num">7</td></tr>
            <tr><th scope="row">Affirmations and closing</th><td class="mt-num">3</td></tr>
          </tbody>
        </table>
      </div>
      <p class="mt-note">You leave each session with one commitment, due the day before the next one. Coming to sessions and
        keeping commitments make up your CPI (out of 1,000); 500 a quarter earns your commitment certificate.</p>
    </div>
  </section>

  <section class="mt-section" aria-labelledby="steps-h">
    <div class="container">
      <p class="mt-kicker">Your first month</p>
      <h2 class="mt-h" id="steps-h">Five steps</h2>
      <ol class="mt-list">
        <li><strong>Finish your profile.</strong> Your Lead and partner see your name, photo and what you do.
          <a href="/portal/">Open your portal</a>.</li>
        <li><strong>Find a circle.</strong> <a href="/coi/">The COI page</a> lists open circles at your level with seats left. Ask to join with a short note; the Lead accepts or declines.</li>
        <li><strong>Meet your COI partner.</strong> Their name appears on the COI page once you are in. Say hello before the first session.</li>
        <li><strong>Come to your first session.</strong> The invite has the time and the link. Arrive before time.</li>
        <li><strong>Set your first commitment.</strong> One thing you will do this week, in one of the ten territories, from Self to Africa.</li>
      </ol>
    </div>
  </section>

  <section class="mt-section mt-section--dark" aria-labelledby="safe-h">
    <div class="container">
      <p class="mt-kicker">If it is not working</p>
      <h2 class="mt-h" id="safe-h">You are never stuck in a circle</h2>
      <div class="mt-grid mt-grid--2">
        <article class="mt-card mt-card--dark">
          <h3>Move, leave or pause</h3>
          <p>Ask to move from the COI page without telling your Lead why; staff handle it. You can leave a circle at
            any time. Need time away? <a href="/portal/#membership">Take a break</a> from your portal; your history is kept.</p>
        </article>
        <article class="mt-card mt-card--dark">
          <h3>Something wrong?</h3>
          <p>A worry about anyone's safety or how an adult behaves goes to the
            <a href="/safeguarding/">safeguarding desk</a>, not to your Lead. Your Lead cannot read it, and you can send it without your name.
            Each session you can also rate your Lead in confidence; they only ever see totals.</p>
        </article>
      </div>
      <p class="mt-note mt-note--dark"><a href="/coi/">Go to the Circle of Influence</a></p>
    </div>
  </section>

</main>
<?php render_footer(); ?>
