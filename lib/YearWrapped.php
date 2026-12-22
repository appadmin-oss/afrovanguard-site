<?php
/**
 * lib/YearWrapped.php — "My year with Afrovanguard": the member's year as a card to share (ADR 0097).
 *
 * A 1080 × 1920 PNG, the shape of a WhatsApp Status, drawn by the server
 * (portal/wrapped-card.php, the member's own and only in season):
 *   a gold sun holding their photo (or the seal), their word for the year
 *   as the hero, up to four of their numbers in tiles, and what all members
 *   did together.
 * Only public-safe facts: never a goal's words, the next step, age or sign.
 * A member with nothing counted still gets a whole card: the word becomes
 * "Beginning" and the together numbers carry it.
 */
declare(strict_types=1);

final class YearWrapped
{
    public const W = 1080;
    public const H = 1920;

    /** The card's own line for each word, in the member's voice. */
    public const WHY = [
        'Builder' => 'I turned plans into finished work.',
        'Learner' => 'I kept growing, one step at a time.',
        'Guide'   => 'I made room for others to grow.',
        'Present' => 'I showed up, again and again.',
        'Quester' => 'I took on the Quest and kept climbing.',
    ];

    /** The caption that goes with the card (WhatsApp, the share sheet). */
    public static function caption(array $f, int $year, string $word): string
    {
        $line = YearLetter::summaryLine($f, $year);
        $w = $word !== '' ? 'My word for ' . $year . ': ' . $word . '. ' : '';
        $site = defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : 'https://afrovanguard.org.ng';
        return 'My ' . $year . ' with Afrovanguard. ' . $w . str_replace('In ' . $year . ' you ', 'This year I ', $line === '' ? '' : $line)
            . ' Building Africa with Afrovanguard. Join us: ' . $site . '/';
    }

    public const MARGIN = 96;

    /** The largest size (in points) at which the word fits between the margins; 70 at the smallest. */
    public static function wordSize(string $w): int
    {
        $font = AV_ROOT . '/assets/site/fonts/CormorantGaramond-700.ttf';
        if (!function_exists('imagettfbbox') || !is_file($font)) return 150;
        for ($pt = 150; $pt > 70; $pt -= 6) { $b = imagettfbbox($pt, 0, $font, $w); if ($b[2] - $b[0] <= self::W - 2 * self::MARGIN) break; }
        return $pt;
    }

