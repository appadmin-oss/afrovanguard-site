<?php
/**
 * tests/peopledirectory.test.php — who the public People page may show, and
 * how the redesigned directory and profile render.
 *
 * The listing rule (av_team_listable): active, AND curated by hand or opted in,
 * AND not a system/organisation account. Read at display time, because the old
 * directory sync inserted every org account with active = 1 and those rows are
 * still active on the live database: consent has to be read, never assumed.
 *
 * Run via tests/run.php (provides ck() and render_page()).
 */
declare(strict_types=1);

require_once AV_ROOT . '/lib/people.php';

$pdo = Database::pdo();
av_team_ensure($pdo);
$pdo->exec('DELETE FROM team');

$mk = static function (array $f) use ($pdo): int {
    $f += ['role' => '', 'tier' => 'volunteer', 'featured' => 0, 'tagline' => '', 'bio' => '', 'location' => '', 'photo_url' => '',
           'socials' => '', 'email' => '', 'grp' => '', 'synced' => 0, 'active' => 1, 'listed_consent_at' => '', 'votm_month' => '', 'position' => 0];
    $cols = implode(',', array_keys($f));
    $ph = implode(',', array_fill(0, count($f), '?'));
    $pdo->prepare("INSERT INTO team ($cols) VALUES ($ph)")->execute(array_values($f));
    return (int) $pdo->lastInsertId();
};

$lead    = $mk(['name' => 'Test Leader Okafor', 'role' => 'Executive Director', 'tier' => 'management', 'featured' => 1, 'tagline' => 'Systems, not heroes.', 'socials' => json_encode(['li' => 'https://www.linkedin.com/in/x', 'tw' => 'javascript:alert(1)'])]);
$dir     = $mk(['name' => 'Test Director Bello', 'role' => 'Director of Programmes', 'tier' => 'director', 'featured' => 1]);
$curated = $mk(['name' => 'Test Curated Volunteer', 'role' => 'Member', 'tier' => 'volunteer', 'grp' => 'Media team', 'votm_month' => date('Y-m')]);
$patron  = $mk(['name' => 'Test Patron Eze', 'role' => 'Patron', 'tier' => 'patron', 'photo_url' => '/uploads/test-patron.jpg']);
$vol2    = $mk(['name' => 'Test Second Volunteer', 'role' => 'School Storm volunteer', 'tier' => 'volunteer']);
$synNo   = $mk(['name' => 'Test Unconsented Synced', 'role' => 'Member', 'synced' => 1, 'email' => 'unconsented@x.example']);
$synYes  = $mk(['name' => 'Test Consented Synced', 'role' => 'Member', 'synced' => 1, 'email' => 'consented@x.example', 'listed_consent_at' => '2026-11-01 10:00:00']);
$sysAdm  = $mk(['name' => 'Super Admin', 'role' => 'Member', 'tier' => 'management', 'synced' => 1]);
$sysOrg  = $mk(['name' => 'CACENTRE AFROVANGUARD', 'role' => 'Member']);
$sysOrg2 = $mk(['name' => 'Afrovanguard', 'role' => 'Member', 'synced' => 1, 'listed_consent_at' => '2026-11-01 10:00:00']);
$off     = $mk(['name' => 'Test Hidden Curated', 'active' => 0]);
$synVotm = $mk(['name' => 'Test Unconsented Votm', 'synced' => 1, 'votm_month' => date('Y-m')]);

$ids = array_map(static fn($r) => (int) $r['id'], av_team_public_rows($pdo));

/* ══ The listing rule ══════════════════════════════════════════════════ */
ck('people rule: a curated (synced = 0) active row is shown', in_array($curated, $ids, true) && in_array($lead, $ids, true));
ck('people rule: an auto-synced row with no consent is hidden, though active = 1', !in_array($synNo, $ids, true));
ck('people rule: an auto-synced row WITH recorded consent is shown', in_array($synYes, $ids, true));
ck('people rule: "Super Admin" is never listed', !in_array($sysAdm, $ids, true));
ck('people rule: an account named like the organisation/centre is never listed, even curated or consented',
   !in_array($sysOrg, $ids, true) && !in_array($sysOrg2, $ids, true));
ck('people rule: an inactive row stays hidden', !in_array($off, $ids, true));
ck('people rule: the system-name test is conservative — a person with such a word in their name is kept',
   !av_team_is_system_account('Admin Okafor') && !av_team_is_system_account('Esther Afrovanguard-Smith')
   && !av_team_is_system_account('A') && av_team_is_system_account('Afrovanguard Team') && av_team_is_system_account('No-Reply'));

/* The Studio still sees every row. */
$all = array_map(static fn($r) => (int) $r['id'], av_team_rows($pdo, false));
ck('people rule: the Studio list keeps hidden rows (admin behaviour unchanged)',
   in_array($synNo, $all, true) && in_array($sysAdm, $all, true) && in_array($off, $all, true));
ck('people rule: the Studio single read still finds an unconsented synced row', (av_team_one($pdo, $synNo)['status'] ?? '') === 'ok');

/* Every public read goes through the rule. */
$apiIds = array_map(static fn($m) => $m['id'], av_team_members($pdo)['members']);
ck('people rule: the public members API uses it', in_array($synYes, $apiIds, true) && !in_array($synNo, $apiIds, true) && !in_array($sysAdm, $apiIds, true));
ck('people rule: the public single read 404s a hidden row', (av_team_public_one($pdo, $synNo)['status'] ?? '') === 'error'
   && (av_team_public_one($pdo, $sysOrg)['status'] ?? '') === 'error' && (av_team_public_one($pdo, $curated)['status'] ?? '') === 'ok');
$votm = av_votm($pdo)['votm'] ?? null;
ck('people rule: Volunteer of the Month skips a pick who may not be shown', $votm && (int) $votm['id'] === $curated);
/* An old pick is history, not this month's: the site crowned November 2017's pick years later. */
$oldOnly = av_votm($pdo, '2031-06')['votm'] ?? null;
$pdo->prepare('UPDATE team SET votm_month = ? WHERE id = ?')->execute(['2031-05', $curated]);
$lastMonth = av_votm($pdo, '2031-06')['votm'] ?? null;
$twoAgo = av_votm($pdo, '2031-07')['votm'] ?? null;
$pdo->prepare('UPDATE team SET votm_month = ? WHERE id = ?')->execute([date('Y-m'), $curated]);
ck('people rule: Volunteer of the Month is this month\'s or last month\'s pick, never an older one', $oldOnly === null && $lastMonth && (int) $lastMonth['id'] === $curated && $twoAgo === null);
ck('people rule: groups come from listable rows only', av_team_groups($pdo) === ['Media team']);
$apiSrc = (string) file_get_contents(AV_ROOT . '/api.php');
ck('people rule: api.php reads one member through the public read', str_contains($apiSrc, 'av_team_public_one($pdo, $id)'));
ck('people rule: site search indexes listable rows only',
   str_contains((string) file_get_contents(AV_ROOT . '/lib/SiteSearch.php'), 'av_team_public_rows(Database::pdo())'));

