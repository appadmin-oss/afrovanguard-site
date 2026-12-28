<?php
/**
 * lib/AvRules.php — the Afrovanguard rules engine.
 *
 * The accountability system is governed by numbers that belong to Afrovanguard's
 * leadership, not to a developer: how often mentors must meet, how many misses
 * trigger an escalation, what "active mentee" means, what earns Level B. The
 * concept report is explicit about who owns them:
 *
 *   "AI should not invent Afrovanguard's constitution. Afrovanguard defines the
 *    rules. AI enforces and monitors them."
 *
 * So every such number lives here as DATA, editable in the Studio, and is read
 * at runtime — never frozen into a `const`. What stays in code is the *registry*:
 * each rule's type, bounds, group and documented default. That is a schema, not
 * a policy, and it is what lets the Studio render an editor and reject nonsense
 * (a cadence of -3 days, an escalation ladder of 0 steps) before it reaches the
 * engine.
 *
 * Resolution order, most specific first:
 *
 *   1. the DB override      (av_rules — what leadership set in the Studio)
 *   2. Config               (a config.php constant or AV_* env var, same key)
 *   3. the declared default (DEFS below)
 *
 * Step 2 is what makes this additive: a deployment already setting AV_* keeps
 * working untouched, and the Studio simply takes precedence once used.
 *
 * Reads are hot (the daily sweep asks for the same rules for every member), so
 * the whole set is memoised per request and cached in meta with a version stamp
 * bumped on write. Every read is fail-safe: a broken DB yields declared
 * defaults, never an exception into the request.
 */
declare(strict_types=1);

final class AvRules
{
    private const META_VER = 'av_rules_ver';
    private const EV_CHANGED = 'rules.changed';

    /** @var array<string,array<string,mixed>>|null memoised resolved values */
    private static ?array $memo = null;
    private static bool $ready = false;

