<?php
/**
 * projects/sts/lcasp/ — LCASP lives at /lcasp/. .htaccess and router.php
 * redirect this address before it gets here; this file does the same if the
 * rule is missing on a host (an .htaccess that was not uploaded).
 */
header('Location: /lcasp/', true, 301);
exit;
