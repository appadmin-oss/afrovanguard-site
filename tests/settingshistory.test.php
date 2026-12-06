<?php
/**
 * tests/settingshistory.test.php — audit L6, finding 14: the NGV page (with
 * its fees) and the NGV fine amounts keep every version, with old → new, and
 * any version can be brought back without losing the one it replaces.
 *
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$sh = Database::pdo();
SettingsHistory::ensure();
$sh->exec('DELETE FROM settings_revisions');
Ngv::reset();
$sh->exec('DELETE FROM settings_revisions');

/* ── flatten / diff ────────────────────────────────────────────────────────── */
ck('history: a document flattens to dot paths, lists by index, booleans and empties spelled out',
   SettingsHistory::flatten(['a' => ['b' => 1, 'c' => [['x' => 'y']]], 'on' => false, 'l' => [], 'n' => null]) === ['a.b' => '1', 'a.c.0.x' => 'y', 'on' => 'false', 'l' => '[]', 'n' => '']);
$d = SettingsHistory::diff(['fee' => '₦10', 'same' => 1, 'gone' => 'x', 'list' => ['a', 'b']], ['fee' => '₦20', 'same' => 1, 'new' => 'y', 'list' => ['a']]);
ck('history: the diff names each field that moved, old → new, and only those',
   $d === [['path' => 'fee', 'from' => '₦10', 'to' => '₦20'], ['path' => 'gone', 'from' => 'x', 'to' => null], ['path' => 'list.1', 'from' => 'b', 'to' => null], ['path' => 'new', 'from' => null, 'to' => 'y']]);
ck('history: the changes come in natural path order', array_column(SettingsHistory::diff(['b' => 1, 'a' => 1, 'l' => array_fill(0, 11, 'x')], ['b' => 2, 'a' => 2, 'l' => array_merge(array_fill(0, 2, 'x'), array_fill(0, 9, 'y'))]), 'path')
   === ['a', 'b', 'l.2', 'l.3', 'l.4', 'l.5', 'l.6', 'l.7', 'l.8', 'l.9', 'l.10']);
$rid6 = SettingsHistory::record('ngv_fines', ['a' => 1, 'b' => 1, 'c' => 1, 'd' => 1, 'e' => 1, 'f' => 1], ['a' => 2, 'b' => 2, 'c' => 2, 'd' => 2, 'e' => 2, 'f' => 2], 'save', 't');
ck('history: the list summarises the first five fields moved', SettingsHistory::list('ngv_fines')[0]['summary'] === ['a', 'b', 'c', 'd', 'e'] && SettingsHistory::list('ngv_fines')[0]['changes'] === 6);
$sh->exec("DELETE FROM settings_revisions");
ck('history: an unknown area keeps nothing', SettingsHistory::record('rockets', [], ['a' => 1]) === 0);

/* ── the NGV page ──────────────────────────────────────────────────────────── */
$v0 = Ngv::get();
$fees1 = $v0['fees']; $fees1[0]['amount'] = '₦12,000 / year';
Ngv::save(['fees' => $fees1]);
$list = SettingsHistory::list('ngv_page');
ck('history: the first save keeps the starting point and the save', count($list) === 2 && $list[1]['action'] === 'baseline' && $list[0]['action'] === 'save' && $list[0]['by'] !== '' && $list[1]['by'] === 'system');
ck('history: a save says how many fields moved, and which', $list[0]['changes'] === 1 && $list[0]['summary'] === ['fees.0.amount']);
$g = SettingsHistory::get($list[0]['id']);
ck('history: a version keeps the whole document and its old → new',
   $g['content']['fees'][0]['amount'] === '₦12,000 / year' && $g['diff'] === [['path' => 'fees.0.amount', 'from' => '₦10,000 / year', 'to' => '₦12,000 / year']]);
Ngv::save(['fees' => $fees1]);
ck('history: a save that changes nothing keeps nothing', count(SettingsHistory::list('ngv_page')) === 2);
$fees2 = $fees1; $fees2[1]['amount'] = '₦3,000 / month';
Ngv::save(['fees' => $fees2, 'fees_title' => 'New title']);
Ngv::save(['fees_title' => 'Third title']);
$ids = array_column(SettingsHistory::list('ngv_page'), 'id');
ck('history: every save is kept, newest first — not just one step', count($ids) === 4 && $ids === array_values(array_reverse(array_values(array_unique(array_merge([], array_reverse($ids)))))) && $ids[0] > $ids[3]);

