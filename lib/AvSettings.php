<?php
/**
 * lib/AvSettings.php — set the AI up from the Studio, not from a text file.
 *
 * Everything the AI layer needs to run — which model, whose API key, which
 * notetaker, which search provider — has until now lived in `.env` or
 * `config.php`. On shared cPanel hosting that means an administrator who wants to
 * switch on the assistant has to find a file above the web root, edit it without
 * breaking the syntax, and hope. Most never will, and the feature stays dark.
 *
 * This puts those settings in the Studio, and keeps three promises.
 *
 * 1. SECRETS STAY SECRET. An API key is encrypted at rest with the same
 *    sodium/openssl pattern GoogleWorkspaceUser already uses, keyed from
 *    av_secret(). No secret is ever returned to the browser — the Studio gets a
 *    masked preview ("sk-ant-…4f2a") and nothing more, so a stored key cannot be
 *    read back out through the admin API even by someone already signed in.
 *
 * 2. NOTHING IS STORED IN PLAINTEXT. If there is no APP_KEY to encrypt with, or
 *    no crypto extension, saving a secret is REFUSED with an explanation rather
 *    than quietly written to a database in the clear.
 *
 * 3. EXISTING CODE DOES NOT CHANGE. Consumers read their configuration three
 *    different ways — `Config::str()`, a private `cfg()` helper, or a bare
 *    `getenv()`. Rather than hunt down and rewrite each one, apply() publishes
 *    stored settings into the process environment and Config::get() consults this
 *    store first. AvBot, Gemini, AttendeeBot, AvWeb and Meetings all pick up a
 *    Studio value with no edit at all.
 *
 * PRECEDENCE: the Studio wins over `.env`, `config.php` constants and the real
 * environment. That is deliberate and it is the opposite of the .env loader's
 * rule, so it is worth saying why: an administrator changing a key in the Studio
 * right now is expressing current intent, and a variable someone exported a year
 * ago should not silently defeat them. The Studio shows plainly when a setting is
 * shadowing an environment value, so the override is visible rather than
 * mysterious.
 */
declare(strict_types=1);

final class AvSettings
{
    /** Masked stand-in shown for a stored secret. Never a real value. */
    public const MASK = '••••••••';

    private static bool $ready = false;
    /** @var array<string,string>|null decrypted values, memoised per request */
    private static ?array $memo = null;
    private static bool $applied = false;
    /** @var array<string,true> keys this class has putenv()'d, so it can withdraw them */
    private static array $published = [];
    /** Guards against Config::get() → AvSettings → Config::get() recursion. */
    private static bool $reading = false;

