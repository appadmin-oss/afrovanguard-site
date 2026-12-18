# ADR 0067: PHP 8.1 is the floor, and no platform error ever reaches a visitor

- **Status:** Accepted
- **Date:** 2026-12

## Context

Production pages showed the raw text "Composer detected issues in your platform: Your Composer dependencies require a PHP version ">= 8.2.0"". The host's PHP had been set below 8.2. Three libraries in `vendor/` needed 8.2:
- chillerlan/php-qrcode 6;
- nette/utils 4.1;
- spatie/icalendar-generator 3.

Composer's own `platform_check.php` printed that line before any of our code ran, on every page and every Studio API call. Each API reply therefore stopped being JSON, so staff could not add, publish or edit projects. Visitors saw a technical message, which must never happen.

The PHP version is set in the host's panel, so it can change without warning.

## Decision

- **Floor.** `composer.json` sets `config.platform.php` to `8.1.0`, so every locked package runs on PHP 8.1. This moved three libraries down:
  - chillerlan/php-qrcode 6.0.1 → 5.0.5;
  - nette/utils 4.1.5 → 4.0.11;
  - spatie/icalendar-generator 3.3.0 → 2.9.2, with spatie/enum.

  Our own code uses nothing newer than 8.1. `MeetingMinutes::icsFor` accepts both spatie enum styles.
- **No platform check.** `platform-check: false`, so Composer never prints to a visitor.
- **No technical text, ever.** `lib/quiet.php` is loaded first by both `lib/security.php` and `lib/bootstrap.php`. On the web it:
  - turns PHP's error display off;
  - catches uncaught errors and crashes, and answers with the branded `500.html` (or JSON to the Studio and API calls);
  - logs the detail.

  `.user.ini` tells the host the same before any page is parsed. `quiet.php` is written to parse on old PHP.
- **Our own guard.** `lib/quiet.php` checks the PHP floor before any library loads. On PHP below 8.1 it:
  - answers 503 with the site's own `503.html`, or a plain JSON error to API calls;
  - writes the real reason to the error log, never to the page.
- **CI tests on 8.1.** A feature that needs a newer PHP then fails the build instead of the live site.
- **Recommendation.** Hosting stays on PHP 8.2 or newer. The floor is the safety net, not the target.

## Consequences

- To update dependencies, run `composer update` with the pin in place. `tests/phpfloor.test.php` fails if any locked package needs more than 8.1, if the platform check returns, or if the guard stops serving the branded page.
- When the host can promise 8.2 or newer, raise the pin, the guard and CI together, and record that in a new ADR.
