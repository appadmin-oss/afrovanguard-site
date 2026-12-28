<?php
/**
 * lib/PortalNav.php — the member portal's sections, in one place.
 *
 * The sidebar, the views the shell draws, the phone tab bar and the command
 * palette (which reads the sidebar) all come from SECTIONS. Before this the
 * portal kept four lists — the nav arrays, the require lines, the tab bar and
 * the icon map — and a view could be in one and missing from another.
 *
 * Who sees a section is decided by the account, never by the page: `for`
 * names the flags that open it (any one is enough). The flags are worked out
 * by the shell from the account — org member, NextGen Vanguard, volunteer,
 * gate pass, inventory bridge — and passed in as $ctx.
 *
 * The Vanguard Quest is a group of its own because everybody is a part of it
 * and these sections feed it: the Quest record itself; mentorship, because
 * direct mentees actually met are a promotion criterion; and attendance,
 * because turning up on time earns points.
 *
 * Money holds everything a member owes or is owed: the wallet, bills and
 * appeals, fines and finance requests (ADR 0096). Bills and fines still count
 * against the Quest; they are listed with the money because that is where a
 * member looks for them. A vanguard's own fees and fines stay in their
 * programme group.
 */
declare(strict_types=1);

final class PortalNav
{
    /** Group order in the sidebar. A group with nothing visible is not drawn. */
    /* You (My growth, Membership) right under Home: last, it sat below the fold on a laptop, under the pinned footer,
       so the highlighted item could not be seen (owner, 2026-12-22). */
    public const GROUPS = ['Home', 'You', 'Work', 'Vanguard Quest', 'NextGen Vanguard', 'Money', 'Learn', 'Volunteering'];
    /** A vanguard's sidebar: their programme straight after Home, everything about it in one group. */
    public const GROUPS_NGV = ['Home', 'NextGen Vanguard', 'You', 'Vanguard Quest', 'Money', 'Learn', 'Work', 'Volunteering'];
    /** In the menu's pinned footer (portal/index.php), so not listed again in a group. */
    public const FOOT = ['settings'];

    /** The group a section sits in for this account. */
    public static function groupOf(string $id, array $ctx): string
    {
        $s = self::SECTIONS[$id];
        return !empty($ctx['ngv']) && isset($s['group_ngv']) ? $s['group_ngv'] : $s['group'];
    }