    /**
     * The settings an administrator may manage.
     *
     *   group   Studio section
     *   label   human name
     *   secret  true ⇒ encrypted at rest, never returned to the browser
     *   type    text | enum | url | email | json | action | int (with min and max)
     *   help    what it does / where to get it
     *   options enum members
     *   default what applies when nothing is set (an enum with no blank option must say, so the
     *           Studio never shows its first option as if it were chosen; tests/settings checks it)
     *   ph      placeholder
     */
    private const DEFS = [

        /* ── Claude (Anthropic) ───────────────────────────────────────── */
        'ANTHROPIC_API_KEY' => [
            'group' => 'Claude (Anthropic)', 'label' => 'API key', 'secret' => true, 'type' => 'text',
            'ph' => 'sk-ant-…',
            'help' => 'Powers the community bot, the Studio assistant and its tool use. Get one at console.anthropic.com.',
        ],
        'AV_AI_MODEL' => [
            'group' => 'Claude (Anthropic)', 'label' => 'Model', 'secret' => false, 'type' => 'text',
            'ph' => 'claude-opus-4-8',
            'help' => 'Leave blank for the default. This is the single biggest lever on recurring AI cost — a cheaper tier is right for sweeps and drafting; reserve the expensive one for member-facing conversation.',
        ],
        'AV_AI_BASE_URL' => [
            'group' => 'Claude (Anthropic)', 'label' => 'Endpoint override', 'secret' => false, 'type' => 'url',
            'ph' => 'https://api.anthropic.com/v1/messages',
            'help' => 'Only for a gateway, a proxy or Bedrock. Leave blank otherwise.',
        ],

        /* ── Email: the site's own Google Apps Script, and which road mail takes ── */
        'AV_MAIL_TRANSPORT' => [
            'group' => 'Email', 'label' => 'Sending road', 'secret' => false, 'type' => 'enum', 'default' => 'auto',
            'options' => ['auto', 'smtp', 'gas', 'resend', 'host'],
            'help' => 'auto: SMTP first; if it fails, Google Apps Script, then Resend, then this server’s own mail(). smtp: SMTP only. gas (best when your mail goes through Apps Script): Google Apps Script only. Member messages and announcements use Apps Script only while its daily allowance (about 100 recipients a day on Gmail, 1,500 on Workspace) stays above the reserve below, kept for sign-in codes and receipts. resend: the Resend API only. host: this server’s mail() only.',
        ],
        'AV_GAS_BULK_RESERVE' => [
            'group' => 'Email', 'label' => 'Apps Script sends kept for sign-in codes', 'secret' => false, 'type' => 'int', 'min' => 0, 'max' => 1500, 'default' => '100',
            'help' => 'Member messages and announcements stop using Apps Script for the day once its allowance falls to this number, so sign-in codes and receipts always get through.',
        ],
        'AV_GAS_URL' => [
            'group' => 'Email', 'label' => 'Apps Script web-app URL', 'secret' => false, 'type' => 'url',
            'ph' => 'https://script.google.com/macros/s/…/exec',
            'help' => 'The Web app URL of apps-script/Afrovanguard_Mail.gs, from Deploy → Manage deployments in Apps Script. It ends in /exec. Step-by-step: docs/EMAIL-APPS-SCRIPT.md.',
        ],
        'AV_GAS_SECRET' => [
            'group' => 'Email', 'label' => 'Apps Script secret', 'secret' => true, 'type' => 'text',
            'ph' => 'the SECRET from the top of the script',
            'help' => 'Exactly the text between the quotes in const SECRET at the top of the script. The script refuses every request without it.',
        ],
        /* VanQuest's mails come from VanQuest, not from Afrovanguard (lib/VanQuest.php). */
        'AV_VQ_FROM_NAME' => [
            'group' => 'Email', 'label' => 'VanQuest sender name', 'secret' => false, 'type' => 'text',
            'ph' => 'VanQuest',
            'help' => 'The name VanQuest’s mails (confirm your seat, the onboarding mail) come from. Blank: VanQuest. Works on every sending road.',
        ],
        'AV_VQ_FROM_EMAIL' => [
            'group' => 'Email', 'label' => 'VanQuest sender address', 'secret' => false, 'type' => 'email',
            'ph' => 'vanquest@afrovanguard.org.ng',
            'help' => 'The address VanQuest’s mails come from, and where replies go. Over SMTP it must be the SMTP account or an alias it may send as (Gmail: Settings → Accounts → Send mail as). Google Apps Script can only send from the account that runs it, so there replies go here and the From stays that account. Blank: the site’s own address.',
        ],

        /* ── NextGen Vanguard: who hears when a vanguard asks for help ──── */
        'AV_NGV_ESCALATION_EMAILS' => [
            'group' => 'NextGen Vanguard', 'label' => 'Who gets "Contact an admin" and fine reviews', 'secret' => false, 'type' => 'text',
            'ph' => 'academy@afrovanguard.org.ng, cacentre@afrovanguard.org.ng',
            'help' => 'Mailboxes, separated by commas, that receive a vanguard’s "Contact an admin" message (with their words, and a reply-to of the vanguard), a new fine review, and a review nobody has decided in time. Admins with an NGV trust are copied. Blank: academy@afrovanguard.org.ng and cacentre@afrovanguard.org.ng. "none" sends to the admins only.',
        ],
        'AV_NGV_REVIEW_ESCALATE_DAYS' => [
            'group' => 'NextGen Vanguard', 'label' => 'Escalate an undecided fine review after (days)', 'secret' => false, 'type' => 'text', 'ph' => '3',
            'help' => 'A fine review nobody has decided after this many days is sent again to the mailboxes above and to the deciders. Blank: 3.',
        ],

        /* ── Form protection (lib/FormGuard.php) ── */
        'AV_TURNSTILE_SITEKEY' => [
            'group' => 'Form protection', 'label' => 'Cloudflare Turnstile site key', 'secret' => false, 'type' => 'text',
            'help' => 'From Cloudflare > Turnstile > Add site (free). With the secret below, the public forms carry Cloudflare’s check; most people never see it.',
        ],
        'AV_TURNSTILE_SECRET' => [
            'group' => 'Form protection', 'label' => 'Cloudflare Turnstile secret key', 'secret' => true, 'type' => 'text',
            'help' => 'The secret for the site key above. Blank: Turnstile is off and the other protections still work.',
        ],
        'AV_FORMGUARD_TURNSTILE' => [
            'group' => 'Form protection', 'label' => 'When Turnstile fails', 'secret' => false, 'type' => 'enum', 'default' => 'score', 'options' => ['score', 'required'],
            'help' => 'score (default): a failed check counts towards the spam score. required: a failed check is refused outright.',
        ],
        'AV_FORMGUARD_IP_DAY' => [
            'group' => 'Form protection', 'label' => 'Submissions a day from one IP', 'secret' => false, 'type' => 'text', 'ph' => '40',
            'help' => 'Across every public form. A school or café shares one IP, so keep it generous. Blank: 40.',
        ],

        /* ── Member messages (lib/Engage.php, lib/EngageChannels.php) ──────
           SMS and WhatsApp stay off until their keys are here, and reach only
           members who chose them and have a phone on their record. */
        'AV_ENGAGE_PUBLISHERS' => [
            'group' => 'Member messages', 'label' => 'Affirmation publishers', 'secret' => false, 'type' => 'text',
            'ph' => 'editor@afrovanguard.org.ng, backup@afrovanguard.org.ng',
            'help' => 'The editor and the backup, by email, separated by commas. Both are told once a day when fewer than 14 days of approved declarations are queued, or the reserve runs low. Name at least two people, so the queue never depends on one.',
        ],
        'AV_SMS_PROVIDER' => [
            'group' => 'Member messages', 'label' => 'SMS provider', 'secret' => false, 'type' => 'enum', 'default' => 'auto',
            'options' => ['auto', 'termii', 'africastalking'],
            'help' => 'auto (recommended): Termii first; if Termii refuses or cannot be reached, Africa’s Talking. Pick one to use only that one. SMS is off until one provider’s keys are set below.',
        ],
        'AV_TERMII_API_KEY' => [
            'group' => 'Member messages', 'label' => 'Termii API key', 'secret' => true, 'type' => 'text',
            'help' => 'From the Termii dashboard (termii.com). Termii is built for Nigerian networks and is usually the cheapest route here.',
        ],
        'AV_TERMII_SENDER_ID' => [
            'group' => 'Member messages', 'label' => 'Termii sender ID', 'secret' => false, 'type' => 'text', 'ph' => 'Afrovangrd',
            'help' => 'The approved sender ID (up to 11 characters). Termii approves it per network; until then messages may not arrive.',
        ],
        'AV_TERMII_BASE_URL' => [
            'group' => 'Member messages', 'label' => 'Termii base URL', 'secret' => false, 'type' => 'url', 'ph' => 'https://v3.api.termii.com',
            'help' => 'Your account’s base URL, shown in the Termii dashboard. Blank: https://v3.api.termii.com.',
        ],
        'AV_TERMII_ROUTE' => [
            'group' => 'Member messages', 'label' => 'Termii route', 'secret' => false, 'type' => 'enum', 'default' => 'generic', 'options' => ['generic', 'dnd'],
            'help' => 'generic (default) is for messages like these. dnd reaches numbers on Do-Not-Disturb, costs more, and needs a sender ID Termii has approved for it.',
        ],
        'AV_AT_USERNAME' => [
            'group' => 'Member messages', 'label' => 'Africa’s Talking username', 'secret' => false, 'type' => 'text',
            'help' => 'The app username from africastalking.com (not your login email). Used alone, or as the fallback when Termii fails.',
        ],
        'AV_AT_API_KEY' => [
            'group' => 'Member messages', 'label' => 'Africa’s Talking API key', 'secret' => true, 'type' => 'text',
            'help' => 'Generated in the Africa’s Talking dashboard for that app.',
        ],
        'AV_AT_BASE_URL' => [
            'group' => 'Member messages', 'label' => 'Africa’s Talking base URL', 'secret' => false, 'type' => 'url', 'ph' => 'https://api.africastalking.com/version1',
            'help' => 'Blank: https://api.africastalking.com/version1. Use https://api.sandbox.africastalking.com/version1 to try it without sending.',
        ],
        'AV_AT_SENDER_ID' => [
            'group' => 'Member messages', 'label' => 'Africa’s Talking sender ID', 'secret' => false, 'type' => 'text',
            'help' => 'An approved sender ID or short code. Blank uses the account’s default.',
        ],
        'AV_WA_PROVIDER' => [
            'group' => 'Member messages', 'label' => 'WhatsApp provider', 'secret' => false, 'type' => 'enum', 'default' => 'kapso',
            'options' => ['kapso', 'meta'],
            'help' => 'meta: straight to Meta’s WhatsApp Cloud API, with no middleman’s monthly cap or fee; Meta bills each delivered template to the card in Business Manager → Billing. kapso: through Kapso, whose plan counts every message on the number, chats included. Templates and the phone number ID are the same either way.',
        ],
        'AV_META_WA_TOKEN' => [
            'group' => 'Member messages', 'label' => 'Meta access token', 'secret' => true, 'type' => 'text',
            'help' => 'For provider meta. A permanent System User token from Business Manager → Users → System users, with whatsapp_business_messaging and whatsapp_business_management. Not a 24-hour test token.',
        ],
        'AV_META_APP_SECRET' => [
            'group' => 'Member messages', 'label' => 'Meta app secret', 'secret' => true, 'type' => 'text',
            'help' => 'For provider meta. From the Meta app’s Settings → Basic. Every delivery report Meta sends is checked against it; reports are refused while it is blank.',
        ],
        'AV_META_VERIFY_TOKEN' => [
            'group' => 'Member messages', 'label' => 'Meta webhook verify token', 'secret' => true, 'type' => 'text',
            'help' => 'For provider meta. Any long random phrase you choose. Type the same phrase in the Meta app → WhatsApp → Configuration → Webhook, with the callback URL https://afrovanguard.org.ng/integrations/whatsapp.php, then subscribe to “messages”.',
        ],
        'AV_KAPSO_API_KEY' => [
            'group' => 'Member messages', 'label' => 'Kapso API key', 'secret' => true, 'type' => 'text',
            'help' => 'For provider kapso. WhatsApp stays off until the provider’s key and the phone number ID are set.',
        ],
        'AV_KAPSO_PHONE_NUMBER_ID' => [
            'group' => 'Member messages', 'label' => 'WhatsApp phone number ID', 'secret' => false, 'type' => 'text',
            'help' => 'The ID of the WhatsApp Business number (not the phone number itself): in Meta’s WhatsApp Manager → Phone numbers, or in Kapso.',
        ],
        'AV_WA_TEMPLATE' => [
            'group' => 'Member messages', 'label' => 'WhatsApp template', 'secret' => false, 'type' => 'text', 'ph' => 'av_member_love',
            'help' => 'WhatsApp only lets a business start a conversation with an approved template. Create one with two body parameters, {{1}} the heading and {{2}} the message, get it approved, and put its name here. Blank: av_member_love once Meta approves it, av_member_update until then.',
        ],
        'AV_WA_LANGUAGE' => [
            'group' => 'Member messages', 'label' => 'WhatsApp template language', 'secret' => false, 'type' => 'text', 'ph' => 'en',
            'help' => 'The template’s language code as approved, such as en or en_GB. Blank: en.',
        ],
        'AV_KAPSO_WABA_ID' => [
            'group' => 'Member messages', 'label' => 'WhatsApp Business Account ID', 'secret' => false, 'type' => 'text',
            'help' => 'The WABA ID, from Meta’s WhatsApp Manager or Kapso. Needed for sending templates to Meta for review and reading their status.',
        ],
        'AV_ENGAGE_WA_DAILY' => [
            'group' => 'Member messages', 'label' => 'WhatsApp: people a day', 'secret' => false, 'type' => 'text', 'ph' => '250',
            'help' => 'The most different members WhatsApp is sent to in any 24 hours. Meta starts a new number at 250 and raises it as quality holds. Set it to your number’s current tier (250, 2000, 10000, 100000). Blank: 250.',
        ],
        'AV_ENGAGE_WA_RPM' => [
            'group' => 'Member messages', 'label' => 'WhatsApp: messages a minute', 'secret' => false, 'type' => 'text', 'ph' => '100',
            'help' => 'Kapso’s request limit for your plan: 100 a minute on Free, 2000 on Pro. When Kapso answers “too many requests”, WhatsApp pauses for a minute by itself. Blank: 100.',
        ],
        'AV_ENGAGE_SMS_RPM' => [
            'group' => 'Member messages', 'label' => 'SMS: messages a minute', 'secret' => false, 'type' => 'text', 'ph' => '100',
            'help' => 'Kept low so a big broadcast never trips the provider. SMS also goes only between 08:00 and 20:00 Lagos time: MTN does not deliver promotional SMS at night. Blank: 100.',
        ],
        'AV_ENGAGE_QUIET' => [
            'group' => 'Member messages', 'label' => 'Quiet hours', 'secret' => false, 'type' => 'text', 'ph' => '21-07',
            'help' => 'Broadcasts and welcome messages wait outside these hours, in each member’s own time zone. The daily affirmation still comes at the time the member chose. Blank: 21-07.',
        ],
        'AV_ENGAGE_AI' => [
            'group' => 'Member messages', 'label' => 'AI for member messages', 'secret' => false, 'type' => 'enum', 'default' => 'personalise', 'options' => ['off', 'assist', 'personalise'],
            'help' => 'off: no AI. assist: drafting, rework and timing suggestions in the Studio; a person approves everything. personalise: also rewrites each approved broadcast for each member from what we know of them, with checks; a message that fails a check goes as written. Blank: personalise (whenever the AI is switched on).',
        ],
        'AV_ENGAGE_DELIVERY' => [
            'group' => 'Member messages', 'label' => 'Who sends SMS and WhatsApp', 'secret' => false, 'type' => 'enum', 'default' => 'site', 'options' => ['site', 'worker'],
            'help' => 'site: the site’s own cron sends them. worker: the Cloudflare Worker in workers/engage-relay fetches due messages and sends them, so the site does less. See docs/member-messages.md. Blank: site.',
        ],
        'AV_WORKER_SECRET' => [
            'group' => 'Member messages', 'label' => 'Worker shared secret', 'secret' => true, 'type' => 'text',
            'help' => 'At least 32 random characters, the same as the Worker’s WORKER_SECRET. Every call between the site and the Worker is signed with it and refused if older than five minutes.',
        ],

        /* ── Google: sign-in and Workspace ─────────────────────────────────
           These lived only in config.php or SetEnv, on a host with no shell —
           so "Continue with Google" and every Workspace panel stayed dark unless
           somebody edited a file above the web root. */
        'AV_GOOGLE_CLIENT_ID' => [
            'group' => 'Google sign-in & Workspace', 'label' => 'OAuth client ID', 'secret' => false, 'type' => 'text',
            'ph' => '1234567890-abc….apps.googleusercontent.com',
            'help' => 'Google Cloud console → APIs & Services → Credentials → your OAuth 2.0 Client ID (type: Web application). Turns on “Continue with Google” and lets members connect their own Workspace. Its Authorised redirect URI must be exactly this site’s address followed by /auth/google/callback — the test below prints it.',
        ],
        'AV_GOOGLE_CLIENT_SECRET' => [
            'group' => 'Google sign-in & Workspace', 'label' => 'OAuth client secret', 'secret' => true, 'type' => 'text',
            'ph' => 'GOCSPX-…',
            'help' => 'The client secret shown next to that client ID.',
        ],
        'AV_GWS_CONNECT_ON_SIGNIN' => [
            'group' => 'Google sign-in & Workspace', 'label' => 'Ask for Workspace access at sign-in', 'secret' => false, 'type' => 'enum', 'default' => 'org',
            'options' => ['org', 'all', '0'],
            'help' => 'org (default): only someone signing in with an organisation address is also asked for Gmail, Calendar, Drive and Chat access. all: everybody is — a personal Gmail account then sees an “unverified app” warning unless Google has verified the app. 0: never; members connect from the portal instead (Today, or the Google account in the side bar).',
        ],
        'AV_GWS_MEMBER_ACCESS' => [
            'group' => 'Google sign-in & Workspace', 'label' => 'Members’ own Google', 'secret' => false, 'type' => 'enum', 'default' => 'delegated',
            'options' => ['delegated', 'oauth'],
            'help' => 'delegated (default): with the service account below, the site reads each organisation member’s own inbox, calendar, Drive and Chat by acting as them — nobody connects anything and nothing expires. Needs the member scopes in domain-wide delegation (the test lists them). oauth: each member connects their own account, as before.',
        ],
        'AV_GDRIVE_SERVICE_ACCOUNT' => [
            'group' => 'Google sign-in & Workspace', 'label' => 'Service account key (JSON)', 'secret' => true, 'type' => 'json',
            'ph' => '{ "type": "service_account", … }',
            'help' => 'Paste the whole JSON key of the service account (Google Cloud console → IAM & Admin → Service Accounts → Keys → Add key → JSON). Used for the shared calendar, Meet links, the Drive folder and the directory. It is encrypted here and never shown again.',
        ],
        'AV_WS_SUBJECT' => [
            'group' => 'Google sign-in & Workspace', 'label' => 'Admin to act as', 'secret' => false, 'type' => 'email',
            'ph' => 'admin@afrovanguard.org.ng',
            'help' => 'A real Workspace administrator the service account impersonates through domain-wide delegation. Needed for the directory, Meet records and creating events on someone’s calendar.',
        ],
        'AV_WS_CALENDAR_ID' => [
            'group' => 'Google sign-in & Workspace', 'label' => 'Shared calendar', 'secret' => false, 'type' => 'text',
            'ph' => 'mentorship@afrovanguard.org.ng',
            'help' => 'The calendar sessions are written to and “Coming up” reads from. Blank uses the admin above.',
        ],
        'AV_GDRIVE_FOLDER_ID' => [
            'group' => 'Google sign-in & Workspace', 'label' => 'Drive folder ID', 'secret' => false, 'type' => 'text',
            'ph' => 'the id at the end of the folder’s URL',
            'help' => 'Where uploaded documents are stored and which folder the portal lists. Share the folder with the service account’s email.',
        ],
        'AV_WS_DIRECTORY_SYNC' => [
            'group' => 'Google sign-in & Workspace', 'label' => 'Add Workspace users as members', 'secret' => false, 'type' => 'enum', 'default' => 'off',
            'options' => ['off', 'daily'],
            'help' => 'daily: once a day the site cron reads the Workspace directory and gives every active user a member account (existing accounts are left as they are). Needs the service account, the admin above, and the cron.',
        ],

        /* ── Google Meet: meetings that run themselves ─────────────────────
           Calendar makes the Meet; these turn on Google's own recording,
           transcript and notes for it, read it back as the organiser, and
           take Google's live events from a Pub/Sub queue the cron drains.
           See docs/google-workspace.md → "Meetings that run themselves". */
        'AV_MEET_ORGANISER' => [
            'group' => 'Google Meet', 'label' => 'Meeting organiser mailbox', 'secret' => false, 'type' => 'email',
            'ph' => 'meetings@afrovanguard.org.ng',
            'help' => 'A licensed Workspace mailbox that owns every meeting the site makes (its calendar holds the events, its Drive the recordings). Recording, transcripts and notes are switched on as this mailbox, and attendance and transcripts read back as it. Blank uses the shared calendar, then the admin above. Needs Business Standard or higher for recording and transcripts.',
        ],
        'AV_MEET_HOST' => [
            'group' => 'Google Meet', 'label' => 'Whose calendar a meeting goes on', 'secret' => false, 'type' => 'enum', 'default' => 'organiser, or shared when an organiser mailbox is set',
            'options' => ['organiser', 'shared'],
            'help' => 'organiser: the person scheduling (an organisation member) — the event is theirs, the invite comes from them and they own the Meet, so they can record, admit guests and end it for everyone. shared: the organiser mailbox / shared calendar above owns every meeting. Blank: organiser, unless a meeting organiser mailbox is set.',
        ],
        'AV_MEET_ARTIFACTS' => [
            'group' => 'Google Meet', 'label' => 'What Google captures', 'secret' => false, 'type' => 'enum', 'default' => 'all',
            'options' => ['all', 'transcript', 'off'],
            'help' => 'all (default): recording, transcript, Gemini notes and an attendance report start on their own in every meeting. transcript: transcript and notes, no recording. off: Google captures nothing on its own; the room captions and check-in still work.',
        ],
        'AV_MEET_PUBSUB_TOPIC' => [
            'group' => 'Google Meet', 'label' => 'Pub/Sub topic for Meet events', 'secret' => false, 'type' => 'text',
            'ph' => 'projects/your-project/topics/meet-events',
            'help' => 'Optional, for live joins, leaves and "transcript ready" the moment they happen. Create the topic in Google Cloud and give meet-api-event-push@system.gserviceaccount.com the Pub/Sub Publisher role on it. Without it the site still checks Google every few minutes.',
        ],
        'AV_MEET_PUBSUB_SUB' => [
            'group' => 'Google Meet', 'label' => 'Pub/Sub pull subscription', 'secret' => false, 'type' => 'text',
            'ph' => 'projects/your-project/subscriptions/meet-events-pull',
            'help' => 'A PULL subscription on that topic; give the service account the Pub/Sub Subscriber role on it. The cron empties it every minute, so the host needs no public webhook.',
        ],
        'AV_MEET_PUSH_AUDIENCE' => [
            'group' => 'Google Meet', 'label' => 'Push audience (optional)', 'secret' => false, 'type' => 'text',
            'ph' => 'https://afrovanguard.org.ng/webhooks/google-meet.php',
            'help' => 'Only if you use a PUSH subscription to /webhooks/google-meet.php instead of pull: the audience set on that subscription. Each push is checked against Google’s signing keys and this audience.',
        ],

        /* ── Gemini ───────────────────────────────────────────────────── */
        /* ── CACENTRE gate ───────────────────────────────────────────────── */
        'GATE_PASS_SECRET' => [
            'group' => 'CACENTRE gate', 'label' => 'Gate pass secret', 'secret' => true, 'type' => 'text',
            'ph' => 'at least 32 random characters',
            'help' => 'The same value as AV_PASS_SECRET on the Cloudflare gate (Workers → cacentre-gate → Settings → Variables and Secrets). Signs members’ phone passes at /gate-pass and the gate’s lookups and check-in reports. At least 32 characters. If CACENTRE says Afrovanguard refused the gate’s signature, compare the fingerprint shown here with the one CACENTRE shows under Attendance → Desks: different fingerprints mean different secrets.',
        ],
        'GATE_URL' => [
            'group' => 'CACENTRE gate', 'label' => 'Gate address', 'secret' => false, 'type' => 'url',
            'ph' => 'https://cacentre.afrovanguard.org.ng',
            'help' => 'Where the gate runs. Used to withdraw a member’s pass when they are suspended. Nothing after the hostname.',
        ],
        /* ── CACENTRE finance (CFIS) ───────────────────────────────────── */
        'CFIS_SECRET' => [
            'group' => 'CACENTRE finance (CFIS)', 'label' => 'Property key', 'secret' => true, 'type' => 'text',
            'ph' => 'collected by pairing — see below',
            'help' => 'Finance requests and the CFIS checkout are on as soon as this is set. Do not paste it by hand: use Pair with CFIS below, which collects the key from CACENTRE over TLS so it is never displayed on either side. This field stays here for a host that cannot reach CACENTRE outbound, where finance runs `php artisan cfis:connect avg --show-secret` and hands the key over privately instead.',
        ],
        'CFIS_PAIRING_CODE' => [
            'group' => 'CACENTRE finance (CFIS)', 'label' => 'Pair with CFIS', 'secret' => false, 'type' => 'action',
            'ph' => 'ABCD-EFGH-JKLM-NPQR',
            'help' => 'Ask CACENTRE’s finance team for a pairing code (`php artisan cfis:pair avg`). Enter it here and this site collects its signing key directly from CFIS. The code works once and expires in fifteen minutes; the key itself is never shown to anybody. Afterwards, compare the key fingerprint this shows with the one finance has on screen — the same sixteen characters means the same key. A code can be re-issued as often as you like without changing the key, so a lost hand-over no longer means a rotation.',
        ],
        'AV_FINANCE_EMAIL' => [
            'group' => 'CACENTRE finance (CFIS)', 'label' => 'Finance mailbox', 'secret' => false, 'type' => 'email',
            'ph' => 'finance@afrovanguard.org.ng',
            'help' => 'Where finance hears of money: every finance request a member makes (with what became of it), and every donation and in-kind gift. Blank uses finance@afrovanguard.org.ng. The general site mailbox (ADMIN_EMAIL) still gets donations as before.',
        ],
        'CFIS_URL' => [
            'group' => 'CACENTRE finance (CFIS)', 'label' => 'Finance address', 'secret' => false, 'type' => 'url',
            'ph' => 'https://cacentre.afrovanguard.org.ng/finance',
            'help' => 'Where CFIS runs. Blank uses https://cacentre.afrovanguard.org.ng/finance.',
        ],
        /* ── NextGen Genius ─────────────────────────────────────────────── */
        'NGG_WEBHOOK_SECRET' => [
            'group' => 'NextGen Genius', 'label' => 'Shared secret', 'secret' => true, 'type' => 'text',
            'ph' => 'a long random string',
            'help' => 'The same value as afrovanguard.ngv_webhook_secret in NGG’s api/config.php. NGG’s ID Card Studio uses it to fetch Afrovanguard member cards, and NGG signs NGV promotions with it.',
        ],
        'NGG_URL' => [
            'group' => 'NextGen Genius', 'label' => 'NGG address', 'secret' => false, 'type' => 'url',
            'ph' => 'https://next.afrovanguard.org.ng',
            'help' => 'Where NextGen Genius runs. This site fetches NGG’s volunteers from there (signed with the shared secret above), so they are recognised when they sign in. Blank uses https://next.afrovanguard.org.ng.',
        ],

        /* ── Document verification (lib/VerifyHub.php, ADR 0038) ──────────── */
        'VERIFY_URL' => [
            'group' => 'Document verification', 'label' => 'Verification address', 'secret' => false, 'type' => 'url',
            'ph' => 'https://verify.afrovanguard.org.ng',
            'help' => 'Where every printed certificate, letter and receipt sends people to check it. In cPanel, add the subdomain verify.afrovanguard.org.ng with its document root set to this site’s folder. Blank uses https://verify.afrovanguard.org.ng. Until the subdomain exists, set https://afrovanguard.org.ng/verify so links work. Nothing else to set: CACENTRE documents are checked over the bridge both sites already share (AV_SSO_SECRET), and NextGen Genius documents with the NGG shared secret.',
        ],

        /* ── Testimonies and reviews (lib/Testimonials.php, lib/GoogleReviews.php, ADR 0040) ── */
        'REVIEWS_AUTO_PUBLISH' => [
            'group' => 'Testimonies and reviews', 'label' => 'Publish what the AI passes', 'secret' => false, 'type' => 'enum', 'default' => '1',
            'options' => ['1', '0'],
            'help' => '1 (default): a testimony the AI reads as a genuine, respectful account goes up at once; anything it is unsure of waits in Studio → Reviews. 0: every testimony waits for a person. Complaints, allegations, money, safeguarding worries and contact details always wait.',
        ],
        'GOOGLE_PLACES_KEY' => [
            'group' => 'Testimonies and reviews', 'label' => 'Google Places API key', 'secret' => true, 'type' => 'text',
            'help' => 'Shows Afrovanguard’s Google rating and up to five Google reviews on the homepage wall. In Google Cloud: enable "Places API (New)", create an API key, restrict it to that API. Billing must be on for the project; reviews are a paid field. Blank: no Google block.',
        ],
        'GOOGLE_PLACE_ID' => [
            'group' => 'Testimonies and reviews', 'label' => 'Google place ID', 'secret' => false, 'type' => 'text',
            'ph' => 'ChIJ…',
            'help' => 'Afrovanguard’s place ID on Google Maps. Find it with Google’s Place ID Finder (search "Place ID Finder" on developers.google.com).',
        ],
        'GOOGLE_REVIEWS_CACHE_MIN' => [
            'group' => 'Testimonies and reviews', 'label' => 'Keep Google’s answer for (minutes)', 'secret' => false, 'type' => 'text', 'ph' => '60',
            'help' => 'So every homepage visit is not a paid call. 0 asks Google every time. At most 1440.',
        ],

        /* ── CACENTRE CRM ─────────────────────────────────────────────────── */
        'AV_CRM_INTAKE_SECRET' => [
            'group' => 'CACENTRE CRM', 'label' => 'Audience secret', 'secret' => true, 'type' => 'text',
            'ph' => 'the secret CACENTRE generated for Afrovanguard',
            'help' => 'In the CACENTRE console: Audience → Sites → Afrovanguard → Generate secret, then paste it here. Every few minutes this site then sends its Diary and newsletter subscribers, donors, monthly givers and contact-form enquiries to the CRM’s Audience, signed with it. Unsubscribes are sent too. Blank sends nothing.',
        ],
        'AV_GEMINI_API_KEY' => [
            'group' => 'Gemini (Google)', 'label' => 'API key', 'secret' => true, 'type' => 'text',
            'ph' => 'AIza…',
            'help' => 'Preferred for meeting and session minutes — fast and cheap per transcript. Get one at aistudio.google.com.',
        ],
        'AV_GEMINI_MODEL' => [
            'group' => 'Gemini (Google)', 'label' => 'Model', 'secret' => false, 'type' => 'text',
            'ph' => 'gemini-3.6-flash',
            'help' => 'Leave blank for the default.',
        ],

        /* ── OpenAI ───────────────────────────────────────────────────── */
        'OPENAI_API_KEY' => [
            'group' => 'OpenAI', 'label' => 'API key', 'secret' => true, 'type' => 'text',
            'ph' => 'sk-…',
            'help' => 'Brings two things the others do not: a very cheap tier for the meeting pipeline, and Whisper — a dedicated transcription endpoint that takes an uploaded recording up to ~25MB, where Gemini\'s inline path stops around 19MB. Get one at platform.openai.com.',
        ],
        'AV_OPENAI_MODEL' => [
            'group' => 'OpenAI', 'label' => 'Model', 'secret' => false, 'type' => 'text',
            'ph' => 'gpt-4o-mini',
            'help' => 'Leave blank for gpt-4o-mini, which is cheap and good enough for minutes. Use a larger model only where you have found the small one wanting.',
        ],
        'AV_OPENAI_TRANSCRIBE_MODEL' => [
            'group' => 'OpenAI', 'label' => 'Transcription model', 'secret' => false, 'type' => 'text',
            'ph' => 'whisper-1',
            'help' => 'Used when a recording is uploaded rather than transcribed live.',
        ],
        'AV_OPENAI_BASE_URL' => [
            'group' => 'OpenAI', 'label' => 'Endpoint override', 'secret' => false, 'type' => 'url',
            'ph' => 'https://api.openai.com/v1',
            'help' => 'Point this at any OpenAI-compatible endpoint — Azure, a gateway, Groq, OpenRouter, or a model you host yourself. That is the cheapest route of all if you already run one.',
        ],

        /* ── Which provider does what ─────────────────────────────────── */
        'AV_AGENT_PROVIDER' => [
            'group' => 'Assistant', 'label' => 'Force a provider', 'secret' => false, 'type' => 'enum',
            'options' => ['', 'openai', 'anthropic', 'gemini', 'groq', 'openrouter', 'together', 'deepseek', 'cerebras', 'local'],
            'help' => 'An override, and normally blank. Routing lives in Rules & AI → the ai.route_* rules, which set a ranked list per kind of work; naming a provider here promotes it to the front of every one of those lists without discarding their fallbacks. Useful for pinning a provider while you diagnose another. The tool-using assistant additionally ignores any provider with no tool loop implemented.',
        ],

        /* ── The Google Chat task bot ─────────────────────────────────── */
        'AV_CHAT_AUDIENCE' => [
            'group' => 'Chat task bot', 'label' => 'Chat app audience', 'secret' => false, 'type' => 'text',
            'ph' => '123456789012',
            'help' => 'Required, and the bot refuses every request without it. This is the Google Cloud project number of your Chat app (or the custom audience configured on it). It is the claim that stops a token minted for somebody else\'s Chat app being accepted here. Point the app\'s endpoint at https://your-domain/webhooks/chat.',
        ],
        'AV_CHAT_CERTS_URL' => [
            'group' => 'Chat task bot', 'label' => 'Certificate endpoint override', 'secret' => false, 'type' => 'url',
            'ph' => 'https://www.googleapis.com/service_accounts/v1/metadata/x509/chat@system.gserviceaccount.com',
            'help' => 'Leave blank. Only needed if Google moves where it publishes the public keys that Chat events are signed with.',
        ],

        /* ── The support tier: OpenAI-wire endpoints, keyed per vendor ── */
        'GROQ_API_KEY' => [
            'group' => 'Support tier', 'label' => 'Groq API key', 'secret' => true, 'type' => 'text',
            'ph' => 'gsk_…',
            'help' => 'The cheap, fast tier the bulk routing rule points at by default — reminder wording, catch-up summaries, classifications. Free at the volume an organisation this size generates. Get one at console.groq.com.',
        ],
        'AV_GROQ_MODEL' => [
            'group' => 'Support tier', 'label' => 'Groq model', 'secret' => false, 'type' => 'text',
            'ph' => 'openai/gpt-oss-120b',
            'help' => 'Leave blank for the default. These vendors rename and retire models faster than the frontier labs, so a sudden run of failures on the AI Ops board is worth checking here first.',
        ],
        'OPENROUTER_API_KEY' => [
            'group' => 'Support tier', 'label' => 'OpenRouter API key', 'secret' => true, 'type' => 'text',
            'ph' => 'sk-or-…',
            'help' => 'One key, many models. Useful for trying a model before committing to its vendor — the field below is where you name it.',
        ],
        'AV_OPENROUTER_MODEL' => [
            'group' => 'Support tier', 'label' => 'OpenRouter model', 'secret' => false, 'type' => 'text',
            'ph' => 'meta-llama/llama-3.3-70b-instruct',
            'help' => 'Leave blank for the default. OpenRouter lists everything it fronts in the vendor/model form shown here, so this is the one field where changing a model also changes which company answers.',
        ],
        'TOGETHER_API_KEY' => [
            'group' => 'Support tier', 'label' => 'Together API key', 'secret' => true, 'type' => 'text',
            'ph' => '64 hex characters, no prefix',
            'help' => 'Open-weight hosting — the Llama, Qwen and Mistral families on somebody else\'s GPUs. Alone among these vendors it issues a key with no identifying prefix, so there is nothing to check it against by eye. Get one at api.together.xyz.',
        ],
        'AV_TOGETHER_MODEL' => [
            'group' => 'Support tier', 'label' => 'Together model', 'secret' => false, 'type' => 'text',
            'ph' => 'meta-llama/Llama-3.3-70B-Instruct-Turbo',
            'help' => 'Leave blank for the default. Together suffixes a model with -Turbo or -Lite to mark how heavily it is quantised, and the two are priced differently.',
        ],
        'DEEPSEEK_API_KEY' => [
            'group' => 'Support tier', 'label' => 'DeepSeek API key', 'secret' => true, 'type' => 'text',
            'ph' => 'sk-…',
            'help' => 'Cheap reasoning. Add it to a routing rule to use it.',
        ],
        'AV_DEEPSEEK_MODEL' => [
            'group' => 'Support tier', 'label' => 'DeepSeek model', 'secret' => false, 'type' => 'text',
            'ph' => 'deepseek-chat',
            'help' => 'Leave blank for the default. deepseek-reasoner is the slower, stronger sibling — worth it for a job that has to get an owner or a date right, wasted on reminder wording.',
        ],
        'CEREBRAS_API_KEY' => [
            'group' => 'Support tier', 'label' => 'Cerebras API key', 'secret' => true, 'type' => 'text',
            'ph' => 'csk-…',
            'help' => 'The fastest tokens per second of the support tier.',
        ],
        'AV_CEREBRAS_MODEL' => [
            'group' => 'Support tier', 'label' => 'Cerebras model', 'secret' => false, 'type' => 'text',
            'ph' => 'llama-3.3-70b',
            'help' => 'Leave blank for the default. Cerebras carries a short list of open-weight models rather than a catalogue.',
        ],
        'AV_LOCAL_BASE_URL' => [
            'group' => 'Support tier', 'label' => 'Local model endpoint', 'secret' => false, 'type' => 'url',
            'ph' => 'http://127.0.0.1:11434/v1',
            'help' => 'Ollama, llama.cpp or vLLM on this host. Costs nothing and sends nothing to a vendor — but shared hosting rarely has one. A local server needs no API key, so setting this or the model below is what marks it available at all.',
        ],
        'AV_LOCAL_MODEL' => [
            'group' => 'Support tier', 'label' => 'Local model', 'secret' => false, 'type' => 'text',
            'ph' => 'llama3.1',
            'help' => 'Whatever you have actually pulled — `ollama list` names them. Either this or the endpoint above marks the local provider available, so set it even when the endpoint is the default one.',
        ],

        /* ── The meeting notetaker (optional) ─────────────────────────── */
        // Attendee is the only third-party notetaker, and nothing here is
        // required: with these left blank, meetings are still scheduled and
        // invites still go out, and minutes come from Google's own transcript,
        // an uploaded recording or pasted text.
        'AV_MEET_BOT_PROVIDER' => [
            'group' => 'Meeting notetaker (optional)', 'label' => 'Notetaker', 'secret' => false, 'type' => 'enum',
            'options' => ['', 'attendee', 'none'],
            'help' => 'Optional — the site works without a notetaker. Blank uses Attendee when its API key is set, otherwise Google Meet\'s own transcription when Workspace is connected. "attendee" forces the Attendee bot. "none" switches the notetaker off regardless of keys.',
        ],
        'AV_ATTENDEE_API_KEY' => [
            'group' => 'Meeting notetaker (optional)', 'label' => 'Attendee API key', 'secret' => true, 'type' => 'text',
            'help' => 'Optional. Attendee is the open-source notetaker (github.com/attendee-labs/attendee) that joins the call, records and transcribes. Self-hosted it charges nothing per meeting, so it costs you a small always-on container. The recogniser is separate: Meet\'s own captions are free, or you add a Deepgram/OpenAI key inside Attendee and that provider bills you. Leave blank to run without it.',
        ],
        'AV_ATTENDEE_BASE_URL' => [
            'group' => 'Meeting notetaker (optional)', 'label' => 'Attendee instance URL', 'secret' => false, 'type' => 'url',
            'ph' => 'https://meetbot.your-domain.org',
            'help' => 'Your own instance. Leave blank to use the hosted service at app.attendee.dev — which is not free, so set this if the point was to avoid a per-meeting bill.',
        ],
        'AV_ATTENDEE_BOT_NAME' => [
            'group' => 'Meeting notetaker (optional)', 'label' => 'How the Attendee bot appears', 'secret' => false, 'type' => 'text',
            'ph' => 'Afrovanguard Notetaker',
            'help' => 'The name participants see in the meeting.',
        ],

        /* ── Web search ───────────────────────────────────────────────── */
        'AV_SEARCH_PROVIDER' => [
            'group' => 'Web search', 'label' => 'Provider', 'secret' => false, 'type' => 'enum',
            'options' => ['', 'brave', 'serper', 'google', 'tavily'],
            'help' => 'Blank picks whichever key below is set. Reading a page needs no key at all — only searching does.',
        ],
        'AV_BRAVE_API_KEY' => [
            'group' => 'Web search', 'label' => 'Brave Search key', 'secret' => true, 'type' => 'text',
            'help' => 'From api.search.brave.com.',
        ],
        'AV_SERPER_API_KEY' => [
            'group' => 'Web search', 'label' => 'serper.dev key', 'secret' => true, 'type' => 'text',
            'help' => 'Google results via serper.dev.',
        ],
        'AV_GOOGLE_CSE_KEY' => [
            'group' => 'Web search', 'label' => 'Google Programmable Search key', 'secret' => true, 'type' => 'text',
            'help' => 'Needs the search engine ID below as well — one without the other does nothing.',
        ],
        'AV_GOOGLE_CSE_CX' => [
            'group' => 'Web search', 'label' => 'Google search engine ID (cx)', 'secret' => false, 'type' => 'text',
            'help' => 'The cx value of your programmable search engine.',
        ],
        'AV_TAVILY_API_KEY' => [
            'group' => 'Web search', 'label' => 'Tavily key', 'secret' => true, 'type' => 'text',
            'help' => 'Tavily is built for LLM use and returns cleaner results than a general search API.',
        ],

        /* ── Brought in from .env (ADR 0110): read at run time, so a value set here applies at once. ── */
        'AV_RESEND_KEY' => [
            'group' => 'Email', 'label' => 'Resend API key', 'secret' => true, 'type' => 'text', 'ph' => 're_…',
            'help' => 'The third road on auto (after SMTP and Apps Script). From resend.com → API Keys, with sending access for the site\'s domain. A RESEND_KEY in config.php wins over this.',
        ],
        'PARTNERS_NOTIFY_EMAIL' => [
            'group' => 'Email', 'label' => 'Partnership enquiries go to', 'secret' => false, 'type' => 'email',
            'help' => 'Who is told when a partnership enquiry comes in from the site. Blank: the site\'s admin address.',
        ],
        'AV_TTS_ENGINE' => [
            'group' => 'Read aloud (text to speech)', 'label' => 'Voice service', 'secret' => false, 'type' => 'enum', 'options' => ['', 'openai', 'elevenlabs'],
            'help' => 'Blank (auto-detect): ElevenLabs when its key or a voice ID is set, otherwise OpenAI (with the OpenAI key from the OpenAI section).',
        ],
        'AV_ELEVENLABS_API_KEY' => [
            'group' => 'Read aloud (text to speech)', 'label' => 'ElevenLabs key', 'secret' => true, 'type' => 'text', 'ph' => 'sk_…',
            'help' => 'From elevenlabs.io → Profile → API keys. Setting it switches the voice to ElevenLabs.',
        ],
        'AV_TTS_API_KEY' => [
            'group' => 'Read aloud (text to speech)', 'label' => 'Separate key for read aloud', 'secret' => true, 'type' => 'text',
            'help' => 'Only if reading aloud should use a different key from the AI\'s. An ElevenLabs key starts sk_, an OpenAI one sk-.',
        ],
        'AV_TTS_VOICE' => [
            'group' => 'Read aloud (text to speech)', 'label' => 'OpenAI voice', 'secret' => false, 'type' => 'text', 'ph' => 'alloy',
            'help' => 'An OpenAI voice name: alloy, echo, fable, onyx, nova or shimmer.',
        ],
        'AV_TTS_VOICE_ID' => [
            'group' => 'Read aloud (text to speech)', 'label' => 'ElevenLabs voice ID', 'secret' => false, 'type' => 'text',
            'help' => 'The ID of the ElevenLabs voice to use (Voices → the voice → ID). Blank: ElevenLabs\' default voice.',
        ],
        'AV_TTS_MODEL' => [
            'group' => 'Read aloud (text to speech)', 'label' => 'Voice model', 'secret' => false, 'type' => 'text',
            'help' => 'Blank: tts-1 on OpenAI, eleven_turbo_v2_5 on ElevenLabs.',
        ],
        'AV_REC_AUDIENCE' => [
            'group' => 'Meeting recorder', 'label' => 'Who may use the recorder', 'secret' => false, 'type' => 'enum', 'options' => ['', 'all'],
            'help' => 'Blank: people signed in with an organisation address. all: every signed-in account.',
        ],
        'AV_REC_STORAGE' => [
            'group' => 'Meeting recorder', 'label' => 'Where recordings are kept', 'secret' => false, 'type' => 'enum', 'options' => ['', 'drive'],
            'help' => 'Blank: on this server (private folder). drive: moved to Google Drive once processed, when Drive is set up.',
        ],
        'AV_REC_RETAIN_DAYS' => [
            'group' => 'Meeting recorder', 'label' => 'Keep audio for (days)', 'secret' => false, 'type' => 'int', 'min' => 0, 'max' => 3650, 'default' => '30',
            'help' => 'After this many days a finished recording\'s audio is deleted; its transcript and notes stay. 0 keeps audio for ever.',
        ],
        'AV_REC_QUOTA_MB' => [
            'group' => 'Meeting recorder', 'label' => 'Storage limit (MB)', 'secret' => false, 'type' => 'int', 'min' => 1, 'max' => 1048576, 'default' => '2048',
            'help' => 'New recordings are refused once stored audio passes this.',
        ],
        'AV_REC_TRANSCRIBE_PARTS_DAY' => [
            'group' => 'Meeting recorder', 'label' => 'Parts transcribed a day', 'secret' => false, 'type' => 'int', 'min' => 1, 'max' => 10000, 'default' => '72',
            'help' => 'A cap on paid transcription: each part is a few minutes of audio.',
        ],
        'AV_REC_VOCAB' => [
            'group' => 'Meeting recorder', 'label' => 'Words to listen for', 'secret' => false, 'type' => 'text', 'ph' => 'Afrovanguard, VanQuest, CACENTRE',
            'help' => 'Names and terms, separated by commas, that transcription should spell right.',
        ],
        'AV_INDEXNOW' => [
            'group' => 'Search engines and analytics', 'label' => 'Tell search engines about new pages', 'secret' => false, 'type' => 'enum', 'options' => ['1', '0'], 'default' => '1',
            'help' => '1: new and changed pages are sent to Bing, Yandex and others through IndexNow (only on the live https site). 0: off.',
        ],
        'AV_INDEXNOW_KEY' => [
            'group' => 'Search engines and analytics', 'label' => 'IndexNow key', 'secret' => false, 'type' => 'text',
            'help' => 'Blank: the site makes and keeps its own. Set one only to match a key already verified with a search engine (8 to 128 letters, digits or dashes).',
        ],
        'AV_ANALYTICS_OFF' => [
            'group' => 'Search engines and analytics', 'label' => 'Visit counting', 'secret' => false, 'type' => 'enum', 'options' => ['0', '1'], 'default' => '0',
            'help' => '0: the site counts page visits itself (no cookies from others, nothing sent away). 1: off.',
        ],
    ];

