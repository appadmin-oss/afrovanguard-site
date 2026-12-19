<?php
/**
 * projects/partners/index.php — Afrovanguard for brands, funders and organisations who want
 * to partner (ADR 0042). It makes the case and keeps the record on one printable page:
 * who we are and our reach, why partner, ways to partner, what a partner gets (with a real
 * published record beside it), the initiatives with their contacts, how a record is kept,
 * completed projects with reports, who has worked with us, and whom to write to.
 *
 * Every count headed "counted" comes from published project records only (PublicProjects).
 * A number is shown only when it is more than zero; an initiative with nothing published yet
 * says its first records are in review.
 */
declare(strict_types=1);
require_once dirname(dirname(__DIR__)) . '/lib/bootstrap.php';
require_once AV_ROOT . '/lib/partials.php';

$S = defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : 'https://afrovanguard.org.ng';
$e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$n = static fn(int $v): string => number_format($v);
$pdo = Database::pdo();
$ledger = PublicProjects::ledger($pdo);
$by = PublicProjects::byInitiative($pdo);
$inits = PublicProjects::initiatives();
$partners = PublicProjects::partnersAll($pdo);
$cards = PublicProjects::cards($pdo, '', 200);
$done = array_values(array_filter($cards, static fn($c) => $c['status'] === 'completed' && $c['counts']['reports'] > 0));
$albums = 0;
try { $albums = count(Gallery::albums($pdo, false)); } catch (Throwable $t) {}
/* Enquiries go through the form at /partner/ to the Studio's Partnerships inbox (ADR 0048), not to a mailbox. */
$ask = '/partner/';

/* One published record, laid out as on /projects/ (records.css .rc). */
$month = static function (string $d): string { return preg_match('/^(\d{4})-(\d{2})/', $d, $m) ? date('M Y', (int) mktime(0, 0, 0, (int) $m[2], 1, (int) $m[1])) : ''; };
$rcard = static function (array $c) use ($e, $n, $inits, $month): string {
    $img = $c['cover']['url'] ?? Thumbs::url($inits[$c['initiative']['slug']]['img'] ?? '', 960);
    $s = $month($c['starts_on']); $f = $month($c['ends_on']);
    $when = $s !== '' && $f !== '' && $s !== $f ? "$s to $f" : ($s !== '' && $c['status'] === 'active' ? "Since $s" : ($s ?: $f));
    $k = $c['counts'];
    $nums = array_slice(array_filter([['people came', $k['reached']], [$k['events'] === 1 ? 'event' : 'events', $k['events']],
        [$k['partners'] === 1 ? 'partner' : 'partners', $k['partners']], [$k['reports'] === 1 ? 'report' : 'reports', $k['reports']]], static fn($x) => $x[1] > 0), 0, 4);
    $o = '<li class="rc rv"><div class="rc-in"><div class="rc-pic">' . ($img !== '' ? '<img src="' . $e($img) . '" alt="" loading="lazy" decoding="async" />' : '')
       . '<span class="rc-tag rc-tag--' . $e($c['status']) . '"><i></i>' . $e($c['status_label'] ?: 'On the record') . '</span></div><div class="rc-body">'
       . '<p class="rc-kick">' . $e($c['initiative']['name']) . '</p><h3><a href="' . $e($c['url']) . '">' . $e($c['title']) . '</a></h3>';
    $meta = ($when !== '' ? '<span>' . $when . '</span>' : '') . ($c['location'] !== '' ? '<span>' . $e($c['location']) . '</span>' : '');
    if ($meta !== '') $o .= '<p class="rc-meta">' . $meta . '</p>';
    if ($c['excerpt'] !== '') $o .= '<p class="rc-ex">' . $e($c['excerpt']) . '</p>';
    if ($nums) { $o .= '<dl class="rc-n">'; foreach ($nums as [$l, $v]) $o .= '<div><dt>' . $e($l) . '</dt><dd>' . $n($v) . '</dd></div>'; $o .= '</dl>'; }
    return $o . '<p class="rc-go" aria-hidden="true">Read the record <span>→</span></p></div></div></li>';
};
$mono = static function (string $name): string {
    $w = array_values(array_filter(preg_split('/\s+/', trim($name)) ?: [], static fn($x) => $x !== '' && !in_array(strtolower($x), ['of', 'the', 'and', '&'], true)));
    return mb_strtoupper(mb_substr($w[0] ?? '?', 0, 1) . (isset($w[1]) ? mb_substr($w[1], 0, 1) : ''));
};

