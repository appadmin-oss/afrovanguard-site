<?php
declare(strict_types=1);

/**
 * lib/ProfileAdmin.php — the Studio's management of People profiles, with guards (ADR 0027).
 *
 *   save($pdo, $in, $actor)                     add or edit a profile. What is typed is checked
 *                                               first (check()), and the change is logged old → new.
 *   setShown($pdo, $id, $show, $reason, $actor) hide a profile from the People page and search,
 *                                               with a reason the member is told, or show it again.
 *   delete($pdo, $id, $actor, $role, $selfId)   remove a profile for good. An admin's removal
 *                                               waits for a second person (lib/Approvals.php).
 *
 * The guards on every write:
 *   - nobody manages their OWN profile here: they use the portal, where their words are
 *     their own (own()). That includes approving the removal of their own profile;
 *   - every write is in the audit trail (AdminAudit::log), with what changed;
 *   - hiding needs a reason, and the member hears it in their portal;
 *   - the Studio form never hides a profile by itself: an edit keeps it shown or hidden as
 *     it was, so a profile only disappears through setShown(), with its reason.
 * The capability (Studio management only) and the CSRF check sit in admin/api.php.
 */
final class ProfileAdmin
{
    /** Longest each typed field may be, in characters. */
    public const LIMITS = ['name' => 120, 'role' => 120, 'tagline' => 160, 'bio' => Bio::MAX, 'location' => 120, 'profession' => 120,
                           'grp' => 120, 'votm_reason' => 400, 'votm_quote' => 200];
    public const REASON_MIN = 5;
    public const REASON_MAX = 300;