    /**
     * What a choice needs to work: [setting, the values that need it ('*' = any value set),
     * the settings it needs, why]. A setting turned on with its key missing fails quietly at
     * the moment it is used; health() says so on the Setup screen instead (ADR 0112).
     */
    public const NEEDS = [
        ['AV_MAIL_TRANSPORT', ['gas'], ['AV_GAS_URL', 'AV_GAS_SECRET'], 'Mail is sent only through Apps Script'],
        ['AV_MAIL_TRANSPORT', ['resend'], ['AV_RESEND_KEY'], 'Mail is sent only through Resend'],
        ['AV_GAS_URL', '*', ['AV_GAS_SECRET'], 'The Apps Script URL is set'],
        ['AV_SMS_PROVIDER', ['termii'], ['AV_TERMII_API_KEY', 'AV_TERMII_SENDER_ID'], 'SMS is sent through Termii'],
        ['AV_SMS_PROVIDER', ['africastalking'], ['AV_AT_USERNAME', 'AV_AT_API_KEY'], 'SMS is sent through Africa’s Talking'],
        ['AV_KAPSO_API_KEY', '*', ['AV_KAPSO_PHONE_NUMBER_ID'], 'WhatsApp (Kapso) has a key'],
        ['AV_WA_PROVIDER', ['meta'], ['AV_META_WA_TOKEN', 'AV_KAPSO_PHONE_NUMBER_ID', 'AV_META_APP_SECRET', 'AV_META_VERIFY_TOKEN'], 'WhatsApp goes straight to Meta'],
        ['AV_ENGAGE_DELIVERY', ['worker'], ['AV_WORKER_SECRET'], 'Member messages are delivered by the worker'],
        ['AV_FORMGUARD_TURNSTILE', ['required'], ['AV_TURNSTILE_SITEKEY', 'AV_TURNSTILE_SECRET'], 'Forms require the Turnstile check'],
        ['AV_TURNSTILE_SITEKEY', '*', ['AV_TURNSTILE_SECRET'], 'The Turnstile site key is set'],
        ['AV_GOOGLE_CLIENT_ID', '*', ['AV_GOOGLE_CLIENT_SECRET'], 'Google sign-in has a client ID'],
        ['AV_WS_DIRECTORY_SYNC', ['daily'], ['AV_GDRIVE_SERVICE_ACCOUNT', 'AV_WS_SUBJECT'], 'The Workspace directory is synced daily'],
        ['AV_REC_STORAGE', ['drive'], ['AV_GDRIVE_SERVICE_ACCOUNT'], 'Recordings are kept in Google Drive'],
        ['GOOGLE_PLACES_KEY', '*', ['GOOGLE_PLACE_ID'], 'Google reviews have a key'],
        ['AV_SEARCH_PROVIDER', ['brave'], ['AV_BRAVE_API_KEY'], 'Web search uses Brave'],
        ['AV_SEARCH_PROVIDER', ['serper'], ['AV_SERPER_API_KEY'], 'Web search uses Serper'],
        ['AV_SEARCH_PROVIDER', ['google'], ['AV_GOOGLE_CSE_KEY', 'AV_GOOGLE_CSE_CX'], 'Web search uses Google'],
        ['AV_SEARCH_PROVIDER', ['tavily'], ['AV_TAVILY_API_KEY'], 'Web search uses Tavily'],
        ['AV_GOOGLE_CSE_KEY', '*', ['AV_GOOGLE_CSE_CX'], 'The Google search key is set'],
        ['AV_TTS_ENGINE', ['elevenlabs'], ['AV_ELEVENLABS_API_KEY', 'AV_TTS_VOICE_ID'], 'Read aloud uses ElevenLabs'],
        ['AV_MEET_BOT_PROVIDER', ['attendee'], ['AV_ATTENDEE_API_KEY'], 'The meeting notetaker uses Attendee'],
        ['AV_AGENT_PROVIDER', ['openai'], ['OPENAI_API_KEY'], 'The assistant uses OpenAI'],
        ['AV_AGENT_PROVIDER', ['anthropic'], ['ANTHROPIC_API_KEY'], 'The assistant uses Claude'],
        ['AV_AGENT_PROVIDER', ['gemini'], ['AV_GEMINI_API_KEY'], 'The assistant uses Gemini'],
        ['AV_AGENT_PROVIDER', ['groq'], ['GROQ_API_KEY'], 'The assistant uses Groq'],
        ['AV_AGENT_PROVIDER', ['openrouter'], ['OPENROUTER_API_KEY'], 'The assistant uses OpenRouter'],
        ['AV_AGENT_PROVIDER', ['together'], ['TOGETHER_API_KEY'], 'The assistant uses Together'],
        ['AV_AGENT_PROVIDER', ['deepseek'], ['DEEPSEEK_API_KEY'], 'The assistant uses DeepSeek'],
        ['AV_AGENT_PROVIDER', ['cerebras'], ['CEREBRAS_API_KEY'], 'The assistant uses Cerebras'],
        ['AV_AGENT_PROVIDER', ['local'], ['AV_LOCAL_BASE_URL'], 'The assistant uses a local model'],
    ];

