<?php
/**
 * lib/Alignment.php — Daily Alignment (framework §7, ADR 0062).
 *
 * The morning affirmation (lib/Engage.php) stays the spine: one declaration a
 * day, written by one publisher, approved by another, fixed at 05:00 Lagos.
 * Daily Alignment builds each member's morning from it:
 *
 *   statement     the day's affirmation, or the version written for the
 *                 member's focus (a "variant") when one has been APPROVED
 *   theme         the weekday's theme (Monday purpose & vision … Sunday
 *                 reflection & renewal)
 *   reflection    a question to sit with (the variant's, else the theme's)
 *   action        one practical thing to do today (the variant's, else the theme's)
 *   acknowledge   "I affirm. I act. I grow.", with the action the member will take
 *
 *   zodiac        worked out by the site from the member's birthday (a sign saved
 *                 earlier is used only when no birthday is recorded). Secret
 *                 (owner, 2026-12-20): no member, no staff screen, no API payload
 *                 and no AI prompt ever carries the sign. It only tailors wording:
 *                 one trait ("your warmth") woven into the day's nudge and the
 *                 member's own messages. Never used for assignments, matching or
 *                 assessment.
 *
 * Personalisation never exposes a goal. A variant is written for a focus
 * (one of the eight Aspirations categories), not for a person: the same words
 * go to everyone with that focus. A member's focus is what they choose; failing
 * that, their cycle's area; failing that, the area of their newest goal. The
 * focus is worked out for the member alone and shown only to them.
 *
 * Variants keep the affirmations' rule: what reaches members is what a second
 * person approved. The AI may DRAFT the eight versions of a scheduled
 * affirmation in advance; a draft is never shown to a member, and nobody
 * approves a draft they asked for or wrote.
 */
declare(strict_types=1);

final class Alignment
{
    public const ACK = 'I affirm. I act. I grow.';
    public const PREF_FOCUS = 'alignment.focus';     // '' (work it out) or an Aspirations category
    public const PREF_ZODIAC = 'alignment.zodiac';   // '' (off) or a sign key
    public const ACTION_MAX = 300;
    public const REFLECTION_MAX = 1500;

    /** The week (framework §7): theme, a question to reflect on, and one practical action. Keyed by ISO weekday (1 = Monday). */
    public const WEEK = [
        1 => ['Purpose & vision', 'What are you building this year, and why does it matter to you?', 'Write one sentence about where you want to be by December, and keep it where you will see it.'],
        2 => ['Diligence & discipline', 'Which small habit, kept every day, would move you furthest?', 'Do the hardest task on your list first, before messages.'],
        3 => ['Accountability & responsibility', 'What did you promise someone this week, and is it on track?', 'Tell one person honestly where a piece of your work stands.'],
        4 => ['Leadership & influence', 'Who around you could grow with a little of your time?', 'Encourage or help one person move their work forward.'],
        5 => ['Love & communal spirit', 'Whose effort this week deserves to be noticed?', 'Thank someone by name for what they did.'],
        6 => ['Service & contribution', 'Where could an hour of yours make the most difference?', 'Give an hour to your community or a project that needs hands.'],
        7 => ['Reflection & renewal', 'What went well this week, and what will you do differently?', 'Write your reflection for the week, then rest.'],
    ];

    /** Signs, worked out from birthdays (signFor). Internal: never shown, never sent. */
    public const SIGNS = [
        'aries' => 'Aries', 'taurus' => 'Taurus', 'gemini' => 'Gemini', 'cancer' => 'Cancer', 'leo' => 'Leo', 'virgo' => 'Virgo',
        'libra' => 'Libra', 'scorpio' => 'Scorpio', 'sagittarius' => 'Sagittarius', 'capricorn' => 'Capricorn', 'aquarius' => 'Aquarius', 'pisces' => 'Pisces',
    ];

