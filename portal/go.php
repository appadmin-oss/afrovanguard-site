<?php
/**
 * portal/go.php — the tracked link in member messages (Engage::trackUrl).
 *
 * Records that the member opened the message's link (an engagement signal: EngageLevels),
 * then goes on to where the link pointed. The link is signed: an altered one goes to the
 * portal and records nothing, so this can never be used as an open redirect.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';

$to = null;
try { $to = Engage::followTrack($_GET); } catch (Throwable $e) { error_log('[engage] go: ' . $e->getMessage()); }
header('X-Robots-Tag: noindex');
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('Location: ' . ($to ?? '/portal/'), true, 302);
