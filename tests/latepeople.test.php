<?php
/**
 * tests/latepeople.test.php — people who have passed (ADR 0117).
 *
 * What is pinned:
 *   - a late person stays on the People page, in their place, with a "Late" badge;
 *   - they are never celebrated or contacted: no Team birthday (list, email, calendar),
 *     no member birthday (wishes, gift, card), not Volunteer of the Month, no
 *     questions to the AI, no testimonies, no "Get in touch";
 *   - they hold no post on the organogram, and the assistants call them "the late …";
 *   - the Studio marks it through the audited save; a save that does not mention it
 *     leaves it alone; marking your own profile is refused;
 *   - migration 0063 adds Elizabeth Soares Obiageli, STS Volunteer, late.
 */
declare(strict_types=1);
require_once AV_ROOT . '/lib/people.php';
require_once AV_ROOT . '/lib/Organogram.php';

$pdo = Database::pdo();
av_team_ensure($pdo);
$sfx = bin2hex(random_bytes(4));
$mk = static function (array $f) use ($pdo): int { return av_team_save($pdo, $f + ['active' => 1]); };
$row = static function (int $id) use ($pdo): array { $s = $pdo->prepare('SELECT * FROM team WHERE id = ?'); $s->execute([$id]); return $s->fetch(PDO::FETCH_ASSOC) ?: []; };

/* ── Storage ── */
$lateId = $mk(['name' => "Ada Late $sfx", 'role' => 'Volunteer', 'tier' => 'volunteer', 'body' => 'sts', 'office' => 'volunteer', 'late' => 1, 'late_on' => '2025', 'birthday' => '07-14', 'email' => "ada.late.$sfx@example.org"]);
$liveId = $mk(['name' => "Bola Live $sfx", 'role' => 'Volunteer', 'tier' => 'volunteer', 'body' => 'sts', 'office' => 'volunteer', 'birthday' => '07-14', 'email' => "bola.live.$sfx@example.org"]);
$m = av_team_member_dict($row($lateId));
ck('late: stored, with the year of passing', $m['late'] === true && $m['late_on'] === '2025');
ck('late: the badge says "Late", with the year when known', av_person_late_label($m) === 'Late · 2025' && av_person_late_label(['late_on' => '']) === 'Late');
ck('late: a date of passing is a year or a date, else blank', av_team_late_on('2025-03-14') === '2025-03-14' && av_team_late_on('2025-03') === '2025-03' && av_team_late_on('March 2025') === '' && av_team_late_on('25') === '');
av_team_save($pdo, ['id' => $lateId, 'name' => "Ada Late $sfx", 'role' => 'Volunteer', 'tier' => 'volunteer', 'body' => 'sts', 'office' => 'volunteer', 'birthday' => '07-14', 'email' => "ada.late.$sfx@example.org"]);
ck('late: a save that does not mention it leaves it alone', (int) $row($lateId)['late'] === 1 && $row($lateId)['late_on'] === '2025');
ck('late: a living person is not late', av_team_member_dict($row($liveId))['late'] === false);

/* ── Still on the page, in their place ── */
$pub = array_map('av_team_member_dict', av_team_public_rows($pdo));
$ids = array_column($pub, 'id');
ck('page: a late person is still listed', in_array($lateId, $ids, true) && av_team_public_one($pdo, $lateId)['status'] === 'ok');
ck('page: in their place (STS, Volunteer)', av_team_placement($m)['body'] === 'sts' && av_team_placement($m)['office'] === 'volunteer');

/* ── Never celebrated ── */
$bd = array_column(av_birthdays_on($pdo, '07-14'), 'id');
ck('birthdays: no Team birthday for someone who has passed (the living still have theirs)', !in_array($lateId, $bd, true) && in_array($liveId, $bd, true));
$pdo->prepare('UPDATE team SET votm_month = ? WHERE id = ?')->execute([date('Y-m'), $lateId]);
ck('VotM: never someone who has passed', (int) (av_votm($pdo)['votm']['id'] ?? 0) !== $lateId);
$pdo->prepare("UPDATE team SET votm_month = '' WHERE id = ?")->execute([$lateId]);
ck('late emails: listed, lower-case', in_array("ada.late.$sfx@example.org", av_team_late_emails($pdo), true) && !in_array("bola.live.$sfx@example.org", av_team_late_emails($pdo), true));