    /** The zodiac library: one trait per sign, folded into the day's theme. Reviewed with the code, as EngageLibrary is. */
    private const SIGN_TRAITS = [
        'aries' => 'your boldness', 'taurus' => 'your steadiness', 'gemini' => 'your curiosity', 'cancer' => 'your care for others',
        'leo' => 'your warmth', 'virgo' => 'your eye for detail', 'libra' => 'your sense of fairness', 'scorpio' => 'your focus',
        'sagittarius' => 'your appetite for learning', 'capricorn' => 'your patience', 'aquarius' => 'your fresh ideas', 'pisces' => 'your imagination',
    ];

    /** Tests replace the AI with this: fn(string $base, string $focusLabel, string $theme): ?array{body,reflection,action}. */
    public static ?Closure $drafter = null;

    private static bool $ready = false;
    public static function ensure(): void
    {
        if (self::$ready) return;
        self::$ready = true;
        require_once AV_ROOT . '/lib/Migrations.php';
        Migrations::runSql(Database::pdo(), AV_ROOT . '/db/migrations/0034_alignment_and_cycles.main.sql');
        Engage::ensure();
    }

    private static function now(): string { return gmdate('Y-m-d H:i:s'); }
    private static function flat(string $s, int $max): string { return mb_substr(trim((string) preg_replace('/\s+/u', ' ', $s)), 0, $max); }
    private static function no(string $code, string $error): array { return ['ok' => false, 'code' => $code, 'error' => $error]; }

    /** The weekday theme for a Y-m-d day. */
    public static function theme(string $day): array
    {
        $n = (int) (new DateTimeImmutable($day))->format('N');
        [$t, $q, $a] = self::WEEK[$n];
        return ['weekday' => $n, 'theme' => $t, 'reflection' => $q, 'action' => $a];
    }

    /** Monday of the week holding $day: the key of a weekly reflection. */
    public static function weekOf(string $day): string
    {
        $d = new DateTimeImmutable($day);
        return $d->modify('-' . ((int) $d->format('N') - 1) . ' days')->format('Y-m-d');
    }

    /* ══ The member's focus ═══════════════════════════════════════════════ */

    /** [focus key, where it came from: chosen | cycle | goals | none]. Never leaves the member's own view. */
    public static function focusOf(int $uid): array
    {
        $p = Prefs::get($uid, self::PREF_FOCUS, '');
        if ($p !== '' && isset(Aspirations::FOCUSES[$p])) return [$p, 'chosen'];
        if (class_exists('Cycles')) { $c = Aspirations::focusFor(Cycles::focusOf($uid)); if ($c !== '') return [$c, 'cycle']; }
        try {
            Aspirations::ensure();
            $st = Database::pdo()->prepare("SELECT category FROM aspirations WHERE user_id = ? AND status = 'open' ORDER BY id DESC LIMIT 1");
            $st->execute([$uid]);
            $c = (string) ($st->fetchColumn() ?: '');
            $c = Aspirations::focusFor($c);
            if ($c !== '') return [$c, 'goals'];
        } catch (Throwable $e) {}
        return ['', 'none'];
    }

    /** The member's own settings: focus ('' = work it out). The sign is the site's to work out and is never returned. */
    public static function settings(int $uid): array
    {
        [$f, $src] = self::focusOf($uid);
        return ['focus' => Prefs::get($uid, self::PREF_FOCUS, ''), 'focus_now' => $f, 'focus_source' => $src,
                'focuses' => Aspirations::FOCUSES];
    }

    public static function saveSettings(int $uid, array $in): array
    {
        if (array_key_exists('focus', $in)) {
            $f = (string) $in['focus'];
            if ($f !== '' && !isset(Aspirations::FOCUSES[$f])) return self::no('invalid', 'Choose a focus from the list, or let it follow your goals.');
            Prefs::set($uid, self::PREF_FOCUS, $f);
        }
        return ['ok' => true, 'settings' => self::settings($uid)];
    }