    /**
     * The rule registry: key => [type, default, label, group, help, min, max, options].
     *
     * `type` is one of int | bool | str | enum | csv. `min`/`max` bound ints.
     * `options` enumerates enum values. Keys are dotted and grouped by subsystem
     * so the Studio can render sections without extra configuration.
     */
    private const DEFS = [
        /* ── Mentorship cadence & reminders (report §13, §27) ── */
        'mentorship.cadence_days' => [
            'type' => 'int', 'default' => 7, 'min' => 1, 'max' => 90, 'group' => 'Mentorship',
            'label' => 'Required meeting cadence (days)',
            'help'  => 'How often an active mentor and mentee are expected to meet. The report assumes weekly; set what Afrovanguard actually requires.',
        ],
        'mentorship.reminder_lead_hours' => [
            'type' => 'int', 'default' => 24, 'min' => 1, 'max' => 336, 'group' => 'Mentorship',
            'label' => 'Reminder lead time (hours)',
            'help'  => 'How far ahead of a due meeting the reminder goes out.',
        ],
        /* Who a mentor is told to go to. A name in the source is a person who
           has left by the time somebody needs them, and an .env edit needs a
           file manager; this is the one that can be changed from the Studio by
           whoever notices the handover first. */
        'mentorship.coordinator_name' => [
            'type' => 'str', 'default' => '', 'max' => 80, 'group' => 'Mentorship',
            'label' => 'Mentorship coordinator',
            'help'  => 'The name mentors are pointed at on Support and in the portal’s messages — their first name is used. Leave blank to say “your coordinator”. Overrides the MENTOR_COORDINATOR setting.',
        ],
        'mentorship.inactive_days' => [
            'type' => 'int', 'default' => 21, 'min' => 2, 'max' => 365, 'group' => 'Mentorship',
            'label' => 'Inactivity threshold (days)',
            'help'  => 'A pairing with no session for this long counts as inactive.',
        ],
        'mentorship.active_mentee_requires_days' => [
            'type' => 'int', 'default' => 30, 'min' => 7, 'max' => 365, 'group' => 'Mentorship',
            'label' => 'An "active" mentee has met within (days)',
            'help'  => 'The report\'s §4A test: a mentee only counts as active if the relationship is really running. This is that window.',
        ],

        /* ── Circles of Influence (lib/Circles.php, ADR 0013) ── */
        'circles.size' => [
            'type' => 'int', 'default' => 5, 'min' => 2, 'max' => 12, 'group' => 'Mentorship',
            'label' => 'Vanguards in a circle',
            'help'  => 'Seats in a Circle of Influence, not counting the Circle Lead. The framework says five.',
        ],
        'circles.lead_level_gap' => [
            'type' => 'int', 'default' => 1, 'min' => 0, 'max' => 6, 'group' => 'Mentorship',
            'label' => 'Levels a Circle Lead must be above the members',
            'help'  => 'For a circle opened for one level: its Lead must be at least this many levels above it. Circles for every level have no level rule (ADR 0132).',
        ],
        'circles.reach_below' => [
            'type' => 'int', 'default' => 2, 'min' => 0, 'max' => 6, 'group' => 'Mentorship',
            'label' => 'Levels below its own a circle also takes',
            'help'  => 'A circle opened for one level also takes members up to this many levels below it. Circles for every level take anyone (ADR 0132).',
        ],
        'circles.generational' => [
            'type' => 'int', 'default' => 1, 'min' => 0, 'max' => 1, 'group' => 'Mentorship',
            'label' => 'The site forms circles, generation by generation (1 on, 0 off)',
            'help'  => 'On: once a day the site places everyone waiting, oldest account first, and every circle member leads the next generation. Members cannot open or ask to join circles (ADR 0141).',
        ],
        'circles.register_auto' => [
            'type' => 'int', 'default' => 1, 'min' => 0, 'max' => 1, 'group' => 'Mentorship',
            'label' => 'The site loads the COI register by itself (1 on, 0 off)',
            'help'  => 'On: the first daily run loads the founding circles, COI 001 to 009, placing names that match one account exactly. Staff choose the rest and load again. Off: nothing forms until staff load it (ADR 0142).',
        ],
        'circles.lead_missed_limit' => [
            'type' => 'int', 'default' => 3, 'min' => 0, 'max' => 6, 'group' => 'Mentorship',
            'label' => 'Half-months with no session before a circle gets a new Lead',
            'help'  => 'Circles meet at least twice a month. After this many half-months in a row with no session held, the circle passes to its most consistent member. The Lead is warned one half-month earlier. 0 turns this off (ADR 0141).',
        ],
        'circles.max_led' => [
            'type' => 'int', 'default' => 1, 'min' => 1, 'max' => 10, 'group' => 'Mentorship',
            'label' => 'Circles one person may lead',
            'help'  => 'How many open circles one Circle Lead may lead at once.',
        ],
        'circles.one_circle_per_member' => [
            'type' => 'bool', 'default' => true, 'group' => 'Mentorship',
            'label' => 'A Vanguard sits in one circle at a time',
            'help'  => 'On: a member must leave their circle, or withdraw a request, before asking to join another.',
        ],
        'circles.session_minutes' => [
            'type' => 'int', 'default' => 60, 'min' => 15, 'max' => 240, 'group' => 'Mentorship',
            'label' => 'Influence Session length (minutes)',
            'help'  => 'The default length of a circle\'s weekly Influence Session. The framework recommends 60 minutes for six people.',
        ],
        'circles.nudge_after_days' => [
            'type' => 'int', 'default' => 3, 'min' => 1, 'max' => 6, 'group' => 'Mentorship',
            'label' => 'Days before the partner check-in reminder',
            'help'  => 'How many days after a session each member is reminded to check in on their COI partner\'s commitment, if nobody has yet. Sent once per session.',
        ],

        /* ── Relationship health (report §15) ── */
        'health.amber_attendance_pct' => [
            'type' => 'int', 'default' => 70, 'min' => 0, 'max' => 100, 'group' => 'Health',
            'label' => 'Amber below attendance (%)',
            'help'  => 'Attendance rate under this puts a relationship in Amber.',
        ],
        'health.red_attendance_pct' => [
            'type' => 'int', 'default' => 40, 'min' => 0, 'max' => 100, 'group' => 'Health',
            'label' => 'Red below attendance (%)',
            'help'  => 'Attendance rate under this puts a relationship in Red. Must be below the Amber threshold.',
        ],
        'health.red_missed_streak' => [
            'type' => 'int', 'default' => 3, 'min' => 1, 'max' => 20, 'group' => 'Health',
            'label' => 'Red after consecutive misses',
            'help'  => 'Consecutive missed meetings that force Red regardless of the overall rate.',
        ],

        /* ── Escalation ladder (report §14) ── */
        'escalation.steps' => [
            'type' => 'int', 'default' => 3, 'min' => 1, 'max' => 10, 'group' => 'Escalation',
            'label' => 'Steps before leadership is involved',
            'help'  => 'Misses handled between the pair before the chain above them is told. The report\'s ladder is 3: gentle, firm, escalate.',
        ],
        'escalation.notify_chain' => [
            'type' => 'bool', 'default' => true, 'group' => 'Escalation',
            'label' => 'Notify the mentor\'s own mentor',
            'help'  => 'On the final step, inform the next level up (Mentor → Mentor\'s leader).',
        ],
        'escalation.cooldown_days' => [
            'type' => 'int', 'default' => 7, 'min' => 1, 'max' => 90, 'group' => 'Escalation',
            'label' => 'Cooldown between escalations (days)',
            'help'  => 'Minimum gap between two escalations on the same relationship, so a quiet month cannot produce a pile of notices.',
        ],
        'escalation.tone' => [
            'type' => 'enum', 'default' => 'supportive', 'group' => 'Escalation',
            'options' => ['supportive', 'neutral', 'firm'],
            'label' => 'Notification tone',
            'help'  => 'The report is emphatic that escalation is early intervention, not punishment (§14). This shapes the wording the AI uses.',
        ],

        /* ── The O–G leadership ladder (report §4, §17, §20) ── */
        'levels.ladder' => [
            // Ladder codes are concatenated into DDL defaults and rendered as
            // badges, so they are restricted to short alphanumerics rather than
            // arbitrary text.
            'type' => 'csv', 'default' => 'O,A,B,C,D,E,F,G', 'group' => 'Levels',
            'item_pattern' => '/^[A-Za-z0-9]{1,4}$/', 'item_hint' => 'short codes (letters or digits, up to 4 characters)',
            'label' => 'Level ladder (in order)',
            'help'  => 'The progression, lowest first. The report proposes O→G; a shorter ladder is valid if leadership prefers one.',
        ],
        'levels.active_mentees_for_a' => [
            'type' => 'int', 'default' => 2, 'min' => 1, 'max' => 20, 'group' => 'Levels',
            'label' => 'Active mentees required for Level A',
            'help'  => 'Counted as ACTIVE mentees, not names on a list (§4A, §17).',
        ],
        'levels.require_multiplication' => [
            'type' => 'bool', 'default' => true, 'group' => 'Levels',
            'label' => 'Levels above A require multiplication',
            'help'  => 'On: advancement past A needs mentees who are themselves mentoring — the report\'s core principle. Off: levels above A are pure leadership grants.',
        ],
        'levels.min_days_at_level' => [
            'type' => 'int', 'default' => 90, 'min' => 0, 'max' => 1095, 'group' => 'Levels',
            'label' => 'Minimum time at a level (days)',
            'help'  => 'Tenure floor before the next level can be recommended (§27 "define minimum duration").',
        ],
        'levels.min_attendance_pct' => [
            'type' => 'int', 'default' => 85, 'min' => 0, 'max' => 100, 'group' => 'Levels',
            'label' => 'Minimum meeting consistency (%)',
            'help'  => 'Meeting consistency required for a promotion recommendation (§20 uses 85%).',
        ],
        'levels.min_commitment_pct' => [
            'type' => 'int', 'default' => 90, 'min' => 0, 'max' => 100, 'group' => 'Levels',
            'label' => 'Minimum commitment completion (%)',
            'help'  => 'Commitment completion required for a promotion recommendation (§20 uses 90%). Enforced once a member has at least 5 settled commitments — below that a percentage is noise, and the recommendation says so rather than judging on one or two.',
        ],

        /* ── The Vanguard Quest (the Pyramid Manual, owner's decisions 22 Oct 2026) ──
           Every rule the manual sets is a switch here; each catalogue action,
           deduction and fine is a switch of its own in QuestRules. */
        'levels.quest_pyramid' => [
            'type' => 'bool', 'default' => true, 'group' => 'Vanguard Quest',
            'label' => 'Promote on the Pyramid Manual\'s floors',
            'help'  => 'On: a level is recommended only when the member has the next level\'s Quest points AND its direct-mentee floor (Pyramid Manual, levels O–G). The other level rules still apply. Recommends only — a person promotes.',
        ],
        'levels.quest_titles' => [
            'type' => 'bool', 'default' => true, 'group' => 'Vanguard Quest',
            'label' => 'Use the manual\'s level titles',
            'help'  => 'On: levels are named as in the Pyramid Manual (Ordinary Member … Grandfather). Off: the older ladder names.',
        ],
        'levels.quest_titles_on_card' => [
            'type' => 'bool', 'default' => false, 'group' => 'Vanguard Quest',
            'label' => 'Print the manual\'s titles on ID cards',
            'help'  => 'Off: the ID card keeps the level names already printed in members\' wallets ("Senior Multiplier"), whatever the screens say. On: new cards print the manual\'s ("Excellent Member"). A card already printed is never reissued for this.',
        ],
        'quest.awards_enabled' => [
            'type' => 'bool', 'default' => true, 'group' => 'Vanguard Quest',
            'label' => 'Awards from the catalogue',
            'help'  => 'Mentors propose awards by picking an action from the priced catalogue (the manual\'s Section 2). Off: no award can be proposed.',
        ],
        'quest.awards_custom' => [
            'type' => 'bool', 'default' => false, 'group' => 'Vanguard Quest',
            'label' => 'Allow a custom award outside the catalogue',
            'help'  => 'On: a mentor may propose "Other" with their own number of points (up to 50), as before the catalogue. Off by default — two mentors pricing one deed differently is what the catalogue ends.',
        ],
        'quest.deductions_enabled' => [
            'type' => 'bool', 'default' => true, 'group' => 'Vanguard Quest',
            'label' => 'Point deductions',
            'help'  => 'Mentors may propose a deduction from the manual\'s penalty table; the committee approves it like an award. Off: no deduction can be proposed.',
        ],
        'quest.monthly_ceiling' => [
            'type' => 'bool', 'default' => true, 'group' => 'Vanguard Quest',
            'label' => 'Monthly point ceiling by level',
            'help'  => 'The manual caps what a member can earn in a month: O–C 499, D–E 999, F–G no cap. On: an award that would pass the ceiling is approved only up to it.',
        ],
        'quest.promotion_monthly_points' => [
            'type' => 'int', 'default' => 150, 'min' => 0, 'max' => 2000, 'group' => 'Vanguard Quest',
            'label' => 'Points needed each month for promotion',
            'help'  => 'Scoring Board §4: a minimum of 150 points a month for three months. 0 switches the check off.',
        ],
        'quest.promotion_months' => [
            'type' => 'int', 'default' => 3, 'min' => 1, 'max' => 12, 'group' => 'Vanguard Quest',
            'label' => '…for how many months',
            'help'  => 'How many recent whole months must each reach the monthly figure above.',
        ],
        'quest.promotion_needs_mentee_promoted' => [
            'type' => 'bool', 'default' => false, 'group' => 'Vanguard Quest',
            'label' => 'Promotion needs a mentee promoted',
            'help'  => 'Scoring Board §4: "at least one mentee promoted". Off by default because, taken literally, nobody could ever leave the first levels; switch it on once the ladder has people on it.',
        ],
        'quest.mentor_reward_on_rise' => [
            'type' => 'bool', 'default' => true, 'group' => 'Vanguard Quest',
            'label' => 'Reward the mentor when a mentee rises',
            'help'  => 'When a promotion is confirmed, the mentee\'s mentor receives the catalogue\'s "mentee rises" award (+50), once per mentee per level.',
        ],
        'quest.demotion_suggestions' => [
            'type' => 'bool', 'default' => true, 'group' => 'Vanguard Quest',
            'label' => 'Suggest demotions',
            'help'  => 'The manual\'s "loss of current level" is raised as a suggestion for the committee — never applied. Off: no suggestions are raised.',
        ],
        'quest.inactive_days' => [
            'type' => 'int', 'default' => 30, 'min' => 7, 'max' => 365, 'group' => 'Vanguard Quest',
            'label' => 'Inactive after (days)',
            'help'  => 'Scoring Board §3: inactivity for 30 days. No session, no grant and no gate sign-in for this long counts as inactive.',
        ],
        'quest.money_enabled' => [
            'type' => 'bool', 'default' => false, 'group' => 'Vanguard Quest',
            'label' => 'Monthly points-to-naira reconciliation',
            'help'  => 'Section 3: points are monetised by income bracket and offset against the month\'s fines. Leave OFF until the brackets and the value of a point are set on the Quest desk.',
        ],
        'quest.money_settle_days' => [
            'type' => 'int', 'default' => 14, 'min' => 1, 'max' => 90, 'group' => 'Vanguard Quest',
            'label' => 'Days to settle a balance',
            'help'  => 'Section 3.5: the balance is paid within two weeks.',
        ],
        'quest.money_overdue_fine' => [
            'type' => 'int', 'default' => 2000, 'min' => 0, 'max' => 100000, 'group' => 'Vanguard Quest',
            'label' => 'Overdue balance fine (₦)',
            'help'  => 'Section 3.6: an unsettled balance brings a one-week suspension and ₦2,000 more. Both are suggested to the committee, not imposed. 0 switches the fine off.',
        ],
        'quest.reward_pool_pct' => [
            'type' => 'int', 'default' => 0, 'min' => 0, 'max' => 100, 'group' => 'Vanguard Quest',
            'label' => 'Reward Pool share of fines (%)',
            'help'  => 'Section 3.8: "a percentage of all collected fines is reserved for the Reward Pool". The manual does not say how much; 0 until leadership does.',
        ],
        'quest.self_report' => [
            'type' => 'bool', 'default' => true, 'group' => 'Vanguard Quest',
            'label' => 'Members may report themselves',
            'help'  => 'A member reports a fine or a deduction against their own record, from the catalogue. It is decided like any other case, by somebody else.',
        ],
        'quest.notice_days' => [
            'type' => 'int', 'default' => 2, 'min' => 0, 'max' => 14, 'group' => 'Vanguard Quest',
            'label' => 'Days a member has to answer a fine',
            'help'  => 'A proposed fine or deduction is put to the member like a bill: they accept it or give their side. The committee may not approve it before they answer or this many days pass; it may always reject. At least 1 day, whatever is set here.',
        ],
        'quest.appeal_days' => [
            'type' => 'int', 'default' => 14, 'min' => 1, 'max' => 90, 'group' => 'Vanguard Quest',
            'label' => 'Days to appeal',
            'help'  => 'How long after the decision an appeal may be lodged. At least 7 days, whatever is set here; appeals cannot be switched off.',
        ],
        'quest.ai_advisor' => [
            'type' => 'bool', 'default' => true, 'group' => 'Vanguard Quest',
            'label' => 'AI advisor on the catalogue',
            'help'  => 'Reads how the catalogue is actually used and proposes changes — prices, gaps, retirements. Proposals only: a person applies them.',
        ],

        /* ── Commitments (report §11, §39.2) ── */
        'commitments.default_due_days' => [
            'type' => 'int', 'default' => 7, 'min' => 1, 'max' => 180, 'group' => 'Commitments',
            'label' => 'Default deadline (days)',
            'help'  => 'Deadline given to an action item the meeting did not date.',
        ],
        'commitments.overdue_grace_days' => [
            'type' => 'int', 'default' => 1, 'min' => 0, 'max' => 30, 'group' => 'Commitments',
            'label' => 'Grace before "overdue" (days)',
            'help'  => 'How long past its deadline a commitment waits before it is chased.',
        ],
        'commitments.require_miss_reason' => [
            'type' => 'bool', 'default' => true, 'group' => 'Commitments',
            'label' => 'Ask why, on a miss',
            'help'  => 'Implements the report\'s §13 step 5 — "What did you fail to accomplish? Why?"',
        ],
        'commitments.auto_assign_owner' => [
            'type' => 'bool', 'default' => false, 'group' => 'Commitments',
            'label' => 'Assign owners without confirmation',
            'help'  => 'Leave OFF. The AI matches an action item\'s owner NAME to a member; silently assigning work to the wrong person is worse than no automation. Off means the chair confirms.',
        ],

        /* ── Meetings (report §7–10) ── */
        'meetings.ai_agenda' => [
            'type' => 'bool', 'default' => true, 'group' => 'Meetings',
            'label' => 'Propose agendas with AI',
            'help'  => 'Draft an agenda for a meeting that has none, from prior minutes and open commitments. Always a draft for the chair to approve (§7).',
        ],
        'meetings.warn_minutes' => [
            'type' => 'csv', 'default' => '20,10,5', 'group' => 'Meetings',
            'label' => 'Time warnings (minutes remaining)',
            'help'  => 'When to warn that a meeting is nearing its scheduled end (§10). The report calls these configurable.',
        ],
        'meetings.ai_notetaker' => [
            'type' => 'bool', 'default' => true, 'group' => 'Meetings',
            'label' => 'Allow the AI notetaker in meetings',
            'help'  => 'Master switch for the notetaker that joins a Google Meet to capture the transcript. Off, no bot can be sent — on demand or otherwise — and meetings fall back to Google\'s own transcript or a pasted one.',
        ],
        'meetings.bot_on_demand' => [
            'type' => 'bool', 'default' => true, 'group' => 'Meetings',
            'label' => 'Let participants add the AI mid-meeting',
            'help'  => 'When on, anyone in a meeting can send the notetaker in from the portal without having ticked auto-record when it was scheduled. Off, only meetings scheduled with recording get it.',
        ],
        'meetings.bot_join_lead_min' => [
            'type' => 'int', 'default' => 2, 'min' => 0, 'max' => 60, 'group' => 'Meetings',
            'label' => 'Notetaker joins this many minutes early',
            'help'  => 'How far ahead of the start time the bot is asked to join, so it is already present when the first person arrives.',
        ],
        'meetings.bot_announce' => [
            'type' => 'bool', 'default' => true, 'group' => 'Meetings',
            'label' => 'Announce the notetaker to participants',
            'help'  => 'Keep this ON. The bot appears in the participant list by name, but people deserve to be told in the invite that a meeting is being transcribed, not to discover it. Turning this off does not hide the bot — it only removes the notice.',
        ],
        'meetings.transcript_char_limit' => [
            'type' => 'int', 'default' => 20000, 'min' => 1000, 'max' => 200000, 'group' => 'Meetings',
            'label' => 'Transcript characters sent for summarising',
            'help'  => 'How much of a raw transcript reaches the model when minutes are written. Longer costs more per meeting; too short and the model never sees the end of the discussion, where the decisions usually are.',
        ],

        /* ── The AI itself (report §23) ── */
        'ai.enabled' => [
            'type' => 'bool', 'default' => true, 'group' => 'AI',
            'label' => 'AI assistance enabled',
            'help'  => 'Master switch. Off, the engine still tracks and reminds deterministically — it just stops calling a model.',
        ],
        'academy.coach' => [
            'type' => 'bool', 'default' => false, 'group' => 'AI',
            'label' => 'Academy study coach',
            'help'  => 'A learner can ask about the lesson in front of them and get an answer drawn from that lesson. It answers from the lesson text only, says so when the lesson does not cover the question, and points at the discussion where a person is. It never marks work, gives a score, or says anything about a certificate. Off until somebody has read a few of its answers.',
        ],
        'ai.character_scores' => [
            'type' => 'bool', 'default' => false, 'group' => 'AI',
            'label' => 'Allow a numeric character score',
            'help'  => 'Leave OFF. The report\'s §3A is explicit that character must not be reduced to a number; the scorecard shows behavioural evidence instead.',
        ],
        'ai.tone' => [
            'pending' => 'assistant tone',
            'type' => 'enum', 'default' => 'warm', 'group' => 'AI',
            'options' => ['warm', 'neutral', 'formal'],
            'label' => 'Assistant tone',
            'help'  => 'How the assistants address members.',
        ],

        /* ── Tools, skills and the web ── */
        'ai.tools' => [
            'type' => 'bool', 'default' => true, 'group' => 'AI',
            'label' => 'Let the AI use tools',
            'help'  => 'When on, the assistant can look things up for itself — a member\'s mentorship record, the live rules, the doctrine — instead of answering from whatever was pasted into the prompt. Off, it can only reason about what it is given.',
        ],
        'ai.web_access' => [
            'type' => 'bool', 'default' => false, 'group' => 'AI',
            'label' => 'Let the AI search and read the web',
            'help'  => 'Ships OFF, deliberately. Reading a page needs no API key, so leaving this on by default would put arbitrary web fetching into every deployment the moment it updated. Turn it on when you want the AI to research and propose new doctrine — and note that search additionally needs a provider key.',
        ],
        'ai.self_improve' => [
            'type' => 'bool', 'default' => true, 'group' => 'AI',
            'label' => 'Let the AI propose changes to itself',
            'help'  => 'When on, the assistant can file proposals to add doctrine, adjust a rule or rewrite one of its own prompts. A proposal never takes effect on its own — an administrator approves or rejects it in Rules & AI → Proposals. Off, the AI can read its configuration but not suggest changes to it.',
        ],
        'ai.max_tool_turns' => [
            'type' => 'int', 'default' => 6, 'min' => 1, 'max' => 20, 'group' => 'AI',
            'label' => 'Maximum tool round-trips per request',
            'help'  => 'How many times the AI may call a tool and think again before it must answer. This is a cost and latency ceiling as much as a safety one — each round-trip is another model call.',
        ],

        /* ── The Google Chat task bot (see lib/ChatBot) ── */
        'chat.enabled' => [
            'type' => 'bool', 'default' => true, 'group' => 'AI',
            'label' => 'Record tasks from Google Chat',
            'help'  => 'When on, the Chat app turns "Bode to submit the report by Friday" into a tracked commitment on the same board as meeting minutes. It still needs AV_CHAT_AUDIENCE set in System — without that it refuses every request rather than accepting an unverified one.',
        ],
        'chat.allowed_spaces' => [
            'type' => 'csv', 'default' => '', 'allow_empty' => true, 'group' => 'AI',
            'label' => 'Restrict the bot to these Chat spaces',
            'help'  => 'Blank — the default — means any space the app has been added to. That is usually right, because the real gate is that the sender must match a member account. Fill this in (space ids like spaces/AAAA…) only if the app is in rooms that include people outside the organisation.',
        ],

        /* ── Which model answers which job (see lib/AvRouter) ── */
        'ai.route_reason' => [
            'type' => 'csv', 'default' => 'openai,anthropic,gemini,groq', 'group' => 'AI',
            'item_pattern' => '/^[a-z][a-z0-9_]{1,23}$/',
            'label' => 'Routing — work that needs judgement',
            'help'  => 'Ranked providers for briefs, promotion reviews, agenda drafts and minutes. Each is tried in turn until one answers. Names: openai, anthropic, gemini, groq, openrouter, together, deepseek, cerebras, local. A provider with no API key configured is skipped, so listing one costs nothing.',
        ],
        'ai.route_bulk' => [
            'type' => 'csv', 'default' => 'groq,gemini,openai,anthropic', 'group' => 'AI',
            'item_pattern' => '/^[a-z][a-z0-9_]{1,23}$/',
            'label' => 'Routing — high-volume, low-stakes work',
            'help'  => 'Ranked providers for reminder wording, classifications and short summaries. This is the cheap tier: the work is read in three seconds and a frontier model adds nothing to it. Ships pointing at Groq first because it is fast and free at this volume.',
        ],
        'ai.route_tools' => [
            'type' => 'csv', 'default' => 'openai,anthropic,gemini', 'group' => 'AI',
            'item_pattern' => '/^[a-z][a-z0-9_]{1,23}$/',
            'label' => 'Routing — the tool-using assistant',
            'help'  => 'Ranked providers for the assistant that can look things up for itself. Only these three have tool loops implemented; the support-tier endpoints are completion-only, so naming one here has no effect.',
        ],
        'ai.fallback' => [
            'type' => 'bool', 'default' => true, 'group' => 'AI',
            'label' => 'Fall through to the next provider on failure',
            'help'  => 'On, a provider outage is invisible — the next one in the list answers. Off, a failed call fails, which is what you want while you are diagnosing one provider and do not want another quietly covering for it.',
        ],

        'ai.max_tokens' => [
            'type' => 'int', 'default' => 2048, 'min' => 256, 'max' => 8192, 'group' => 'AI',
            'label' => 'Maximum tokens per AI response',
            'help'  => 'The output ceiling for one model call. Higher costs more and allows longer answers; too low and a reply is cut off mid-sentence, or a tool call is cut off mid-argument. 2048 is roughly 1,500 words.',
        ],

        /* ── Attendance at the CACENTRE gate (lib/GateAttendance.php) ──
           The gate records who came in and when, and how late by the desk's
           calendar. What that MEANS for a member — a fine, an absence, a pass
           withheld — is Afrovanguard's to decide, so it is decided here. Every
           consequence that costs money is off until somebody sets a figure. */
        'gate.programme_days' => [
            'type' => 'csv', 'default' => 'mon,tue,wed,thu,fri', 'group' => 'Attendance',
            'item_pattern' => '/^(mon|tue|wed|thu|fri|sat|sun)$/',
            'label' => 'Programme days',
            'help'  => 'The days an NGV participant is expected in. Only these can be marked absent. Three-letter days, comma-separated.',
        ],
        /* Lateness: Afrovanguard's own time, the way NGG has its own. The gate
           asks the issuer how to judge each person (GateAttendance::
           punctualityFor) and grades the scan by that, so the desk shows what
           Afrovanguard records — not the location's opening hours. */
        'gate.lateness_on' => [
            'type' => 'bool', 'default' => true, 'group' => 'Attendance',
            'label' => 'Record lateness',
            'help'  => 'On: a member who checks in after their resumption time plus the grace minutes is recorded late, by how many minutes. Off: everybody who comes in is on time.',
        ],
        'gate.resumption_ngv' => [
            'type' => 'time', 'default' => '07:00', 'group' => 'Attendance',
            'label' => 'Resumption time — NextGen Vanguard',
            'help'  => 'When an active NGV participant is due in on a programme day. The spreadsheet system used 07:00.',
        ],
        'gate.resumption_member' => [
            'type' => 'time', 'default' => '09:00', 'group' => 'Attendance',
            'label' => 'Resumption time — other members',
            'help'  => 'When every other member is due in, on a day their centre meets.',
        ],
        'gate.grace_minutes' => [
            'type' => 'int', 'default' => 10, 'min' => 0, 'max' => 180, 'group' => 'Attendance',
            'label' => 'Grace (minutes)',
            'help'  => 'How long after the resumption time somebody is still on time. Late is measured from the resumption time itself, as NGG measures it.',
        ],
        'gate.holidays' => [
            // No holidays is a real answer: without this, a list set once could never be emptied again.
            'type' => 'csv', 'default' => '', 'group' => 'Attendance', 'allow_empty' => true,
            'item_pattern' => '/^\d{4}-\d{2}-\d{2}$/',
            'label' => 'Holidays',
            'help'  => 'Dates (YYYY-MM-DD) nobody is expected in. Nobody is marked absent or fined on them.',
        ],
        'tasks.auto_assign_hours' => [
            'type' => 'int', 'default' => 24, 'min' => 0, 'max' => 720, 'group' => 'Tasks',
            'label' => 'Assign unclaimed pool tasks after (hours)',
            'help'  => 'A task left in the shared pool this long goes to the person whose role, course, centre and project fit it best, with the lightest open load (AI picks from that shortlist when it is configured). They are told, and can hand it back to the pool. 0: never — suggestions only.',
        ],
        'tasks.cac_onsite_gate_days' => [
            'type' => 'int', 'default' => 3, 'min' => 0, 'max' => 14, 'group' => 'Tasks',
            'label' => 'CACENTRE on-site: gate days in two weeks',
            'help'  => 'Only people who work at CACENTRE day to day get CACENTRE tasks. Somebody the CACENTRE gate let in on this many different days in the last 14 counts as on site, unless staff say otherwise in the Studio. 0: staff decide alone.',
        ],
        'tasks.due_reminders' => [
            'type' => 'bool', 'default' => true, 'group' => 'Tasks',
            'label' => 'Remind people of task dates',
            'help'  => 'Two days before a task is due, on the day, and the day after it is missed, its holder gets one reminder each. Members can switch the email off under Reminders; the bell always rings.',
        ],
        'tasks.from_goals' => [
            'type' => 'bool', 'default' => true, 'group' => 'Tasks',
            'label' => 'Draw tasks from goals',
            'help'  => 'An open goal with nothing open under it is broken into steps (by AI when it is configured), and each step goes to whoever fits it best. With no AI, its author is given one task: agree the next step. Its progress then follows its tasks.',
        ],
        'tasks.goal_replan_days' => [
            'type' => 'int', 'default' => 7, 'min' => 1, 'max' => 90, 'group' => 'Tasks',
            'label' => 'Plan a goal again after (days)',
            'help'  => 'A goal whose steps were removed is planned again after this long. A goal whose steps are all done is planned again the next day.',
        ],
        'tasks.daily_report' => [
            'type' => 'bool', 'default' => true, 'group' => 'Tasks',
            'label' => 'Daily task report',
            'help'  => 'Each evening, coordinators and admins get the day\'s tasks in three lists — done, undone (overdue first) and unclaimed — in the portal and by email. Also on the Tasks page at any time.',
        ],
        'tasks.daily_report_hour' => [
            'type' => 'int', 'default' => 18, 'min' => 0, 'max' => 23, 'group' => 'Tasks',
            'label' => 'Daily task report: hour it is sent (Lagos time)',
            'help'  => 'The report goes out at the first cron run after this hour, once a day.',
        ],
        'tasks.todo_popup' => [
            'type' => 'bool', 'default' => true, 'group' => 'Tasks',
            'label' => 'To-do pop-up',
            'help'  => 'On the portal and the Volunteer dashboard, a pop-up with what is due today, what was just assigned, this week at CACENTRE, and pool tasks that fit the member. Off: the Tasks screen only.',
        ],
        'gate.mark_absent' => [
            'type' => 'bool', 'default' => false, 'group' => 'Attendance',
            'label' => 'Mark absences',
            'help'  => 'After each programme day, an active NGV participant with no passage and no approved excuse is marked absent. Off: absences are not recorded at all, and attendance rates count only the days somebody came.',
        ],
        'gate.late_fine' => [
            'type' => 'int', 'default' => 0, 'min' => 0, 'max' => 100000, 'group' => 'Attendance',
            'label' => 'Late fine (₦)',
            'help'  => 'Charged to an NGV participant’s account, once per day, when the gate records them late. 0 charges nothing. The spreadsheet system charged ₦1,000.',
        ],
        'gate.late_fine_probation' => [
            'type' => 'int', 'default' => 0, 'min' => 0, 'max' => 100000, 'group' => 'Attendance',
            'label' => 'Late fine on probation (₦)',
            'help'  => 'Charged instead of the late fine to a participant on probation. 0 uses the ordinary late fine. The spreadsheet system charged ₦10,000.',
        ],
        'cards.photo_enhance' => [
            'type' => 'bool', 'default' => true, 'group' => 'Member cards',
            'label' => 'Improve card photos',
            'help'  => 'With Cloudinary set up, card photos are delivered through its automatic improvement (light, contrast, colour). Off: the photo prints as uploaded.',
        ],
        'cards.photo_bg_removal' => [
            'type' => 'bool', 'default' => false, 'group' => 'Member cards',
            'label' => 'Remove card photo backgrounds',
            'help'  => 'With Cloudinary set up, the member is cut out and stands on the card’s gold, as the design shows. A Cloudinary add-on that uses credits.',
        ],
        'gate.fine_phone_signin' => [
            'type' => 'bool', 'default' => false, 'group' => 'Attendance',
            'label' => 'Fine signing in with the phone',
            'help'  => 'A member who has a printed card and comes in on the phone pass has left the card at home. They are charged the Fines desk’s “Uniform or ID card” amount, once per day. NGV participants only, like every gate fine. Off until somebody decides to switch it on: a fine nobody chose should not be charged.',
        ],
        'gate.probation_levels' => [
            'type' => 'csv', 'default' => 'none', 'group' => 'Attendance',
            'item_pattern' => '/^([A-Z]|none)$/',
            'label' => 'Levels on probation',
            'help'  => 'Members at these levels count as on probation (and pay the probation late fine), as well as anyone put on probation by a confirmed case. none, the default, means only those: probation is a sanction, decided with notice and an appeal, not where a new member starts. O would put every member never promoted past the first level on probation, as the old spreadsheet did.',
        ],
        'gate.points_on_time' => [
            'type' => 'int', 'default' => 5, 'min' => 0, 'max' => 1000, 'group' => 'Attendance',
            'label' => 'Points for arriving on time',
            'help'  => 'Once per programme day. 0 turns it off.',
        ],
        'gate.points_streak3' => [
            'type' => 'int', 'default' => 15, 'min' => 0, 'max' => 1000, 'group' => 'Attendance',
            'label' => 'Points for three programme days on time in a row',
            'help'  => 'Once per run. An excused day does not break a run; a late or missed one does.',
        ],
        'gate.points_streak5' => [
            'type' => 'int', 'default' => 30, 'min' => 0, 'max' => 1000, 'group' => 'Attendance',
            'label' => 'Points for five programme days on time in a row',
            'help'  => 'Once per run, on top of the three-day points.',
        ],
        'gate.points_birthday' => [
            'type' => 'int', 'default' => 50, 'min' => 0, 'max' => 1000, 'group' => 'Attendance',
            'label' => 'Points for coming in on your birthday',
            'help'  => 'Once a year, for a member who has given their birthday. On time or not.',
        ],
        'gate.points_perfect_week' => [
            'type' => 'int', 'default' => 30, 'min' => 0, 'max' => 1000, 'group' => 'Attendance',
            'label' => 'Points for a perfect week',
            'help'  => 'Every programme day of a week on time (excused days aside). Once per week.',
        ],
        'gate.absent_fine' => [
            'type' => 'int', 'default' => 0, 'min' => 0, 'max' => 100000, 'group' => 'Attendance',
            'label' => 'Absence fine (₦)',
            'help'  => 'Charged when a day is marked absent (needs Mark absences on). Excusing the day afterwards voids it. 0 charges nothing. The old rules page said ₦2,000.',
        ],
        'gate.block_overdue_days' => [
            'type' => 'int', 'default' => 0, 'min' => 0, 'max' => 365, 'group' => 'Attendance',
            'label' => 'Withhold the gate pass for fines unpaid this long (days)',
            'help'  => 'A participant with a fine older than this still unpaid gets no new gate pass and their ID card is refused, until it is paid or waived. 0 never withholds. The spreadsheet system used 14.',
        ],
    ];