    /**
     * id => group, label, who it is for, the view file that draws it.
     * `label_guest` replaces the label for an account that is not an org
     * member. Several ids may share one view file (the programme draws three).
     */
    public const SECTIONS = [
        'overview'    => ['group' => 'Home', 'label' => 'Today', 'for' => ['all'], 'view' => 'today'],
        'tools'       => ['group' => 'Home', 'label' => 'Suite', 'for' => ['all'], 'view' => 'tools'],
        'community'   => ['group' => 'Home', 'label' => 'Community', 'for' => ['all'], 'view' => 'community'],
        'exchange'    => ['group' => 'Home', 'label' => 'Exchange', 'for' => ['org'], 'view' => 'exchange'],

        'tasks'       => ['group' => 'Work', 'label' => 'Tasks', 'for' => ['org'], 'view' => 'tasks'],
        /* The Suite's meetings app, given its own place: everybody schedules and
           sees meetings. portal/avp.js aliases #meetings to the Suite view and
           portal/tools.js opens the app. */
        'meetings'    => ['group' => 'Work', 'label' => 'Meetings', 'for' => ['org'], 'view' => 'tools'],
        /* Team Chat has its own page, /community/, the whole screen to itself
           (community/index.php). The menu keeps its place; portal/avp.js
           sends #chat there (EXTERNAL), so old links still land. */
        /* Folded into Community (ADR 0096): "Community" and "Team Chat" were two
           entries for talking to members. The Community page opens Team Chat with
           one button; the phone tab bar still has Chat, the most used tab. */
        'chat'        => ['group' => 'Work', 'label' => 'Team Chat', 'for' => ['org'], 'view' => '', 'href' => '/community/', 'in' => 'community'],
        /* Projects members run: evidence, reports, the people involved, and faces
           recognised in group photos for those who opt in (lib/WorkProjects.php, ADR 0028).
           In every portal: someone who may not run projects yet (membership not
           confirmed) sees why and how, rather than finding the section gone
           (portal/views/projects.php; who may is WorkProjects::allowed, ADR 0058). */
        'projects'    => ['group' => 'Work', 'label' => 'Projects', 'for' => ['all'], 'view' => 'projects'],
        'inventory'   => ['group' => 'Work', 'label' => 'Inventory', 'for' => ['inventory'], 'view' => 'inventory'],
        /* The centre's Wi-Fi, which CACENTRE runs: an org member's sign-in and PIN,
           over the same CACENTRE link as Inventory (lib/CacWifi.php), so the same flag. */
        'wifi'        => ['group' => 'Work', 'label' => 'Wi-Fi', 'for' => ['inventory'], 'view' => 'wifi'],

        'quest'       => ['group' => 'Vanguard Quest', 'label' => 'The Quest', 'for' => ['all'], 'view' => 'quest'],
        'mentorship'  => ['group' => 'Vanguard Quest', 'label' => 'Circle of Influence', 'for' => ['all'], 'view' => 'mentorship'],
        /* COI's wider layer: Cycles of Influence, the community for one area of growth, whose small groups are COI circles (lib/Cycles, ADR 0063, 0065). Org members only. */
        /* Drawn inside the Circle of Influence page, not as an entry of its own (`in`):
           "Circle" and "Cycles" of Influence side by side read as the same thing twice.
           #cycles opens that page at the section (portal/avp.js SUB). */
        'cycles'      => ['group' => 'Vanguard Quest', 'label' => 'Cycles of Influence', 'for' => ['org'], 'view' => '', 'in' => 'mentorship'],
        /* Money (ADR 0096): a member who owes or is owed looked in four places.
           Bills, fines, the wallet and finance requests now sit together. A fine
           still counts against the Quest; only where it is listed moved. */
        'bills'       => ['group' => 'Money', 'label' => 'Bills & appeals', 'for' => ['all'], 'view' => 'bills'],
        'attendance'  => ['group' => 'Vanguard Quest', 'group_ngv' => 'NextGen Vanguard', 'label' => 'Attendance & pass', 'label_ngv' => 'Attendance, pass & leave', 'for' => ['gate', 'ngv'], 'view' => 'attendance'],
        'ngv-fines'   => ['group' => 'NextGen Vanguard', 'label' => 'Fines', 'for' => ['ngv'], 'view' => 'ngv'],
        /* A member outside NGV who has been fined (NgvFines: any member can be). */
        'fines'       => ['group' => 'Money', 'label' => 'Fines', 'for' => ['fines'], 'view' => 'fines'],

        'ngv'         => ['group' => 'NextGen Vanguard', 'label' => 'Programme', 'for' => ['ngv'], 'view' => 'ngv'],
        /* Their year: the programme clock, milestones reached and ahead, leave,
           and the cohort's celebrations (lib/Milestones.php, lib/NgvClock.php). */
        'ngv-year'    => ['group' => 'NextGen Vanguard', 'label' => 'My year & celebrations', 'for' => ['ngv'], 'view' => 'ngvyear'],
        'ngv-account' => ['group' => 'NextGen Vanguard', 'label' => 'Fees & account', 'for' => ['ngv'], 'view' => 'ngv'],

        /* The 24-book challenge, for a member or a volunteer. A vanguard's
           copy of the same card sits inside their Programme view, so they do
           NOT get this section as well — one shelf, in one place per person
           (NgvReading::mayRead decides the flag; portal/_reading-card.php is
           the card both draw). */
        'reading'     => ['group' => 'Learn', 'label' => 'Reading', 'for' => ['reading'], 'view' => 'reading'],
        'learning'    => ['group' => 'Learn', 'label' => 'Learning', 'for' => ['all'], 'view' => 'learning'],

        'volunteer'   => ['group' => 'Volunteering', 'label' => 'Volunteer dashboard', 'for' => ['vol'], 'view' => 'volunteer'],

        'diary'       => ['group' => 'Learn', 'label' => 'Diary', 'for' => ['all'], 'view' => 'diary'],
        /* One statement of the member's money from every ledger (lib/MemberStatement.php). */
        'wallet'      => ['group' => 'Money', 'label' => 'Wallet', 'for' => ['all'], 'view' => 'wallet'],
        /* The member's own goals for the year, availability and skills (lib/Aspirations, lib/MemberDetails, ADR 0060). Org members only. */
        'growth'      => ['group' => 'You', 'label' => 'My growth', 'for' => ['org'], 'view' => 'growth'],
        'membership'  => ['group' => 'You', 'label' => 'Membership', 'label_guest' => 'Account', 'for' => ['all'], 'view' => 'membership'],
        'requests'    => ['group' => 'Money', 'label' => 'Finance requests', 'for' => ['all'], 'view' => 'requests'],
        /* Reminders, messages, a break, the People profile, your data and how the
           portal looks. They were the second half of Membership, and the menu's
           "Settings" link opened Membership (ADR 0096). */
        'settings'    => ['group' => 'You', 'label' => 'Settings', 'for' => ['all'], 'view' => 'settings'],
    ];