    /** The keys any AI provider can run on: one of them must be set for the AI to work at all. */
    public const AI_KEYS = ['GROQ_API_KEY', 'ANTHROPIC_API_KEY', 'OPENAI_API_KEY', 'AV_GEMINI_API_KEY', 'OPENROUTER_API_KEY', 'TOGETHER_API_KEY', 'DEEPSEEK_API_KEY', 'CEREBRAS_API_KEY', 'AV_LOCAL_BASE_URL'];

    /**
     * What needs attention on the Setup screen, worst first: a stored key this site cannot read,
     * the AI switched on with no provider, a choice whose key is missing, a connection whose last
     * test failed. Each: ['level' => 'problem'|'warn', 'key', 'group', 'text'].
     */
    public static function health(): array
    {
        $out = [];
        $live = static fn(string $k): string => self::liveValue($k);
        foreach (self::unreadable() as $k) {
            $out[] = ['level' => 'problem', 'key' => $k, 'group' => (string) (self::DEFS[$k]['group'] ?? ''),
                      'text' => (self::DEFS[$k]['label'] ?? $k) . ' is stored but cannot be read back. Paste it again.'];
        }
        $aiOn = !class_exists('AvRules') || AvRules::bool('ai.enabled');
        $anyAi = false;
        foreach (self::AI_KEYS as $k) if ($live($k) !== '') { $anyAi = true; break; }
        if ($aiOn && !$anyAi) {
            $out[] = ['level' => 'problem', 'key' => 'GROQ_API_KEY', 'group' => (string) self::DEFS['GROQ_API_KEY']['group'],
                      'text' => 'The AI is switched on, but no AI provider has a key, so drafting, tailored messages and wish checks cannot run. Add one: Groq is the first the site tries.'];
        }
        foreach (self::NEEDS as [$when, $values, $needs, $why]) {
            $v = strtolower($live($when));
            if ($v === '' || ($values !== '*' && !in_array($v, $values, true))) continue;
            $missing = array_values(array_filter($needs, static fn($k) => $live($k) === ''));
            if (!$missing) continue;
            $names = array_map(static fn($k) => (string) (self::DEFS[$k]['label'] ?? $k), $missing);
            $out[] = ['level' => 'problem', 'key' => $missing[0], 'group' => (string) (self::DEFS[$missing[0]]['group'] ?? ''),
                      'text' => $why . ', but ' . implode(' and ', $names) . (count($names) === 1 ? ' is' : ' are') . ' not set.'];
        }
        foreach (self::lastTests() as $what => $t) {
            if ((int) $t['ok'] === 1) continue;
            $out[] = ['level' => 'warn', 'key' => '', 'test' => $what, 'group' => '',
                      'text' => 'The last test of ' . $t['label'] . ' failed (' . $t['at'] . '): ' . mb_substr((string) $t['detail'], 0, 200)];
        }
        return $out;
    }