    /**
     * What is wrong with a profile as typed, or null when it may be saved.
     * $id is the row being edited (0 for a new one), so its own email is not a duplicate.
     */
    public static function check(PDO $pdo, array $in, int $id = 0): ?string
    {
        if (trim((string) ($in['name'] ?? '')) === '') return 'A name is required.';
        if (trim((string) ($in['late_on'] ?? '')) !== '' && av_team_late_on((string) $in['late_on']) === '') return 'Give the date of passing as a year (2025) or a date (2025-03-14), or leave it blank.';
        foreach (self::LIMITS as $k => $max) {
            if (mb_strlen(trim((string) ($in[$k] ?? ''))) > $max) return ucfirst(str_replace('_', ' ', $k)) . " is too long: at most $max characters.";
        }
        $photo = trim((string) ($in['photo'] ?? $in['photo_url'] ?? ''));
        if ($photo !== '' && !self::photoOk($photo)) return 'The photo must be an upload from the Studio or an https:// address.';
        $email = trim((string) ($in['email'] ?? ''));
        if ($email !== '') {
            if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) return 'That contact email is not right.';
            $st = $pdo->prepare('SELECT id FROM team WHERE LOWER(email) = ? AND id <> ? LIMIT 1');
            $st->execute([strtolower($email), $id]);
            if ($st->fetchColumn()) return 'Another profile already has that email. One person, one profile.';
        }
        $socials = $in['socials'] ?? [];
        if (is_array($socials)) {
            foreach ($socials as $k => $url) {
                $url = trim((string) $url);
                if ($url === '') continue;
                if ($k === 'email') {
                    if (!filter_var($url, FILTER_VALIDATE_EMAIL)) return 'The public email on the profile is not right.';
                    continue;
                }
                if (!av_team_social_ok((string) $k, $url)) {
                    $name = AV_TEAM_SOCIALS[$k] ?? (string) $k;
                    return $k === 'web' ? 'The website must be a full https:// address.' : "That is not a $name link: use the https:// address of the $name profile.";
                }
            }
        }
        return null;
    }

    /** A Studio upload (a path on this site) or an https address. Never javascript:, data: or http:. */
    public static function photoOk(string $u): bool
    {
        if (strlen($u) > 500 || str_contains($u, '..')) return false;
        if (preg_match('~^/(?!/)[A-Za-z0-9/_\-.%]+$~', $u)) return true;
        return (bool) preg_match('~^https://~i', $u) && filter_var($u, FILTER_VALIDATE_URL) !== false;
    }

    /**
     * Is this the actor's own profile? True when the row's email, or the email being
     * saved, is one of the addresses in $actor. A held request runs as
     * "requester (approved by approver)", so both people are checked.
     */
    public static function own(?array $row, array $in, string $actor): bool
    {
        if (!preg_match_all('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', $actor, $m)) return false;
        $mine = array_map('strtolower', $m[0]);
        foreach ([(string) ($row['email'] ?? ''), (string) ($in['email'] ?? '')] as $e) {
            $e = strtolower(trim($e));
            if ($e !== '' && in_array($e, $mine, true)) return true;
        }
        return false;
    }

    /** The HTTP status for a refusal: 403 own profile, 404 gone, 409 the other side's choice, 422 anything typed wrong. */
    public static function status(array $r): int
    {
        return match ((string) ($r['code'] ?? '')) { 'own_record' => 403, 'not_found' => 404, 'member_choice', 'held_by_studio' => 409, 'rate' => 429, default => 422 };
    }

    /** One team row, or null. */
    public static function row(PDO $pdo, int $id): ?array
    {
        if ($id <= 0) return null;
        av_team_ensure($pdo);
        $st = $pdo->prepare('SELECT * FROM team WHERE id = ?');
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    }

    /** @return array{ok:bool, id?:int, code?:string, error?:string} */
    public static function save(PDO $pdo, array $in, string $actor): array
    {
        av_team_ensure($pdo);
        $id = (int) ($in['id'] ?? 0);
        $old = null;
        if ($id > 0 && !($old = self::row($pdo, $id))) return ['ok' => false, 'code' => 'not_found', 'error' => 'That profile no longer exists.'];
        /* "linkedin.com/in/ada" is what people paste: the portal takes it, so the Studio does too. */
        if (is_array($in['socials'] ?? null)) {
            foreach ($in['socials'] as $k => $v) {
                $v = trim((string) $v);
                $in['socials'][$k] = ($v !== '' && $k !== 'email' && !preg_match('~^[a-z][a-z0-9+.\-]*:~i', $v)) ? 'https://' . $v : $v;
            }
            $in['socials'] = array_filter($in['socials'], static fn($v) => $v !== '');
        }
        if (array_key_exists('bio', $in)) $in['bio'] = Bio::tidy((string) $in['bio']);
        if (self::own($old, $in, $actor)) return ['ok' => false, 'code' => 'own_record', 'error' => 'This is your own profile. Change it from your portal, or ask another admin.'];
        if (($err = self::check($pdo, $in, $id)) !== null) return ['ok' => false, 'code' => 'invalid', 'error' => $err];
        /* The phone (ADR 0143): checked before anything is saved. */
        $phone = null;
        if (array_key_exists('phone', $in)) {
            $phone = MemberRoster::cleanPhone((string) $in['phone']);
            if ($phone !== '' && strlen((string) preg_replace('/\D/', '', $phone)) < 7) return ['ok' => false, 'code' => 'invalid', 'error' => 'That phone number is too short. Use the full number, like 0803 123 4567.'];
        }
        /* The form does not hide or show a profile that exists: setShown() does, with a reason. */
        if ($old) $in['active'] = (int) $old['active'];
        $newId = av_team_save($pdo, $in);
        if ($phone !== null) self::savePhone($pdo, $newId, $phone, $actor);
        $new = self::row($pdo, $newId) ?? [];
        $keep = ['name', 'role', 'tier', 'featured', 'operations', 'tagline', 'bio', 'location', 'photo_url', 'grp', 'body', 'office',
                 'socials', 'email', 'birthday', 'votm_month', 'votm_reason', 'votm_quote', 'position', 'active', 'late', 'late_on'];
        $diff = AdminAudit::changes(array_intersect_key($old ?? [], array_flip($keep)), array_intersect_key($new, array_flip($keep)), ['birthday']);
        AdminAudit::log('people', $old ? 'profile_edit' : 'profile_add', 'team:' . $newId,
            ($old ? 'Edited the People profile of ' : 'Added a People profile for ') . (string) ($new['name'] ?? ''), null, $actor, $diff);
        /* Marking someone as having passed, or undoing it, has its own line in the trail (ADR 0117). */
        if ((int) ($old['late'] ?? 0) !== (int) ($new['late'] ?? 0)) {
            AdminAudit::log('people', (int) ($new['late'] ?? 0) ? 'profile_late' : 'profile_late_undo', 'team:' . $newId,
                ((int) ($new['late'] ?? 0) ? 'Marked as late: ' : 'No longer marked as late: ') . (string) ($new['name'] ?? ''), null, $actor,
                ['late' => ['from' => (int) ($old['late'] ?? 0), 'to' => (int) ($new['late'] ?? 0)]]);
        }
        return ['ok' => true, 'id' => $newId];
    }

    /**
     * The phone staff see for a People profile (ADR 0143): the linked account's member phone
     * when there is one (the number WhatsApp uses), else the one kept on the profile. Private:
     * only the Studio reads it; no public payload carries it.
     */
    public static function phoneOf(PDO $pdo, array $row): string
    {
        $uid = class_exists('PersonRecord') ? PersonRecord::accountId($pdo, (string) ($row['email'] ?? '')) : 0;
        if ($uid > 0) {
            $p = MemberRoster::phoneOf($uid);
            if ($p !== '') return $p;
        }
        return (string) ($row['phone'] ?? '');
    }

    /**
     * One number per person: kept on the profile, and written to the linked account's member
     * profile too, so the People page and the member desk never disagree. The number itself is
     * never written to the activity log, only that it changed.
     */
    private static function savePhone(PDO $pdo, int $teamId, string $phone, string $actor): void
    {
        $row = self::row($pdo, $teamId);
        if (!$row) return;
        $was = self::phoneOf($pdo, $row);
        $pdo->prepare('UPDATE team SET phone = ? WHERE id = ?')->execute([$phone, $teamId]);
        $uid = class_exists('PersonRecord') ? PersonRecord::accountId($pdo, (string) ($row['email'] ?? '')) : 0;
        if ($uid > 0 && $phone !== '') MemberRoster::setPhone($uid, $phone);
        if ($was !== $phone) AdminAudit::log('people', 'profile_phone', 'team:' . $teamId,
            ($phone === '' ? 'Removed the phone of ' : ($was === '' ? 'Added a phone for ' : 'Changed the phone of ')) . (string) $row['name'] . ($uid > 0 && $phone !== '' ? ' (their member account too)' : ''), null, $actor);
    }

    /** @return array{ok:bool, unchanged?:bool, code?:string, error?:string} */
    public static function setShown(PDO $pdo, int $id, bool $show, string $reason, string $actor): array
    {
        $row = self::row($pdo, $id);
        if (!$row) return ['ok' => false, 'code' => 'not_found', 'error' => 'That profile no longer exists.'];
        if (self::own($row, [], $actor)) return ['ok' => false, 'code' => 'own_record', 'error' => 'This is your own profile. Hide it from your portal, or ask another admin.'];
        $reason = trim((string) preg_replace('/\s+/', ' ', strip_tags($reason)));
        if (!$show && (mb_strlen($reason) < self::REASON_MIN || mb_strlen($reason) > self::REASON_MAX)) {
            return ['ok' => false, 'code' => 'invalid', 'error' => 'Say why it is hidden (' . self::REASON_MIN . ' to ' . self::REASON_MAX . ' characters). The member is told.'];
        }
        $held = trim((string) ($row['hidden_at'] ?? '')) !== '';
        /* The member's own "take me off" is theirs: the Studio does not put them back. */
        if ($show && trim((string) ($row['opted_out_at'] ?? '')) !== '') {
            return ['ok' => false, 'code' => 'member_choice', 'error' => 'They took themselves off the People page. Only they can come back, from their portal.'];
        }
        if ($show ? (!$held && (int) $row['active'] === 1) : $held) return ['ok' => true, 'unchanged' => true];
        if ($show) $pdo->prepare("UPDATE team SET active = 1, hidden_at = '', hidden_reason = '', hidden_by = '' WHERE id = ?")->execute([$id]);
        else $pdo->prepare('UPDATE team SET active = 0, hidden_at = ?, hidden_reason = ?, hidden_by = ? WHERE id = ?')
                 ->execute([gmdate('Y-m-d H:i:s'), $reason, mb_substr($actor, 0, 190), $id]);
        av_team_changed();
        $name = (string) $row['name'];
        AdminAudit::log('people', $show ? 'profile_show' : 'profile_hide', 'team:' . $id,
            ($show ? 'Showed the People profile of ' : 'Hid the People profile of ') . $name . ($show ? '' : ': ' . $reason), null, $actor,
            ['active' => ['from' => (int) $row['active'], 'to' => $show ? 1 : 0]]);
        $uid = class_exists('PersonRecord') ? PersonRecord::accountId($pdo, (string) $row['email']) : 0;
        if ($uid > 0 && class_exists('Notifications')) {
            try {
                Notifications::push($uid, 'people_visibility',
                    $show ? 'Your People profile is shown again' : 'Your People profile has been hidden',
                    $show ? 'It is back on the People page.' : 'It is off the People page and out of search engines for now. The reason given: ' . $reason,
                    '/portal/#pplCard', 'people_vis_' . $id . '_' . gmdate('YmdHis') . '_' . ($show ? 's' : 'h'));
            } catch (Throwable $e) { error_log('[profileadmin] notice skipped: ' . $e->getMessage()); }
        }
        return ['ok' => true];
    }

    /**
     * Remove a profile for good. Hard to undo, so an admin's removal is held for a
     * second person; $approved is set only when Approvals runs it after that.
     * @return array{ok:bool, held?:bool, code?:string, error?:string}
     */
    public static function delete(PDO $pdo, int $id, string $actor, string $role, int $selfId, bool $approved = false): array
    {
        $row = self::row($pdo, $id);
        if (!$row) return ['ok' => false, 'code' => 'not_found', 'error' => 'That profile no longer exists.'];
        if (self::own($row, [], $actor) && !AdminRoles::alone($actor, 'people', 'Removed their own People profile', 'team:' . $id)) return ['ok' => false, 'code' => 'own_record', 'error' => 'Somebody else removes your own profile.'];
        $name = (string) $row['name'];
        if (!$approved && class_exists('Approvals') && ($needs = Approvals::needsFor($role, $actor)) !== null) {
            return Approvals::hold('team_delete', ['id' => $id], 'Remove the People profile of ' . $name . ' for good', $actor, $role, $selfId, $needs);
        }
        av_team_delete($pdo, $id);
        /* What was removed stays in the trail, so it can be typed back in. */
        $kept = array_intersect_key($row, array_flip(['name', 'role', 'tier', 'body', 'office', 'location', 'tagline']));
        AdminAudit::log('people', 'profile_delete', 'team:' . $id, 'Removed the People profile of ' . $name . ' for good', null, $actor,
            array_map(static fn($v) => ['from' => $v, 'to' => null], $kept));
        return ['ok' => true];
    }

    /* ══ From the member's own portal (portal/people-listing.php) ═══════════════
       Their own row only: the email comes from the session, never the request.
       They change what is theirs to say (tagline, location, which photo); their name,
       post and placement are the Studio's record. Every change is in the audit trail. */

    /** The member's own row, found by their session email, or null. */
    public static function ownRow(PDO $pdo, string $email): ?array
    {
        av_team_ensure($pdo);
        $email = strtolower(trim($email));
        if ($email === '') return null;
        $st = $pdo->prepare('SELECT * FROM team WHERE LOWER(email) = ? LIMIT 1');
        $st->execute([$email]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    }

    /**
     * Save one's own tagline, location and photo. $in['photo'] is 'keep', 'card' (the photo
     * on their member card, which they took and checked) or 'none': never an address they
     * type, so nobody puts somebody else's picture, or a tracking pixel, on their profile.
     * @return array{ok:bool, code?:string, error?:string}
     */
    public static function saveOwn(PDO $pdo, string $email, array $in): array
    {
        $row = self::ownRow($pdo, $email);
        if (!$row) return ['ok' => false, 'code' => 'not_found', 'error' => 'You are not in the team directory yet. It fills in overnight — try tomorrow.'];
        $set = [];
        foreach (['profession', 'tagline', 'location'] as $k) {
            if (!array_key_exists($k, $in)) continue;
            $v = trim((string) preg_replace('/\s+/', ' ', strip_tags((string) $in[$k])));
            if (mb_strlen($v) > self::LIMITS[$k]) return ['ok' => false, 'code' => 'invalid', 'error' => 'Your ' . $k . ' is too long: at most ' . self::LIMITS[$k] . ' characters.'];
            if (preg_match('~https?://|www\.|@~i', $v)) return ['ok' => false, 'code' => 'invalid', 'error' => 'Put links and addresses in your social links, not in your ' . $k . '.'];
            $set[$k] = $v;
        }
        $photo = (string) ($in['photo'] ?? 'keep');
        if ($photo === 'none') $set['photo_url'] = '';
        elseif ($photo === 'card') {
            $uid = class_exists('PersonRecord') ? PersonRecord::accountId($pdo, $email) : 0;
            $card = ($uid > 0 && class_exists('CardPhoto')) ? (string) (CardPhoto::of($uid)['photo'] ?? '') : '';
            if ($card === '' || !self::photoOk($card)) return ['ok' => false, 'code' => 'invalid', 'error' => 'Add a photo to your member card first (Membership → Your card), then use it here.'];
            $set['photo_url'] = $card;
        } elseif ($photo !== 'keep') return ['ok' => false, 'code' => 'invalid', 'error' => 'Choose your card photo, no photo, or keep the one you have.'];
        if (!$set) return ['ok' => true, 'unchanged' => true];
        $cols = implode(', ', array_map(static fn($k) => "$k = ?", array_keys($set)));
        $pdo->prepare("UPDATE team SET $cols WHERE id = ?")->execute([...array_values($set), (int) $row['id']]);
        /* One profession per person: the account's member profile follows (ADR 0030). */
        if (array_key_exists('profession', $set) && $set['profession'] !== '' && class_exists('MemberSetup')) MemberSetup::syncProfession($pdo, $email, $set['profession']);
        av_team_changed();
        $diff = AdminAudit::changes(array_intersect_key($row, $set), $set);
        if ($diff) AdminAudit::log('people', 'profile_own_edit', 'team:' . $row['id'], 'Changed their own People profile: ' . implode(', ', array_keys($diff)), null, $email, $diff);
        return ['ok' => true];
    }

    /**
     * "Remove my profile": off the People page and out of search, and what they wrote is
     * cleared (bio, tagline, location, photo, links). Their name and post stay with the
     * Studio, as the record of who held which post; the nightly sync never re-publishes it,
     * because only they can say yes again.
     * @return array{ok:bool, code?:string, error?:string}
     */
    public static function removeOwn(PDO $pdo, string $email): array
    {
        $row = self::ownRow($pdo, $email);
        if (!$row) return ['ok' => false, 'code' => 'not_found', 'error' => 'You are not in the team directory, so there is nothing to remove.'];
        av_team_opt_out($pdo, $email);
        $pdo->prepare("UPDATE team SET bio = '', tagline = '', location = '', profession = '', photo_url = '', socials = '' WHERE id = ?")->execute([(int) $row['id']]);
        if (class_exists('ProfileGallery')) ProfileGallery::clearTeam($pdo, (int) $row['id']);
        av_team_changed();
        $was = array_filter(array_intersect_key($row, array_flip(['bio', 'tagline', 'location', 'profession', 'photo_url', 'socials'])), static fn($v) => (string) $v !== '');
        AdminAudit::log('people', 'profile_own_remove', 'team:' . $row['id'], 'Removed their own People profile and cleared what they wrote' . ($was ? ': ' . implode(', ', array_keys($was)) : ''), null, $email,
            array_map(static fn($v) => ['from' => '(set)', 'to' => ''], $was));
        return ['ok' => true];
    }

    /**
     * Member accounts to link a profile to (by setting the profile's email to the account's):
     * active accounts whose name or email contains $q, or, with $sameName, whose name is $q
     * (ignoring case and spacing). Accounts already linked to another profile are left out.
     * @return list<array{id:int, name:string, email:string}>
     */
    public static function findAccounts(PDO $pdo, string $q, bool $sameName = false): array
    {
        $q = trim((string) preg_replace('/\s+/u', ' ', $q));
        if (mb_strlen($q) < 2) return [];
        $taken = [];
        try { $taken = array_fill_keys(array_map('strval', $pdo->query("SELECT LOWER(email) FROM team WHERE email <> ''")->fetchAll(PDO::FETCH_COLUMN) ?: []), true); } catch (Throwable $e) {}
        if ($sameName) {
            $st = $pdo->prepare("SELECT id, name, email FROM lms_users WHERE status = 'active' AND LOWER(TRIM(name)) = ? ORDER BY id LIMIT 12");
            $st->execute([mb_strtolower($q)]);
        } else {
            $like = '%' . mb_strtolower(str_replace(['%', '_'], '', $q)) . '%';
            $st = $pdo->prepare("SELECT id, name, email FROM lms_users WHERE status = 'active' AND (LOWER(name) LIKE ? OR LOWER(email) LIKE ?) ORDER BY name LIMIT 20");
            $st->execute([$like, $like]);
        }
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            if ((string) $r['email'] === '' || isset($taken[strtolower((string) $r['email'])])) continue;
            $out[] = ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'email' => (string) $r['email']];
        }
        return array_slice($out, 0, 12);
    }

    /**
     * Give a profile a photo, or replace it, without the whole form: for the faceless
     * people on the People page. Same rules as the form's photo (photoOk: a Studio upload
     * or https), never your own profile, audited old → new.
     */
    public static function setPhoto(PDO $pdo, int $id, string $url, string $actor): array
    {
        $row = self::row($pdo, $id);
        if (!$row) return ['ok' => false, 'code' => 'not_found', 'error' => 'That profile no longer exists.'];
        if (self::own($row, [], $actor)) return ['ok' => false, 'code' => 'own_record', 'error' => 'Change your own photo from your portal.'];
        $url = trim($url);
        if ($url === '' || !self::photoOk($url)) return ['ok' => false, 'code' => 'invalid', 'error' => 'Upload a photo first.'];
        $pdo->prepare('UPDATE team SET photo_url = ? WHERE id = ?')->execute([$url, $id]);
        if (class_exists('AdminAudit')) {
            try { AdminAudit::log('people', 'profile_photo', 'team:' . $id, ((string) ($row['photo_url'] ?? '') === '' ? 'Added a photo to ' : 'Changed the photo of ') . $row['name'], null, $actor, AdminAudit::changes(['photo_url' => (string) ($row['photo_url'] ?? '')], ['photo_url' => $url])); } catch (Throwable $e) {}
        }
        if (class_exists('Events')) Events::emit('people.updated', ['at' => gmdate('c')]);
        return ['ok' => true, 'url' => $url];
    }

    /**
     * The linked member's card photo, when the profile itself has none: the reason a
     * linked account still shows initials on the People page. Null when there is none.
     */
    public static function cardPhotoFor(PDO $pdo, array $row): ?string
    {
        if (trim((string) ($row['photo_url'] ?? '')) !== '' || !class_exists('CardPhoto') || !class_exists('PersonRecord')) return null;
        $email = trim((string) ($row['email'] ?? ''));
        if ($email === '' || ($uid = PersonRecord::accountId($pdo, $email)) <= 0) return null;
        $ph = trim((string) (CardPhoto::of($uid)['photo'] ?? ''));
        return $ph !== '' && self::photoOk($ph) ? $ph : null;
    }

    /** Put the linked member's card photo on their profile: read on the server, saved through setPhoto. */
    public static function useCardPhoto(PDO $pdo, int $id, string $actor): array
    {
        $row = self::row($pdo, $id);
        if (!$row) return ['ok' => false, 'code' => 'not_found', 'error' => 'That profile no longer exists.'];
        if (self::own($row, [], $actor)) return ['ok' => false, 'code' => 'own_record', 'error' => 'Change your own photo from your portal.'];
        $ph = self::cardPhotoFor($pdo, $row);
        if ($ph === null) return ['ok' => false, 'code' => 'invalid', 'error' => 'Their linked account has no card photo to use.'];
        return self::setPhoto($pdo, $id, $ph, $actor);
    }
}
