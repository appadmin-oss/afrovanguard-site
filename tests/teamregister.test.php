<?php
/**
 * tests/teamregister.test.php — the Leadership & Personnel Register on the
 * People page (lib/TeamRegister.php).
 *
 *   • Everyone in the register is on the page, in the right body and office.
 *   • The six people the founding seed already put on the system are linked to
 *     THOSE accounts, even where the two lists spell the name differently.
 *   • An existing row is updated, never duplicated, and keeps its photo.
 *   • Running it twice changes nothing; two accounts with one name are never guessed.
 *
 * Run via tests/run.php (provides ck() and reset_users()).
 */
declare(strict_types=1);
require_once AV_ROOT . '/lib/people.php';
require_once AV_ROOT . '/lib/TeamRegister.php';

reset_users();
$db = Database::pdo();
av_team_ensure($db);
$db->exec('DELETE FROM team');

/* The founding seed's accounts, with ITS spellings. */
foreach ([[901, 'Babatunde Adeola', 'boja@afrovanguard.org.ng'], [902, 'Ohunene Muhammed', 'ohunene@afrovanguard.org.ng'],
          [903, 'Josiah Eleyinmi', 'seun@afrovanguard.org.ng'], [904, 'Divine-Joy Godwin', 'imabong@afrovanguard.org.ng'],
          [905, 'Esther Nkechukwuyerem Sodade', 'esther.s@example.com'],
          [906, 'Uduak Effiong', 'uduak1@example.com'], [907, 'Uduak Effiong', 'uduak2@example.com'],
          [908, 'Joseph', 'joseph@example.com']] as [$id, $n, $e]) {
    $db->prepare('INSERT INTO lms_users (id,name,email,password_hash) VALUES (?,?,?,?)')->execute([$id, $n, $e, 'x']);
}
/* Rows already on the page: Babatunde curated with a photo; Ohunene auto-synced (hidden). */
$db->prepare("INSERT INTO team (name, role, tier, photo_url, email, synced, active) VALUES ('Van. Babatunde Adeola','Founder','management','/img/b.jpg','',0,1)")->execute();
$db->prepare("INSERT INTO team (name, role, tier, email, synced, active) VALUES ('Ohunene Muhammed','Member','volunteer','ohunene@afrovanguard.org.ng',1,0)")->execute();

$r = TeamRegister::run('test');
$count = (int) $db->query('SELECT COUNT(*) FROM team')->fetchColumn();
$all = count(TeamRegister::PEOPLE) + count(TeamRegister::TRUSTEES);
ck('register: everyone is on the page, once', $count === $all && $r['added'] + $r['updated'] === $all);
ck('trustees: Pastor Yemisi Israel and Dr. Yemi are no longer seeded', TeamRegister::TRUSTEES === []
   && (int) $db->query("SELECT COUNT(*) FROM team WHERE name IN ('Pastor Yemisi Israel','Dr. Yemi')")->fetchColumn() === 0);
/* A site that already has the two seeded rows loses them once; a different person stays. */
$sfx = bin2hex(random_bytes(3));
$ins = $db->prepare("INSERT INTO team (name, role, tier, body, office, email, synced, active) VALUES (?,?,?,?,?,'',0,1)");
$ins->execute(['Pastor Yemisi Israel', 'Trustee', 'director', 'trustees', 'trustee']);
$ins->execute(['Dr. Yemi', 'Trustee', 'director', 'trustees', 'trustee']);
$ins->execute(['Dr. Yemi', 'Volunteer', 'volunteer', 'volunteers', 'volunteer']);
$ins->execute(['Keep Trustee ' . $sfx, 'Trustee', 'director', 'trustees', 'trustee']);
Database::metaSet(TeamRegister::META_REMOVED, '');
TeamRegister::boot();
ck('unseed: the two seeded trustees are taken off', (int) $db->query("SELECT COUNT(*) FROM team WHERE body = 'trustees' AND name IN ('Pastor Yemisi Israel','Dr. Yemi')")->fetchColumn() === 0);
ck('unseed: only the seeded rows: a volunteer of the same name and another trustee stay',
   (int) $db->query("SELECT COUNT(*) FROM team WHERE name = 'Dr. Yemi' AND body = 'volunteers'")->fetchColumn() === 1
   && (int) $db->query("SELECT COUNT(*) FROM team WHERE name = " . $db->quote('Keep Trustee ' . $sfx))->fetchColumn() === 1);
