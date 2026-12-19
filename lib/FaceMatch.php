<?php
declare(strict_types=1);

/**
 * lib/FaceMatch.php — recognising members in group photos, for those who say yes (ADR 0028).
 *
 * Like the people grouping in a photo library: a project's group photo is read, each face
 * is compared with the members who opted in, and a likely match is SUGGESTED ("Is this
 * Ada?"). Nothing is tagged until a person confirms it, and whoever is tagged can say
 * "Not me".
 *
 * Where the work happens. Faces are found and measured in the browser of whoever adds the
 * photo (portal/projects.js, with the open-source face-api models served from this
 * site): no photo and no face goes to any outside service. The browser sends, per face, a
 * box and a 128-number "descriptor". This class compares descriptors; it never sees a face.
 *
 * The rules, because a face template is biometric data (Nigeria Data Protection Act 2023,
 * s. 30: sensitive personal data, processed on explicit consent):
 *   - only members who turned it on are ever suggested. Turning it on records the words
 *     they agreed to and when (CONSENT); turning it off deletes their templates at once,
 *     and every suggestion of them nobody has confirmed;
 *   - nobody under 18 can turn it on, and nobody under 18 is ever suggested, even if their
 *     age became known after they did;
 *   - the descriptors of faces in a group photo are used for the comparison and thrown
 *     away: only a member's own enrolled templates are kept, and never leave the server
 *     (no API returns them);
 *   - a suggestion needs a close match (THRESHOLD) clearly closer than the next person
 *     (MARGIN), and one person is matched at most once in a photo;
 *   - a person who said "Not me" for a face is never suggested for that face again.
 *
 * An admin may also turn it on for a member, from the Studio's Team directory (enrolFor),
 * with photos of them measured in the admin's browser: it takes effect at once. The admin
 * says how the member agreed (basis, kept with the template and in the audit trail); the
 * member is told and can turn it off in the portal at any time. Never for anyone under
 * 18, never by an admin for themselves, and the photos themselves are not kept.
 */
final class FaceMatch
{
    public const DIM = 128;
    /** Euclidean distance under which two face-api descriptors are likely the same person (the
        library's usual cut-off is 0.6; this is stricter, so fewer wrong suggestions). */
    public const THRESHOLD = 0.5;
    /** The best match must beat the next-best PERSON by at least this, or nobody is suggested. */
    public const MARGIN = 0.05;
    public const MAX_TEMPLATES = 5;
    public const MAX_FACES = 60;
    /** What an admin must write about how the member agreed, at least. */
    public const BASIS_MIN = 5;
    public const MODEL = 'face-api/ssd-mobilenet-v1+recognition';
    public const CONSENT = 'I agree that Afrovanguard may keep a mathematical template of my face, made from photos I choose, '
        . 'and compare it with faces in group photos added to Afrovanguard projects, so that people adding photos are shown '
        . 'a suggestion that it is me. Nothing is tagged until a person confirms it. I can turn this off at any time, which '
        . 'deletes my template.';

    /* ══ Opting in and out ═══════════════════════════════════════════════════ */

    public static function enrolled(PDO $pdo, int $uid): bool
    {
        WorkProjects::ensure();
        $st = $pdo->prepare('SELECT COUNT(*) FROM face_enrolments WHERE user_id = ?');
        $st->execute([$uid]);
        return (int) $st->fetchColumn() > 0;
    }

    /** Is this account a child's, by every record we hold (PersonRecord::minorFor)? */
    public static function minor(PDO $pdo, int $uid, string $today): bool
    {
        $u = WorkProjects::member($pdo, $uid);
        if (!$u) return true;   // not an active member: treated as unable to consent
        try {
            $b = $pdo->prepare("SELECT birthday FROM team WHERE LOWER(email) = ? LIMIT 1");
            $b->execute([strtolower((string) $u['email'])]);
            $bd = (string) ($b->fetchColumn() ?: '');
        } catch (Throwable $e) { $bd = ''; }   // no People table yet: the account's own record still counts
        return class_exists('PersonRecord') && PersonRecord::minorFor($pdo, ['email' => (string) $u['email'], 'birthday' => $bd], $uid, $today);
    }

