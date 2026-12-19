<?php
/**
 * lib/StudioToday.php — what is waiting on somebody, for the Studio's Overview.
 *
 * The Overview counted content (entries, courses, members). That answers "how
 * big are we", not "what do I need to do". This is the other question: every
 * queue in the Studio that is waiting on a person, in one list, each with the
 * screen that resolves it — the way NGG's Control Room and every donor system
 * worth the name open on work, not on totals.
 *
 *   · Only what the viewer may act on: an item is shown when the viewer's role
 *     may open the screen it points to (lib/StudioSections.php), so an editor
 *     is never shown money or member requests.
 *   · A queue that could not be counted is SAID, never shown as zero: a silent
 *     "nothing waiting" is the bug that hides an outage.
 *   · Cheap: counts only, each read guarded on its own.
 *   · Not the email set-up: the Overview's own banner already says it, right above.
 */
declare(strict_types=1);

final class StudioToday
{
    /**
     * @return array{items: list<array{key:string,n:int,label:string,sub:string,go:string,tab:string,tone:string}>, errors: list<array{key:string,label:string}>, total:int}
     */
    public static function for(string $role, array $caps = [], string $viewer = ''): array
    {
        require_once __DIR__ . '/StudioSections.php';
        $min = StudioSections::minRoles();
        $rank = AdminRoles::RANK;
        $mine = (int) ($rank[$role] ?? 0);
        $items = []; $errors = [];
        foreach (self::sources() as $s) {
            if ($mine < (int) ($rank[$min[$s['go']] ?? 'superadmin'] ?? 99)) continue;
            if (isset($s['role']) && $mine < (int) ($rank[$s['role']] ?? 99)) continue;
            if (isset($s['cap']) && $role !== 'superadmin' && !in_array($s['cap'], $caps, true)) continue;   // money is a trust, not a role
            try { $n = (int) ($s['count'])(); }
            catch (Throwable $e) {
                error_log('[studio-today] ' . $s['key'] . ': ' . $e->getMessage());
                $errors[] = ['key' => $s['key'], 'label' => $s['label'], 'go' => $s['go'], 'tab' => $s['tab'] ?? ''];
                continue;
            }
            if ($n <= 0) continue;
            $item = ['key' => $s['key'], 'n' => $n, 'label' => $s['label'], 'sub' => $s['sub'], 'go' => $s['go'], 'tab' => $s['tab'] ?? '', 'tone' => $s['tone'] ?? 'act', 'queue' => ''];
            /* An owned queue (lib/QueueOwners.php) also says whose the items are. */
            if (isset(QueueOwners::QUEUES[$s['key']])) {
                try {
                    $b = QueueOwners::board($s['key'], $viewer);
                    $item['queue'] = $s['key'];
                    $item['mine'] = count(array_filter($b, static fn($r) => $r['mine']));
                    $item['unassigned'] = count(array_filter($b, static fn($r) => $r['assignee'] === ''));
                    $item['late'] = count(array_filter($b, static fn($r) => $r['late']));
                } catch (Throwable $e) { error_log('[studio-today] owners ' . $s['key'] . ': ' . $e->getMessage()); }
            }
            $items[] = $item;
        }
        /* What is given to this viewer and late, across the queues they may see, first. */
        if ($viewer !== '') {
            $lateMine = 0;
            foreach ($items as $it) if (($it['queue'] ?? '') !== '') {
                try { $lateMine += count(array_filter(QueueOwners::board($it['queue'], $viewer, 'mine'), static fn($r) => $r['late'])); }
                catch (Throwable $e) { /* counted above or reported */ }
            }
            if ($lateMine > 0) array_unshift($items, ['key' => 'late_mine', 'n' => $lateMine, 'label' => 'Given to you and late', 'sub' => 'Items you own that are past their due date. Deal with them or hand them back.',
                'go' => 'overview', 'tab' => '', 'tone' => 'warn', 'queue' => '']);
        }
        return ['items' => $items, 'errors' => $errors, 'total' => array_sum(array_column(array_filter($items, static fn($i) => $i['key'] !== 'late_mine'), 'n'))];
    }

