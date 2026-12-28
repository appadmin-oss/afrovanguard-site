<?php
/**
 * lib/Anthem.php — the anthem's words, recording and line timings for /anthem/.
 *
 * The words come from lib/anthem_content.php. The recording is optional: drop
 * the file in assets/audio/ (see AUDIO) and the page grows a player. Line
 * timings are optional too: an LRC file beside the recording
 * (assets/audio/afrovanguard-anthem.lrc) with one "[mm:ss.xx] words" line per
 * sung line, in the order they are sung. Only the times are used; the words on
 * the page always come from the content file. /anthem/?timing=1 has a tool that
 * writes the LRC file while you listen.
 *
 * Timings that do not match the words (a different number of lines, or times
 * that go backwards) are ignored, so a bad file can never put the wrong line
 * on screen: the page falls back to the player with the words below it.
 */
declare(strict_types=1);

final class Anthem
{
    /** Recording files looked for, best first: [path under the site root, MIME type]. */
    public const AUDIO = [
        ['assets/audio/afrovanguard-anthem.m4a', 'audio/mp4'],
        ['assets/audio/afrovanguard-anthem.mp3', 'audio/mpeg'],
        ['assets/audio/afrovanguard-anthem.ogg', 'audio/ogg'],
    ];
    public const LRC = 'assets/audio/afrovanguard-anthem.lrc';
    /** The anthem's video: the sung part only, for meetings (ADR 0148 amendment 1). */
    public const VIDEO = 'assets/video/africa-arise.mp4';

    /**
     * Other Afrovanguard songs, shown under "More of our songs" on /anthem/:
     * [file under the site root, title]. A song whose file is missing is not shown.
     * To add one, put the MP3 (128 kbps is plenty) in assets/audio/ and add a line.
     */
    public const SONGS = [
        ['assets/audio/the-healer-of-africa.mp3', 'The Healer of Africa', 'assets/video/the-healer-of-africa.mp4'],
        ['assets/audio/africa-arise-first-recording.mp3', 'Africa Arise (first recording)'],
    ];

    /**
     * The songs whose files exist: list of [url, title, length "m:ss" or "", video url or "", video size "12 MB" or ""].
     * A song's video (ADR 0148) is for showing at meetings: the page links it and offers it to download.
     * @return list<array{0:string,1:string,2:string,3:string,4:string}>
     */
    public static function songs(?string $root = null): array
    {
        $root ??= dirname(__DIR__);
        $out = [];
        foreach (self::SONGS as $song) {
            [$rel, $title] = $song; $p = "$root/$rel";
            if (!is_file($p) || filesize($p) <= 0) continue;
            [$vid, $vsize] = isset($song[2]) ? self::video($song[2], $root) : ['', ''];
            $out[] = ['/' . $rel . '?v=' . substr((string) md5_file($p), 0, 10), $title, self::length($p), $vid, $vsize];
        }
        return $out;
    }

    /** A video's versioned URL and size ("22 MB"), or ['', ''] when the file is missing. Defaults to the anthem's. */
    public static function video(string $rel = self::VIDEO, ?string $root = null): array
    {
        $v = ($root ?? dirname(__DIR__)) . '/' . $rel;
        if (!is_file($v) || filesize($v) <= 0) return ['', ''];
        return ['/' . $rel . '?v=' . substr(md5((string) filesize($v) . '|' . filemtime($v) . '|' . (string) file_get_contents($v, false, null, 0, 65536)), 0, 10),
            max(1, (int) round(filesize($v) / 1048576)) . ' MB'];
    }