    /** The sign for a birthday 'MM-DD' (tropical dates), or '' when it is not a real day. */
    public static function signFor(string $md): string
    {
        if (!preg_match('/^(\d{2})-(\d{2})$/', $md, $m) || !checkdate((int) $m[1], (int) $m[2], 2024)) return '';
        $n = (int) $m[1] * 100 + (int) $m[2];
        foreach ([[120, 'capricorn'], [219, 'aquarius'], [321, 'pisces'], [420, 'aries'], [521, 'taurus'], [621, 'gemini'],
                  [723, 'cancer'], [823, 'leo'], [923, 'virgo'], [1023, 'libra'], [1122, 'scorpio'], [1222, 'sagittarius']] as [$before, $sign]) {
            if ($n < $before) return $sign;
        }
        return 'capricorn';
    }

    /** The member's sign: from their birthday, else one saved before the site worked it out, else ''. Internal only. */
    public static function signOf(int $uid): string
    {
        $b = class_exists('Birthdays') ? Birthdays::of($uid) : null;
        $sign = $b ? self::signFor((string) $b['birthday']) : '';
        if ($sign !== '') return $sign;
        $z = class_exists('Prefs') ? Prefs::get($uid, self::PREF_ZODIAC, '') : '';
        return isset(self::SIGNS[$z]) ? $z : '';
    }

    /** The one trait the sign gives ("your warmth"), or ''. Never the sign itself. */
    public static function traitOf(int $uid): string
    {
        $s = self::signOf($uid);
        return $s !== '' ? self::SIGN_TRAITS[$s] : '';
    }

    /** The day's nudge, tailored by the trait and never naming a sign; '' when nothing is known. */
    public static function nudge(int $uid, string $day): string
    {
        $t = self::traitOf($uid);
        return $t === '' ? '' : 'Bring ' . $t . ' to today’s theme of ' . mb_strtolower(self::theme($day)['theme']) . '.';
    }

    /* ══ What a member sees ═══════════════════════════════════════════════ */