/* ══ The constitutional map ════════════════════════════════════════════ */
ck('people map: the Executive is led by the COO', str_contains(AV_TEAM_STRUCTURE['executive']['desc'], 'led by the Chief Operating Officer') && !str_contains(AV_TEAM_STRUCTURE['executive']['desc'], 'Chief Servant'));
ck('people map: groups in constitutional order', array_keys(AV_TEAM_STRUCTURE)
   === ['council', 'trustees', 'board', 'executive', 'directorates', 'institutions', 'volunteers', 'honorary', 'partners']);
ck('people map: Trustees then the Honorary Institutional Custodians as a sub-group',
   array_keys(AV_TEAM_STRUCTURE['trustees']['bodies']) === ['trustees', 'custodians']);
ck('people map: the Executive — led by the COO, then the President and Chief Servant, then the Chief Officers in order',
   array_keys(AV_TEAM_STRUCTURE['executive']['bodies']['executive']['offices'])
   === ['coo', 'president', 'cfo', 'cto', 'cpio', 'cpco', 'cpdo', 'cco', 'crso', 'counsel', 'safeguarding']);
ck('people map: the seven Directorates in order', array_keys(AV_TEAM_STRUCTURE['directorates']['bodies'])
   === ['sts', 'gates', 'techome', 'mediapro', 'kcap', 'bec', 'careerhub']);
ck('people map: directorate offices — Patron, Project Director, Deputy, Administrator, Finance, Volunteer Coordinator, Communications, officers, Safeguarding, Relationship, Volunteers',
   array_keys(AV_TEAM_STRUCTURE['directorates']['bodies']['kcap']['offices'])
   === ['patron', 'project-director', 'deputy-director', 'administrator', 'finance', 'volunteer-coordinator', 'communications', 'officer', 'safeguarding', 'relationship', 'volunteer']);
ck('people map: Institutions — Academy, CACENTREs (no NGG)', array_keys(AV_TEAM_STRUCTURE['institutions']['bodies']) === ['academy', 'cacentre']);
ck('people tiers: NGG retired', !in_array('ngg', AV_TEAM_TIERS, true) && !isset(AV_TIER_LABELS['ngg']));
ck('people tiers: NGV spelled out', av_tier_label('ngv') === 'NextGen Vanguard');
ck('people map: Executive Volunteers before Official Volunteers',
   array_keys(AV_TEAM_STRUCTURE['volunteers']['bodies']) === ['executive-volunteers', 'official-volunteers']);
ck('people map: the Governing Council has its Chairperson first', array_key_first(AV_TEAM_STRUCTURE['council']['bodies']['council']['offices']) === 'chair');
$bk = array_keys(av_team_bodies());
ck('people map: body keys are unique across groups (one flat index)', count($bk) === count(array_unique($bk)) && count($bk) === 18);
$allText = strtolower(json_encode(AV_TEAM_STRUCTURE));
ck('people map: no constitutional text or link on the public page (members-only document)',
   !str_contains($allText, 'constitution') && !str_contains($allText, 'shall'));
ck('people map: the constitution is still members-only, so the page must not link it',
   (!class_exists('ConstitutionDoc') || ConstitutionDoc::PUBLIC === false));

/* ══ Fallback placement from the old tier ══════════════════════════════ */
$pl = static fn(array $m) => (($p = av_team_placement($m + ['role' => '', 'grp' => ''])) ? $p['body'] . '/' . $p['office'] : '');
ck('people fallback: management → the Executive, office unknown', $pl(['tier' => 'management', 'role' => 'Head of Logistics']) === 'executive/');
ck('people fallback: role "CFO" → the CFO office', $pl(['tier' => 'director', 'role' => 'CFO']) === 'executive/cfo');
ck('people fallback: role "Chief Technology Officer" → CTO', $pl(['tier' => 'management', 'role' => 'Chief Technology Officer']) === 'executive/cto');
ck('people fallback: role "President and Chief Servant" → President', $pl(['tier' => 'management', 'role' => 'President and Chief Servant']) === 'executive/president');
ck('people fallback: director + "Board" → Board of Directors', $pl(['tier' => 'director', 'role' => 'Board Director']) === 'board/director');
ck('people fallback: director naming a directorate → that directorate', $pl(['tier' => 'director', 'role' => 'Project Director, Street-to-Stardom']) === 'sts/project-director'
   && $pl(['tier' => 'director', 'role' => 'Deputy Director, Techome']) === 'techome/deputy-director'
   && $pl(['tier' => 'director', 'role' => 'Director', 'grp' => 'Career Hub']) === 'careerhub/project-director'
   && $pl(['tier' => 'director', 'role' => 'Finance Officer, MediaPro']) === 'mediapro/finance'
   && $pl(['tier' => 'director', 'role' => 'Africa GATES lead']) === 'gates/project-director'
   && $pl(['tier' => 'director', 'role' => 'KCAP director']) === 'kcap/project-director'
   && $pl(['tier' => 'director', 'role' => 'BEC director']) === 'bec/project-director');
ck('people fallback: a director naming no directorate → the Executive', $pl(['tier' => 'director', 'role' => 'Director of Programmes']) === 'executive/');
ck('people fallback: patron → Honorary Patrons', $pl(['tier' => 'patron', 'role' => 'Patron']) === 'honorary/patron' && $pl(['tier' => 'patron', 'role' => 'Grand Patron']) === 'honorary/grand-patron');
ck('people fallback: ngv → Academy, old ngg → Official Volunteers', $pl(['tier' => 'ngv']) === 'academy/' && str_starts_with($pl(['tier' => 'ngg']), 'official-volunteers/'));
ck('people fallback: volunteer (and the sync\'s "Member") → Official Volunteers', $pl(['tier' => 'volunteer', 'role' => 'Member']) === 'official-volunteers/official-volunteer');
ck('people fallback: a body set in the Studio wins over the tier', $pl(['tier' => 'volunteer', 'body' => 'board', 'office' => 'chair']) === 'board/chair');
ck('people fallback: an office from another body is dropped', $pl(['tier' => 'volunteer', 'body' => 'board', 'office' => 'cfo']) === 'board/');
ck('people fallback: an unknown body falls back to the tier', $pl(['tier' => 'patron', 'body' => 'nonsense']) === 'honorary/patron');
$sorted = array_map(static fn($m) => $m['name'], av_team_sort([
    ['id' => 1, 'name' => 'vol', 'tier' => 'volunteer'], ['id' => 2, 'name' => 'cto', 'tier' => 'management', 'role' => 'CTO'],
    ['id' => 3, 'name' => 'unknown-exec', 'tier' => 'management', 'role' => 'Head of Logistics'], ['id' => 4, 'name' => 'pres', 'body' => 'executive', 'office' => 'president'],
    ['id' => 5, 'name' => 'chair', 'body' => 'council', 'office' => 'chair'], ['id' => 6, 'name' => 'coo', 'tier' => 'management', 'role' => 'Chief Operating Officer'],
]));
ck('people sort: constitutional order, named offices before unknown ones', $sorted === ['chair', 'coo', 'pres', 'cto', 'unknown-exec', 'vol']);