/* Bring back the first save (₦12,000, ₦1,000, original title): three saves later. */
$firstSave = $ids[2];
$cmp = SettingsHistory::compare($firstSave, 'ngv_page', Ngv::get());
$paths = array_column($cmp, 'path');
$c1 = array_values(array_filter($cmp, static fn($c) => $c['path'] === 'fees.1.amount'))[0] ?? [];
ck('history: comparing runs from now to the version', ($c1['from'] ?? '') === '₦3,000 / month' && ($c1['to'] ?? '') === '₦1,000 / month');
ck('history: comparing says what bringing a version back would change', in_array('fees.1.amount', $paths, true) && in_array('fees_title', $paths, true) && !in_array('fees.0.amount', $paths, true));
ck('history: a version of another area is not found under this one', SettingsHistory::get($firstSave, 'ngv_fines') === null && SettingsHistory::compare($firstSave, 'ngv_fines', []) === null);
$back = Ngv::restoreRevision($firstSave);
ck('history: an old version comes back whole', $back['fees'][1]['amount'] === '₦1,000 / month' && $back['fees'][0]['amount'] === '₦12,000 / year' && $back['fees_title'] === $v0['fees_title']);
$after = SettingsHistory::list('ngv_page');
ck('history: bringing it back is itself a new version, and nothing is rewritten', count($after) === 5 && $after[0]['action'] === 'restore' && str_contains($after[0]['note'], '#' . $firstSave) && in_array($ids[0], array_column($after, 'id'), true));
ck('history: …and the version it replaced is the one-step undo', Ngv::hasPrevious() && Ngv::restorePrevious()['fees_title'] === 'Third title');
ck('history: the undo is kept too', SettingsHistory::list('ngv_page')[0]['action'] === 'restore' && count(SettingsHistory::list('ngv_page')) === 6);
ck('history: no such version brings nothing back', Ngv::restoreRevision(999999) === null && Ngv::get()['fees_title'] === 'Third title');
Ngv::reset();
ck('history: a reset is kept with its changes', SettingsHistory::list('ngv_page')[0]['action'] === 'reset' && SettingsHistory::list('ngv_page')[0]['changes'] > 0 && Ngv::get()['fees'][0]['amount'] === '₦10,000 / year');
$keep = SettingsHistory::list('ngv_page');
ck('history: the actor is recorded', ($keep[0]['by'] ?? '') !== '');

/* ── the fine catalogue ────────────────────────────────────────────────────── */
$was = NgvFines::amountsOf(NgvFines::catalogue());
NgvFines::saveCatalogue(['uniform' => $was['uniform'] + 100], 'fin.' . bin2hex(random_bytes(2)) . '@afrovanguard.org.ng');
$fl = SettingsHistory::list('ngv_fines');
ck('history: a fine change is kept, with who made it and old → new',
   count($fl) === 2 && $fl[0]['changes'] === 1 && $fl[0]['summary'] === ['uniform'] && str_starts_with($fl[0]['by'], 'fin.')
   && SettingsHistory::get($fl[0]['id'])['diff'] === [['path' => 'uniform', 'from' => (string) $was['uniform'], 'to' => (string) ($was['uniform'] + 100)]]);
NgvFines::saveCatalogue(['uniform' => $was['uniform'] + 300]);
$rb = NgvFines::restoreRevision($fl[1]['id'], '');
ck('history: the starting fine amounts come back through the usual save', !empty($rb['ok']) && NgvFines::amountsOf(NgvFines::catalogue()) === $was && count(SettingsHistory::list('ngv_fines')) === 4);
ck('history: no such fine version', empty(NgvFines::restoreRevision(999999, '')['ok']));

/* A raise of more than ₦5,000 brought back from history still waits for a second Super Admin. */
AdminRoles::ensure();
$s1 = 'sh.one.' . bin2hex(random_bytes(2)) . '@afrovanguard.org.ng'; $s2 = 'sh.two.' . bin2hex(random_bytes(2)) . '@afrovanguard.org.ng';
AdminRoles::add($s1, 'superadmin', 'test'); AdminRoles::add($s2, 'superadmin', 'test');
NgvFines::saveCatalogue(['conduct' => $was['conduct'] + 9000]);
$big = SettingsHistory::list('ngv_fines')[0]['id'];
NgvFines::saveCatalogue(['conduct' => $was['conduct']]);
$held = NgvFines::restoreRevision($big, $s1);
ck('history: bringing back a big raise is held for a second Super Admin', !empty($held['held']) && NgvFines::amountsOf(NgvFines::catalogue())['conduct'] === $was['conduct']);
NgvFines::saveCatalogue(['conduct' => $was['conduct']]);
$sh->prepare('DELETE FROM admin_users WHERE email IN (?, ?)')->execute([$s1, $s2]);

/* ── keeping the newest ────────────────────────────────────────────────────── */
$sh->exec("DELETE FROM settings_revisions WHERE area = 'ngv_fines'");
for ($i = 0; $i < SettingsHistory::KEEP + 5; $i++) SettingsHistory::record('ngv_fines', ['x' => $i], ['x' => $i + 1], 'save', 't');
$n = (int) $sh->query("SELECT COUNT(*) FROM settings_revisions WHERE area = 'ngv_fines'")->fetchColumn();
$top = (int) $sh->query("SELECT MAX(id) FROM settings_revisions WHERE area = 'ngv_fines'")->fetchColumn();
ck('history: only the newest versions are kept per area, the newest always among them', $n === SettingsHistory::KEEP && SettingsHistory::get($top)['content'] === ['x' => SettingsHistory::KEEP + 5]);
ck('history: other areas are not trimmed', count(SettingsHistory::list('ngv_page')) >= 7);
$sh->exec("DELETE FROM settings_revisions WHERE area = 'ngv_fines'");

/* ── the API and the editor ────────────────────────────────────────────────── */
$api = (string) file_get_contents(AV_ROOT . '/admin/api.php');
$sup = preg_match('/\$superadminOnly\s*=\s*\[(.*?)\];/s', $api, $m1) ? $m1[1] : '';
ck('api: history and bringing back are a Super Admin\'s', str_contains($sup, "'ngv_history'") && str_contains($sup, "'ngv_revision'") && str_contains($sup, "'ngv_revision_restore'"));
ck('api: a page save is audited with old → new', str_contains($api, "\$chg = array_slice(SettingsHistory::diff(\$was, Ngv::get()), 0, 40);"));
$ed = (string) file_get_contents(AV_ROOT . '/academy/ngv/edit.php');
ck('ui: the editor has a History panel that shows the change before bringing a version back', str_contains($ed, 'id="historyBtn"') && str_contains($ed, "action=ngv_revision&area=") && str_contains($ed, "action=ngv_revision_restore"));
Ngv::reset();