    /**
     * The phone tab bar: four slots, each the first visible id in its list,
     * then "More". The second and third slots differ by who is signed in.
     */
    public const TABS = [['overview'], ['tasks', 'ngv', 'learning'], ['chat', 'community'], ['quest']];

    /** Short labels for the tab bar, where the sidebar's would not fit. The Quest
        was "Journey" there (Home v4), but the page it opens is titled "The Quest":
        a tab and its page share a name (ADR 0096). */
    public const TAB_LABELS = ['overview' => 'Today', 'ngv' => 'Programme', 'chat' => 'Chat', 'quest' => 'Quest'];

    /** Home is the top of the sidebar, under no heading (Home v4). */
    public const UNTITLED = ['Home'];

    /**
     * The phone More sheet's eight shortcut tiles, before a member edits them
     * (portal/shell.js keeps their own in Prefs `nav_shortcuts`). Sections the
     * account cannot open are skipped and the next visible ones fill in.
     */
    public const SHORTCUTS = ['community', 'meetings', 'quest', 'mentorship', 'ngv', 'ngv-year', 'learning', 'wallet', 'membership'];
    public const SHORTCUT_MAX = 8;

    /** One 24px stroke icon per section — the sidebar, the tab bar and the sheet draw from it. */
    public const ICONS = [
        'overview'    => 'M3 11l9-7 9 7v9a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z',
        'tools'       => 'M3 3h7v7H3zM14 3h7v7h-7zM3 14h7v7H3zM14 14h7v7h-7z',
        'community'   => 'M21 12a8 8 0 0 1-11.6 7.1L4 20l1-4.6A8 8 0 1 1 21 12z',
        'tasks'       => 'M9 11l3 3 8-8M20 12v7a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h9',
        'meetings'    => 'M4 6h12a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2zM18 10l4-3v10l-4-3',
        'chat'        => 'M4 5h16v11H8l-4 4z',
        'exchange'    => 'M7 7h13l-3-3M17 17H4l3 3',
        'inventory'   => 'M21 8l-9-5-9 5 9 5 9-5zM3 8v8l9 5 9-5V8M12 13v8',
        'wifi'        => 'M5 12.5a10 10 0 0 1 14 0M8.5 16a5 5 0 0 1 7 0M2 9a15 15 0 0 1 20 0M12 19.5h.01',
        'quest'       => 'M12 3l9 17H3z',
        'mentorship'  => 'M9 4.5a3.5 3.5 0 1 1 0 7 3.5 3.5 0 0 1 0-7zM2.5 20a6.5 6.5 0 0 1 13 0M16 4.5a3.5 3.5 0 0 1 0 7M18 14a6.5 6.5 0 0 1 3.5 6',
        'bills'       => 'M12 3v18M5 7h14M7 7l-3 7h6zM17 7l-3 7h6z',
        'attendance'  => 'M4 5h16a1 1 0 0 1 1 1v13a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1zM3 10h18M8 3v4M16 3v4M9 15l2 2 4-4',
        'ngv-fines'   => 'M12 8v5M12 16.5h.01M12 3a9 9 0 1 1 0 18 9 9 0 0 1 0-18z',
        'fines'       => 'M12 8v5M12 16.5h.01M12 3a9 9 0 1 1 0 18 9 9 0 0 1 0-18z',
        'ngv'         => 'M5 21V4M5 4h12l-2 4 2 4H5',
        'ngv-account' => 'M12 3v18M16 7H10a3 3 0 0 0 0 6h4a3 3 0 0 1 0 6H8',
        'ngv-year'    => 'M12 3l2.5 5 5.5.8-4 3.9.9 5.5-4.9-2.6-4.9 2.6.9-5.5-4-3.9 5.5-.8z',
        'reading'     => 'M3 5a2 2 0 0 1 2-2h5a2 2 0 0 1 2 2v16a2 2 0 0 0-2-2H3zM21 5a2 2 0 0 0-2-2h-5a2 2 0 0 0-2 2v16a2 2 0 0 1 2-2h7z',
        'learning'    => 'M2 9l10-5 10 5-10 5zM6 11v5c3 2 9 2 12 0v-5',
        'volunteer'   => 'M12 21s-7-4.5-7-10a4 4 0 0 1 7-2.6A4 4 0 0 1 19 11c0 5.5-7 10-7 10z',
        'diary'       => 'M5 3h12a2 2 0 0 1 2 2v16H7a2 2 0 0 1-2-2zM9 8h6M9 12h6',
        'wallet'      => 'M3 6h18v14H3zM3 10h18',
        'membership'  => 'M3 5h18v14H3zM9 9.5a2.5 2.5 0 1 1 0 5 2.5 2.5 0 0 1 0-5zM14 10h4M14 14h4',
        'requests'    => 'M12 3v18M16 7H10a3 3 0 0 0 0 6h4a3 3 0 0 1 0 6H8',
        'cycles'      => 'M12 4a8 8 0 1 0 0 16a8 8 0 1 0 0-16zM12 2.5v3M19.5 16l-2.6-1.5M4.5 16l2.6-1.5',
        'growth'      => 'M12 21V11M12 11c0-4 3-7 7-7 0 4-3 7-7 7zM12 14c0-3-2.5-5.5-6-5.5 0 3.5 2.5 5.5 6 5.5z',
        'projects'    => 'M3 7h18v13H3zM8 7V4h8v3M9 13l2 2 4-4',
        'settings'    => 'M12 9a3 3 0 1 0 0 6 3 3 0 0 0 0-6zM19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z',
    ];

