<?php
/**
 * tests/calendarlayout.test.php — the month page laid out cleanly, and expression addresses that
 * forward (P69).
 *
 * Pinned: the programme week is one label in a gutter beside each week (never a stripe per
 * session), projects are bars inside the week's days, the month opens with two tidy lists
 * (Programme, Projects) instead of run-on lines, the phone hides the colour key, and
 * /project/sts (singular) or /projects/street-to-stardom forward to the real page on the local
 * router and, for any host, from 404.html.
 */
declare(strict_types=1);

$page = (string) file_get_contents(AV_ROOT . '/events/calendar.php');
$css = (string) file_get_contents(AV_ROOT . '/assets/site/avcal.css');
ck('calendarlayout: each week has a gutter label for the programme, spanning its rows', str_contains($page, '<th scope="row" class="avcal-wk')
   && str_contains($page, 'rowspan="<?= $rows ?>"') && str_contains($page, 'Week <?= (int) $b[\'week\'] ?> of <?= (int) $b[\'of\'] ?>'));
ck('calendarlayout: only projects become bars; the programme never does', str_contains($page, "\$proj = array_values(array_filter(\$bands, static fn(\$b) => \$b['kind'] === 'project'))")
   && str_contains($page, "foreach (\$proj as \$b):") && !str_contains($page, "' · week ' ."));
ck('calendarlayout: bars sit in fixed rows so a day outside the month cannot push them down', str_contains($page, 'grid-template-rows:repeat(') && str_contains($page, "avcal-r' . min(\$projN + 1, 4)")
   && str_contains($css, '.avcal-bandout{grid-row:1/-1;'));
ck('calendarlayout: the month opens with two lists, not run-on lines', str_contains($page, 'class="avcal-overview"') && str_contains($page, '>Programme</h3>') && str_contains($page, '>Projects</h3>')
   && !str_contains($page, 'avcal-season'));
ck('calendarlayout: a break carries no repeated "Break" note, and a public project no "Project" note', !str_contains($page, ": 'Break' ?>") && !str_contains($page, ": 'Project' ?>"));
ck('calendarlayout: on a phone the key is hidden and the summary is one column', str_contains(substr($css, (int) strpos($css, '@media (max-width:760px)')), '.avcal-legend{display:none}')
   && str_contains($css, '.avcal-overview{grid-template-columns:minmax(0,1fr)'));
ck('calendarlayout: a place, a project and its dates never break mid-phrase', str_contains($page, "'<span class=\"avcal-mi\">' . e(\$m) . '</span>'") && str_contains($css, '.avcal-mi{white-space:nowrap}'));

/* The alias rule, lifted out of router.php so it can run without routing a request. */
$router = (string) file_get_contents(AV_ROOT . '/router.php');
ck('calendarlayout: the router forwards with the alias rule before it falls through', str_contains($router, 'if (($to = av_project_alias($uri)) !== null)')
   && strpos($router, 'av_project_alias($uri)') < strpos($router, 'http_response_code(404)'));
preg_match('~function av_project_alias\(string \$uri\): \?string\s*\{.*?\n\}~s', $router, $fm);
if (!function_exists('av_project_alias')) eval(str_replace('function av_project_alias', 'function av_project_alias', $fm[0] ?? 'function av_project_alias(string $u): ?string { return null; }'));
$cases = ['/project/sts' => '/projects/sts/', '/project/sts/' => '/projects/sts/', '/project' => '/expressions/', '/project/' => '/expressions/', '/projects/' => '/expressions/', '/projects' => '/expressions/',
          '/project/sts/lcasp/' => '/projects/sts/lcasp/', '/projects/street-to-stardom' => '/projects/sts/', '/projects/Techome/' => '/projects/techhome/',
          '/projects/kingdom-advancement-project/' => '/projects/kap/', '/projects/business-executive-club' => '/projects/bec/', '/Project/kap' => '/projects/kap/'];
$bad = []; foreach ($cases as $in => $want) if (av_project_alias($in) !== $want) $bad[] = $in . ' → ' . var_export(av_project_alias($in), true);
ck('calendarlayout: /project/… and the long names land on the real page' . ($bad ? ' (' . implode('; ', $bad) . ')' : ''), !$bad);
ck('calendarlayout: real pages and unknown names are left alone', av_project_alias('/projects/sts/') === null && av_project_alias('/expressions/') === null
   && av_project_alias('/projects/nope/') === null && av_project_alias('/projectsx') === null && av_project_alias('/events/') === null);
$e404 = (string) file_get_contents(AV_ROOT . '/404.html');
ck('calendarlayout: 404.html forwards the same addresses on a host where the server rule did not arrive', str_contains($e404, "'street-to-stardom':'sts'") && str_contains($e404, "'kingdom-advancement-project':'kap'")
   && str_contains($e404, 'l.replace(') && str_contains($e404, "P=m[1].toLowerCase()==='projects'") && str_contains($e404, 'if(P&&!k)return'));
