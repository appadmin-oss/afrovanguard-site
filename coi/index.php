<?php
/**
 * coi/index.php — /coi/, the Circle of Influence.
 *
 * A visitor who is not signed in gets the public "Getting started" page (how a
 * circle works, the five steps, a Sign in button; P47), not a sign-in wall.
 *
 * A signed-in member is sent to the portal's Circle of Influence view, which
 * now holds everything this page used to (coi/_hub.php, as tabs; ADR 0095).
 * The address fragment survives a redirect, so an old link to /coi/#journey
 * or /coi/#circle-12 lands on the same card inside the portal.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';
require_once AV_ROOT . '/lib/partials.php';

$u = LmsAuth::user();
if (!$u) { require AV_ROOT . '/coi/start/index.php'; return; }
MemberVisits::touch((int) $u['id'], 'coi');   // lib/MemberVisits.php
if (!headers_sent()) header('Location: /portal/?v=coi', true, 302);
?>
<!doctype html><meta charset="utf-8"><title>Circle of Influence</title>
<p><a href="/portal/?v=coi">Open the Circle of Influence in your portal</a></p>