/* ══ Role line never contradicts the section ══════════════════════════ */
ck('people role: the generic "Member" auto value shows the office instead', av_person_role_line(['role' => 'Member', 'tier' => 'volunteer']) === 'Official Volunteer');
ck('people role: no office known → the tier', av_person_role_line(['role' => '', 'tier' => 'ngv']) === 'NextGen Vanguard');
ck('people role: a real role is kept', av_person_role_line(['role' => 'NGV Coordinator', 'tier' => 'ngv']) === 'NGV Coordinator');
ck('people avatar: initials and a stable tint', av_person_initials('Divine-Joy Godwin') === 'DG' && av_person_initials('Ada') === 'A'
   && av_person_tint('Ada Okonkwo') === av_person_tint('ada okonkwo ') && av_person_tint('x') >= 0 && av_person_tint('x') < 6);
ck('people system names: one list, easy to extend', in_array('super admin', AV_TEAM_SYSTEM_NAMES, true) && in_array('cacentre', AV_TEAM_ORG_WORDS, true));

/* ══ The Studio save path ═════════════════════════════════════════════ */
$sid = av_team_save($pdo, ['name' => 'Test Saved Officer', 'tier' => 'volunteer', 'body' => 'executive', 'office' => 'cfo', 'active' => 1]);
$row = $pdo->query('SELECT body, office FROM team WHERE id = ' . $sid)->fetch(PDO::FETCH_ASSOC);
ck('people save: body and office are stored', $row['body'] === 'executive' && $row['office'] === 'cfo');
av_team_save($pdo, ['id' => $sid, 'name' => 'Test Saved Officer', 'body' => 'board', 'office' => 'cfo', 'active' => 1]);
$row = $pdo->query('SELECT body, office FROM team WHERE id = ' . $sid)->fetch(PDO::FETCH_ASSOC);
ck('people save: an office that is not in the body is cleared', $row['body'] === 'board' && $row['office'] === '');
av_team_save($pdo, ['id' => $sid, 'name' => 'Test Saved Officer', 'body' => 'made-up', 'office' => 'chair', 'active' => 1]);
$row = $pdo->query('SELECT body, office FROM team WHERE id = ' . $sid)->fetch(PDO::FETCH_ASSOC);
ck('people save: an unknown body is refused (blank → fallback)', $row['body'] === '' && $row['office'] === '');
ck('people save: the Studio read returns body and office', array_key_exists('body', av_team_one($pdo, $sid)['member']) && array_key_exists('office', av_team_one($pdo, $sid)['member']));
$pdo->prepare('DELETE FROM team WHERE id = ?')->execute([$sid]);
$adm = (string) file_get_contents(AV_ROOT . '/admin/index.php'); $admJs = (string) file_get_contents(AV_ROOT . '/admin/app.js');
ck('people studio: the form has Body and Office selects driven by the one map',
   str_contains($adm, 'id="p_body"') && str_contains($adm, 'id="p_office"') && str_contains($adm, 'foreach (AV_TEAM_STRUCTURE as') && str_contains($adm, 'av_team_bodies()'));
ck('people studio: the form loads and sends body and office', str_contains($admJs, "$('#p_body').value = m.body") && str_contains($admJs, "body: ($('#p_body')"));
ck('people studio: the list says where each row lands and whether it is public',
   str_contains((string) file_get_contents(AV_ROOT . '/admin/api.php'), "\$m['placement']") && str_contains($admJs, 'Not public'));
$colCheck = (string) file_get_contents(AV_ROOT . '/lib/people.php');
ck('people schema: body/office added through the idempotent ALTER list (SQLite + MySQL)',
   str_contains($colCheck, "\"ALTER TABLE team ADD COLUMN body TEXT NOT NULL DEFAULT ''\"") && str_contains($colCheck, "\"ALTER TABLE team ADD COLUMN office TEXT NOT NULL DEFAULT ''\""));

/* ══ The directory renders ═════════════════════════════════════════════ */
// Placements for the fixture: the lead is the President, the director chairs the Council.
$pdo->prepare('UPDATE team SET body = ?, office = ? WHERE id = ?')->execute(['executive', 'president', $lead]);
$pdo->prepare('UPDATE team SET body = ?, office = ? WHERE id = ?')->execute(['council', 'chair', $dir]);
$sfx = bin2hex(random_bytes(3));   // the database is shared across test files
$nm = static fn(string $n) => $n . ' ' . $sfx;
$coo     = $mk(['name' => $nm('Test Coo Adeyemi'), 'role' => 'Chief Operating Officer (COO)', 'tier' => 'management', 'body' => 'executive', 'office' => 'coo']);
$cfo     = $mk(['name' => $nm('Test Cfo Balogun'), 'role' => 'CFO', 'tier' => 'management', 'body' => 'executive', 'office' => 'cfo']);
$tr1     = $mk(['name' => $nm('Pastor Test Trustee One'), 'role' => 'Trustee', 'tier' => 'director', 'body' => 'trustees', 'office' => 'trustee']);
$tr2     = $mk(['name' => $nm('Dr. Test Trustee Two'), 'role' => 'Trustee', 'tier' => 'director', 'body' => 'trustees', 'office' => 'trustee']);
$cust    = $mk(['name' => $nm('Test Custodian Ibe'), 'role' => 'Honorary Institutional Custodian', 'tier' => 'patron', 'body' => 'custodians', 'office' => 'custodian']);
$cto     = $mk(['name' => $nm('Test Cto Nwosu'), 'role' => 'Chief Technology Officer', 'tier' => 'management', 'body' => 'executive', 'office' => 'cto']);
$grand   = $mk(['name' => $nm('Test Grand Patron Obi'), 'role' => 'Grand Patron', 'tier' => 'patron', 'body' => 'honorary', 'office' => 'grand-patron']);
$stsPat  = $mk(['name' => $nm('Test Sts Patron Ade'), 'role' => 'Patron, Street-To-Stardom', 'tier' => 'patron', 'body' => 'sts', 'office' => 'patron']);
$acPat   = $mk(['name' => $nm('Test Academy Patron Ojo'), 'role' => 'Patron, Afrovanguard Academy', 'tier' => 'patron', 'body' => 'academy', 'office' => 'patron']);
$adv     = $mk(['name' => $nm('Test Adviser Kalu'), 'role' => 'Legal Adviser', 'tier' => 'patron', 'body' => 'honorary', 'office' => 'adviser']);
$stsPd   = $mk(['name' => $nm('Test Sts Director Sodade'), 'role' => 'Project Director', 'tier' => 'director', 'body' => 'sts', 'office' => 'project-director']);
$stsVol  = $mk(['name' => $nm('Test Sts Volunteer Faith'), 'role' => 'Volunteer', 'body' => 'sts', 'office' => 'volunteer', 'location' => 'Egbeda']);
$xss     = $mk(['name' => '<script>alert(1)</script> "Quote" ' . $sfx, 'role' => '<b>Boss</b>', 'tier' => 'volunteer', 'email' => 'xss@x.example']);
$extra = [$coo, $cfo, $tr1, $tr2, $cust, $cto, $grand, $stsPat, $acPat, $adv, $stsPd, $stsVol, $xss];

$html = render_page(AV_ROOT . '/people/index.php');
ck('people page: renders', str_contains($html, '<h1>The Vanguard behind the movement</h1>') && !str_contains($html, 'render_page: threw'));
ck('people page: listed people are on it', str_contains($html, 'Test Curated Volunteer') && str_contains($html, 'Test Consented Synced'));
ck('people page: hidden rows are not', !str_contains($html, 'Test Unconsented Synced') && !str_contains($html, 'Super Admin')
   && !str_contains($html, 'CACENTRE AFROVANGUARD') && !str_contains($html, 'Test Hidden Curated'));
