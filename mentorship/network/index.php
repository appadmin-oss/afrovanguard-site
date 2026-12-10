<?php
/**
 * mentorship/network/index.php — the network view (COI Phase 8, ADR 0020).
 *
 *   /mentorship/network/            the COI Network: circles, generation by generation
 *   /mentorship/network/#impact     Africa 2040 Impact: totals only
 *   ?period=all                     impact since the start (default: this year)
 *
 * For signed-in Afrovanguard members. Circle names, Leads and member counts;
 * never a member's name. Impact is counts only, small ones hidden (lib/CircleNetwork.php).
 */
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/lib/bootstrap.php';
require_once AV_ROOT . '/lib/partials.php';

$u = LmsAuth::user();
$allowed = $u && LmsAuth::isOrgMember($u);
if ($u && !$allowed) http_response_code(403);

render_head([
    'title'     => 'The network — Circles of Influence — Afrovanguard',
    'desc'      => 'Circles of Influence, generation by generation, and what Vanguards have done together for Africa 2040.',
    'canonical' => rtrim(SITE_URL, '/') . '/mentorship/network/',
    'robots'    => 'noindex, nofollow',
    'css'       => ['/community/community.css'],
]);
render_nav('mentorship');

if (!$allowed):
?>
<main id="main" tabindex="-1" class="cm"><div class="cm-wrap"><div class="cm-card" style="max-width:560px;margin:60px auto;padding:36px">
  <header class="page-head page-head--center" style="padding:0">
    <p class="page-eyebrow">Circles of Influence</p><h1 class="page-title">The network</h1>
    <p class="page-lead"><?= $u ? 'The network is for Afrovanguard members.' : 'Sign in to see the network.' ?></p>
<?php if (!$u): ?>    <div class="page-actions"><a class="cm-post-btn" data-login-link href="/login?next=<?= e(rawurlencode('/mentorship/network/')) ?>">Sign in</a></div>
<?php endif; ?>
  </header>
</div></div></main>
<?php render_footer(); exit; endif;

$uid = (int) $u['id'];
$tree = CircleNetwork::tree(Mentorship::segmentOf($uid));
$c = $tree['circles'];
$mine = array_flip(CircleNetwork::chainOf($uid, $tree));
$me = CircleNetwork::forViewer($uid, $tree);
$myCircle = $me['circle'];
$openToMe = array_flip($me['open_to_me']);
$period = (string) ($_GET['period'] ?? 'year') === 'all' ? 'all' : 'year';
$impact = CircleNetwork::impact($period === 'all' ? '' : date('Y') . '-01-01');
$highlights = CircleNetwork::highlights($tree, $impact);
$size = Circles::size();
$few = CircleNetwork::MIN_COUNT;
$num = static fn (?int $n): string => $n === null ? '<span class="nw-few" title="Fewer than ' . $few . ', hidden so no small group can be picked out">fewer than ' . $few . '</span>' : number_format($n);
$plural = static fn (int $n, string $one, string $many = ''): string => $n . ' ' . ($n === 1 ? $one : ($many !== '' ? $many : $one . 's'));
$totMembers = array_sum(array_column($c, 'members'));
$totLeads = count(array_unique(array_column($c, 'lead_id')));
$withRoom = count(array_filter($c, static fn($r) => $r['members'] < $size));
$hue = static fn (string $n): int => (int) (hexdec(substr(md5($n), 0, 6)) % 360);
$initials = static function (string $n): string {
    $p = preg_split('/\s+/', trim($n)) ?: [];
    return mb_strtoupper(mb_substr($p[0] ?? '?', 0, 1) . (count($p) > 1 ? mb_substr((string) end($p), 0, 1) : ''));
};
// Big networks start folded, except the viewer's own chain.
$foldByDefault = count($c) > 12;