    /** The approved variant of affirmation $affId for $focus, or null. */
    public static function variantFor(int $affId, string $focus): ?array
    {
        if ($affId <= 0 || $focus === '') return null;
        self::ensure();
        $st = Database::pdo()->prepare("SELECT * FROM alignment_variants WHERE affirmation_id = ? AND focus = ? AND status = 'approved' ORDER BY id DESC LIMIT 1");
        $st->execute([$affId, $focus]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ? self::shapeVariant($r) : null;
    }

    /** The library's version for a focus on $day's theme (lib/alignment_versions.php, ADR 0109), or null. Reviewed with the code: approved. */
    public static function libraryVersion(string $focus, string $day): ?array
    {
        static $lib = null;
        $lib ??= (array) require __DIR__ . '/alignment_versions.php';
        if ($focus === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) return null;
        $v = $lib[$focus][(int) (new DateTimeImmutable($day))->format('N')] ?? null;
        if (!is_array($v)) return null;
        return ['focus' => $focus, 'focus_label' => Aspirations::FOCUSES[$focus] ?? $focus, 'body' => (string) $v[0], 'reflection' => (string) $v[1],
                'action' => (string) $v[2], 'source' => 'library', 'status' => 'approved'];
    }

    /** The library's versions for $day for every focus that has no approved version of $affId. */
    public static function libraryFor(int $affId, string $day): array
    {
        $out = [];
        foreach (array_keys(Aspirations::FOCUSES) as $f) {
            if ($affId > 0 && self::variantFor($affId, $f)) continue;
            if ($v = self::libraryVersion($f, $day)) $out[] = $v;
        }
        return $out;
    }

    /**
     * A member's Daily Alignment for an edition (Engage::today()). Null without an edition.
     * Everything here is for the member's own eyes.
     */
    public static function forMember(int $uid, ?array $edition): ?array
    {
        if (!$edition) return null;
        self::ensure();
        $day = (string) $edition['day'];
        $t = self::theme($day);
        [$focus, $src] = self::focusOf($uid);
        /* A version a person approved for this day first; else the library's for the focus and the day's theme. */
        $v = self::variantFor((int) ($edition['id'] ?? 0), $focus) ?? self::libraryVersion($focus, $day);
        $st = Database::pdo()->prepare('SELECT my_action, acked_at FROM alignment_acks WHERE user_id = ? AND day = ?');
        $st->execute([$uid, $day]);
        $ack = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        return [
            'day' => $day, 'theme' => $t['theme'], 'weekday' => $t['weekday'],
            'statement' => $v['body'] ?? (string) $edition['body'],
            'reflection' => ($v['reflection'] ?? '') !== '' ? $v['reflection'] : $t['reflection'],
            'action' => ($v['action'] ?? '') !== '' ? $v['action'] : $t['action'],
            'personal' => $v !== null, 'version_source' => (string) ($v['source'] ?? ''), 'focus' => $focus, 'focus_label' => Aspirations::FOCUSES[$focus] ?? '', 'focus_source' => $src,
            'ack' => self::ACK, 'acked' => $ack !== null, 'my_action' => (string) ($ack['my_action'] ?? ''),
            'nudge' => self::nudge($uid, $day),
            'card_url' => (string) ($edition['card_url'] ?? ''),
            'reflection_week' => self::weekOf($day), 'week_reflection' => self::reflectionOf($uid, self::weekOf($day)),
        ];
    }

    /** "I affirm. I act. I grow." for $day, with the action the member will take. Once a day; the action can be changed that day. */
    public static function acknowledge(int $uid, string $day, string $myAction = ''): array
    {
        self::ensure();
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) return self::no('invalid', 'Which day?');
        $ed = Engage::edition($day, false);
        if (!$ed || $day > Engage::hqToday()) return self::no('invalid', 'There is no affirmation for that day yet.');
        if ($day < (new DateTimeImmutable(Engage::hqToday()))->modify('-1 day')->format('Y-m-d')) return self::no('invalid', 'That day has passed. Today’s is waiting for you.');
        $act = self::flat($myAction, self::ACTION_MAX + 1);
        if (mb_strlen($act) > self::ACTION_MAX) return self::no('invalid', 'Keep your action under ' . self::ACTION_MAX . ' characters.');
        [$focus] = self::focusOf($uid);
        $db = Database::pdo();
        $up = $db->prepare('UPDATE alignment_acks SET my_action = ? WHERE user_id = ? AND day = ?');
        $up->execute([$act, $uid, $day]);
        if ($up->rowCount() === 0) {
            $ex = $db->prepare('SELECT 1 FROM alignment_acks WHERE user_id = ? AND day = ?');
            $ex->execute([$uid, $day]);
            if (!$ex->fetchColumn()) $db->prepare('INSERT INTO alignment_acks (user_id, day, focus, my_action, acked_at) VALUES (?,?,?,?,?)')->execute([$uid, $day, $focus, $act, self::now()]);
        }
        if (class_exists('EngageLevels')) { try { EngageLevels::record($uid, 'declare', 'affirm:' . $day); } catch (Throwable $e) {} }
        return ['ok' => true, 'day' => $day, 'my_action' => $act];
    }