    /** The last result of each connection test, by test key. */
    public static function lastTests(): array
    {
        self::ensure();
        $out = [];
        try {
            foreach (Database::pdo()->query('SELECT what, label, ok, detail, ms, tested_by, tested_at FROM av_settings_checks') as $r) {
                $out[(string) $r['what']] = ['label' => (string) $r['label'], 'ok' => (int) $r['ok'], 'detail' => (string) $r['detail'], 'ms' => (int) $r['ms'], 'by' => (string) $r['tested_by'], 'at' => (string) $r['tested_at']];
            }
        } catch (Throwable $e) { /* none kept */ }
        return $out;
    }

    /** Keep a test's result, so Setup can say when each connection last worked. The detail never holds a key (test() humanises errors). */
    public static function recordTest(string $what, array $r, string $by): void
    {
        if ($what === '' || mb_strlen($what) > 80) return;
        $label = null;
        foreach (self::testable() as $t) if ($t['key'] === $what) { $label = (string) $t['label']; break; }
        if ($label === null) return;   /* not a connection this site offers to test */
        self::ensure();
        try {
            $pdo = Database::pdo();
            $pdo->prepare('DELETE FROM av_settings_checks WHERE what = ?')->execute([$what]);
            $pdo->prepare('INSERT INTO av_settings_checks (what, label, ok, detail, ms, tested_by, tested_at) VALUES (?,?,?,?,?,?,?)')
                ->execute([$what, mb_substr($label, 0, 80), !empty($r['ok']) ? 1 : 0, mb_substr((string) ($r['detail'] ?? ''), 0, 500), (int) ($r['ms'] ?? 0), mb_substr($by, 0, 191), gmdate('Y-m-d H:i')]);
        } catch (Throwable $e) { error_log('[settings] recordTest: ' . $e->getMessage()); }
    }

    public static function keys(): array { return array_keys(self::DEFS); }
    public static function defined(string $k): bool { return isset(self::DEFS[$k]); }
    public static function isSecret(string $k): bool { return !empty(self::DEFS[$k]['secret']); }

    /* ════════════════════════════════════════════════════════════════
       Storage
       ════════════════════════════════════════════════════════════════ */

    public static function ensure(): void
    {
        if (self::$ready) return;
        self::$ready = true;
        try {
            Database::execSchema(Database::pdo(), "CREATE TABLE IF NOT EXISTS av_settings (
                setting_key VARCHAR(64) PRIMARY KEY,
                value TEXT NOT NULL DEFAULT '',
                is_secret INTEGER NOT NULL DEFAULT 0,
                updated_by VARCHAR(191) NOT NULL DEFAULT '',
                updated_at VARCHAR(32) NOT NULL DEFAULT ''
            );");
            /* The last result of each connection test (ADR 0112, migration 0062). */
            Database::execSchema(Database::pdo(), "CREATE TABLE IF NOT EXISTS av_settings_checks (
                what VARCHAR(80) PRIMARY KEY,
                label VARCHAR(80) NOT NULL DEFAULT '',
                ok INTEGER NOT NULL DEFAULT 0,
                detail TEXT NOT NULL DEFAULT '',
                ms INTEGER NOT NULL DEFAULT 0,
                tested_by VARCHAR(191) NOT NULL DEFAULT '',
                tested_at VARCHAR(32) NOT NULL DEFAULT ''
            );");
        } catch (Throwable $e) { error_log('[settings] ensure: ' . $e->getMessage()); }
    }

    /**
     * Stored settings, decrypted, memoised for the request.
     *
     * Guarded hard: this is reached from Config::get(), which runs very early and
     * on paths where the database may not exist yet. A failure here must degrade
     * to "nothing stored", never break the request.
     */
    /** @var array<string,bool> secrets present in the table that would not decrypt */
    private static array $unreadable = [];

    /** @var list<string> ciphertexts that only an older secret would open */
    private static array $staleKey = [];

    private static function all(): array
    {
        if (self::$memo !== null) return self::$memo;
        if (self::$reading) return [];              // re-entered via Config — bail
        self::$memo = [];
        if (!class_exists('Database')) return self::$memo;

        self::$reading = true;
        try {
            self::ensure();
            foreach (Database::pdo()->query('SELECT setting_key, value, is_secret FROM av_settings') as $r) {
                $k = (string) $r['setting_key'];
                $v = (string) $r['value'];
                if ((int) $r['is_secret'] === 1) {
                    $p = self::dec($v);
                    // A secret we cannot decrypt (APP_KEY changed, extension gone)
                    // is skipped rather than passed on as ciphertext, which would
                    // be sent to an API as if it were a key.
                    /* Read under an older secret: rewrite it under the
                       one in force now, so the next deploy — or the next
                       person to set APP_KEY — does not take it away
                       again. Best effort: a read must never fail because
                       a repair could not be written. */
                    if ($p !== null && self::$staleKey !== [] && in_array($v, self::$staleKey, true)) {
                        self::reseal($k, $p);
                    }
                    if ($p === null) {
                        /* Remembered, not only logged. A stored secret that
                           cannot be read back looks exactly like no secret
                           at all to every screen that asks — so the site
                           says "not set up" to somebody who set it up, and
                           the only trace is a log line nobody on shared
                           hosting will ever see. */
                        self::$unreadable[$k] = true;
                        error_log('[settings] cannot decrypt ' . $k . ' — skipping');
                        continue;
                    }
                    $v = $p;
                }
                if ($v !== '') self::$memo[$k] = $v;
            }
        } catch (Throwable $e) {
            error_log('[settings] load: ' . $e->getMessage());
        } finally {
            self::$reading = false;
        }
        return self::$memo;
    }

    /**
     * Re-encrypt a value under the secret in force now.
     *
     * Quiet and best effort. It is a repair, not a decision: the value
     * is unchanged and was already readable on this host a moment ago.
     */
    private static function reseal(string $key, string $plain): void
    {
        try {
            $enc = self::enc($plain);
            if ($enc === null) return;
            Database::pdo()
                ->prepare('UPDATE av_settings SET value = ? WHERE setting_key = ? AND is_secret = 1')
                ->execute([$enc, $key]);
            error_log('[settings] re-encrypted ' . $key . ' under the current APP_KEY');
        } catch (Throwable $e) {
            error_log('[settings] could not re-encrypt ' . $key . ': ' . $e->getMessage());
        }
    }

    /**
     * Secrets that ARE stored and cannot be read back.
     *
     * Almost always the APP_KEY: changed, lost, or different because the
     * site was moved or restored onto another host. Re-pasting the value
     * fixes it, because saving re-encrypts under the key in force now —
     * but only if somebody is told that is what is wrong.
     *
     * @return list<string>
     */
    public static function unreadable(): array
    {
        self::all();

        return array_keys(self::$unreadable);
    }

