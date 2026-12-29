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
 *   campaign($brief, $n)                 a whole campaign: name, approach and $n messages (ADR 0123)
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
            . "Write like a person who knows them, in plain, warm, sincere words. Be specific about their year; no slogans, mottos or quotations, no exclamation marks.\n"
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

    /**
     * A whole campaign, drafted (ADR 0123): a name, the approach in one sentence, and $n messages that
     * build on each other, each with a heading, the message, a short SMS/WhatsApp text and a button.
     * $brief: goal (the team's words, or ''), audience (name, description, size, engagement mix),
     * days (the send days), ahead (seasons and events coming up). Every message passes clean(), as a
     * member would see it, or the draft is asked for once more; nothing is saved here.
     */
    public static function campaign(array $brief, int $n): array
    {
        if (!self::available()) return ['ok' => false, 'error' => 'AI for member messages is off. Turn it on in System → Member messages.'];
        $n = max(2, min(8, $n));
        $goal = trim((string) ($brief['goal'] ?? ''));
        if ($goal === '') $goal = 'Bring members who have gone quiet back into Afrovanguard: remind them what is happening, why it matters to them, and give one easy thing to do each time.';
        $aud = (array) ($brief['audience'] ?? []);
        $mix = [];
        foreach ((array) ($aud['levels'] ?? []) as $k => $c) if ($c > 0) $mix[] = $c . ' ' . mb_strtolower((string) (EngageLevels::LABELS[$k] ?? $k));
        $prompt = "Plan and write a campaign of $n member messages for Afrovanguard.\n"
            . 'Goal from the team: ' . mb_substr($goal, 0, 500) . "\n"
            . 'Who it goes to: ' . ($aud['name'] ?? 'members') . (($aud['description'] ?? '') !== '' ? ' (' . $aud['description'] . ')' : '') . ', ' . (int) ($aud['count'] ?? 0) . ' people'
            . ($mix ? ': ' . implode(', ', $mix) : '') . ".\n"
            . 'They go on: ' . implode(', ', (array) ($brief['days'] ?? [])) . ".\n"
            . (($brief['ahead'] ?? []) ? 'Coming up that the messages may use (only these facts, never invent an event, a date or a number): ' . implode('; ', (array) $brief['ahead']) . ".\n" : 'Do not mention any event, date or number: none were given.' . "\n")
            . ((($brief['exit_on'] ?? 'none') !== 'none' && isset(EngageSmart::EXITS[$brief['exit_on']])) ? 'Members who have ' . EngageSmart::EXITS[$brief['exit_on']] . " stop getting the campaign, so every message after the first goes only to people who have NOT responded yet: give each one a different reason and a different angle, never 'as we said before', and make the next step even easier.\n" : '')
            . (($brief['lessons'] ?? []) ? "How earlier Afrovanguard messages did (learn from them: write more like the ones that did well; avoid what the weak ones did):\n- " . implode("\n- ", array_map(static fn($l) => mb_substr((string) $l, 0, 220), (array) $brief['lessons'])) . "\n" : '')
            . "How the campaign works: each message builds on the one before and can be read alone. The first welcomes them back warmly with no guilt about being away. "
            . "Each gives ONE easy thing to do in the member portal this week. The last one is a clear invitation to take a next step with Afrovanguard.\n"
            . "For each message write:\n"
            . "- title: the email subject and portal heading, under 70 characters, plain, no question bait;\n"
            . "- body: 2 or 3 short paragraphs separated by a blank line, 300 to 800 characters in all, may start with 'Dear {first},' ({first} is the member's first name; use no other braces);\n"
            . "- sms: the same message for SMS and WhatsApp, one or two sentences, under 280 characters, may use {first};\n"
            . "- cta: the button, a verb and an object, under 30 characters, e.g. 'Open your portal', 'See this week's events'.\n"
            . "No links or web addresses anywhere: the button takes them to the portal.\n"
            . 'Reply with JSON only: {"name": "a short campaign name", "approach": "one sentence on how the messages work together", "messages": [{"title": "", "body": "", "sms": "", "cta": ""}]}';
        $last = '';
        for ($round = 0; $round < 2; $round++) {
            $r = self::ask($prompt . ($last !== '' ? "\nYour last draft was refused: $last Write it again, keeping every rule." : ''), 3500, $round ? 0.5 : 0.75, 'engage.campaign');
            if (empty($r['ok'])) return ['ok' => false, 'error' => (string) ($r['error'] ?? 'The AI did not answer.')];
            $d = self::json((string) $r['text']);
            if (!is_array($d) || !is_array($d['messages'] ?? null)) { $last = 'it was not the JSON asked for.'; continue; }
            $msgs = []; $why = '';
            foreach (array_slice($d['messages'], 0, $n) as $i => $m) {
                $m = is_array($m) ? $m : [];
                $t = trim((string) ($m['title'] ?? '')); $b = trim(str_replace("\r", '', (string) ($m['body'] ?? '')));
                $sm = trim((string) ($m['sms'] ?? '')); $c = trim((string) ($m['cta'] ?? ''));
                $seen = static fn(string $x): string => str_replace('{first}', 'Ada', $x);   // checked as a member reads it
                if (!self::clean($seen($t), 90)) $why = 'message ' . ($i + 1) . ' has a heading that breaks a rule.';
                elseif (mb_strlen($b) < 120 || !self::clean($seen($b), 1000)) $why = 'message ' . ($i + 1) . ' is too short, too long, or breaks a rule.';
                elseif (!self::clean($seen($sm), 300)) $why = 'the SMS of message ' . ($i + 1) . ' is too long or breaks a rule.';
                elseif ($c === '' || !self::clean($c, 40)) $why = 'the button of message ' . ($i + 1) . ' breaks a rule.';
                if ($why !== '') break;
                $msgs[] = ['title' => $t, 'body' => $b, 'sms' => $sm, 'cta' => $c];
            }
            if ($why === '' && count($msgs) < $n) $why = "it had " . count($msgs) . " messages, not $n.";
            if ($why !== '') { $last = $why; continue; }
            $name = trim((string) ($d['name'] ?? ''));
            return ['ok' => true, 'name' => self::clean($name, 80) ? $name : 'Campaign', 'approach' => mb_substr(trim((string) ($d['approach'] ?? '')), 0, 300), 'messages' => $msgs];
        }
        return ['ok' => false, 'error' => 'The AI’s draft did not pass the checks twice (' . $last . ') Try again, or change the goal.'];
    }

    /**
     * A list from a description in plain words (ADR 0151): the AI turns it into list rules, and only the rules
     * EngageLists knows survive (cleanRules runs on save; here unknown keys are dropped and reported). Nothing is
     * saved: the team sees the rules, the count and a few names first. Members' names never go to the AI.
     */
    public static function audience(string $words): array
    {
        $words = trim(mb_substr($words, 0, 400));
        if (mb_strlen($words) < 4) return ['ok' => false, 'error' => 'Describe who the list is for, for example "members who came to a centre in November but not since".'];
        if (!self::available()) return ['ok' => false, 'error' => 'AI for member messages is off. Turn it on in System → Member messages.'];
        $centres = [];
        try { $centres = array_values(array_filter(Database::pdo()->query("SELECT DISTINCT centre FROM member_profiles WHERE centre <> '' ORDER BY centre LIMIT 40")->fetchAll(PDO::FETCH_COLUMN))); } catch (Throwable $e) {}
        $events = [];
        try { foreach (array_slice(SiteEvents::all()['past'] ?? [], 0, 10) as $e) $events[] = substr((string) $e['starts_at'], 0, 10) . ' ' . $e['title']; } catch (Throwable $e) {}
        $prompt = 'Turn this description of an audience for Afrovanguard member messages into list rules. Today is ' . Engage::hqToday() . ".\n"
            . 'Description: ' . $words . "\n"
            . 'Rules you may use (leave out any you do not need; every rule must hold for a member to be on the list): ' . json_encode(EngageLists::ruleKeys(), JSON_UNESCAPED_SLASHES) . "\n"
            . ($centres ? 'Centre names: ' . implode(', ', $centres) . "\n" : '')
            . ($events ? 'Recent events (attendance at an event counts as a check-in at a centre on its day): ' . implode('; ', $events) . "\n" : '')
            . "Dates are YYYY-MM-DD. If part of the description cannot be expressed with these rules, say so in 'cannot' and do not guess.\n"
            . 'Reply with JSON only: {"name": "a short list name", "rules": {}, "explain": "one sentence on who is in it", "cannot": ""}';
        $r = self::ask($prompt, 500, 0.1, 'engage.audience');
        if (empty($r['ok'])) return ['ok' => false, 'error' => (string) ($r['error'] ?? 'The AI did not answer.')];
        $j = self::json((string) $r['text']);
        if (!is_array($j) || !is_array($j['rules'] ?? null)) return ['ok' => false, 'error' => 'The AI did not give rules. Try saying it another way.'];
        $known = EngageLists::ruleKeys();
        $dropped = array_values(array_diff(array_keys($j['rules']), array_keys($known)));
        $rules = array_intersect_key($j['rules'], $known);
        $name = trim(mb_substr((string) ($j['name'] ?? ''), 0, 80));
        return ['ok' => true, 'name' => self::clean($name, 80) ? $name : 'New list', 'rules' => $rules,
            'explain' => mb_substr(trim((string) ($j['explain'] ?? '')), 0, 300),
            'cannot' => trim(mb_substr((string) ($j['cannot'] ?? ''), 0, 300) . ($dropped ? ' Left out rules the site does not have: ' . implode(', ', $dropped) . '.' : ''))];
    }
}
