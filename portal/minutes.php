<?php
/**
 * portal/minutes.php — one meeting diary as minutes on the letterhead
 * (lib/MeetingFolders.php, ADR 0139).
 *
 *   GET ?id=N          the minutes as a page, ready to print
 *   GET ?id=N&pdf=1    the minutes as a PDF download
 *
 * Signed-in members only. An admin or the secretariat may open any meeting;
 * anyone else, only a meeting they were recorded at (MeetingFolders::canRead).
 * Anything else is a 404, so the ids of other meetings are not confirmed.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';

header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
header('X-Robots-Tag: noindex, nofollow');

$u = LmsAuth::user();
if (!$u) {
    header('Location: /portal/?next=' . rawurlencode('/portal/minutes.php?id=' . (int) ($_GET['id'] ?? 0)));
    exit;
}
$m = MeetingFolders::one($u, (int) ($_GET['id'] ?? 0));
if (!$m) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo "There is no meeting here that you can open.\n";
    exit;
}

if (!empty($_GET['pdf'])) {
    $pdf = MeetingFolders::pdf($m);
    if ($pdf === null || $pdf === '') {
        http_response_code(503);
        header('Content-Type: text/plain; charset=utf-8');
        echo "The PDF is not available right now. Open the minutes without &pdf=1 and print them instead.\n";
        exit;
    }
    header('Content-Type: application/pdf');
    header('Content-Length: ' . strlen($pdf));
    header('Content-Disposition: attachment; filename="' . MeetingFolders::filename($m) . '"');
    echo $pdf;
    exit;
}

header('Content-Type: text/html; charset=utf-8');
header("Content-Security-Policy: default-src 'none'; img-src data:; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'");
echo MeetingFolders::minutesHtml($m);