    /**
     * The sidebar (owner-approved, 2026-12-27): eight places and You, no
     * group headings. Each place is a hub of sections; the page shows the
     * hub's other sections as tabs (portal/shell.js), so nothing was
     * removed, only folded. You (profile, money, growth) sits at the top
     * of the sidebar as the account row, as in Apple's System Settings.
     * A hub is drawn when any of its sections is visible, and opens on
     * the first visible one.
     */
    public const HUBS = [
        'overview'  => ['Today', ['overview']],
        'ngv'       => ['Programme', ['ngv', 'ngv-year', 'ngv-account', 'attendance', 'ngv-fines']],
        'tasks'     => ['Tasks', ['tasks']],
        'meetings'  => ['Meetings', ['meetings']],
        'projects'  => ['Projects', ['projects']],
        'quest'     => ['Quest', ['quest', 'mentorship', 'attendance']],
        'learning'  => ['Learn', ['learning', 'reading', 'diary']],
        'community' => ['Community', ['community', 'exchange']],
        'tools'     => ['Suite', ['tools', 'inventory', 'wifi']],
        'volunteer' => ['Volunteering', ['volunteer']],
    ];
    /** The account row's hub: everything about the member and their money. */
    public const YOU = ['membership', 'wallet', 'bills', 'fines', 'requests', 'growth'];

    /** Short tab labels inside a hub, where the sidebar label would repeat the hub. */
    public const SUB_LABELS = ['overview' => 'Today', 'membership' => 'Profile', 'quest' => 'The Quest', 'learning' => 'Courses', 'community' => 'Community', 'tools' => 'Apps', 'ngv' => 'Programme'];