    /** May this viewer open the queue `$key` (same gates as the list)? */
    public static function canSee(string $role, array $caps, string $key): bool
    {
        require_once __DIR__ . '/StudioSections.php';
        $min = StudioSections::minRoles();
        $rank = AdminRoles::RANK;
        $mine = (int) ($rank[$role] ?? 0);
        foreach (self::sources() as $s) {
            if ($s['key'] !== $key) continue;
            if ($mine < (int) ($rank[$min[$s['go']] ?? 'superadmin'] ?? 99)) return false;
            if (isset($s['role']) && $mine < (int) ($rank[$s['role']] ?? 99)) return false;
            if (isset($s['cap']) && $role !== 'superadmin' && !in_array($s['cap'], $caps, true)) return false;
            return true;
        }
        return false;
    }

    /** Each queue: what it is, where it is worked, and how many wait. */
    private static function sources(): array
    {
        return [
            ['key' => 'partners', 'label' => 'Partnership enquiries', 'sub' => 'Organisations asking to partner. Take one, answer it from the Studio, and close it with a reason.',
             'go' => 'partners', 'count' => static fn() => count(QueueOwners::openItems('partners'))],
            ['key' => 'privacy', 'label' => 'Privacy requests', 'sub' => 'Members asking to correct or erase their data. The law gives a month; aim for two weeks.',
             'go' => 'privacy', 'count' => static fn() => count(QueueOwners::openItems('privacy'))],
            ['key' => 'unapplied', 'label' => 'Money that arrived and was not applied', 'sub' => 'Paystack charges this site could not post, or never heard about. Each is closed with a reason.',
             'go' => 'finance', 'tone' => 'money', 'cap' => 'money', 'count' => static fn() => count(QueueOwners::openItems('unapplied'))],
            ['key' => 'gifts', 'label' => 'Bank transfers to verify', 'sub' => 'Recorded by one admin; another checks the statement and counts it.',
             'go' => 'gifts', 'tone' => 'money', 'cap' => 'money', 'count' => static fn() => BankGifts::pendingCount()],
            ['key' => 'offline', 'label' => 'Offline payments to check', 'sub' => 'Dues and NGV payments by transfer, cash or POS, held until checked.',
             'go' => 'members', 'tab' => 'offline', 'tone' => 'money', 'count' => static function (): int {
                 $c = OfflinePayments::counts(); return (int) ($c['held'] ?? 0) + (int) ($c['checked'] ?? 0); }],
            ['key' => 'approvals', 'label' => 'Requests waiting for a second admin', 'sub' => 'Suspensions and ended dues another admin asked for.',
             'go' => 'members', 'tab' => 'approvals', 'count' => static fn() => Approvals::pendingCount()],
            ['key' => 'requests', 'label' => 'Member requests', 'sub' => 'What members have asked the office to change.',
             'go' => 'members', 'tab' => 'approvals', 'count' => static fn() => MemberRequests::pendingCount()],
            ['key' => 'followups', 'label' => 'Member follow-ups due', 'sub' => 'Somebody needed attention and an admin said they would follow up by today.',
             'go' => 'members', 'tab' => 'dash', 'count' => static fn() => MemberFollowUps::dueCount()],
            ['key' => 'verify', 'label' => 'Members to verify', 'sub' => 'New accounts waiting for somebody to confirm who they are.',
             'go' => 'members', 'tab' => 'verify', 'count' => static fn() => count(MemberVerification::toVerify(500))],
            ['key' => 'review', 'label' => 'Site changes waiting to be published', 'sub' => 'Sent for review by an editor; an admin publishes or sends back.',
             'go' => 'site', 'role' => 'admin', 'count' => static function (): int {
                 return count(array_filter(Cms::overview(), static fn($d) => (string) ($d['state'] ?? '') === 'review')); }],
            ['key' => 'moderation', 'label' => 'Posts and comments to moderate', 'sub' => 'What members and readers wrote, waiting to go public.',
             'go' => 'moderation', 'count' => static function (): int {
                 $n = (new DiaryRepository())->moderationCount();
                 try { $n += count((new DiaryJournal())->pendingPublic()); } catch (Throwable $e) { /* the journal is optional */ }
                 return $n; }],
            /* NextGen Vanguard: its queues live in its own console, opened here on the right page. */
            ['key' => 'ngv_holds', 'label' => 'NGV waivers, write-offs and voids held', 'sub' => 'Asked by one officer; a second decides before the ledger moves.',
             'go' => 'ngv', 'tab' => 'members', 'tone' => 'money', 'cap' => 'money', 'count' => static fn() => count(QueueOwners::openItems('ngv_holds'))],
            ['key' => 'ngv_excuses', 'label' => 'Gate absences asked to be excused', 'sub' => 'Leave and excuse requests from vanguards, waiting for a decision.',
             'go' => 'ngv', 'tab' => 'attendance', 'count' => static fn() => count(QueueOwners::openItems('ngv_excuses'))],
            ['key' => 'ngv_apps', 'label' => 'NGV applications not yet looked at', 'sub' => 'New applications to read, then invite or decline.',
             'go' => 'ngv', 'tab' => 'members', 'count' => static fn() => count(QueueOwners::openItems('ngv_apps'))],
            ['key' => 'ngv_refs', 'label' => 'NGV references that raise a concern', 'sub' => 'A referee flagged something, or is a relative. Read it before the applicant is enrolled.',
             'go' => 'ngv', 'tab' => 'members', 'tone' => 'warn', 'count' => static function (): int {
                 NgvReferees::ensure();
                 return (int) NgvDb::pdo()->query("SELECT COUNT(DISTINCT r.application_id) FROM ngv_referees r JOIN ngv_applications a ON a.id = r.application_id
                     WHERE r.concern = 1 AND a.status IN ('new','reviewing','invited','accepted','booked','attended')")->fetchColumn(); }],
            ['key' => 'ngv_books', 'label' => 'Book claims waiting for a reviewer', 'sub' => 'Vanguards’ reading, sent in for a reviewer to verify or return.',
             'go' => 'ngv', 'tab' => 'reading', 'count' => static fn() => count(QueueOwners::openItems('ngv_books'))],
            ['key' => 'ngv_fees', 'label' => 'NGV fee requests', 'sub' => 'Vanguards asking for time to pay, a waiver or a correction.',
             'go' => 'ngv', 'tab' => 'fines', 'count' => static fn() => count(QueueOwners::openItems('ngv_fees'))],
            ['key' => 'ngv_damages', 'label' => 'NGV damage reports to assess', 'sub' => 'Reported damage waiting for an officer to assess and decide.',
             'go' => 'ngv', 'tab' => 'fines', 'count' => static fn() => count(QueueOwners::openItems('ngv_damages'))],
            ['key' => 'ngv_photos', 'label' => 'Card photos waiting for an officer', 'sub' => 'Passed the automatic checks; an officer confirms it is the vanguard.',
             'go' => 'ngv', 'tab' => 'attendance', 'count' => static fn() => count(CardPhoto::waiting(500))],
            ['key' => 'ngv_guarantor', 'label' => 'Vanguards without a guarantor seen', 'sub' => 'Active or paused, with no guarantor seen in person. Record one on their record.',
             'go' => 'ngv', 'tab' => 'members', 'count' => static fn() => count(NgvGuarantor::missing())],
            ['key' => 'proposals', 'label' => 'AI suggestions to decide', 'sub' => 'Changes to rules or prompts the assistant proposed; nothing applies until approved.',
             'go' => 'rules', 'count' => static fn() => count(AvTools::proposals('pending', 60))],
        ];
    }
}