    /**
     * Turn it on with 1–5 templates made in their own browser from photos of them.
     * $agreed must be true: the consent words were shown and ticked.
     */
    public static function enrol(PDO $pdo, int $uid, array $descriptors, bool $agreed, string $today): array
    {
        WorkProjects::ensure();
        if (!$agreed) return ['ok' => false, 'code' => 'no_consent', 'error' => 'Tick the box to say you agree, or leave it off.'];
        if (self::minor($pdo, $uid, $today)) return ['ok' => false, 'code' => 'minor', 'error' => 'Face recognition is for members aged 18 and over.'];
        $descriptors = array_values($descriptors);
        if (!$descriptors || count($descriptors) > self::MAX_TEMPLATES) return ['ok' => false, 'code' => 'invalid', 'error' => 'Use one to ' . self::MAX_TEMPLATES . ' photos, each showing one face: yours.'];
        foreach ($descriptors as $d) if (!self::valid($d)) return ['ok' => false, 'code' => 'invalid', 'error' => 'A face could not be read from one of the photos. Try a clearer one.'];
        $pdo->prepare('DELETE FROM face_enrolments WHERE user_id = ?')->execute([$uid]);
        self::store($pdo, $uid, $descriptors, '', '');
        WorkProjects::audit('face_enrol', 0, 'Turned on face recognition in group photos (' . count($descriptors) . ' template' . (count($descriptors) > 1 ? 's' : '') . ')', $uid);
        return ['ok' => true, 'templates' => count($descriptors)];
    }

    /**
     * An admin turns it on for a member, with 1–5 templates made in the admin's browser from
     * photos of the member. Takes effect at once. $basis: how the member agreed ("Said yes
     * at the March meeting"), kept with the templates. Replaces templates earlier admins
     * added; the member's own stay.
     */
    public static function enrolFor(PDO $pdo, int $uid, array $descriptors, string $actor, string $basis, string $today): array
    {
        WorkProjects::ensure();
        $u = WorkProjects::member($pdo, $uid);
        if (!$u) return ['ok' => false, 'code' => 'no_account', 'error' => 'This person has no active member account with that email, so there is nobody to recognise yet.'];
        if (self::own($u, $actor)) return ['ok' => false, 'code' => 'own_record', 'error' => 'Turn on recognition for yourself from your portal, not here.'];
        if (self::minor($pdo, $uid, $today)) return ['ok' => false, 'code' => 'minor', 'error' => 'Face recognition is for members aged 18 and over.'];
        $basis = WorkProjects::clean($basis);
        if (mb_strlen($basis) < self::BASIS_MIN || mb_strlen($basis) > 300) return ['ok' => false, 'code' => 'invalid', 'error' => 'Say how the member agreed, in a few words (e.g. "Said yes at the March meeting").'];
        $descriptors = array_values($descriptors);
        if (!$descriptors || count($descriptors) > self::MAX_TEMPLATES) return ['ok' => false, 'code' => 'invalid', 'error' => 'Use one to ' . self::MAX_TEMPLATES . ' photos, each showing only this member.'];
        foreach ($descriptors as $d) if (!self::valid($d)) return ['ok' => false, 'code' => 'invalid', 'error' => 'A face could not be read from one of the photos. Try a clearer one.'];
        $pdo->prepare("DELETE FROM face_enrolments WHERE user_id = ? AND added_by <> ''")->execute([$uid]);
        self::store($pdo, $uid, $descriptors, mb_substr(strtolower(trim($actor)), 0, 190), $basis);
        if (class_exists('AdminAudit')) {
            try { AdminAudit::log('people', 'face_enrol_admin', 'user:' . $uid, 'Turned on face recognition for ' . $u['name'] . ' with ' . count($descriptors) . ' photo' . (count($descriptors) > 1 ? 's' : '') . '. How they agreed: ' . $basis, null, $actor); } catch (Throwable $e) {}
        }
        if (class_exists('Notifications')) {
            try {
                Notifications::push($uid, 'face_enrol', 'Recognition in group photos is on for you',
                    'An admin added photos of you, so people adding project photos may be shown a suggestion that a face is you. Nothing is tagged until somebody confirms it. To turn it off and delete your template, open Projects.',
                    '/portal/#projects', 'face_enrol_' . $uid . '_' . gmdate('YmdHi'));
            } catch (Throwable $e) {}
        }
        return ['ok' => true, 'templates' => count($descriptors)];
    }