    /**
     * Draw the card. Null when GD or the fonts are missing.
     *
     * Design (owner, 2026-12-22: "fix this design"): a poster, not a form.
     * Three colours (deep green, gold, cream) and two typefaces. A gold sun
     * with radiating rings holds the member's photo (or the seal); their word
     * is the hero; their numbers sit in tiles; what all members did together
     * closes it. Drawn at twice the size and scaled down, so curves are smooth.
     */
    public static function png(string $first, int $year, string $word, array $stats, array $together, ?string $photo = null): ?string
    {
        if (!function_exists('imagecreatetruecolor') || !function_exists('imagettftext')) return null;
        $fd = AV_ROOT . '/assets/site/fonts/';
        $serifB = $fd . 'CormorantGaramond-700.ttf'; $serif = $fd . 'CormorantGaramond-600.ttf';
        $sans = $fd . 'SourceSans3-600.ttf'; $sansB = $fd . 'SourceSans3-800.ttf'; $sansR = $fd . 'SourceSans3-400.ttf';
        foreach ([$serifB, $serif, $sans, $sansB, $sansR] as $font) if (!is_file($font)) return null;
        $first = mb_substr(trim($first) !== '' ? trim($first) : 'Friend', 0, 22);
        $W = self::W; $H = self::H; $k = 2; $M = self::MARGIN;
        $im = imagecreatetruecolor($W * $k, $H * $k);
        if (!$im) return null;
        imagealphablending($im, true);
        $rgb = static fn (int $hex, int $a = 0) => imagecolorallocatealpha($im, ($hex >> 16) & 255, ($hex >> 8) & 255, $hex & 255, $a);
        $gold = $rgb(0xF3B416); $cream = $rgb(0xF7EFD9); $mute = $rgb(0xA9B8B0); $soft = $rgb(0xF7EFD9, 34);

        /* Deep green, a touch lighter at the top. */
        for ($y = 0; $y < $H * $k; $y++) {
            $t = $y / ($H * $k);
            imageline($im, 0, $y, $W * $k, $y, imagecolorallocate($im, (int) (0x14 - 5 * $t), (int) (0x2A - 12 * $t), (int) (0x21 - 9 * $t)));
        }

        /* Text: final-size coordinates in, drawn at $k. Returns the width in final pixels. */
        $width = static function (string $t, string $font, float $pt, int $track = 0) use ($k): float {
            if ($track === 0) { $b = imagettfbbox($pt * $k, 0, $font, $t); return ($b[2] - $b[0]) / $k; }
            $w = 0; foreach (mb_str_split($t) as $ch) { $b = imagettfbbox($pt * $k, 0, $font, $ch); $w += ($b[2] - $b[0]) / $k + $track; }
            return $w - $track;
        };
        $text = static function (string $t, string $font, float $pt, float $x, float $y, $col, int $track = 0, string $align = 'l') use ($im, $k, $width): void {
            if ($align === 'r') $x -= $width($t, $font, $pt, $track);
            if ($track === 0) { imagettftext($im, $pt * $k, 0, (int) ($x * $k), (int) ($y * $k), $col, $font, $t); return; }
            foreach (mb_str_split($t) as $ch) {
                imagettftext($im, $pt * $k, 0, (int) ($x * $k), (int) ($y * $k), $col, $font, $ch);
                $b = imagettfbbox($pt * $k, 0, $font, $ch); $x += ($b[2] - $b[0]) / $k + $track;
            }
        };
        $disc = static fn (float $cx, float $cy, float $r, $col) => imagefilledellipse($im, (int) ($cx * $k), (int) ($cy * $k), (int) (2 * $r * $k), (int) (2 * $r * $k), $col);
        $ring = static function (float $cx, float $cy, float $r, int $th, $col) use ($im, $k): void {
            imagesetthickness($im, $th * $k);
            imagearc($im, (int) ($cx * $k), (int) ($cy * $k), (int) (2 * $r * $k), (int) (2 * $r * $k), 0, 360, $col);
            imagesetthickness($im, 1);
        };
        $tile = static function (float $x, float $y, float $w, float $h, float $r) use ($im, $k, $rgb): void {
            $f = $rgb(0xF7EFD9, 116); $X = (int) ($x * $k); $Y = (int) ($y * $k); $Wd = (int) ($w * $k); $Hd = (int) ($h * $k); $R = (int) ($r * $k);
            imagefilledrectangle($im, $X + $R, $Y, $X + $Wd - $R - 1, $Y + $Hd - 1, $f);
            imagefilledrectangle($im, $X, $Y + $R, $X + $R - 1, $Y + $Hd - $R - 1, $f);
            imagefilledrectangle($im, $X + $Wd - $R, $Y + $R, $X + $Wd - 1, $Y + $Hd - $R - 1, $f);
            foreach ([[$X + $R, $Y + $R, 180], [$X + $Wd - $R, $Y + $R, 270], [$X + $Wd - $R, $Y + $Hd - $R, 0], [$X + $R, $Y + $Hd - $R, 90]] as [$cx, $cy, $s])
                imagefilledarc($im, $cx, $cy, 2 * $R, 2 * $R, $s, $s + 90, $f, IMG_ARC_PIE);
        };

        /* Measure first, then lay out from the bottom up: the footer is fixed, the
           numbers and the word sit on it, and the sun centres in what is left. */
        $px = static fn (float $pt): float => $pt * 4 / 3;
        $w = $word !== '' ? $word : 'Beginning';
        $pt = self::wordSize($w);
        $desc = preg_match('/[gjpqy]/', $w) ? 0.30 : 0.10;
        $why = self::WHY[$word] ?? ($stats ? '' : 'My first chapter with Afrovanguard.');
        $stats = array_slice($stats, 0, 4);
        $n = count($stats);
        $cols = $n === 3 ? 3 : max(1, min(2, $n)); $gap = 22; $th = 196;
        $tw = ($W - 2 * $M - ($cols - 1) * $gap) / $cols;
        $statsH = $n ? (int) ceil($n / $cols) * ($th + $gap) - $gap : 0;
        $fy = $H - 210;
        $yStats = $fy - 72 - $statsH;                                         /* top of the tiles */
        $yWhy = $n ? $yStats - 60 : $fy - 110;                                 /* baseline of the line */
        $yWord = ($why !== '' ? $yWhy - 58 : $yWhy + 10) - $px($pt) * $desc;   /* baseline of the word */
        $yLab = $yWord - $px($pt) * 0.70 - 30;                                 /* baseline of the label */

        /* The sun: rings first, then the disc, then the face in it. */
        $room = $yLab - 70 - 270;
        $sr = max(200, min(290, $room / 2 - 30)); $sx = 740; $sy = 270 + $room / 2;
        foreach ([[1.28, 92], [1.56, 104], [1.84, 114]] as [$f, $a]) $ring($sx, $sy, $sr * $f, 2, $rgb(0xF3B416, $a));
        $disc($sx, $sy, $sr, $gold);
        $disc($sx, $sy, $sr * 0.76, $cream);
        $fr = $sr * 0.715;
        $face = ($photo !== null && $photo !== '') ? @imagecreatefromstring($photo) : false;
        if ($face) {
            $fw = imagesx($face); $fh = imagesy($face); $side = min($fw, $fh); $D = (int) (2 * $fr * $k);
            $sq = imagecreatetruecolor($D, $D);
            imagecopyresampled($sq, $face, 0, 0, (int) (($fw - $side) / 2), 0, $D, $D, $side, $side);
            $r2 = ($D / 2) ** 2; $x0 = (int) (($sx - $fr) * $k); $y0 = (int) (($sy - $fr) * $k);
            for ($py = 0; $py < $D; $py++) {
                $dy = $py - $D / 2 + 0.5; $half = (int) floor(sqrt(max(0, $r2 - $dy * $dy)));
                for ($pxl = (int) ($D / 2) - $half; $pxl < $D / 2 + $half; $pxl++) imagesetpixel($im, $x0 + $pxl, $y0 + $py, imagecolorat($sq, $pxl, $py));
            }
            imagedestroy($sq); imagedestroy($face);
        } else {
            $disc($sx, $sy, $fr, $rgb(0x14291F));
            $sealFile = AV_ROOT . '/assets/site/av-seal-256.png';
            $seal = is_file($sealFile) ? @imagecreatefrompng($sealFile) : false;
            if ($seal) { $d = 2 * ($fr - 12); imagecopyresampled($im, $seal, (int) (($sx - $d / 2) * $k), (int) (($sy - $d / 2) * $k), 0, 0, (int) ($d * $k), (int) ($d * $k), imagesx($seal), imagesy($seal)); imagedestroy($seal); }
        }

        /* The masthead, top left. */
        $text('AFROVANGUARD', $sansB, 20, $M, 150, $gold, 7);
        $text((string) $year, $sansB, 60, $M - 4, 250, $cream, 2);

        /* Who, and their word: the hero. */
        $text(mb_strtoupper($first) . '’S WORD FOR ' . $year, $sans, 19, $M, $yLab, $gold, 5);
        $text($w, $serifB, $pt, $M - 6, $yWord, $cream);
        if ($why !== '') $text($why, $serif, 36, $M, $yWhy, $rgb(0xF7EFD9, 22));

        /* Their numbers, in tiles: the number up top, its label along the bottom. */
        $npt = $cols === 3 ? 52 : 60;
        foreach ($stats as $i => $st) {
            $cx = $M + ($i % $cols) * ($tw + $gap); $cy = $yStats + intdiv($i, $cols) * ($th + $gap);
            $tile($cx, $cy, $tw, $th, 26);
            $text((string) $st['n'], $sansB, $npt, $cx + 30, $cy + 34 + $px($npt) * 0.72, $gold);
            $text((string) $st['label'], $sansR, 22, $cx + 32, $cy + $th - 34, $cream);
        }

        /* Together, and where to find us. */
        $bits = [];
        if (!empty($together['joined'])) $bits[] = number_format((int) $together['joined']) . ' new members';
        if (!empty($together['tasks']))  $bits[] = number_format((int) $together['tasks']) . ' tasks done';
        if (!empty($together['meetings'])) $bits[] = number_format((int) $together['meetings']) . ' meetings';
        if (!empty($together['lessons'])) $bits[] = number_format((int) $together['lessons']) . ' lessons';
        imagefilledrectangle($im, $M * $k, $fy * $k, ($W - $M) * $k, ($fy + 2) * $k, $soft);
        if ($bits) {
            $text('TOGETHER IN ' . $year, $sans, 17, $M, $fy + 56, $gold, 5);
            $text(implode('  ·  ', array_slice($bits, 0, 3)), $sans, 27, $M, $fy + 104, $cream);
        }
        $text('afrovanguard.org.ng', $sansR, 21, $W - $M, $fy + 56, $mute, 0, 'r');

        /* Down to size, smoothly. */
        $out = imagecreatetruecolor($W, $H);
        imagecopyresampled($out, $im, 0, 0, 0, 0, $W, $H, $W * $k, $H * $k);
        imagedestroy($im);
        ob_start(); imagepng($out, null, 6); $bytes = (string) ob_get_clean();
        imagedestroy($out);
        return $bytes !== '' ? $bytes : null;
    }
}
