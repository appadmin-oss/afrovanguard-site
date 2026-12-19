<?php
/**
 * tests/expressions.test.php — the seven are "Expressions" (ADR 0075).
 *
 * Street-To-Stardom, Techome, MediaPro, Kingdom Advancement Project, Africa
 * GATES, Business Executive Club and Career Hub are Afrovanguard's
 * expressions. "Project" means the work members run (work_projects). If the
 * old word creeps back into the menus or the main pages, a visitor sees two
 * things called "projects" again. The URLs stay /projects/<slug>/.
 */
declare(strict_types=1);

require_once AV_ROOT . '/partials/avh-chrome.php';

$read = static fn(string $f): string => (string) file_get_contents(AV_ROOT . '/' . $f);
$c = avh_chrome_html();

/* Menus: the static chrome and the PHP page nav. */
ck('expressions: static nav names the menu Expressions', str_contains($c['nav'], '>Expressions<'));
ck('expressions: static nav links "All expressions" to /expressions/ (ADR 0079)', str_contains($c['nav'], '<a href="/expressions/">All expressions</a>'));
ck('expressions: static nav keeps a way to the project records (the directory, ADR 0078)', str_contains($c['nav'], '<a href="/projects/records/">Every project</a>') && str_contains($c['nav'], '<a href="/projects/across/">Across Afrovanguard</a>'));
ck('expressions: static nav no longer says "All projects"', !str_contains($c['nav'], 'All projects'));
ck('expressions: static footer group is Expressions', str_contains($c['foot'], 'Expressions'));
$partials = $read('lib/partials.php');
ck('expressions: PHP nav label is Expressions', str_contains($partials, "'Expressions'"));
ck('expressions: PHP nav feature says seven expressions', str_contains($partials, 'Seven expressions, one vision'));

/* The pages that introduce the seven. */
$idx = $read('expressions/index.html');
ck('expressions: /projects/ title says expressions', (bool) preg_match('~<title>[^<]*Expressions~i', $idx));
ck('expressions: /projects/ heads its list "Seven expressions"', str_contains($idx, 'Seven expressions'));
ck('expressions: /projects/ no longer says "Seven projects"', stripos($idx, 'Seven projects') === false);
$home = $read('index.html');
ck('expressions: home says seven expressions', stripos($home, 'Seven expressions') !== false);
ck('expressions: home ticker says 7 Expressions', str_contains($home, '7 Expressions') && !str_contains($home, '7 Projects'));
$detail = $read('projects/_detail.php');
ck('expressions: an expression page offers "Other expressions"', str_contains($detail, 'Other expressions'));
ck('expressions: an expression page breadcrumb says Expressions', str_contains($detail, 'Expressions'));
foreach (['projects/record.php', 'projects/partners/index.php'] as $f)
    ck("expressions: $f breadcrumb says Expressions", str_contains($read($f), "['name' => 'Expressions', 'url' => \$S . '/expressions/']"));
ck('expressions: partners page says seven expressions', str_contains($read('projects/partners/index.php'), 'seven expressions') && stripos($read('projects/partners/index.php'), 'seven initiatives') === false);
ck('expressions: partnership form asks "Which expression"', str_contains($read('partner/index.php'), "'Which expression'"));

/* Chioma and the facts behind /llms.txt answer with the new name. */
$facts = SiteFacts::markdown();
ck('expressions: site facts list the seven under "## Expressions"', str_contains($facts, '## Expressions') && !str_contains($facts, '## Projects'));
ck('expressions: site facts say what a project is now', str_contains($facts, 'The work members run is called a project.'));
ck('expressions: Chioma greets with seven expressions', str_contains($read('lib/Chioma.php'), 'with seven expressions.'));

/* Members choose an expression for their project. */
ck('expressions: portal project form label is Expression', str_contains($read('portal/views/projects.php'), 'Expression'));
$wp = $read('lib/WorkProjects.php');
ck("expressions: WorkProjects refuses with the new word", str_contains($wp, "Choose one of Afrovanguard\\'s expressions, or none."));

/* Proper names keep "Project": the rename is of the category, not of names. */
$content = $read('lib/projects_content.php');
ck('expressions: "Kingdom Advancement Project" keeps its name', str_contains($content, 'Kingdom Advancement Project'));
ck('expressions: LCASP keeps its full name', str_contains($read('lib/SiteFacts.php'), 'Lagos Community Schools Advancement Project'));

/* URLs do not move: links and bookmarks keep working. */
ck('expressions: the seven still live under /projects/', str_contains($c['nav'], 'href="/projects/sts/"') || str_contains($c['nav'], 'href="/projects/'));
