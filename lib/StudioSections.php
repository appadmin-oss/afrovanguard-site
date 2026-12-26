<?php
/**
 * lib/StudioSections.php — the ONE list of the Studio's sections.
 *
 * The Studio's screens used to be listed three times: the sidebar in
 * admin/index.php, the screen→role table (TAB_MIN) in admin/app.js, and the
 * server's gates in admin/api.php. Three lists drift; NGG learned it when a
 * working link rendered as a 404, and here it had already happened — the
 * sidebar hid Celebrations and Communities from editors while the server let
 * an editor save and delete them.
 *
 * Now the sidebar is drawn from this list, the role each screen needs is read
 * from it by the page (admin/app.js, via the JSON the page carries), and
 * tests/studioregistry.test.php fails the build when a section has no screen,
 * no loader, or is listed twice. Add a section HERE and nowhere else in the nav.
 *
 *   id     the screen (`#<id>View`, `activateTab('<id>')`, `#<id>` link)
 *   group  the sidebar heading it sits under ('' = above the first heading);
 *          one of GROUPS, which also fixes the order of the headings
 *   label  the sidebar name; the same words as the screen's <h1>
 *   min    the least Studio role that sees it: editor < admin < superadmin
 *   cap    a trust the section also needs, granted per person (money); a Super Admin holds it
 *   badge  an optional counter beside the label, filled by the screen's loader
 *   parent (optional; none use it now) a section that is part of another: no
 *          sidebar entry of its own; it opens from its parent and the parent
 *          stays lit. NextGen Vanguard used it and staff could not find it from
 *          the sidebar, so it has its own entry (docs/adr/0010-studio-by-job.md)
 *   frames a console that is its own set of pages (NextGen Vanguard, Appeals):
 *          one tab per page, opened inside the Studio, deep-linked #ngv/fines
 *   icon   the inner markup of a 24×24 stroke icon
 */
declare(strict_types=1);

final class StudioSections
{
    /** Old screen names that open another one — kept so a bookmark still lands. */
    public const ALIASES = ['homepage' => 'site', 'pages' => 'site'];

    /**
     * The staff consoles that are not Studio screens. They stay where they are
     * (each is its own page); this list is what lets the Studio's one search
     * (Ctrl+K) find them, so nobody has to know which console holds a task.
     */
    public const CONSOLES = [
        ['label' => 'Vanguard Quest desk', 'url' => '/coi/compliance/', 'min' => 'admin', 'words' => 'quest compliance awards deductions promotions demotions'],
    ];

    /**
     * The sidebar headings, in order, named for the job a person came to do
     * (docs/admin-structure.md, docs/adr/0010-studio-by-job.md). Two tiers
     * only: a heading and its screens. Configuration lives in Settings alone.
     */
    public const GROUPS = ['', 'People', 'Programmes & learning', 'Content & messages', 'Money', 'Oversight', 'Settings', 'Help'];

    /** Groups that start folded: the settings nobody opens every day. */
    public const FOLDED = ['Settings'];

