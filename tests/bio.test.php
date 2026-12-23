<?php
/**
 * tests/bio.test.php — one bio limit and one tidy everywhere (lib/Bio.php, ADR 0050).
 *
 * Pinned: the joining step, the portal bio, the directory line, the Studio and the AI
 * draft all share Bio::MAX, so no screen refuses what another allows; Bio::tidy() fixes
 * form (spacing, punctuation, capitals, "i", final stop, bullets, caps lock) and keeps
 * paragraphs and words; tidy is idempotent; every save path tidies.
 */
declare(strict_types=1);

require_once AV_ROOT . '/lib/people.php';

$pdo = Database::pdo();
av_team_ensure($pdo);
MemberSetup::ensure();
MemberRoster::ensure();
(new ReflectionMethod('AdminAudit', 'ensure'))->invoke(null);
$sfx = bin2hex(random_bytes(4));

/* ── One limit ── */
ck('limit: the Studio, the portal, the setup step and the AI share Bio::MAX',
   ProfileAdmin::LIMITS['bio'] === Bio::MAX && MemberSetup::LIMITS['about'][1] === Bio::MAX && ProfileAi::BIO_MAX === Bio::MAX && Bio::MAX === 2000);
$setupView = (string) file_get_contents(AV_ROOT . '/portal/setup-step.php');
$memberView = (string) file_get_contents(AV_ROOT . '/portal/views/settings.php');
$studio = (string) file_get_contents(AV_ROOT . '/admin/index.php');
ck('limit: every bio box says Bio::MAX and has the live count', str_contains($setupView, 'maxlength="<?= Bio::MAX ?>" data-bio')
   && str_contains($memberView, 'maxlength="<?= Bio::MAX ?>" aria-describedby="pplBioH" data-bio')
   && str_contains($studio, '<textarea id="p_bio" rows="5" maxlength="<?= Bio::MAX ?>" data-bio')
   && str_contains($studio, '<textarea id="md_about" rows="3" maxlength="<?= Bio::MAX ?>" data-bio')
   && str_contains($setupView, "av_asset('/assets/site/bio-count.js')") && str_contains($memberView, "av_asset('/assets/site/bio-count.js')") && str_contains($studio, '<script src="/assets/site/bio-count.js'));

/* The reported fault: 700 characters at joining was refused while the Studio takes 2,000. */
$mail = "bio.$sfx@example.org";
$pdo->prepare("INSERT INTO lms_users (name, email, password_hash, status, created_at) VALUES (?,?,'','active',?)")->execute(["Bola Bio $sfx", $mail, gmdate('Y-m-d H:i:s')]);
$uid = (int) $pdo->lastInsertId();
$long = trim(str_repeat('I teach reading to children in my street every weekend. ', 30));   // ~1,680
$r = MemberSetup::save($uid, $mail, av_test_essentials() + ['profession' => 'Teaching and education', 'location' => 'Ibadan', 'about' => $long]);
ck('setup: a bio over 600 and within the limit is accepted', $r['ok'] && MemberSetup::state($uid)['about'] === $long);
ck('setup: a bio over the limit is refused, with the limit named',
   !($r = MemberSetup::save($uid, $mail, av_test_essentials() + ['profession' => 'Teaching and education', 'location' => 'Ibadan', 'about' => str_repeat('word ', 401)]))['ok'] && str_contains($r['error'], (string) Bio::MAX));
ck('setup: too short is still refused', !MemberSetup::save($uid, $mail, av_test_essentials() + ['profession' => 'Teaching and education', 'location' => 'Ibadan', 'about' => 'hi'])['ok']);
$r = MemberSetup::save($uid, $mail, av_test_essentials() + ['profession' => 'Teaching and education', 'location' => 'Ibadan', 'about' => "i teach  reading.we meet on saturdays\n\nmy hope:help every child read"]);
ck('setup: the joining bio is tidied and keeps its paragraphs', $r['ok'] && MemberSetup::state($uid)['about'] === "I teach reading. We meet on saturdays.\n\nMy hope: help every child read.");
MemberRoster::setAbout($uid, $long);
ck('directory: "what you do" is no longer cut at 600', mb_strlen((string) $pdo->query("SELECT about FROM member_profiles WHERE user_id = $uid")->fetchColumn()) === mb_strlen($long));

/* Portal bio and the Studio. */
$tm = "bioteam.$sfx@example.org";
$pdo->prepare("INSERT INTO team (name, role, email, bio) VALUES (?,?,?,'')")->execute(["Tunde Bio $sfx", 'Volunteer', $tm]);
$tid = (int) $pdo->lastInsertId();
$r = av_team_set_bio($pdo, $tm, $long);
ck('portal: a 1,680-character bio is accepted (was refused over 1,200)', $r['ok'] && $r['bio'] === $long);
ck('portal: over the limit is refused', !av_team_set_bio($pdo, $tm, str_repeat('a', Bio::MAX + 1))['ok']);
ck('portal: exactly the limit is accepted', av_team_set_bio($pdo, $tm, str_repeat('a', Bio::MAX))['ok']);
$r = av_team_set_bio($pdo, $tm, 'i build  bridges ,literally');
ck('portal: the bio is tidied on save and stored tidied', $r['ok'] && $r['bio'] === 'I build bridges, literally.' && (string) $pdo->query("SELECT bio FROM team WHERE id = $tid")->fetchColumn() === 'I build bridges, literally.');
$admin = "admin.$sfx@example.org";
$s = ProfileAdmin::save($pdo, ['id' => $tid, 'name' => "Tunde Bio $sfx", 'role' => 'Volunteer', 'bio' => 'he leads  the team.he is kind'], $admin);
ck('studio: a bio typed in the Studio is tidied too', !empty($s['ok']) && (string) $pdo->query("SELECT bio FROM team WHERE id = $tid")->fetchColumn() === 'He leads the team. He is kind.');

