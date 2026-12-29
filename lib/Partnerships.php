<?php
declare(strict_types=1);

/**
 * lib/Partnerships.php — partnership enquiries, from /partner/ to the Studio (ADR 0048).
 *
 * Before this, every "Write to us about partnering" opened the visitor's mail app. An enquiry
 * then sat in whichever inbox it reached, nobody owned it, and nothing said whether it was
 * ever answered. Now:
 *
 *   sending     /partner/ asks who they are, which initiative, what kind of partnership and
 *               what they have in mind. FormGuard first (honeypot, block list, rate limits,
 *               spam score). A suspect enquiry is kept and flagged, never dropped. The sender
 *               gets a reference by email; the team gets an alert.
 *   the inbox   Studio → Partnerships. Every enquiry is an item in the owned queue
 *               ('partners', lib/QueueOwners.php): somebody takes it, with a due date, and it
 *               is late after PartnersTurnaround days unowned. Statuses: new, in conversation,
 *               agreed, not going ahead, closed. Staff reply from the Studio, so the whole
 *               conversation stays on the enquiry; notes are internal.
 *   own record  Staff never act on an enquiry sent from their own email address.
 *   audit       Every step, with the old and new status.
 *
 * Nothing here is hard to undo: a status moves back, a note is added, never edited. Erasing an
 * enquiry is a privacy request's (lib/PrivacyRequests.php), not this screen's.
 */
final class Partnerships
{
    public const KINDS = [
        'company' => 'A company or brand', 'foundation' => 'A foundation or funder', 'ngo' => 'A non-profit or NGO',
        'government' => 'Government or a public body', 'school' => 'A school or university', 'media' => 'Media',
        'individual' => 'Myself, as an individual', 'other' => 'Something else',
    ];
    public const WAYS = [
        'funding' => 'Funding or sponsorship', 'inkind' => 'Equipment, materials or services', 'skills' => 'Staff time and skills',
        'venue' => 'A venue or space', 'media' => 'Media and visibility', 'programme' => 'Running a programme together', 'other' => 'Something else',
    ];
    public const STATUSES = ['new' => 'Not answered yet', 'talking' => 'In conversation', 'agreed' => 'Partnership agreed', 'declined' => 'Not going ahead', 'closed' => 'Closed'];
    public const OPEN = ['new', 'talking'];
    public const MESSAGE_MIN = 40;
    public const MESSAGE_MAX = 3000;
    public const NOTE_MAX = 1000;
    public const REPLY_MAX = 4000;
    /** Where the team is told of a new enquiry, unless PARTNERS_NOTIFY_EMAIL is set. */
    public const NOTIFY_DEFAULT = 'info@afrovanguard.org.ng';

