<?php
/**
 * lib/EngageAi.php — AI that helps the team write and time member messages.
 *
 *   draftAffirmations($n, $theme, $by)  new declarations in the Afrovanguard voice, as DRAFTS:
 *                                        a second person approves them, as for any declaration
 *   rework($text, $channel, $goal)       a suggestion only: shorter for SMS, warmer, clearer…
 *   digestNote($digest)                  a suggested note from the team for the weekly digest
 *   personalise($text, $ctx, $channel)   the approved message, rewritten for ONE member from the
 *                                        facts EngagePersonal holds about them; '' when unsafe
 *   schedule($listId, $from)             when to send: each member's best hour from their own
 *                                        engagement, the season and events ahead, and a reason
 *
 * Every call goes through AvRouter (lib/AvRouter.php), so usage is recorded with the rest of
 * the AI layer and the Studio rule ai.enabled switches it off. Every output is checked before
 * use (length, first person, no religious or banned words, no invented facts); on any doubt
 * the caller gets nothing and carries on without AI.
 */
declare(strict_types=1);

final class EngageAi
{
    /** Tests replace this: fn(string $job, string $prompt, array $opts): array{ok:bool,text:string,error:?string} */
    public static $complete = null;

    public const VOICE = "You write for Afrovanguard, a pan-African civic, cultural and leadership movement based in Alimosho, Lagos, Nigeria, raising ethical, competent, culturally grounded young leaders. "
        . "Afrovanguard is NOT religious: never use religious words (amen, pray, prayer, blessed, God, divine, holy, worship). "
        . "Its seven tenets: Accountability fuels leadership; Responsibility unlocks creativity; Communal spirit creates synergy; Diligence breeds excellence; "
        . "Faith (belief in our roots and in what is possible) drives limitless possibilities; Individuation cultivates uniqueness; Cultural appreciation grounds progress. "
        . "Voice: a warm person from Afrovanguard writing to members they know. Plain, concrete, proud and joyful; never preachy or guilt-tripping. British spelling. No hashtags, no emoji, no bold or other formatting. "
        . "Members read these every day, so they must not sound machine-written. Follow these rules. "
        . "1. Say the point directly. No contrasts that set up something nobody said: no 'not X but Y', 'not just X, but Y', 'not only X but also Y', 'X, not Y', 'it is not X, it is Y'. "
        . "2. No closing line or fragment that repeats the point ('That is leadership.', 'No excuses.', 'Read that again.'). End on the last real thing. "
        . "3. No sayings that only sound deep ('X is the language of Y', 'at its core', 'what really matters', 'the real question'). "
        . "4. No run-ups before the point ('Here is the thing', 'Let us dive in', 'Here is what you need to know'). "
        . "5. Do not list things in threes unless there really are three. One or two specific things are better. "
        . "6. Never use an em dash or an en dash. Use a full stop, a comma or a colon. "
        . "7. Never use these words: delve, tapestry, testament, pivotal, vibrant, showcase, underscore, highlight (as a verb), meticulous, intricate, landscape, crucial, robust, enhance, garner, bolster, additionally, valuable, enduring, unleash, journey, key (as an adjective). "
        . "8. Do not inflate: no 'a pivotal moment', 'a lasting legacy', 'plays a key role', 'the future looks bright', 'exciting times ahead'. "
        . "9. No sales language: rich, profound, renowned, stunning, breathtaking, nestled, in the heart of, world-class. "
        . "10. No chatbot phrases ('Certainly', 'Great question', 'I hope this helps', 'Let me know'), and no note about what you wrote. Reply with only the text asked for.";

    /** Refused anywhere in a line a member would see (matched in lower case). Religious words, then the stock AI words. */
    public const BANNED = ['amen', 'pray', 'prayer', 'blessed', 'blessing', ' god', 'divine', 'holy', 'worship', '#',
        'tapestry', 'delve', 'testament', 'pivotal', 'vibrant', 'showcase', 'underscore', 'meticulous', 'intricate', 'landscape',
        'crucial', 'robust', 'enhance', 'garner', 'bolster', 'unleash'];

    public const LIMITS = ['sms' => 300, 'whatsapp' => 600, 'email' => 1200, 'portal' => 600, 'affirm' => 300];