    /* ════════════════════════════════════════════════════════════════
       Storage
       ════════════════════════════════════════════════════════════════ */

    /** Idempotently provision the overrides table. Portable across drivers. */
    public static function ensure(): void
    {
        if (self::$ready) return;
        self::$ready = true;
        try {
            $db = Database::pdo();
            Database::execSchema($db, "CREATE TABLE IF NOT EXISTS av_rules (
                rule_key VARCHAR(64) PRIMARY KEY,
                value TEXT NOT NULL DEFAULT '',
                updated_by VARCHAR(191) NOT NULL DEFAULT '',
                updated_at VARCHAR(32) NOT NULL DEFAULT ''
            );");
        } catch (Throwable $e) { error_log('[rules] ensure: ' . $e->getMessage()); }
    }

    /* ════════════════════════════════════════════════════════════════
       Reads
       ════════════════════════════════════════════════════════════════ */

    /** Every rule, resolved: key => value. Memoised per request. */
    public static function all(): array
    {
        if (self::$memo !== null) return self::$memo;

        $overrides = [];
        try {
            self::ensure();
            foreach (Database::pdo()->query('SELECT rule_key, value FROM av_rules') as $r) {
                $overrides[(string) $r['rule_key']] = (string) $r['value'];
            }
        } catch (Throwable $e) { error_log('[rules] load: ' . $e->getMessage()); }

        $out = [];
        foreach (self::DEFS as $key => $def) {
            if (array_key_exists($key, $overrides)) {
                $cast = self::cast($key, $overrides[$key]);
                if ($cast !== null) { $out[$key] = $cast; continue; }
                // A stored value that no longer validates (bounds tightened in a
                // later release) must not poison the engine — fall through.
            }
            $env = self::fromConfig($key);
            $out[$key] = $env ?? $def['default'];
        }
        return self::$memo = $out;
    }

