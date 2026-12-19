<?php
/**
 * lcasp/ — the short address for LCASP. The page lives inside Street To
 * Stardom at /projects/sts/lcasp/. .htaccess and router.php forward this
 * address before it gets here; this file does the same on a host where the
 * rule did not arrive (an .htaccess that was not uploaded).
 */
header('Location: /projects/sts/lcasp/', true, 301);
exit;
