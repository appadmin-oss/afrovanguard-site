<?php
/**
 * lib/Bio.php — one rule for every bio a person writes about themselves (ADR 0050).
 *
 * The joining step's "A few lines about you", the portal's "Your bio", the directory's
 * "what you do" and the Studio's bio all share MAX, so no screen refuses what another allows.
 *
 * tidy() is the smart formatting: people type, and the bio comes out neat. It only fixes
 * form, never words: spacing, stray punctuation, capitals at sentence starts, "i" → "I",
 * a closing full stop, list bullets, and text typed all in capitals. Paragraphs stay.
 * It is idempotent: tidy(tidy($s)) === tidy($s).
 */
declare(strict_types=1);

final class Bio
{
    public const MAX = 2000;

    /** Words that end in a full stop without ending the sentence. */
    private const ABBR = ['e.g', 'i.e', 'etc', 'vs', 'cf', 'approx', 'no', 'st', 'dr', 'mr', 'mrs', 'ms', 'prof', 'engr', 'hon', 'rev', 'jr', 'sr', 'b.sc', 'm.sc', 'ph.d', 'b.a', 'm.a', 'univ', 'dept', 'assoc', 'inc', 'ltd', 'co', 'govt', 'gen', 'col', 'capt', 'lt', 'sgt', 'fig', 'vol', 'ed'];

    public static function tidy(string $s): string
    {
        $s = strip_tags($s);
        $s = str_replace(["\r\n", "\r", "\u{00A0}", "\u{200B}", "\u{200C}", "\u{200D}", "\u{FEFF}", "\t"], ["\n", "\n", ' ', '', '', '', '', ' '], $s);
        if (self::shouting($s)) $s = mb_strtolower($s);
        $paras = preg_split('/\n\s*\n+/u', trim($s)) ?: [];
        $out = [];
        foreach ($paras as $p) {
            $lines = [];
            foreach (explode("\n", $p) as $line) {
                $line = self::line($line);
                if ($line !== '') $lines[] = $line;
            }
            if ($lines) $out[] = implode("\n", $lines);
        }
        return implode("\n\n", $out);
    }

    /** At most MAX characters after tidying. Returns the error to show, or null. */
    public static function tooLong(string $tidy): ?string
    {
        return mb_strlen($tidy) > self::MAX ? 'Keep it to ' . number_format(self::MAX) . ' characters (it has ' . number_format(mb_strlen($tidy)) . ').' : null;
    }

    private static function line(string $l): string
    {
        $l = trim((string) preg_replace('/ {2,}/u', ' ', $l));
        if ($l === '') return '';
        $bullet = false;
        if (preg_match('/^[-*•·]\s*(\S.*)$/u', $l, $m)) { $bullet = true; $l = $m[1]; }
        $l = str_replace([' -- ', '--'], [' — ', '—'], $l);
        $l = (string) preg_replace('/\.{4,}/u', '...', $l);
        $l = (string) preg_replace('/([!?,;:])\1+/u', '$1', $l);
        $l = (string) preg_replace('/\s+([,.;:!?)\]])/u', '$1', $l);           // no space before
        $l = (string) preg_replace('/([(\[])\s+/u', '$1', $l);                   // none inside an opening bracket
        $l = (string) preg_replace('/([,;]|(?<=\p{L}):)(?=\p{L})/u', '$1 ', $l); // one after , ; and a word's colon
        $l = (string) preg_replace('/(?<=\p{Ll}{2})([.!?])(?=\p{Lu})/u', '$1 ', $l); // "end.Next" → "end. Next"
        $l = (string) preg_replace('/(?<=\p{Ll}{2})([.!?])(?=(?!(?:com|org|net|ng|io|edu|gov|co|uk|js|ai|app)\b)\p{Ll}(?:\p{Ll}|[\s\'’]))/u', '$1 ', $l); // "lagos.i love" → "lagos. I love", but not "site.com"
        $l = (string) preg_replace('/(?<![\p{L}\'’.])i(?=(?:[\'’](?:m|ve|d|ll))?(?![\p{L}\'’]|\.\p{L}))/u', 'I', $l);
        $l = self::capitals($l);
        $words = preg_split('/\s+/u', $l) ?: [];
        if (!$bullet && count($words) >= 4 && preg_match('/[\p{L}\p{N}")’”]$/u', $l)) $l .= '.';
        return ($bullet ? '• ' : '') . $l;
    }

    /** A capital to start the line and each sentence, unless the stop ends an abbreviation. */
    private static function capitals(string $l): string
    {
        $l = (string) preg_replace_callback('/^(["“(]?)(\p{Ll})/u', static fn($m) => $m[1] . mb_strtoupper($m[2]), $l);
        return (string) preg_replace_callback('/(\S+)([.!?])(\s+["“(]?)(\p{Ll})/u', static function ($m) {
            if ($m[2] === '.' && in_array(mb_strtolower(ltrim($m[1], '("“')), self::ABBR, true)) return $m[0];
            if ($m[2] === '.' && preg_match('/^\p{L}$/u', $m[1])) return $m[0];           // an initial: "A. b"
            return $m[1] . $m[2] . $m[3] . mb_strtoupper($m[4]);
        }, $l);
    }

    /** Typed with caps lock on: most letters capitals, and enough of them to be sure. */
    private static function shouting(string $s): bool
    {
        $up = preg_match_all('/\p{Lu}/u', $s);
        $lo = preg_match_all('/\p{Ll}/u', $s);
        return $up >= 20 && $up > 4 * $lo;
    }
}
