<?php
/**
 * The programme clock, for the vanguard's dashboard and the staff console:
 * how far through their twelve months ON the programme somebody is, the time
 * that did not count and why, and the end it gives (NgvClock).
 *
 * Expects $clk = NgvMember::programmeWindow($p) and $clkFor = 'self' | 'staff'.
 * Optional $clkAllowance = NgvClock::allowanceLeft($p).
 */
declare(strict_types=1);
if (empty($clk) || (string) ($clk['start'] ?? '') === '') return;
$clkE = static fn($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$clkD = static fn(string $d): string => $d === '' ? '—' : date('j M Y', (int) strtotime($d . ' 12:00:00'));
$clkNow = [
    'suspended' => ['Suspended — this time does not count', 'red'],
    'leave'     => ['On approved leave', 'gold'],
    'paused'    => ['Paused — this time does not count', 'gold'],
    'withdrawn' => ['Withdrawn', 'red'],
    'completed' => ['Completed', 'green'],
    'active'    => ['On the programme', 'green'],
][(string) ($clk['now'] ?? 'active')] ?? ['On the programme', 'green'];
$clkSelf = ($clkFor ?? 'self') === 'self';
static $clkStyled = false;
if (!$clkStyled): $clkStyled = true; ?>
<style>
.ngv-clock{margin:12px 0}
.ngv-clock-head{display:flex;flex-wrap:wrap;gap:8px;align-items:center;justify-content:space-between;margin-bottom:6px}
.ngv-clock-bar{height:8px;border-radius:8px;background:rgba(127,127,127,.2);overflow:hidden;margin:0 0 10px}
.ngv-clock-bar i{display:block;height:100%;background:#c8962e}
.ngv-clock .ngv-facts{display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:10px;margin:0}
.ngv-clock .ngv-facts dt{font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.06em;opacity:.7}
.ngv-clock .ngv-facts dd{margin:2px 0 0}
.ngv-clock .pchip{display:inline-block;padding:2px 9px;border-radius:999px;font-size:12px;font-weight:700;background:rgba(127,127,127,.15)}
.ngv-clock .pchip--green{background:#e3f4e8;color:#1d6b35}.ngv-clock .pchip--gold{background:#fff3d6;color:#7a5a12}.ngv-clock .pchip--red{background:#fdecec;color:#a52a24}
.ngv-clock .ngv-fine{font-size:12.5px;opacity:.8}
</style>
<?php endif; ?>
<div class="ngv-clock" data-clock>
  <div class="ngv-clock-head">
    <span class="pchip pchip--<?= $clkE($clkNow[1]) ?>"><?= $clkE($clkNow[0]) ?></span>
    <span class="ngv-fine"><?= (int) $clk['served'] ?> of <?= (int) $clk['required'] ?> programme days served</span>
  </div>
  <div class="ngv-clock-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= (int) $clk['percent'] ?>" aria-label="Programme completed"><i style="width:<?= (int) $clk['percent'] ?>%"></i></div>
  <dl class="ngv-facts">
    <div><dt>Started</dt><dd><?= $clkE($clkD((string) $clk['start'])) ?></dd></div>
    <div><dt>Standard end</dt><dd><?= $clkE($clkD((string) $clk['standardEnd'])) ?></dd></div>
    <div><dt><?= (string) $clk['completedOn'] !== '' ? 'Completed' : ($clk['elapsed'] ? 'Ended' : 'Expected end') ?></dt>
        <dd><b><?= $clkE($clkD((string) ($clk['completedOn'] ?: $clk['end']))) ?></b><?php if (!$clk['elapsed'] && (string) $clk['completedOn'] === ''): ?> <span class="ngv-fine">· <?= (int) $clk['daysLeft'] ?> day<?= (int) $clk['daysLeft'] === 1 ? '' : 's' ?> to go</span><?php endif; ?></dd></div>
    <?php if ((int) $clk['awayDays'] > 0): ?>
    <div><dt>Time that did not count</dt><dd><?= (int) $clk['awayDays'] ?> day<?= (int) $clk['awayDays'] === 1 ? '' : 's' ?> <span class="ngv-fine">(<?= $clkE(NgvClock::reasonText((array) $clk['away'])) ?>)</span></dd></div>
    <?php endif; ?>
    <?php if ((int) $clk['leaveCounted'] > 0): ?>
    <div><dt>Leave counted as time on</dt><dd><?= (int) $clk['leaveCounted'] ?> day<?= (int) $clk['leaveCounted'] === 1 ? '' : 's' ?></dd></div>
    <?php endif; ?>
    <?php if (!empty($clk['leave'])): ?>
    <div><dt>Current leave</dt><dd><?= $clkE(NgvClock::LEAVE_KINDS[NgvClock::kindOf((array) $clk['leave'])]['label']) ?> until <?= $clkE($clkD((string) $clk['leave']['to'])) ?></dd></div>
    <?php endif; ?>
  </dl>
  <?php if (!empty($clk['override'])): ?><p class="ngv-fine">The end date was set by the programme team for <?= $clkSelf ? 'you' : 'this person' ?>.</p>
  <?php elseif ((string) $clk['end'] !== (string) $clk['standardEnd']): ?><p class="ngv-fine">The end moved from <?= $clkE($clkD((string) $clk['standardEnd'])) ?> because time suspended, paused, away without word, or on leave beyond its agreed terms does not count towards the twelve months. Fees still follow the standard year.</p><?php endif; ?>
  <?php if (!empty($clkAllowance)): ?>
  <p class="ngv-fine">Leave that still counts as time on the programme this year:
    <?php $bits = []; foreach ($clkAllowance as $k => $n) if ((int) (NgvClock::LEAVE_KINDS[$k]['counted'] ?? 0) > 0) $bits[] = $clkE(NgvClock::LEAVE_KINDS[$k]['label']) . ' ' . (int) $n . ' day' . ((int) $n === 1 ? '' : 's'); echo implode(' · ', $bits); ?>.
    <?php if ($clkSelf): ?><a href="/gate-pass#h_away">Ask for leave</a><?php endif; ?></p>
  <?php endif; ?>
</div>