render_head([
    'title' => 'Partner with Afrovanguard: our work and our record',
    'desc' => 'Ways for brands, funders and organisations to partner with Afrovanguard, a youth leadership movement in Alimosho, Lagos since 2017, and the public record every project keeps.',
    'canonical' => $S . '/projects/partners/', 'css' => ['/assets/site/pagehero.css', '/assets/site/records.css'],
    'jsonld' => [schema_org(), schema_breadcrumb([['name' => 'Home', 'url' => $S . '/'], ['name' => 'Expressions', 'url' => $S . '/expressions/'], ['name' => 'For partners']])],
]);
render_nav('');
$sample = $done[0] ?? ($cards[0] ?? null);
/* With a single completed record the sample above already shows it; list completed work below once there is more. */
$doneList = count($done) > 1 ? $done : [];
$heroA = $done[0]['cover']['url'] ?? ($cards[0]['cover']['url'] ?? '/Images/gates1.png');
$heroB = '/Images/culture1.png';
?>
<main id="main" tabindex="-1" class="pr">
  <header class="ph ph--imgs" aria-labelledby="pd-h">
    <div class="avh-topo" data-avh-topo="light" data-seed="9" aria-hidden="true"></div>
    <div class="ph-wrap">
      <nav class="ph-crumbs" aria-label="Breadcrumb"><ol class="av-crumbs"><li><a href="/">Home</a><span aria-hidden="true">›</span></li><li><a href="/expressions/">Expressions</a><span aria-hidden="true">›</span></li><li><span aria-current="page">For partners</span></li></ol></nav>
      <div class="ph-grid">
        <div>
          <p class="ph-kick">For brands, funders and organisations</p>
          <h1 id="pd-h">Partner with a movement that shows its work</h1>
        </div>
        <div class="ph-side">
          <p>Young Africans building leaders, creatives and technologists, rooted in Alimosho, Lagos since 2017. Every project under our seven expressions keeps a public record: what happened, who came, who worked with us, what we reported, and the photographs.</p>
          <div class="ph-btns">
            <a class="ph-btn" href="<?= $e($ask) ?>">Send a partnership enquiry</a>
            <button type="button" class="ph-btn ph-btn--line" data-pr-print>Save this page as PDF</button>
          </div>
        </div>
      </div>
      <div class="ph-imgs" aria-hidden="true">
        <img src="<?= $e($heroA) ?>" alt="" width="800" height="500" decoding="async" fetchpriority="high" />
        <img src="<?= $e($heroB) ?>" alt="" width="300" height="400" decoding="async" loading="lazy" />
        <img src="/Images/summer6.jpg" alt="" width="300" height="500" decoding="async" loading="lazy" />
      </div>
    </div>
  </header>
  <section class="pp-factband" aria-label="Afrovanguard in numbers">
    <div class="pl-in">
      <ul class="pp-facts">
        <li><b>9</b>years of work, since 2017</li>
        <li><b>7</b>expressions, most of them free to join</li>
        <li><b>10,000+</b>young lives reached <small>Our estimate, all projects combined</small></li>
<?php if ($ledger['projects'] > 0): ?>
        <li class="pp-counted"><b data-count="<?= (int) $ledger['projects'] ?>"><?= $n($ledger['projects']) ?></b><?= $ledger['projects'] === 1 ? 'project' : 'projects' ?> on the public record <small>Counted from published records</small></li>
<?php if ($ledger['reached'] > 0): ?>        <li class="pp-counted"><b data-count="<?= (int) $ledger['reached'] ?>"><?= $n($ledger['reached']) ?></b>people came to their events <small>Counted from published records</small></li>
<?php endif; ?>
<?php else: ?>
        <li class="pp-counted"><b>In review</b>the first project records <small>Counted totals appear as each is published</small></li>
