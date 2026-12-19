<?php
/**
 * academy/_panel_actions.php — the POST handlers behind the panellist's page
 * (/academy/panels.php) and the learner's presentation page
 * (/academy/presentation.php). Kept apart from the pages so tests can call
 * them with a $_POST-shaped array.
 *
 * Every handler refuses a request without a valid CSRF token first, acts as
 * the signed-in person (never an id taken from the form), finds their OWN seat
 * on the panel, and leaves every rule to lib/PanelReview.php.
 *
 * Each returns ['ok' => bool, 'msg' => string, 'to' => query string to return to].
 */
declare(strict_types=1);

/** The hidden field every panel form carries. */
function avpn_csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . e(function_exists('av_csrf_token') ? av_csrf_token(43200) : '') . '">';
}

/**
 * A panellist's action. $who is the signed-in account (LmsAuth::user()).
 *   act=declare  session, learner, conflict (0|1), detail
 *   act=score    booking, s[<criterion index>], comments, submit (1 = final)
 *   act=agree    booking, pct (optional), note, feedback
 */
function avpn_panel_action(?array $who, array $post): array
{
    if (!av_csrf_valid((string) ($post['csrf'] ?? ''))) return ['ok' => false, 'msg' => 'This form expired. Reload the page and try again.', 'to' => ''];
    if (!$who) return ['ok' => false, 'msg' => 'Sign in first.', 'to' => ''];
    $act = (string) ($post['act'] ?? '');
    $actor = (string) $who['email'];
    $uid = (int) $who['id'];
    if ($act === 'declare') {
        $sid = (int) ($post['session'] ?? 0);
        $m = PanelReview::memberFor($sid, $uid);
        if (!$m) return ['ok' => false, 'msg' => 'You are not on this panel.', 'to' => ''];
        $conflict = (string) ($post['conflict'] ?? '') === '1';
        $r = PanelReview::declareInterest((int) $m['id'], (int) ($post['learner'] ?? 0), $conflict, (string) ($post['detail'] ?? ''), $actor);
        return ['ok' => !empty($r['ok']), 'msg' => !empty($r['ok']) ? ($conflict ? 'Conflict declared. An admin will decide it; until then you will not score this learner.' : 'Recorded: no conflict of interest.') : (string) $r['error'], 'to' => 'session=' . $sid];
    }
    if ($act === 'score' || $act === 'agree') {
        $b = PanelReview::booking((int) ($post['booking'] ?? 0));
        $m = $b ? PanelReview::memberFor((int) $b['session_id'], $uid) : null;
        if (!$b || !$m) return ['ok' => false, 'msg' => 'You are not on this learner\'s panel.', 'to' => ''];
        $to = 'session=' . (int) $b['session_id'] . '#learner-' . (int) $b['id'];
        if ($act === 'score') {
            $submit = (string) ($post['submit'] ?? '') === '1';
            $r = PanelReview::saveScore((int) $m['id'], (int) $b['id'], (array) ($post['s'] ?? []), (string) ($post['comments'] ?? ''), $submit, $actor);
            return ['ok' => !empty($r['ok']), 'msg' => !empty($r['ok']) ? ($submit ? 'Score submitted. You can now see the other panellists\' scores.' : 'Draft saved. Nobody else can see it.') : (string) $r['error'], 'to' => $to];
        }
        $pct = trim((string) ($post['pct'] ?? ''));
        $r = PanelReview::agree((int) $b['id'], $pct === '' ? null : $pct, (string) ($post['note'] ?? ''), (string) ($post['feedback'] ?? ''), $actor, (int) $m['id']);
        return ['ok' => !empty($r['ok']), 'msg' => !empty($r['ok']) ? 'Result agreed and locked. The Academy releases it to the learner.' : (string) $r['error'], 'to' => $to];
    }
    return ['ok' => false, 'msg' => 'Unknown action.', 'to' => ''];
}