    /**
     * AV_ENGAGE_AI: off | assist | personalise (the default since ADR 0109: the owner wants each member's
     * messages tailored whenever the AI is on). Only an explicit "off" or "assist" turns it down; with
     * no AI provider configured, or the Studio's AI switch off, available() is false and nothing changes.
     */
    public static function mode(): string
    {
        /* The site's one order (ADR 0110): the Studio, then config.php, then the environment. */
        $v = trim((string) Config::get('AV_ENGAGE_AI', ''));
        return in_array($v, ['off', 'assist'], true) ? $v : 'personalise';
    }

    public static function available(): bool
    {
        if (self::mode() === 'off') return false;
        if (is_callable(self::$complete)) return true;
        return class_exists('AvRouter') && AvRouter::available(AvRouter::JOB_BULK);
    }

    private static function ask(string $prompt, int $maxTokens = 600, float $temp = 0.7, string $actor = 'engage'): array
    {
        $opts = ['system' => self::VOICE, 'max_tokens' => $maxTokens, 'temperature' => $temp, 'actor' => $actor];
        if (is_callable(self::$complete)) return (self::$complete)('bulk', $prompt, $opts);
        if (!class_exists('AvRouter')) return ['ok' => false, 'text' => '', 'error' => 'AI is not available on this site.'];
        return AvRouter::complete(AvRouter::JOB_BULK, $prompt, $opts);
    }

    private static function json(string $text): mixed
    {
        if (preg_match('/(\[.*\]|\{.*\})/s', $text, $m)) return json_decode($m[1], true);
        return null;
    }

    /** True when a line is safe to show a member. */
    public static function clean(string $t, int $max): bool
    {
        $t = trim($t);
        if ($t === '' || mb_strlen($t) > $max) return false;
        $low = ' ' . mb_strtolower($t);
        foreach (self::BANNED as $b) if (str_contains($low, $b)) return false;
        if (preg_match('/[\x{2014}\x{2013}]/u', $t)) return false;                                       // no em or en dashes
        if (preg_match('/\bnot\s+(?:just|only|merely)\b[^.!?]*\bbut\b/iu', $t)) return false;           // no "not just X but Y"
        if (preg_match('~https?://|www\.|\{[a-z_]+\}|\[[A-Z ]+\]~i', $t)) return false;   // no links, no leftover tokens or placeholders
        return true;
    }

    /** New declarations as drafts. $theme: a season key, a tenet, or free text from the team. */
    public static function draftAffirmations(int $n, string $theme, string $by): array
    {
        if (!self::available()) return ['ok' => false, 'error' => 'AI for member messages is off. Turn it on in System → Member messages.'];
        $n = max(1, min(14, $n));
        $lib = EngageLibrary::lib();
        $examples = array_slice(array_map(static fn($e) => $e[1], $lib['evergreen']), 0, 8);
        $season = $lib['seasons'][$theme]['label'] ?? '';
        $prompt = "Write $n new daily affirmations for Afrovanguard members.\n"
            . "Each: ONE or two sentences, first person ('I'/'my'/'we'), under 220 characters, specific and doable today, tied to one tenet.\n"
            . "Hold them to the standard of the Afrovanguard Creed ('I am an African Model.', 'I take responsibility for the complacent, the irresponsible, and the uncultured within my space.'): "
            . "short, bold first-person declarations of identity and mission that lift and motivate. Write new lines: never copy or extend a creed or anthem line. No questions, no chores, no scolding.\n"
            . ($season !== '' ? "Theme: the $season season in Nigeria and across Africa; mention it naturally where it helps.\n" : ($theme !== '' ? 'Theme from the team: ' . mb_substr($theme, 0, 200) . "\n" : ''))
            . "Do not repeat these examples:\n- " . implode("\n- ", $examples) . "\n"
            . 'Reply with a JSON array of strings only.';
        $r = self::ask($prompt, 900, 0.8, 'engage.draft');
        if (empty($r['ok'])) return ['ok' => false, 'error' => (string) ($r['error'] ?? 'The AI did not answer.')];
        $lines = self::json((string) $r['text']);
        if (!is_array($lines)) return ['ok' => false, 'error' => 'The AI’s answer could not be read. Try again.'];
        $made = []; $refused = 0;
        foreach (array_slice($lines, 0, $n) as $l) {
            $l = trim((string) $l);
            if (!self::clean($l, self::LIMITS['affirm']) || !preg_match('/\b(I|I\'m|I’m|my|we|our)\b/i', $l)) { $refused++; continue; }
            $a = Engage::addAffirmation($l, '', '', $by);   // reserve, as a draft; somebody else approves
            if (!empty($a['ok'])) $made[] = $a['affirmation'];
        }
        if (class_exists('AdminAudit')) AdminAudit::log('engage', 'ai.draft', $theme, count($made) . ' drafted, ' . $refused . ' refused by the checks', null, $by);
        return ['ok' => true, 'made' => $made, 'refused' => $refused];
    }