<?php endif; ?>
      </ul>
    </div>
  </section>

  <section class="pl" aria-labelledby="pd-why">
    <div class="pl-in pp-why">
      <div class="pl-head rv"><div><p class="pr-eye">Why partner with us</p><h2 class="pr-h2" id="pd-why">Young people, a real community and a record you can show</h2>
        <p class="pr-lead">Partners tell us they want two things: work that reaches people, and proof they can take back to their board. We built both into how we run.</p></div></div>
      <ol class="pp-reasons">
        <li class="rv"><i>01</i><div><h3>We reach young people where they are</h3><p>Our programmes run in Alimosho's schools, halls and streets: music and dance, tech training, media, heritage, business and careers. Most are free, so the young people who most need them can come.</p></div></li>
        <li class="rv"><i>02</i><div><h3>Led by young people, for years</h3><p>Since 2017, members have grown from participants into the leads who now run projects. Your support builds leaders as well as events.</p></div></li>
        <li class="rv"><i>03</i><div><h3>Every project keeps a public record</h3><p>Events and attendance, partners and what each brought, written reports and photographs, checked by a member of staff who is not on the project before anything goes public.</p></div></li>
        <li class="rv"><i>04</i><div><h3>Consent and care come first</h3><p>People are named only when they have a public People page. Everyone recognisable in a shown photograph agreed to it, and a parent or guardian for any child.</p></div></li>
      </ol>
    </div>
  </section>

  <section class="pl" data-tone="stone" aria-labelledby="pd-ways">
    <div class="pl-in">
      <div class="pl-head rv"><div><p class="pr-eye">Ways to partner</p><h2 class="pr-h2" id="pd-ways">Choose how you want to work with us</h2>
        <p class="pr-lead">Most partnerships start with a conversation about what you care about. These are the shapes they usually take.</p></div></div>
      <ul class="pp-ways">
        <li class="pp-way rv"><span class="pp-way-ic"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3l2.6 5.3 5.9.9-4.3 4.1 1 5.8L12 16.4 6.8 19.1l1-5.8L3.5 9.2l5.9-.9L12 3Z"/></svg></span>
          <h3>Sponsor an expression</h3><p>Back one of our seven expressions for a season or a year, and follow every project it runs on the public record.</p><small>For brands and foundations</small></li>
        <li class="pp-way rv" style="--d:.06s"><span class="pp-way-ic"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18M8 14h3M8 17h6"/></svg></span>
          <h3>Fund or co-host a project</h3><p>A school outreach, a bootcamp, a summit or a pitch night. We plan it with you, run it, and publish its record with your name on it.</p><small>For brands, funders and agencies</small></li>
        <li class="pp-way rv" style="--d:.12s"><span class="pp-way-ic"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 8l-9-5-9 5 9 5 9-5Z"/><path d="M3 8v8l9 5 9-5V8M12 13v8"/></svg></span>
          <h3>Give in kind</h3><p>A venue, laptops, cameras, studio time, printing, transport or professional services. Each gift is listed against the project it served.</p><small>For businesses of any size</small></li>
        <li class="pp-way rv"><span class="pp-way-ic"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="9" cy="8" r="3.2"/><circle cx="17" cy="9.5" r="2.5"/><path d="M3 20c0-3.3 2.7-6 6-6s6 2.7 6 6M15 14.3c.6-.2 1.3-.3 2-.3 2.8 0 4 1.8 4 4.5"/></svg></span>
          <h3>Volunteer as a team</h3><p>Employee volunteering and CSR days: your staff teach a class, mentor a cohort or judge a pitch, and the hours go on the record.</p><small>For companies and staff networks</small></li>
        <li class="pp-way rv" style="--d:.06s"><span class="pp-way-ic"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 10v4a1 1 0 0 0 1 1h3l5 4V5L7 9H4a1 1 0 0 0-1 1ZM16 9a4 4 0 0 1 0 6M19 6a8 8 0 0 1 0 12"/></svg></span>
          <h3>Partner on media</h3><p>Broadcast, cover or co-produce stories with MediaPro's young journalists and creators, and bring our events to a wider audience.</p><small>For media houses and platforms</small></li>
        <li class="pp-way rv" style="--d:.12s"><span class="pp-way-ic"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="7" width="18" height="13" rx="2"/><path d="M9 7V5a2 2 0 0 1 2-2h2a2 2 0 0 1 2 2v2M3 13h18"/></svg></span>
          <h3>Mentor and hire</h3><p>Open internships and first jobs through Career Hub, or lend senior people to the Business Executive Club's rooms.</p><small>For employers and executives</small></li>
      </ul>
    </div>
  </section>

  <section class="pl pl--ink" aria-labelledby="pd-gets">
    <div class="pl-in pp-gets">
      <div class="rv">
        <p class="pr-eye">What a partner gets</p><h2 class="pr-h2" id="pd-gets">Your support, documented from start to finish</h2>
        <ul class="pp-check">
          <li><span><b>A public record of the project,</b> with your organisation named (if you wish) and what you brought.</span></li>
          <li><span><b>The numbers, counted:</b> each event and how many came, never estimated.</span></li>
          <li><span><b>Written reports</b> from the team, published on the record when the work is done.</span></li>
          <li><span><b>Photographs</b> shown with the consent of everyone recognisable in them.</span></li>
          <li><span><b>A printable copy</b> of the record for your board, your CSR report or your funders.</span></li>
          <li><span><b>One named contact</b> in the expression you support, and a reply from a person.</span></li>
        </ul>
      </div>
      <div class="pp-sample rv" style="--d:.12s">
