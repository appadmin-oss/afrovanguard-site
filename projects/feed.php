<?php
/**
 * projects/feed.php — the published project record, for /projects/ and the initiative pages (ADR 0042).
 *
 *   GET                      → { ok, ledger, initiatives:{slug:{name, href, totals, latest[]}}, latest[] }
 *   GET ?initiative=<slug>   → { ok, ledger, cards[] } for one initiative
 *
 * Public and read-only: only projects published after review, in the public card shape.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';

header('X-Content-Type-Options: nosniff');
header('Cache-Control: public, max-age=300');
if (!av_rate_ok('projects_feed', 120, 600)) json_out(['ok' => false, 'error' => 'Too many requests. Try again shortly.'], 429);

$pdo = Database::pdo();
$one = (string) ($_GET['initiative'] ?? '');
if ($one !== '') {
    if (!isset(PublicProjects::initiatives()[$one])) json_out(['ok' => false, 'error' => 'No such initiative.'], 404);
    json_out(['ok' => true, 'ledger' => PublicProjects::ledger($pdo, $one), 'cards' => PublicProjects::cards($pdo, $one, 24)]);
}
$by = [];
foreach (PublicProjects::byInitiative($pdo) as $slug => $x) {
    $i = $x['initiative'];
    $by[$slug] = ['name' => $i['name'], 'abbr' => $i['abbr'], 'about' => $i['d'], 'img' => $i['img'], 'href' => $i['href'], 'ext' => $i['ext'], 'totals' => $x['totals'], 'latest' => $x['latest']];
}
json_out(['ok' => true, 'ledger' => PublicProjects::ledger($pdo), 'initiatives' => $by, 'latest' => PublicProjects::cards($pdo, '', 6)]);
