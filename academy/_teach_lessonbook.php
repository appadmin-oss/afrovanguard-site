<?php
/**
 * academy/_teach_lessonbook.php — the gradebook of a course graded by its
 * lessons (lib/LmsCourseware: graded lesson quizzes and lesson assignments),
 * drawn in the teach console's Gradebook tab for courses with no graded items
 * (academy/_teach_grading.php avgr_view_gradebook). Expects $course and $book
 * (LmsCourseware::gradebook()).
 */
declare(strict_types=1);
?>
<?php /* ── GRADEBOOK ───────────────────────────────────────────────────
         Best attempt per learner per graded lesson. An instructor had no
         way to see a score at all before this, though every one has been
         recorded since the LMS shipped. */ ?>
<?php if ($book['items'] && $book['learners']): ?>
      <section class="teach-grades">
        <div class="funnel-head">
          <h2>Gradebook</h2>
          <p>The same weighted figures the learner sees on their own grades page, and the ones a certificate is issued on. The <strong>best</strong> attempt at a quiz counts, so a retake can only help. A dash means not attempted yet.</p>
        </div>
        <div class="gb-scroll">
          <table class="gb">
            <caption class="av-sr">Each learner's grade on each graded item of <?= e((string) $course['title']) ?></caption>
            <thead><tr><th scope="col">Learner</th>
<?php foreach ($book['items'] as $bl): ?>              <th scope="col" class="gb-n" title="<?= e((string) $bl['title']) ?>"><?= e(mb_strimwidth((string) $bl['title'], 0, 22, '…')) ?><span class="gb-pass">pass <?= (int) $bl['pass'] ?>%<?= (int) $bl['weight'] > 1 ? ' · ×' . (int) $bl['weight'] : '' ?></span></th>
<?php endforeach; ?>
              <th scope="col" class="gb-n">Overall</th></tr></thead>
            <tbody>
<?php foreach ($book['learners'] as $bu): $bg = $bu['grade']; ?>
              <tr><th scope="row"><?= e((string) $bu['name']) ?><span class="gb-em"><?= e((string) $bu['email']) ?></span></th>
<?php foreach ($bg['items'] as $cell): ?>
                <td class="gb-n<?= $cell['status'] === 'passed' ? ' is-pass' : ($cell['status'] === 'failed' ? ' is-fail' : '') ?>"><?php
                  if ($cell['score'] !== null) { echo (int) $cell['score'], '%'; }
                  elseif ($cell['status'] === 'pending') { echo '<span class="gb-w">to mark</span>'; }
                  elseif ($cell['status'] === 'returned') { echo '<span class="gb-w">returned</span>'; }
                  else { echo '—'; }
                  if (($cell['tries'] ?? 0) > 1) echo '<span class="gb-t">', (int) $cell['tries'], ' tries</span>';
                ?></td>
<?php endforeach; ?>
                <td class="gb-n gb-avg<?= $bg['passed'] ? ' is-pass' : '' ?>"><?= $bu['started'] ? (int) $bg['overall'] . '%' : '—' ?></td></tr>
<?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </section>
<?php endif; ?>