    /**
     * The RAW stored override for a key, or null when there is none.
     *
     * Distinct from get(), which resolves through config and defaults. Callers
     * that need to restore prior state — undo, in particular — must use this:
     * recording a resolved value as the "previous" one would turn a default or an
     * env-provided value into a permanent database override on undo.
     */
    public static function rawOverride(string $key): ?string
    {
        try {
            self::ensure();
            $st = Database::pdo()->prepare('SELECT value FROM av_rules WHERE rule_key = ?');
            $st->execute([$key]);
            $v = $st->fetchColumn();
            return $v === false ? null : (string) $v;
        } catch (Throwable $e) { return null; }
    }

    /** Raw stored overrides for many keys at once: key => value (absent = no override). */
    public static function rawOverrides(array $keys = []): array
    {
        $out = [];
        try {
            self::ensure();
            foreach (Database::pdo()->query('SELECT rule_key, value FROM av_rules') as $r) {
                $k = (string) $r['rule_key'];
                if (!$keys || in_array($k, $keys, true)) $out[$k] = (string) $r['value'];
            }
        } catch (Throwable $e) { /* best-effort */ }
        return $out;
    }

    /** One resolved rule value, or the declared default for an unknown key. */
    public static function get(string $key)
    {
        $all = self::all();
        if (array_key_exists($key, $all)) return $all[$key];
        return self::DEFS[$key]['default'] ?? null;
    }