/* A member account with the same email: no member birthday (wishes, gift, card, email). */
Birthdays::ensure();
$pdo->prepare("INSERT INTO lms_users (name, email, password_hash, status, created_at, birthday) VALUES (?,?,'','active',?,?)")->execute(["Ada Late $sfx", "ada.late.$sfx@example.org", gmdate('Y-m-d H:i:s'), '07-14']);
$pdo->prepare("INSERT INTO lms_users (name, email, password_hash, status, created_at, birthday) VALUES (?,?,'','active',?,?)")->execute(["Bola Live $sfx", "bola.live.$sfx@example.org", gmdate('Y-m-d H:i:s'), '07-14']);
$on = array_map(static fn($r) => strtolower((string) $r['email']), Birthdays::on('2031-07-14'));
ck('member birthdays: not for someone who has passed', !in_array("ada.late.$sfx@example.org", $on, true) && in_array("bola.live.$sfx@example.org", $on, true));
$cal = (string) file_get_contents(AV_ROOT . '/lib/EventsCalendar.php');
ck('calendar: neither the Team nor the member birthday of someone who has passed', str_contains($cal, 'FROM team WHERE active = 1 AND late = 0') && str_contains($cal, '$late = Birthdays::lateEmails();'));

/* ── Holds no post; the assistants remember them ── */
$holders = array_column(Organogram::people($pdo), "id");
ck('organogram: holds no post', !in_array($lateId, $holders, true) && in_array($liveId, $holders, true));
$brief = ProfileAi::teamBlock($pdo);
ck('assistants: "the late …", no longer holding any post', str_contains($brief, "Ada Late $sfx: the late ") && str_contains($brief, 'no longer holding any post'));

/* ── Not asked about, not rated ── */
$ask = ProfileAi::answer($pdo, $m, 'What did she do here?');
ck('AI questions: refused for someone who has passed', empty($ask['ok']) && (int) ($ask['status'] ?? 0) === 403 || (empty($ask['ok']) && !ProfileAi::available()));
ck('AI questions: the refusal is in the code, before any model is asked', str_contains((string) file_get_contents(AV_ROOT . '/lib/ProfileAi.php'), "if (!empty(\$m['late'])) return ['ok' => false, 'error' => 'This profile does not take questions.', 'status' => 403];"));
$tm = Testimonials::submit(['target' => 'person', 'team_id' => $lateId, 'name' => 'Visitor', 'email' => "v.$sfx@example.org", 'line' => 'Friend', 'relation' => 'friend', 'body' => str_repeat('She was kind and always helped people. ', 3), 'rating' => 5, 'consent' => 1, 'ms' => 9000]);
ck('testimonies: refused for someone who has passed', empty($tm['ok']) && ($tm['code'] ?? '') === 'closed');

/* ── The page ── */
$page = (string) file_get_contents(AV_ROOT . '/people/index.php');
ck('page: the card shows the Late badge inline with the role (no extra line)', str_contains($page, "<p class=\"ppl-card-r\"><?= e(\$role) ?><?php if (!empty(\$m['late'])): ?> <span class=\"ppl-late\">") && !str_contains($page, '<p class="ppl-late'));
ck('page: the profile shows the badge and "In memory" instead of "Get in touch"', str_contains($page, '<span class="ppl-late ppl-late--lg">') && str_contains($page, '>In memory</h2>')
   && (bool) preg_match('~<\?php if \(\$late\): \?>\s*<section class="ppl-pcard ppl-next"[^>]*>\s*<h2[^>]*>In memory</h2>.*?<\?php else: \?>\s*<section class="ppl-pcard ppl-next"~s', $page));
ck('page: written in the past tense, and no made-up "Member since"', str_contains($page, "(!empty(\$m['late']) ? \$first . ' served Afrovanguard as '") && str_contains($page, "if (!empty(\$m['late'])) { \$rec['since'] = ''; }"));
ck('page: no contact links, no questions, no testimony form for someone who has passed', str_contains($page, "\$heroSoc = !empty(\$m['late']) ? ''") && str_contains($page, "\$askable = !\$rec['minor'] && !\$late &&") && str_contains($page, "\$tmOpen = !\$rec['minor'] && !\$late;"));

