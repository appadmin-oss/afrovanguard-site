<?php
/**
 * verify.afrovanguard.org.ng — check any document the Afrovanguard family issues
 * (lib/VerifyHub.php, ADR 0038). The subdomain's every path lands here
 * (.htaccess): /<CODE> or /<CODE>.<extra>. Also /verify/?code=… on the main site.
 * ?format=json (or Accept: application/json) answers in JSON for scanners.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';
require_once AV_ROOT . '/lib/partials.php';

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
$raw = (string) ($_GET['code'] ?? '');
if ($raw === '' && isset($_GET['q'])) $raw = (string) $_GET['q'];
$raw = mb_substr(trim($raw), 0, 400);
$c = $raw !== '' ? VerifyHub::check($raw) : ['result' => 'empty'];

$wantsJson = ($_GET['format'] ?? '') === 'json' || str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
if ($wantsJson) {
    if (($c['result'] ?? '') === 'limited') json_out(['ok' => false, 'result' => 'limited'], 429);
    $out = ['ok' => true] + array_intersect_key($c, array_flip(['result', 'status', 'issuer', 'kind', 'holder', 'title', 'issued_on', 'revoked_on', 'facts', 'code', 'url']));
    json_out($out, 200);
}
if (($c['result'] ?? '') === 'limited') http_response_code(429);
elseif (in_array($c['result'] ?? '', ['not_found', 'bad_code'], true)) http_response_code(404);

$status = (string) ($c['status'] ?? '');
$label = ['valid' => 'Valid', 'revoked' => 'Revoked', 'void' => 'Void', 'superseded' => 'Replaced by a newer document'][$status] ?? '';
$headline = match ($c['result']) {
    'found' => $status === 'valid' ? 'Document verified' : ($status === 'superseded' ? 'Document replaced' : 'Document withdrawn'),
    'not_found' => 'No document matches', 'bad_code' => 'That code is not one of ours',
    'unavailable' => 'Could not check right now', 'limited' => 'Too many checks', default => 'Verify a document',
};
$fmt = static fn(string $d) => $d !== '' && strtotime($d) ? date('j F Y', strtotime($d)) : '';

render_head(['title' => $headline . ' · Afrovanguard verification', 'desc' => 'Check that a certificate, letter, receipt or card from Afrovanguard, the Academy, NGV, NextGen Genius or CACENTRE is genuine.',
             'robots' => 'noindex', 'css' => ['/assets/site/verify.css']]);
render_nav('');
?>
<main id="main" tabindex="-1" class="vh">
  <section class="vh-card" aria-labelledby="vh-h">
    <p class="vh-eyebrow">Afrovanguard verification</p>
    <h1 id="vh-h"><?= e($headline) ?></h1>
<?php if ($c['result'] === 'found'): ?>
    <div class="vh-result vh-result--<?= e($status) ?>" role="status">
      <p class="vh-badge"><span aria-hidden="true"><?= $status === 'valid' ? '✓' : '!' ?></span> <?= e($label) ?><?= $c['revoked_on'] !== '' ? ' on ' . e($fmt((string) $c['revoked_on'])) : '' ?></p>
      <p class="vh-lead"><?php if ($status === 'valid'): ?>This <?= e(mb_strtolower((string) $c['kind'])) ?> was issued by <strong><?= e((string) $c['issuer']) ?></strong> and still stands.<?php elseif ($status === 'superseded'): ?>This <?= e(mb_strtolower((string) $c['kind'])) ?> was issued by <strong><?= e((string) $c['issuer']) ?></strong> and later replaced. Ask the holder for the newer one.<?php else: ?>This <?= e(mb_strtolower((string) $c['kind'])) ?> was issued by <strong><?= e((string) $c['issuer']) ?></strong> but is no longer valid. Do not rely on it.<?php endif; ?></p>
      <dl class="vh-dl">
        <div><dt>Document</dt><dd><?= e((string) $c['kind']) ?></dd></div>
        <?php if ($c['title'] !== ''): ?><div><dt>About</dt><dd><?= e((string) $c['title']) ?></dd></div><?php endif; ?>
        <?php if ($c['holder'] !== ''): ?><div><dt>Issued to</dt><dd><?= e((string) $c['holder']) ?></dd></div><?php endif; ?>
        <?php if ($c['issued_on'] !== ''): ?><div><dt>Issued</dt><dd><?= e($fmt((string) $c['issued_on'])) ?></dd></div><?php endif; ?>
        <?php foreach ((array) $c['facts'] as $f): ?><div><dt><?= e((string) $f[0]) ?></dt><dd><?= e((string) $f[1]) ?></dd></div><?php endforeach; ?>
        <div><dt>Code</dt><dd class="av-num"><?= e((string) $c['code']) ?></dd></div>
      </dl>
      <p class="vh-note">Compare these details with the paper you were shown. If any differ, the paper has been altered.</p>
    </div>
<?php elseif ($c['result'] !== 'empty'): ?>
    <p class="vh-msg" role="status"><?= e(match ($c['result']) {
        'not_found' => 'Nothing we issued has that code' . (str_contains($raw, '.') || preg_match('/^(NGV|NGVR|CAC|PS)-/i', (string) ($c['code'] ?? '')) ? ', or the check part after it is wrong' : '') . '. Check it was typed exactly as printed, or scan the QR code on the document.',
        'bad_code' => 'Codes start with AV-, AVP-, AVC-, AVR-, AVD-, AVQR-, NGV-, NGVR-, NGG-, NGGV-, NGGS-, MEMQR-, CAC- or PS-. You can also paste the whole link printed on the document.',
        'unavailable' => 'The system that issued this document did not answer. Try again in a few minutes.',
        'limited' => 'Too many checks from this connection. Try again in a few minutes.',
        default => '',
    }) ?></p>
<?php endif; ?>
    <form class="vh-form" method="get" action="<?= str_starts_with(strtolower((string) ($_SERVER['HTTP_HOST'] ?? '')), 'verify.') ? '/' : '/verify/' ?>">
      <label for="vh-code">Code or link from the document</label>
      <div class="vh-row">
        <input id="vh-code" name="code" value="<?= e($raw) ?>" placeholder="e.g. AVR-1A2B3C4D5E" autocomplete="off" spellcheck="false" autocapitalize="characters" required>
        <button class="btn btn-primary" type="submit">Check document</button>
      </div>
    </form>
    <details class="vh-what">
      <summary>What can be checked here</summary>
      <ul>
        <li><b>Afrovanguard</b>: commitment certificates, volunteer reference letters, member cards and registered letters.</li>
        <li><b>Afrovanguard Academy</b>: course and programme certificates.</li>
        <li><b>NGV</b>: certificates and receipts.</li>
        <li><b>NextGen Genius</b>: certificates, receipts, invoices and member cards.</li>
        <li><b>CACENTRE</b>: certificates of service, payslips and registered letters.</li>
      </ul>
      <p>A check shows only what the document says and whether it still stands. Nothing else about the holder is shared.</p>
    </details>
  </section>
</main>
<?php render_footer(); ?>