    /**
     * Before an admin saves photos of a member: does each face look like them? For each
     * descriptor, the closest of the member's own templates ('own', or null when they have
     * none) and the closest OTHER enrolled adult when nearer than the threshold ('other':
     * name and distance, never a template). 'verdict': 'match', 'unlike', 'other' or 'unknown'.
     */
    public static function checkFor(PDO $pdo, int $uid, array $descriptors, string $today): array
    {
        WorkProjects::ensure();
        $tpl = [];
        foreach ($pdo->query('SELECT user_id, descriptor FROM face_enrolments')->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $d = json_decode((string) $r['descriptor'], true);
            if (self::valid($d)) $tpl[(int) $r['user_id']][] = $d;
        }
        $out = [];
        foreach (array_values($descriptors) as $d) {
            if (!self::valid($d)) { $out[] = ['verdict' => 'unknown', 'own' => null, 'other' => null]; continue; }
            $min = static function (array $ts) use ($d): float { $m = INF; foreach ($ts as $t) $m = min($m, self::distance($d, $t)); return $m; };
            $own = isset($tpl[$uid]) ? $min($tpl[$uid]) : null;
            $other = null;
            foreach ($tpl as $pu => $ts) {
                if ($pu === $uid) continue;
                $m = $min($ts);
                if ($m < self::THRESHOLD && ($other === null || $m < $other['distance']) && !self::minor($pdo, $pu, $today)) $other = ['id' => $pu, 'name' => self::nameOf($pdo, $pu), 'distance' => round($m, 3)];
            }
            $verdict = $other !== null && ($own === null || $other['distance'] < $own) ? 'other'
                : ($own === null ? 'unknown' : ($own < self::THRESHOLD ? 'match' : 'unlike'));
            $out[] = ['verdict' => $verdict, 'own' => $own === null ? null : round($own, 3), 'other' => $other];
        }
        return $out;
    }

    /** An admin turns it off for a member: every template and unconfirmed suggestion goes. */
    public static function removeFor(PDO $pdo, int $uid, string $actor): array
    {
        $u = WorkProjects::member($pdo, $uid);
        if (!$u) return ['ok' => false, 'code' => 'no_account', 'error' => 'There is no member account to change.'];
        if (self::own($u, $actor)) return ['ok' => false, 'code' => 'own_record', 'error' => 'Turn yours off from your portal, not here.'];
        $had = self::enrolled($pdo, $uid);
        self::withdraw($pdo, $uid);
        if ($had && class_exists('AdminAudit')) {
            try { AdminAudit::log('people', 'face_remove_admin', 'user:' . $uid, 'Turned off face recognition for ' . $u['name'] . '; their templates are deleted', null, $actor); } catch (Throwable $e) {}
        }
        return ['ok' => true];
    }

