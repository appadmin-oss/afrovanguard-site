<?php
/**
 * NgvReferees — two character references for every NextGen Vanguard applicant.
 *
 * Ported from the CACENTRE intern registration (cac/includes/registry/
 * References.php) and fitted to vanguards, most of whom are students:
 *
 *   • The form names two referees: a teacher or lecturer, an employer or
 *     supervisor, a faith or community leader, or another adult who knows
 *     them outside the family. Not the applicant, not each other, not the
 *     guarantor (who already vouches for them), and not a relative.
 *   • Nobody is emailed when the form is sent. When the office invites the
 *     applicant, each referee gets a private link (/academy/ngv/reference.php?t=)
 *     open for 30 days; only its hash is stored.
 *   • The referee answers a short form: how they know them and for how long,
 *     honesty, seven ratings (or "Cannot say"), any safeguarding or
 *     disciplinary matter, a recommendation, and a signed declaration. They
 *     may decline instead.
 *   • An answer that raises a concern is flagged to the office by email and on
 *     the console. A reference informs the decision and never makes it: the
 *     desk shows what is missing, and nothing is refused automatically.
 *   • Better than the CACENTRE: the cron chases a referee who has not answered,
 *     seven and fourteen days after the last link, at most three emails in all
 *     unless staff send more (five at most, as there).
 *   • A reference given on paper or by phone is recorded by staff with a short
 *     summary, and closes the link.
 */
declare(strict_types=1);

final class NgvReferees
{
    public const NEED = 2;
    public const LINK_DAYS = 30;
    public const MAX_SENDS = 5;
    public const AUTO_SENDS = 3;
    public const CHASE_DAYS = 7;
    public const STATUSES = ['named' => 'Not asked yet', 'requested' => 'Asked', 'received' => 'Received', 'declined' => 'Declined'];
    public const CAPACITY = [
        'teacher' => 'Teacher, lecturer or head of department', 'employer' => 'Employer or supervisor at work',
        'mentor' => 'Mentor or coach', 'religious' => 'Faith leader', 'community' => 'Community or organisation leader',
        'other' => 'Another adult outside their family',
    ];
    /* Words that say the referee is family: a relative's word is the guarantor's job. */
    private const FAMILY = ['mother', 'father', 'mum', 'mom', 'dad', 'parent', 'brother', 'sister', 'sibling', 'aunt', 'uncle',
                            'cousin', 'grandma', 'grandpa', 'grandmother', 'grandfather', 'guardian', 'husband', 'wife', 'son', 'daughter', 'niece', 'nephew'];
    public const RATINGS = ['excellent' => 'Excellent', 'good' => 'Good', 'satisfactory' => 'Satisfactory', 'below' => 'Below average', 'poor' => 'Poor', 'unknown' => 'Cannot say'];
    public const LOW_RATINGS = ['below', 'poor'];
    public const TRAITS = [
        'conduct' => 'General conduct', 'performance' => 'Work or school performance', 'attitude' => 'Attitude to work and learning',
        'initiative' => 'Initiative', 'timekeeping' => 'Time keeping', 'peers' => 'Relationships with others their age',
        'respect' => 'Respect for adults and those in charge',
    ];
    public const RECOMMEND = ['strongly' => 'Recommend strongly', 'yes' => 'Recommend', 'reservations' => 'Recommend with reservations', 'no' => 'Do not recommend'];

    public static function ensure(): void
    {
        static $done = false;
        if ($done) return;
        Database::execSchema(NgvDb::pdo(), "CREATE TABLE IF NOT EXISTS ngv_referees (
          id             INTEGER PRIMARY KEY AUTOINCREMENT,
          application_id INTEGER NOT NULL DEFAULT 0,
          slot           INTEGER NOT NULL DEFAULT 0,
          name           VARCHAR(120) NOT NULL DEFAULT '',
          relationship   VARCHAR(80) NOT NULL DEFAULT '',
          organisation   VARCHAR(160) NOT NULL DEFAULT '',
          email          VARCHAR(160) NOT NULL DEFAULT '',
          phone          VARCHAR(40) NOT NULL DEFAULT '',
          status         VARCHAR(12) NOT NULL DEFAULT 'named',
          token_hash     VARCHAR(64) NOT NULL DEFAULT '',
          requested_at   VARCHAR(19) NOT NULL DEFAULT '',
          requests       INTEGER NOT NULL DEFAULT 0,
          responded_at   VARCHAR(19) NOT NULL DEFAULT '',
          response       TEXT,
          concern        INTEGER NOT NULL DEFAULT 0,
          ip_hash        VARCHAR(64) NOT NULL DEFAULT '',
          created_at     VARCHAR(19) NOT NULL DEFAULT ''
        );
        CREATE INDEX IF NOT EXISTS idx_ngv_ref_app ON ngv_referees (application_id);
        CREATE INDEX IF NOT EXISTS idx_ngv_ref_token ON ngv_referees (token_hash)");
        $done = true;
    }