    public static function int(string $key): int { return (int) self::get($key); }
    public static function bool(string $key): bool { return (bool) self::get($key); }
    public static function str(string $key): string { return (string) self::get($key); }

    /** A csv rule as a trimmed, non-empty list. */
    public static function list(string $key): array
    {
        $raw = self::get($key);
        if (is_array($raw)) return $raw;
        $parts = array_map('trim', explode(',', (string) $raw));
        return array_values(array_filter($parts, static fn($p) => $p !== ''));
    }

    /**
     * The Config/env fallback for a rule. Dotted keys map to the AV_ convention:
     * `mentorship.cadence_days` → `AV_MENTORSHIP_CADENCE_DAYS`.
     */
    private static function fromConfig(string $key)
    {
        if (!class_exists('Config')) return null;
        $envKey = 'AV_' . strtoupper(str_replace('.', '_', $key));
        $raw = Config::get($envKey);
        if ($raw === null || $raw === '') return null;
        return self::cast($key, (string) $raw);
    }

    /* ════════════════════════════════════════════════════════════════
       Validation
       ════════════════════════════════════════════════════════════════ */

    /**
     * Coerce a raw string to the rule's declared type, enforcing bounds and
     * options. Returns null when the value is not acceptable — callers treat
     * null as "reject", never as "false" or "zero".
     */
    public static function cast(string $key, string $raw)
    {
        $def = self::DEFS[$key] ?? null;
        if (!$def) return null;
        $raw = trim($raw);

        switch ($def['type']) {
            case 'int':
                if ($raw === '' || !preg_match('/^-?\d+$/', $raw)) return null;
                $n = (int) $raw;
                if (isset($def['min']) && $n < $def['min']) return null;
                if (isset($def['max']) && $n > $def['max']) return null;
                return $n;

            case 'bool':
                $t = strtolower($raw);
                if (in_array($t, ['1', 'true', 'yes', 'on'], true)) return true;
                if (in_array($t, ['0', 'false', 'no', 'off', ''], true)) return false;
                return null;

            case 'enum':
                return in_array($raw, (array) ($def['options'] ?? []), true) ? $raw : null;

            case 'time':
                return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $raw) ? $raw : null;

            case 'csv':
                $parts = array_values(array_filter(array_map('trim', explode(',', $raw)), static fn($p) => $p !== ''));
                // A csv rule whose meaning includes "none" has to be able to say
                // so. Every csv rule until now was a list that must never be
                // empty (the level ladder, the warning marks), so rejecting an
                // empty value was right. `chat.allowed_spaces` is the other
                // shape — a restriction, where blank means "no restriction" —
                // and without this flag an administrator who set it once could
                // never clear it from the Studio again. A one-way door in a
                // settings page is a bug, not a safeguard.
                if (!$parts) return !empty($def['allow_empty']) ? '' : null;
                // Some csv rules feed places where arbitrary text is unsafe or
                // meaningless (ladder codes reach a DDL default and a UI badge),
                // so a rule may constrain its own items.
                $pattern = (string) ($def['item_pattern'] ?? '');
                if ($pattern !== '') {
                    foreach ($parts as $p) { if (!preg_match($pattern, $p)) return null; }
                }
                return implode(',', $parts);

            case 'str':
            default:
                // Free text, but bounded: this reaches a database column and a
                // page, and "no stated limit" is how a settings field becomes
                // a place to paste a document. `max` is the character count.
                return mb_strlen($raw) > (int) ($def['max'] ?? 200) ? null : $raw;
        }
    }

    /**
     * Cross-rule sanity checks — the ones a per-field type cannot catch.
     * Returns a list of human-readable problems ([] when coherent).
     */
    public static function conflicts(?array $set = null): array
    {
        $r = $set ?? self::all();
        $out = [];

        $amber = (int) ($r['health.amber_attendance_pct'] ?? 0);
        $red   = (int) ($r['health.red_attendance_pct'] ?? 0);
        if ($red >= $amber) {
            $out[] = 'Health: the Red attendance threshold (' . $red . '%) must be below Amber (' . $amber . '%), or nothing is ever Amber.';
        }

        $ladder = is_array($r['levels.ladder'] ?? null)
            ? $r['levels.ladder']
            : array_values(array_filter(array_map('trim', explode(',', (string) ($r['levels.ladder'] ?? '')))));
        if (count($ladder) < 2) {
            $out[] = 'Levels: the ladder needs at least two levels.';
        } elseif (count($ladder) !== count(array_unique($ladder))) {
            $out[] = 'Levels: the ladder has duplicate entries.';
        }

        $cadence = (int) ($r['mentorship.cadence_days'] ?? 0);
        $active  = (int) ($r['mentorship.active_mentee_requires_days'] ?? 0);
        if ($cadence > 0 && $active > 0 && $active < $cadence) {
            $out[] = 'Mentorship: the "active mentee" window (' . $active . 'd) is shorter than the required cadence (' . $cadence
                   . 'd), so a pair meeting exactly on schedule would still read as inactive.';
        }

        $inactive = (int) ($r['mentorship.inactive_days'] ?? 0);
        if ($cadence > 0 && $inactive > 0 && $inactive < $cadence) {
            $out[] = 'Mentorship: the inactivity threshold (' . $inactive . 'd) is shorter than the cadence (' . $cadence . 'd), so every pairing is permanently inactive.';
        }

        return $out;
    }

    /* ════════════════════════════════════════════════════════════════
       Writes
       ════════════════════════════════════════════════════════════════ */

    /**
     * Apply a batch of overrides. Validates every value BEFORE writing any, so a
     * partly-invalid submission changes nothing.
     *
     * @param array<string,string> $values raw key => value
     * @return array{ok:bool, saved:int, errors:array<string,string>, conflicts:array}
     */
    public static function save(array $values, string $actor = ''): array
    {
        $errors = [];
        $clean  = [];

        foreach ($values as $key => $raw) {
            $key = (string) $key;
            if (!isset(self::DEFS[$key])) { $errors[$key] = 'Unknown rule.'; continue; }
            $cast = self::cast($key, is_bool($raw) ? ($raw ? '1' : '0') : (string) $raw);
            if ($cast === null) { $errors[$key] = self::expected($key); continue; }
            $clean[$key] = $cast;
        }
        if ($errors) return ['ok' => false, 'saved' => 0, 'errors' => $errors, 'conflicts' => []];

        // Check coherence against what the set would BECOME, not what it is.
        $conflicts = self::conflicts(array_merge(self::all(), $clean));
        if ($conflicts) return ['ok' => false, 'saved' => 0, 'errors' => [], 'conflicts' => $conflicts];

        $saved = 0;
        try {
            self::ensure();
            $db = Database::pdo();
            $now = gmdate('c');
            foreach ($clean as $key => $val) {
                $str = is_bool($val) ? ($val ? '1' : '0') : (string) $val;
                // UPSERT without driver-specific syntax: update, insert if absent.
                $up = $db->prepare('UPDATE av_rules SET value = ?, updated_by = ?, updated_at = ? WHERE rule_key = ?');
                $up->execute([$str, $actor, $now, $key]);
                if ($up->rowCount() === 0) {
                    $ins = $db->prepare('INSERT INTO av_rules (rule_key, value, updated_by, updated_at) VALUES (?,?,?,?)');
                    try { $ins->execute([$key, $str, $actor, $now]); }
                    catch (Throwable $e) {
                        // Lost a race to a concurrent insert — the row exists now.
                        $up->execute([$str, $actor, $now, $key]);
                    }
                }
                $saved++;
            }
            self::invalidate();
        } catch (Throwable $e) {
            error_log('[rules] save: ' . $e->getMessage());
            return ['ok' => false, 'saved' => $saved, 'errors' => ['_' => 'Could not save.'], 'conflicts' => []];
        }
        return ['ok' => true, 'saved' => $saved, 'errors' => [], 'conflicts' => []];
    }

    /**
     * Drop an override so the rule falls back to Config/default.
     *
     * A reset changes the effective policy just as much as a save, so it goes
     * through the same coherence gate: dropping one override can leave the set
     * in a combination save() would have refused (resetting Amber back to a
     * default that sits below the pinned Red, say). Returns a reason on refusal.
     *
     * @return array{ok:bool, conflicts:array}
     */
    public static function resetChecked(string $key): array
    {
        if (!isset(self::DEFS[$key])) return ['ok' => false, 'conflicts' => ['Unknown rule.']];

        // What the set would become without this override.
        $would = self::all();
        $env = self::fromConfig($key);
        $would[$key] = $env ?? self::DEFS[$key]['default'];
        $conflicts = self::conflicts($would);
        if ($conflicts) return ['ok' => false, 'conflicts' => $conflicts];

        return ['ok' => self::reset($key), 'conflicts' => []];
    }

    /** Drop an override unconditionally. Prefer resetChecked() for admin actions. */
    public static function reset(string $key, string $actor = ''): bool
    {
        if (!isset(self::DEFS[$key])) return false;
        try {
            self::ensure();
            Database::pdo()->prepare('DELETE FROM av_rules WHERE rule_key = ?')->execute([$key]);
            self::invalidate();
            return true;
        } catch (Throwable $e) { error_log('[rules] reset: ' . $e->getMessage()); return false; }
    }

    /**
     * Drop every override at once.
     *
     * Always safe to allow: the declared defaults are coherent by construction,
     * so clearing everything cannot land in a contradictory state the way a
     * single-key reset can. Config/env values still apply underneath, so the
     * result is re-checked and reported rather than assumed.
     *
     * @return array{ok:bool, conflicts:array}
     */
    public static function resetAll(string $actor = ''): array
    {
        try {
            self::ensure();
            Database::pdo()->exec('DELETE FROM av_rules');
            self::invalidate();
            return ['ok' => true, 'conflicts' => self::conflicts()];
        } catch (Throwable $e) {
            error_log('[rules] resetAll: ' . $e->getMessage());
            return ['ok' => false, 'conflicts' => []];
        }
    }

    /** Forget caches and tell the rest of the app the constitution moved. */
    public static function invalidate(): void
    {
        self::$memo = null;
        try {
            $cur = (int) (Database::metaGet(self::META_VER) ?? '0');
            Database::metaSet(self::META_VER, (string) ($cur + 1));
        } catch (Throwable $e) { /* best-effort */ }
        // The AI brief embeds the rules, so it must be rebuilt.
        try { if (class_exists('AiKnowledge')) AiKnowledge::invalidate(); } catch (Throwable $e) {}
        try { if (class_exists('Events')) Events::emit(self::EV_CHANGED, []); } catch (Throwable $e) {}
    }

    /**
     * Undo primitive for the audit layer (AdminAudit::undo).
     *
     * `save` restores the previous values. A key whose previous value was null had
     * no override, so undoing means removing the override rather than writing
     * "null" over it — otherwise an undo would convert a default into a pin.
     */
    public static function applyUndo(string $op, array $args): bool
    {
        if ($op !== 'save') return false;
        $values = (array) ($args['values'] ?? []);
        $restore = [];
        $ok = true;
        foreach ($values as $key => $prev) {
            $key = (string) $key;
            if (!isset(self::DEFS[$key])) continue;
            if ($prev === null || $prev === '') { $ok = self::reset($key) && $ok; continue; }
            $restore[$key] = (string) $prev;
        }
        if ($restore) {
            $res = self::save($restore, 'undo');
            $ok = !empty($res['ok']) && $ok;
        }
        return $ok;
    }

    /** Monotonic stamp for cache keys elsewhere. */
    public static function version(): string
    {
        try { return (string) (Database::metaGet(self::META_VER) ?? '0'); }
        catch (Throwable $e) { return '0'; }
    }

    /* ════════════════════════════════════════════════════════════════
       Introspection — powers the Studio editor and the AI prompt block
       ════════════════════════════════════════════════════════════════ */

    /** A short "what this field accepts" string, for validation errors and help. */
    public static function expected(string $key): string
    {
        $def = self::DEFS[$key] ?? null;
        if (!$def) return 'Unknown rule.';
        switch ($def['type']) {
            case 'int':
                $lo = $def['min'] ?? null; $hi = $def['max'] ?? null;
                if ($lo !== null && $hi !== null) return 'A whole number between ' . $lo . ' and ' . $hi . '.';
                return 'A whole number.';
            case 'bool': return 'On or off.';
            case 'time': return 'A time, HH:MM on the 24-hour clock (e.g. 07:00).';
            case 'enum': return 'One of: ' . implode(', ', (array) ($def['options'] ?? [])) . '.';
            case 'csv':
                $hint = (string) ($def['item_hint'] ?? '');
                return 'A comma-separated list' . ($hint !== '' ? ' of ' . $hint . '.' : '.');
            default:
                $max = (int) ($def['max'] ?? 200);
                return 'Text, up to ' . $max . ' characters.';
        }
    }

    /**
     * The full registry with resolved values and provenance, grouped for the UI.
     * `source` tells leadership WHERE a value came from — the single most useful
     * thing when a rule is not behaving as someone expects.
     */
    public static function describe(): array
    {
        $values = self::all();
        $overrides = [];
        try {
            self::ensure();
            foreach (Database::pdo()->query('SELECT rule_key, updated_by, updated_at FROM av_rules') as $r) {
                $overrides[(string) $r['rule_key']] = ['by' => (string) $r['updated_by'], 'at' => (string) $r['updated_at']];
            }
        } catch (Throwable $e) { /* fall back to no provenance */ }

        $raw = self::rawOverrides();

        $groups = [];
        foreach (self::DEFS as $key => $def) {
            // A stored override that no longer validates is NOT in force — all()
            // skipped it — so reporting it as "set here" would show the Studio a
            // provenance that does not match the value beside it.
            $stored  = $raw[$key] ?? null;
            $inForce = $stored !== null && self::cast($key, $stored) !== null;

            $source = 'default';
            if ($inForce)                            $source = 'studio';
            elseif (self::fromConfig($key) !== null) $source = 'config';

            $groups[$def['group']][] = [
                'key'        => $key,
                'label'      => $def['label'],
                'help'       => $def['help'] ?? '',
                'type'       => $def['type'],
                'value'      => $values[$key] ?? $def['default'],
                'default'    => $def['default'],
                'min'        => $def['min'] ?? null,
                'max'        => $def['max'] ?? null,
                'options'    => $def['options'] ?? null,
                'expected'   => self::expected($key),
                'source'     => $source,
                // Named subsystem that will enforce this rule, when none does yet.
                // The Studio says so plainly rather than implying it is live.
                'pending'    => (string) ($def['pending'] ?? ''),
                'stale'      => $stored !== null && !$inForce ? $stored : '',
                'updated_by' => $inForce ? ($overrides[$key]['by'] ?? '') : '',
                'updated_at' => $inForce ? ($overrides[$key]['at'] ?? '') : '',
            ];
        }
        return ['groups' => $groups, 'conflicts' => self::conflicts($values), 'version' => self::version()];
    }

    /**
     * The active rules as a prompt block, so the assistants enforce Afrovanguard's
     * ACTUAL constitution rather than numbers a developer once typed into a
     * system prompt. Bounded, and it states the AI's limits as plainly as its
     * permissions (report §23).
     */
    public static function asPromptBlock(): string
    {
        try {
            $r = self::all();
            $lines = [
                'Meeting cadence: mentors and mentees are expected to meet every ' . (int) $r['mentorship.cadence_days']
                    . ' day(s); reminders go out ' . (int) $r['mentorship.reminder_lead_hours'] . 'h ahead.',
                'A mentee counts as ACTIVE only if the pairing has met within ' . (int) $r['mentorship.active_mentee_requires_days']
                    . ' days. Never treat a name on a list as an active mentee.',
                'Escalation ladder: ' . (int) $r['escalation.steps'] . ' step(s) before leadership is informed'
                    . (!empty($r['escalation.notify_chain']) ? ', then the mentor\'s own leader is told' : '')
                    . '. Tone: ' . (string) $r['escalation.tone'] . '. Escalation is early intervention, never punishment.',
                'Leadership ladder: ' . implode(' → ', self::list('levels.ladder'))
                    . '. Level A needs ' . (int) $r['levels.active_mentees_for_a'] . ' active mentee(s).'
                    . (!empty($r['levels.require_multiplication']) ? ' Levels above A require mentees who are themselves mentoring.' : ''),
                // Only thresholds the engine actually enforces are stated. Telling
                // the model about a rule nothing checks invites it to report
                // compliance that was never measured.
                'Promotion thresholds: at least ' . (int) $r['levels.min_days_at_level'] . ' days at the current level and '
                    . (int) $r['levels.min_attendance_pct'] . '% meeting consistency.',
            ];
            $lines[] = 'You may RECOMMEND a promotion with its evidence. You may never decide one — leadership approves every advancement.';
            if (empty($r['ai.character_scores'])) {
                $lines[] = 'Never reduce a person\'s character to a score or a percentage. Report observable behaviour and let a human interpret it.';
            }

            $block = "\n\nAFROVANGUARD RULES (set by leadership — these govern your reasoning; do not substitute your own thresholds):\n- "
                   . implode("\n- ", $lines);
            return mb_strlen($block) > 2000 ? mb_substr($block, 0, 2000) . '…' : $block;
        } catch (Throwable $e) {
            error_log('[rules] promptBlock: ' . $e->getMessage());
            return '';
        }
    }
}