/** One circle and, beneath it, the circles that grew from it. */
$node = static function (int $id) use (&$node, $c, $mine, $myCircle, $openToMe, $size, $hue, $initials, $plural, $foldByDefault): void {
    $n = $c[$id];
    $kids = $n['children'];
    $chain = isset($mine[$id]);
    $room = max(0, $size - $n['members']);
    $open = $foldByDefault ? $chain : true;
    $cls = 'nw-node' . ($chain ? ' is-chain' : '') . ($id === $myCircle ? ' is-mine' : '');
    ?>
    <li class="<?= $cls ?>" data-search="<?= e(mb_strtolower($n['name'] . ' ' . $n['lead_name'])) ?>" data-room="<?= $room > 0 ? 1 : 0 ?>" data-open="<?= isset($openToMe[$id]) ? 1 : 0 ?>" data-chain="<?= $chain ? 1 : 0 ?>">
      <div class="nw-card" id="nw-c<?= $id ?>">
        <span class="nw-av" style="--h:<?= $hue($n['lead_name']) ?>" aria-hidden="true"><?= e($initials($n['lead_name'])) ?></span>
        <div class="nw-body">
          <b class="nw-name"><?= e($n['name']) ?><?php if ($id === $myCircle): ?> <span class="nw-tag">Your circle</span><?php elseif (isset($openToMe[$id])): ?> <span class="nw-tag nw-tag--open">Open to you</span><?php endif; ?></b>
          <span class="nw-meta">Led by <?= e($n['lead_name']) ?> · <?= e($n['level_label']) ?></span>
          <span class="nw-facts">
            <span class="nw-seats" role="img" aria-label="<?= (int) $n['members'] ?> of <?= $size ?> seats filled"><?php for ($i = 0; $i < $size; $i++): ?><i class="<?= $i < $n['members'] ? 'on' : '' ?>"></i><?php endfor; ?><em><?= $room > 0 ? $plural($room, 'seat') . ' free' : 'Full' ?></em></span>
<?php if ($n['reach'] > 0): ?>            <span class="nw-reach" title="Circles led by this circle's members, and theirs below them">↳ <?= $plural($n['reach'], 'circle') ?> grew from here</span>
<?php endif; ?>
          </span>
        </div>
        <span class="nw-side">
          <span class="nw-gen" title="Generation <?= (int) $n['generation'] ?>">G<?= (int) $n['generation'] ?></span>
<?php if ($kids): ?>          <button type="button" class="nw-fold" aria-expanded="<?= $open ? 'true' : 'false' ?>" aria-controls="nw-k<?= $id ?>" aria-label="<?= $open ? 'Hide' : 'Show' ?> the <?= count($kids) ?> circle<?= count($kids) === 1 ? '' : 's' ?> under <?= e($n['name']) ?>"><span aria-hidden="true">▾</span> <?= count($kids) ?></button>
<?php endif; ?>
        </span>
      </div>
<?php if ($kids): ?>
      <ul class="nw-kids" id="nw-k<?= $id ?>" aria-label="Circles that grew from <?= e($n['name']) ?>"<?= $open ? '' : ' hidden' ?>>
<?php foreach ($kids as $k) $node($k); ?>
      </ul>
<?php endif; ?>
    </li>
<?php
};
?>
<main id="main" tabindex="-1" class="cm nw"><div class="cm-wrap nw-wrap">
  <p class="nw-back"><a href="/mentorship/">← Mentorship</a></p>
  <header class="nw-head">
    <p class="page-eyebrow">Circles of Influence</p>
    <h1 class="nw-h1">The network</h1>
    <p class="nw-lead">One Circle Lead raises five; each of them, in time, leads five more. Here is the chain as it stands today, and what Vanguards have done together.</p>
    <nav class="nw-tabs" aria-label="On this page"><a href="#you">You in the network</a><a href="#network">COI Network</a><a href="#impact">Africa 2040 Impact</a></nav>
  </header>

  <section id="you" class="cm-card nw-card-wrap nw-you" aria-labelledby="nwYouH">
    <h2 class="nw-h2" id="nwYouH">You in the network</h2>
<?php if ($me['path']): ?>
    <ol class="nw-path" aria-label="Your chain, from the first circle down to yours">
<?php foreach ($me['path'] as $i => $pid): ?>
      <li><a href="#nw-c<?= $pid ?>" data-jump="<?= $pid ?>"><?= e($c[$pid]['name']) ?></a><?php if ($pid === $myCircle): ?> <span class="nw-tag">You</span><?php endif; ?></li>