    private static function s(mixed $v, int $max = 160): string
    {
        $v = is_string($v) ? $v : (is_int($v) ? (string) $v : '');
        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', $v)), 0, $max);
    }
    private static function digits(string $phone): string { return (string) preg_replace('/\D/', '', $phone); }
    private static function now(): string { return gmdate('Y-m-d H:i:s'); }

    /**
     * Check the referees on the form: r1_name, r1_relationship, r1_org,
     * r1_email, r1_phone, and the same for r2.
     *
     * @param array $guarantor ['g_email' => …, 'g_phone' => …] so the guarantor is not named again
     * @return array{ok:bool, error:string, clean:list<array<string,string>>}
     */
    public static function clean(array $post, string $applicantEmail, string $applicantPhone = '', array $guarantor = []): array
    {
        $clean = []; $seenE = []; $seenP = [];
        $me = mb_strtolower(trim($applicantEmail));
        $myPhone = substr(self::digits($applicantPhone), -10);
        $gE = mb_strtolower(trim((string) ($guarantor['g_email'] ?? '')));
        $gP = substr(self::digits((string) ($guarantor['g_phone'] ?? '')), -10);
        for ($i = 1; $i <= self::NEED; $i++) {
            $c = [
                'name' => self::s($post["r{$i}_name"] ?? '', 120), 'relationship' => self::s($post["r{$i}_relationship"] ?? '', 80),
                'organisation' => self::s($post["r{$i}_org"] ?? ''), 'email' => mb_strtolower(self::s($post["r{$i}_email"] ?? '')),
                'phone' => self::s($post["r{$i}_phone"] ?? '', 40),
            ];
            $ph = substr(self::digits($c['phone']), -10);
            $err = '';
            if (mb_strlen($c['name']) < 3 || $c['relationship'] === '') $err = "Referee {$i}: their full name and how they know you.";
            elseif (!filter_var($c['email'], FILTER_VALIDATE_EMAIL)) $err = "Referee {$i}: an email address we can send the reference form to.";
            elseif (strlen(self::digits($c['phone'])) < 10) $err = "Referee {$i}: a phone number, with at least 10 digits.";
            elseif ($c['email'] === $me || ($myPhone !== '' && $ph === $myPhone)) $err = "Referee {$i}: somebody other than you.";
            elseif (($gE !== '' && $c['email'] === $gE) || ($gP !== '' && $ph === $gP)) $err = "Referee {$i}: somebody other than your guarantor — they already vouch for you.";
            elseif (self::isFamily($c['relationship'])) $err = "Referee {$i}: somebody outside your family, such as a teacher, an employer or a faith or community leader.";
            elseif (isset($seenE[$c['email']]) || isset($seenP[$ph])) $err = "Referee {$i}: a different person from referee 1.";
            if ($err !== '') return ['ok' => false, 'error' => $err, 'clean' => []];
            $seenE[$c['email']] = true; $seenP[$ph] = true;
            $clean[] = $c;
        }
        return ['ok' => true, 'error' => '', 'clean' => $clean];
    }

    public static function isFamily(string $relationship): bool
    {
        $words = preg_split('/[^a-z]+/', mb_strtolower($relationship)) ?: [];
        foreach ($words as $w) {
            $w = preg_replace('/s$/', '', $w);
            if ($w !== '' && in_array($w, self::FAMILY, true)) return true;
        }
        return false;
    }