    /** A suggestion for the team; nothing is saved. */
    public static function rework(string $text, string $channel, string $goal): array
    {
        if (!self::available()) return ['ok' => false, 'error' => 'AI for member messages is off. Turn it on in System → Member messages.'];
        $text = trim(mb_substr($text, 0, 2000));
        if (mb_strlen($text) < 10) return ['ok' => false, 'error' => 'Paste the message to rework.'];
        $max = self::LIMITS[$channel] ?? 600;
        $goals = ['shorter' => 'Make it shorter and punchier.', 'warmer' => 'Make it warmer and more personal.', 'clearer' => 'Make it clearer and plainer.',
                  'bolder' => 'Make it bolder and more inspiring, without exaggeration.', 'sms' => 'Fit it in one SMS (under 160 characters) without losing the point.'];
        $prompt = "Rework this Afrovanguard message for $channel (at most $max characters). " . ($goals[$goal] ?? $goals['clearer'])
            . " Keep its meaning, facts and any dates exactly. Give three options as a JSON array of strings only.\n\nMessage:\n" . $text;
        $r = self::ask($prompt, 700, 0.7, 'engage.rework');
        if (empty($r['ok'])) return ['ok' => false, 'error' => (string) ($r['error'] ?? 'The AI did not answer.')];
        $opts = array_values(array_filter(array_map('trim', (array) (self::json((string) $r['text']) ?? [])), static fn($o) => self::clean((string) $o, $max)));
        return $opts ? ['ok' => true, 'options' => array_slice($opts, 0, 3)] : ['ok' => false, 'error' => 'No option passed the checks. Try a different goal.'];
    }

    /** A suggested note from the team for a digest. */
    public static function digestNote(array $d): array
    {
        if (!self::available()) return ['ok' => false, 'error' => 'AI for member messages is off. Turn it on in System → Member messages.'];
        $bits = [];
        foreach ($d['sections'] ?? [] as $s) foreach ($s['items'] as $i) $bits[] = $s['heading'] . ': ' . $i['title'] . ($i['note'] ? ' (' . $i['note'] . ')' : '');
        $season = EngageLibrary::season((string) $d['week']);
        $prompt = "Write the opening note (60 to 110 words, two short paragraphs) of Afrovanguard's weekly member digest for the week of {$d['week']}"
            . ($season ? ', during ' . $season['label'] : '') . ". Thank members, name what matters this week from the list below, and end with one clear invitation. "
            . "Use only facts from the list. Plain text only.\n\nThis week:\n- " . ($bits ? implode("\n- ", array_slice($bits, 0, 12)) : 'Nothing listed: keep it to encouragement and one invitation to open the portal.');
        $r = self::ask($prompt, 500, 0.6, 'engage.digest');
        if (empty($r['ok'])) return ['ok' => false, 'error' => (string) ($r['error'] ?? 'The AI did not answer.')];
        $t = trim((string) $r['text']);
        return self::clean($t, 1200) ? ['ok' => true, 'intro' => $t] : ['ok' => false, 'error' => 'The suggestion did not pass the checks. Write it, or try again.'];
    }

    /**
     * A member's birthday message, from their facts only (BirthdayMessage::factsForAi).
     * Returns ['card' => ..., 'today' => ...] or [] when AI is off or the answer is not usable;
     * BirthdayMessage checks every line again before it is shown.
     */
    public static function birthday(string $facts): array
    {
        if (!self::available() || trim($facts) === '') return [];
        $prompt = "It is this Afrovanguard member's birthday today. Write two things, using ONLY the facts below and inventing nothing.\n"
            . "1. card: one or two short sentences (at most 120 characters) for a birthday card they may share publicly. Say who they are to Afrovanguard. No numbers of tasks, steps or check-ins, nothing private.\n"
            . "2. today: a private birthday message for their own portal (two to four sentences, at most 400 characters). The page already says happy birthday with their name, so do not open with a greeting. Look back on their year using the facts, then look ahead to the next. "
            . "If the facts say the year was quieter, use no numbers and simply welcome them.\n"
            . "Write in Afrovanguard's own voice: warm, dignified and proud of African identity, never sugary or generic. Members are Vanguards, each a force for good. "
            . "You may echo the Afrovanguard Creed (\"I am a force for good and a model of our values\", \"I help people achieve their goals daily\") or the anthem (\"Africa arise, take your place now\"), at most once.\n"
            . "Never mention their age, a star sign or anything about astrology. Never say overdue, missed, late or behind. Plain text, British spelling.\n"
            . 'Reply JSON only: {"card":"...","today":"..."}' . "\n\nFacts:\n" . $facts;
        $r = self::ask($prompt, 400, 0.7, 'engage.birthday');
        $j = !empty($r['ok']) ? self::json((string) $r['text']) : null;
        if (!is_array($j)) return [];
        return ['card' => (string) ($j['card'] ?? ''), 'today' => (string) ($j['today'] ?? '')];
    }

