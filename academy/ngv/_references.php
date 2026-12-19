<?php
/* academy/ngv/_references.php — one application's referees, for staff
   (lib/NgvReferees.php). Expects $refList (rows) and $e. Buttons use the
   console's data-act handler: ref_resend, ref_offline. */
$rfSum = NgvReferees::summary($refList);
?>
<details class="refs"<?= $rfSum['concern'] ? ' open' : '' ?>>
  <summary class="sub"><?= $rfSum['concern'] ? '<b style="color:#b4231a">⚠ ' : '' ?>References: <?= $e($rfSum['line']) ?><?= $rfSum['concern'] ? '</b>' : '' ?></summary>
  <?php if (!$refList): ?><p class="sub">This application named no referees (it was sent before referees were asked).</p><?php endif; ?>
  <?php foreach ($refList as $rf): $rs = (string) $rf['status']; $ans = json_decode((string) ($rf['response'] ?? ''), true) ?: []; ?>
  <div class="ref" data-ref-row="<?= (int) $rf['id'] ?>" style="border-top:1px solid #eee;padding:6px 0">
    <b><?= $e((string) $rf['name']) ?></b> <span class="sub">· <?= $e((string) $rf['relationship']) ?><?= $rf['organisation'] !== '' ? ' · ' . $e((string) $rf['organisation']) : '' ?> · <?= $e((string) $rf['email']) ?> · <?= $e((string) $rf['phone']) ?></span><br>
    <span class="sub"><?= $e(NgvReferees::STATUSES[$rs] ?? $rs) ?><?= $rs === 'requested' ? ' ' . $e(substr((string) $rf['requested_at'], 0, 10)) . ' · link sent ' . (int) $rf['requests'] . ' of ' . NgvReferees::MAX_SENDS . ' times' : '' ?><?= in_array($rs, ['received', 'declined'], true) ? ' ' . $e(substr((string) $rf['responded_at'], 0, 10)) : '' ?></span>
    <?php if ((int) $rf['concern'] === 1): ?> <b style="color:#b4231a">raises a concern</b><?php endif; ?>
    <?php if ($rs === 'received' && isset($ans['offline'])): ?>
      <p class="sub">Given <?= $e((string) $ans['offline']) ?>, taken by <?= $e((string) ($ans['taken_by'] ?? '')) ?>: “<?= $e((string) ($ans['summary'] ?? '')) ?>”</p>
    <?php elseif ($rs === 'received'): ?>
      <ul class="sub" style="margin:4px 0 0 18px;padding:0">
        <li><?= $e(NgvReferees::CAPACITY[$ans['capacity'] ?? ''] ?? '') ?>, known <?= (int) ($ans['known_years'] ?? 0) ?> year(s)<?= ($ans['related'] ?? '') === 'yes' ? ' — <b>a relative</b>' : '' ?></li>
        <li>Honest and trustworthy: <b><?= $e((string) ($ans['honest'] ?? '')) ?></b><?= ($ans['honest_detail'] ?? '') !== '' ? ' — ' . $e((string) $ans['honest_detail']) : '' ?></li>
        <li><?php $rr = []; foreach (NgvReferees::TRAITS as $tk => $tl) $rr[] = $tl . ': ' . (NgvReferees::RATINGS[$ans['ratings'][$tk] ?? ''] ?? '—'); echo $e(implode(' · ', $rr)); ?><?= ($ans['ratings_reason'] ?? '') !== '' ? '<br>Why: ' . $e((string) $ans['ratings_reason']) : '' ?></li>
        <li>Safeguarding: <b><?= $e((string) ($ans['safeguarding'] ?? '')) ?></b><?= ($ans['safeguarding_detail'] ?? '') !== '' ? ' — ' . $e((string) $ans['safeguarding_detail']) : '' ?> · Disciplinary: <b><?= $e((string) ($ans['disciplinary'] ?? '')) ?></b><?= ($ans['disciplinary_detail'] ?? '') !== '' ? ' — ' . $e((string) $ans['disciplinary_detail']) : '' ?></li>
        <li>Recommendation: <b><?= $e(NgvReferees::RECOMMEND[$ans['recommend'] ?? ''] ?? '') ?></b><?= ($ans['comments'] ?? '') !== '' ? ' — ' . $e((string) $ans['comments']) : '' ?></li>
        <li>Signed: <?= $e(trim((string) ($ans['signed_name'] ?? '') . ', ' . (string) ($ans['signed_position'] ?? '') . ', ' . (string) ($ans['signed_org'] ?? ''), ', ')) ?> · <?= $e((string) ($ans['signed_phone'] ?? '')) ?></li>
      </ul>
    <?php elseif ($rs === 'declined'): ?>
      <p class="sub">Declined<?= ($ans['declined_reason'] ?? '') !== '' ? ': “' . $e((string) $ans['declined_reason']) . '”' : '' ?>. Ask the applicant for another referee.</p>
    <?php else: ?>
      <span style="display:inline-flex;gap:6px;margin-top:4px">
        <?php if ((int) $rf['requests'] < NgvReferees::MAX_SENDS): ?><button class="btn sm" data-act="ref_resend" data-ref="<?= (int) $rf['id'] ?>"><?= $rs === 'named' ? 'Send the link' : 'Send the link again' ?></button><?php endif; ?>
        <button class="btn sm" data-act="ref_offline" data-ref="<?= (int) $rf['id'] ?>">Record one given on paper or by phone</button>
      </span>
    <?php endif; ?>
  </div>
  <?php endforeach; ?>
</details>
