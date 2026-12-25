<?php
/**
 * portal/views/exchange.php — Exchange: members' needs and offers, matched by skill and
 * checked by staff before anyone sees them, Love Exchange's checked needs, and the
 * members' business directory (lib/MemberExchange.php, ADR 0127). Hook: #exchangeApp
 * (portal/exchange.js).
 */
declare(strict_types=1);
$exUid = (int) ($u['id'] ?? 0);
$exMine = $exBoard = $exBiz = $exLove = [];
try {
    $exMine = MemberExchange::mine($exUid);
    $exBoard = MemberExchange::board($exUid);
    $exBiz = MemberExchange::businesses();
    $exLove = class_exists('LoveExchangeFeed') ? LoveExchangeFeed::open() : [];
} catch (Throwable $e) { error_log('[exchange view] ' . $e->getMessage()); }
$exOpen = count(array_filter($exMine, static fn($p) => in_array($p['status'], ['pending', 'open'], true)));
?>
      <section class="pview avp-view avp-exchange" id="view-exchange" data-view="exchange" hidden aria-labelledby="avpExH">
        <div class="avp-view-head"><h1 class="avp-h1" id="avpExH">Exchange</h1></div>
        <p class="avp-req-intro">Ask for what you need and offer what you can. Staff check each post before members see it. No money changes hands here: for money, use <a href="#requests" data-goto="requests">Finance requests</a>.</p>
        <div class="avp-stack" id="exchangeApp" data-csrf="<?= e(av_csrf_token()) ?>">

          <section class="avp-card" aria-labelledby="exBoardH">
            <div class="pcard-head"><h2 id="exBoardH">Needs and offers</h2></div>
            <div class="pcard-body">
<?php if (!$exBoard): ?>              <p class="pcard-note">Nothing is open right now. Post the first need or offer below.</p>
<?php else: ?>
              <ul class="ex-list">
<?php foreach ($exBoard as $p): ?>
                <li class="ex-post" data-ex-post="<?= $p['id'] ?>">
                  <p class="ex-meta"><span class="ex-kind ex-kind--<?= e($p['kind']) ?>"><?= e($p['kind_label']) ?></span> <?= e($p['category_label']) ?><?= $p['skill_label'] !== '' ? ' · ' . e($p['skill_label']) : '' ?><?php if ($p['match']): ?> <span class="ex-match">Matches your skills</span><?php endif; ?></p>
                  <h3 class="ex-title"><?= e($p['title']) ?></h3>
<?php if ($p['body'] !== ''): ?>                  <p class="ex-body"><?= nl2br(e($p['body'])) ?></p>
<?php endif; ?>
                  <p class="pcard-note"><?= e($p['from']) ?><?= $p['centre'] !== '' ? ' · ' . e($p['centre']) : '' ?></p>
<?php if ($p['answered']): ?>                  <p class="pcard-note">You answered. <?= e($p['from']) ?> has your note.</p>
<?php else: ?>
                  <details class="ex-answer"><summary><?= $p['kind'] === 'need' ? 'I can help' : 'I would like this' ?></summary>
                    <form data-ex-reply="<?= $p['id'] ?>" novalidate>
                      <label class="hv-sr" for="exReply<?= $p['id'] ?>">Your note to <?= e($p['from']) ?></label>
                      <textarea id="exReply<?= $p['id'] ?>" name="body" rows="2" maxlength="<?= MemberExchange::REPLY_MAX ?>" required placeholder="How you can help, and when"></textarea>
                      <button type="submit" class="btn btn-primary btn-sm">Send my note</button>
                    </form>
                  </details>
<?php endif; ?>
                </li>
<?php endforeach; ?>
              </ul>
<?php endif; ?>
<?php if ($exLove): ?>
              <h3 class="gr-h3">Neighbours asking for help (Love Exchange)</h3>
              <p class="pcard-note">Each was checked in person by a Love Station.</p>
              <ul class="ex-love">
<?php foreach ($exLove as $n): ?>                <li><a href="<?= e($n['url']) ?>" rel="noopener" target="_blank"><?= e($n['title']) ?></a> <span class="pcard-note"><?= e($n['kind']) ?><?= $n['station'] !== '' ? ' · ' . e($n['station']) . ' Love Station' : '' ?></span></li>
<?php endforeach; ?>
              </ul>
<?php endif; ?>
            </div>
          </section>

          <section class="avp-card" aria-labelledby="exMineH">
            <div class="pcard-head"><h2 id="exMineH">My posts</h2></div>
            <div class="pcard-body">
<?php if ($exMine): ?>
              <ul class="ex-list">