<?php endforeach; ?>
    </ol>
<?php endif; ?>
    <dl class="nw-mine">
      <div><dt>Your circle</dt><dd><?= $myCircle ? e($c[$myCircle]['name']) : ($me['pending'] ? 'Request sent' : 'None yet') ?></dd><?php if ($myCircle): ?><p>Generation <?= (int) $me['generation'] ?>, led by <?= e($c[$myCircle]['lead_name']) ?></p><?php endif; ?></div>
<?php if ($me['led']): ?>
      <div><dt>You lead</dt><dd><?= e(implode(', ', array_map(static fn($id) => $c[$id]['name'], $me['led']))) ?></dd><p><?= $plural(array_sum(array_map(static fn($id) => $c[$id]['members'], $me['led'])), 'member') ?></p></div>
      <div><dt>Your reach</dt><dd><?= $plural($me['reach_members'], 'Vanguard') ?></dd><p><?= $me['reach_circles'] ? 'Including ' . $plural($me['reach_circles'], 'circle') . ' that grew from yours' : 'Grows as your members lead circles of their own' ?></p></div>
<?php endif; ?>
    </dl>
    <div class="nw-next">
      <p><b>Next step.</b> <?= e($me['next']['text']) ?></p>
      <span class="nw-next-acts">
<?php if ($myCircle): ?>        <button type="button" class="nw-btn nw-btn--ghost" data-jump="<?= $myCircle ?>">Show me on the map</button>
<?php endif; ?>
        <a class="cm-post-btn" href="<?= e($me['next']['href']) ?>"><?= e($me['next']['label']) ?></a>
      </span>
    </div>
  </section>

  <section id="network" class="cm-card nw-card-wrap" aria-labelledby="nwNetH">
    <h2 class="nw-h2" id="nwNetH">COI Network</h2>
    <dl class="nw-stats">
      <div><dt>Circles</dt><dd><?= count($c) ?></dd></div>
      <div><dt>Circle Leads</dt><dd><?= $totLeads ?></dd></div>
      <div><dt>Members in circles</dt><dd><?= $totMembers ?></dd></div>
      <div><dt>Generations</dt><dd><?= count($tree['generations']) ?></dd></div>
    </dl>
<?php if ($highlights): ?>
    <ul class="nw-hl" aria-label="Highlights">
<?php foreach ($highlights as $h): ?>      <li><?= e($h) ?></li>
<?php endforeach; ?>
    </ul>
<?php endif; ?>
<?php if (!$c): ?>
    <p class="nw-empty">No circles are open yet. The first ones appear here as soon as a Lead opens one.</p>
<?php else: $maxG = max(array_column($tree['generations'], 'circles')); ?>
    <div class="nw-gens" role="list" aria-label="Circles in each generation">
<?php foreach ($tree['generations'] as $g => $row): ?>
      <div class="nw-genrow" role="listitem"><span class="nw-genl">Generation <?= (int) $g ?></span>
        <span class="nw-genbar"><i style="width:<?= round(100 * $row['circles'] / max(1, $maxG), 1) ?>%"></i></span>
        <span class="nw-genn"><?= $plural((int) $row['circles'], 'circle') ?> · <?= $plural((int) $row['members'], 'member') ?></span></div>
<?php endforeach; ?>
    </div>

    <div class="nw-tools" data-nw-tools hidden>
      <label class="nw-search"><span class="sr-only">Search circles</span>
        <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true"><circle cx="11" cy="11" r="7" fill="none" stroke="currentColor" stroke-width="2"/><path d="m20 20-3.5-3.5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
        <input type="search" placeholder="Search a circle or Lead" autocomplete="off" data-nw-q>
      </label>
      <div class="nw-chips" role="group" aria-label="Show">
        <button type="button" class="nw-chip" aria-pressed="true" data-nw-f="all">All</button>