    /** Tests replace this: fn(string $to, string $subject, string $html, array $opt): bool. */
    public static $send = null;
    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) return;
        self::$ready = true;
        require_once AV_ROOT . '/lib/Migrations.php';
        Migrations::runSql(Database::pdo(), AV_ROOT . '/db/migrations/0029_partner_enquiries.main.sql');
    }

    /** The initiatives one may choose (slug => name), and "any". */
    public static function initiatives(): array
    {
        $out = ['any' => 'Not sure yet: Afrovanguard as a whole'];
        foreach (PublicProjects::initiatives() as $slug => $i) if ($slug !== 'org') $out[$slug] = $i['name'];
        return $out;
    }

    /* ── Sending ────────────────────────────────────────────────────────── */

    /**
     * $in: org, org_kind, name, role, email, phone, website, initiative, ways (list), message, hp, ms, turnstile.
     * @return array{ok:bool, ref?:string, id?:int, code?:string, error?:string}
     */
    public static function submit(array $in): array
    {
        self::ensure();
        $pdo = Database::pdo();
        $org = self::flat((string) ($in['org'] ?? ''), 200);
        $kind = (string) ($in['org_kind'] ?? '');
        $name = self::flat((string) ($in['name'] ?? ''), 120);
        $role = self::flat((string) ($in['role'] ?? ''), 120);
        $email = strtolower(trim((string) ($in['email'] ?? '')));
        $phone = self::flat((string) ($in['phone'] ?? ''), 60);
        $site = trim((string) ($in['website'] ?? ''));
        $init = (string) ($in['initiative'] ?? 'any');
        $ways = array_values(array_unique(array_filter(array_map('strval', (array) ($in['ways'] ?? [])), static fn($w) => isset(self::WAYS[$w]))));
        $msg = self::text((string) ($in['message'] ?? ''));

        $guard = class_exists('FormGuard') ? FormGuard::check('partnership', [
            'email' => $email, 'name' => $name, 'text' => $msg, 'hp' => (string) ($in['hp'] ?? ''),
            'ms' => $in['ms'] ?? null, 'turnstile' => (string) ($in['turnstile'] ?? ''), 'short' => ['org' => $org, 'role' => $role],
            'payload' => ['org' => $org, 'email' => $email],
        ], ['per_ip_hour' => 5, 'per_email_day' => 3, 'never_drop' => true]) : ['verdict' => 'pass', 'message' => ''];
        if ($guard['verdict'] === 'limited') return self::no('limited', $guard['message'] ?: 'Too many tries from here. Please wait a while and try again.');
        /* The honeypot: answered as if it went through, and nothing is kept. */
        if ($guard['verdict'] === 'blocked') return ['ok' => true, 'ref' => self::ref(0), 'id' => 0];

        if (mb_strlen($org) < 2 || mb_strlen($org) > 160) return self::no('invalid', 'Give the name of your organisation (or your own name, if it is just you).');
        if (!isset(self::KINDS[$kind])) return self::no('invalid', 'Say what kind of organisation you are.');
        if (mb_strlen($name) < 2 || mb_strlen($name) > 80) return self::no('invalid', 'Give your name, so we know whom to answer.');
        if (mb_strlen($role) > 80) return self::no('invalid', 'Keep your role under 80 characters.');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 191) return self::no('invalid', 'Give an email address we can answer you at.');
        if ($phone !== '' && !preg_match('/^\+?[0-9 ()\-]{7,20}$/', $phone)) return self::no('invalid', 'Give a phone number with digits only (a leading + is fine), or leave it empty.');
        if ($site !== '' && (!preg_match('~^https?://~i', $site) || !filter_var($site, FILTER_VALIDATE_URL) || mb_strlen($site) > 200)) return self::no('invalid', 'Give your website as a full address starting with https://, or leave it empty.');
        if (!isset(self::initiatives()[$init])) return self::no('invalid', 'Choose an expression, or "Not sure yet".');
        if (!$ways) return self::no('invalid', 'Tick at least one way you would like to partner.');
        if (mb_strlen($msg) < self::MESSAGE_MIN) return self::no('invalid', 'Tell us a little more about what you have in mind (at least ' . self::MESSAGE_MIN . ' characters).');
        if (mb_strlen($msg) > self::MESSAGE_MAX) return self::no('invalid', 'Keep it under ' . number_format(self::MESSAGE_MAX) . ' characters. We will ask for the rest.');

        /* Sent twice (a double click, a reload): the first one stands. */
        $dup = $pdo->prepare('SELECT ref FROM partner_enquiries WHERE email = ? AND org_name = ? AND created_at >= ? ORDER BY id DESC LIMIT 1');
        $dup->execute([$email, $org, gmdate('Y-m-d H:i:s', time() - 86400)]);
        if ($had = $dup->fetchColumn()) return self::no('duplicate', 'We already have your enquiry from today: ' . $had . '. We will answer it; no need to send it again.');

        $now = gmdate('Y-m-d H:i:s');
        $log = [['at' => $now, 'by' => $email, 'kind' => 'sent', 'text' => '']];
        $pdo->prepare('INSERT INTO partner_enquiries (ref, org_name, org_kind, contact_name, contact_role, email, phone, website, initiative, kinds, message, status, guard, log, created_at, updated_at)
                       VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute(['', $org, $kind, $name, $role, $email, $phone, $site, $init, implode(',', $ways), $msg, 'new', (string) $guard['verdict'],
                       json_encode($log, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $now, $now]);
        $id = (int) $pdo->lastInsertId();
        $ref = self::ref($id);
        $pdo->prepare('UPDATE partner_enquiries SET ref = ? WHERE id = ?')->execute([$ref, $id]);
        AdminAudit::log('partnerships', 'received', $ref, 'Partnership enquiry from ' . $org . ' (' . self::initiatives()[$init] . ')' . ($guard['verdict'] === 'held' ? ', flagged as possible spam' : ''), null, $email);
        self::tellTeam($id);
        self::tellSender($id);
        return ['ok' => true, 'ref' => $ref, 'id' => $id];
    }

    public static function ref(int $id): string { return 'PE-' . gmdate('Y') . '-' . str_pad((string) max(0, $id), 4, '0', STR_PAD_LEFT); }

    /* ── Staff ──────────────────────────────────────────────────────────── */

    public static function find(int $id): ?array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM partner_enquiries WHERE id = ?');
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ? self::shape($r) : null;
    }

    /** The inbox: 'open' (new and in conversation), one status, or 'all'; newest first; with counts. */
    public static function staffList(string $status = 'open', int $limit = 300): array
    {
        self::ensure();
        $pdo = Database::pdo();
        [$where, $args] = match (true) {
            $status === 'open' => [" WHERE status IN ('new','talking')", []],
            isset(self::STATUSES[$status]) => [' WHERE status = ?', [$status]],
            default => ['', []],
        };
        $st = $pdo->prepare('SELECT * FROM partner_enquiries' . $where . ' ORDER BY id DESC LIMIT ' . max(1, min(1000, $limit)));
        $st->execute($args);
        $rows = array_map([self::class, 'shape'], $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
        $counts = array_fill_keys(array_keys(self::STATUSES), 0);
        foreach ($pdo->query('SELECT status, COUNT(*) AS n FROM partner_enquiries GROUP BY status')->fetchAll(PDO::FETCH_ASSOC) ?: [] as $c) $counts[$c['status']] = (int) $c['n'];
        return ['rows' => $rows, 'counts' => $counts];
    }

    /** Own record: the enquiry was sent from the actor's own address. $actor is av_admin_actor(). */
    public static function own(array $e, string $actor): bool
    {
        $mail = strtolower(trim((string) ($e['email'] ?? '')));
        if ($mail === '' || !preg_match_all('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', $actor, $m)) return false;
        return in_array($mail, array_map('strtolower', $m[0]), true);
    }

    /**
     * Take an enquiry, or give it to another admin, through the owned queue. Nobody owns an
     * enquiry from their own address: not the one giving it, not the one given it.
     */
    public static function take(int $id, string $assignee, string $dueBy, string $actor): array
    {
        $e = self::find($id);
        if (!$e) return self::no('not_found', 'No such enquiry.');
        $assignee = trim($assignee) !== '' ? trim($assignee) : $actor;
        $mine = static fn(string $who): bool => self::own($e, $who) && !AdminRoles::alone($who, 'partnerships', 'Took an enquiry from their own address', $e['ref']);
        if ($mine($actor) || $mine($assignee)) return self::no('own_record', 'This enquiry came from that person’s own address, so somebody else takes it.');
        $r = QueueOwners::assign('partners', $id, $assignee, $dueBy, $actor);
        return $r['ok'] ? $r + ['enquiry' => self::find($id)] : self::no('invalid', (string) $r['error']);
    }

    /** Move an enquiry on. A reason is needed to end one (not going ahead, closed). */
    public static function setStatus(int $id, string $status, string $note, string $actor): array
    {
        $e = self::find($id);
        if (!$e) return self::no('not_found', 'No such enquiry.');
        if (self::own($e, $actor) && !AdminRoles::alone($actor, 'partnerships', 'Moved on an enquiry they sent', $e['ref'])) return self::no('own_record', 'You sent this enquiry, so somebody else handles it.');
        if (!isset(self::STATUSES[$status])) return self::no('invalid', 'Choose a status from the list.');
        if ($status === $e['status']) return ['ok' => true, 'unchanged' => true, 'enquiry' => $e];
        $note = self::text($note);
        if (mb_strlen($note) > self::NOTE_MAX) return self::no('invalid', 'Keep the note under ' . number_format(self::NOTE_MAX) . ' characters.');
        if (in_array($status, ['declined', 'closed'], true) && mb_strlen($note) < 5) return self::no('invalid', 'Say why it ends (a few words), for the record.');
        self::write($id, $status, ['kind' => 'status', 'text' => self::STATUSES[$e['status']] . ' → ' . self::STATUSES[$status] . ($note !== '' ? ': ' . $note : '')], $actor);
        AdminAudit::log('partnerships', 'status', $e['ref'], 'Moved the enquiry from ' . $e['org_name'] . ' to "' . self::STATUSES[$status] . '"' . ($note !== '' ? ': ' . $note : ''), null, $actor,
            AdminAudit::changes(['status' => $e['status']], ['status' => $status]));
        return ['ok' => true, 'enquiry' => self::find($id)];
    }

    /** An internal note: the team sees it, the sender never does. */
    public static function note(int $id, string $text, string $actor): array
    {
        $e = self::find($id);
        if (!$e) return self::no('not_found', 'No such enquiry.');
        if (self::own($e, $actor) && !AdminRoles::alone($actor, 'partnerships', 'Noted on an enquiry they sent', $e['ref'])) return self::no('own_record', 'You sent this enquiry, so somebody else handles it.');
        $text = self::text($text);
        if (mb_strlen($text) < 2) return self::no('invalid', 'Write the note first.');
        if (mb_strlen($text) > self::NOTE_MAX) return self::no('invalid', 'Keep the note under ' . number_format(self::NOTE_MAX) . ' characters.');
        self::write($id, null, ['kind' => 'note', 'text' => $text], $actor);
        AdminAudit::log('partnerships', 'note', $e['ref'], 'Added a note to the enquiry from ' . $e['org_name'], null, $actor);
        return ['ok' => true, 'enquiry' => self::find($id)];
    }

    /**
     * Answer the sender by email, from the Studio. The reply is kept on the enquiry, and a
     * new enquiry moves to "in conversation". Their answer comes back to the team's address.
     */
    public static function reply(int $id, string $text, string $actor): array
    {
        $e = self::find($id);
        if (!$e) return self::no('not_found', 'No such enquiry.');
        if (self::own($e, $actor) && !AdminRoles::alone($actor, 'partnerships', 'Answered an enquiry they sent', $e['ref'])) return self::no('own_record', 'You sent this enquiry, so somebody else answers it.');
        $text = self::text($text);
        if (mb_strlen($text) < 10) return self::no('invalid', 'Write the reply first (a sentence or two at least).');
        if (mb_strlen($text) > self::REPLY_MAX) return self::no('invalid', 'Keep the reply under ' . number_format(self::REPLY_MAX) . ' characters.');
        $paras = array_map(static fn($p) => nl2br(htmlspecialchars($p, ENT_QUOTES, 'UTF-8')), preg_split('/\n{2,}/', $text) ?: [$text]);
        $html = class_exists('Mailer') ? Mailer::shell('About your partnership enquiry', array_merge(['Dear ' . htmlspecialchars($e['contact_name'], ENT_QUOTES, 'UTF-8') . ','], $paras),
            null, 'A reply from Afrovanguard about ' . $e['ref'], ['eyebrow' => 'Partnerships', 'note' => 'Your reference: ' . $e['ref'] . '. Reply to this email to answer.']) : implode("\n\n", $paras);
        if (!self::mail($e['email'], 'Re: your partnership enquiry (' . $e['ref'] . ')', $html, ['replyTo' => self::teamAddress()])) {
            return self::no('mail', 'The reply could not be sent just now. Nothing was recorded. Check Studio → System → Email, then try again.');
        }
        self::write($id, $e['status'] === 'new' ? 'talking' : null, ['kind' => 'reply', 'text' => $text], $actor);
        AdminAudit::log('partnerships', 'reply', $e['ref'], 'Replied by email to ' . $e['org_name'], null, $actor,
            $e['status'] === 'new' ? AdminAudit::changes(['status' => 'new'], ['status' => 'talking']) : []);
        return ['ok' => true, 'enquiry' => self::find($id)];
    }

    /** Open enquiries, for Studio Today. */
    public static function openCount(): int
    {
        self::ensure();
        return (int) Database::pdo()->query("SELECT COUNT(*) FROM partner_enquiries WHERE status IN ('new','talking')")->fetchColumn();
    }

    /* ── Inside ─────────────────────────────────────────────────────────── */

    private static function write(int $id, ?string $status, array $entry, string $actor): void
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT log FROM partner_enquiries WHERE id = ?');
        $st->execute([$id]);
        $log = json_decode((string) ($st->fetchColumn() ?: '[]'), true);
        $log = is_array($log) ? $log : [];
        $now = gmdate('Y-m-d H:i:s');
        $log[] = ['at' => $now, 'by' => $actor] + $entry;
        $json = json_encode($log, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($status !== null) $pdo->prepare('UPDATE partner_enquiries SET status = ?, log = ?, updated_at = ? WHERE id = ?')->execute([$status, $json, $now, $id]);
        else $pdo->prepare('UPDATE partner_enquiries SET log = ?, updated_at = ? WHERE id = ?')->execute([$json, $now, $id]);
    }

    private static function shape(array $r): array
    {
        $log = json_decode((string) ($r['log'] ?? '[]'), true);
        $inits = self::initiatives();
        $ways = array_values(array_filter(explode(',', (string) $r['kinds'])));
        return [
            'id' => (int) $r['id'], 'ref' => (string) $r['ref'], 'org_name' => (string) $r['org_name'],
            'org_kind' => (string) $r['org_kind'], 'org_kind_label' => self::KINDS[$r['org_kind']] ?? 'Something else',
            'contact_name' => (string) $r['contact_name'], 'contact_role' => (string) $r['contact_role'], 'email' => (string) $r['email'],
            'phone' => (string) $r['phone'], 'website' => (string) $r['website'],
            'initiative' => (string) $r['initiative'], 'initiative_label' => $inits[$r['initiative']] ?? (string) $r['initiative'],
            'ways' => $ways, 'ways_label' => array_map(static fn($w) => self::WAYS[$w] ?? $w, $ways),
            'message' => (string) $r['message'], 'status' => (string) $r['status'], 'status_label' => self::STATUSES[$r['status']] ?? (string) $r['status'],
            'flagged' => (string) $r['guard'] === 'held', 'log' => is_array($log) ? $log : [],
            'created_at' => (string) $r['created_at'], 'updated_at' => (string) $r['updated_at'],
        ];
    }

    public static function teamAddress(): string
    {
        $a = trim((string) (getenv('PARTNERS_NOTIFY_EMAIL') ?: ''));
        return filter_var($a, FILTER_VALIDATE_EMAIL) ? $a : self::NOTIFY_DEFAULT;
    }

    private static function tellTeam(int $id): void
    {
        $e = self::find($id);
        if (!$e) return;
        $h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $site = defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : 'https://afrovanguard.org.ng';
        $rows = [
            '<b>' . $h($e['org_name']) . '</b> (' . $h($e['org_kind_label']) . ') would like to partner' . ($e['initiative'] !== 'any' ? ' with ' . $h($e['initiative_label']) : '') . '.',
            'Ways: ' . $h(implode(', ', $e['ways_label'])) . '.',
            $e['flagged'] ? '<b>Check it first:</b> the spam check was unsure of this one.' : '',
            'Take it in the Studio, so everybody can see who is answering. Please answer from there too: the reply is kept on the enquiry.',
        ];
        $html = class_exists('Mailer') ? Mailer::shell('New partnership enquiry: ' . $e['ref'], $rows, ['text' => 'Open Partnerships', 'url' => $site . '/admin/#partners'], $e['org_name'] . ' would like to partner') : '';
        self::mail(self::teamAddress(), 'New partnership enquiry from ' . $e['org_name'] . ' (' . $e['ref'] . ')', $html, []);
    }

    private static function tellSender(int $id): void
    {
        $e = self::find($id);
        if (!$e) return;
        $h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $html = class_exists('Mailer') ? Mailer::shell('We have your enquiry', [
            'Dear ' . $h($e['contact_name']) . ',',
            'Thank you for writing to Afrovanguard about a partnership with ' . $h($e['initiative'] === 'any' ? 'us' : $e['initiative_label']) . '. A member of the team will answer you, usually within five working days.',
            'Your reference is <b>' . $h($e['ref']) . '</b>. Quote it if you write to us about this.',
        ], null, 'Your reference: ' . $e['ref'], ['eyebrow' => 'Partnerships']) : '';
        self::mail($e['email'], 'Your partnership enquiry to Afrovanguard (' . $e['ref'] . ')', $html, ['replyTo' => self::teamAddress()]);
    }

    private static function mail(string $to, string $subject, string $html, array $opt): bool
    {
        try {
            if (is_callable(self::$send)) return (bool) (self::$send)($to, $subject, $html, $opt);
            return class_exists('Mailer') && Mailer::send($to, $subject, $html, $opt);
        } catch (Throwable $t) { error_log('[partnerships] mail: ' . $t->getMessage()); return false; }
    }

    private static function flat(string $s, int $max): string { return mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags($s))), 0, $max); }

    private static function text(string $s): string
    {
        $s = str_replace(["\r\n", "\r"], "\n", strip_tags($s));
        return trim((string) preg_replace(['/[ \t]+/', '/\n{3,}/'], [' ', "\n\n"], $s));
    }

    private static function no(string $code, string $error): array { return ['ok' => false, 'code' => $code, 'error' => $error]; }
}