<?php if ($sample): ?>
        <p class="pp-sample-label"><?= $sample['status'] === 'completed' ? 'A completed record, as published' : 'A real record, as published' ?></p>
        <ul class="rc-list"><?= $rcard($sample) ?></ul>
<?php else: ?>
        <div class="pp-mock">
          <p class="pp-sample-label" style="color:var(--av-gold-text)">What every record holds</p>
          <h3>One page for each project</h3>
          <p>Published after review, kept up to date while the work runs, and printable at any time.</p>
          <ul><li>Events <span>with dates, places and how many came</span></li><li>Partners <span>and what each brought</span></li><li>Reports <span>written by the team</span></li><li>Photographs <span>shown with consent</span></li><li>Timeline <span>from opening to completion</span></li></ul>
        </div>
<?php endif; ?>
      </div>
    </div>
  </section>

  <section class="pl" aria-labelledby="pd-by">
    <div class="pl-in">
      <div class="pl-head rv"><div><p class="pr-eye">The expressions</p><h2 class="pr-h2" id="pd-by">Where the work sits</h2>
        <p class="pr-lead">Choose the expression you want to support when you <a class="pr-link" href="<?= $e($ask) ?>">send a partnership enquiry</a>, and we will introduce you to its team.</p></div></div>
      <ul class="ic-list">
<?php $i = 0; foreach ($by as $slug => $x): $in = $x['initiative']; $t = $x['totals']; ?>
        <li class="ic rv" style="--d:<?= ($i++ % 4) * 0.06 ?>s">
          <div class="ic-pic"><?php if ($in['art'] !== ''): ?><img src="<?= $e(Thumbs::url($in['art'], 640) ?: $in['art']) ?>" alt="" loading="lazy" decoding="async" /><?php endif; ?>
            <span class="ic-abbr"><?= $e($in['abbr']) ?></span>
            <h3><a href="<?= $e($in['href']) ?>"<?= $in['ext'] ? ' target="_blank" rel="noopener"' : '' ?>><?= $e($in['name']) ?><?= $in['ext'] ? '<span class="av-sr"> (opens in a new tab)</span>' : '' ?></a></h3></div>
          <div class="ic-body">
            <p><?= $e($in['d']) ?></p>
<?php if ($t['projects'] > 0): $nums = array_filter([[$t['projects'] === 1 ? 'project' : 'projects', $t['projects']], ['reached', $t['reached']], [$t['events'] === 1 ? 'event' : 'events', $t['events']], [$t['reports'] === 1 ? 'report' : 'reports', $t['reports']]], static fn($v) => $v[1] > 0); ?>
            <dl class="ic-rec" aria-label="On the public record"><?php foreach (array_slice($nums, 0, 3) as [$l, $v]): ?><div><dt><?= $e($l) ?></dt><dd><?= $n($v) ?></dd></div><?php endforeach; ?></dl>
<?php else: ?>
            <p class="ic-soon"><i aria-hidden="true"></i>First project records in review</p>
<?php endif; ?>
            <p class="ic-links"><a class="pr-link" href="<?= $e($ask . ($slug === 'org' ? '' : '?initiative=' . rawurlencode((string) $slug))) ?>">Partner with <?= $e($slug === 'org' ? 'us' : $in['abbr']) ?> <span aria-hidden="true">→</span></a>
              <a class="pr-link" href="<?= $e($in['href']) ?>"<?= $in['ext'] ? ' target="_blank" rel="noopener"' : '' ?>><?= $in['ext'] ? 'Visit ' . $e($in['abbr']) . ' <span aria-hidden="true">↗</span><span class="av-sr"> (opens in a new tab)</span>' : ($slug === 'org' ? 'See every initiative <span aria-hidden="true">→</span>' : 'Read about ' . $e($in['abbr']) . ' <span aria-hidden="true">→</span>') ?></a></p>
          </div>
        </li>
