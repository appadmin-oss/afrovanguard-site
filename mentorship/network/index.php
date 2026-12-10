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
$mine = array_flip(CircleNetwork::chainOf($uid, $tree));
$place = Circles::placeOf($uid);
$myCircle = $place && $place['status'] === 'active' ? (int) $place['circle_id'] : 0;
$period = (string) ($_GET['period'] ?? 'year') === 'all' ? 'all' : 'year';
$impact = CircleNetwork::impact($period === 'all' ? '' : date('Y') . '-01-01');
$size = Circles::size();
$num = static fn (?int $n): string => $n === null ? '<span class="nw-few" title="Fewer than ' . CircleNetwork::MIN_COUNT . ', hidden so no small group can be picked out">fewer than ' . CircleNetwork::MIN_COUNT . '</span>' : number_format($n);
$c = $tree['circles'];
$totMembers = array_sum(array_column($c, 'members'));
$totLeads = count(array_unique(array_column($c, 'lead_id')));
$hue = static fn (string $n): int => (int) (hexdec(substr(md5($n), 0, 6)) % 360);
$initials = static function (string $n): string {
    $p = preg_split('/\s+/', trim($n)) ?: [];
    return mb_strtoupper(mb_substr($p[0] ?? '?', 0, 1) . (count($p) > 1 ? mb_substr((string) end($p), 0, 1) : ''));
};