ck('people page: "Member" never reaches a card', !preg_match('~class="ppl-card-r">Member<~', $html) && str_contains($html, '<p class="ppl-card-r">Official Volunteer</p>'));
ck('people page: no tier badge inside the cards any more', !str_contains($html, 'pcard-tier'));
ck('people page: the hero is the major-hero pattern: headline, then a side with the line and two buttons (join, organogram), no eyebrow',
   !str_contains($html, 'ppl-summary') && preg_match('~<header class="ppl-hero">(.*?)</header>~s', $html, $hm) === 1
   && str_contains($hm[1], '<div class="ppl-hero-grid">') && str_contains($hm[1], '<div class="ppl-hero-side">')
   && substr_count($hm[1], 'class="ppl-btn"') === 1 && str_contains($hm[1], '<a class="ppl-btn ppl-btn--line" href="/people/organogram/">See the organogram</a>')
   && !str_contains($hm[1], 'ppl-eyebrow') && !str_contains($hm[1], 'ppl-votm') && !str_contains($hm[1], '/academy/#membership'));
ck('people page: the hero shows a few faces (decorative) and the head count', isset($hm[1]) && str_contains($hm[1], '<span class="ppl-faces-row" aria-hidden="true">')
   && (bool) preg_match('~<p class="ppl-faces-t"><strong>[\d,]+ people</strong> serving Afrovanguard~', $hm[1]));
$heroCss = (string) file_get_contents(AV_ROOT . '/people/people.css');
ck('people page: the hero headline and grid match About and Projects', str_contains($heroCss, '.ppl-hero h1{font-weight:400;font-size:clamp(3.5rem,7.4vw,6.75rem);line-height:.95;')
   && str_contains($heroCss, '.ppl-hero-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,460px),1fr));gap:32px 72px;align-items:end}')
   && str_contains((string) file_get_contents(AV_ROOT . '/assets/site/avpj.css'), '.avpj-ihero h1{font-family:var(--av-serif);font-weight:400;font-size:clamp(3.5rem,7.4vw,6.75rem);line-height:.95;'));
ck('people page: initials avatar is decorative and tinted', (bool) preg_match('~<span class="ppl-av ppl-tint-[0-5]" aria-hidden="true">TV</span>~', $html));
ck('people page: a photo is used when there is one, laid over the initials so a missing file still shows them',
   (bool) preg_match('~<span class="ppl-av (ppl-tint-[0-5]) ppl-av--ph" aria-hidden="true">TE<img class="\1" src="/uploads/test-patron\.jpg" alt="" data-ini="TE"~', $html));
ck('people page: directory cards carry no tagline (it stays on the profile)', !str_contains($html, 'ppl-card-t'));
ck('people page: the script is a stamped file, not inline', (bool) preg_match('~<script src="/people/people\.js\?v=[0-9a-f]{10}" defer></script>~', $html));
ck('people page: Volunteer of the Month highlight, a strip after the hero', str_contains($html, 'class="ppl-votm"') && str_contains($html, 'Volunteer of the Month')
   && strpos($html, 'class="ppl-votm"') > strpos($html, '</header>', strpos($html, 'class="ppl-hero"')));
ck('people page: closes with the call to action to volunteer / membership', str_contains($html, 'Want to be part of the vanguard?')
   && str_contains($html, 'href="https://cacentre.afrovanguard.org.ng/volunteer"') && str_contains($html, 'href="/academy/#membership"'));
ck('people page: never links the members-only constitution', !str_contains($html, '/constitution/'));
ck('people page: an unsafe social URL is dropped, a real one kept with a name',
   !str_contains($html, 'javascript:alert') && str_contains($html, 'Test Leader Okafor on LinkedIn'));
ck('people page: breadcrumb uses the site pattern (› separators, aria-current)', str_contains($html, '<nav class="ppl-crumbs" aria-label="Breadcrumb"><ol class="av-crumbs"><li><a href="/">Home</a><span aria-hidden="true">›</span>')
   && str_contains($html, '<span aria-current="page">Our people</span>'));

ck('people layout: every card is one link with an arrow hint', substr_count($html, '<span class="ppl-go"') === substr_count($html, '<li class="ppl-card"') + substr_count($html, '<li class="ppl-team"'));
ck('people layout: Trustee cards carry the tagline, socials and a "View profile" hint (visual only)',
   str_contains($html, 'class="ppl-lead-t">Systems, not heroes.</p>') && str_contains($html, '<span class="ppl-lead-go" aria-hidden="true">View profile →</span>'));
$css = (string) file_get_contents(AV_ROOT . '/people/people.css');
ck('people layout: from 900px the content column keeps a gutter clear of both floating launchers',
   str_contains($css, '--ppl-fab-gutter:96px') && str_contains($css, 'calc(var(--ppl-fab-gutter) - max(0px,(100% - 1360px) / 2))')
   && (bool) preg_match('~@media \(min-width:900px\)\{\s*\.ppl-wrap\{--ppl-side:~', $css));
/* P46 reversed this: held to one line, a long name ran past its card. Names now wrap
   (tests/peoplephone.test.php), and the cards keep their "View profile" links level. */
ck('people layout: Leadership names wrap inside their card, at every width', !str_contains($css, '.ppl-lead-n{white-space:nowrap}') && str_contains($css, '.ppl-lead-go{align-self:flex-end;margin-left:0}'));
ck('people layout: the chips scroll sideways on phones with a fade edge', str_contains($css, 'overflow-x:auto') && str_contains($css, 'mask-image:linear-gradient'));
ck('people layout: filters and letters scroll sideways on phones with a fade edge, inside the column (no page overflow)',
   str_contains($css, '.ppl-frow,.ppl-az ul{flex-wrap:nowrap;overflow-x:auto') && str_contains($css, 'mask-image:linear-gradient')
   && str_contains($css, '.ppl-dtools{display:grid;grid-template-columns:minmax(0,1fr)') && str_contains($css, '.ppl-az ul{position:relative;'));
ck('people layout: motion is skipped when the visitor asks for less', str_contains($css, '@media (prefers-reduced-motion:reduce){.ppl-dgrid.is-in>li{animation:none}'));

$dirAt = strpos($html, 'id="ppl-directory"');
$above = $dirAt === false ? '' : substr($html, 0, $dirAt);   // everything before the A–Z directory
$sec = static function (string $h, string $id): string { return preg_match('~<section[^>]*\bid="' . preg_quote($id, '~') . '".*?</section>~s', $h, $mm) ? $mm[0] : ''; };
/* A name in a card is wrapped in its size span (P47, av_name_html). */
$nmLink = static fn(string $name): string => '~>(?:<span class="nm[^"]*"[^>]*>)?' . preg_quote(e($name), '~') . '(?:</span>)?</a>~';
$once = static fn(string $h, string $name) => preg_match_all($nmLink($name), $h);