<?php endforeach; ?>
      </ul>
    </div>
  </section>

  <section class="pl" data-tone="stone" aria-labelledby="pd-how">
    <div class="pl-in">
      <div class="pl-head rv"><div><p class="pr-eye">How the record is kept</p><h2 class="pr-h2" id="pd-how">Documented as it happens</h2>
        <p class="pr-lead">This is what a partner can expect from every project they support.</p></div></div>
      <ol class="st rv">
        <li><b>Opened under an expression</b>The team opens the project under the expression it serves, with its dates, place and a plain summary.</li>
        <li><b>Recorded as it runs</b>The team logs each event and how many came, the partners and what each brought, photographs, documents and written reports.</li>
        <li><b>Reviewed before it is public</b>The project's lead asks to publish. A member of staff who is not on the project checks it and publishes it, or sends it back with a note.</li>
        <li><b>Kept in the open</b>Every change is written to our audit trail and counted on the record. A record that comes down says why to its team.</li>
        <li><b>Consent first</b>People are named only when they have a public People page. Everyone recognisable in a shown photograph agreed, and a parent or guardian for any child.</li>
      </ol>
    </div>
  </section>

<?php if ($doneList): ?>
  <section class="pl" aria-labelledby="pd-done">
    <div class="pl-in">
      <div class="pl-head rv"><div><p class="pr-eye">Delivered</p><h2 class="pr-h2" id="pd-done">Completed projects, with their reports</h2></div>
        <a class="pr-link" href="/projects/records/">See every published project <span aria-hidden="true">→</span></a></div>
      <ul class="rc-list">
<?php foreach (array_slice($doneList, 0, 7) as $c) echo $rcard($c), "\n"; ?>
      </ul>
    </div>
  </section>
<?php endif; ?>

<?php if ($partners): ?>
  <section class="pl"<?= $doneList ? ' data-tone="stone"' : '' ?> aria-labelledby="pd-pa">
    <div class="pl-in">
      <div class="pl-head rv"><div><p class="pr-eye">In good company</p><h2 class="pr-h2" id="pd-pa">Who has worked with us</h2>
        <p class="pr-lead">Organisations and communities named on our published project records, with the work they were part of.</p></div></div>
      <ul class="pc-list">
<?php foreach ($partners as $p): ?>
        <li class="pc rv"><span class="pc-mono" aria-hidden="true"><?= $e($mono($p['name'])) ?></span><div>
          <b><?php if ($p['url'] !== ''): ?><a href="<?= $e($p['url']) ?>" target="_blank" rel="noopener nofollow"><?= $e($p['name']) ?><span class="av-sr"> (opens in a new tab)</span></a><?php else: echo $e($p['name']); endif; ?></b>
<?php if ($p['kind'] !== ''): ?>          <span class="pc-kind"><?= $e($p['kind']) ?></span>
<?php endif; ?>
          <ul><?php foreach ($p['projects'] as $pj): ?><li><a href="<?= $e($pj['url']) ?>"><?= $e($pj['title']) ?></a></li><?php endforeach; ?></ul>
        </div></li>
<?php endforeach; ?>
      </ul>
    </div>
  </section>
<?php endif; ?>

  <section class="pl" data-tone="sand" aria-labelledby="pd-more">
    <div class="pl-in">
      <div class="pl-head rv"><div><p class="pr-eye">See for yourself</p><h2 class="pr-h2" id="pd-more">More of the record</h2></div></div>
      <ul class="lk-list">
        <li class="lk rv"><a href="/projects/records/">The work under each expression</a><span>Every published project, newest first.</span></li>
        <li class="lk rv" style="--d:.06s"><a href="/gallery/"><?= $albums > 0 ? $n($albums) . ' photo album' . ($albums === 1 ? '' : 's') : 'The photo albums' ?></a><span>Photographs from our projects and events.</span></li>
        <li class="lk rv" style="--d:.12s"><a href="/testimonials/">What people say</a><span>Testimonies from members, parents and partners.</span></li>
        <li class="lk rv" style="--d:.18s"><a href="/reports/">Our organisational reports</a><span>How Afrovanguard as a whole is run and funded.</span></li>
      </ul>
    </div>
  </section>

  <section class="pl" data-tone="sand" aria-labelledby="pd-cta" style="padding-top:0">
    <div class="pl-in">
      <div class="cta rv">
        <div><p class="pr-eye">Start a conversation</p><h2 class="pr-h2" id="pd-cta">Tell us what you would like to build together</h2>
          <p class="pr-lead">Say who you are and what you care about. A member of the team will reply, and we will plan the partnership and its record with you.</p></div>
        <div class="cta-side">
          <a class="pr-btn pr-btn--gold" href="<?= $e($ask) ?>">Send a partnership enquiry</a>
          <button type="button" class="pr-btn pr-btn--ghost" data-pr-print>Save this page as PDF</button>
          <small>The PDF holds this page as you see it, with the current counts.</small>
        </div>
      </div>
    </div>
  </section>
</main>
<script src="<?= $e(av_asset('/assets/site/records.js')) ?>" defer></script>
<?php render_footer(); ?>
