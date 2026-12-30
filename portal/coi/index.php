<?php
/* /portal/coi was never a page, but reminders and invitations sent in late December 2026 linked to it.
   Send those members to the portal's Circle of Influence page. */
declare(strict_types=1);
header('Location: /portal/#mentorship', true, 301);
header('Cache-Control: no-store');
