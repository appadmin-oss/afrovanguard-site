<?php
/**
 * lib/ProfileGallery.php — the pictures a member adds to their own People profile (ADR 0029).
 *
 * Their own row only: the team row is found from the signed-in email, never from the
 * request. A picture is a JPEG, PNG or WebP of up to 8 MB, read from its bytes, stored
 * through Storage (Cloudinary or local) like project evidence. A profile holds at most
 * MAX pictures. Adding and removing are audited under the member's own name.
 *
 * The Studio removes a picture with removeAsStaff (People or management, never on the
 * admin's own profile, a written reason, audited): the way an unsuitable picture comes down.
 */
declare(strict_types=1);

final class ProfileGallery
{
    public const MAX = 12;
    public const PHOTO_MAX = 8 * 1024 * 1024;
    public const PHOTO_MIME = ['image/jpeg', 'image/png', 'image/webp'];
    public const CAPTION_MAX = 200;
    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) return;
        self::$ready = true;
        require_once AV_ROOT . '/lib/Migrations.php';   // not in the bootstrap: tools/migrate.php's
        Migrations::runSql(Database::pdo(), AV_ROOT . '/db/migrations/0019_member_profile_extras.main.sql');
    }

    /** @return list<array{id:int, url:string, caption:string}> newest first */
    public static function forTeam(PDO $pdo, int $teamId): array
    {
        self::ensure();
        $st = $pdo->prepare('SELECT id, url, caption FROM team_pictures WHERE team_id = ? ORDER BY id DESC LIMIT ' . self::MAX);
        $st->execute([$teamId]);
        return array_map(static fn($r) => ['id' => (int) $r['id'], 'url' => (string) $r['url'], 'caption' => (string) $r['caption']],
            $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /** Add a picture to one's own profile. $file is one entry of $_FILES; $put stores it (tests pass a stub). */
    public static function addOwn(PDO $pdo, string $email, ?array $file, string $caption, ?callable $put = null): array
    {
        $row = self::ownRow($pdo, $email);
        if (!$row) return self::no('not_found', 'You are not in the team directory yet. It fills in overnight — try tomorrow.');
        $caption = trim((string) preg_replace('/\s+/', ' ', strip_tags($caption)));
        if (mb_strlen($caption) > self::CAPTION_MAX) return self::no('invalid', 'Keep the caption under ' . self::CAPTION_MAX . ' characters.');
        if (preg_match('~https?://|www\.~i', $caption)) return self::no('invalid', 'Put links in your links, not in a caption.');
        if (count(self::forTeam($pdo, (int) $row['id'])) >= self::MAX) return self::no('full', 'Your profile has ' . self::MAX . ' pictures, the most it holds. Remove one first.');
        if (!$file || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_file((string) ($file['tmp_name'] ?? ''))) return self::no('invalid', 'Choose a picture to upload.');
        $tmp = (string) $file['tmp_name'];
        if (!in_array(Storage::mime($tmp), self::PHOTO_MIME, true) || (int) filesize($tmp) > self::PHOTO_MAX) return self::no('invalid', 'A picture must be a JPEG, PNG or WebP of up to 8 MB.');
        try {
            $stored = $put ? $put($tmp, (string) ($file['name'] ?? 'picture')) : Storage::put($tmp, (string) ($file['name'] ?? 'picture'), 'image', 'people');
        } catch (Throwable $e) { error_log('[gallery] upload: ' . $e->getMessage()); return self::no('upload', 'The picture could not be stored. Try again.'); }
        $url = (string) ($stored['url'] ?? '');
        if ($url === '') return self::no('upload', 'The picture could not be stored. Try again.');
        $pdo->prepare('INSERT INTO team_pictures (team_id, url, caption, added_by, created_at) VALUES (?,?,?,?,?)')
            ->execute([(int) $row['id'], $url, $caption, strtolower(trim($email)), gmdate('Y-m-d H:i:s')]);
        $id = (int) $pdo->lastInsertId();
        self::changed();
        AdminAudit::log('people', 'picture_add', 'team:' . $row['id'], 'Added a picture to their own profile' . ($caption !== '' ? ': ' . $caption : ''), null, strtolower(trim($email)));
        return ['ok' => true, 'id' => $id, 'url' => $url];
    }

    /** Remove a picture from one's own profile; a picture on anybody else's is refused as not found. */
    public static function removeOwn(PDO $pdo, string $email, int $id): array
    {
        $row = self::ownRow($pdo, $email);
        if (!$row) return self::no('not_found', 'You are not in the team directory.');
        $pic = self::get($pdo, $id);
        if (!$pic || (int) $pic['team_id'] !== (int) $row['id']) return self::no('not_found', 'That picture is not on your profile.');
        $pdo->prepare('DELETE FROM team_pictures WHERE id = ?')->execute([$id]);
        self::changed();
        AdminAudit::log('people', 'picture_remove', 'team:' . $row['id'], 'Removed a picture from their own profile (' . $pic['url'] . ')', null, strtolower(trim($email)));
        return ['ok' => true];
    }

    /** The Studio takes a picture down, with a reason. Never from the admin's own profile. */
    public static function removeAsStaff(PDO $pdo, int $id, string $reason, string $actor): array
    {
        $pic = self::get($pdo, $id);
        if (!$pic) return self::no('not_found', 'That picture no longer exists.');
        $t = $pdo->prepare('SELECT id, name, email FROM team WHERE id = ?');
        $t->execute([(int) $pic['team_id']]);
        $team = $t->fetch(PDO::FETCH_ASSOC) ?: ['id' => 0, 'name' => '', 'email' => ''];
        if ($actor !== '' && strtolower(trim((string) $team['email'])) === strtolower(trim($actor)) && !AdminRoles::alone($actor, 'people', 'Removed a picture from their own profile as staff', 'team_picture:' . $id)) return self::no('own_record', 'Remove pictures from your own profile in your portal.');
        $reason = trim($reason);
        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 300) return self::no('invalid', 'Say why it is coming down (5 to 300 characters). The member is told.');
        $pdo->prepare('DELETE FROM team_pictures WHERE id = ?')->execute([$id]);
        self::changed();
        AdminAudit::log('people', 'picture_remove_staff', 'team:' . $team['id'], 'Took down a picture on ' . $team['name'] . '\'s profile: ' . $reason, null, $actor);
        if (class_exists('Notifications') && class_exists('PersonRecord') && ($uid = PersonRecord::accountId($pdo, (string) $team['email'])) > 0) {
            try { Notifications::push($uid, 'profile_picture', 'A picture came off your profile', 'The Studio took down a picture on your People profile. The reason given: ' . $reason, '/portal/#pplCard'); } catch (Throwable $e) {}
        }
        return ['ok' => true];
    }

    public static function get(PDO $pdo, int $id): ?array
    {
        self::ensure();
        $st = $pdo->prepare('SELECT * FROM team_pictures WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Clears a profile's pictures (privacy erasure, "Remove my profile"). */
    public static function clearTeam(PDO $pdo, int $teamId): int
    {
        self::ensure();
        $st = $pdo->prepare('DELETE FROM team_pictures WHERE team_id = ?');
        $st->execute([$teamId]);
        return $st->rowCount();
    }

    private static function ownRow(PDO $pdo, string $email): ?array
    {
        self::ensure();
        $email = strtolower(trim($email));
        if ($email === '') return null;
        if (function_exists('av_team_ensure')) av_team_ensure($pdo);
        $st = $pdo->prepare('SELECT id, name, email FROM team WHERE LOWER(email) = ? LIMIT 1');
        $st->execute([$email]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private static function changed(): void
    {
        if (function_exists('av_team_changed')) av_team_changed();
        elseif (class_exists('Events')) Events::emit('people.updated', ['at' => gmdate('c')]);
    }

    private static function no(string $code, string $error): array
    {
        return ['ok' => false, 'code' => $code, 'error' => $error];
    }
}
