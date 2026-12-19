<?php
declare(strict_types=1);

/**
 * lib/SiteLanguages.php — the language picker's button and assets (P51, ADR 0056).
 *
 * The list of languages and the behaviour are in assets/site/lang.js (one list, read by the
 * browser on every page, static ones included); the look in assets/site/lang.css. This class
 * draws the button the header and the phone menu carry, and the head tags.
 */
final class SiteLanguages
{
    private const GLOBE = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3c2.5 2.7 3.8 5.7 3.8 9s-1.3 6.3-3.8 9c-2.5-2.7-3.8-5.7-3.8-9S9.5 5.7 12 3z"/></svg>';

    /** The globe button. lang.js names it ("Language: Yoruba. Change language") and shows the code. */
    public static function trigger(): string
    {
        return '<button type="button" class="av-lb notranslate" data-lang-open aria-haspopup="dialog" aria-label="Language: English. Change language">'
            . self::GLOBE . '<span data-lang-code aria-hidden="true">EN</span></button>';
    }

    /** The stylesheet and script, for a page's <head> (A11y::head() includes them). */
    public static function head(): string
    {
        return '  <link href="' . htmlspecialchars(av_asset('/assets/site/lang.css'), ENT_QUOTES) . '" rel="stylesheet" />' . "\n"
            . '  <script src="' . htmlspecialchars(av_asset('/assets/site/lang.js'), ENT_QUOTES) . '" defer></script>' . "\n";
    }
}