<?php if ($mine): ?>        <button type="button" class="nw-chip" aria-pressed="false" data-nw-f="chain">Your chain</button>
<?php endif; ?>
<?php if ($withRoom): ?>        <button type="button" class="nw-chip" aria-pressed="false" data-nw-f="room">Has room</button>
<?php endif; ?>
<?php if ($openToMe): ?>        <button type="button" class="nw-chip" aria-pressed="false" data-nw-f="open">Open to you</button>
<?php endif; ?>
      </div>
      <span class="nw-folds"><button type="button" class="nw-link" data-nw-all="1">Expand all</button> · <button type="button" class="nw-link" data-nw-all="0">Collapse all</button></span>
    </div>
    <p class="nw-count" aria-live="polite" data-nw-count></p>

    <ul class="nw-tree" aria-label="The network of circles">
<?php foreach ($tree['roots'] as $r) $node($r); ?>
    </ul>
    <p class="nw-empty" data-nw-none hidden>No circle matches. <button type="button" class="nw-link" data-nw-reset>Show all circles</button></p>

    <details class="nw-how">
      <summary>How to read this</summary>
      <ul>
        <li><b>A circle sits under the circle its Lead belongs to.</b> When someone is promoted and opens a circle, it appears beneath the circle they came from.</li>
        <li><b>G1, G2…</b> is the generation: G1 circles started the chain; G2 circles grew from them, and so on.</li>
        <li><b>The dots</b> are seats. Filled dots are members; empty dots are free seats.</li>
        <li><b>Gold</b> marks your chain: your circle, every circle above it and any circle you lead.</li>
        <li><b>Only circle names, Leads and counts are shown.</b> Members are never named here. Growth must never come before the quality of formation.</li>
      </ul>
    </details>
<?php endif; ?>
  </section>

  <section id="impact" class="cm-card nw-card-wrap" aria-labelledby="nwImpH">
    <div class="nw-imphead">
      <h2 class="nw-h2" id="nwImpH">Africa 2040 Impact</h2>
      <nav class="nw-period" aria-label="Period">
        <a href="?period=year#impact"<?= $period === 'year' ? ' aria-current="page"' : '' ?>>This year</a>
        <a href="?period=all#impact"<?= $period === 'all' ? ' aria-current="page"' : '' ?>>Since the start</a>
      </nav>
    </div>
    <p class="nw-muted">Counted from records, totals only: no names, and nothing from private or Lead-only journal entries. A number below <?= $few ?> shows as "fewer than <?= $few ?>", so a small group cannot be picked out.</p>
    <dl class="nw-big">
      <div class="is-lead"><dt>Commitments kept</dt><dd><?= $num($impact['kept']) ?></dd><p>Promises made in circle and kept</p></div>
      <div class="is-lead"><dt>Community solutions</dt><dd><?= $num($impact['solutions']) ?></dd><p>Kept in the Community and Africa territories</p></div>
      <div><dt>Shared impact stories</dt><dd><?= $num($impact['stories']) ?></dd><p>Shared by members, with consent</p></div>
      <div><dt>Influence Sessions held</dt><dd><?= $num($impact['sessions']) ?></dd></div>
      <div><dt>Vanguards in circles</dt><dd><?= $num($impact['vanguards']) ?></dd><p>Today</p></div>
      <div><dt>New Leads deployed</dt><dd><?= $num($impact['deployed']) ?></dd></div>
    </dl>
<?php
$rank = static fn(array $t): int => $t['kept'] === null ? 1 : (int) $t['kept'];
$active = array_values(array_filter($impact['territories'], static fn($t) => $t['kept'] !== 0 || $t['stories'] !== 0));
$quiet = array_values(array_filter($impact['territories'], static fn($t) => $t['kept'] === 0 && $t['stories'] === 0));
usort($active, static fn($a, $b) => $rank($b) <=> $rank($a));
$maxK = max(1, ...array_map($rank, $active ?: [['kept' => 0]]));
?>
    <h3 class="nw-h3">By territory of influence</h3>
<?php if ($active): ?>
    <table class="nw-terr">
      <thead><tr><th scope="col">Territory</th><th scope="col">Commitments kept</th><th scope="col">Stories</th></tr></thead>
      <tbody>
<?php foreach ($active as $t): ?>
        <tr><th scope="row"><?= e($t['label']) ?></th>
          <td><span class="nw-tbar" aria-hidden="true"><i style="width:<?= $t['kept'] === null ? 0 : round(100 * $t['kept'] / $maxK, 1) ?>%"></i></span> <?= $num($t['kept']) ?></td>
          <td><?= $num($t['stories']) ?></td></tr>
