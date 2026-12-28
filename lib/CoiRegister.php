<?php
/**
 * lib/CoiRegister.php — the Generational COI register, loaded once (ADR 0142).
 *
 * The founding circles, COI 001–009, as the organisation set them out (the
 * "Generational Circles of Influence" document, December 2026): who leads each,
 * who sits in it, and which circle each Lead grew from. Staff preview how every
 * name matches a member account, choose an account where a name is unclear,
 * then load it. Loading opens or reuses each Lead's circle under its COI name and
 * places its members, moving anyone the site had seated elsewhere. A Lead keeps
 * their seat in the circle above (the Rule of Continuity).
 *
 * Names are matched, never guessed: the same words in any order is a match; a
 * name whose words all appear in exactly one account is a match to check; two or
 * more accounts, or none, wait for staff to choose. A name left unresolved is not
 * placed. Until the register is loaded the daily run forms no circles
 * (Circles::daily), so the site never builds a lineage that contradicts it.
 */
declare(strict_types=1);

final class CoiRegister
{
    /** [code, generation (0 = the Chief Mentor's circle), Lead, members]. Upstream: the circle the Lead sits in.
        Simeon, Joseph, Kehinde and Rhodar Ojo carry the full names the People page gives them (owner, 2026-12-28):
        the document gave only part of each name. "Christiana" and "Talabi Oluwaseyi" are not on the People page. */
    public const CIRCLES = [
        ['001', 0, 'Babatunde Adeola', ['Ujagbe Onofua', 'Anuoluwapo Ogunbanjo', 'Eleyinmi Oluwaseun', 'Esther Nkechukwuyerem Sodade', 'Olufunmilayo Agbeniyi']],
        ['002', 1, 'Ujagbe Onofua', ['Modinat Tijani', 'Adenike Faith', 'Basirat Iyabode Awolaja', 'Cassandra Nkwoporo', 'Simeon Rekedei']],
        ['003', 1, 'Anuoluwapo Ogunbanjo', ['Gbemisola Jaiyesimi', 'Rhodar Ojo Aduragbemi', 'Chidozie Benedict Offor', 'Godwin Imaobong', 'Chidozie Bright']],
        ['004', 1, 'Eleyinmi Oluwaseun', ['Muhammed Ohunene', 'Oludipe Olamiposi', 'Solomon Afuwape', 'Emmanuel Onuche', 'Dann Nathan Unuabona']],
        ['005', 1, 'Esther Nkechukwuyerem Sodade', ['Olajumoke Valentina Olaosebikan', 'Omolola Adefuye', 'Jennifer Arinze', 'Ayoade Nasrat Olusola', 'Temitope Adebayo']],
        ['006', 1, 'Olufunmilayo Agbeniyi', ['Famous Falade', 'Uduak Effiong', 'Lawal Motunrayo Adeola', 'Arit Olukoya', 'Glory Adetutu Oluwaseesin']],
        ['007', 2, 'Adenike Faith', ['Talabi Oluwaseyi', 'Esther Oluwasanmi', 'Adejoke Bidemi Adeshina', 'Olaniyi Serah Bunmi', 'Egbe Victoria']],
        ['008', 2, 'Simeon Rekedei', ['Agu Jachike', 'Joseph Whensu', 'Akanla Kehinde Clara', 'Moshood Maryam', 'Olowogaba Yetunde']],
        ['009', 2, 'Gbemisola Jaiyesimi', ['Blessing Willie', 'Kogbe Benjamin Vioh', 'Bushrah Olasode', 'Christiana', 'Victory Monjolajesu Thomas']],
    ];

    public const META = 'coi_register_loaded';
    /** "count|since": founding names still waiting for staff after a load. */
    public const PENDING = 'coi_register_pending';
    /** Days the site keeps founding seats free for names staff have not resolved. */
    public const HOLD_DAYS = 7;

    /** True until staff load the register: the daily run waits for it. */
    public static function waiting(): bool
    {
        return (string) (Database::metaGet(self::META) ?? '') === '';
    }

    /**
     * True while the site holds back from placing anyone else: the register is not
     * loaded, or founding names wait for staff (for up to HOLD_DAYS). Keeps their
     * seats free, so a founding circle is never filled by someone off the list.
     */
    public static function holding(?int $now = null): bool
    {
        if (self::waiting()) return true;
        $p = explode('|', (string) (Database::metaGet(self::PENDING) ?? ''));
        if ((int) ($p[0] ?? 0) <= 0) return false;
        $since = strtotime(((string) ($p[1] ?? '')) . ' UTC') ?: 0;
        return ($now ?? time()) < $since + self::HOLD_DAYS * 86400;
    }