    /**
     * Whether a row for this setting exists at all, and who wrote it when —
     * never the value. "Not set up" covers both "never saved" and "saved and
     * since lost"; this is what tells them apart without a database console.
     *
     * @return array{by:string,at:string}|null
     */
    public static function storedRow(string $key): ?array
    {
        try {
            self::ensure();
            $q = Database::pdo()->prepare('SELECT updated_by, updated_at FROM av_settings WHERE setting_key = ?');
            $q->execute([$key]);
            $r = $q->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable $e) { return null; }

        return $r ? ['by' => (string) $r['updated_by'], 'at' => (string) $r['updated_at']] : null;
    }

    /**
     * Why a stored setting cannot be read, in words an operator can act on,
     * or '' when the store itself is fine (the value may simply be unset —
     * that is the caller's own business to describe).
     *
     * Two states belong to the STORE rather than to any one integration, and
     * a plain "is it set?" cannot tell either of them from "never entered":
     * the crypto is unavailable, and the value is there but will not decrypt.
     * Both were being re-derived per integration, and each screen that forgot
     * told the operator to paste a value that is already stored. There is one
     * of these now; GoogleWorkspace, AppsScriptMail and Config::diagnostics()
     * all ask it.
     *
     * Crypto is checked FIRST, and the order is the point: with no APP_KEY
     * nothing decrypts AND nothing can be saved, so "paste it again" sends
     * somebody round a loop they cannot leave.
     *
     * @param string $key   the DEFS key, e.g. AV_GAS_SECRET
     * @param string $what  how to name it to a person, e.g. "Apps Script secret"
     * @param string $where where it is pasted, when that is not the usual place
     */
    public static function whyUnreadable(string $key, string $what, string $where = 'Studio → Rules & AI → Setup'): string
    {
        $crypto = self::cryptoStatus();
        if (empty($crypto['ok'])) {
            return 'The ' . $what . ' cannot be read until this is fixed: ' . (string) $crypto['reason']
                . ' A value may already be stored — once the key is right it will either work again, '
                . 'or need pasting once more.';
        }
        if (in_array($key, self::unreadable(), true)) {
            return 'The ' . $what . ' IS stored on this site, but it cannot be read back — which happens when '
                . 'APP_KEY changes, or the site is moved or restored onto another host. Paste the '
                . $what . ' again in ' . $where . ': saving re-encrypts it under the key in force now.';
        }

        return '';
    }

    /** A stored setting, or null. Used by Config::get() before anything else. */
    public static function get(string $key): ?string
    {
        if (!isset(self::DEFS[$key])) return null;
        $all = self::all();
        return isset($all[$key]) && $all[$key] !== '' ? $all[$key] : null;
    }

    public static function flush(): void
    {
        self::$memo = null;
        self::$applied = false;
        self::$unreadable = [];
    }

    /**
     * Publish stored settings into the process environment.
     *
     * This is what makes the whole thing work without touching any consumer:
     * classes that read a bare getenv() — Meetings::botProvider() among them —
     * see a Studio value as if it had been exported. Called once from bootstrap.
     *
     * Only keys in the registry are ever published, so a compromised row cannot
     * introduce an arbitrary environment variable.
     */
    public static function apply(): void
    {
        if (self::$applied) return;
        self::$applied = true;

        $now = [];
        foreach (self::all() as $k => $v) {
            if (!isset(self::DEFS[$k]) || $v === '') continue;
            $now[$k] = $v;
        }

        // Withdraw anything we published earlier that is no longer stored.
        // Without this, clearing a key in the Studio leaves the old value live
        // for the rest of the request — so the Setup screen would say "unset"
        // while the provider it belongs to still reported itself configured.
        foreach (self::$published as $k => $_) {
            if (isset($now[$k])) continue;
            // Hand the key back to the real environment if it had one, rather
            // than deleting a value we never owned.
            $orig = isset($_SERVER[$k]) ? (string) $_SERVER[$k] : '';
            if ($orig !== '') { putenv($k . '=' . $orig); $_ENV[$k] = $orig; }
            else { putenv($k); unset($_ENV[$k]); }
            unset(self::$published[$k]);
        }

        foreach ($now as $k => $v) {
            putenv($k . '=' . $v);
            $_ENV[$k] = $v;
            self::$published[$k] = true;
        }
    }

    /**
     * Where the value in force actually comes from, per key:
     *   studio | config | env | unset
     * plus whether a Studio value is shadowing something from the environment,
     * because a silent override is the confusing kind.
     */
    public static function sourceOf(string $key): array
    {
        $stored = self::get($key) !== null;

        // Read the underlying environment WITHOUT our own apply() in the way, so
        // "shadowing" means something. $_SERVER is untouched by putenv().
        $envRaw = '';
        if (defined($key) && (string) constant($key) !== '') $envRaw = 'config';
        elseif (isset($_SERVER[$key]) && (string) $_SERVER[$key] !== '') $envRaw = 'env';

        if ($stored) return ['source' => 'studio', 'shadowing' => $envRaw];
        if ($envRaw !== '') return ['source' => $envRaw, 'shadowing' => ''];
        // getenv() may still hold a value from the .env loader.
        $e = getenv($key);
        if ($e !== false && $e !== '') return ['source' => 'env', 'shadowing' => ''];
        return ['source' => 'unset', 'shadowing' => ''];
    }

    /**
     * Every setting, grouped, for the Studio.
     *
     * A secret's value is NEVER included — only whether one is set and a masked
     * preview. There is deliberately no way to read a stored key back out through
     * the API, signed in or not.
     */
    public static function describe(): array
    {
        $groups = [];
        $meta = [];
        try {
            self::ensure();
            foreach (Database::pdo()->query('SELECT setting_key, updated_by, updated_at FROM av_settings') as $r) {
                $meta[(string) $r['setting_key']] = ['by' => (string) $r['updated_by'], 'at' => (string) $r['updated_at']];
            }
        } catch (Throwable $e) { /* no provenance */ }

        foreach (self::DEFS as $key => $d) {
            $src = self::sourceOf($key);
            $live = self::liveValue($key);
            $secret = !empty($d['secret']);

            $groups[$d['group']][] = [
                'key'        => $key,
                'label'      => $d['label'],
                'help'       => (string) ($d['help'] ?? ''),
                'type'       => (string) ($d['type'] ?? 'text'),
                'options'    => array_values((array) ($d['options'] ?? [])),
                'default'    => (string) ($d['default'] ?? ''),
                'placeholder'=> (string) ($d['ph'] ?? ''),
                'secret'     => $secret,
                'is_set'     => $live !== '',
                /* Stored, and unreadable. Not the same as unset, and the
                   remedy is different: paste it again to re-encrypt it
                   under the APP_KEY in force now. */
                'unreadable' => in_array($key, self::unreadable(), true),
                // A secret shows only a masked tail; a plain setting shows itself.
                'value'      => $secret ? '' : $live,
                'preview'    => $secret ? self::maskOf($live) : '',
                /* A fingerprint identifies a key without printing it, so
                   two sides can confirm they hold the same one. The gate
                   secret's, to compare with the gate's when it is refused;
                   the CFIS key's, to compare with what finance shows after
                   pairing. */
                'fingerprint'=> self::fingerprintOf($key, $live),
                'source'     => $src['source'],
                'shadowing'  => $src['shadowing'],
                'updated_by' => $meta[$key]['by'] ?? '',
                'updated_at' => $meta[$key]['at'] ?? '',
            ];
        }
        $out = [];
        foreach ($groups as $name => $fields) $out[] = ['group' => $name, 'fields' => $fields];
        /* Said out loud, next to the crypto banner: a key that is in the
           table and cannot be decrypted is the one failure that looks
           identical to no key at all. */
        return ['groups' => $out, 'crypto' => self::cryptoStatus(), 'unreadable' => self::unreadable(), 'health' => self::health()];
    }

    /** The 16 characters that identify a key, where a key has such a thing. */
    private static function fingerprintOf(string $key, string $live): string
    {
        if ($live === '') return '';
        if ($key === 'GATE_PASS_SECRET' && class_exists('GatePass')) return GatePass::fingerprint($live);
        if ($key === 'CFIS_SECRET' && class_exists('CfisPairing')) return CfisPairing::fingerprint($live);

        return '';
    }

    /** The value actually in force for a key, from any source. */
    private static function liveValue(string $key): string
    {
        $s = self::get($key);
        if ($s !== null) return $s;
        if (defined($key) && (string) constant($key) !== '') return (string) constant($key);
        $e = getenv($key);
        return ($e !== false) ? (string) $e : '';
    }

    /** "sk-ant-…4f2a" — enough to recognise a key, not enough to use it. */
    private static function maskOf(string $v): string
    {
        if ($v === '') return '';
        $len = strlen($v);
        if ($len <= 8) return self::MASK;
        return substr($v, 0, 6) . '…' . substr($v, -4);
    }

    /* ════════════════════════════════════════════════════════════════
       Writing
       ════════════════════════════════════════════════════════════════ */

    /**
     * Save (or clear) settings. An empty value clears the override, returning the
     * key to whatever the environment provides.
     *
     * The masked placeholder is treated as "leave it alone", so an administrator
     * editing the model name next to a stored key does not wipe the key by
     * submitting the form.
     *
     * @return array{ok:bool, saved:int, errors:array<string,string>}
     */
    public static function save(array $values, string $actor = ''): array
    {
        self::ensure();
        $errors = []; $saved = 0;

        foreach ($values as $key => $raw) {
            $key = (string) $key;
            if (!isset(self::DEFS[$key])) { $errors[$key] = 'Unknown setting.'; continue; }
            $d = self::DEFS[$key];
            /* An 'action' is a button that happens to need a value typed
               beside it — a pairing code, redeemed once and then worthless.
               It is NOT a setting, and storing one would put a live
               credential in av_settings where nobody would think to look
               for it. Refused here as well as left out of the Studio's save
               payload, because a hand-made request reaches this and not the
               page. */
            if (($d['type'] ?? '') === 'action') { $errors[$key] = 'That is an action, not a setting — it is not stored.'; continue; }
            $val = trim((string) $raw);

            // Unchanged masked secret — nothing to do.
            if (!empty($d['secret']) && $val === self::MASK) continue;
            /* The masked preview copied by hand. Skipping it quietly reported
               the save as fine while nothing was stored; say what happened. */
            if (!empty($d['secret']) && strpos($val, '…') !== false) {
                $errors[$key] = 'That is the masked preview, not the value — paste the real one (it never contains “…”).';
                continue;
            }

            if ($val === '') {
                try {
                    Database::pdo()->prepare('DELETE FROM av_settings WHERE setting_key = ?')->execute([$key]);
                    $saved++;
                } catch (Throwable $e) { $errors[$key] = 'Could not clear that setting.'; }
                continue;
            }

            // Validate before storing, so a typo is caught here and not at the
            // next API call.
            $bad = self::validate($key, $val);
            if ($bad !== '') { $errors[$key] = $bad; continue; }
            // A key pasted with its line breaks is stored as one compact line.
            if (($d['type'] ?? '') === 'json') $val = (string) json_encode(json_decode($val, true), JSON_UNESCAPED_SLASHES);

            $store = $val; $isSecret = 0;
            if (!empty($d['secret'])) {
                $enc = self::enc($val);
                if ($enc === null) {
                    // Never fall back to plaintext for a credential.
                    $errors[$key] = self::cryptoStatus()['reason'] ?: 'Cannot encrypt — refusing to store a key in plain text.';
                    continue;
                }
                $store = $enc; $isSecret = 1;
            }

            try {
                $db = Database::pdo();
                $db->prepare('DELETE FROM av_settings WHERE setting_key = ?')->execute([$key]);
                $db->prepare('INSERT INTO av_settings (setting_key, value, is_secret, updated_by, updated_at) VALUES (?,?,?,?,?)')
                   ->execute([$key, $store, $isSecret, mb_substr($actor, 0, 191), gmdate('c')]);
                /* Read it back before calling it saved. A secret that went in
                   and will not come out is the state every screen then reports
                   as "not set up" — catch it here, while the operator is still
                   looking at the field. */
                if ($isSecret) {
                    $back = $db->prepare('SELECT value FROM av_settings WHERE setting_key = ?');
                    $back->execute([$key]);
                    $got = $back->fetchColumn();
                    if ($got === false || self::dec((string) $got) !== $val) {
                        $errors[$key] = $got === false
                            ? 'The database accepted the value but does not have it — nothing is stored. Check System → health → Database.'
                            : 'Stored, but it does not read back as what was pasted (the stored copy was cut short or cannot be decrypted). Nothing usable is stored; check System → health.';
                        $db->prepare('DELETE FROM av_settings WHERE setting_key = ?')->execute([$key]);
                        continue;
                    }
                }
                $saved++;
            } catch (Throwable $e) {
                error_log('[settings] save: ' . $e->getMessage());
                $errors[$key] = 'Could not save that setting.';
            }
        }

        if ($saved > 0) {
            self::flush();
            self::apply();
            if (class_exists('AiKnowledge')) { try { AiKnowledge::invalidate(); } catch (Throwable $e) {} }
            if (class_exists('Events')) { try { Events::emit('settings.changed', ['keys' => array_keys($values)]); } catch (Throwable $e) {} }
        }
        return ['ok' => $errors === [], 'saved' => $saved, 'errors' => $errors];
    }