<?php endforeach; ?>
      </tbody>
    </table>
<?php else: ?>
    <p class="nw-empty">Nothing counted for this period yet. Commitments count here once they are kept and tagged with a territory.</p>
<?php endif; ?>
<?php if ($quiet): ?>
    <p class="nw-muted">Nothing yet in <?= e(implode(', ', array_column($quiet, 'label'))) ?>.</p>
<?php endif; ?>
  </section>
</div></main>

<script>
(function () {
  var tools = document.querySelector('[data-nw-tools]'); if (!tools) return;
  tools.hidden = false;
  var tree = document.querySelector('.nw-tree'), nodes = [].slice.call(tree.querySelectorAll('.nw-node'));
  var q = tools.querySelector('[data-nw-q]'), count = document.querySelector('[data-nw-count]'), none = document.querySelector('[data-nw-none]');
  var filter = 'all';
  function fold(li, open) {
    var b = li.querySelector(':scope > .nw-card .nw-fold'), k = li.querySelector(':scope > .nw-kids');
    if (!b || !k) return;
    k.hidden = !open; b.setAttribute('aria-expanded', open ? 'true' : 'false');
    b.setAttribute('aria-label', b.getAttribute('aria-label').replace(/^(Show|Hide)/, open ? 'Hide' : 'Show'));
  }
  function apply() {
    var term = q.value.trim().toLowerCase(), any = term !== '' || filter !== 'all', shown = 0;
    nodes.forEach(function (li) {
      var hit = (!term || li.dataset.search.indexOf(term) !== -1)
        && (filter === 'all' || (filter === 'chain' && li.dataset.chain === '1') || (filter === 'room' && li.dataset.room === '1') || (filter === 'open' && li.dataset.open === '1'));
      li.classList.toggle('is-hit', any && hit); li.dataset.hit = hit ? '1' : '0';
    });
    nodes.forEach(function (li) {
      // A node stays visible when it matches or anything beneath it does, so the path to a match is kept.
      var keep = li.dataset.hit === '1' || !!li.querySelector('.nw-node[data-hit="1"]');
      li.classList.toggle('is-dim', any && !keep);
      li.hidden = any && !keep;
      if (any && keep) fold(li, true);
      if (li.dataset.hit === '1') shown++;
    });
    count.textContent = any ? (shown === 1 ? '1 circle matches' : shown + ' circles match') : '';
    none.hidden = !any || shown > 0;
  }
  q.addEventListener('input', apply);
  tools.querySelectorAll('[data-nw-f]').forEach(function (b) {
    b.addEventListener('click', function () {
      filter = b.dataset.nwF;
      tools.querySelectorAll('[data-nw-f]').forEach(function (x) { x.setAttribute('aria-pressed', x === b ? 'true' : 'false'); });
      apply();
    });
  });
  tools.querySelectorAll('[data-nw-all]').forEach(function (b) {
    b.addEventListener('click', function () { nodes.forEach(function (li) { fold(li, b.dataset.nwAll === '1'); }); });
  });
  document.querySelector('[data-nw-reset]').addEventListener('click', function () {
    q.value = ''; filter = 'all';
    tools.querySelectorAll('[data-nw-f]').forEach(function (x) { x.setAttribute('aria-pressed', x.dataset.nwF === 'all' ? 'true' : 'false'); });
    apply(); q.focus();
  });
  tree.addEventListener('click', function (e) {
    var b = e.target.closest('.nw-fold'); if (!b) return;
    fold(b.closest('.nw-node'), b.getAttribute('aria-expanded') !== 'true');
  });
  document.addEventListener('click', function (e) {
    var j = e.target.closest('[data-jump]'); if (!j) return;
    var card = document.getElementById('nw-c' + j.dataset.jump); if (!card) return;
    e.preventDefault();
    for (var li = card.parentNode; li && li !== tree; li = li.parentNode) if (li.classList && li.classList.contains('nw-node')) { li.hidden = false; fold(li, true); }
    card.scrollIntoView({ behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block: 'center' });
    card.classList.remove('is-flash'); void card.offsetWidth; card.classList.add('is-flash');
    card.setAttribute('tabindex', '-1'); card.focus({ preventScroll: true });
  });
})();
</script>