    /** A constant-bitrate MP3's length from its first frame header, as "m:ss"; "" when unreadable. */
    public static function length(string $path): string
    {
        $h = @fopen($path, 'rb'); if (!$h) return '';
        $head = (string) fread($h, 10); $skip = 0;
        if (str_starts_with($head, 'ID3')) $skip = 10 + ((ord($head[6]) & 0x7f) << 21 | (ord($head[7]) & 0x7f) << 14 | (ord($head[8]) & 0x7f) << 7 | (ord($head[9]) & 0x7f));
        fseek($h, $skip); $f = (string) fread($h, 4); fclose($h);
        if (strlen($f) < 4 || ord($f[0]) !== 0xff || (ord($f[1]) & 0xe0) !== 0xe0) return '';
        $rates = [0, 32, 40, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320, 0];   // MPEG-1 layer III, kbps
        $kbps = $rates[(ord($f[2]) >> 4) & 0x0f] ?? 0;
        if ($kbps <= 0) return '';
        $sec = (int) round((filesize($path) - $skip) * 8 / ($kbps * 1000));
        return intdiv($sec, 60) . ':' . str_pad((string) ($sec % 60), 2, '0', STR_PAD_LEFT);
    }

    /** @return array<string,mixed> */
    public static function content(): array
    {
        static $c = null;
        return $c ??= require dirname(__DIR__) . '/lib/anthem_content.php';
    }

    /**
     * Every sung line, in order: [section index, words].
     * @return list<array{0:int,1:string}>
     */
    public static function lines(?array $c = null): array
    {
        $out = [];
        foreach (($c ?? self::content())['anthem'] as $i => [, , $lines]) {
            foreach ($lines as $l) $out[] = [$i, $l];
        }
        return $out;
    }

    /**
     * The recordings that exist: list of [url, mime, bytes].
     * @return list<array{0:string,1:string,2:int}>
     */
    public static function audio(?string $root = null): array
    {
        $root ??= dirname(__DIR__);
        $out = [];
        foreach (self::AUDIO as [$rel, $mime]) {
            $p = "$root/$rel";
            if (is_file($p) && filesize($p) > 0) {
                $out[] = ['/' . $rel . '?v=' . substr((string) md5_file($p), 0, 10), $mime, (int) filesize($p)];
            }
        }
        return $out;
    }

    /**
     * Start time in seconds for each sung line, or null when there is no
     * usable timing file.
     * @return list<float>|null
     */
    public static function timings(?string $lrc = null, ?int $count = null): ?array
    {
        $lrc ??= is_file(dirname(__DIR__) . '/' . self::LRC) ? (string) file_get_contents(dirname(__DIR__) . '/' . self::LRC) : '';
        $count ??= count(self::lines());
        $t = self::parseLrc($lrc);
        if (count($t) !== $count) return null;
        for ($i = 1; $i < $count; $i++) if ($t[$i] <= $t[$i - 1]) return null;
        return $t;
    }

    /**
     * The times in an LRC file, one per timed line, in file order. Metadata
     * tags ([ar:…], [offset:…]) are skipped, except that [offset:±ms] is applied.
     * @return list<float>
     */
    public static function parseLrc(string $lrc): array
    {
        $offset = preg_match('/^\[offset:\s*([+-]?\d+)\s*\]/mi', $lrc, $m) ? ((int) $m[1]) / 1000 : 0.0;
        $out = [];
        foreach (preg_split('/\R/', $lrc) ?: [] as $line) {
            if (!preg_match('/^\s*\[(\d{1,3}):(\d{2})(?:[.:](\d{1,3}))?\]/', $line, $m)) continue;
            $frac = isset($m[3]) ? (float) ('0.' . $m[3]) : 0.0;
            // As in other LRC players, a positive [offset] shows each line sooner.
            $out[] = max(0.0, round((int) $m[1] * 60 + (int) $m[2] + $frac - $offset, 2));
        }
        return $out;
    }

    /** The anthem and creed as plain text. */
    public static function text(?array $c = null): string
    {
        $c ??= self::content();
        $out = strtoupper($c['title']) . ' — ' . $c['subtitle'] . "\n" . str_repeat('=', 40) . "\n\n";
        foreach ($c['anthem'] as [$kind, $label, $lines]) {
            $out .= $label . "\n";
            foreach ($lines as $l) $out .= ($kind === 'chorus' ? mb_strtoupper($l) : $l) . "\n";
            $out .= "\n";
        }
        $out .= strtoupper($c['creed_title']) . "\n" . str_repeat('=', 40) . "\n\n";
        foreach ($c['creed'] as $l) $out .= $l . "\n";
        return $out;
    }
}