    /** Where a member stands, without a template: on, how many, who added them, when, and why. */
    public static function statusFor(PDO $pdo, int $uid): array
    {
        WorkProjects::ensure();
        $st = $pdo->prepare('SELECT added_by, basis, consented_at FROM face_enrolments WHERE user_id = ? ORDER BY id DESC');
        $st->execute([$uid]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $admin = array_values(array_filter($rows, static fn($r) => $r['added_by'] !== ''));
        return ['on' => (bool) $rows, 'templates' => count($rows), 'own' => count($rows) - count($admin),
            'added_by' => (string) ($admin[0]['added_by'] ?? ''), 'basis' => (string) ($admin[0]['basis'] ?? ''),
            'since' => substr((string) ($rows ? $rows[count($rows) - 1]['consented_at'] : ''), 0, 10)];
    }

    /** Lower-cased emails of members with recognition on, for the Studio list. */
    public static function enrolledEmails(PDO $pdo): array
    {
        WorkProjects::ensure();
        $rows = $pdo->query('SELECT DISTINCT LOWER(u.email) FROM face_enrolments f JOIN lms_users u ON u.id = f.user_id')->fetchAll(PDO::FETCH_COLUMN) ?: [];
        return array_fill_keys(array_map('strval', $rows), true);
    }

    private static function own(array $u, string $actor): bool
    {
        return strtolower(trim($actor)) !== '' && strtolower(trim($actor)) === strtolower(trim((string) $u['email']));
    }

    private static function store(PDO $pdo, int $uid, array $descriptors, string $by, string $basis): void
    {
        $ins = $pdo->prepare('INSERT INTO face_enrolments (user_id, descriptor, model, consent_text, consented_at, added_by, basis) VALUES (?,?,?,?,?,?,?)');
        $now = gmdate('Y-m-d H:i:s');
        foreach ($descriptors as $d) $ins->execute([$uid, json_encode(array_map(static fn($x) => round((float) $x, 6), $d)), self::MODEL, self::CONSENT, $now, $by, $basis]);
    }

    /** Turn it off: templates deleted, and every suggestion of them nobody confirmed. */
    public static function withdraw(PDO $pdo, int $uid): array
    {
        WorkProjects::ensure();
        $st = $pdo->prepare('DELETE FROM face_enrolments WHERE user_id = ?');
        $st->execute([$uid]);
        $pdo->prepare("UPDATE work_photo_faces SET status = 'unknown', person_id = 0, distance = '' WHERE person_id = ? AND status = 'suggested'")->execute([$uid]);
        if ($st->rowCount() > 0) WorkProjects::audit('face_withdraw', 0, 'Turned off face recognition; their templates are deleted', $uid);
        return ['ok' => true];
    }

    /** 128 finite numbers, each within [-1, 1]: what face-api's recognition model gives. */
    public static function valid($d): bool
    {
        if (!is_array($d) || count($d) !== self::DIM || !array_is_list($d)) return false;
        foreach ($d as $x) if (!is_int($x) && !is_float($x) || !is_finite((float) $x) || abs((float) $x) > 1.0) return false;
        return true;
    }

    public static function distance(array $a, array $b): float
    {
        $s = 0.0;
        for ($i = 0; $i < self::DIM; $i++) { $d = (float) $a[$i] - (float) $b[$i]; $s += $d * $d; }
        return sqrt($s);
    }

    /* ══ Reading a group photo ═══════════════════════════════════════════════ */

    /**
     * The faces found in one photo, from the browser of somebody involved in its project.
     * $faces: list of ['box' => [x, y, w, h] as fractions of the photo, 'descriptor' => 128 numbers].
     * Earlier faces of this photo that nobody confirmed are replaced; confirmed ones stay.
     */
    public static function analyse(PDO $pdo, int $eid, int $uid, array $faces, string $today): array
    {
        $e = WorkProjects::evidence($pdo, $eid);
        if (!$e || $e['kind'] !== 'photo') return ['ok' => false, 'code' => 'not_found', 'error' => 'That photo no longer exists.'];
        if (WorkProjects::role($pdo, (int) $e['project_id'], $uid) === '') return ['ok' => false, 'code' => 'not_involved', 'error' => 'Only people involved in this project can read its photos.'];
        if (count($faces) > self::MAX_FACES) return ['ok' => false, 'code' => 'invalid', 'error' => 'That is more faces than one photo is read for (' . self::MAX_FACES . ').'];
        $clean = [];
        foreach (array_values($faces) as $f) {
            $box = self::box($f['box'] ?? null);
            if ($box === null || !self::valid($f['descriptor'] ?? null)) return ['ok' => false, 'code' => 'invalid', 'error' => 'The faces in that photo could not be read. Try again.'];
            $clean[] = ['box' => $box, 'd' => $f['descriptor']];
        }
        /* Confirmed faces stay, and who they are is not suggested again in this photo. */
        $kept = $pdo->prepare("SELECT person_id FROM work_photo_faces WHERE evidence_id = ? AND status = 'confirmed'");
        $kept->execute([$eid]);
        $taken = array_map('intval', $kept->fetchAll(PDO::FETCH_COLUMN) ?: []);
        $refused = self::refusedByBox($pdo, $eid);
        $pdo->prepare("DELETE FROM work_photo_faces WHERE evidence_id = ? AND status <> 'confirmed'")->execute([$eid]);
        $matches = self::match($pdo, array_column($clean, 'd'), $today, $taken, array_map(static fn($c) => $refused[self::boxKey($c['box'])] ?? [], $clean));
        $ins = $pdo->prepare('INSERT INTO work_photo_faces (evidence_id, box, person_id, distance, status, refused_ids, created_at) VALUES (?,?,?,?,?,?,?)');
        $now = gmdate('Y-m-d H:i:s');
        $suggested = 0;
        foreach ($clean as $i => $c) {
            if (self::overlapsConfirmed($pdo, $eid, $c['box'])) continue;   // a face already confirmed is not read twice
            $m = $matches[$i] ?? null;
            $ins->execute([$eid, json_encode($c['box']), $m ? $m['uid'] : 0, $m ? number_format($m['distance'], 4, '.', '') : '',
                $m ? 'suggested' : 'unknown', implode(',', $refused[self::boxKey($c['box'])] ?? []), $now]);
            if ($m) $suggested++;
        }
        $pdo->prepare('UPDATE work_project_evidence SET analysed_at = ? WHERE id = ?')->execute([$now, $eid]);
        /* The descriptors of the faces in the photo are not stored: they end with this call. */
        return ['ok' => true, 'faces' => count($clean), 'suggested' => $suggested];
    }

    /**
     * For each face, the enrolled adult it most likely is, or null. One person at most once
     * per photo (closest pair first); $exclude are already in the photo; $refused[i] are the
     * people who said "Not me" to face i.
     * @return array<int, array{uid:int, distance:float}|null>
     */
    public static function match(PDO $pdo, array $descriptors, string $today, array $exclude = [], array $refused = []): array
    {
        WorkProjects::ensure();
        $people = [];
        foreach ($pdo->query('SELECT user_id, descriptor FROM face_enrolments')->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $d = json_decode((string) $r['descriptor'], true);
            if (self::valid($d)) $people[(int) $r['user_id']][] = $d;
        }
        foreach (array_keys($people) as $pu) {
            /* Checked now, not only at enrolment: an age learned later still counts. */
            if (in_array($pu, $exclude, true) || self::minor($pdo, $pu, $today)) unset($people[$pu]);
        }
        $pairs = [];
        foreach ($descriptors as $i => $d) {
            $best = []; // uid => closest distance
            foreach ($people as $pu => $tpls) {
                if (in_array($pu, $refused[$i] ?? [], true)) continue;
                $min = INF;
                foreach ($tpls as $t) $min = min($min, self::distance($d, $t));
                $best[$pu] = $min;
            }
            asort($best);
            $ids = array_keys($best);
            if (!$ids) continue;
            $d1 = $best[$ids[0]];
            $d2 = isset($ids[1]) ? $best[$ids[1]] : INF;
            if ($d1 < self::THRESHOLD && $d2 - $d1 >= self::MARGIN) $pairs[] = [$i, $ids[0], $d1];
        }
        usort($pairs, static fn($a, $b) => $a[2] <=> $b[2]);
        $out = array_fill_keys(array_keys($descriptors), null);
        $used = [];
        foreach ($pairs as [$i, $pu, $dist]) {
            if (isset($used[$pu])) continue;
            $used[$pu] = true;
            $out[$i] = ['uid' => $pu, 'distance' => $dist];
        }
        return $out;
    }

    /* ══ Deciding ════════════════════════════════════════════════════════════ */

    /**
     * Confirm who a face is: the suggestion, or ($person > 0) somebody chosen by hand.
     * Whoever added the photo, or a lead. The person becomes involved in the project and is told.
     */
    public static function confirm(PDO $pdo, int $faceId, int $actor, int $person, string $today): array
    {
        [$f, $e, $err] = self::decidable($pdo, $faceId, $actor);
        if ($err) return $err;
        $who = $person > 0 ? $person : (int) $f['person_id'];
        if ($who <= 0) return ['ok' => false, 'code' => 'invalid', 'error' => 'Choose who this is.'];
        if (!WorkProjects::member($pdo, $who)) return ['ok' => false, 'code' => 'invalid', 'error' => 'That person is not an active member.'];
        if (in_array($who, self::ids((string) $f['refused_ids']), true)) return ['ok' => false, 'code' => 'refused', 'error' => 'That person said this face is not them.'];
        /* Children are not tagged in photos, by face or by hand. */
        if (self::minor($pdo, $who, $today)) return ['ok' => false, 'code' => 'minor', 'error' => 'Members under 18 are not tagged in photos.'];
        $dup = $pdo->prepare("SELECT COUNT(*) FROM work_photo_faces WHERE evidence_id = ? AND person_id = ? AND status = 'confirmed' AND id <> ?");
        $dup->execute([(int) $e['id'], $who, $faceId]);
        if ((int) $dup->fetchColumn() > 0) return ['ok' => false, 'code' => 'invalid', 'error' => 'That person is already tagged in this photo.'];
        $pdo->prepare("UPDATE work_photo_faces SET person_id = ?, status = 'confirmed', decided_by = ? WHERE id = ?")->execute([$who, $actor, $faceId]);
        $pid = (int) $e['project_id'];
        $p = WorkProjects::get($pdo, $pid);
        WorkProjects::tag($pdo, $pid, $actor, $who, 'member', 'photo');
        WorkProjects::audit('face_confirm', $pid, 'Tagged ' . self::nameOf($pdo, $who) . ' in a photo' . ($person > 0 && $person !== (int) $f['person_id'] ? ' (by hand)' : ' (suggested match)'), $actor);
        if ($who !== $actor && class_exists('Notifications')) {
            try {
                Notifications::push($who, 'project_photo', 'You were tagged in a photo: ' . (string) ($p['title'] ?? 'a project'),
                    'Not you? Open the project and choose "Not me" on the photo.', '/portal/#projects', 'project_photo_' . $faceId . '_' . $who);
            } catch (Throwable $ex) {}
        }
        return ['ok' => true];
    }

    /** Whoever may confirm says the suggestion is wrong: the face goes back to unknown. */
    public static function reject(PDO $pdo, int $faceId, int $actor): array
    {
        [$f, $e, $err] = self::decidable($pdo, $faceId, $actor);
        if ($err) return $err;
        if ($f['status'] !== 'suggested') return ['ok' => true, 'unchanged' => true];
        $pdo->prepare("UPDATE work_photo_faces SET status = 'unknown', person_id = 0, distance = '', refused_ids = ?, decided_by = ? WHERE id = ?")
            ->execute([implode(',', array_unique([...self::ids((string) $f['refused_ids']), (int) $f['person_id']])), $actor, $faceId]);
        return ['ok' => true];
    }

    /** The person tagged or suggested says it is not them. They are never suggested for it again. */
    public static function notMe(PDO $pdo, int $faceId, int $uid): array
    {
        $f = self::face($pdo, $faceId);
        if (!$f || (int) $f['person_id'] !== $uid || $uid <= 0) return ['ok' => false, 'code' => 'not_yours', 'error' => 'Only the person tagged can say it is not them.'];
        $pdo->prepare("UPDATE work_photo_faces SET status = 'unknown', person_id = 0, distance = '', refused_ids = ?, decided_by = ? WHERE id = ?")
            ->execute([implode(',', array_unique([...self::ids((string) $f['refused_ids']), $uid])), $uid, $faceId]);
        $e = WorkProjects::evidence($pdo, (int) $f['evidence_id']);
        WorkProjects::audit('face_not_me', (int) ($e['project_id'] ?? 0), 'Said a face in a photo is not them', $uid);
        return ['ok' => true];
    }

    /* ══ Inside ══════════════════════════════════════════════════════════════ */

    public static function faces(PDO $pdo, int $eid): array
    {
        WorkProjects::ensure();
        $st = $pdo->prepare('SELECT * FROM work_photo_faces WHERE evidence_id = ? ORDER BY id');
        $st->execute([$eid]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public static function face(PDO $pdo, int $id): ?array
    {
        WorkProjects::ensure();
        $st = $pdo->prepare('SELECT * FROM work_photo_faces WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public static function nameOf(PDO $pdo, int $uid): string
    {
        if ($uid <= 0) return '';
        $st = $pdo->prepare('SELECT name FROM lms_users WHERE id = ?');
        $st->execute([$uid]);
        return (string) ($st->fetchColumn() ?: 'A member');
    }

    /** [face, evidence, refusal]: a face only whoever added its photo, or a lead, may decide. */
    private static function decidable(PDO $pdo, int $faceId, int $actor): array
    {
        $f = self::face($pdo, $faceId);
        $e = $f ? WorkProjects::evidence($pdo, (int) $f['evidence_id']) : null;
        if (!$f || !$e) return [null, null, ['ok' => false, 'code' => 'not_found', 'error' => 'That face is no longer in the photo.']];
        if ((int) $e['uploaded_by'] !== $actor && WorkProjects::role($pdo, (int) $e['project_id'], $actor) !== 'lead') {
            return [null, null, ['ok' => false, 'code' => 'not_lead', 'error' => 'Whoever added the photo, or a lead, decides who is in it.']];
        }
        return [$f, $e, null];
    }

    /** A box as four fractions of the photo, each within it, or null. */
    private static function box($b): ?array
    {
        if (!is_array($b) || count($b) !== 4 || !array_is_list($b)) return null;
        $b = array_map(static fn($x) => is_numeric($x) ? round((float) $x, 4) : -1.0, $b);
        [$x, $y, $w, $h] = $b;
        if ($x < 0 || $y < 0 || $w <= 0 || $h <= 0 || $x + $w > 1.0001 || $y + $h > 1.0001) return null;
        return $b;
    }

    /** Boxes are re-measured on each read; a coarse key lets "Not me" follow the same face. */
    private static function boxKey(array $b): string
    {
        return implode(':', array_map(static fn($v) => (string) round($v * 20), [$b[0] + $b[2] / 2, $b[1] + $b[3] / 2]));
    }

    private static function refusedByBox(PDO $pdo, int $eid): array
    {
        $out = [];
        foreach (self::faces($pdo, $eid) as $f) {
            $b = json_decode((string) $f['box'], true);
            $ids = self::ids((string) $f['refused_ids']);
            if (is_array($b) && count($b) === 4 && $ids) $out[self::boxKey($b)] = $ids;
        }
        return $out;
    }

    private static function overlapsConfirmed(PDO $pdo, int $eid, array $box): bool
    {
        foreach (self::faces($pdo, $eid) as $f) {
            if ($f['status'] !== 'confirmed') continue;
            $b = json_decode((string) $f['box'], true);
            if (is_array($b) && count($b) === 4 && self::boxKey($b) === self::boxKey($box)) return true;
        }
        return false;
    }

    private static function ids(string $csv): array
    {
        return array_values(array_filter(array_map('intval', explode(',', $csv)), static fn($v) => $v > 0));
    }
}