    /** '' when acceptable, else why not. */
    private static function validate(string $key, string $val): string
    {
        $d = self::DEFS[$key];
        $type = (string) ($d['type'] ?? 'text');

        if ($type === 'enum') {
            $opts = (array) ($d['options'] ?? []);
            return in_array($val, $opts, true) ? '' : 'Must be one of: ' . implode(', ', array_filter($opts)) . '.';
        }
        if ($type === 'url') {
            if (!preg_match('#^https?://#i', $val)) return 'Must be an http or https URL.';
            if (!filter_var($val, FILTER_VALIDATE_URL)) return 'That is not a valid URL.';
            if ($key === 'AV_GAS_URL') {
                // `/dev` answers only the script's owner, signed in, in a browser —
                // it works when they try it and never from this server.
                $path = rtrim((string) parse_url($val, PHP_URL_PATH), '/');
                if (stripos($val, 'https://') !== 0) return 'The Apps Script address starts https://script.google.com/.';
                if (!str_ends_with($path, '/exec')) {
                    return 'The address must end in /exec — copy the Web app URL from Deploy → Manage deployments, not the editor’s address and not the one ending /dev.';
                }
            }
            return '';
        }
        if ($type === 'email') {
            return filter_var($val, FILTER_VALIDATE_EMAIL) ? '' : 'Must be an email address.';
        }
        if ($type === 'int') {
            if (!preg_match('/^\d{1,9}$/', $val)) return 'Must be a whole number.';
            $n = (int) $val;
            if (isset($d['min']) && $n < (int) $d['min']) return 'At least ' . (int) $d['min'] . '.';
            if (isset($d['max']) && $n > (int) $d['max']) return 'At most ' . (int) $d['max'] . '.';
            return '';
        }
        if ($key === 'AV_INDEXNOW_KEY' && !preg_match('/^[A-Za-z0-9-]{8,128}$/', $val)) return '8 to 128 letters, digits or dashes.';
        if ($type === 'json') return self::validateServiceAccount($val);
        if ($key === 'AV_GOOGLE_CLIENT_ID' && !preg_match('/^[0-9]+-[a-z0-9]+\.apps\.googleusercontent\.com$/i', $val)) {
            return 'A Google OAuth client ID ends in .apps.googleusercontent.com — copy the Client ID, not the project number or the secret.';
        }
        if (strlen($val) > 4000) return 'Too long.';
        // A pasted key with whitespace or quotes in it is the commonest setup
        // mistake and produces a baffling 401 later — reject it here instead.
        if (!empty($d['secret']) && preg_match('/[\s"\']/', $val)) {
            return 'That looks like it has quotes or spaces in it — paste the key on its own.';
        }
        return '';
    }

    /**
     * A Google service-account key, checked the way Google will check it: the
     * right type, an email to sign as, and a private key openssl can read.
     * A secret's usual rule (no quotes, no spaces) cannot apply to JSON.
     */
    private static function validateServiceAccount(string $val): string
    {
        if (strlen($val) > 12000) return 'Too long for a service-account key.';
        $j = json_decode($val, true);
        if (!is_array($j)) return 'That is not JSON. Paste the whole downloaded key file, from { to }.';
        if (($j['type'] ?? '') !== 'service_account') return 'That JSON is not a service-account key (its "type" should be "service_account"). An OAuth client file will not work here.';
        if (empty($j['client_email']) || !filter_var((string) $j['client_email'], FILTER_VALIDATE_EMAIL)) return 'The key has no client_email.';
        $pk = (string) ($j['private_key'] ?? '');
        if ($pk === '' || !function_exists('openssl_pkey_get_private') || openssl_pkey_get_private($pk) === false) return 'The key’s private_key cannot be read. Download a fresh JSON key and paste it unedited.';
        return '';
    }

    public static function clear(string $key, string $actor = ''): bool
    {
        if (!isset(self::DEFS[$key])) return false;
        return !empty(self::save([$key => ''], $actor)['ok']);
    }

    /* ════════════════════════════════════════════════════════════════
       Crypto — same scheme as GoogleWorkspaceUser
       ════════════════════════════════════════════════════════════════ */

    /** Whether secrets can be stored at all, and why not if they cannot. */
    public static function cryptoStatus(): array
    {
        $secret = function_exists('av_secret') ? av_secret() : '';
        if ($secret === '') {
            return ['ok' => false, 'reason' => 'No APP_KEY is set, so a key cannot be encrypted. Set APP_KEY (a long random string) before storing credentials here.'];
        }
        if (!function_exists('sodium_crypto_secretbox') && !function_exists('openssl_encrypt')) {
            return ['ok' => false, 'reason' => 'Neither libsodium nor OpenSSL is available on this host, so credentials cannot be encrypted.'];
        }

        /* Working, but on the fallback key. av_secret() prefers APP_KEY
           and otherwise generates one into the database — which means
           the credentials here are locked with a key kept beside them,
           and anyone who reads the database reads them too. Worth
           saying while everything still works, rather than after. */
        $onFallback = !(defined('APP_KEY') && APP_KEY) && !getenv('APP_KEY') && !getenv('AV_APP_KEY');

        return ['ok' => true, 'reason' => '', 'weak' => $onFallback, 'weak_reason' => $onFallback
            ? 'No APP_KEY is set, so stored credentials are encrypted with a key kept in the database '
                .'beside them — which protects against very little. Set APP_KEY in config.php. Adding it '
                .'is safe: anything already stored is re-encrypted under it the next time it is read.'
            : ''];
    }

    private static function key(?string $secret = null): string
    {
        $secret ??= function_exists('av_secret') ? av_secret() : '';

        return hash('sha256', 'avset|' . $secret, true);
    }

    /**
     * Every secret this host could plausibly have encrypted with.
     *
     * av_secret() prefers APP_KEY and falls back to one generated once and
     * kept in app_meta (lib/security.php) — which means the encryption key
     * CHANGES SILENTLY the day somebody adds APP_KEY, or the day an upload
     * drops it from config.php. Everything stored before that moment stops
     * decrypting, every screen that asks says "not set up", and the only
     * trace is a log line.
     *
     * So a read tries the current secret first and then the others this
     * host could have used. Nothing is weakened: these are the same
     * secrets, on the same machine, that this site would already accept —
     * the alternative is a credential that is present, correct, and
     * unreachable.
     *
     * @return list<string>
     */
    private static function candidateSecrets(): array
    {
        $out = [];
        if (function_exists('av_secret')) $out[] = av_secret();
        if (defined('APP_KEY') && APP_KEY) $out[] = (string) APP_KEY;
        $env = getenv('APP_KEY') ?: getenv('AV_APP_KEY');
        if ($env) $out[] = (string) $env;
        if (function_exists('av_secret_generated')) $out[] = av_secret_generated();
        if (defined('ADMIN_TOKEN') && ADMIN_TOKEN) $out[] = (string) ADMIN_TOKEN;

        return array_values(array_unique(array_filter($out, fn ($k) => (string) $k !== '')));
    }

    /** Encrypt, or null when we must refuse. */
    private static function enc(string $plain): ?string
    {
        if ($plain === '') return '';
        if (!self::cryptoStatus()['ok']) return null;
        try {
            if (function_exists('sodium_crypto_secretbox')) {
                $n = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
                return 's1:' . base64_encode($n . sodium_crypto_secretbox($plain, $n, self::key()));
            }
            $n = random_bytes(12); $tag = '';
            $c = openssl_encrypt($plain, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $n, $tag);
            return $c === false ? null : 'o1:' . base64_encode($n . $tag . $c);
        } catch (Throwable $e) { error_log('[settings] enc: ' . $e->getMessage()); return null; }
    }

    private static function dec(string $blob): ?string
    {
        if ($blob === '') return '';

        foreach (self::candidateSecrets() as $i => $secret) {
            $p = self::decWith($blob, $secret);
            if ($p !== null) {
                /* Read with something other than the current secret: the
                   row is correct and stored under a key this host has
                   since stopped using. Say so, so the caller can put it
                   right rather than leaving a live credential one deploy
                   from unreadable. */
                if ($i > 0) self::$staleKey[] = $blob;

                return $p;
            }
        }

        return null;
    }

