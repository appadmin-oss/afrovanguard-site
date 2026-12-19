# 0008 — `vendor/` is committed

- **Status:** Accepted.

## Context

The live host is shared cPanel hosting with no Composer, and deploys come from git.

## Decision

- `vendor/` is in the repository.
- PHPMailer also has a flat fallback copy in `lib/vendor/phpmailer/`, for an install whose `vendor/` is missing.
- CI runs `composer audit --locked`, so a known-vulnerable package fails the build.

## Consequences

- An update is `composer update <pkg> --prefer-dist`, then:
  - remove any `.git` folder left under `vendor/`;
  - commit `composer.json`, `composer.lock` and `vendor/`.
- For PHPMailer, copy `src/{PHPMailer,Exception,SMTP}.php` into `lib/vendor/phpmailer/` too. `tests/deploy.test.php` checks that the two copies are the same version.
