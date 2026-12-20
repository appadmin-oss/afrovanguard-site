<?php
/**
 * affirmation/card.php?d=YYYY-MM-DD — a published day's affirmation as a 1080 × 1080 PNG
 * (lib/AffirmationCard.php). Public: only what was already published to members.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';

$ed = AffirmationCard::published((string) ($_GET['d'] ?? ''));
$png = $ed ? AffirmationCard::png($ed) : null;
if ($png === null) { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); echo "No card for that day.\n"; exit; }
header('Content-Type: image/png');
header('Cache-Control: public, max-age=86400');
header('X-Content-Type-Options: nosniff');
header('Content-Disposition: inline; filename="afrovanguard-alignment-' . $ed['day'] . '.png"');
echo $png;
