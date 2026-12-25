<?php
/**
 * portal/year-report.php — the member's year report to print or save (lib/MemberImpact.php,
 * ADR 0128). Read-only: it shows the report issued from My growth, with its VerifyHub
 * code, and the figures as the records give them now. Only the member sees their own.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';

header('Cache-Control: no-store');
$u = LmsAuth::user();
if (!$u) { header('Location: /portal/'); exit; }
$uid = (int) $u['id'];
$year = (int) ($_GET['year'] ?? substr(Engage::hqToday(), 0, 4));
$serial = (string) Prefs::get($uid, 'year_report:' . $year, '');
$doc = $serial !== '' ? VerifyHub::registered($serial) : null;
if (!$doc || $doc['status'] !== 'valid') { header('Location: /portal/#growth'); exit; }
$f = MemberImpact::yearFigures($uid, $year);
$b = MemberImpact::badges($uid);
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>My Year <?= $year ?> · Afrovanguard</title>
<link rel="stylesheet" href="<?= e(av_asset('/assets/site/fonts.css')) ?>">
<style>
  body { font-family: "Source Sans 3", system-ui, sans-serif; color: #111827; background: #FAF9F6; margin: 0; }
  main { max-width: 720px; margin: 32px auto; background: #fff; padding: 40px 44px; border-radius: 16px; box-shadow: 0 0 0 1px rgba(17,24,39,.08); }
  h1 { font-family: "Cormorant Garamond", Georgia, serif; font-size: 2.4rem; margin: 0 0 4px; }
  .sub { color: #4B5563; margin: 0 0 28px; }
  .figs { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 14px; margin: 0 0 24px; }
  .fig { border: 1px solid rgba(17,24,39,.1); border-radius: 12px; padding: 14px 16px; }
  .fig b { display: block; font-size: 1.8rem; font-family: "Cormorant Garamond", Georgia, serif; font-variant-numeric: lining-nums; }
  .fig span { color: #4B5563; font-size: .9rem; }
  h2 { font-size: 1rem; margin: 22px 0 8px; }
  ul { margin: 0; padding-left: 20px; }
  .check { margin-top: 30px; padding-top: 16px; border-top: 1px solid rgba(17,24,39,.1); font-size: .9rem; color: #4B5563; }
  .check code { color: #111827; font-weight: 700; white-space: nowrap; }
  .print { margin: 0 auto 24px; display: block; font: inherit; font-weight: 700; padding: 10px 22px; border-radius: 999px; border: 0; background: #F3B416; color: #111827; cursor: pointer; }
  @media print { body { background: #fff; } main { box-shadow: none; margin: 0; } .print { display: none; } }
</style>
</head>
<body>
<main>
  <h1>My Year <?= $year ?></h1>
  <p class="sub"><?= e((string) $doc['holder']) ?> · Afrovanguard</p>
  <div class="figs">
    <div class="fig"><b><?= $f['steps_done'] ?> of <?= $f['steps_total'] ?></b><span>steps of engagement</span></div>
    <div class="fig"><b><?= number_format($f['lives']) ?></b><span><?= $f['lives'] === 1 ? 'life' : 'lives' ?> impacted, confirmed</span></div>
    <div class="fig"><b><?= $f['badges'] ?></b><span>value badge<?= $f['badges'] === 1 ? '' : 's' ?><?= $f['seven'] ? ': ' . e(MemberImpact::ALL_SEVEN) : '' ?></span></div>
<?php foreach ($f['letter'] as $s): ?>    <div class="fig"><b><?= e($s['n']) ?></b><span><?= e($s['label']) ?></span></div>
<?php endforeach; ?>
  </div>
<?php if ($b['badges']): ?>
  <h2>Values a mentor saw in practice</h2>
  <ul>
<?php foreach ($b['badges'] as $x): ?>    <li><?= e($x['badge']) ?> (<?= e($x['label']) ?>), since <?= e(date('j F Y', strtotime($x['since']))) ?></li>
<?php endforeach; ?>
  </ul>
<?php endif; ?>
  <p class="check">Issued by Afrovanguard from its records. Check it at <?= e(VerifyHub::base()) ?> with the code <code><?= e($serial) ?></code>: it states “<?= e((string) $doc['title']) ?>”.</p>
</main>
<button type="button" class="print" onclick="window.print()">Print or save as PDF</button>
</body>
</html>
