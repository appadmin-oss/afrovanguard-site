<?php
/**
 * tools/stamp-reach.php — write "Lives Reached" into the static pages (ADR 0144).
 *
 *   php tools/stamp-reach.php
 *
 * The figure is the seven Expressions' reach added up (lib/ExpressionReach.php), rounded down to
 * the thousand. Run it after a project record is published or a report figure changes, then
 * upload the pages it names. tests/expressionreach.test.php fails while a page is stale.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
require dirname(__DIR__) . '/lib/bootstrap.php';

$by = ExpressionReach::byExpression();
$label = ExpressionReach::label(array_sum($by));
foreach ($by as $slug => $n) printf("  %-13s %s\n", $slug, number_format($n));
echo "Lives Reached: $label\n";
$changed = ExpressionReach::stamp($label);
echo $changed ? 'updated: ' . implode(', ', $changed) . "\n" : "every page already shows it\n";