    /**
     * hub id => [label, [[id, label], …]] for this account, visible sections only.
     * A section listed in two hubs (attendance) goes to the first one it can.
     * Key 'you' is the account row.
     */
    public static function hubs(array $ctx): array
    {
        $out = []; $taken = [];
        $hubs = self::HUBS + ['you' => ['You', self::YOU]];
        foreach ($hubs as $hub => [$label, $ids]) {
            $kids = [];
            foreach ($ids as $id) {
                if (isset($taken[$id]) || !self::visible($id, $ctx)) continue;
                $taken[$id] = true;
                $kids[] = [$id, self::SUB_LABELS[$id] ?? self::label($id, $ctx)];
            }
            if ($kids) $out[$hub] = [$label, $kids];
        }
        return $out;
    }

    public static function icon(string $id): string { return self::ICONS[$id] ?? 'M12 12h.01'; }

    /** Where a section's link goes: its own page when it has one, else its view (#id). */
    public static function href(string $id): string { return self::SECTIONS[$id]['href'] ?? ('#' . $id); }

    /**
     * The sheet's shortcuts for this account: the member's own choice when it
     * is valid, else the defaults — visible sections only, at most eight,
     * topped up from the rest of the registry so the grid is never half empty.
     * @param string[] $chosen
     * @return string[]
     */
    public static function shortcuts(array $ctx, array $chosen = []): array
    {
        $ok = static fn(string $id): bool => $id !== 'overview' && !isset(self::SECTIONS[$id]['in']) && self::visible($id, $ctx);
        $picked = array_values(array_unique(array_filter(array_map('strval', $chosen), $ok)));
        if ($picked) return array_slice($picked, 0, self::SHORTCUT_MAX);
        $out = array_values(array_filter(self::SHORTCUTS, $ok));
        foreach (array_keys(self::SECTIONS) as $id) {
            if (count($out) >= self::SHORTCUT_MAX) break;
            if ($ok($id) && !in_array($id, $out, true) && !in_array(self::SECTIONS[$id]['group'], ['Home'], true)) $out[] = $id;
        }
        return array_slice($out, 0, self::SHORTCUT_MAX);
    }

    public static function visible(string $id, array $ctx): bool
    {
        $s = self::SECTIONS[$id] ?? null;
        if ($s === null) return false;
        foreach ($s['for'] as $flag) {
            if ($flag === 'all' || !empty($ctx[$flag])) return true;
        }
        return false;
    }

    public static function label(string $id, array $ctx): string
    {
        $s = self::SECTIONS[$id];
        if (!empty($ctx['ngv']) && isset($s['label_ngv'])) return $s['label_ngv'];
        return empty($ctx['org']) && isset($s['label_guest']) ? $s['label_guest'] : $s['label'];
    }

    /** group => [ [id, label], … ] in GROUPS order, visible sections only. */
    public const NGV_ORDER = ['ngv', 'ngv-year', 'ngv-account', 'attendance', 'ngv-fines'];

    public static function groups(array $ctx): array
    {
        $out = [];
        foreach (!empty($ctx['ngv']) ? self::GROUPS_NGV : self::GROUPS as $g) {
            foreach (self::SECTIONS as $id => $s) {
                if (!isset($s['in']) && !in_array($id, self::FOOT, true) && self::groupOf($id, $ctx) === $g && self::visible($id, $ctx)) $out[$g][] = [$id, self::label($id, $ctx)];
            }
        }
        /* A vanguard's programme group reads in the order they use it: the
           programme, their year, money, then the gate and fines. */
        if (isset($out['NextGen Vanguard'])) {
            $rank = array_flip(self::NGV_ORDER);
            usort($out['NextGen Vanguard'], static fn($a, $b) => ($rank[$a[0]] ?? 99) <=> ($rank[$b[0]] ?? 99));
        }
        return $out;
    }

