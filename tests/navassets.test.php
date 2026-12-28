<?php
/**
 * tests/navassets.test.php — every page with the site nav loads the styles of its language, search
 * and accessibility controls, so the nav never shows browser-default buttons (the anthem page did).
 *   · the anthem page loads them in its head;
 *   · avh_nav() adds them to any page whose head left them out, once;
 *   · the static-page build does not put them inside the nav.
 */
declare(strict_types=1);

require_once AV_ROOT . '/partials/avh-chrome.php';
ck('the anthem page loads the nav styles in its head', str_contains((string) file_get_contents(AV_ROOT . '/anthem/index.php'), 'A11y::head()'));

A11y::resetForTest();
ob_start(); avh_nav(); $nav = (string) ob_get_clean();
ck('a page whose head left them out gets them from the nav', str_contains($nav, 'lang.css') && str_contains($nav, 'a11y.css'));

A11y::resetForTest(); $head = A11y::head();
ob_start(); avh_nav(); $nav2 = (string) ob_get_clean();
ck('a page that loaded them does not get them twice', str_contains($head, 'lang.css') && !str_contains($nav2, 'lang.css'));

A11y::resetForTest();
$built = avh_chrome_html();
ck('the static-page build keeps them out of the nav', !str_contains($built['nav'], 'lang.css') && str_contains($built['nav'], 'av-lb'));
A11y::resetForTest();
