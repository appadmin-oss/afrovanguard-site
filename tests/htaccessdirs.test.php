<?php
/**
 * tests/htaccessdirs.test.php — a folder's own .htaccess must not hide the root's rewrites.
 *
 * Apache does not merge mod_rewrite rules: a folder whose .htaccess turns RewriteEngine On
 * replaces the root rules for every URL under it. /people/<id>-<slug>/impact/ 404'd on the
 * live site for that reason (the rule was only in the root file). Pinned: every root
 * RewriteRule for a path under such a folder has a matching rule in that folder's file.
 */
declare(strict_types=1);

$rootRules = [];
foreach (file(AV_ROOT . '/.htaccess') ?: [] as $line) {
    if (preg_match('/^\s*RewriteRule\s+\^(\S+)\s+(\S+)/', $line, $m)) $rootRules[] = [$m[1], $m[2]];
}
$dirs = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(AV_ROOT, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    if ($f->getFilename() !== '.htaccess' || $f->getPath() === AV_ROOT) continue;
    $rel = substr($f->getPath(), strlen(AV_ROOT) + 1);
    if (preg_match('~^(vendor|node_modules|\.git)(/|$)~', $rel)) continue;
    $txt = (string) file_get_contents($f->getPathname());
    if (preg_match('/^\s*RewriteEngine\s+On/mi', $txt)) $dirs[$rel] = $txt;
}
$missing = [];
foreach ($dirs as $rel => $txt) {
    $prefix = str_replace('/', '\/', $rel) . '/';
    foreach ($rootRules as [$pat, $target]) {
        $plain = str_replace('\/', '/', $pat);
        if (!str_starts_with($plain, $rel . '/')) continue;
        /* A deeper folder with its own rewrites answers for its paths instead. */
        foreach (array_keys($dirs) as $deeper) if ($deeper !== $rel && str_starts_with($deeper, $rel . '/') && str_starts_with($plain, $deeper . '/')) continue 2;
        if (str_starts_with($target, 'http') || str_contains($pat, '(/|$)')) continue;  // redirects off-site and blocks still match before the folder
        $local = substr($plain, strlen($rel) + 1);
        $localTarget = str_starts_with($target, $rel . '/') ? substr($target, strlen($rel) + 1) : $target;
        if (!str_contains($txt, '^' . $local) || !str_contains($txt, explode('?', $localTarget)[0])) $missing[] = "$rel: ^$plain → $target";
    }
}
ck('htaccess: folders with their own rewrites repeat the root rules under them' . ($missing ? ' — missing: ' . implode('; ', $missing) : ''), $missing === []);
ck('htaccess: diary reference codes are routed inside diary/', str_contains($dirs['diary'] ?? '', 'RewriteRule ^([A-Za-z]{3}-[0-9]{4}-[0-9]{4,})/?$ article.php?code=$1 [L,QSA]'));
ck('htaccess: the impact record is routed inside people/', str_contains($dirs['people'] ?? '', 'RewriteRule ^([0-9]+)(?:-[^/]*)?/impact/?$ impact.php?id=$1 [L,QSA]'));

/* The dev router must serve every feed and file URL the host rewrites, or a
   page links to something that works live but 404s in a local check
   (/give/feed.xml did, until it was added). */
$routerSrc = (string) file_get_contents(AV_ROOT . '/router.php');
$missing = []; $checked = 0;
foreach ($rootRules as [$pat, $to]) {
    if (!preg_match('/^([a-z0-9\/_-]+)\\\\\.(xml|json|ics|txt)\$$/i', $pat, $m)) continue;
    $path = '/' . $m[1] . '.' . $m[2]; $checked++;
    if (!str_contains($routerSrc, "'" . $path . "'")) $missing[] = $path;
}
ck('the host rewrites at least the eight known feed and file URLs', $checked >= 8);
ck('the dev router serves every feed or file URL the host rewrites' . ($missing ? ' (missing: ' . implode(', ', $missing) . ')' : ''), $missing === []);