/** The learner's action: act=slides (booking, link, a file in $files['slides']). */
function avpn_learner_action(int $uid, array $post, array $files): array
{
    if (!av_csrf_valid((string) ($post['csrf'] ?? ''))) return ['ok' => false, 'msg' => 'This form expired. Reload the page and try again.', 'to' => ''];
    if ((string) ($post['act'] ?? '') !== 'slides') return ['ok' => false, 'msg' => 'Unknown action.', 'to' => ''];
    $file = null;
    $f = $files['slides'] ?? null;
    if (is_array($f) && (int) ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        if ((int) $f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file((string) $f['tmp_name'])) return ['ok' => false, 'msg' => 'The file did not upload. It may be too large (10 MB at most).', 'to' => ''];
        $file = ['name' => (string) $f['name'], 'bytes' => (string) file_get_contents((string) $f['tmp_name'])];
    }
    $r = PanelReview::attachSlides((int) ($post['booking'] ?? 0), $uid, (string) ($post['link'] ?? ''), $file);
    return ['ok' => !empty($r['ok']), 'msg' => !empty($r['ok']) ? 'Saved. The panel can open your slides.' : (string) $r['error'], 'to' => ''];
}

/** A one-line flash, carried across the redirect in a short-lived cookie scoped to the Academy. */
function avpn_flash_set(array $r): void
{
    if (headers_sent()) { $GLOBALS['__avpn_flash'] = $r; return; }
    setcookie('av_pn_flash', base64_encode((string) json_encode(['ok' => (bool) $r['ok'], 'm' => mb_substr((string) $r['msg'], 0, 400)])),
        ['expires' => time() + 60, 'path' => '/academy/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')]);
}

function avpn_flash_take(): ?array
{
    if (isset($GLOBALS['__avpn_flash'])) { $f = $GLOBALS['__avpn_flash']; unset($GLOBALS['__avpn_flash']); return $f; }
    $raw = (string) ($_COOKIE['av_pn_flash'] ?? '');
    if ($raw === '') return null;
    if (!headers_sent()) setcookie('av_pn_flash', '', ['expires' => time() - 3600, 'path' => '/academy/']);
    $d = json_decode((string) base64_decode($raw, true), true);
    return is_array($d) ? ['ok' => !empty($d['ok']), 'msg' => (string) ($d['m'] ?? '')] : null;
}

function avpn_flash_html(?array $f): string
{
    if (!$f || $f['msg'] === '') return '';
    return '<p class="grd-flash ' . ($f['ok'] ? 'is-ok' : 'is-err') . '" role="' . ($f['ok'] ? 'status' : 'alert') . '" tabindex="-1" id="pn-flash">' . e($f['msg']) . '</p>';
}

/** The rubric as a read-only table (brief pages for learners and panellists). */
function avpn_rubric_table(array $criteria, string $caption): string
{
    $h = '<table class="grd-table pn-rubric"><caption>' . e($caption) . '</caption><thead><tr><th scope="col">Criterion</th><th scope="col">Points</th><th scope="col">What each level looks like</th></tr></thead><tbody>';
    foreach ($criteria as $c) {
        $lv = array_map(static fn($l) => ($l['points'] === null ? '' : Grading::num((float) $l['points']) . ': ') . $l['text'], $c['levels'] ?? []);
        $h .= '<tr><th scope="row">' . e((string) $c['name']) . '</th><td class="grd-num">' . e(Grading::num((float) $c['max'])) . '</td><td>'
            . ($lv ? '<ul class="pn-levels">' . implode('', array_map(static fn($t) => '<li>' . e($t) . '</li>', $lv)) . '</ul>' : '—') . '</td></tr>';
    }
    return $h . '</tbody></table>';
}