/* ══ Trustees: one section, the top trustees first, then the Registered Trustees ══ */
$trSec = $sec($html, 'ppl-g-trustees');
preg_match_all('~<li class="ppl-lead"[^>]*>.*?class="ppl-lead-n"><a[^>]*>(?:<span class="nm[^"]*"[^>]*>)?([^<]+)~s', $trSec, $lm);
ck('people trustees: one "Trustees" section: President, Council Chairperson, COO, CFO, then the Registered Trustees',
   $lm[1] === ['Test Leader Okafor', 'Test Director Bello', $nm('Test Coo Adeyemi'), $nm('Test Cfo Balogun'), $nm('Pastor Test Trustee One'), $nm('Dr. Test Trustee Two')]);
ck('people trustees: the same card for all of them, each titled', substr_count($trSec, '<li class="ppl-lead"') === 6
   && str_contains($trSec, '<p class="ppl-lead-k">President and Chief Servant</p>') && str_contains($trSec, '<p class="ppl-lead-k">Chairperson, Governing Council</p>')
   && substr_count($trSec, '<p class="ppl-lead-k">Registered Trustee</p>') === 2);
ck('people trustees: no second trustees section or heading anywhere', substr_count($html, 'id="ppl-g-trustees"') === 1 && substr_count($html, '>Trustees</h2>') === 1
   && !str_contains($html, '>Registered Trustees</h2>') && !str_contains($html, 'id="ppl-leadership"'));
$dupe = [];
foreach (['Test Leader Okafor', 'Test Director Bello', $nm('Test Coo Adeyemi'), $nm('Test Cfo Balogun'), $nm('Pastor Test Trustee One'), $nm('Dr. Test Trustee Two')] as $n) if ($once($above, $n) !== 1) $dupe[] = $n;
ck('people trustees: nobody in Trustees is shown again above the directory (Council, Executive, Teams)', $above !== '' && !$dupe);
ck('people trustees: the Custodians sit beside them, as a sub-group of the section (the organogram links #ppl-b-custodians)',
   str_contains($trSec, 'id="ppl-b-custodians"') && $once($trSec, $nm('Test Custodian Ibe')) === 1 && $once($above, $nm('Test Custodian Ibe')) === 1);

/* ══ Patrons: all in one section, right after Trustees ══════════════════ */
$paSec = $sec($html, 'ppl-g-honorary');
preg_match_all('~<li class="ppl-pat[^"]*"[^>]*>.*?class="ppl-pat-n"><a[^>]*>(?:<span class="nm[^"]*"[^>]*>)?([^<]+)~s', $paSec, $pm);
ck('people patrons: one section with every patron (Honorary, directorate, institution), Grand Patron first, advisers last',
   $pm[1] === [$nm('Test Grand Patron Obi'), 'Test Patron Eze', $nm('Test Sts Patron Ade'), $nm('Test Academy Patron Ojo'), $nm('Test Adviser Kalu')]);
ck('people patrons: titled "Patrons and advisers" when there are advisers', str_contains($paSec, 'id="ppl-g-honorary-h">Patrons and advisers</h2>'));
ck('people patrons: each says what they are patron of', str_contains($paSec, '<p class="ppl-pat-of"><span class="ppl-pat-ofk">Patron of </span>Street-to-Stardom (STS)</p>')
   && str_contains($paSec, '<span class="ppl-pat-ofk">Patron of </span>Afrovanguard Academy</p>') && str_contains($paSec, '<p class="ppl-pat-k">Grand Patron</p>'));
ck('people patrons: the section comes straight after Trustees', strpos($html, 'id="ppl-g-trustees"') < strpos($html, 'id="ppl-g-honorary"')
   && preg_match('~id="ppl-g-trustees".*?</section>\s*(?:<\?php[^>]*>)?\s*<section[^>]*id="ppl-g-honorary"~s', $html) === 1);
$dupe = [];
foreach ([$nm('Test Grand Patron Obi'), 'Test Patron Eze', $nm('Test Sts Patron Ade'), $nm('Test Academy Patron Ojo'), $nm('Test Adviser Kalu')] as $n) if ($once($above, $n) !== 1) $dupe[] = $n;
ck('people patrons: no patron is shown again above the directory (not in their directorate or institution)', !$dupe);
ck('people patrons: a directorate patron is not counted in its team', (bool) preg_match('~>Street-to-Stardom \(STS\) <span class="ppl-sub-n">2</span></h3>~', $html));

/* ══ Leadership and Teams ══════════════════════════════════════════════ */
$leSec = $sec($html, 'ppl-leaders-rest');
ck('people leadership: Council, Board and Executive, after Patrons, without the trustees',
   strpos($html, 'id="ppl-g-honorary"') < strpos($html, 'id="ppl-leaders-rest"') && str_contains($leSec, 'id="ppl-g-executive"')
   && $once($leSec, $nm('Test Cto Nwosu')) === 1 && $once($leSec, 'Test Leader Okafor') === 0);
ck('people leadership: a Project Director sits on the Board', str_contains($leSec, 'id="ppl-g-board"') && $once($leSec, $nm('Test Sts Director Sodade')) === 1);
$tmSec = $sec($html, 'ppl-g-directorates');
ck('people teams: each directorate is its own list of people, as before, with its count',
   str_contains($tmSec, 'id="ppl-b-sts"') && str_contains($tmSec, '<h3 class="ppl-sub-h">Street-to-Stardom (STS) <span class="ppl-sub-n">')
   && str_contains($html, 'id="ppl-g-volunteers"') && strpos($html, 'id="ppl-g-directorates"') < strpos($html, 'id="ppl-directory"'));
$stsBody = substr($tmSec, (int) strpos($tmSec, 'id="ppl-b-sts"'));
ck('people teams: the lead is listed first in their team',
   ($p = strpos($stsBody, '<li')) !== false && str_contains(substr($stsBody, $p, (int) strpos($stsBody, '</li>', $p) - $p), e($nm('Test Sts Director Sodade'))));
ck('people teams: no summary cards in place of people', !str_contains($html, 'class="ppl-team-grid"'));

/* ══ The directory: A to Z, paged, filtered by links ═══════════════════ */
$dSec = $sec($html, 'ppl-directory');
ck('people directory: everyone listable, A to Z by the filed name (titles skipped)', preg_match($nmLink($nm('Dr. Test Trustee Two')), $dSec) === 1
   && av_people_sort_name('Dr. Yemi') === 'Yemi' && av_people_sort_name('Pastor Yemisi Israel') === 'Yemisi Israel' && av_people_sort_name('Dr.') === 'Dr.'
   && av_people_letter(['name' => 'Ọlá Ade']) === 'O' && av_people_letter(['name' => '1st Person']) === '#');
ck('people directory: a GET search form that works without script, a live status, filters and letters as links (nofollow)',
   str_contains($dSec, '<form class="ppl-dsearch" role="search" action="/people/#ppl-directory" method="get" data-ppl-form>')
   && str_contains($dSec, 'role="status" aria-live="polite"') && str_contains($dSec, '<nav class="ppl-facets" aria-label="Filter by team"')
   && str_contains($dSec, '<nav class="ppl-az" aria-label="Filter by first letter"') && str_contains($dSec, 'href="/people/?g=patrons#ppl-directory" rel="nofollow"'));
ck('people directory: a letter nobody is filed under is shown, not linked', (bool) preg_match('~<span aria-disabled="true" data-letter="Q">Q</span>~', $dSec));
ck('people directory: the hero has a search to the directory', str_contains($html, '<form class="ppl-hsearch" role="search" action="/people/#ppl-directory" method="get"'));