    private static function decWith(string $blob, string $secret): ?string
    {
        try {
            if (strncmp($blob, 's1:', 3) === 0 && function_exists('sodium_crypto_secretbox_open')) {
                $raw = base64_decode(substr($blob, 3), true);
                if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) return null;
                $n = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
                $p = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $n, self::key($secret));
                return $p === false ? null : $p;
            }
            if (strncmp($blob, 'o1:', 3) === 0 && function_exists('openssl_decrypt')) {
                $raw = base64_decode(substr($blob, 3), true);
                if ($raw === false || strlen($raw) <= 28) return null;
                $p = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::key($secret), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
                return $p === false ? null : $p;
            }
        } catch (Throwable $e) { error_log('[settings] dec: ' . $e->getMessage()); }
        return null;
    }

    /* ════════════════════════════════════════════════════════════════
       Live connection tests
       ────────────────────────────────────────────────────────────────
       A key that is present but wrong looks exactly like a key that works,
       until the next meeting ends and produces no minutes. These make the real
       call — the cheapest one each provider offers — so an administrator finds
       out while they are still on the settings screen.
       ════════════════════════════════════════════════════════════════ */

    /** What can be tested, and whether it is worth offering right now. */
    private static bool $inTestable = false;

    public static function testable(): array
    {
        $out = [
            ['key' => 'anthropic', 'label' => 'Claude', 'ready' => class_exists('AvBot') && AvBot::configured()],
            ['key' => 'gemini',    'label' => 'Gemini', 'ready' => class_exists('Gemini') && Gemini::configured()],
            ['key' => 'openai',    'label' => 'OpenAI', 'ready' => class_exists('OpenAi') && OpenAi::configured()],
            ['key' => 'attendee',  'label' => 'Attendee notetaker', 'ready' => class_exists('AttendeeBot') && AttendeeBot::configured()],
            ['key' => 'search',    'label' => 'Web search', 'ready' => class_exists('AvWeb') && AvWeb::searchProvider() !== ''],
            ['key' => 'apps_script', 'label' => 'Apps Script mail', 'ready' => class_exists('AppsScriptMail') && AppsScriptMail::configured()],
            ['key' => 'google_signin', 'label' => 'Google sign-in', 'ready' => class_exists('GoogleAuth') && GoogleAuth::configured()],
            ['key' => 'google_workspace', 'label' => 'Google Workspace', 'ready' => class_exists('GoogleWorkspace') && GoogleWorkspace::configured(),
             /* Why it is not ready, said beside the button. A key set in
                config.php that this site cannot read (defined twice, left on
                the empty template line, under another name) made the button
                disabled and the press silent — "testing does nothing". */
             'why' => class_exists('GoogleWorkspace') && !GoogleWorkspace::configured() ? GoogleWorkspace::whyNotConfigured() : ''],
        ];
        /* Groq and the other OpenAI-compatible providers (ADR 0110): each with a key gets its own test,
           and "the AI as the site uses it" sends one short request down the route member messages use. */
        if (class_exists('AiCompat')) {
            foreach (AiCompat::handles() as $h) {
                if ($h === 'local' || !AiCompat::configured($h)) continue;
                $out[] = ['key' => 'compat:' . $h, 'label' => AiCompat::label($h), 'ready' => true];
            }
        }
        $on = !class_exists('AvRules') || AvRules::bool('ai.enabled');
        $route = class_exists('AvRouter') && AvRouter::available(AvRouter::JOB_BULK);
        $out[] = ['key' => 'route', 'label' => 'the AI as the site uses it', 'ready' => $on && $route,
                  'why' => !$on ? 'The AI is switched off: Rules → AI → “AI assistance enabled”.' : (!$route ? 'No AI provider has a key: add one above (Groq is the first the site tries for member messages).' : '')];
        /* When each last worked, or did not (ADR 0112). */
        if (!self::$inTestable) {
            self::$inTestable = true;
            try { $last = self::lastTests(); } finally { self::$inTestable = false; }
            foreach ($out as &$t) $t['last'] = $last[$t['key']] ?? null;
            unset($t);
        }
        return $out;
    }

    /**
     * Probe one provider.
     *
     * @return array{ok:bool, detail:string, ms:int}
     */
    public static function test(string $what): array
    {
        $t0 = microtime(true);
        $r = ['ok' => false, 'detail' => 'Unknown test.'];
        try {
            switch ($what) {
                case 'anthropic': $r = self::testAnthropic(); break;
                case 'gemini':    $r = self::testGemini(); break;
                case 'openai':    $r = self::testOpenAi(); break;
                case 'attendee':  $r = self::testAttendee(); break;
                case 'search':    $r = self::testSearch(); break;
                case 'apps_script': $r = self::testAppsScript(); break;
                case 'google_signin': $r = self::testGoogleSignin(); break;
                case 'google_workspace': $r = self::testGoogleWorkspace(); break;
                case 'route': $r = self::testRoute(); break;
                default:
                    if (str_starts_with($what, 'compat:')) $r = self::testCompat(substr($what, 7));
            }
        } catch (Throwable $e) {
            error_log('[settings] test ' . $what . ': ' . $e->getMessage());
            $r = ['ok' => false, 'detail' => 'The test failed: ' . $e->getMessage()];
        }
        $r['ms'] = (int) round((microtime(true) - $t0) * 1000);
        return $r;
    }

    private static function testAnthropic(): array
    {
        if (!class_exists('AvBot') || !AvBot::configured()) return ['ok' => false, 'detail' => 'No Claude API key is set.'];
        // One token is enough to prove the key and the model name are both good.
        $res = AvBot::rawMessages([
            'max_tokens' => 1,
            'messages'   => [['role' => 'user', 'content' => 'ping']],
        ]);
        if (isset($res['__error'])) return ['ok' => false, 'detail' => self::humanise((string) $res['__error'])];
        return ['ok' => true, 'detail' => 'Connected · model ' . AvBot::model()];
    }

    private static function testGemini(): array
    {
        if (!class_exists('Gemini') || !Gemini::configured()) return ['ok' => false, 'detail' => 'No Gemini API key is set.'];
        $res = Gemini::generate('Reply with the single word: ok', ['max_tokens' => 64, 'temperature' => 0]);
        if (empty($res['ok'])) return ['ok' => false, 'detail' => self::humanise((string) ($res['error'] ?? 'Failed.'))];
        return ['ok' => true, 'detail' => 'Connected · model ' . Gemini::model()];
    }

    /** One OpenAI-compatible provider (Groq, OpenRouter, …): a one-word answer proves the key and the model. */
    private static function testCompat(string $h): array
    {
        if (!class_exists('AiCompat') || !AiCompat::knows($h)) return ['ok' => false, 'detail' => 'Unknown provider.'];
        if (!AiCompat::configured($h)) return ['ok' => false, 'detail' => 'No ' . AiCompat::label($h) . ' key is set.'];
        $res = AiCompat::generate($h, 'Reply with the single word: ok', ['max_tokens' => 8, 'temperature' => 0]);
        if (empty($res['ok'])) return ['ok' => false, 'detail' => self::humanise((string) ($res['error'] ?? 'Failed.'))];
        return ['ok' => true, 'detail' => 'Connected · model ' . AiCompat::model($h)];
    }

    /** The AI the way member messages, wishes and drafting reach it: the bulk route, with its fallbacks. */
    private static function testRoute(): array
    {
        if (class_exists('AvRules') && !AvRules::bool('ai.enabled')) return ['ok' => false, 'detail' => 'The AI is switched off: Rules → AI → “AI assistance enabled”.'];
        if (!class_exists('AvRouter') || !AvRouter::available(AvRouter::JOB_BULK)) return ['ok' => false, 'detail' => 'No AI provider has a key.'];
        $res = AvRouter::complete(AvRouter::JOB_BULK, 'Reply with the single word: ok', ['max_tokens' => 8, 'temperature' => 0, 'actor' => 'setup.test']);
        $tried = implode(' → ', array_map(static fn($t) => is_array($t) ? (string) ($t['provider'] ?? $t['handle'] ?? '') : (string) $t, (array) ($res['tried'] ?? [])));
        if (empty($res['ok'])) return ['ok' => false, 'detail' => self::humanise((string) ($res['error'] ?? 'Failed.')) . ($tried !== '' ? ' (tried ' . $tried . ')' : '')];
        return ['ok' => true, 'detail' => 'Answered by ' . (string) $res['provider'] . ($res['model'] ? ' · ' . $res['model'] : '')];
    }

    private static function testOpenAi(): array
    {
        if (!class_exists('OpenAi') || !OpenAi::configured()) return ['ok' => false, 'detail' => 'No OpenAI API key is set.'];
        $res = OpenAi::generate('Reply with the single word: ok', ['max_tokens' => 8, 'temperature' => 0]);
        if (empty($res['ok'])) return ['ok' => false, 'detail' => self::humanise((string) ($res['error'] ?? 'Failed.'))];
        return ['ok' => true, 'detail' => 'Connected · model ' . OpenAi::model()];
    }

    private static function testAttendee(): array
    {
        if (!class_exists('AttendeeBot') || !AttendeeBot::configured()) return ['ok' => false, 'detail' => 'No Attendee API key is set.'];
        // Ask about a bot id that cannot exist. A reachable instance with a good
        // key answers 404 ("no such bot"), which is the pass; anything else — a
        // rejected key, a wrong URL, a container that is not running — is a fail.
        // Reporting "reachable" for all three, as an earlier version did, is
        // exactly the false green this screen exists to prevent.
        $p = AttendeeBot::ping();
        if (empty($p['ok'])) return ['ok' => false, 'detail' => self::humanise((string) ($p['error'] ?? 'Could not reach Attendee.'))];
        $where = AttendeeBot::selfHosted()
            ? 'your own instance — free per meeting'
            : 'the hosted service at app.attendee.dev, which is billed per meeting. Set an instance URL to self-host it instead.';
        return ['ok' => true, 'detail' => 'Connected · ' . $where];
    }

    private static function testSearch(): array
    {
        if (!class_exists('AvWeb')) return ['ok' => false, 'detail' => 'Web layer unavailable.'];
        $p = AvWeb::searchProvider();
        if ($p === '') return ['ok' => false, 'detail' => 'No search provider key is set.'];
        // Search is gated by a rule as well as a key; test the credential
        // regardless, so an administrator can verify it before switching on.
        $wasOff = class_exists('AvRules') && !AvRules::bool('ai.web_access');
        $res = AvWeb::search('Afrovanguard', 1);
        if (isset($res['error'])) {
            $hint = $wasOff ? ' (web access is also switched off in the rules)' : '';
            return ['ok' => false, 'detail' => self::humanise((string) $res['error']) . $hint];
        }
        $n = count((array) ($res['results'] ?? []));
        return ['ok' => true, 'detail' => 'Connected · ' . $p . ' returned ' . $n . ' result' . ($n === 1 ? '' : 's')
            . ($wasOff ? ' — remember web access is still off in the rules' : '')];
    }

    /** Ask the Apps Script how much it may still send today. Sends nothing. */
    private static function testAppsScript(): array
    {
        if (!class_exists('AppsScriptMail') || !AppsScriptMail::configured()) {
            return ['ok' => false, 'detail' => 'Set both the Apps Script web-app URL and its secret first.'];
        }
        $c = AppsScriptMail::boot()->check();
        // Already an operator sentence — not passed through humanise(), which
        // would turn "quota" into "rate-limited" and lose the instructions.
        return ['ok' => (bool) $c['ok'], 'detail' => (string) $c['detail']];
    }

    private static function testGoogleSignin(): array
    {
        if (!class_exists('GoogleAuth') || !GoogleAuth::configured()) return ['ok' => false, 'detail' => 'Set the OAuth client ID and secret first.'];
        $p = GoogleAuth::probeClient();
        return ['ok' => (bool) $p['ok'], 'detail' => (string) $p['detail']];
    }

    private static function testGoogleWorkspace(): array
    {
        if (!class_exists('GoogleWorkspace')) return ['ok' => false, 'detail' => 'Google Workspace support is not installed.'];
        /* The reason, not "paste the key first" — a key that IS stored and
           cannot be decrypted was being answered with an instruction the
           operator had already followed. */
        if (!GoogleWorkspace::configured()) return ['ok' => false, 'detail' => GoogleWorkspace::whyNotConfigured()];
        $p = GoogleWorkspace::probe();
        if (empty($p['token_ok'])) {
            /* The cause, by name. "Google refused" was said for every failure —
               including a key this server could not sign with, a server that
               could not reach Google, and a clock Google would not accept —
               and each of those is fixed somewhere different. */
            $err = (string) ($p['error'] ?? '');
            $who = 'Service account ' . (string) ($p['service_account'] ?? '?') . ' (client ID ' . (string) ($p['client_id'] ?? '?') . ')'
                . ((string) ($p['subject'] ?? '') !== '' ? ', acting for ' . $p['subject'] : ', acting for nobody — set “Admin to act as”');
            $clock = isset($p['clock_skew']) && $p['clock_skew'] !== null && abs((int) $p['clock_skew']) > 120
                ? ' This server’s clock is ' . abs((int) $p['clock_skew']) . ' seconds ' . ((int) $p['clock_skew'] > 0 ? 'ahead of' : 'behind') . ' Google’s.' : '';
            if (str_contains($err, 'unauthorized_client')) {
                $fix = 'In the Google Admin console → Security → API controls → Domain-wide delegation, add client ID ' . (string) ($p['client_id'] ?? '')
                    . ' with exactly these scopes: ' . GoogleWorkspace::delegationLine() . '. It can take a while to take effect.';
            } else {
                $fix = GoogleWorkspace::explain($err !== '' ? $err : 'no reason given');
            }
            return ['ok' => false, 'detail' => $who . ' — ' . ($err !== '' ? $err : 'no reason given') . '. ' . $fix . $clock];
        }
        $bits = ['signed in as ' . (string) $p['service_account'] . ((string) ($p['subject'] ?? '') !== '' ? ' acting for ' . $p['subject'] : '')];
        foreach (['calendar_read' => 'calendar', 'drive' => 'Drive folder', 'directory' => 'directory', 'groups' => 'groups',
                  'schedule' => 'scheduling a meeting with a Meet link' . ((string) ($p['schedule_as'] ?? '') !== '' ? ' (as ' . $p['schedule_as'] . ')' : ''),
                  'meet_api' => 'Meet API (attendance, transcripts)', 'chat_api' => 'Google Chat API'] as $k => $label) {
            $e = (string) ($p[$k === 'calendar_read' ? 'calendar_error' : $k . '_error'] ?? '');
            if ($k === 'drive' && (string) ($p['drive_folder'] ?? '') === '') { $bits[] = 'Drive folder not set (optional — documents stay on this site)'; continue; }
            if (($p[$k] ?? null) === null && $e === '') continue;
            $bits[] = $label . ($e !== '' ? ' ✗ ' . $e : ' ✓');
        }
        if (!empty($p['member_access'])) $bits[] = 'members’ own mail, calendar, Drive and Chat are read through this account — nobody needs to connect';
        /* Chat is reported, not failed on: a site can run without it. */
        $bad = array_filter(['calendar_error', 'drive_error', 'directory_error', 'groups_error', 'schedule_error', 'meet_api_error'], static fn($k) => (string) ($p[$k] ?? '') !== '');
        /* Every scope the features use, not only the four read above: a scope left out of
           domain-wide delegation fails only when its feature runs, so this used to say ✓
           while scheduling and Meet were refused. */
        $missing = [];
        $unchecked = [];
        foreach ((array) ($p['scopes'] ?? []) as $scope => $why) {
            $why = (string) $why;
            if ($why === '') continue;
            /* Out of time is not the same as refused, and saying so matters:
               one sends somebody to the Google Admin console, the other to
               press the button again. */
            if ($why === GoogleWorkspace::SCOPE_UNCHECKED) { $unchecked[] = (GoogleWorkspace::DELEGATED_SCOPES[$scope] ?? $scope); continue; }
            $missing[] = (GoogleWorkspace::DELEGATED_SCOPES[$scope] ?? $scope);
        }
        if ($unchecked) {
            $bits[] = count($unchecked) . ' scope' . (count($unchecked) === 1 ? '' : 's')
                . ' not checked — the test ran out of time before reaching them ('
                . implode(', ', $unchecked) . '). What is above is accurate; press Test again to carry on.';
        }
        if ($missing) {
            $bits[] = 'not granted: ' . implode(', ', $missing) . '. In the Google Admin console → Security → API controls → Domain-wide delegation, edit client ID '
                . (string) ($p['client_id'] ?? '') . ' and set its scopes to exactly: ' . GoogleWorkspace::delegationLine();
        }
        /* Unchecked scopes are not a pass: the answer is incomplete, and
           saying ✓ to an incomplete answer is how a missing scope reaches
           production. */
        return ['ok' => !$bad && !$missing && !$unchecked, 'detail' => implode(' · ', $bits)];
    }

    /**
     * Turn a provider's error into something an administrator can act on.
     * Never echoes a raw body, which can contain the key itself.
     */
    private static function humanise(string $err): string
    {
        $e = strtolower($err);
        if (strpos($e, '401') !== false || strpos($e, 'unauthor') !== false || strpos($e, 'api key') !== false || strpos($e, 'api_key') !== false) {
            return 'The key was rejected. Check it was pasted whole, with no spaces.';
        }
        if (strpos($e, '403') !== false || strpos($e, 'permission') !== false) return 'The key is valid but not permitted to do this.';
        if (strpos($e, '404') !== false || strpos($e, 'not_found') !== false || strpos($e, 'model') !== false) {
            return 'Rejected — most likely the model name. Clear it to use the default.';
        }
        if (strpos($e, '429') !== false || strpos($e, 'rate') !== false) return 'Rate-limited or out of quota. The key itself looks fine.';
        if (strpos($e, 'transport') !== false || strpos($e, 'curl') !== false || strpos($e, 'reach') !== false) {
            return 'Could not reach the provider — check outbound network access from this host.';
        }
        if (strpos($e, 'switched off') !== false) return $err;   // our own rule message
        return mb_substr($err, 0, 200);
    }

    /** Undo dispatch for the Studio audit trail. Secrets are never in the payload. */
    public static function applyUndo(string $op, array $args): bool
    {
        if ($op !== 'setting_clear') return false;
        $key = (string) ($args['key'] ?? '');
        return self::defined($key) && self::clear($key, 'undo');
    }
}