<style>
  .nw-wrap { max-width: 1040px; }
  .nw-back { margin: 18px 0 0; font-size: 14px; } .nw-back a { color: var(--muted); }
  .nw-head { margin: 10px 0 18px; } .nw-h1 { font-family: var(--serif, Georgia, serif); font-size: clamp(30px, 5vw, 44px); margin: 2px 0 8px; color: var(--ink); }
  .nw-lead { max-width: 640px; color: var(--body); font-size: 16px; line-height: 1.55; margin: 0 0 14px; }
  .nw-tabs, .nw-period { display: flex; gap: 8px; flex-wrap: wrap; }
  .nw-tabs a, .nw-period a { padding: 7px 14px; border: 1px solid var(--divider); border-radius: 999px; font-size: 13.5px; font-weight: 600; color: var(--ink); text-decoration: none; }
  .nw-tabs a:hover, .nw-period a:hover { border-color: var(--gold); }
  .nw-period a[aria-current] { background: var(--ink); color: var(--paper, #fff); border-color: var(--ink); }
  .nw-card-wrap { padding: 22px; margin: 0 0 18px; scroll-margin-top: 80px; }
  .nw-h2 { font-family: var(--serif, Georgia, serif); font-size: 24px; margin: 0 0 12px; color: var(--ink); }
  .nw-h3 { font-size: 15px; margin: 18px 0 4px; color: var(--ink); }
  .nw-muted { color: var(--muted); font-size: 13.5px; line-height: 1.5; margin: 10px 0 0; }
  .nw-empty { color: var(--muted); font-size: 14px; margin: 14px 0 0; padding: 16px; border: 1px dashed var(--divider); border-radius: 12px; text-align: center; }
  .sr-only { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }

  /* You in the network */
  .nw-you { background: linear-gradient(135deg, var(--gold-soft, #fbf3dc), var(--bg) 60%); }
  .nw-path { list-style: none; margin: 0 0 14px; padding: 0; display: flex; flex-wrap: wrap; gap: 6px; align-items: center; font-size: 14px; }
  .nw-path li { display: flex; align-items: center; gap: 6px; } .nw-path li + li::before { content: '›'; color: var(--muted); }
  .nw-path a { color: var(--ink); font-weight: 600; text-decoration: none; border-bottom: 1px dashed var(--gold); }
  .nw-mine { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 10px; margin: 0 0 14px; }
  .nw-mine div { background: var(--bg); border: 1px solid var(--divider); border-radius: 14px; padding: 12px 14px; }
  .nw-mine dt { font-size: 12px; font-weight: 700; letter-spacing: .04em; text-transform: uppercase; color: var(--muted); }
  .nw-mine dd { margin: 4px 0 0; font-size: 17px; font-weight: 800; color: var(--ink); } .nw-mine p { margin: 2px 0 0; font-size: 12.5px; color: var(--muted); }
  .nw-next { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; padding: 12px 14px; border-radius: 14px; background: var(--bg); border: 1px solid var(--gold); }
  .nw-next p { margin: 0; flex: 1 1 280px; font-size: 14.5px; line-height: 1.5; color: var(--body); } .nw-next b { color: var(--ink); }
  .nw-next-acts { display: flex; gap: 8px; flex-wrap: wrap; }
  .nw-btn { font: inherit; font-size: 14px; font-weight: 700; padding: 9px 14px; border-radius: 999px; cursor: pointer; }
  .nw-btn--ghost { background: transparent; border: 1px solid var(--divider); color: var(--ink); } .nw-btn--ghost:hover { border-color: var(--gold); }

  /* Network */
  .nw-stats, .nw-big { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 10px; margin: 0 0 16px; }
  .nw-stats div, .nw-big div { background: var(--surface-2); border-radius: 14px; padding: 14px 16px; }
  .nw-big div.is-lead { background: var(--gold-soft, #fbf3dc); }
  .nw-stats dt, .nw-big dt { font-size: 12px; font-weight: 700; letter-spacing: .04em; text-transform: uppercase; color: var(--muted); }
  .nw-stats dd, .nw-big dd { margin: 4px 0 0; font-size: 28px; font-weight: 800; color: var(--ink); font-variant-numeric: tabular-nums; }
  .nw-big p { margin: 4px 0 0; font-size: 12px; color: var(--muted); }
  .nw-few { font-size: 14px; font-weight: 600; color: var(--muted); }
  .nw-hl { list-style: none; margin: 0 0 16px; padding: 0; display: grid; gap: 6px; }
  .nw-hl li { position: relative; padding-left: 20px; font-size: 14.5px; line-height: 1.5; color: var(--body); }
  .nw-hl li::before { content: ''; position: absolute; left: 4px; top: .55em; width: 8px; height: 8px; border-radius: 50%; background: var(--gold); }
  .nw-gens { display: grid; gap: 6px; margin: 0 0 16px; }
  .nw-genrow { display: grid; grid-template-columns: 110px minmax(0, 1fr) auto; gap: 10px; align-items: center; font-size: 13.5px; }
  .nw-genl { font-weight: 700; color: var(--ink); } .nw-genn { color: var(--muted); font-size: 12.5px; white-space: nowrap; }
  .nw-genbar, .nw-tbar { display: block; height: 8px; border-radius: 999px; background: var(--surface-2); overflow: hidden; } .nw-tbar { display: inline-block; width: 90px; vertical-align: middle; margin-right: 6px; }
  .nw-genbar i, .nw-tbar i { display: block; height: 100%; background: var(--gold); border-radius: 999px; }

  .nw-tools { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; margin: 4px 0 6px; padding-top: 14px; border-top: 1px solid var(--divider); }
  .nw-search { flex: 1 1 220px; display: flex; align-items: center; gap: 8px; border: 1px solid var(--divider); border-radius: 999px; padding: 0 14px; color: var(--muted); background: var(--bg); }
  .nw-search:focus-within { border-color: var(--gold); box-shadow: 0 0 0 3px var(--gold-soft); }
  .nw-search input { flex: 1; border: 0; outline: 0; background: transparent; font: inherit; font-size: 14.5px; padding: 9px 0; color: var(--ink); min-width: 0; }
  .nw-chips { display: flex; gap: 6px; flex-wrap: wrap; }
  .nw-chip { font: inherit; font-size: 13px; font-weight: 600; padding: 6px 12px; border-radius: 999px; border: 1px solid var(--divider); background: var(--bg); color: var(--ink); cursor: pointer; }
  .nw-chip[aria-pressed="true"] { background: var(--ink); color: var(--paper, #fff); border-color: var(--ink); }
  .nw-folds { font-size: 13px; color: var(--muted); margin-left: auto; }
  .nw-link { font: inherit; background: none; border: 0; padding: 0; color: var(--ink); text-decoration: underline; text-decoration-color: var(--gold); text-underline-offset: 3px; cursor: pointer; }
  .nw-count { min-height: 1em; margin: 4px 0 0; font-size: 13px; color: var(--muted); }

  .nw-tree, .nw-kids { list-style: none; margin: 0; padding: 0; }
  .nw-tree { margin-top: 8px; display: grid; gap: 12px; }
  .nw-kids { margin: 10px 0 0 22px; padding-left: 18px; border-left: 2px solid var(--divider); display: grid; gap: 10px; }
  .nw-node[hidden], .nw-kids[hidden] { display: none; }
  .nw-node.is-chain > .nw-kids { border-left-color: var(--gold); }
  .nw-kids > .nw-node { position: relative; } .nw-kids > .nw-node::before { content: ''; position: absolute; left: -18px; top: 30px; width: 16px; height: 2px; background: var(--divider); }
  .nw-node.is-chain > .nw-card { border-color: var(--gold); box-shadow: 0 0 0 3px var(--gold-soft); }
  .nw-node.is-hit > .nw-card { border-color: var(--ink); }
  .nw-card { display: grid; grid-template-columns: 40px minmax(0, 1fr) auto; gap: 12px; align-items: center; border: 1px solid var(--divider); border-radius: 14px; padding: 12px 14px; background: var(--bg); scroll-margin: 100px; }
  .nw-card.is-flash { animation: nwFlash 1.6s ease-out; }
  @keyframes nwFlash { 0%, 30% { box-shadow: 0 0 0 6px var(--gold); } 100% { box-shadow: 0 0 0 3px var(--gold-soft); } }
  .nw-av { width: 40px; height: 40px; border-radius: 50%; display: grid; place-items: center; font-size: 14px; font-weight: 800; color: #fff; background: hsl(var(--h) 45% 42%); }
  .nw-body { display: grid; gap: 2px; min-width: 0; } .nw-name { color: var(--ink); font-size: 15px; } .nw-meta { color: var(--muted); font-size: 13px; }
  .nw-tag { display: inline-block; margin-left: 6px; padding: 1px 8px; border-radius: 999px; background: var(--gold); color: #1a1407; font-size: 11px; font-weight: 800; vertical-align: 1px; }
  .nw-tag--open { background: transparent; color: var(--ink); border: 1.5px solid var(--gold); }
  .nw-facts { display: flex; flex-wrap: wrap; gap: 4px 14px; align-items: center; margin-top: 4px; }
  .nw-seats { display: flex; align-items: center; gap: 3px; } .nw-seats i { width: 9px; height: 9px; border-radius: 50%; border: 1.5px solid var(--divider); } .nw-seats i.on { background: var(--gold-deep); border-color: var(--gold-deep); }
  .nw-seats em { font-style: normal; font-size: 12px; color: var(--muted); margin-left: 4px; }
  .nw-reach { font-size: 12px; color: var(--muted); }
  .nw-side { display: flex; flex-direction: column; align-items: flex-end; gap: 6px; }
  .nw-gen { font-size: 11px; font-weight: 800; color: var(--muted); border: 1px solid var(--divider); border-radius: 8px; padding: 3px 7px; }
  .nw-fold { font: inherit; font-size: 12px; font-weight: 700; color: var(--ink); background: var(--surface-2); border: 0; border-radius: 999px; padding: 4px 10px; cursor: pointer; }
  .nw-fold span { display: inline-block; transition: transform .15s; } .nw-fold[aria-expanded="false"] span { transform: rotate(-90deg); }
  .nw-how { margin-top: 16px; border-top: 1px solid var(--divider); padding-top: 12px; font-size: 14px; color: var(--body); }
  .nw-how summary { cursor: pointer; font-weight: 700; color: var(--ink); }
  .nw-how ul { margin: 10px 0 0; padding-left: 18px; display: grid; gap: 6px; line-height: 1.5; }

  /* Impact */
  .nw-imphead { display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; } .nw-imphead .nw-h2 { margin: 0; }
  .nw-terr { width: 100%; border-collapse: collapse; margin-top: 6px; font-size: 14px; }
  .nw-terr th, .nw-terr td { text-align: left; padding: 9px 6px; border-top: 1px solid var(--divider); font-variant-numeric: tabular-nums; }
  .nw-terr thead th { font-size: 12px; text-transform: uppercase; letter-spacing: .04em; color: var(--muted); border-top: 0; }
  .nw-terr tbody th { font-weight: 600; color: var(--ink); }
  @media (max-width: 640px) {
    .nw-card-wrap { padding: 16px; } .nw-kids { margin-left: 8px; padding-left: 12px; } .nw-kids > .nw-node::before { left: -12px; width: 10px; }
    .nw-genrow { grid-template-columns: 1fr auto; } .nw-genbar { grid-column: 1 / -1; grid-row: 2; }
    .nw-tbar { width: 50px; } .nw-folds { margin-left: 0; }
    .nw-card { grid-template-columns: 34px minmax(0, 1fr) auto; gap: 10px; padding: 10px 12px; } .nw-av { width: 34px; height: 34px; font-size: 12.5px; }
    .nw-next-acts { width: 100%; } .nw-next-acts > * { flex: 1; text-align: center; }
  }
  @media (prefers-reduced-motion: reduce) { .nw-card.is-flash { animation: none; } .nw-fold span { transition: none; } }
</style>
<?php render_footer();