    /**
     * What each portal page is for, in a member's words (ADR 0102). Chioma reads it
     * (ChiomaTools site_search, page_read) so "where do I pay my dues?" lands on a page,
     * not "Nothing on the site matches". `words` are what people ask with. Extra
     * places inside a page (a tab, a section) are listed with their own anchor.
     */
    public const ABOUT = [
        'overview'    => ['Your day: what needs you now, your progress, your affirmation and everything at a glance.', 'home today dashboard start progress affirmation overview'],
        'tools'       => ['The Suite: the apps (Meetings, Docs, Forms and more) in one place.', 'suite apps tools docs forms drive'],
        'community'   => ['Members talking together, and Team Chat.', 'community chat talk message members team chat groups'],
        'exchange'    => ['Exchange: ask for what you need, offer what you can, and find members’ businesses.', 'exchange need needs offer offers help love exchange business directory businesses patronise'],
        'tasks'       => ['Your tasks: what is assigned to you, due, or free to take from the pool; add a task.', 'tasks to do todo work assigned due pool new task'],
        'meetings'    => ['Schedule a meeting, see what is coming, join with the link, and the minutes.', 'meeting meetings schedule book call zoom meet minutes calendar invite'],
        'projects'    => ['Projects members run: find one, see your own, report and add evidence.', 'projects project report evidence photos programme activity'],
        'inventory'   => ['The register: where an item is and who has it.', 'inventory register items equipment borrow'],
        'wifi'        => ['The centre’s Wi-Fi: your sign-in and PIN.', 'wifi wi-fi internet pin password network'],
        'quest'       => ['The Vanguard Quest: your points, level and what earns them.', 'quest points level rank score earn'],
        'mentorship'  => ['Circle of Influence: what to do now in your circle, your sessions, partners, requests, and the circles you lead.', 'coi circle of influence circle mentor mentorship lead partner session commitment influence report'],
        'my-circle'   => ['Circle of Influence, My circle tab: your circle, its members, your partner and its board.', 'my circle partner members board'],
        'find-a-circle' => ['Circle of Influence, Find a circle tab: circles open at your level, and asking to join one.', 'find join circle waiting list ask to join'],
        'cycles'      => ['Cycles of Influence, inside Circle of Influence: the wider community for one area of growth.', 'cycles cycle of influence area growth'],
        'bills'       => ['Bills and appeals: fines or deductions to answer, appeal or pay; report yourself.', 'bills bill appeal fine deduction answer report yourself conduct'],
        'attendance'  => ['Attendance and your gate pass; leave for NextGen Vanguard.', 'attendance pass gate qr sign in leave absence'],
        'fines'       => ['Your fines.', 'fines fine penalty'],
        'ngv-fines'   => ['NextGen Vanguard fines: what you were fined for, answering or appealing it.', 'fines fine penalty ngv appeal'],
        'ngv'         => ['NextGen Vanguard: your programme, books, fees and fines.', 'ngv nextgen vanguard programme program cohort books'],
        'ngv-year'    => ['Your NextGen Vanguard year: milestones, leave and the cohort’s celebrations.', 'year milestones celebrations leave birthday cohort'],
        'ngv-account' => ['NextGen Vanguard fees and account: what you owe and paying it.', 'fees school fees account owe pay ngv payment'],
        'reading'     => ['The 24-book reading challenge: your shelf and books to verify.', 'reading books book shelf challenge 24'],
        'learning'    => ['Learning: your Academy courses, progress and the next lesson.', 'learning courses course academy lesson certificate progress'],
        'volunteer'   => ['Your volunteer dashboard: shifts, hours and tasks.', 'volunteer volunteering shifts hours'],
        'diary'       => ['Your diary: write today in your own words; read past entries.', 'diary journal write entry reflection'],
        'wallet'      => ['Your wallet: one statement of your money from every ledger, birthday gifts included; what you owe and are owed.', 'wallet money balance statement owe owed gift birthday gift'],
        'growth'      => ['My growth: your goals for the year, availability and skills, and your growth signature.', 'growth goals goal skills availability aspirations'],
        'membership'  => ['Membership: your dues and paying them, your membership details and member ID, join date.', 'membership dues pay dues renew subscription member id details join date member since'],
        'mem-card'    => ['Membership, Your card tab: your membership card to show or download.', 'card membership card id card download'],
        'mem-commit'  => ['Membership, Commitment tab: your commitment fee and meeting commitments.', 'commitment commitment fee'],
        'memberRequests' => ['Membership, Ask for a change tab: ask the office to correct your details.', 'change correct details request update name wrong'],
        'requests'    => ['Finance requests: ask for money for work, and follow your requests.', 'finance request money reimbursement advance claim'],
        'settings'    => ['Settings: reminders, messages, a break, your People profile, your data and how the portal looks.', 'settings reminders notifications break pause profile people data privacy theme dark mode photo'],
    ];