// Pages: enough people for three pages.
$bulk = [];
for ($i = 0; $i < 100; $i++) $bulk[] = $mk(['name' => sprintf('Zed Pager%03d %s', $i, $sfx), 'role' => 'Official Volunteer', 'body' => 'official-volunteers', 'office' => 'official-volunteer']);
$all = array_map('av_team_member_dict', av_team_public_rows($pdo));
$n = count($all);
$cards = static fn(string $h) => preg_match('~<ul class="ppl-grid ppl-dgrid" id="ppl-results">(.*?)</ul>~s', $h, $mm) ? substr_count($mm[1], '<li class="ppl-card"') : -1;
$p1 = render_page(AV_ROOT . '/people/index.php');
ck('people pages: 48 to a page, with the page numbers as links', AV_PEOPLE_PER_PAGE === 48 && $cards($p1) === 48
   && str_contains($p1, 'href="/people/?page=2#ppl-directory" rel="next" data-page="2"') && str_contains($p1, 'aria-current="page" data-page="1"'));
ck('people pages: page 1 is /people/, indexable', str_contains($p1, '<link rel="canonical" href="' . e(rtrim(SITE_URL, '/')) . '/people/" />') && !str_contains($p1, 'noindex'));
ck('people pages: the HTML stays small however many people (only one page of cards)', strlen($p1) < 260000);
$p2 = render_page(AV_ROOT . '/people/index.php', ['page' => '2']);
preg_match_all('~data-id="(\d+)"~', (string) (preg_match('~id="ppl-results">(.*?)</ul>~s', $p1, $a1) ? $a1[1] : ''), $i1);
preg_match_all('~data-id="(\d+)"~', (string) (preg_match('~id="ppl-results">(.*?)</ul>~s', $p2, $a2) ? $a2[1] : ''), $i2);
$alpha = array_map(static fn($m) => (int) $m['id'], av_people_alpha($all));
ck('people pages: page 2 is the next 48 in order, no overlap', $cards($p2) === 48 && array_map('intval', $i2[1]) === array_slice($alpha, 48, 48)
   && !array_intersect($i1[1], $i2[1]) && array_map('intval', $i1[1]) === array_slice($alpha, 0, 48));
ck('people pages: page 2 is canonical to itself (not to page 1), with previous and next', str_contains($p2, '<link rel="canonical" href="' . e(rtrim(SITE_URL, '/')) . '/people/?page=2" />')
   && str_contains($p2, 'rel="prev" data-page="1"') && str_contains($p2, '(page 2)') && !str_contains($p2, 'noindex'));
$last = (int) ceil($n / 48);
$pX = render_page(AV_ROOT . '/people/index.php', ['page' => '999']);
ck('people pages: a page past the end shows the last page', $cards($pX) === $n - 48 * ($last - 1) && str_contains($pX, 'aria-current="page" data-page="' . $last . '"') && !str_contains($pX, 'rel="next"'));
$pBad = render_page(AV_ROOT . '/people/index.php', ['page' => '-3x']);
ck('people pages: a page that is not a number is page 1', $cards($pBad) === 48 && str_contains($pBad, 'aria-current="page" data-page="1"'));
$q = av_people_query(['q' => str_repeat('a', 200), 'g' => 'nonsense', 'letter' => 'ab', 'page' => '0']);
ck('people pages: the query is cleaned (search ≤ 80, unknown filter and letter dropped, page ≥ 1)', mb_strlen($q['q']) === 80 && $q['g'] === '' && $q['letter'] === '' && $q['page'] === 1);
$D = av_people_directory($all, ['page' => 3], 48);
ck('people pages: the pure paging agrees (total, pages, slice)', $D['total'] === $n && $D['pages'] === $last && $D['page'] === min(3, $last) && count($D['items']) === min(48, $n - 96));

// Search and filters, on the server.
$s1 = render_page(AV_ROOT . '/people/index.php', ['q' => 'Pager042']);
ck('people search: ?q= finds the person, and only them', $cards($s1) === 1 && preg_match($nmLink('Zed Pager042 ' . $sfx), $s1) === 1 && str_contains($s1, 'Showing 1 person'));
ck('people search: a filtered view is noindex, follow and canonical to the directory', str_contains($s1, 'content="noindex, follow"')
   && str_contains($s1, '<link rel="canonical" href="' . e(rtrim(SITE_URL, '/')) . '/people/" />'));
ck('people search: forgives one typo in a long word, and folds accents', av_people_directory($all, ['q' => 'Sodaed'])['total'] >= 1
   && av_people_match(av_people_fold('Ọlá Adébáyọ̀'), 'ola adebayo') && !av_people_match('ada okafor', 'zzzzz'));
ck('people search: matches role, team and place too', av_people_directory($all, ['q' => 'egbeda'])['total'] === 1 && av_people_directory($all, ['q' => 'chief technology'])['total'] === 1);
ck('people search: never matches an email', av_people_directory($all, ['q' => 'xss@x.example'])['total'] === 0 && av_people_directory($all, ['q' => 'consented@x'])['total'] === 0);
$g1 = render_page(AV_ROOT . '/people/index.php', ['g' => 'sts']);
preg_match_all('~class="ppl-card-n"><a[^>]*>(?:<span class="nm[^"]*"[^>]*>)?([^<]+)~', (string) (preg_match('~id="ppl-results">(.*?)</ul>~s', $g1, $gg) ? $gg[1] : ''), $gn);
ck('people filter: ?g=sts lists that team only, without its patron', $gn[1] === [$nm('Test Sts Director Sodade'), $nm('Test Sts Volunteer Faith')]
   && str_contains($g1, 'data-g="sts" href="/people/?g=sts#ppl-directory" rel="nofollow" aria-current="true"'));
ck('people filter: its group shows its teams as a second row', str_contains($g1, '<ul class="ppl-frow ppl-frow--sub">'));
$gp = av_people_directory($all, ['g' => 'patrons']);
ck('people filter: ?g=patrons has every patron and adviser', $gp['total'] === 5);
ck('people filter: ?g=trustees has the top trustees and the Registered Trustees', av_people_directory($all, ['g' => 'trustees'])['total'] === 6);
ck('people filter: ?g=board includes the Project Directors', in_array($stsPd, array_map(static fn($m) => (int) $m['id'], av_people_directory($all, ['g' => 'board'])['items']), true));
$lz = av_people_directory($all, ['letter' => 'Z']);
ck('people filter: ?letter=Z and the counts each filter shows (with the other filters on)', $lz['total'] === 100 && $lz['facets']['volunteers'] === 100 && $lz['facets']['patrons'] === 0
   && av_people_directory($all, ['g' => 'patrons'])['letters']['T'] === 5);
$none = render_page(AV_ROOT . '/people/index.php', ['q' => 'qqqqzzzz']);
ck('people filter: nothing found says so, with a way back', $cards($none) === 0 && preg_match('~<div class="ppl-empty" id="ppl-empty">~', $none) === 1
   && str_contains($none, 'No one matches “<span data-ppl-empty-q>qqqqzzzz</span>”') && str_contains($none, 'data-ppl-reset>Clear search and filters</a>'));
