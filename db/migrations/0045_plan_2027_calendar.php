<?php
/** Repeating events (av_site_events.repeat_rule) and the 2027 public plan on the calendar: dated days, dated programmes, repeating series and the seven Expressions' weekly meetings (lib/Plan2027.php, ADR 0083). Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    SiteEvents::ensure();   /* adds repeat_rule to a table made before it */
    Plan2027::seed($main);
}];