/* ── The Studio ── */
AdminRoles::superadmins();
$boss = "boss.$sfx@afrovanguard.org.ng";
$r = ProfileAdmin::save($pdo, ['id' => $liveId, 'name' => "Bola Live $sfx", 'role' => 'Volunteer', 'tier' => 'volunteer', 'body' => 'sts', 'office' => 'volunteer', 'late' => true, 'late_on' => 'last year'], $boss);
ck('Studio: a date of passing that is not a year or date is refused', empty($r['ok']) && ($r['code'] ?? '') === 'invalid' && (int) $row($liveId)['late'] === 0);
$r = ProfileAdmin::save($pdo, ['id' => $liveId, 'name' => "Bola Live $sfx", 'role' => 'Volunteer', 'tier' => 'volunteer', 'body' => 'sts', 'office' => 'volunteer', 'late' => true, 'late_on' => '2026-11-02'], $boss);
ck('Studio: marks someone as late', !empty($r['ok']) && (int) $row($liveId)['late'] === 1 && $row($liveId)['late_on'] === '2026-11-02');
$au = $pdo->prepare("SELECT COUNT(*) FROM lms_audit WHERE action = 'profile_late' AND target = ?"); $au->execute(['team:' . $liveId]);
ck('Studio: it has its own line in the audit trail', (int) $au->fetchColumn() === 1);
$r = ProfileAdmin::save($pdo, ['id' => $liveId, 'name' => "Bola Live $sfx", 'role' => 'Volunteer', 'tier' => 'volunteer', 'late' => false], $boss);
$au = $pdo->prepare("SELECT COUNT(*) FROM lms_audit WHERE action = 'profile_late_undo' AND target = ?"); $au->execute(['team:' . $liveId]);
ck('Studio: undoing it clears the date and is audited too', !empty($r['ok']) && (int) $row($liveId)['late'] === 0 && $row($liveId)['late_on'] === '' && (int) $au->fetchColumn() === 1);
$own = $mk(['name' => "Boss $sfx", 'role' => 'Volunteer', 'tier' => 'volunteer', 'email' => $boss]);
$r = ProfileAdmin::save($pdo, ['id' => $own, 'name' => "Boss $sfx", 'role' => 'Volunteer', 'tier' => 'volunteer', 'email' => $boss, 'late' => true], $boss);
ck('Studio: nobody marks their own profile', empty($r['ok']) && ($r['code'] ?? '') === 'own_record' && (int) $row($own)['late'] === 0);
$ui = (string) file_get_contents(AV_ROOT . '/admin/index.php') . (string) file_get_contents(AV_ROOT . '/admin/app.js');
ck('Studio: the editor has the In memory box, loaded and saved', str_contains($ui, 'id="p_late"') && str_contains($ui, 'id="p_late_on"') && str_contains($ui, "late: \$('#p_late') ? \$('#p_late').checked") && str_contains($ui, "\$('#p_late').checked = !!m.late"));

/* ── Migration 0063: Elizabeth ── */
$pdo->prepare('DELETE FROM team WHERE LOWER(name) = ?')->execute(['elizabeth soares obiageli']);
$mig = require AV_ROOT . '/db/migrations/0063_late_people.php';
$mig['up']($pdo, $pdo, 'sqlite');
ck('migration 0063: the first run adds her as late', (int) $pdo->query("SELECT late FROM team WHERE LOWER(name) = 'elizabeth soares obiageli'")->fetchColumn() === 1);
$mig['up']($pdo, $pdo, 'sqlite');   // twice: idempotent
$st = $pdo->query("SELECT * FROM team WHERE LOWER(name) = 'elizabeth soares obiageli'"); $el = $st->fetchAll(PDO::FETCH_ASSOC);
$e = $el ? av_team_member_dict($el[0]) : [];
ck('migration 0063: Elizabeth Soares Obiageli is added once', count($el) === 1);
ck('migration 0063: as an STS Volunteer, late, and listed', $e && $e['late'] && $e['body'] === 'sts' && $e['office'] === 'volunteer' && av_team_listable($el[0])
   && av_person_role_line($e) !== '' && in_array((int) $e['id'], array_column(av_team_public_rows($pdo), 'id'), true));

/* Clean up what this file made. */
$pdo->prepare('DELETE FROM team WHERE id IN (?,?,?)')->execute([$lateId, $liveId, $own]);
$pdo->prepare('DELETE FROM lms_users WHERE email IN (?,?)')->execute(["ada.late.$sfx@example.org", "bola.live.$sfx@example.org"]);