$xq = render_page(AV_ROOT . '/people/index.php', ['q' => '"><script>alert(2)</script>']);
ck('people filter: the search is escaped wherever it is echoed', !str_contains($xq, '<script>alert(2)') && str_contains($xq, '&quot;&gt;&lt;script&gt;alert(2)'));
ck('people page: a name or role with markup is escaped, never markup', !str_contains($html . $p1 . $pX, '<script>alert(1)') && !str_contains($html . $pX, '<b>Boss</b>')
   && str_contains($html . $p1 . $pX, '&lt;script&gt;alert(1)&lt;/script&gt; &quot;Quote&quot;'));

/* ══ The feed (people/feed.php): what the script filters from ══════════ */
foreach (glob(AV_ROOT . '/db/cache/rl/people_feed_*') ?: [] as $f) @unlink($f);
defined('PPL_FEED_MAX') || define('PPL_FEED_MAX', 3);
$raw = render_page(AV_ROOT . '/people/feed.php');
$feed = json_decode($raw, true);
$fIds = array_map(static fn($p) => $p['id'], $feed['people'] ?? []);
$listIds = array_map(static fn($m) => (int) $m['id'], $all);
sort($fIds); sort($listIds);
ck('people feed: JSON of every listable person and nobody else', is_array($feed) && $fIds === $listIds && !in_array($synNo, $fIds, true) && !in_array($sysAdm, $fIds, true) && !in_array($off, $fIds, true));
$keys = [];
foreach ($feed['people'] ?? [] as $p) $keys += array_flip(array_keys($p));
ck('people feed: only the card\'s public fields', array_keys($keys) === ['id', 'n', 'u', 'r', 'd', 'p', 'i', 't', 'f', 'l', 'h']);
ck('people feed: no email, birthday, bio or link anywhere in it', !str_contains($raw, '@x.example') && !str_contains($raw, 'linkedin') && !preg_match('~"(email|birthday|bio|socials|phone)"~', $raw));
ck('people feed: in directory order, with the filters each person answers to', ($feed['people'][0]['id'] ?? 0) === $alpha[0]
   && in_array('patrons', $feed['people'][array_search($stsPat, array_column($feed['people'], 'id'), true)]['f'] ?? [], true)
   && ($feed['people'][array_search($stsPat, array_column($feed['people'], 'id'), true)]['f'] ?? []) === ['patrons']);
ck('people feed: markup in a name cannot break out (JSON escapes < > & \' ")', !str_contains($raw, '<script') && str_contains($raw, '\\u003Cscript\\u003E'));
ck('people feed: a photo that is not a site path or https is dropped', av_people_photo('javascript:alert(1)') === '' && av_people_photo('//evil.example/x.jpg') === ''
   && av_people_photo('/uploads/a.jpg') === '/uploads/a.jpg' && av_people_photo('https://x.example/a.jpg') === 'https://x.example/a.jpg');
render_page(AV_ROOT . '/people/feed.php'); render_page(AV_ROOT . '/people/feed.php');
$limited = json_decode(render_page(AV_ROOT . '/people/feed.php'), true);
ck('people feed: rate-limited per visitor (the next request past the limit is refused, with no people)', is_array($limited) && ($limited['ok'] ?? null) === false && !isset($limited['people']));
foreach (glob(AV_ROOT . '/db/cache/rl/people_feed_*') ?: [] as $f) @unlink($f);
$feedSrc = (string) file_get_contents(AV_ROOT . '/people/feed.php');
ck('people feed: GET only, reads the public rows, answers 429 when limited', str_contains($feedSrc, "av_rate_ok('people_feed'") && str_contains($feedSrc, '429')
   && str_contains($feedSrc, 'av_team_public_rows(') && str_contains($feedSrc, "'Use GET.'"));

foreach (array_merge($extra, $bulk) as $xid) $pdo->prepare('DELETE FROM team WHERE id = ?')->execute([$xid]);
$pdo->exec("UPDATE team SET body = '', office = ''");
$html3 = render_page(AV_ROOT . '/people/index.php');
ck('people page: with no trustees and no patrons placed, those sections are left out cleanly', !str_contains($html3, 'id="ppl-g-trustees"') && str_contains($html3, 'id="ppl-directory"'));

/* ══ The profile ═══════════════════════════════════════════════════════ */
$prof = render_page(AV_ROOT . '/people/index.php', ['id' => (string) $patron]);
ck('people profile: renders the person', preg_match('~<h1>(?:<span class="nm[^"]*"[^>]*>)?Test Patron Eze(?:</span>)?</h1>~', $prof) === 1 && str_contains($prof, 'class="ppl ppl-profile"'));
ck('people profile: says where they sit, linked to that place on the organogram',
   str_contains($prof, '<p class="ppl-eyebrow"><a class="ppl-where" href="/people/organogram/#org-along-honorary">Honorary Patrons and advisers<span class="av-sr"> (see where this sits on the organogram)</span></a></p>'));
ck('people profile: the breadcrumb is a list with › separators, not " · "', str_contains($prof, '<li><a href="/people/">Our people</a><span aria-hidden="true">›</span></li><li><span aria-current="page">Test Patron Eze</span>')
   && !str_contains($prof, '<span aria-hidden="true"> · </span>'));
ck('people profile: a link back to the directory (the script points it at the filtered view)', str_contains($prof, 'class="ppl-back" href="/people/" data-ppl-back'));
ck('people profile: loads the people script', (bool) preg_match('~<script src="/people/people\.js\?v=[0-9a-f]{10}" defer></script>~', $prof));
ck('people profile: nothing listed → the next step is Contact Afrovanguard, not "Get in touch"',
   str_contains($prof, 'id="ppl-next-h">Want to reach Test?</h2>') && str_contains($prof, '<a class="ppl-btn ppl-btn--block" href="/contact.html">Contact Afrovanguard</a>') && !str_contains($prof, '>Get in touch<'));
$next = static fn(string $h) => preg_match('~<section class="ppl-pcard ppl-next".*?</section>~s', $h, $nm) ? $nm[0] : '';
$profL = $next(render_page(AV_ROOT . '/people/index.php', ['id' => (string) $lead]));
ck('people profile: a listed social → an icon under the name; "Get in touch" points to it and to Afrovanguard',
   str_contains($profL, 'id="ppl-next-h">Get in touch</h2>') && str_contains($profL, 'through the links above')
   && str_contains(render_page(AV_ROOT . '/people/index.php', ['id' => (string) $lead]), '<span class="av-sr">Test Leader Okafor on LinkedIn</span>')
   && !str_contains($profL, 'mailto:') && !str_contains($profL, 'javascript:alert'));
$mailer = $mk(['name' => 'Test Mailer Ade', 'role' => 'Patron', 'tier' => 'patron', 'socials' => json_encode(['email' => 'ade@x.example'])]);
$profM = render_page(AV_ROOT . '/people/index.php', ['id' => (string) $mailer]);
ck('people profile: a listed email → an "Email <first name>" button, not repeated as a link in "Get in touch" (the hero shows it once as an icon)',
   str_contains($profM, '<a class="ppl-btn ppl-btn--block" href="mailto:ade@x.example">Email Test</a>') && substr_count($next($profM), 'mailto:ade@x.example') === 1
   && substr_count($profM, 'mailto:ade@x.example') === 2 && str_contains($profM, '>Get in touch</h2>'));