/** One circle and, beneath it, the circles its members lead. */
$node = static function (int $id) use (&$node, $c, $mine, $myCircle, $size, $hue, $initials): void {
    $n = $c[$id];
    $cls = 'nw-node' . (isset($mine[$id]) ? ' is-chain' : '') . ($id === $myCircle ? ' is-mine' : '');
    $kids = $n['children'];
    ?>
    <li class="<?= $cls ?>">
      <div class="nw-card" id="nw-c<?= $id ?>">
        <span class="nw-av" style="--h:<?= $hue($n['lead_name']) ?>" aria-hidden="true"><?= e($initials($n['lead_name'])) ?></span>
        <div class="nw-body">
          <b class="nw-name"><?= e($n['name']) ?><?php if ($id === $myCircle): ?> <span class="nw-tag">Your circle</span><?php endif; ?></b>
          <span class="nw-meta">Led by <?= e($n['lead_name']) ?> · <?= e($n['level_label']) ?></span>
          <span class="nw-seats" role="img" aria-label="<?= (int) $n['members'] ?> of <?= $size ?> members"><?php for ($i = 0; $i < $size; $i++): ?><i class="<?= $i < $n['members'] ? 'on' : '' ?>"></i><?php endfor; ?><em><?= (int) $n['members'] ?>/<?= $size ?></em></span>
        </div>
        <span class="nw-gen" title="Generation <?= (int) $n['generation'] ?>">G<?= (int) $n['generation'] ?></span>
      </div>
<?php if ($kids): ?>
      <ul class="nw-kids" aria-label="Circles led from <?= e($n['name']) ?>">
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
    <p class="nw-lead">One Circle Lead raises five; each of them, in time, leads five more. This is the chain as it stands today: every open circle, under the circle its Lead belongs to.</p>
    <nav class="nw-tabs" aria-label="On this page"><a href="#network">COI Network</a><a href="#impact">Africa 2040 Impact</a></nav>
  </header>

  <section id="network" class="cm-card nw-card-wrap" aria-labelledby="nwNetH">
    <h2 class="nw-h2" id="nwNetH">COI Network</h2>
    <dl class="nw-stats">
      <div><dt>Circles</dt><dd><?= count($c) ?></dd></div>
      <div><dt>Circle Leads</dt><dd><?= $totLeads ?></dd></div>
      <div><dt>Members in circles</dt><dd><?= $totMembers ?></dd></div>
      <div><dt>Generations</dt><dd><?= count($tree['generations']) ?></dd></div>
    </dl>
<?php if (!$c): ?>
    <p class="nw-muted">No circles are open yet. The first ones appear here as soon as a Lead opens one.</p>
<?php else: $maxG = max(array_column($tree['generations'], 'circles')); ?>
    <div class="nw-gens" role="list" aria-label="Circles in each generation">
<?php foreach ($tree['generations'] as $g => $row): ?>
      <div class="nw-genrow" role="listitem"><span class="nw-genl">Generation <?= (int) $g ?></span>
        <span class="nw-genbar"><i style="width:<?= round(100 * $row['circles'] / max(1, $maxG), 1) ?>%"></i></span>
        <span class="nw-genn"><?= (int) $row['circles'] ?> circle<?= $row['circles'] === 1 ? '' : 's' ?> · <?= (int) $row['members'] ?> member<?= $row['members'] === 1 ? '' : 's' ?></span></div>
<?php endforeach; ?>
    </div>
<?php if ($mine): ?>    <p class="nw-muted nw-key"><span class="nw-keydot" aria-hidden="true"></span> Gold marks your chain: your circle and every circle above it.</p>
<?php endif; ?>
    <ul class="nw-tree" aria-label="The network of circles">
<?php foreach ($tree['roots'] as $r) $node($r); ?>
    </ul>
    <p class="nw-muted">Only circle names, Leads and how many members are shown. Members are never named here. The framework's warning holds: growth must never come before the quality of formation.</p>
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
    <p class="nw-muted">Counted from records, totals only. No names, and nothing from private or Lead-only journal entries. A number below <?= CircleNetwork::MIN_COUNT ?> shows as "fewer than <?= CircleNetwork::MIN_COUNT ?>", so a small group cannot be picked out.</p>
    <dl class="nw-big">
      <div><dt>Commitments kept</dt><dd><?= $num($impact['kept']) ?></dd></div>
      <div><dt>Community solutions</dt><dd><?= $num($impact['solutions']) ?></dd><p>Commitments kept in the Community and Africa territories</p></div>
      <div><dt>Shared impact stories</dt><dd><?= $num($impact['stories']) ?></dd><p>Shared by members, with consent</p></div>
      <div><dt>Influence Sessions held</dt><dd><?= $num($impact['sessions']) ?></dd></div>
      <div><dt>Vanguards in circles</dt><dd><?= $num($impact['vanguards']) ?></dd><p>Today</p></div>
      <div><dt>New Leads deployed</dt><dd><?= $num($impact['deployed']) ?></dd></div>
    </dl>
<?php $maxK = max(1, ...array_map(static fn($t) => (int) ($t['kept'] ?? 0), $impact['territories'])); ?>
    <table class="nw-terr">
      <caption>By territory of influence</caption>
      <thead><tr><th scope="col">Territory</th><th scope="col">Commitments kept</th><th scope="col">Stories</th></tr></thead>
      <tbody>
<?php foreach ($impact['territories'] as $t): ?>
        <tr><th scope="row"><?= e($t['label']) ?></th>
          <td><span class="nw-tbar"><i style="width:<?= $t['kept'] === null ? 0 : round(100 * $t['kept'] / $maxK, 1) ?>%"></i></span> <?= $num($t['kept']) ?></td>
          <td><?= $num($t['stories']) ?></td></tr>
<?php endforeach; ?>
      </tbody>
    </table>
  </section>
</div></main>

<style>
  .nw-wrap { max-width: 1040px; }
  .nw-back { margin: 18px 0 0; font-size: 14px; } .nw-back a { color: var(--muted); }
  .nw-head { margin: 10px 0 18px; } .nw-h1 { font-family: var(--serif, Georgia, serif); font-size: clamp(30px, 5vw, 44px); margin: 2px 0 8px; color: var(--ink); }
  .nw-lead { max-width: 640px; color: var(--body); font-size: 16px; line-height: 1.55; margin: 0 0 14px; }
  .nw-tabs, .nw-period { display: flex; gap: 8px; flex-wrap: wrap; }
  .nw-tabs a, .nw-period a { padding: 7px 14px; border: 1px solid var(--divider); border-radius: 999px; font-size: 13.5px; font-weight: 600; color: var(--ink); text-decoration: none; }
  .nw-period a[aria-current] { background: var(--ink); color: var(--paper, #fff); border-color: var(--ink); }
  .nw-card-wrap { padding: 22px; margin: 0 0 18px; scroll-margin-top: 80px; }
  .nw-h2 { font-family: var(--serif, Georgia, serif); font-size: 24px; margin: 0 0 12px; color: var(--ink); }
  .nw-muted { color: var(--muted); font-size: 13.5px; line-height: 1.5; margin: 10px 0 0; }
  .nw-stats, .nw-big { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 10px; margin: 0 0 16px; }
  .nw-stats div, .nw-big div { background: var(--surface-2); border-radius: 14px; padding: 14px 16px; }
  .nw-stats dt, .nw-big dt { font-size: 12px; font-weight: 700; letter-spacing: .04em; text-transform: uppercase; color: var(--muted); }
  .nw-stats dd, .nw-big dd { margin: 4px 0 0; font-size: 28px; font-weight: 800; color: var(--ink); font-variant-numeric: tabular-nums; }
  .nw-big p { margin: 4px 0 0; font-size: 12px; color: var(--muted); }
  .nw-few { font-size: 14px; font-weight: 600; color: var(--muted); }
  .nw-gens { display: grid; gap: 6px; margin: 0 0 16px; }
  .nw-genrow { display: grid; grid-template-columns: 110px minmax(0, 1fr) auto; gap: 10px; align-items: center; font-size: 13.5px; }
  .nw-genl { font-weight: 700; color: var(--ink); } .nw-genn { color: var(--muted); font-size: 12.5px; white-space: nowrap; }
  .nw-genbar, .nw-tbar { display: block; height: 8px; border-radius: 999px; background: var(--surface-2); overflow: hidden; } .nw-tbar { display: inline-block; width: 90px; vertical-align: middle; margin-right: 6px; }
  .nw-genbar i, .nw-tbar i { display: block; height: 100%; background: var(--gold); border-radius: 999px; }
  .nw-key { display: flex; align-items: center; gap: 8px; } .nw-keydot { width: 12px; height: 12px; border-radius: 4px; background: var(--gold); }
  .nw-tree, .nw-kids { list-style: none; margin: 0; padding: 0; }
  .nw-tree { margin-top: 14px; display: grid; gap: 12px; }
  .nw-kids { margin: 10px 0 0 22px; padding-left: 18px; border-left: 2px solid var(--divider); display: grid; gap: 10px; }
  .nw-node.is-chain > .nw-kids { border-left-color: var(--gold); }
  .nw-kids > .nw-node { position: relative; } .nw-kids > .nw-node::before { content: ''; position: absolute; left: -18px; top: 28px; width: 16px; height: 2px; background: var(--divider); }
  .nw-node.is-chain > .nw-card { border-color: var(--gold); box-shadow: 0 0 0 3px var(--gold-soft); }
  .nw-card { display: grid; grid-template-columns: 40px minmax(0, 1fr) auto; gap: 12px; align-items: center; border: 1px solid var(--divider); border-radius: 14px; padding: 12px 14px; background: var(--bg); }
  .nw-av { width: 40px; height: 40px; border-radius: 50%; display: grid; place-items: center; font-size: 14px; font-weight: 800; color: #fff; background: hsl(var(--h) 45% 42%); }
  .nw-body { display: grid; gap: 2px; min-width: 0; } .nw-name { color: var(--ink); font-size: 15px; } .nw-meta { color: var(--muted); font-size: 13px; }
  .nw-tag { display: inline-block; margin-left: 6px; padding: 1px 8px; border-radius: 999px; background: var(--gold); color: #1a1407; font-size: 11px; font-weight: 800; vertical-align: 1px; }
  .nw-seats { display: flex; align-items: center; gap: 3px; margin-top: 4px; } .nw-seats i { width: 9px; height: 9px; border-radius: 50%; border: 1.5px solid var(--divider); } .nw-seats i.on { background: var(--gold-deep); border-color: var(--gold-deep); }
  .nw-seats em { font-style: normal; font-size: 11.5px; color: var(--muted); margin-left: 4px; }
  .nw-gen { font-size: 11px; font-weight: 800; color: var(--muted); border: 1px solid var(--divider); border-radius: 8px; padding: 3px 7px; }
  .nw-imphead { display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; } .nw-imphead .nw-h2 { margin: 0; }
  .nw-terr { width: 100%; border-collapse: collapse; margin-top: 6px; font-size: 14px; }
  .nw-terr caption { text-align: left; font-weight: 700; color: var(--ink); padding: 6px 0 8px; }
  .nw-terr th, .nw-terr td { text-align: left; padding: 9px 6px; border-top: 1px solid var(--divider); font-variant-numeric: tabular-nums; }
  .nw-terr thead th { font-size: 12px; text-transform: uppercase; letter-spacing: .04em; color: var(--muted); border-top: 0; }
  .nw-terr tbody th { font-weight: 600; color: var(--ink); }
  @media (max-width: 640px) {
    .nw-card-wrap { padding: 16px; } .nw-kids { margin-left: 8px; padding-left: 12px; } .nw-kids > .nw-node::before { left: -12px; width: 10px; }
    .nw-genrow { grid-template-columns: 1fr auto; } .nw-genbar { grid-column: 1 / -1; grid-row: 2; }
    .nw-tbar { width: 50px; }
  }
</style>
<?php render_footer();