    public static function all(): array
    {
        return [
        ['id' => 'overview', 'group' => '', 'label' => 'Overview', 'min' => 'editor', 'badge' => null,
         'icon' => '<rect x="3" y="3" width="7" height="9" rx="1.5"/><rect x="14" y="3" width="7" height="5" rx="1.5"/><rect x="14" y="12" width="7" height="9" rx="1.5"/><rect x="3" y="16" width="7" height="5" rx="1.5"/>'],
        ['id' => 'members', 'group' => 'People', 'label' => 'Members', 'min' => 'admin', 'badge' => null,
         'icon' => '<circle cx="9" cy="8" r="3.5"/><path d="M3 20c0-3.6 2.7-5.5 6-5.5"/><path d="M15 12l2 2 4-4"/>'],
        /* Its own sidebar entry: folded under Members, staff could not find it. */
        ['id' => 'ngv', 'group' => 'People', 'label' => 'NextGen Vanguard', 'min' => 'admin', 'badge' => null,
         // Its own pages, one tab each, opened here (academy/ngv/_in-studio.php drops their second navigation).
         'frames' => [
           ['key' => 'members', 'label' => 'Vanguards', 'url' => '/academy/ngv/members.php'],
           ['key' => 'desk', 'label' => 'Registration desk', 'url' => '/academy/ngv/desk.php'],
           ['key' => 'attendance', 'label' => 'Vanguard attendance', 'url' => '/academy/ngv/attendance.php'],
           ['key' => 'fines', 'label' => 'Fines', 'url' => '/academy/ngv/fines.php'],
           ['key' => 'reading', 'label' => 'Reading review', 'url' => '/academy/ngv/reading-review.php'],
           ['key' => 'books', 'label' => 'Book list', 'url' => '/academy/ngv/books.php'],
           ['key' => 'courses', 'label' => 'Course list', 'url' => '/academy/ngv/courses.php'],
           ['key' => 'page', 'label' => 'Programme page', 'url' => '/academy/ngv/edit.php'],
         ],
         'icon' => '<path d="M12 3l2.6 5.3 5.9.9-4.3 4.1 1 5.8L12 16.4 6.8 19.1l1-5.8L3.5 9.2l5.9-.9z"/>'],
        /* The CACENTRE gate's register; named apart from NextGen Vanguard → Vanguard attendance. */
        /* Every member's journey steps and use of the portal (lib/EngagementBoard.php, ADR 0131). */
        ['id' => 'engagementboard', 'group' => 'People', 'label' => 'Engagement board', 'min' => 'admin', 'badge' => null,
         'icon' => '<path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/>'],
        ['id' => 'attendance', 'group' => 'People', 'label' => 'Gate attendance', 'min' => 'admin', 'badge' => ['id' => 'attBadge', 'class' => 'tab-badge', 'text' => ''],
         'icon' => '<circle cx="12" cy="13" r="8"/><path d="M12 9v4l2.5 2.5"/><path d="M9 2h6"/>'],
        ['id' => 'academy', 'group' => 'Programmes & learning', 'label' => 'Academy programmes', 'min' => 'editor', 'badge' => null,
         'icon' => '<path d="M12 4L2 9l10 5 10-5-10-5z"/><path d="M6 11v5c0 1.3 2.7 2.5 6 2.5s6-1.2 6-2.5v-5"/><path d="M22 9v5"/>'],
        /* Academy applications, newest first. The id stays 'inbox': links and app.js use it. */
        ['id' => 'inbox', 'group' => 'Programmes & learning', 'label' => 'Academy applications', 'min' => 'admin', 'badge' => null,
         'icon' => '<path d="M3 12h5l2 3h4l2-3h5"/><path d="M5 5h14a2 2 0 0 1 2 2v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2z"/>'],
        /* Academy learners and members in one list, with their progress, and the
           certificate register (lib/AcademyPeople, lib/CertRegister, admin/learners.js). */
        ['id' => 'learners', 'group' => 'Programmes & learning','label' => 'Learners & certificates', 'min' => 'admin', 'badge' => null,
         'icon' => '<path d="M12 4L3 8.5l9 4.5 9-4.5L12 4z"/><path d="M7 11v4c0 1.1 2.2 2.2 5 2.2"/><circle cx="18" cy="17" r="3"/><path d="M16.8 19.6l-.8 2.4 2-1 2 1-.8-2.4"/>'],
        /* The end-of-course presentation and its independent panel (lib/PanelReview, admin/panels.js). */
        ['id' => 'panels', 'group' => 'Programmes & learning','label' => 'Presentations', 'min' => 'admin', 'badge' => null,
         'icon' => '<rect x="3" y="4" width="18" height="11" rx="1.5"/><path d="M12 15v4M8 21h8"/><path d="M7 11l3-3 2 2 4-4"/>'],
        ['id' => 'mentorship', 'group' => 'Programmes & learning','label' => 'COI — Circle of Influence', 'min' => 'admin', 'badge' => null,
         'icon' => '<circle cx="8" cy="9" r="2.6"/><circle cx="16.5" cy="8" r="2.2"/><path d="M3.5 19c0-2.8 2.1-4.3 4.5-4.3s4.5 1.5 4.5 4.3"/><path d="M14.5 14.4c2-.3 4 .9 4 3.1"/><path d="M12 13l2.5-2.4"/>'],
        ['id' => 'cycles', 'group' => 'Programmes & learning', 'label' => 'COI — Cycles of Influence', 'min' => 'admin', 'badge' => null,
         'icon' => '<circle cx="12" cy="12" r="8"/><circle cx="12" cy="4" r="1.8"/><circle cx="19" cy="16" r="1.8"/><circle cx="5" cy="16" r="1.8"/>'],
        ['id' => 'people', 'group' => 'People', 'label' => 'Team directory', 'min' => 'admin', 'badge' => null,
         'icon' => '<circle cx="9" cy="8" r="3.2"/><path d="M2.5 20c0-3.3 2.9-5.2 6.5-5.2s6.5 1.9 6.5 5.2"/><path d="M17 8.2a3 3 0 0 1 0 5.6"/><path d="M19 20c0-2.2-1-3.7-2.6-4.6"/>'],
        /* The People admin's desk (cap 'people', lib/PeopleDesk.php): engagement, tracking, effectiveness, achievements. */
        ['id' => 'peopledesk', 'group' => 'People', 'cap' => 'people', 'label' => 'People desk', 'min' => 'admin', 'badge' => null,
         'icon' => '<circle cx="9" cy="8" r="3"/><path d="M3 20c0-3.2 2.7-5 6-5 1.4 0 2.6.3 3.6.9"/><path d="M15 17l2 2 4-4"/><path d="M16 4h5v5"/><path d="M21 4l-5 5"/>'],
        ['id' => 'privacy', 'group' => 'People', 'label' => 'Privacy requests', 'min' => 'admin', 'badge' => ['id' => 'privBadge', 'class' => 'tab-badge', 'text' => ''],
         'icon' => '<path d="M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6l8-3z"/><path d="M9 12l2 2 4-4"/>'],
        ['id' => 'gifts', 'group' => 'Money', 'cap' => 'money', 'label' => 'Bank transfers', 'min' => 'admin', 'badge' => ['id' => 'giftsBadge', 'class' => 'tab-badge', 'text' => ''],
         'icon' => '<path d="M3 10h18"/><path d="M5 10V20M9 10v10M15 10v10M19 10v10"/><path d="M2 20h20"/><path d="M12 3l9 5H3l9-5z"/>'],
        ['id' => 'donations', 'group' => 'Money', 'cap' => 'money', 'label' => 'Donations', 'min' => 'admin', 'badge' => null,
         'icon' => '<path d="M12 2v20"/><path d="M17 6H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/>'],
        ['id' => 'finance', 'group' => 'Money', 'cap' => 'money', 'label' => 'Reconcile & reports', 'min' => 'admin', 'badge' => ['id' => 'finBadge', 'class' => 'tab-badge', 'text' => ''],
         'icon' => '<path d="M4 19h16"/><path d="M6 16V10M10 16V6M14 16v-4M18 16V8"/>'],
        /* Fundraising appeals; named so, apart from appeals against a sanction (the Quest desk). */
        ['id' => 'appeals', 'group' => 'Money', 'cap' => 'money', 'label' => 'Fundraising appeals','min' => 'admin', 'badge' => null,
         // Its own pages, one tab each, opened here (academy/ngv/_in-studio.php drops their second navigation).
         'frames' => [
           ['key' => 'manage', 'label' => 'Appeals', 'url' => '/give/manage.php'],
         ],
         'icon' => '<path d="M12 21s-7-4.4-7-10a4 4 0 0 1 7-2.6A4 4 0 0 1 19 11c0 5.6-7 10-7 10z"/>'],
        ['id' => 'engage', 'group' => 'Content & messages', 'label' => 'Member messages', 'min' => 'editor', 'badge' => ['id' => 'engageBadge', 'class' => 'tab-badge', 'text' => ''],
         'icon' => '<path d="M4 5h16v11H8l-4 4z"/><path d="M8 9h8M8 12h5"/>'],
        ['id' => 'entries', 'group' => 'Content & messages', 'label' => 'Diary entries', 'min' => 'editor', 'badge' => null,
         'icon' => '<path d="M4 4h10a2 2 0 0 1 2 2v14H6a2 2 0 0 1-2-2V4z"/><path d="M16 6h4v12a2 2 0 0 1-2 2"/><path d="M8 8h4M8 12h4"/>'],
        ['id' => 'moderation', 'group' => 'Content & messages', 'label' => 'Diary moderation', 'min' => 'editor', 'badge' => ['id' => 'modBadge', 'class' => 'tab-badge', 'text' => ''],
         'icon' => '<path d="M12 3l7 3v5c0 4.2-2.9 7.3-7 8-4.1-.7-7-3.8-7-8V6l7-3z"/><path d="M9 12l2 2 4-4"/>'],
        ['id' => 'site', 'group' => 'Content & messages', 'label' => 'Site', 'min' => 'editor', 'badge' => ['id' => 'siteBadge', 'class' => 'tab-badge', 'text' => ''],
         'icon' => '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M3 9h18"/><path d="M7 13h6M7 16h9"/>'],
        ['id' => 'media', 'group' => 'Content & messages', 'label' => 'Media', 'min' => 'editor', 'badge' => null,
         'icon' => '<rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="9" cy="10" r="2"/><path d="M21 16l-5-5-8 9"/>'],
        /* The photo albums on /gallery/ (ADR 0042). */
        ['id' => 'gallery', 'group' => 'Content & messages', 'label' => 'Gallery', 'min' => 'admin', 'badge' => null,
         'icon' => '<path d="M4 5h11a2 2 0 012 2v12H6a2 2 0 01-2-2z"/><path d="M17 8h3v11a2 2 0 01-2 2H8"/><circle cx="9" cy="10" r="1.5"/><path d="M15 16l-3-3-6 6"/>'],
        /* Which projects go on the public projects page (ADR 0042). */
        ['id' => 'records', 'group' => 'Oversight', 'label' => 'Project records', 'min' => 'admin', 'badge' => null,
         'icon' => '<path d="M6 3h9l4 4v14H6z"/><path d="M14 3v5h5"/><path d="M9 13h6M9 17h4"/>'],
        /* The holidays and dates the site celebrates with a doodle: site content, not people. */
        ['id' => 'celebrations', 'group' => 'Content & messages', 'label' => 'Celebrations', 'min' => 'admin', 'badge' => null,
         'icon' => '<rect x="3" y="9" width="18" height="12" rx="1.5"/><path d="M3 13h18M12 9v12"/><path d="M12 9c-1.5-2.5-5-2.5-5-.5 0 1 .8 1.5 2 1.5h3zM12 9c1.5-2.5 5-2.5 5-.5 0 1-.8 1.5-2 1.5h-3z"/>'],
        ['id' => 'summit', 'group' => 'Programmes & learning','label' => 'Summit', 'min' => 'admin', 'badge' => ['id' => 'sumBadge', 'class' => 'tab-badge', 'text' => ''],
         'icon' => '<path d="M4 20h16"/><path d="M6 20V9l6-5 6 5v11"/><path d="M10 20v-5h4v5"/>'],
        ['id' => 'events', 'group' => 'Programmes & learning','label' => 'Events', 'min' => 'admin', 'badge' => null,
         'icon' => '<rect x="3" y="4" width="18" height="17" rx="2"/><path d="M3 9h18M8 2v4M16 2v4"/><path d="M12 12.5l1.1 2.2 2.4.3-1.8 1.7.5 2.4-2.2-1.2-2.2 1.2.5-2.4-1.8-1.7 2.4-.3z"/>'],
        ['id' => 'sessions', 'group' => 'Programmes & learning', 'label' => 'Programme sessions','min' => 'admin', 'badge' => ['id' => 'psLiveBadge', 'class' => 'tab-badge tab-badge--live', 'text' => 'Live'],
         'icon' => '<rect x="3" y="4" width="18" height="17" rx="2"/><path d="M3 9h18M8 2v4M16 2v4"/><path d="M7 13h4v4H7z"/>'],
        ['id' => 'meetdiary', 'group' => 'People', 'label' => 'Meeting diaries', 'min' => 'admin', 'badge' => null,
         'icon' => '<path d="M4 4h12a2 2 0 012 2v14H6a2 2 0 01-2-2z"/><path d="M8 9h6M8 13h6M8 17h3"/><path d="M18 8h2v12"/>'],
        ['id' => 'references', 'group' => 'People', 'label' => 'Reference letters', 'min' => 'admin', 'badge' => null,
         'icon' => '<path d="M6 3h9l4 4v14H6z"/><path d="M14 3v5h5"/><path d="M9 13l2 2 4-4"/>'],
        ['id' => 'vdocs', 'group' => 'People', 'label' => 'Document register', 'min' => 'admin', 'badge' => null,
         'icon' => '<path d="M6 3h9l4 4v14H6z"/><path d="M14 3v5h5"/><circle cx="12" cy="14" r="3"/><path d="M14 16l2 2"/>'],
        ['id' => 'appointments', 'group' => 'People', 'label' => 'Roles & reporting', 'min' => 'admin', 'badge' => null,
         'icon' => '<circle cx="12" cy="5" r="2.5"/><circle cx="5" cy="18" r="2.5"/><circle cx="19" cy="18" r="2.5"/><path d="M12 7.5v4M5 15.5v-2h14v2"/>'],
        ['id' => 'peopledash', 'group' => 'People', 'label' => 'People dashboard', 'min' => 'admin', 'badge' => null,
         'icon' => '<rect x="3" y="3" width="7" height="9" rx="1"/><rect x="14" y="3" width="7" height="5" rx="1"/><rect x="14" y="12" width="7" height="9" rx="1"/><rect x="3" y="16" width="7" height="5" rx="1"/>'],
        ['id' => 'partners', 'group' => 'People', 'label' => 'Partnerships', 'min' => 'admin', 'badge' => ['id' => 'pnBadge', 'class' => 'tab-badge', 'text' => ''],
         'icon' => '<path d="M7 11l3-3 3 2 4-4"/><path d="M3 13l4 4a2 2 0 0 0 3 0l1-1"/><path d="M21 13l-4 4a2 2 0 0 1-3 0l-1-1"/><path d="M3 8l4-4h3"/><path d="M21 8l-4-4h-3"/>'],
        ['id' => 'reviews', 'group' => 'People', 'label' => 'Reviews', 'min' => 'admin', 'badge' => null,
         'icon' => '<path d="M21 15a2 2 0 0 1-2 2H8l-4 4V5a2 2 0 0 1 2-2h13a2 2 0 0 1 2 2z"/><path d="M12 6.5l1.2 2.5 2.7.3-2 1.8.6 2.7-2.5-1.4-2.5 1.4.6-2.7-2-1.8 2.7-.3z"/>'],
        ['id' => 'communities', 'group' => 'Programmes & learning','label' => 'Communities', 'min' => 'admin', 'badge' => null,
         'icon' => '<path d="M21 15a2 2 0 0 1-2 2H8l-4 4V5a2 2 0 0 1 2-2h13a2 2 0 0 1 2 2z"/><path d="M8 9h8M8 12h5"/>'],
        ['id' => 'admins', 'group' => 'Settings', 'label' => 'Team & roles', 'min' => 'superadmin', 'badge' => null,
         'icon' => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="3.2"/><path d="M22 11l-2.5 2.5L18 12"/>'],
        ['id' => 'signin', 'group' => 'Settings', 'label' => 'Sign-in', 'min' => 'superadmin', 'badge' => null,
         'icon' => '<circle cx="8" cy="15" r="4"/><path d="M10.8 12.2L20 3"/><path d="M16 5l3 3M18.5 7.5l1.5 1.5"/>'],
        ['id' => 'system', 'group' => 'Settings', 'label' => 'System', 'min' => 'admin', 'badge' => null,
         'icon' => '<circle cx="12" cy="12" r="3"/><path d="M19.4 13a1.7 1.7 0 0 0 .3 1.9l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-2.9 1.2V21a2 2 0 0 1-4 0v-.1A1.7 1.7 0 0 0 7 19.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0-1.2-2.9H3a2 2 0 0 1 0-4h.1A1.7 1.7 0 0 0 4.7 7l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1A1.7 1.7 0 0 0 10 4.6V4a2 2 0 0 1 4 0v.1a1.7 1.7 0 0 0 2.9 1.2l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.9z"/>'],
        ['id' => 'webhooks', 'group' => 'Settings', 'label' => 'Webhooks & integrations','min' => 'admin', 'badge' => null,
         'icon' => '<path d="M9.5 13.5a4 4 0 0 0 5.7 0l2.8-2.8a4 4 0 0 0-5.7-5.7l-1 1"/><path d="M14.5 10.5a4 4 0 0 0-5.7 0l-2.8 2.8a4 4 0 0 0 5.7 5.7l1-1"/>'],
        ['id' => 'rules', 'group' => 'Settings', 'label' => 'Rules & AI', 'min' => 'superadmin', 'badge' => null,
         'icon' => '<path d="M12 3v18"/><path d="M5 7h14"/><path d="M7 7l-3 6h6L7 7z"/><path d="M17 7l-3 6h6l-3-6z"/>'],
        /* Oversight: what was done and what is going wrong. Out of the folded Settings,
           because checking (and undoing) is a job, not a configuration. */
        ['id' => 'formguard', 'group' => 'Oversight', 'label' => 'Form protection', 'min' => 'admin', 'badge' => ['id' => 'fgBadge', 'class' => 'tab-badge', 'text' => ''],
         'icon' => '<path d="M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6l8-3z"/><path d="M8 12h8"/>'],
        ['id' => 'activity', 'group' => 'Oversight', 'label' => 'Activity', 'min' => 'admin', 'badge' => null,
         'icon' => '<path d="M3 12h4l2 6 4-14 2 8h6"/>'],
        ['id' => 'aiops', 'group' => 'Oversight', 'label' => 'AI Ops', 'min' => 'admin', 'badge' => ['id' => 'opsBadge', 'class' => 'tab-badge', 'text' => ''],
         'icon' => '<path d="M3 13h3l2.5-6 3 12 2.5-9 2 3h5"/><circle cx="19" cy="6" r="2"/>'],
        ['id' => 'database', 'group' => 'Settings', 'label' => 'Database', 'min' => 'superadmin', 'badge' => null,
         'icon' => '<ellipse cx="12" cy="5" rx="8" ry="3"/><path d="M4 5v6c0 1.7 3.6 3 8 3s8-1.3 8-3V5"/><path d="M4 11v6c0 1.7 3.6 3 8 3s8-1.3 8-3v-6"/>'],
        ['id' => 'design', 'group' => 'Settings', 'label' => 'Design', 'min' => 'superadmin', 'badge' => null,
         'icon' => '<circle cx="13.5" cy="6.5" r="1.5"/><circle cx="17.5" cy="10.5" r="1.5"/><circle cx="8.5" cy="7.5" r="1.5"/><circle cx="6.5" cy="12.5" r="1.5"/><path d="M12 2a10 10 0 0 0 0 20c1.1 0 2-.9 2-2 0-.5-.2-1-.5-1.3-.3-.4-.5-.8-.5-1.2 0-1 .8-1.5 1.7-1.5H17a5 5 0 0 0 5-5c0-5-4.5-9-10-9z"/>'],
        ['id' => 'guide', 'group' => 'Help', 'label' => 'Guide', 'min' => 'editor', 'badge' => null,
         'icon' => '<circle cx="12" cy="12" r="9"/><path d="M9.5 9a2.5 2.5 0 0 1 4.5 1.5c0 1.5-2 2-2 3"/><line x1="12" y1="17" x2="12" y2="17"/>'],
        ];
    }

    /** id => least role. The page reads this; nothing else defines it. */
    public static function minRoles(): array
    {
        $out = [];
        foreach (self::all() as $s) $out[$s['id']] = $s['min'];
        foreach (self::ALIASES as $from => $to) $out[$from] = $out[$to] ?? 'admin';
        return $out;
    }

    /** What the page carries for app.js: the roles, the aliases, and what the one search can find. */
    public static function forPage(): array
    {
        return ['min' => self::minRoles(), 'aliases' => self::ALIASES,
            /* A section that also needs a trust (AdminRoles::CAPS): money. */
            'caps' => array_column(array_filter(self::all(), static fn($s) => !empty($s['cap'])), 'cap', 'id'),
            'sections' => array_map(static fn($s) => ['id' => $s['id'], 'label' => $s['label'], 'group' => $s['group'], 'parent' => $s['parent'] ?? ''], self::all()),
            'consoles' => self::CONSOLES,
            'frames' => array_column(array_map(static fn($s) => [$s['id'], $s['frames']], self::framed()), 1, 0)];
    }

    /** The sections that are a console of their own pages, opened here one tab each. */
    public static function framed(): array
    {
        return array_values(array_filter(self::all(), static fn($s) => !empty($s['frames'])));
    }

    /**
     * Their screens: the section's name, a tab per page, a way out to the page
     * on its own, and the page itself in a frame (same origin; the page drops
     * its own navigation inside, academy/ngv/_in-studio.php).
     */
    public static function frameViewsHtml(): string
    {
        $h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $out = '';
        foreach (self::framed() as $s) {
            $id = $s['id'];
            $parent = !empty($s['parent']) ? (array_values(array_filter(self::all(), static fn($x) => $x['id'] === $s['parent']))[0] ?? null) : null;
            $title = $parent
                ? '<p class="studio-crumb"><button type="button" class="btn-link" data-tab-go="' . $h($parent['id']) . '"><span aria-hidden="true">←</span> ' . $h($parent['label']) . '</button></p><h1>' . $h($s['label']) . '</h1>'
                : '<h1>' . $h($s['label']) . '</h1>';
            $out .= '  <main class="studio-main studio-frame" id="' . $h($id) . 'View" data-frame-section="' . $h($id) . '" hidden>' . "\n"
                  . '    <div class="studio-head"><div>' . $title . '</div>'
                  . '<a class="btn btn-outline btn-sm" data-frame-own="' . $h($id) . '" href="' . $h($s['frames'][0]['url']) . '" target="_blank" rel="noopener">Open on its own <span aria-hidden="true">↗</span><span class="sr-only"> (opens in a new tab)</span></a></div>' . "\n";
            if (count($s['frames']) > 1) {
                $out .= '    <div class="studio-subtabs" role="tablist" aria-label="' . $h($s['label']) . ' pages">';
                foreach ($s['frames'] as $i => $f) $out .= '<button class="subtab' . ($i === 0 ? ' active' : '') . '" role="tab" aria-selected="' . ($i === 0 ? 'true' : 'false') . '" data-frame-tab="' . $h($id) . '" data-frame-key="' . $h($f['key']) . '">' . $h($f['label']) . '</button>';
                $out .= "</div>\n";
            }
            $out .= '    <iframe class="studio-frame-page" data-frame-for="' . $h($id) . '" title="' . $h($s['label']) . '" loading="lazy"></iframe>' . "\n"
                  . "  </main>\n";
        }
        return $out;
    }

    /** The sections in sidebar order, grouped under their headings (in GROUPS order). */
    public static function groups(bool $navOnly = false): array
    {
        $g = array_fill_keys(self::GROUPS, []);
        foreach (self::all() as $s) { if ($navOnly && !empty($s['parent'])) continue; $g[$s['group']][] = $s; }
        return array_filter($g);
    }

    /** The sidebar, drawn. Every value is ours, but escaped all the same. */
    public static function navHtml(): string
    {
        $h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $out = '';
        $first = true;
        foreach (self::groups(true) as $group => $items) {
            $out .= '      <div class="nav-group">' . "\n";
            $fold = in_array($group, self::FOLDED, true);
            $gid = 'navg-' . strtolower((string) preg_replace('/[^a-z0-9]+/i', '-', $group));
            /* A folded group's heading is its button; the screens under it stay
               in the page (so search and links still find them), just closed. */
            if ($fold) $out .= '        <button type="button" class="nav-group-h nav-fold" aria-expanded="false" aria-controls="' . $h($gid) . '">' . $h($group) . '<span class="nav-fold-ico" aria-hidden="true"></span></button>' . "\n"
                             . '        <div class="nav-group-items" id="' . $h($gid) . '" hidden>' . "\n";
            elseif ($group !== '') $out .= '        <p class="nav-group-h">' . $h($group) . '</p>' . "\n";
            foreach ($items as $s) {
                $on = $first; $first = false;
                $badge = $s['badge'] ? '<span class="' . $h($s['badge']['class']) . '" id="' . $h($s['badge']['id']) . '" hidden>' . $h($s['badge']['text']) . '</span>' : '';
                $out .= '        <button class="tab' . ($on ? ' active' : '') . '" data-tab="' . $h($s['id']) . '"' . ($on ? ' aria-current="page"' : '') . '>'
                      . '<svg class="t-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $s['icon'] . '</svg>'
                      . '<span>' . $h($s['label']) . '</span>' . $badge . '</button>' . "\n";
            }
            if ($fold) $out .= '        </div>' . "\n";
            $out .= '      </div>' . "\n";
        }
        return $out;
    }
}