    public static function reflectionOf(int $uid, string $week): string
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT body FROM alignment_reflections WHERE user_id = ? AND week = ?');
        $st->execute([$uid, $week]);
        return (string) ($st->fetchColumn() ?: '');
    }

    /** The member's reflection for a week (this one or last). Theirs alone: no staff view reads the words. */
    public static function reflect(int $uid, string $week, string $body): array
    {
        self::ensure();
        $this_ = self::weekOf(Engage::hqToday());
        $last = (new DateTimeImmutable($this_))->modify('-7 days')->format('Y-m-d');
        if ($week !== $this_ && $week !== $last) return self::no('invalid', 'You can write this week’s reflection, or last week’s.');
        $body = trim(str_replace("\r", '', $body));
        if (mb_strlen($body) > self::REFLECTION_MAX) return self::no('invalid', 'Keep it under ' . number_format(self::REFLECTION_MAX) . ' characters.');
        $db = Database::pdo();
        $db->prepare('DELETE FROM alignment_reflections WHERE user_id = ? AND week = ?')->execute([$uid, $week]);
        if ($body !== '') $db->prepare('INSERT INTO alignment_reflections (user_id, week, body, updated_at) VALUES (?,?,?,?)')->execute([$uid, $week, $body, self::now()]);
        return ['ok' => true, 'week' => $week, 'saved' => $body !== ''];
    }

    /** The morning message's words for $uid: the approved variant for their focus, and the day's action. Used by Engage's send. */
    public static function forSend(array $edition, int $uid): array
    {
        try {
            $a = self::forMember($uid, $edition);
            if (!$a) return $edition;
            $edition['body'] = $a['statement'];
            $edition['action_line'] = 'Today’s action: ' . $a['action'];
        } catch (Throwable $e) { error_log('[alignment] send: ' . $e->getMessage()); }
        return $edition;
    }

    /* ══ Variants: written or AI-drafted, approved by a second person ═════ */

    private static function shapeVariant(array $r): array
    {
        return ['id' => (int) $r['id'], 'affirmation_id' => (int) $r['affirmation_id'], 'focus' => (string) $r['focus'],
                'focus_label' => Aspirations::FOCUSES[(string) $r['focus']] ?? (string) $r['focus'],
                'body' => (string) $r['body'], 'reflection' => (string) $r['reflection'], 'action' => (string) $r['action'],
                'status' => (string) $r['status'], 'source' => (string) $r['source'], 'created_by' => (string) $r['created_by'],
                'created_at' => (string) $r['created_at'], 'approved_by' => (string) $r['approved_by']];
    }

    public static function variant(int $id): ?array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM alignment_variants WHERE id = ?');
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ? self::shapeVariant($r) : null;
    }

    private static function check(array $in): array
    {
        $body = trim((string) preg_replace("/[ \t]+/", ' ', str_replace("\r", '', (string) ($in['body'] ?? ''))));
        $refl = self::flat((string) ($in['reflection'] ?? ''), 401);
        $act = self::flat((string) ($in['action'] ?? ''), 401);
        if (mb_strlen($body) < 20) return ['error' => 'Write the version in full: at least a sentence.'];
        if (mb_strlen($body) > 1200) return ['error' => 'Keep it under 1,200 characters.'];
        if (mb_strlen($refl) > 400 || mb_strlen($act) > 400) return ['error' => 'Keep the reflection and the action under 400 characters each.'];
        return ['body' => $body, 'reflection' => $refl, 'action' => $act];
    }

    /** Write a version of affirmation $affId for $focus. It waits for a second person. */
    public static function addVariant(int $affId, string $focus, array $in, string $by, string $source = 'person'): array
    {
        self::ensure();
        $a = Engage::affirmation($affId);
        if (!$a || $a['status'] === 'retired') return self::no('not_found', 'That affirmation is not in the queue.');
        if (!isset(Aspirations::FOCUSES[$focus])) return self::no('invalid', 'Choose a focus from the list.');
        $c = self::check($in);
        if (isset($c['error'])) return self::no('invalid', $c['error']);
        $db = Database::pdo();
        $db->prepare("INSERT INTO alignment_variants (affirmation_id, focus, body, reflection, action, status, source, created_by, created_at) VALUES (?,?,?,?,?,'draft',?,?,?)")
           ->execute([$affId, $focus, $c['body'], $c['reflection'], $c['action'], $source === 'ai' ? 'ai' : 'person', mb_substr($by, 0, 160), self::now()]);
        $id = (int) $db->lastInsertId();
        AdminAudit::log('engage', 'alignment.variant_add', 'variant:' . $id, 'A ' . Aspirations::FOCUSES[$focus] . ' version of affirmation #' . $affId . ($source === 'ai' ? ' (AI draft)' : ''), null, $by);
        return ['ok' => true, 'variant' => self::variant($id)];
    }

    /** Change a version: back to draft, so what reaches members is what was approved. */
    public static function editVariant(int $id, array $in, string $by): array
    {
        $v = self::variant($id);
        if (!$v || $v['status'] === 'retired') return self::no('not_found', 'That version is not in the queue.');
        $c = self::check($in);
        if (isset($c['error'])) return self::no('invalid', $c['error']);
        /* Whoever edits it becomes its writer: they cannot then approve their own words. */
        Database::pdo()->prepare("UPDATE alignment_variants SET body = ?, reflection = ?, action = ?, status = 'draft', created_by = ?, approved_by = '', approved_at = '' WHERE id = ?")
            ->execute([$c['body'], $c['reflection'], $c['action'], mb_substr($by, 0, 160), $id]);
        AdminAudit::log('engage', 'alignment.variant_edit', 'variant:' . $id, 'back to draft', null, $by, AdminAudit::changes(['body' => $v['body']], ['body' => $c['body']]));
        return ['ok' => true, 'variant' => self::variant($id)];
    }

    /** Approve: somebody other than whoever wrote it, or asked the AI for it. One approved version per focus per affirmation. */
    public static function approveVariant(int $id, string $by): array
    {
        $v = self::variant($id);
        if (!$v || $v['status'] !== 'draft') return self::no('invalid', 'Only a draft can be approved.');
        if (mb_strtolower(trim($v['created_by'])) === mb_strtolower(trim($by)) && !AdminRoles::alone($by, 'engage', 'Approved an alignment version they wrote', 'variant:' . $id)) return self::no('own', 'Somebody else approves a version you wrote or asked the AI for.');
        $db = Database::pdo();
        $db->prepare("UPDATE alignment_variants SET status = 'retired' WHERE affirmation_id = ? AND focus = ? AND status = 'approved'")->execute([$v['affirmation_id'], $v['focus']]);
        $db->prepare("UPDATE alignment_variants SET status = 'approved', approved_by = ?, approved_at = ? WHERE id = ?")->execute([mb_substr($by, 0, 160), self::now(), $id]);
        AdminAudit::log('engage', 'alignment.variant_approve', 'variant:' . $id, $v['focus_label'] . ' version of affirmation #' . $v['affirmation_id'], null, $by);
        return ['ok' => true, 'variant' => self::variant($id)];
    }

    public static function retireVariant(int $id, string $by): array
    {
        $v = self::variant($id);
        if (!$v || $v['status'] === 'retired') return self::no('not_found', 'That version is not in the queue.');
        Database::pdo()->prepare("UPDATE alignment_variants SET status = 'retired' WHERE id = ?")->execute([$id]);
        AdminAudit::log('engage', 'alignment.variant_retire', 'variant:' . $id, '', null, $by);
        return ['ok' => true];
    }

    /** The versions of one affirmation, drafts and approved. */
    public static function variantsOf(int $affId): array
    {
        self::ensure();
        $st = Database::pdo()->prepare("SELECT * FROM alignment_variants WHERE affirmation_id = ? AND status <> 'retired' ORDER BY focus, id");
        $st->execute([$affId]);
        return array_map([self::class, 'shapeVariant'], $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /**
     * Ask the AI to draft a version for every focus that has neither a draft nor an
     * approved version. Drafts only: a second person approves each. $by is recorded
     * as the writer, so they cannot approve them.
     */
    public static function draftVariants(int $affId, string $by, array $skip = [], float $budget = 12.0): array
    {
        self::ensure();
        @set_time_limit(60);
        $a = Engage::affirmation($affId);
        if (!$a || $a['status'] !== 'approved') return self::no('invalid', 'Draft versions of an approved affirmation.');
        $drafter = self::$drafter;
        if (!$drafter) {
            if (!(class_exists('Collab') && Collab::aiAvailable()) || !class_exists('AvAgent')) return self::no('ai_off', 'AI is not configured, so write the versions by hand.');
            /* The bulk route (Groq first): eight short drafts, so speed over depth (ADR 0109). A failure says why. */
            $drafter = static function (string $base, string $focus, string $theme) {
                $sys = 'You write short daily affirmations for members of Afrovanguard, a Nigerian youth development organisation. '
                     . 'Rewrite the given affirmation for members whose focus this year is the area named. Keep its meaning and first-person voice, '
                     . 'stay under 300 characters, no names, no promises, nothing about any one person, no religious words, no dashes. Then give one reflection question and one practical action for today. '
                     . 'Answer in JSON only: {"body":"…","reflection":"…","action":"…"}';
                $r = AvAgent::complete($sys, "Affirmation: $base\nFocus area: $focus\nToday's theme: $theme", ['job' => AvRouter::JOB_BULK, 'max_tokens' => 500, 'temperature' => 0.5, 'actor' => 'engage.alignment']);
                if (!($r['ok'] ?? false)) return (string) ($r['error'] ?? 'The AI did not answer.') . (($r['provider'] ?? '') !== '' ? ' (' . $r['provider'] . ')' : '');
                $j = json_decode((string) preg_replace('/^[^{]*|[^}]*$/s', '', (string) $r['text']), true);
                return is_array($j) ? $j : 'The AI answered, but not in the expected form.';
            };
        }
        $have = array_column(self::variantsOf($affId), 'focus');
        $theme = $a['publish_on'] !== '' ? self::theme($a['publish_on'])['theme'] : 'the day';
        $todo = array_values(array_diff(array_keys(Aspirations::FOCUSES), $have, $skip));
        $made = []; $failed = []; $errors = []; $tried = 0;
        $t0 = microtime(true);
        foreach ($todo as $key) {
            /* Within the host's request limit (ADR 0104): at least one each round, then only while time is left. */
            if ($tried > 0 && microtime(true) - $t0 >= $budget) break;
            $tried++;
            $d = null;
            try { $d = $drafter($a['body'], Aspirations::FOCUSES[$key], $theme); } catch (Throwable $e) { $d = $e->getMessage(); error_log('[alignment] draft: ' . $d); }
            if (!is_array($d)) { $failed[] = $key; $errors[] = is_string($d) && $d !== '' ? $d : 'The AI did not answer.'; continue; }
            $r = self::addVariant($affId, $key, $d, $by, 'ai');
            if ($r['ok']) $made[] = $r['variant']; else { $failed[] = $key; $errors[] = (string) ($r['error'] ?? 'Not saved.'); }
        }
        return ['ok' => true, 'drafted' => $made, 'failed' => count($failed), 'failed_focuses' => $failed,
                'errors' => array_values(array_unique($errors)), 'tried' => $tried, 'left' => count($todo) - $tried];
    }

    /* ══ For the communications team ══════════════════════════════════════ */

    /** The next $days days: theme, the affirmation fixed or scheduled, and how many focus versions are approved. */
    public static function calendar(int $days = 14): array
    {
        self::ensure();
        $db = Database::pdo();
        $out = [];
        $d = new DateTimeImmutable(Engage::hqToday());
        /* The reserve, in the order Engage::edition() takes it: each open day takes the next line,
           and the queue goes round (a used line comes back last). Asking edition() for each day
           alone would show the first reserve line on every day, and a library line with no id. */
        $reserve = $db->query("SELECT * FROM engage_affirmations WHERE status = 'approved' AND publish_on = '' ORDER BY used_on, id")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $ri = 0;
        for ($i = 0; $i < max(1, min(31, $days)); $i++, $d = $d->modify('+1 day')) {
            $day = $d->format('Y-m-d');
            $ed = Engage::edition($day, false);
            if ($ed && in_array($ed['source'] ?? '', ['reserve', 'library'], true) && !self::fixed($day)) {
                if ($reserve) { $r = $reserve[$ri++ % count($reserve)]; $ed = ['source' => 'reserve', 'body' => (string) $r['body'], 'id' => (int) $r['id'], 'status' => 'approved']; }
            }
            $id = (int) ($ed['id'] ?? 0);
            $n = 0; $drafts = 0;
            if ($id > 0) {
                $st = $db->prepare("SELECT status, COUNT(*) FROM alignment_variants WHERE affirmation_id = ? AND status IN ('approved','draft') GROUP BY status");
                $st->execute([$id]);
                foreach ($st->fetchAll(PDO::FETCH_NUM) as [$s, $c]) { if ($s === 'approved') $n = (int) $c; else $drafts = (int) $c; }
            }
            $out[] = ['day' => $day, 'theme' => self::theme($day)['theme'], 'affirmation_id' => $id, 'source' => (string) ($ed['source'] ?? ''),
                      'body' => (string) ($ed['body'] ?? ''), 'status' => (string) ($ed['status'] ?? ''), 'versions' => $n, 'drafts' => $drafts,
                      'library_versions' => count(Aspirations::FOCUSES) - $n,
                      'focuses' => count(Aspirations::FOCUSES)];
        }
        return $out;
    }

    /** Has $day's edition been fixed (published)? */
    private static function fixed(string $day): bool
    {
        $st = Database::pdo()->prepare('SELECT 1 FROM engage_editions WHERE day = ?');
        $st->execute([$day]);
        return (bool) $st->fetchColumn();
    }

    /**
     * Schedule the library's line for $day now, instead of on the morning, so its focus versions
     * can be written ahead. Only for a day the reserve does not reach and nothing is scheduled or
     * published: the line is the one Engage::edition() would use, reviewed with the code, so it is
     * approved as the library's, as edition() records it. Staff only (admin/api.php), audited.
     */
    public static function scheduleLibrary(string $day, string $by): array
    {
        self::ensure();
        $today = Engage::hqToday();
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) || $day < $today || $day > (new DateTimeImmutable($today))->modify('+31 days')->format('Y-m-d')) {
            return self::no('invalid', 'Choose a day in the next month.');
        }
        $cal = array_column(self::calendar(32), null, 'day');
        $c = $cal[$day] ?? null;
        if (!$c || $c['source'] !== 'library' || $c['affirmation_id'] > 0) return self::no('invalid', 'That day already has an affirmation. Open its versions instead.');
        $db = Database::pdo();
        $db->prepare("INSERT INTO engage_affirmations (body, card_url, publish_on, status, created_by, created_at, approved_by, approved_at) VALUES (?, '', ?, 'approved', 'library', ?, 'library', ?)")
           ->execute([EngageLibrary::fallback($day), $day, self::now(), self::now()]);
        $id = (int) $db->lastInsertId();
        AdminAudit::log('engage', 'alignment.schedule_library', 'affirmation:' . $id, 'Scheduled the library line for ' . $day . ' so versions can be written ahead', null, $by);
        return ['ok' => true, 'affirmation_id' => $id, 'day' => $day];
    }

    /** How many members acknowledged each of the last $days days. Counts only: never who, never their actions. */
    public static function ackCounts(int $days = 7): array
    {
        self::ensure();
        $from = (new DateTimeImmutable(Engage::hqToday()))->modify('-' . max(0, $days - 1) . ' days')->format('Y-m-d');
        $st = Database::pdo()->prepare('SELECT day, COUNT(*) FROM alignment_acks WHERE day >= ? GROUP BY day ORDER BY day');
        $st->execute([$from]);
        return array_map(static fn($r) => ['day' => (string) $r[0], 'n' => (int) $r[1]], $st->fetchAll(PDO::FETCH_NUM) ?: []);
    }
}