<?php foreach ($exMine as $p): ?>
                <li class="ex-post">
                  <p class="ex-meta"><span class="ex-kind ex-kind--<?= e($p['kind']) ?>"><?= e($p['kind_label']) ?></span> <?= e($p['status_label']) ?></p>
                  <h3 class="ex-title"><?= e($p['title']) ?></h3>
<?php if ($p['status'] === 'declined' && $p['reason'] !== ''): ?>                  <p class="pcard-note">Why: <?= e($p['reason']) ?></p>
<?php endif; ?>
<?php foreach ($p['replies'] as $r): ?>                  <p class="ex-reply"><b><?= e($r['from']) ?></b><?= $r['centre'] !== '' ? ' <span class="pcard-note">· ' . e($r['centre']) . '</span>' : '' ?> <?= e($r['body']) ?></p>
<?php endforeach; ?>
<?php if (in_array($p['status'], ['pending', 'open'], true)): ?>                  <button type="button" class="btn btn-outline btn-sm" data-ex-close="<?= $p['id'] ?>">Close this post</button>
<?php endif; ?>
                </li>
<?php endforeach; ?>
              </ul>
<?php endif; ?>
<?php if ($exOpen < MemberExchange::OPEN_MAX): ?>
              <details class="gr-biz"<?= $exMine ? '' : ' open' ?>><summary>Post a need or an offer</summary>
                <form class="gr-form gr-form--inner" data-ex-new novalidate>
                  <label>It is <select name="kind">
<?php foreach (MemberExchange::POST_KINDS as $k => $label): ?>                    <option value="<?= e($k) ?>"><?= e($label) ?></option>
<?php endforeach; ?>                  </select></label>
                  <label>About <select name="category">
<?php foreach (MemberExchange::CATEGORIES as $k => $label): ?>                    <option value="<?= e($k) ?>"><?= e($label) ?></option>
<?php endforeach; ?>                  </select></label>
                  <label class="gr-wide">A skill it needs <span class="pcard-note">(optional: members with it are told)</span> <select name="skill"><option value="">None</option>
<?php foreach (MemberDetails::SKILLS as $k => $label): ?>                    <option value="<?= e($k) ?>"><?= e($label) ?></option>
<?php endforeach; ?>                  </select></label>
                  <label class="gr-wide">Title <input name="title" maxlength="<?= MemberExchange::TITLE[1] ?>" required placeholder="e.g. Help with my CV for a bank job" /></label>
                  <label class="gr-wide">A few lines <span class="pcard-note">(no phone numbers or links)</span> <textarea name="body" rows="3" maxlength="<?= MemberExchange::BODY_MAX ?>"></textarea></label>
                  <p class="gr-wide"><button type="submit" class="btn btn-primary">Send for checking</button></p>
                </form>
              </details>
<?php else: ?>              <p class="pcard-note">You have <?= MemberExchange::OPEN_MAX ?> posts open. Close one to post again.</p>
<?php endif; ?>
              <p class="pcard-note" data-ex-msg role="status" hidden></p>
            </div>
          </section>

          <section class="avp-card" aria-labelledby="exBizH">
            <div class="pcard-head"><h2 id="exBizH">Members’ businesses</h2></div>
            <div class="pcard-body">
              <p class="pcard-note">Businesses run by members who chose to list them. Add yours under <a href="#growth" data-goto="growth">My growth → My business</a>.</p>
<?php if ($exBiz): ?>
              <div class="ex-filter">
                <label>Sector <select data-ex-sector><option value="">All</option>
<?php foreach (array_unique(array_column($exBiz, 'sector')) as $k): ?>                  <option value="<?= e($k) ?>"><?= e(MemberDetails::SECTORS[$k] ?? $k) ?></option>
<?php endforeach; ?>                </select></label>
                <label>Find <input type="search" data-ex-find placeholder="Name or what they do" /></label>
              </div>
              <ul class="ex-biz">
<?php foreach ($exBiz as $b): ?>                <li data-sector="<?= e($b['sector']) ?>" data-text="<?= e(mb_strtolower($b['name'] . ' ' . $b['about'])) ?>"><b><?= e($b['name']) ?></b> <span class="pcard-note"><?= e($b['sector_label']) ?> · <?= e($b['owner']) ?><?= $b['centre'] !== '' ? ', ' . e($b['centre']) : '' ?></span><?php if ($b['about'] !== ''): ?><br><?= e($b['about']) ?><?php endif; ?></li>
<?php endforeach; ?>
              </ul>
              <p class="pcard-note" data-ex-none hidden>No business matches.</p>
<?php else: ?>              <p class="pcard-note">No member has listed a business yet.</p>
<?php endif; ?>
            </div>
          </section>
          <script src="<?= e(av_asset('/portal/exchange.js')) ?>" defer></script>
        </div>
      </section>
