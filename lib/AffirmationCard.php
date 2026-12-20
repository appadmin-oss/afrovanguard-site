<?php
/**
 * lib/AffirmationCard.php — the day's affirmation, made shareable.
 *
 * Members asked to share the Daily Alignment. Copying text was the only way,
 * and a link went nowhere. Now there is:
 *
 *   /affirmation/?d=YYYY-MM-DD        a public page for a published day, with
 *                                     link-preview tags, so WhatsApp and X show
 *                                     the words
 *   /affirmation/card.php?d=…         a 1080 × 1080 PNG of it, for a Status or
 *                                     a post, and the preview's picture
 *
 * Only what members were already shown: an edition that has been PUBLISHED
 * (engage_editions, so approved by a second person or the reviewed library),
 * for a day that is not in the future. Nothing about any member is on it.
 */
declare(strict_types=1);

final class AffirmationCard
{
    public const SIZE = 1080;

    /** A published day's affirmation, or the latest published one when $day is '' or not published. Null when none. */
    public static function published(string $day = ''): ?array
    {
        if (!class_exists('Engage')) return null;
        Engage::ensure();
        $today = Engage::hqToday();
        if ($day !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) || $day > $today)) $day = '';
        $db = Database::pdo();
        $found = '';
        if ($day !== '') {
            $st = $db->prepare('SELECT day FROM engage_editions WHERE day = ?');
            $st->execute([$day]);
            $found = (string) ($st->fetchColumn() ?: '');
        }
        if ($found === '') {
            $st = $db->prepare('SELECT day FROM engage_editions WHERE day <= ? ORDER BY day DESC LIMIT 1');
            $st->execute([$today]);
            $found = (string) ($st->fetchColumn() ?: '');
        }
        if ($found === '') return null;
        $e = Engage::edition($found, false);
        if (!$e || trim((string) $e['body']) === '') return null;
        $theme = class_exists('Alignment') ? Alignment::theme($found)['theme'] : '';
        return ['day' => $found, 'body' => trim((string) $e['body']), 'theme' => $theme,
                'date_label' => (new DateTimeImmutable($found))->format('l j F Y')];
    }

    public static function pageUrl(string $day): string
    {
        return rtrim(defined('SITE_URL') ? (string) SITE_URL : '', '/') . '/affirmation/?d=' . rawurlencode($day);
    }

    public static function imageUrl(string $day): string
    {
        return rtrim(defined('SITE_URL') ? (string) SITE_URL : '', '/') . '/affirmation/card.php?d=' . rawurlencode($day);
    }

    /** The words a member shares: the affirmation, the line that names it, and the link. */
    public static function shareText(string $statement, string $day): string
    {
        return '“' . trim($statement) . "”\n\nMy Daily Alignment with Afrovanguard. I affirm. I act. I grow.\n" . self::pageUrl($day);
    }

    /** The PNG bytes for a published edition. Cached by day and wording. Null without GD. */
    public static function png(array $ed): ?string
    {
        if (!function_exists('imagecreatetruecolor') || !function_exists('imagettftext')) return null;
        $dir = AV_ROOT . '/db/cache/affirmation';
        $file = $dir . '/' . $ed['day'] . '-' . substr(hash('sha256', $ed['body'] . '|' . $ed['theme']), 0, 12) . '.png';
        if (is_file($file)) return (string) file_get_contents($file);
        $bytes = self::draw($ed);
        if ($bytes !== null) { if (!is_dir($dir)) @mkdir($dir, 0775, true); @file_put_contents($file, $bytes); }
        return $bytes;
    }

    private static function draw(array $ed): ?string
    {
        $serif = AV_ROOT . '/assets/fonts/display.ttf';
        $sans  = AV_ROOT . '/assets/fonts/body.ttf';
        if (!is_file($serif) || !is_file($sans)) return null;
        $W = self::SIZE;
        $im = imagecreatetruecolor($W, $W);
        if (!$im) return null;
        $cream = imagecolorallocate($im, 0xFB, 0xF3, 0xE0);
        $gold  = imagecolorallocate($im, 0xE8, 0xB0, 0x1C);
        $deep  = imagecolorallocate($im, 0x8A, 0x63, 0x0C);
        $ink   = imagecolorallocate($im, 0x14, 0x17, 0x1C);
        $muted = imagecolorallocate($im, 0x5C, 0x5F, 0x66);
        imagefilledrectangle($im, 0, 0, $W, $W, $cream);
        imagefilledrectangle($im, 0, 0, $W, 18, $gold);
        imagefilledrectangle($im, 0, $W - 18, $W, $W, $gold);

        $pad = 96;
        imagettftext($im, 22, 0, $pad, 150, $deep, $sans, 'DAILY ALIGNMENT');
        imagettftext($im, 22, 0, $pad, 192, $muted, $sans, $ed['date_label'] . ($ed['theme'] !== '' ? ' · ' . $ed['theme'] : ''));

        /* The statement: the largest size whose wrapped lines fit the box. */
        $body = '“' . $ed['body'] . '”';
        $boxW = $W - 2 * $pad; $boxTop = 260; $boxBottom = $W - 230;
        $lines = []; $size = 60; $lh = 0;
        for ($size = 60; $size >= 26; $size -= 2) {
            $lines = self::wrap($body, $serif, $size, $boxW);
            $lh = (int) round($size * 1.42);
            if (count($lines) * $lh <= $boxBottom - $boxTop) break;
        }
        $y = $boxTop + (int) max(0, (($boxBottom - $boxTop) - count($lines) * $lh) / 2) + $size;
        foreach ($lines as $ln) { imagettftext($im, $size, 0, $pad, $y, $ink, $serif, $ln); $y += $lh; }

        imagefilledrectangle($im, $pad, $W - 190, $pad + 72, $W - 186, $gold);
        imagettftext($im, 26, 0, $pad, $W - 132, $ink, $sans, 'I affirm. I act. I grow.');
        imagettftext($im, 20, 0, $pad, $W - 88, $muted, $sans, 'Afrovanguard · afrovanguard.org.ng');

        ob_start(); imagepng($im, null, 6); $bytes = (string) ob_get_clean();
        imagedestroy($im);
        return $bytes !== '' ? $bytes : null;
    }

    /** Greedy word wrap to a pixel width. */
    private static function wrap(string $text, string $font, int $size, int $width): array
    {
        $words = preg_split('/\s+/u', trim($text)) ?: [];
        $lines = []; $cur = '';
        foreach ($words as $w) {
            $try = $cur === '' ? $w : $cur . ' ' . $w;
            $b = imagettfbbox($size, 0, $font, $try);
            if ($b && ($b[2] - $b[0]) > $width && $cur !== '') { $lines[] = $cur; $cur = $w; }
            else $cur = $try;
        }
        if ($cur !== '') $lines[] = $cur;
        return $lines;
    }
}