/** The brief's text as paragraphs and lists (lines starting "- " are list items). */
function avpn_brief_html(string $brief): string
{
    $out = ''; $list = false;
    foreach (preg_split('/\r?\n/', $brief) ?: [] as $line) {
        $t = trim($line);
        if (preg_match('/^[-*•]\s+(.+)$/u', $t, $m)) { if (!$list) { $out .= '<ul>'; $list = true; } $out .= '<li>' . e($m[1]) . '</li>'; continue; }
        if ($list) { $out .= '</ul>'; $list = false; }
        if ($t !== '') $out .= '<p>' . e($t) . '</p>';
    }
    return $out . ($list ? '</ul>' : '');
}

/** Every visible score side by side: one row per criterion, one column per panellist. */
function avpn_scores_table(array $criteria, array $scores, string $caption): string
{
    $h = '<div class="pn-scroll" role="region" aria-label="' . e($caption) . '" tabindex="0"><table class="grd-table pn-scores"><caption>' . e($caption) . '</caption><thead><tr><th scope="col">Criterion</th>';
    foreach ($scores as $s) $h .= '<th scope="col">' . e((string) $s['name']) . '</th>';
    $h .= '</tr></thead><tbody>';
    foreach ($criteria as $i => $c) {
        $h .= '<tr><th scope="row">' . e((string) $c['name']) . ' <span class="grd-hint">/ ' . e(Grading::num((float) $c['max'])) . '</span></th>';
        foreach ($scores as $s) $h .= '<td class="grd-num">' . e(isset($s['scores'][$i]) && $s['scores'][$i] !== null ? Grading::num((float) $s['scores'][$i]) : '—') . '</td>';
        $h .= '</tr>';
    }
    $h .= '<tr><th scope="row">Total</th>';
    foreach ($scores as $s) $h .= '<td class="grd-num"><strong>' . e(Grading::num((float) $s['pct'])) . '%</strong></td>';
    $h .= '</tr></tbody></table></div>';
    foreach ($scores as $s) if (trim((string) $s['comments']) !== '') $h .= '<p class="pn-comment"><strong>' . e((string) $s['name']) . ':</strong> ' . nl2br(e((string) $s['comments'])) . '</p>';
    return $h;
}

function avpn_plural(int $n, string $w): string { return $n . ' ' . $w . ($n === 1 ? '' : 's'); }

/**
 * The panel's scores criterion by criterion, for agreeing a result: the mean on each
 * as a share of its points, how far apart the panellists were, and the two flags that
 * matter (below the floor: not a pass whatever the total; split: needs a note).
 */
function avpn_criteria_table(array $st): string
{
    if (empty($st['criteria'])) return '';
    $rows = '';
    foreach ($st['criteria'] as $c) {
        $flag = $c['weak'] ? '<strong>Below ' . (int) $st['floor'] . '%</strong>' : ($c['divergent'] ? 'Panel split' : 'Met');
        $rows .= '<tr' . ($c['weak'] ? ' class="pn-weak"' : '') . '><th scope="row">' . e((string) $c['name']) . '</th><td class="av-num">' . e(Grading::num((float) $c['mean'])) . ' / ' . e(Grading::num((float) $c['max'])) . '</td>'
               . '<td class="av-num">' . e(Grading::num((float) $c['pct'])) . '%</td><td class="av-num">' . e(Grading::num((float) $c['spread'])) . '</td><td>' . $flag . '</td></tr>';
    }
    $warn = !empty($st['weak'])
        ? '<p role="alert" class="pn-weak-note">Below ' . (int) $st['floor'] . '% on ' . e(implode(', ', $st['weak'])) . '. This is not a pass whatever the total: every criterion must be met.</p>' : '';
    return '<table class="pn-crit"><caption>Criterion by criterion (panel mean)</caption><thead><tr><th scope="col">Criterion</th><th scope="col">Mean</th><th scope="col">Share</th><th scope="col">Spread (points of 100)</th><th scope="col">Standing</th></tr></thead><tbody>'
         . $rows . '</tbody></table>' . $warn;
}