    /** Record the referees an application named, replacing any not yet asked. */
    public static function add(int $appId, array $clean): array
    {
        self::ensure();
        $p = NgvDb::pdo();
        $p->prepare("DELETE FROM ngv_referees WHERE application_id = ? AND status = 'named'")->execute([$appId]);
        $have = self::forApp($appId);
        $ids = [];
        $st = $p->prepare('INSERT INTO ngv_referees (application_id, slot, name, relationship, organisation, email, phone, created_at) VALUES (?,?,?,?,?,?,?,?)');
        foreach (array_values($clean) as $i => $c) {
            /* A referee already asked keeps their row: the form sent again names them again. */
            foreach ($have as $h) if ((string) $h['email'] === $c['email']) continue 2;
            $st->execute([$appId, $i + 1, $c['name'], $c['relationship'], $c['organisation'], $c['email'], $c['phone'], self::now()]);
            $ids[] = (int) $p->lastInsertId();
        }
        return $ids;
    }

    /** @return list<array<string,mixed>> */
    public static function forApp(int $appId): array
    {
        self::ensure();
        $st = NgvDb::pdo()->prepare('SELECT * FROM ngv_referees WHERE application_id = ? ORDER BY slot, id');
        $st->execute([$appId]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** Every referee on any of this member's applications, newest application first. */
    public static function forMember(int $memberId): array
    {
        self::ensure();
        $st = NgvDb::pdo()->prepare('SELECT r.* FROM ngv_referees r JOIN ngv_applications a ON a.id = r.application_id WHERE a.member_id = ? ORDER BY a.id DESC, r.slot, r.id');
        $st->execute([$memberId]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public static function get(int $id): ?array
    {
        self::ensure();
        $st = NgvDb::pdo()->prepare('SELECT * FROM ngv_referees WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** What the desk and console need: how many in, whether any raised a concern. */
    public static function summary(array $refs): array
    {
        $in = 0; $concern = false; $declined = 0; $waiting = 0;
        foreach ($refs as $r) {
            if ($r['status'] === 'received') $in++;
            if ($r['status'] === 'declined') $declined++;
            if (in_array($r['status'], ['named', 'requested'], true)) $waiting++;
            if ((int) $r['concern'] === 1) $concern = true;
        }
        $line = $refs === [] ? 'No referees named' : $in . ' of ' . max(self::NEED, count($refs)) . ' references in'
              . ($declined ? ', ' . $declined . ' declined' : '') . ($concern ? ' — one raises a concern' : '');
        return ['in' => $in, 'declined' => $declined, 'waiting' => $waiting, 'concern' => $concern, 'enough' => $in >= self::NEED, 'line' => $line];
    }

    /**
     * Send (or send again) a referee their private link. A new link replaces
     * the old. Refused once answered, and after MAX_SENDS.
     */
    public static function request(int $id, string $by = 'staff'): array
    {
        $r = self::get($id);
        if (!$r) return ['ok' => false, 'error' => 'No such referee.'];
        if (!in_array((string) $r['status'], ['named', 'requested'], true)) return ['ok' => false, 'error' => 'That referee has already answered.'];
        if ((int) $r['requests'] >= self::MAX_SENDS) return ['ok' => false, 'error' => 'They have been sent the link ' . self::MAX_SENDS . ' times. Phone them, or record a reference they give on paper.'];
        $app = NgvMember::application((int) $r['application_id']);
        if (!$app) return ['ok' => false, 'error' => 'Application not found.'];
        $token = bin2hex(random_bytes(24));
        $st = NgvDb::pdo()->prepare("UPDATE ngv_referees SET status = 'requested', token_hash = ?, requested_at = ?, requests = requests + 1 WHERE id = ? AND status IN ('named','requested')");
        $st->execute([hash('sha256', $token), self::now(), $id]);
        if ($st->rowCount() !== 1) return ['ok' => false, 'error' => 'That referee has already answered.'];
        $name = trim((string) $app['name']) ?: 'An applicant';
        $url = (defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : '') . '/academy/ngv/reference.php?t=' . $token;
        if (class_exists('Mailer')) {
            $h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
            try {
                @Mailer::send((string) $r['email'], 'A reference for ' . $name . ' (NextGen Vanguard)', Mailer::shell(
                    'Would you give ' . $h($name) . ' a reference?',
                    ['Dear ' . $h((string) $r['name']) . ',',
                     '<b>' . $h($name) . '</b> has applied to NextGen Vanguard, Afrovanguard Academy’s one-year skills and leadership programme for young people, and named you as somebody who knows them well.',
                     'The form takes about five minutes. It asks how you know them, a few ratings (you can say “Cannot say”), and whether you recommend them. If you would rather not give a reference, the same page lets you say so.',
                     'The link is private to you and stays open for ' . self::LINK_DAYS . ' days. What you write is read only by the NextGen Vanguard office.'],
                    ['text' => 'Give the reference', 'url' => $url], 'Reference request', ['eyebrow' => 'NextGen Vanguard']));
            } catch (Throwable $e) { error_log('[ngv] referee mail: ' . $e->getMessage()); }
        }
        self::audit('ngv.reference.requested', $id, ['application' => (int) $r['application_id'], 'send' => (int) $r['requests'] + 1], $by);
        return ['ok' => true, 'token' => $token, 'sends' => (int) $r['requests'] + 1];
    }

    /** Ask every referee of an application not yet asked. Returns how many were sent. */
    public static function requestAll(int $appId, string $by = 'staff'): int
    {
        $n = 0;
        foreach (self::forApp($appId) as $r) if ((string) $r['status'] === 'named' && !empty(self::request((int) $r['id'], $by)['ok'])) $n++;
        return $n;
    }

    /** The open request behind a link, or null. */
    public static function byToken(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{48}$/', $token)) return null;
        self::ensure();
        $st = NgvDb::pdo()->prepare("SELECT * FROM ngv_referees WHERE token_hash = ? AND status = 'requested' AND requested_at > ?");
        $st->execute([hash('sha256', $token), gmdate('Y-m-d H:i:s', time() - self::LINK_DAYS * 86400)]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Check a reference form. Pure: the questions are the constants above.
     * @return array{ok:bool, errors:array<string,string>, clean:array<string,mixed>}
     */
    public static function validateResponse(array $in): array
    {
        $e = []; $c = [];
        $pick = static fn(string $k, array $opts): string => is_string($in[$k] ?? null) && isset($opts[$in[$k]]) ? $in[$k] : '';
        $yn = static fn(string $k): string => ($in[$k] ?? '') === 'yes' ? 'yes' : (($in[$k] ?? '') === 'no' ? 'no' : '');
        $c['capacity'] = $pick('capacity', self::CAPACITY);
        if ($c['capacity'] === '') $e['capacity'] = 'How you know them.';
        $c['known_years'] = is_numeric($in['known_years'] ?? null) ? max(0, min(60, (int) $in['known_years'])) : -1;
        if ($c['known_years'] < 0) $e['known_years'] = 'For how many years you have known them (0 if less than a year).';
        $c['related'] = $yn('related');
        if ($c['related'] === '') $e['related'] = 'Whether you are related to them.';

        $c['honest'] = $yn('honest');
        $c['honest_detail'] = self::s($in['honest_detail'] ?? '', 1500);
        if ($c['honest'] === '') $e['honest'] = 'Whether you have found them honest and trustworthy.';
        elseif ($c['honest'] === 'no' && mb_strlen($c['honest_detail']) < 5) $e['honest'] = 'Give us the details.';

        $c['ratings'] = [];
        foreach (self::TRAITS as $k => $label) {
            $v = is_array($in['rating'] ?? null) ? ($in['rating'][$k] ?? '') : '';
            if (!is_string($v) || !isset(self::RATINGS[$v])) { $e['rating_' . $k] = $label . ': choose one, or “Cannot say”.'; $v = ''; }
            $c['ratings'][$k] = $v;
        }
        $c['ratings_reason'] = self::s($in['ratings_reason'] ?? '', 1500);
        if (array_intersect($c['ratings'], self::LOW_RATINGS) && mb_strlen($c['ratings_reason']) < 5) $e['ratings_reason'] = 'You rated something below average or poor: tell us why.';

        foreach (['safeguarding' => 'any reason they should not be trusted with younger children or in a group of young people', 'disciplinary' => 'any disciplinary matter at school or work they were the subject of'] as $k => $what) {
            $c[$k] = $yn($k);
            $c[$k . '_detail'] = self::s($in[$k . '_detail'] ?? '', 1500);
            if ($c[$k] === '') $e[$k] = 'Say whether you know of ' . $what . '.';
            elseif ($c[$k] === 'yes' && mb_strlen($c[$k . '_detail']) < 5) $e[$k] = 'Tell us briefly what it was, and the outcome.';
        }
        $c['recommend'] = $pick('recommend', self::RECOMMEND);
        if ($c['recommend'] === '') $e['recommend'] = 'Whether you recommend them.';
        $c['comments'] = mb_substr(trim(is_string($in['comments'] ?? null) ? $in['comments'] : ''), 0, 3000);

        $c['signed_name'] = self::s($in['signed_name'] ?? '', 120);
        $c['signed_position'] = self::s($in['signed_position'] ?? '', 120);
        $c['signed_org'] = self::s($in['signed_org'] ?? '');
        $c['signed_phone'] = self::s($in['signed_phone'] ?? '', 40);
        if (mb_strlen($c['signed_name']) < 3) $e['signed_name'] = 'Your name, as your signature.';
        if (strlen(self::digits($c['signed_phone'])) < 10) $e['signed_phone'] = 'A phone number we can call to confirm this reference.';
        if (empty($in['declaration'])) $e['declaration'] = 'Confirm that what you have said is true to the best of your knowledge.';
        return ['ok' => $e === [], 'errors' => $e, 'clean' => $c];
    }

    /** A flag for the office. A relative's reference counts as a concern too: it is not independent. */
    public static function concern(array $a): bool
    {
        return ($a['safeguarding'] ?? '') === 'yes' || ($a['disciplinary'] ?? '') === 'yes'
            || ($a['honest'] ?? '') === 'no' || ($a['recommend'] ?? '') === 'no' || ($a['related'] ?? '') === 'yes'
            || in_array('poor', (array) ($a['ratings'] ?? []), true);
    }

    /** Record a reference. The row is claimed from 'requested' once, so a double submit counts once. */
    public static function respond(string $token, array $in, string $ip = ''): array
    {
        $r = self::byToken($token);
        if (!$r) return ['ok' => false, 'error' => 'This link is no longer open.'];
        $v = self::validateResponse($in);
        if (!$v['ok']) return ['ok' => false, 'errors' => $v['errors'], 'error' => 'Please check the highlighted answers.'];
        $concern = self::concern($v['clean']) ? 1 : 0;
        $st = NgvDb::pdo()->prepare("UPDATE ngv_referees SET status = 'received', responded_at = ?, response = ?, concern = ?, token_hash = '', ip_hash = ?
                                     WHERE id = ? AND status = 'requested'");
        $st->execute([self::now(), json_encode($v['clean'], JSON_UNESCAPED_UNICODE), $concern, $ip !== '' ? hash_hmac('sha256', $ip, function_exists('av_secret') ? av_secret() : 'ngv') : '', (int) $r['id']]);
        if ($st->rowCount() !== 1) return ['ok' => false, 'error' => 'This reference has already been sent.'];
        self::audit('ngv.reference.received', (int) $r['id'], ['application' => (int) $r['application_id'], 'concern' => $concern], 'referee');
        self::tellOffice($r, (bool) $concern, 'sent a reference');
        return ['ok' => true, 'concern' => (bool) $concern];
    }

    /** A referee who would rather not. */
    public static function decline(string $token, string $reason): array
    {
        $r = self::byToken($token);
        if (!$r) return ['ok' => false, 'error' => 'This link is no longer open.'];
        $st = NgvDb::pdo()->prepare("UPDATE ngv_referees SET status = 'declined', responded_at = ?, response = ?, token_hash = '' WHERE id = ? AND status = 'requested'");
        $st->execute([self::now(), json_encode(['declined_reason' => self::s($reason, 500)], JSON_UNESCAPED_UNICODE), (int) $r['id']]);
        if ($st->rowCount() !== 1) return ['ok' => false, 'error' => 'This link is no longer open.'];
        self::audit('ngv.reference.declined', (int) $r['id'], ['application' => (int) $r['application_id']], 'referee');
        self::tellOffice($r, false, 'declined to give a reference');
        return ['ok' => true];
    }

    /**
     * Staff record a reference given on paper or by phone: who took it, how,
     * a short summary, and whether it raises a concern. The link closes.
     */
    public static function recordOffline(int $id, string $how, string $summary, bool $concern, string $by): array
    {
        $r = self::get($id);
        if (!$r) return ['ok' => false, 'error' => 'No such referee.'];
        if (!in_array((string) $r['status'], ['named', 'requested'], true)) return ['ok' => false, 'error' => 'That referee has already answered.'];
        if (!in_array($how, ['paper', 'phone'], true)) return ['ok' => false, 'error' => 'Say whether it came on paper or by phone.'];
        $summary = self::s($summary, 2000);
        if (mb_strlen($summary) < 20) return ['ok' => false, 'error' => 'Write what the referee said, in a sentence or two (at least 20 characters).'];
        $st = NgvDb::pdo()->prepare("UPDATE ngv_referees SET status = 'received', responded_at = ?, response = ?, concern = ?, token_hash = '' WHERE id = ? AND status IN ('named','requested')");
        $st->execute([self::now(), json_encode(['offline' => $how, 'summary' => $summary, 'taken_by' => $by], JSON_UNESCAPED_UNICODE), $concern ? 1 : 0, $id]);
        if ($st->rowCount() !== 1) return ['ok' => false, 'error' => 'That referee has already answered.'];
        self::audit('ngv.reference.offline', $id, ['application' => (int) $r['application_id'], 'how' => $how, 'concern' => $concern ? 1 : 0], $by);
        return ['ok' => true];
    }

    /**
     * The daily chase: a referee asked CHASE_DAYS or more ago who has not
     * answered is sent the link again, until AUTO_SENDS emails in all. Only
     * for applications still on their way (invited, booked, attended).
     */
    public static function chase(?int $now = null, int $limit = 200): int
    {
        self::ensure();
        $now = $now ?? time();
        $st = NgvDb::pdo()->prepare("SELECT r.id FROM ngv_referees r JOIN ngv_applications a ON a.id = r.application_id
                                     WHERE r.status = 'requested' AND r.requests < ? AND r.requested_at <= ?
                                       AND a.status IN ('invited','accepted','booked','attended') ORDER BY r.requested_at LIMIT " . max(1, $limit));
        $st->execute([self::AUTO_SENDS, gmdate('Y-m-d H:i:s', $now - self::CHASE_DAYS * 86400)]);
        $n = 0;
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) if (!empty(self::request((int) $id, 'cron')['ok'])) $n++;
        return $n;
    }

    private static function tellOffice(array $r, bool $concern, string $what): void
    {
        $to = defined('ADMIN_EMAIL') && ADMIN_EMAIL ? (string) ADMIN_EMAIL : (defined('FROM_EMAIL') ? (string) FROM_EMAIL : '');
        if ($to === '' || !class_exists('Mailer')) return;
        $app = NgvMember::application((int) $r['application_id']);
        $name = $app ? (trim((string) $app['name']) ?: 'an applicant') : 'an applicant';
        $h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $link = (defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : '') . '/academy/ngv/members.php?app=' . (int) $r['application_id'];
        try {
            @Mailer::send($to, ($concern ? 'Reference with a concern: ' : 'Reference: ') . $name, Mailer::shell(
                $concern ? 'A reference raises a concern' : 'A referee answered',
                [$h((string) $r['name']) . ' has ' . $h($what) . ' for <b>' . $h($name) . '</b>.',
                 $concern ? '<b>It raises a concern. Read it before they are registered.</b>' : 'It is with the application.'],
                ['text' => 'Read it', 'url' => $link], 'NGV reference', ['eyebrow' => 'NextGen Vanguard office']));
        } catch (Throwable $e) { error_log('[ngv] reference office mail: ' . $e->getMessage()); }
    }

    private static function audit(string $action, int $id, array $meta, string $by): void
    {
        if (!class_exists('AdminAudit')) return;
        try { AdminAudit::log('ngv', $action, 'ngv_referee#' . $id, (string) json_encode($meta), null, $by !== '' ? $by : 'system'); }
        catch (Throwable $e) { error_log('[ngv] reference audit: ' . $e->getMessage()); }
    }
}