    public static function circleName(string $code, string $lead): string
    {
        return 'COI ' . $code . ' · ' . $lead;
    }

    /** "Van. Esther  Sodade" → ['esther', 'sodade'], sorted. */
    public static function words(string $name): array
    {
        $n = mb_strtolower(trim($name));
        $n = (string) preg_replace('/^(van|vanguard|mr|mrs|ms|miss|dr)\.?\s+/u', '', $n);
        $n = (string) preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $n);
        $w = array_values(array_filter(preg_split('/\s+/u', $n) ?: [], static fn($x) => $x !== ''));
        sort($w);
        return $w;
    }

    /**
     * Every active account whose name could be $name.
     * @return array{how:string, id:int, candidates:list<array{id:int,name:string,email:string}>}
     *   how: exact (same words), part (its words all in one account's name: check it), several, none.
     */
    public static function match(string $name, ?array $accounts = null): array
    {
        $accounts = $accounts ?? self::accounts();
        $want = self::words($name);
        $exact = []; $part = [];
        foreach ($accounts as $a) {
            $have = self::words((string) $a['name']);
            if ($have === $want) { $exact[] = $a; continue; }
            if ($want && !array_diff($want, $have)) $part[] = $a;
        }
        $shape = static fn(array $a): array => ['id' => (int) $a['id'], 'name' => (string) $a['name'], 'email' => (string) $a['email']];
        if (count($exact) === 1) return ['how' => 'exact', 'id' => (int) $exact[0]['id'], 'candidates' => [$shape($exact[0])]];
        if (count($exact) > 1) return ['how' => 'several', 'id' => 0, 'candidates' => array_map($shape, $exact)];
        if (count($part) === 1) return ['how' => 'part', 'id' => (int) $part[0]['id'], 'candidates' => [$shape($part[0])]];
        return ['how' => count($part) > 1 ? 'several' : 'none', 'id' => 0, 'candidates' => array_map($shape, array_slice($part, 0, 12))];
    }

    private static function accounts(): array
    {
        return Database::pdo()->query("SELECT id, name, email FROM lms_users WHERE status = 'active' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * The preview: each circle, its Lead and members, how each name matched, and
     * what loading would change for them. $pick is [key => user id] for names
     * staff resolved by hand (key "002-L" for a Lead, "002-3" for the third member).
     */
    public static function plan(array $pick = []): array
    {
        Circles::ensure();
        $accounts = self::accounts();
        $byId = [];
        foreach ($accounts as $a) $byId[(int) $a['id']] = $a;
        $resolve = static function (string $key, string $name) use ($pick, $accounts, $byId): array {
            $m = self::match($name, $accounts);
            $p = (int) ($pick[$key] ?? 0);
            if ($p > 0) {
                if (isset($byId[$p])) return ['key' => $key, 'name' => $name, 'how' => 'chosen', 'id' => $p, 'candidates' => $m['candidates'], 'account' => (string) $byId[$p]['name']];
                return ['key' => $key, 'name' => $name, 'how' => 'none', 'id' => 0, 'candidates' => $m['candidates'], 'account' => '', 'note' => 'The account chosen is not an active member.'];
            }
            $acc = $m['id'] > 0 && isset($byId[$m['id']]) ? (string) $byId[$m['id']]['name'] : '';
            return ['key' => $key, 'name' => $name, 'how' => $m['how'], 'id' => $m['id'], 'candidates' => $m['candidates'], 'account' => $acc];
        };
        $out = []; $seen = []; $problems = [];
        foreach (self::CIRCLES as [$code, $gen, $lead, $members]) {
            $l = $resolve($code . '-L', $lead);
            $ms = [];
            foreach ($members as $i => $n) $ms[] = $resolve($code . '-' . ($i + 1), $n);
            $out[] = ['code' => $code, 'generation' => $gen, 'name' => self::circleName($code, $lead), 'lead' => $l, 'members' => $ms];
            foreach (array_merge([$l], $ms) as $p) if ($p['id'] > 0) $seen[$p['id']][] = $p['key'];
        }
        /* One account may appear twice only as a Lead and as a member of the circle above. */
        foreach ($seen as $id => $keys) {
            $leads = array_filter($keys, static fn($k) => str_ends_with($k, '-L'));
            if (count($keys) > 2 || count($leads) > 1 || (count($keys) === 2 && count($leads) !== 1)) $problems[] = 'One account is matched to ' . implode(', ', $keys) . ': choose the right account for each.';
        }
        $unresolved = 0;
        foreach ($out as $c) foreach (array_merge([$c['lead']], $c['members']) as $p) if ($p['id'] === 0) $unresolved++;
        return ['circles' => $out, 'unresolved' => $unresolved, 'problems' => $problems, 'loaded' => (string) (Database::metaGet(self::META) ?? '')];
    }

    /**
     * Load the register. Refused when the staff member doing it is in it (somebody
     * else must place them) or when one account is matched twice. Names left
     * unresolved are reported and not placed. Running it again changes nothing
     * that is already right.
     */
    public static function load(array $pick, string $by, int $actorUid, bool $exactOnly = false): array
    {
        $plan = self::plan($pick);
        /* The site's own load (autoLoad) places only names that match an account word for word.
           A part match waits for staff, like a name with no account. */
        if ($exactOnly) foreach ($plan['circles'] as $i => $c) {
            if ($c['lead']['how'] === 'part') $plan['circles'][$i]['lead']['id'] = 0;
            foreach ($c['members'] as $j => $m) if ($m['how'] === 'part') $plan['circles'][$i]['members'][$j]['id'] = 0;
        }
        if ($plan['problems']) return ['ok' => false, 'error' => implode(' ', $plan['problems'])];
        foreach ($plan['circles'] as $c) foreach (array_merge([$c['lead']], $c['members']) as $p) {
            if ($actorUid > 0 && $p['id'] === $actorUid) return ['ok' => false, 'error' => 'You are in the register, so another member of staff must load it.'];
        }
        $opened = 0; $reused = 0; $placed = 0; $moved = 0; $released = 0; $skipped = []; $refused = [];
        /* The first load annuls every circle formed before the register (owner, 2026-12-28): the founding
           circles start clean. Their records stay; anyone not placed again below is told. Later loads annul nothing. */
        $annul = self::waiting() ? Circles::annulAll('The circles were annulled: the founding circles now come from the COI register.') : ['closed' => 0, 'people' => []];
        $ids = [];
        /* First every circle, so each Lead is in place before anyone sits under them. */
        foreach ($plan['circles'] as $c) {
            $lid = $c['lead']['id'];
            if ($lid === 0) { $skipped[] = $c['name'] . ': its Lead has no account chosen, so it was not opened.'; continue; }
            $led = Circles::led($lid);
            if ($led) {
                $cid = (int) $led[0]['id'];
                Circles::rename($cid, $c['name']);
                $reused++;
            } else {
                $o = Circles::open($lid, ['name' => $c['name'], 'level' => '', 'about' => 'Generation ' . $c['generation'] . ' of the COI register.'], true);
                if (empty($o['ok'])) { $refused[] = $c['name'] . ': ' . ($o['error'] ?? 'could not open'); continue; }
                $cid = (int) $o['id']; $opened++;
            }
            $ids[$c['code']] = $cid;
        }
        /* Then the members: those the site seated elsewhere move; anyone else in these circles makes room. */
        foreach ($plan['circles'] as $c) {
            $cid = $ids[$c['code']] ?? 0;
            if (!$cid) {
                foreach ($c['members'] as $p) $skipped[] = $p['name'] . ' (' . $c['name'] . '): waits until its Lead is chosen.';
                continue;
            }
            $want = array_values(array_filter(array_map(static fn($p) => $p['id'], $c['members'])));
            foreach (Circles::members($cid) as $m) {
                if (in_array((int) $m['user_id'], $want, true)) continue;
                if (Circles::release($cid, (int) $m['user_id'], 'Your place was set by the COI register. The site will place you again within a day.')) $released++;
            }
            foreach ($c['members'] as $p) {
                if ($p['id'] === 0) { $skipped[] = $p['name'] . ' (' . $c['name'] . '): no account chosen, not placed.'; continue; }
                $place = Circles::placeOf($p['id']);
                if ($place && $place['status'] === 'active' && (int) $place['circle_id'] === $cid) continue;
                $r = ($place && $place['status'] === 'active')
                    ? Circles::staffMove($p['id'], $cid, 'Placed by the COI register.', $by, $actorUid)
                    : Circles::staffPlace($p['id'], $cid, $by, $actorUid);
                if (!empty($r['ok'])) { ($place && $place['status'] === 'active') ? $moved++ : $placed++; }
                else $refused[] = $p['name'] . ': ' . ($r['error'] ?? 'could not place');
            }
        }
        Database::metaSet(self::META, gmdate('Y-m-d H:i:s'));
        foreach ($annul['people'] as $uid) {
            $now = Circles::placeOf($uid);
            if ($now && $now['status'] === 'active') continue;
            if (Circles::led($uid)) continue;
            Circles::tell($uid, 'Your circle has been annulled', 'The circles formed before have been annulled, because the founding circles now come from the COI register. You do not need to do anything: the site places you in a circle and emails you when it does.');
        }
        $left = count($skipped) + count($refused);
        $was = explode('|', (string) (Database::metaGet(self::PENDING) ?? ''));
        Database::metaSet(self::PENDING, $left > 0 ? $left . '|' . ((int) ($was[0] ?? 0) > 0 && !empty($was[1]) ? $was[1] : gmdate('Y-m-d H:i:s')) : '');
        return ['ok' => true, 'annulled' => $annul['closed'], 'opened' => $opened, 'reused' => $reused, 'placed' => $placed, 'moved' => $moved, 'released' => $released, 'skipped' => $skipped, 'refused' => $refused];
    }

    /**
     * The site loads the register by itself on the first daily run after upload
     * (owner, 2026-12-28; ADR 0142 amendment 2). Only names that match one account
     * word for word are placed; the rest are listed for staff, who resolve them in
     * the Studio and load again (which changes only what differs). If one account
     * is matched twice, nothing loads and staff are told once.
     */
    public static function autoLoad(): array
    {
        if (!self::waiting()) return ['ok' => true, 'already' => true];
        if (class_exists('AvRules') && (int) AvRules::get('circles.register_auto') !== 1) return ['ok' => false, 'error' => 'off'];
        $r = self::load([], 'the site', 0, true);
        if (empty($r['ok'])) {
            if ((string) (Database::metaGet('coi_register_auto_refused') ?? '') === '') {
                Database::metaSet('coi_register_auto_refused', gmdate('Y-m-d H:i:s'));
                self::tellStaff('The COI register could not load by itself', 'The site tried to load the founding circles (COI 001 to 009) and stopped: ' . (string) ($r['error'] ?? 'unknown') . ' Choose the right accounts under Mentorship > Circles > The COI register, then load it.');
            }
            return $r;
        }
        if (class_exists('AdminAudit')) {
            try { AdminAudit::log('mentorship', 'coi_register_load', 'COI 001-009', 'The site loaded the COI register: ' . ($r['annulled'] ?? 0) . ' earlier circles annulled, ' . $r['opened'] . ' opened, ' . $r['reused'] . ' reused, ' . $r['placed'] . ' placed, ' . $r['moved'] . ' moved, ' . $r['released'] . ' made room, ' . count($r['skipped']) . ' waiting for staff, ' . count($r['refused']) . ' refused', null, 'the site'); }
            catch (Throwable $e) { error_log('[coiregister] audit: ' . $e->getMessage()); }
        }
        $left = array_merge($r['skipped'], $r['refused']);
        if ($left) self::tellStaff('COI register loaded: ' . count($left) . ' name' . (count($left) === 1 ? '' : 's') . ' need you',
            'The site loaded the founding circles. These names matched no single account word for word, so they were not placed: ' . implode(' ', $left) . ' Choose each account under Mentorship > Circles > The COI register, then load it again. Until you do, the site places nobody else, so their seats stay free, for up to ' . self::HOLD_DAYS . ' days.');
        return $r;
    }

    /** Email the admins who can act on it (the same circle as other staff alerts). */
    private static function tellStaff(string $subject, string $line): void
    {
        if (!class_exists('Mailer') || !class_exists('AdminRoles')) return;
        try {
            $to = [];
            foreach (AdminRoles::list() as $a) {
                $e = trim((string) ($a['email'] ?? ''));
                if ($e !== '' && filter_var($e, FILTER_VALIDATE_EMAIL) && in_array((string) ($a['role'] ?? ''), ['superadmin', 'admin'], true)) $to[] = $e;
            }
            if (!$to) return;
            $site = defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : '';
            $html = Mailer::shell('Circles of Influence', [htmlspecialchars($line, ENT_QUOTES, 'UTF-8')], ['url' => $site . '/admin/#mentorship', 'text' => 'Open the Studio'], $subject);
            foreach (array_slice(array_unique($to), 0, 10) as $addr) { try { @Mailer::send($addr, $subject, $html); } catch (Throwable $e) {} }
        } catch (Throwable $e) { error_log('[coiregister] staff alert: ' . $e->getMessage()); }
    }
}