$bad = $mk(['name' => 'Test Badmail Ade', 'role' => 'Patron', 'tier' => 'patron', 'email' => 'account@x.example', 'socials' => json_encode(['email' => 'not-an-email'])]);
$profB = $next(render_page(AV_ROOT . '/people/index.php', ['id' => (string) $bad]));
ck('people profile: an invalid listed email, or only an account email, never offers "Get in touch"',
   str_contains($profB, 'Contact Afrovanguard') && !str_contains($profB, 'mailto:') && !str_contains($profB, 'account@x.example'));
$pdo->prepare('DELETE FROM team WHERE id IN (?, ?)')->execute([$mailer, $bad]);
$profV = render_page(AV_ROOT . '/people/index.php', ['id' => (string) $curated]);
ck('people profile: related people are from the same body and listable only',
   str_contains($profV, 'More from Official Volunteers') && str_contains($profV, 'Test Second Volunteer') && str_contains($profV, 'Test Consented Synced')
   && !str_contains($profV, 'Test Unconsented Synced') && !str_contains($profV, 'Test Patron Eze'));
ck('people profile: the role line shows the office for "Member"', str_contains($profV, '<p class="ppl-prole">Official Volunteer</p>'));
ck('people profile: the Volunteer of the Month badge', str_contains($profV, 'class="ppl-badge"'));
foreach (['unconsented synced' => $synNo, 'system account' => $sysAdm, 'organisation account' => $sysOrg, 'inactive' => $off, 'missing' => 999999] as $why => $hid) {
    /* The suite has sent output already, so the status line cannot be read
       back here; the page drawn is the 404 page (av_error_render, mood "lost"). */
    $h = render_page(AV_ROOT . '/people/index.php', ['id' => (string) $hid]);
    ck("people profile: 404 for a hidden row ($why)", str_contains($h, 'data-mood="lost"') && !str_contains($h, 'class="ppl ppl-profile"'));
}

/* ══ The script ════════════════════════════════════════════════════════ */
$js = (string) file_get_contents(AV_ROOT . '/people/people.js');
ck('people js: one fetch of the feed, then everything in the browser', substr_count($js, "fetch('/people/feed.php'") === 1 && str_contains($js, 'if (data) return Promise.resolve(data);'));
ck('people js: the same search rules as the server (accents, one typo in 5+ letters)', str_contains($js, "normalize('NFD')") && str_contains($js, 'function within1(') && str_contains($js, 'w.length < 5'));
ck('people js: typing is debounced and kept in the address with replaceState; clicks push, Back pops',
   str_contains($js, 'setTimeout(function () { go(fromBox()); }, 200)') && str_contains($js, 'history.replaceState(') && str_contains($js, 'history.pushState(')
   && str_contains($js, "addEventListener('popstate'"));
ck('people js: the count goes to the role="status" region', str_contains($js, 'status.textContent ='));
ck('people js: cards and marks are built as nodes (no innerHTML)', str_contains($js, "createElement('mark')") || str_contains($js, "el('mark'")) ;
ck('people js: never innerHTML or inline display styles', !str_contains($js, 'innerHTML') && !str_contains($js, 'style.display'));
ck('people js: a failed feed falls back to following the link', str_contains($js, 'location.href = href(st)'));
ck('people js: a page change moves focus to the directory heading', str_contains($js, 'heading.focus({ preventScroll: true })'));
ck('people js: the way back from a profile is same-origin /people/ only, rebuilt from our own keys',
   str_contains($js, 'r.origin === location.origin && r.pathname === \'/people/\'') && str_contains($js, "var KEYS = ['q', 'g', 'letter', 'page'];") && str_contains($js, "'/people/?' + qs + '#ppl-directory'"));
ck('people js: storage is guarded (private windows)', str_contains($js, 'try { if (v === undefined) return sessionStorage'));

$pdo->exec('DELETE FROM team');
$htmlE = render_page(AV_ROOT . '/people/index.php');
ck('people page: an empty directory shows the note, no directory and no filters', str_contains($htmlE, 'Our directory is being prepared') && !str_contains($htmlE, 'id="ppl-directory"') && !str_contains($htmlE, 'class="ppl-fchip"'));

/* ══ Initials tints: clearly a colour of their own on every ground ═════ */
$tintCss = (string) file_get_contents(AV_ROOT . '/people/people.css');
$tok = (string) file_get_contents(AV_ROOT . '/assets/site/av-tokens.css');
$hex = static function (string $src, string $name): string { return preg_match('~' . preg_quote($name, '~') . ':\s*(#[0-9A-Fa-f]{6})~', $src, $mm) ? $mm[1] : ''; };
$lum = static function (string $h): float {
    $c = array_map(static fn($i) => hexdec(substr($h, $i, 2)) / 255, [1, 3, 5]);
    $c = array_map(static fn($x) => $x <= 0.04045 ? $x / 12.92 : (($x + 0.055) / 1.055) ** 2.4, $c);
    return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
};
$ratio = static function (string $a, string $b) use ($lum): float { $x = $lum($a); $y = $lum($b); return (max($x, $y) + 0.05) / (min($x, $y) + 0.05); };
$grounds = ['sand (profile hero)' => $hex($tok, '--av-sand'), 'paper (directory)' => $hex($tok, '--av-paper'), 'white (cards)' => $hex($tok, '--av-white'), 'stone-3' => $hex($tok, '--av-stone-3')];
ck('people tints: the grounds are read from the tokens', !in_array('', $grounds, true));
for ($t = 0; $t < 6; $t++) {
    $bg = $hex($tintCss, "--ppl-tint-$t"); $ink = $hex($tintCss, "--ppl-tint-$t-ink");
    $worst = $bg === '' ? 0.0 : min(array_map(static fn($g) => $ratio($bg, $g), $grounds));
    ck("people tints: tint $t ($bg) stands apart from every ground (≥ 1.4:1, worst " . round($worst, 2) . ')', $bg !== '' && $worst >= 1.4);
    ck("people tints: tint $t's initials ($ink) are ≥ 4.5:1 on it (" . ($bg && $ink ? round($ratio($bg, $ink), 2) : 0) . ')', $bg !== '' && $ink !== '' && $ratio($bg, $ink) >= 4.5);
    ck("people tints: .ppl-tint-$t uses its pair", str_contains($tintCss, ".ppl-tint-$t,.ppl img.ppl-tint-$t{background:var(--ppl-tint-$t);color:var(--ppl-tint-$t-ink)}"));
}
ck('people tints: no neutral stone or sand tint (it was nearly the profile hero\'s colour)', !preg_match('~\.ppl-tint-\d[^{]*\{background:var\(--av-(sand|stone)~', $tintCss));
ck('people tints: the profile hero is still sand, the tints\' reference ground', str_contains($tintCss, '.ppl-hero,.ppl-phero{position:relative;overflow:hidden;isolation:isolate;background:var(--av-sand);'));
ck('people tints: high contrast (light and dark) rings the avatar and the photo box, which it paints in the page ground',
   str_contains($tintCss, 'html.a11y-hc .ppl :is(.ppl-av,.ppl-pini){outline:2px solid var(--hc-fg);outline-offset:-2px}'));