/* ── Tidy ── */
$T = static fn(string $s): string => Bio::tidy($s);
ck('tidy: spaces, space before commas, missing space after them', $T("I  love   design ,code and  people") === 'I love design, code and people.');
ck('tidy: a capital after a stop, and a space when it was missing', $T('lagos is home.i love it.Truly') === 'Lagos is home. I love it. Truly.');
ck('tidy: "i", "i\'m", "i\'ve" become capitals; words with i inside do not', $T("i think i'm ready and i've tried, it is fine") === "I think I'm ready and I've tried, it is fine.");
ck('tidy: abbreviations and initials do not start a sentence', $T('I mentor (e.g. reading) at the Univ. of Lagos with A. b. Smith') === 'I mentor (e.g. reading) at the Univ. of Lagos with A. b. Smith.');
ck('tidy: i.e. stays lower case', $T('I write code, i.e. websites and apps') === 'I write code, i.e. websites and apps.');
ck('tidy: repeated !!! ??? ,, collapse; long dots become three', $T('Wow!!! Really?? yes,, indeed.....') === 'Wow! Really? Yes, indeed...');
ck('tidy: no space inside brackets', $T('I work with youths ( mostly teens ) here') === 'I work with youths (mostly teens) here.');
ck('tidy: -- becomes a dash', $T('Mother of two -- and proud') === 'Mother of two — and proud.');
ck('tidy: a short line gets no full stop added', $T('Nurse') === 'Nurse' && $T('Civil engineer') === 'Civil engineer');
ck('tidy: a sentence ending in ? or ! keeps it', $T('Who am i?') === 'Who am I?');
ck('tidy: caps lock text becomes sentence case', $T('I CARE ABOUT EDUCATION AND HELPING CHILDREN READ') === 'I care about education and helping children read.');
ck('tidy: a few capitals (acronyms) are left alone', $T('I work at the NGO in FCT Abuja with UNICEF') === 'I work at the NGO in FCT Abuja with UNICEF.');
ck('tidy: bullets become • and start with a capital', $T("Skills:\n- writing\n* design\n• teaching") === "Skills:\n• Writing\n• Design\n• Teaching");
ck('tidy: paragraphs stay, extra blank lines go', $T("First part here and more\n\n\n\nsecond part here and more") === "First part here and more.\n\nSecond part here and more.");
ck('tidy: tags, tabs, non-breaking and zero-width spaces go', $T("<b>Bold</b>\tclaim\u{00A0}here\u{200B} now") === 'Bold claim here now.');
ck('tidy: a domain is not split', $T('Our site afrovanguard.org.ng is live') === 'Our site afrovanguard.org.ng is live.');
ck('tidy: numbers keep their decimal point', $T('I scored 4.5 out of 5') === 'I scored 4.5 out of 5.');
ck('tidy: empty stays empty', $T("  \n\n ") === '');
$samples = ["i am here.i love it  ,yes", "WE BUILD SCHOOLS IN RURAL COMMUNITIES ACROSS NIGERIA", "- one\n- two\n\nmore text follows here", 'Dr. ade said hi!!! ok'];
ck('tidy: tidying twice changes nothing', array_filter($samples, static fn($x) => Bio::tidy(Bio::tidy($x)) !== Bio::tidy($x)) === []);
ck('tidy: the words themselves are kept', preg_replace('/[^a-z]/', '', strtolower($T('i  build ,bridges.literally'))) === 'ibuildbridgesliterally');
ck('tooLong: says the limit and the count', Bio::tooLong(str_repeat('a', Bio::MAX + 5)) === 'Keep it to 2,000 characters (it has 2,005).' && Bio::tooLong('ok') === null);

/* The Studio page loads without lib/bootstrap.php: it must load Bio itself, or it stops at the first bio box. */
$html = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=1 -r ' . escapeshellarg('$_SERVER["REQUEST_METHOD"]="GET"; $_SERVER["REQUEST_URI"]="/admin/index.php"; chdir(' . var_export(AV_ROOT . '/admin', true) . '); include "index.php";') . ' 2>&1');
ck('studio: the page renders past its bio boxes with the shared limit', !str_contains($html, 'Fatal error') && str_contains($html, '<textarea id="p_bio" rows="5" maxlength="' . Bio::MAX . '" data-bio') && str_contains($html, '</html>'));