$ins->execute(['Dr. Yemi', 'Trustee', 'director', 'trustees', 'trustee']);
TeamRegister::boot();
ck('unseed: runs once, so a trustee added later by staff is left alone', (int) $db->query("SELECT COUNT(*) FROM team WHERE body = 'trustees' AND name = 'Dr. Yemi'")->fetchColumn() === 1);
$db->exec("DELETE FROM team WHERE name = 'Dr. Yemi' OR name = " . $db->quote('Keep Trustee ' . $sfx));
ck('register: 50 people (the register says 49; its numbering repeats 27, 44 and 46)', count(TeamRegister::PEOPLE) === 50);
ck('register: existing rows updated, not duplicated', $r['updated'] === 2);

$row = static function (string $name) use ($db): array {
    $st = $db->prepare('SELECT * FROM team WHERE name = ?'); $st->execute([$name]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: [];
};
$b = $row('Babatunde Adeola');
ck('link: Babatunde → boja@ (his row, photo kept, "Van." dropped from the name)', ($b['email'] ?? '') === 'boja@afrovanguard.org.ng' && $b['photo_url'] === '/img/b.jpg');
ck('place: the Chief Servant is the President office of the Executive', $b['body'] === 'executive' && $b['office'] === 'president' && $b['role'] === 'Chief Servant');
$o = $row('Muhammed Ohunene');
ck('link: "Muhammed Ohunene" is the founding seed\'s "Ohunene Muhammed" (ohunene@)', ($o['email'] ?? '') === 'ohunene@afrovanguard.org.ng');
ck('link: …the auto-synced row becomes the curated, public one', (int) $o['synced'] === 0 && (int) $o['active'] === 1 && av_team_listable($o));
ck('link: Eleyinmi Oluwaseun → seun@ (the seed\'s Josiah Eleyinmi)', ($row('Eleyinmi Oluwaseun')['email'] ?? '') === 'seun@afrovanguard.org.ng');
ck('link: Godwin Imaobong → imabong@ (the seed\'s Divine-Joy Godwin)', ($row('Godwin Imaobong')['email'] ?? '') === 'imabong@afrovanguard.org.ng');
ck('link: one account with the same name is linked', ($row('Esther Nkechukwuyerem Sodade')['email'] ?? '') === 'esther.s@example.com');
ck('link: two accounts with one name are not guessed', ($row('Uduak Effiong')['email'] ?? 'x') === '' && in_array('Uduak Effiong', $r['ambiguous'], true));
ck('link: a single first name is never matched to an account', ($row('Joseph')['email'] ?? 'x') === '');

ck('place: Board Director', ($row('Modinat Tijani')['body'] ?? '') === 'board');
ck('place: STS Project Director', av_team_placement($row('Esther Nkechukwuyerem Sodade')) ['office'] === 'project-director');
ck('place: a GATES safeguarding officer', ($row('Oludipe Olamiposi')['body'] ?? '') === 'gates' && $row('Oludipe Olamiposi')['office'] === 'safeguarding');
ck('place: NGG club mentors sit at the CACENTREs', ($row('Arit Olukoya')['body'] ?? '') === 'cacentre' && $row('Arit Olukoya')['office'] === 'mentor');
ck('place: the Techome patron', ($row('Emmanuel Ojo')['body'] ?? '') === 'techome' && $row('Emmanuel Ojo')['office'] === 'patron');
ck('place: every body and office is a real one', !array_filter(TeamRegister::PEOPLE, fn($p) => !isset(av_team_bodies()[$p[2]]) || ($p[3] !== '' && av_team_office_label($p[2], $p[3]) === '')));
ck('public: everyone is listable', count(array_filter($db->query('SELECT * FROM team')->fetchAll(PDO::FETCH_ASSOC), 'av_team_listable')) === $all);

$r2 = TeamRegister::run('test');
ck('idempotent: a second run adds nobody', $r2['added'] === 0 && (int) $db->query('SELECT COUNT(*) FROM team')->fetchColumn() === $all);
ck('key: word order and titles do not matter', TeamRegister::key('Van. Muhammed Ohunene') === TeamRegister::key('Ohunene Muhammed'));
ck('boot: wired into the bootstrap, once', str_contains((string) file_get_contents(AV_ROOT . '/lib/bootstrap.php'), 'TeamRegister::boot()'));