    /**
     * The approved message, adapted for one member. Only the facts in $ctx may be used; the message's
     * meaning, dates and calls to action must survive. Returns '' (use the rule-based version) on any doubt.
     */
    public static function personalise(string $text, array $ctx, string $channel): string
    {
        if (!self::available()) return '';
        $max = self::LIMITS[$channel] ?? 600;
        $prompt = "Adapt this approved Afrovanguard message for ONE member so it feels written for them. Use ONLY the facts below; invent nothing. "
            . "Keep the message's meaning, every date, time, place and call to action. At most $max characters. Plain text only, no greeting line if the message has none.\n\n"
            . "Facts about the member:\n" . EngagePersonal::factsForAi($ctx) . "\n\nApproved message:\n" . mb_substr($text, 0, 1500);
        $r = self::ask($prompt, 400, 0.5, 'engage.personalise');
        if (empty($r['ok'])) return '';
        $out = trim((string) $r['text'], " \n\"“”");
        if (!self::clean($out, $max)) return '';
        /* Every number in the output must be in the message or the facts: nothing invented. */
        preg_match_all('/\d+/', $out, $nums);
        $known = $text . "\n" . EngagePersonal::factsForAi($ctx);
        foreach ($nums[0] as $num) if (!str_contains($known, $num)) return '';
        return $out;
    }

    /**
     * When to send to a list. Deterministic part: the most common best hour among its members
     * (from their own clicks, replies and reads), in each member's own zone. AI part (optional):
     * the day, given the season and events ahead, with a reason. Always returns something usable.
     */
    public static function schedule(int $listId, string $from): array
    {
        $members = EngageLists::members($listId);
        $hours = [];
        foreach ($members as $m) { $l = EngageLevels::get((int) $m['id']); if ($l && $l['best_hour'] >= 0) $hours[] = $l['best_hour']; }
        $hour = 9;
        if (count($hours) >= 5) { $c = array_count_values($hours); arsort($c); $utc = (int) array_key_first($c); $hour = ($utc + 1) % 24; }   // UTC → Lagos (UTC+1)
        $hour = max(8, min(19, $hour));   // never in quiet hours, inside the SMS window
        $out = ['ok' => true, 'local_time' => sprintf('%02d:00', $hour), 'day' => $from, 'members' => count($members), 'with_history' => count($hours),
                'reason' => count($hours) >= 5 ? count($hours) . ' members on this list usually act on messages around ' . sprintf('%02d:00', $hour) . '.' : 'Not enough history yet: 09:00 in each member’s own time zone is a safe default.'];
        if (self::available()) {
            $seasons = EngageLibrary::upcoming($from, 21);
            $events = [];
            try { foreach (array_slice(SiteEvents::all()['upcoming'] ?? [], 0, 8) as $e) $events[] = substr((string) $e['starts_at'], 0, 10) . ' ' . $e['title']; } catch (Throwable $e) {}
            $prompt = "Pick the best DAY in the next 14 days from $from to send an Afrovanguard broadcast to " . count($members) . " members. Avoid public holidays unless the message is about them, avoid clashing with events below, prefer Tuesday to Thursday. "
                . "Seasons ahead: " . json_encode($seasons) . ". Events: " . json_encode($events) . '. Reply JSON {"day":"YYYY-MM-DD","reason":"one sentence"} only.';
            $r = self::ask($prompt, 200, 0.2, 'engage.schedule');
            $j = !empty($r['ok']) ? self::json((string) $r['text']) : null;
            if (is_array($j) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($j['day'] ?? '')) && $j['day'] >= $from
                && $j['day'] <= (new DateTimeImmutable($from))->modify('+14 days')->format('Y-m-d') && self::clean((string) ($j['reason'] ?? ''), 300)) {
                $out['day'] = $j['day']; $out['reason'] .= ' ' . $j['reason'];
            }
        }
        return $out;
    }
}
