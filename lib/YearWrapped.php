<?php
/**
 * lib/YearWrapped.php — "My year with Afrovanguard": the member's year as a card to share (ADR 0097).
 *
 * A 1080 × 1920 PNG, the shape of a WhatsApp Status, drawn by the server
 * (portal/wrapped-card.php, the member's own and only in season):
 *   their photo (or the seal), first name, their word for the year,
 *   up to four of their numbers, and what all members did together.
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

    /** Draw the card. Null when GD or the fonts are missing. */
    public static function png(string $first, int $year, string $word, array $stats, array $together, ?string $photo = null): ?string
    {
        if (!function_exists('imagecreatetruecolor') || !function_exists('imagettftext')) return null;
        $fd = AV_ROOT . '/assets/site/fonts/';
        $serifB = $fd . 'CormorantGaramond-700.ttf'; $serif = $fd . 'CormorantGaramond-600.ttf';
        $sans = $fd . 'SourceSans3-600.ttf'; $sansB = $fd . 'SourceSans3-800.ttf'; $sansR = $fd . 'SourceSans3-400.ttf';
        foreach ([$serifB, $serif, $sans, $sansB, $sansR] as $font) if (!is_file($font)) return null;
        $first = mb_substr(trim($first) !== '' ? trim($first) : 'Friend', 0, 22);
        $W = self::W; $H = self::H;
        $im = imagecreatetruecolor($W, $H);
        if (!$im) return null;
        imagealphablending($im, true);
        imageantialias($im, true);
        $rgb = static fn (int $hex, int $a = 0) => imagecolorallocatealpha($im, ($hex >> 16) & 255, ($hex >> 8) & 255, $hex & 255, $a);
        $night = $rgb(0x0F1A15); $gold = $rgb(0xF3B416); $cream = $rgb(0xF7EFD9); $mute = $rgb(0xB9C4BE); $line = $rgb(0xF3B416, 90);

        /* Deep green to night, top to bottom. */
        for ($y = 0; $y < $H; $y++) {
            $t = $y / $H;
            imageline($im, 0, $y, $W, $y, imagecolorallocate($im, (int) (0x16 - 6 * $t), (int) (0x2B - 16 * $t), (int) (0x22 - 12 * $t)));
        }
        /* A band of gold triangles, top and bottom: a woven edge, not a stripe. */
        foreach ([0, $H - 28] as $by) {
            for ($x = 0; $x < $W; $x += 28) {
                imagefilledpolygon($im, [$x, $by + 28, $x + 14, $by, $x + 28, $by + 28], $gold);
                imagefilledpolygon($im, [$x + 14, $by, $x + 28, $by + 28, $x + 42, $by], $rgb(0xC98A0B));
            }
        }

        $center = static function (string $t, string $font, float $size, int $y, $col, int $track = 0) use ($im, $W): void {
            if ($track > 0) {
                $chars = mb_str_split($t); $w = 0; $ws = [];
                foreach ($chars as $ch) { $b = imagettfbbox($size, 0, $font, $ch); $ws[] = $b[2] - $b[0]; $w += end($ws) + $track; }
                $x = ($W - ($w - $track)) / 2;
                foreach ($chars as $k => $ch) { imagettftext($im, $size, 0, (int) $x, $y, $col, $font, $ch); $x += $ws[$k] + $track; }
                return;
            }
            $b = imagettfbbox($size, 0, $font, $t);
            imagettftext($im, $size, 0, (int) (($W - ($b[2] - $b[0])) / 2), $y, $col, $font, $t);
        };

        $center('MY YEAR WITH AFROVANGUARD', $sans, 28, 150, $gold, 10);
        $center((string) $year, $sansB, 84, 250, $cream, 10);

        /* Photo in a gold ring, else the seal. */
        $cy = 470; $rad = 150;
        $face = ($photo !== null && $photo !== '') ? @imagecreatefromstring($photo) : false;
        if ($face) {
            imagefilledellipse($im, (int) ($W / 2), $cy, 2 * $rad + 18, 2 * $rad + 18, $gold);
            $fw = imagesx($face); $fh = imagesy($face); $side = min($fw, $fh);
            $sq = imagecreatetruecolor(2 * $rad, 2 * $rad);
            imagecopyresampled($sq, $face, 0, 0, (int) (($fw - $side) / 2), 0, 2 * $rad, 2 * $rad, $side, $side);
            $r2 = $rad * $rad; $x0 = (int) ($W / 2) - $rad;
            for ($py = 0; $py < 2 * $rad; $py++) {
                $dy = $py - $rad + 0.5; $half = (int) floor(sqrt(max(0, $r2 - $dy * $dy)));
                for ($px = $rad - $half; $px < $rad + $half; $px++) imagesetpixel($im, $x0 + $px, $cy - $rad + $py, imagecolorat($sq, $px, $py));
            }
            imagedestroy($sq); imagedestroy($face);
        } else {
            $sealFile = AV_ROOT . '/assets/site/av-seal-256.png';
            $seal = is_file($sealFile) ? @imagecreatefrompng($sealFile) : false;
            if ($seal) { $d = 260; imagecopyresampled($im, $seal, (int) (($W - $d) / 2), $cy - (int) ($d / 2), 0, 0, $d, $d, imagesx($seal), imagesy($seal)); imagedestroy($seal); }
        }

        /* Name, then the word. */
        $size = 104;
        for (; $size >= 60; $size -= 4) { $b = imagettfbbox($size, 0, $serifB, $first); if ($b[2] - $b[0] <= $W - 160) break; }
        $center($first, $serifB, $size, 760, $cream);
        $center('MY WORD FOR THE YEAR', $sans, 24, 850, $mute, 8);
        $center($word !== '' ? $word : 'Beginning', $serifB, 120, 990, $gold);

        /* Up to four numbers, two by two. */
        $stats = array_slice($stats, 0, 4);
        $top = 1080;
        if ($stats) {
            imageline($im, 140, $top, $W - 140, $top, $line);
            $cols = count($stats) === 1 ? 1 : 2;
            foreach ($stats as $i => $s) {
                $col = $i % $cols; $row = intdiv($i, $cols);
                $cx = $cols === 1 ? $W / 2 : ($col === 0 ? $W * 0.3 : $W * 0.7);
                $y = $top + 130 + $row * 190;
                $b = imagettfbbox(96, 0, $sansB, $s['n']);
                imagettftext($im, 96, 0, (int) ($cx - ($b[2] - $b[0]) / 2), $y, $cream, $sansB, $s['n']);
                $b = imagettfbbox(28, 0, $sansR, $s['label']);
                imagettftext($im, 28, 0, (int) ($cx - ($b[2] - $b[0]) / 2), $y + 50, $mute, $sansR, $s['label']);
            }
            $top += 130 + (int) ceil(count($stats) / $cols) * 190 - 40;
            if (isset(self::WHY[$word]) && $top + 120 < 1500) { $center('“' . self::WHY[$word] . '”', $serif, 46, $top + 110, $cream); $top += 150; }
        } else {
            $center('My first chapter with Afrovanguard.', $serif, 44, $top + 110, $cream);
            $top += 170;
        }

        /* Together. */
        $bits = [];
        if (!empty($together['tasks']))  $bits[] = number_format((int) $together['tasks']) . ' tasks done';
        if (!empty($together['meetings'])) $bits[] = number_format((int) $together['meetings']) . ' meetings';
        if (!empty($together['joined'])) $bits[] = number_format((int) $together['joined']) . ' new members';
        if ($bits) {
            $ty = max($top + 60, 1610);
            imageline($im, 140, $ty - 70, $W - 140, $ty - 70, $line);
            $center('TOGETHER IN ' . $year, $sans, 24, $ty, $gold, 8);
            $center(implode('  ·  ', $bits), $sans, 32, $ty + 62, $cream);
        }
        $center('afrovanguard.org.ng', $sansR, 26, $H - 70, $mute);

        ob_start(); imagepng($im, null, 6); $bytes = (string) ob_get_clean();
        imagedestroy($im);
        return $bytes !== '' ? $bytes : null;
    }
}