    /** Plain words for who sees a section, from its `for` flags. */
    private const WHO = ['all' => '', 'org' => 'Afrovanguard members', 'ngv' => 'NextGen Vanguards', 'vol' => 'volunteers',
                         'gate' => 'people with a gate pass', 'reading' => 'readers in the book challenge', 'inventory' => 'members, where the register is linked', 'fines' => 'people with a fine'];

    /** Where an id sits: its own section, or the section it lives in. */
    private const PARENT = ['my-circle' => 'mentorship', 'find-a-circle' => 'mentorship', 'mem-card' => 'membership', 'mem-commit' => 'membership', 'memberRequests' => 'membership'];

    /**
     * Portal places matching a question, best first: [title, url, snippet, who].
     * Every word of the question counts; label words count most.
     */
    public static function find(string $q, int $limit = 4, int $min = 2): array
    {
        $words = array_values(array_filter(preg_split('/[^a-z0-9\-]+/', strtolower($q)) ?: [], static fn($w) => strlen($w) > 2 && !in_array($w, ['the', 'and', 'for', 'how', 'can', 'where', 'what', 'my', 'you', 'your', 'do', 'want', 'see', 'page', 'portal', 'get', 'with', 'are', 'this', 'that', 'there', 'was', 'when', 'who', 'why', 'which', 'our', 'afrovanguard'], true)));
        if (!$words) return [];
        $hits = [];
        foreach (self::ABOUT as $id => [$what, $kw]) {
            $base = self::PARENT[$id] ?? $id;
            $sec = self::SECTIONS[$base] ?? null;
            if (!$sec) continue;
            $label = $base === $id ? $sec['label'] : (string) strtok($what, ':');
            $kws = ' ' . strtolower($kw) . ' ';
            $prose = ' ' . strtolower($what) . ' ';
            $score = 0;
            foreach ($words as $w) {
                $stem = strlen($w) > 4 ? rtrim($w, 's') : $w;
                if (str_contains(' ' . strtolower($label) . ' ', ' ' . $stem)) $score += 3;
                if (str_contains($kws, ' ' . $stem)) $score += 2;     /* what people ask with */
                elseif (str_contains($prose, ' ' . $stem)) $score += 1; /* the description only */
            }
            if ($score < $min) continue;
            $who = array_values(array_filter(array_map(static fn($f) => self::WHO[$f] ?? '', $sec['for'])));
            $hits[] = ['score' => $score, 'title' => 'Portal: ' . $label, 'url' => '/portal/' . ($id === 'overview' ? '' : '#' . $id),
                       'snippet' => $what, 'type' => 'Portal', 'who' => $who ? 'For ' . implode(' or ', $who) . '.' : 'For everyone signed in.'];
        }
        usort($hits, static fn($a, $b) => $b['score'] <=> $a['score']);
        return array_map(static function ($h) { unset($h['score']); return $h; }, array_slice($hits, 0, $limit));
    }

    /** One portal place by its link (/portal/#id), or null. */
    public static function about(string $path): ?array
    {
        if (!preg_match('~^/portal/?(?:index\.php)?(?:#([A-Za-z0-9\-]+))?$~', $path, $m)) return null;
        $id = $m[1] ?? 'overview';
        if (!isset(self::ABOUT[$id])) return null;
        $base = self::PARENT[$id] ?? $id;
        return ['id' => $id, 'label' => self::SECTIONS[$base]['label'], 'what' => self::ABOUT[$id][0], 'url' => '/portal/' . ($id === 'overview' ? '' : '#' . $id)];
    }

    /** The view files to draw, once each, Today first (it is the one not hidden). */
    public static function views(array $ctx): array
    {
        $out = [];
        foreach (self::SECTIONS as $id => $s) {
            if ($s['view'] !== '' && self::visible($id, $ctx)) $out[$s['view']] = true;
        }
        return array_keys($out);
    }

    /** [ [id, label], … ] for the phone tab bar. */
    public static function tabs(array $ctx): array
    {
        $out = [];
        foreach (self::TABS as $slot) {
            foreach ($slot as $id) {
                if (self::visible($id, $ctx)) { $out[] = [$id, self::TAB_LABELS[$id] ?? self::label($id, $ctx)]; break; }
            }
        }
        return $out;
    }
}
