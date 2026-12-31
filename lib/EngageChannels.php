<?php
/**
 * lib/EngageChannels.php — how a member message leaves the building.
 *
 * Four channels, one call. Member messages (lib/Engage.php) say WHAT to send
 * and to whom; this says HOW, and reports what happened so every send can be
 * logged and counted.
 *
 *   portal    the member's bell (lib/Notifications.php). Always available.
 *   email     bulk mail with one-click unsubscribe (lib/Mailer.php), so it
 *             never spends the allowance kept for sign-in codes.
 *   sms       Termii (built for Nigeria: DND and generic routes) and Africa's
 *             Talking. With both keys set, "auto" tries Termii and falls over
 *             to Africa's Talking when Termii refuses or cannot be reached.
 *   whatsapp  Meta's Cloud API directly, or Kapso (Meta's format under Kapso's key; ADR 0170), with one
 *             approved template, as CACENTRE's finance notices do.
 *
 * SMS and WhatsApp are OFF until their keys are set in the Studio (System →
 * Member messages), and a member gets them only after choosing them, with a
 * phone number on their record. Nothing here decides who should get what.
 *
 * Every provider call goes through self::$transport, which tests replace, so
 * the suite never reaches the network.
 */
declare(strict_types=1);

final class EngageChannels
{
    public const CHANNELS = ['portal', 'email', 'sms', 'whatsapp'];
    public const SMS_PROVIDERS = ['termii', 'africastalking'];

    /** Termii's base address is per account (shown in the dashboard); this is the common one. */
    public const TERMII_BASE = 'https://v3.api.termii.com';
    public const AT_BASE = 'https://api.africastalking.com/version1';
    public const KAPSO_BASE = 'https://api.kapso.ai/meta/whatsapp';
    public const WA_SETUP_FIRST = 'Set the WhatsApp provider’s key (a Meta access token, or a Kapso API key) and the WhatsApp Business Account ID in System → Member messages first.';

    /** An SMS longer than three segments costs three times as much to say less: cut it, keep the link. */
    public const SMS_MAX = 459;

    /**
     * fn(string $method, string $url, array $headers, string $body): array{status:int, body:string, error:string}
     * Null means the real network (curl).
     */
    public static $transport = null;

    private static function cfg(string $key, string $default = ''): string
    {
        $v = getenv($key);
        if ($v === false || $v === '') $v = defined($key) ? (string) constant($key) : '';
        return trim((string) $v) !== '' ? trim((string) $v) : $default;
    }

    /* ── Which channels can send right now ───────────────────────────── */

    public static function smsProviders(): array
    {
        $out = [];
        if (self::cfg('AV_TERMII_API_KEY') !== '' && self::cfg('AV_TERMII_SENDER_ID') !== '') $out[] = 'termii';
        if (self::cfg('AV_AT_USERNAME') !== '' && self::cfg('AV_AT_API_KEY') !== '') $out[] = 'africastalking';
        $pref = strtolower(self::cfg('AV_SMS_PROVIDER', 'auto'));
        if (in_array($pref, self::SMS_PROVIDERS, true)) return in_array($pref, $out, true) ? [$pref] : [];
        return $out;
    }

    /* ── WhatsApp: through Kapso, or straight to Meta's Cloud API (ADR 0170) ── */

    public const META_GRAPH = 'https://graph.facebook.com';

    /** 'meta' when WhatsApp goes straight to Meta's Cloud API, otherwise 'kapso'. */
    public static function waProvider(): string
    {
        return strtolower(self::cfg('AV_WA_PROVIDER', 'kapso')) === 'meta' ? 'meta' : 'kapso';
    }

    /** Where Meta's message format is sent: Meta itself, or Kapso's copy of it. */
    private static function waBase(): string
    {
        return self::waProvider() === 'meta'
            ? rtrim(self::cfg('AV_META_GRAPH_URL', self::META_GRAPH), '/')
            : rtrim(self::cfg('AV_KAPSO_URL', self::KAPSO_BASE), '/');
    }

    /** The key, as each provider wants it: Meta a Bearer token (a System User's), Kapso an X-API-Key. */
    private static function waAuth(): string
    {
        return self::waProvider() === 'meta' ? 'Authorization: Bearer ' . self::cfg('AV_META_WA_TOKEN') : 'X-API-Key: ' . self::cfg('AV_KAPSO_API_KEY');
    }

    private static function waKeySet(): bool
    {
        return self::cfg(self::waProvider() === 'meta' ? 'AV_META_WA_TOKEN' : 'AV_KAPSO_API_KEY') !== '';
    }

    public static function whatsappReady(): bool
    {
        return self::waKeySet() && self::cfg('AV_KAPSO_PHONE_NUMBER_ID') !== '';
    }

    public static function available(string $channel): bool
    {
        return match ($channel) {
            'portal' => true,
            'email' => class_exists('Mailer'),
            'sms' => (bool) self::smsProviders(),
            'whatsapp' => self::whatsappReady(),
            default => false,
        };
    }

    /** For the Studio: each channel, whether it can send, and why not. */
    public static function status(): array
    {
        $sms = self::smsProviders();
        return [
            ['channel' => 'portal', 'ready' => true, 'detail' => 'Always on: the member’s bell and Today page.'],
            ['channel' => 'email', 'ready' => self::available('email'), 'detail' => 'Sent as bulk mail with one-click unsubscribe.'],
            ['channel' => 'sms', 'ready' => (bool) $sms, 'detail' => $sms ? 'Through ' . implode(', then ', array_map([self::class, 'providerName'], $sms)) . '.'
                : 'Off: set a Termii key and sender ID, or an Africa’s Talking username and key, in System → Member messages.'],
            ['channel' => 'whatsapp', 'ready' => self::whatsappReady(), 'detail' => self::whatsappReady()
                ? 'Through ' . self::providerName(self::waProvider()) . ', template “' . self::waTemplateName() . '”.'
                : 'Off: set the WhatsApp provider’s key (a Meta access token, or a Kapso API key) and the WhatsApp phone number ID in System → Member messages, and get the template approved.'],
        ];
    }

    public static function providerName(string $p): string
    {
        return ['termii' => 'Termii', 'africastalking' => 'Africa’s Talking', 'kapso' => 'Kapso', 'meta' => 'Meta (WhatsApp Cloud API)'][$p] ?? $p;
    }

    /* ── Phone numbers ───────────────────────────────────────────────── */

    /** +<country><number>, or null. A Nigerian number typed the local way (0803…) is read as +234. */
    public static function e164(string $typed): ?string
    {
        $t = trim($typed);
        $d = (string) preg_replace('/\D+/', '', $t);
        if ($d === '') return null;
        if (str_starts_with($t, '+')) $n = $d;
        elseif (str_starts_with($d, '00')) $n = substr($d, 2);
        elseif (strlen($d) === 11 && $d[0] === '0') $n = '234' . substr($d, 1);
        elseif (str_starts_with($d, '234') && strlen($d) === 13) $n = $d;
        elseif (str_starts_with($d, '2340') && strlen($d) === 14) $n = $d;
        /* The profile form takes these too (MemberSetup::phoneOk), so WhatsApp must (ADR 0165):
           a Nigerian mobile without its 0, and a foreign number typed with its country code but no +. */
        elseif (strlen($d) === 10 && preg_match('/^[789]/', $d)) $n = '234' . $d;
        elseif (strlen($d) >= 11 && strlen($d) <= 15 && !str_starts_with($d, '234')) $n = $d;
        else return null;
        /* "+234 0803 …": the country code and the local 0 together. */
        if (strlen($n) === 14 && str_starts_with($n, '2340')) $n = '234' . substr($n, 4);
        if ($n === '' || $n[0] === '0' || strlen($n) < 8 || strlen($n) > 15) return null;
        if (str_starts_with($n, '234') && strlen($n) !== 13) return null;
        return '+' . $n;
    }

    /* ── Sending ─────────────────────────────────────────────────────── */

    /**
     * Send one message on one channel.
     * $m: uid, email, phone, title, text (plain), html (email body paragraphs, escaped), url, unsub_url, kind, dedupe
     * @return array{ok:bool, provider:string, error:string, ref:string}
     */
    public static function send(string $channel, array $m): array
    {
        try {
            return match ($channel) {
                'portal' => self::portal($m),
                'email' => self::email($m),
                'sms' => self::sms($m),
                'whatsapp' => self::whatsapp($m),
                default => self::no('', 'Unknown channel.'),
            };
        } catch (Throwable $e) {
            error_log('[engage] ' . $channel . ': ' . $e->getMessage());
            return self::no('', 'Failed: ' . mb_substr($e->getMessage(), 0, 200));
        }
    }

    /** $code: the provider's own error code where it gives one (e.g. 131049), else the HTTP status when it matters (429). EngageGuard acts on it. */
    private static function no(string $provider, string $error, string $code = ''): array { return ['ok' => false, 'provider' => $provider, 'error' => $error, 'ref' => '', 'code' => $code]; }
    private static function yes(string $provider, string $ref = ''): array { return ['ok' => true, 'provider' => $provider, 'error' => '', 'ref' => $ref, 'code' => '']; }

    private static function portal(array $m): array
    {
        $uid = (int) ($m['uid'] ?? 0);
        if ($uid <= 0) return self::no('portal', 'No member.');
        $id = Notifications::push($uid, (string) ($m['kind'] ?? 'engage'), (string) $m['title'], (string) ($m['text'] ?? ''), (string) ($m['url'] ?? ''), (string) ($m['dedupe'] ?? ''));
        return self::yes('portal', (string) $id);
    }

    private static function email(array $m): array
    {
        $to = trim((string) ($m['email'] ?? ''));
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return self::no('email', 'No email address.');
        $html = self::emailHtml($m);
        $opt = ['bulk' => true];
        if (!empty($m['unsub_url'])) $opt['headers'] = ['List-Unsubscribe' => '<' . $m['unsub_url'] . '>', 'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click'];
        $ok = Mailer::send($to, (string) ($m['subject'] ?? $m['title']), $html, $opt);
        return $ok ? self::yes('email') : self::no('email', Mailer::lastError() !== '' ? Mailer::lastError() : 'The email was not sent.');
    }

    /** The email exactly as a member receives it; the staff preview uses the same function (ADR 0152). */
    public static function emailHtml(array $m): string
    {
        $paras = $m['paras'] ?? [htmlspecialchars((string) ($m['text'] ?? ''), ENT_QUOTES, 'UTF-8')];
        $cta = !empty($m['url']) ? ['text' => (string) ($m['cta'] ?? 'Open your portal'), 'url' => (string) $m['url']] : null;
        $foot = !empty($m['unsub_url'])
            ? 'You get this because you chose it in your portal. <a href="' . htmlspecialchars((string) $m['unsub_url'], ENT_QUOTES, 'UTF-8') . '">Stop these emails</a>.'
            : '';
        if ($foot !== '') $paras[] = '<span style="font-size:13px;color:#6b6f7a">' . $foot . '</span>';
        $shellOpt = [];
        if (!empty($m['season']) && class_exists('EngageLibrary') && ($th = EngageLibrary::theme((string) $m['season']))) {
            $shellOpt = ['accent' => $th['accent'], 'eyebrow' => $th['eyebrow'], 'banner' => $th['banner'], 'banner_alt' => $th['alt']];
        }
        return Mailer::shell((string) $m['title'], $paras, $cta, (string) ($m['preheader'] ?? mb_substr((string) ($m['text'] ?? ''), 0, 110)), $shellOpt);
    }

    /**
     * A WhatsApp as the member's phone shows it: the approved template's wording with the heading and the
     * message in its two places. The first template's wording lives with Meta, so only its two parts are shown.
     */
    public static function waPreview(array $m): array
    {
        $name = self::waTemplateName();
        $p1 = self::waParam((string) $m['title']);
        if ($bp = self::waButtonParts($m)) return ['template' => self::WA_COI_TEMPLATE, 'known' => true, 'button' => self::WA_COI_BUTTON,
            'text' => str_replace(['{{1}}', '{{2}}'], [$p1, $bp[0]], self::WA_COI_BODY) . "\n[ " . self::WA_COI_BUTTON . ' ]'];
        $p2 = self::waBody($m);
        $known = $name === self::WA_TEMPLATE;
        return ['template' => $name, 'known' => $known, 'text' => $known ? str_replace(['{{1}}', '{{2}}'], [$p1, $p2], self::WA_BODY) : $p1 . "\n\n" . $p2];
    }

    /** Where a broadcast's own link stood in its short text; the message's (tracked) link is added once, at the end. */
    public const LINK = '{link}';

    /** The short text without the link marker, tidied where it stood. */
    private static function unmark(string $s): string
    {
        return trim((string) preg_replace(['/\s*' . preg_quote(self::LINK, '/') . '\s*/u', '/\s+([.,;!?])/u'], [' ', '$1'], $s));
    }

    /** The SMS text: the message and its link, inside three segments. */
    public static function smsText(array $m): string
    {
        $url = (string) ($m['url'] ?? '');
        $tail = $url !== '' ? ' ' . $url : '';
        $body = self::unmark((string) preg_replace('/\s+/u', ' ', (string) ($m['sms'] ?? $m['text'] ?? $m['title'])));
        $room = self::SMS_MAX - mb_strlen($tail);
        if (mb_strlen($body) > $room) $body = rtrim(mb_substr($body, 0, max(0, $room - 1))) . '…';
        return $body . $tail;
    }

    private static function sms(array $m): array
    {
        $to = self::e164((string) ($m['phone'] ?? ''));
        if ($to === null) return self::no('sms', 'No usable phone number.');
        $providers = self::smsProviders();
        if (!$providers) return self::no('sms', 'SMS is not set up.');
        $text = self::smsText($m);
        $errors = [];
        foreach ($providers as $p) {
            $r = $p === 'termii' ? self::termii($to, $text) : self::africasTalking($to, $text);
            if ($r['ok']) return $r;
            $errors[] = self::providerName($p) . ': ' . $r['error'];
        }
        return self::no(end($providers), implode(' · ', $errors));
    }

    private static function termii(string $to, string $text): array
    {
        $base = rtrim(self::cfg('AV_TERMII_BASE_URL', self::TERMII_BASE), '/');
        $route = strtolower(self::cfg('AV_TERMII_ROUTE', 'generic'));
        $body = json_encode([
            'api_key' => self::cfg('AV_TERMII_API_KEY'), 'to' => ltrim($to, '+'), 'from' => self::cfg('AV_TERMII_SENDER_ID'),
            'sms' => $text, 'type' => 'plain', 'channel' => in_array($route, ['dnd', 'generic'], true) ? $route : 'generic',
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $r = self::http('POST', $base . '/api/sms/send', ['Content-Type: application/json', 'Accept: application/json'], (string) $body);
        $j = json_decode($r['body'], true) ?: [];
        /* Termii answers {"code":"ok","message_id":"…","message":"Successfully Sent"}. */
        $sent = isset($j['message_id']) || isset($j['message_id_str']) || stripos((string) ($j['message'] ?? ''), 'success') !== false;
        if ($r['status'] >= 200 && $r['status'] < 300 && (string) ($j['code'] ?? 'ok') === 'ok' && $sent) {
            return self::yes('termii', (string) ($j['message_id_str'] ?? $j['message_id'] ?? ''));
        }
        return self::no('termii', $r['error'] !== '' ? $r['error'] : ('HTTP ' . $r['status'] . ' ' . mb_substr((string) ($j['message'] ?? $r['body']), 0, 160)), $r['status'] === 429 ? '429' : '');
    }

    private static function africasTalking(string $to, string $text): array
    {
        $base = rtrim(self::cfg('AV_AT_BASE_URL', self::AT_BASE), '/');
        $form = ['username' => self::cfg('AV_AT_USERNAME'), 'to' => $to, 'message' => $text];
        if (self::cfg('AV_AT_SENDER_ID') !== '') $form['from'] = self::cfg('AV_AT_SENDER_ID');
        $r = self::http('POST', $base . '/messaging', ['apiKey: ' . self::cfg('AV_AT_API_KEY'), 'Accept: application/json', 'Content-Type: application/x-www-form-urlencoded'], http_build_query($form));
        $j = json_decode($r['body'], true) ?: [];
        $rec = $j['SMSMessageData']['Recipients'][0] ?? null;
        if ($r['status'] >= 200 && $r['status'] < 300 && is_array($rec) && in_array((int) ($rec['statusCode'] ?? 0), [100, 101, 102], true)) {
            return self::yes('africastalking', (string) ($rec['messageId'] ?? ''));
        }
        $why = is_array($rec) ? (string) ($rec['status'] ?? '') : (string) ($j['SMSMessageData']['Message'] ?? '');
        return self::no('africastalking', $r['error'] !== '' ? $r['error'] : ('HTTP ' . $r['status'] . ($why !== '' ? ' ' . mb_substr($why, 0, 160) : '')), $r['status'] === 429 ? '429' : '');
    }

    /**
     * Create the WhatsApp template through Kapso and send it to Meta for review (usually within a day).
     * Body: a fixed opening and closing around {{1}} the heading and {{2}} the message, because Meta
     * refuses a template that starts or ends with a parameter. Category MARKETING: affirmations and
     * digests are not transactional, and Meta reclassifies a template that claims otherwise.
     * @return array{ok:bool, error:string, status:string}
     */
    /** The one template the Studio sends with: {{1}} the heading, {{2}} the message (text between them, as Meta requires). */
    public const WA_BODY = "Afrovanguard, with love: {{1}}\n\nFrom our hearts to yours: {{2}}\n\nWe rise together and transcend into love. You can change what you receive in your member portal.";
    public const WA_SAMPLES = ['Season’s greetings, Ada', 'Thank you for every step you took with us this year. Carry the love of this season into 2027, and let us rise bold together. https://afrovanguard.org.ng/portal/'];
    /** The template the Studio sends with once Meta approves it (the body above), and the first one, kept until then. */
    public const WA_TEMPLATE = 'av_member_love';
    /** The longest filled-in template body Meta accepts. */
    public const WA_MAX = 1024;
    /** The circle invitation with a real "Claim my seat" button (ADR 0163): used once Meta approves it, until then the link sits in the text. */
    public const WA_COI_TEMPLATE = 'av_circle_seat';
    public const WA_COI_BODY = "Afrovanguard, with love: {{1}}\n\nFrom our hearts to yours: {{2}}\n\nTap the button below to claim it. You can change what you receive in your member portal.";
    public const WA_COI_SAMPLES = ['Happy holidays, Mr. Babatunde! A seat in COI 002 Alimosho is waiting for you', 'There’s one seat left in Mr. Tunde’s circle, COI 002 Alimosho. 4 members meet Saturdays at 10:00 to cheer each other on and open doors for one another.'];
    public const WA_COI_BUTTON = 'Claim my seat';

    /** The button's URL with Meta's {{1}} where the signed link's query goes, and a filled example for review. */
    public static function waCoiButtons(): array
    {
        $site = defined('SITE_URL') ? rtrim(SITE_URL, '/') : 'https://afrovanguard.org.ng';
        return [['type' => 'URL', 'text' => self::WA_COI_BUTTON, 'url' => $site . '/portal/go.php?{{1}}',
                 'example' => [$site . '/portal/go.php?u=1&k=coi&r=2027-01-02&to=%2Fportal%2F%23find-a-circle&s=0123456789abcdef01234567']]];
    }

    public static function waCoiApproved(): bool
    {
        try {
            $st = Database::pdo()->prepare('SELECT status FROM engage_meta_templates WHERE name = ?');
            $st->execute([self::WA_COI_TEMPLATE]);
            return strtoupper((string) ($st->fetchColumn() ?: '')) === 'APPROVED';
        } catch (Throwable $e) { return false; }
    }

    /** The message as the button template sends it, or null when it goes as text: [body param 2, the button's query]. */
    private static function waButtonParts(array $m): ?array
    {
        if (empty($m['wa_button']) || empty($m['url']) || !self::waCoiApproved()) return null;
        $q = strpos((string) $m['url'], '/portal/go.php?');
        if ($q === false) return null;
        return [self::waBody(['url' => '', 'wa_cta' => ''] + $m), substr((string) $m['url'], $q + strlen('/portal/go.php?'))];
    }
    public const WA_TEMPLATE_FIRST = 'av_member_update';

    /**
     * The name the Studio sends with: System → Member messages → WhatsApp template when set; otherwise
     * av_member_love once Meta has approved it, and the first template, already approved, until then,
     * so WhatsApp never stops while the new wording waits for review.
     */
    public static function waTemplateName(): string
    {
        $set = self::cfg('AV_WA_TEMPLATE', '');
        if ($set !== '' && $set !== self::WA_TEMPLATE_FIRST) return $set;
        return self::waLoveApproved() ? self::WA_TEMPLATE : self::WA_TEMPLATE_FIRST;
    }

    private static function waLoveApproved(): bool
    {
        try {
            $st = Database::pdo()->prepare('SELECT status FROM engage_meta_templates WHERE name = ?');
            $st->execute([self::WA_TEMPLATE]);
            return strtoupper((string) ($st->fetchColumn() ?: '')) === 'APPROVED';
        } catch (Throwable $e) { return false; }
    }

    public static function createTemplate(): array
    {
        return self::submitTemplate(self::WA_TEMPLATE, 'MARKETING', self::WA_BODY, self::WA_SAMPLES);
    }

    /**
     * Send one template to Meta for review through Kapso.
     * @return array{ok:bool, error:string, status:string}
     */
    public static function submitTemplate(string $name, string $category, string $text, array $samples, array $buttons = []): array
    {
        $waba = self::cfg('AV_KAPSO_WABA_ID');
        if (!self::waKeySet() || $waba === '') return ['ok' => false, 'error' => self::WA_SETUP_FIRST, 'status' => ''];
        if (!preg_match('/^[a-z0-9_]{1,512}$/', $name)) return ['ok' => false, 'error' => 'A template name may only hold lower-case letters, digits and _.', 'status' => ''];
        $base = self::waBase();
        $body = ['type' => 'BODY', 'text' => $text];
        if ($samples) $body['example'] = ['body_text' => [array_values($samples)]];
        $json = json_encode([
            'name' => $name, 'language' => self::cfg('AV_WA_LANGUAGE', 'en'),
            'category' => in_array($category, ['MARKETING', 'UTILITY'], true) ? $category : 'MARKETING', 'allow_category_change' => true,
            'components' => $buttons ? [$body, ['type' => 'BUTTONS', 'buttons' => array_values($buttons)]] : [$body],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $r = self::http('POST', sprintf('%s/%s/%s/message_templates', $base, 'v24.0', rawurlencode($waba)), [self::waAuth(), 'Content-Type: application/json', 'Accept: application/json'], (string) $json);
        $j = json_decode($r['body'], true) ?: [];
        if ($r['status'] >= 200 && $r['status'] < 300) return ['ok' => true, 'error' => '', 'status' => (string) ($j['status'] ?? 'PENDING')];
        $err = $j['error'] ?? null;
        $why = (string) (is_array($err) ? ($err['error_user_msg'] ?? $err['message'] ?? '') : (is_string($err) ? $err : ($j['message'] ?? '')));
        return ['ok' => false, 'error' => $r['error'] !== '' ? $r['error'] : ('HTTP ' . $r['status'] . ($why !== '' ? ': ' . mb_substr($why, 0, 240) : '')), 'status' => ''];
    }

    /**
     * Meta's decision on every template of the account: name => [status, reason].
     * @return array{ok:bool, error:string, list:array<string, array{status:string, reason:string}>}
     */
    public static function templateStatuses(): array
    {
        $waba = self::cfg('AV_KAPSO_WABA_ID');
        if (!self::waKeySet() || $waba === '') return ['ok' => false, 'error' => self::WA_SETUP_FIRST, 'list' => []];
        $base = self::waBase();
        /* Kapso lists at most 100 a page (limit 250 was refused); follow the cursor. */
        $out = []; $after = '';
        for ($page = 0; $page < 10; $page++) {
            $url = sprintf('%s/%s/%s/message_templates?fields=name,status,rejected_reason,language&limit=100', $base, 'v24.0', rawurlencode($waba)) . ($after !== '' ? '&after=' . rawurlencode($after) : '');
            $r = self::http('GET', $url, [self::waAuth(), 'Accept: application/json'], '');
            $j = json_decode($r['body'], true) ?: [];
            if ($r['status'] < 200 || $r['status'] >= 300) {
                $err = $j['error'] ?? null;
                $why = (string) (is_array($err) ? ($err['error_user_msg'] ?? $err['message'] ?? '') : (is_string($err) ? $err : ($j['message'] ?? '')));
                return ['ok' => false, 'error' => $r['error'] !== '' ? $r['error'] : 'HTTP ' . $r['status'] . ($why !== '' ? ': ' . mb_substr($why, 0, 240) : ''), 'list' => []];
            }
            foreach ((array) ($j['data'] ?? []) as $t) {
                if (!is_array($t) || !isset($t['name'])) continue;
                $reason = (string) ($t['rejected_reason'] ?? '');
                $out[(string) $t['name']] = ['status' => strtoupper((string) ($t['status'] ?? '')), 'reason' => $reason === 'NONE' ? '' : $reason];
            }
            $after = (string) ($j['paging']['cursors']['after'] ?? '');
            if ($after === '' || empty($j['paging']['next'])) break;
        }
        return ['ok' => true, 'error' => '', 'list' => $out];
    }

    /** A template parameter may not hold a new line, a tab or four spaces in a row: the provider refuses the whole message. */
    public static function waParam(string $text): string
    {
        $one = trim((string) preg_replace('/\s+/u', ' ', $text));
        return mb_substr($one === '' ? '-' : $one, 0, 900);
    }

    /**
     * The message parameter of a WhatsApp: the words, the link, and the stop link when the member
     * has one (ADR 0150: WhatsApp is on by default, so every message says how to turn it off).
     */
    public static function waBody(array $m): string
    {
        /* wa_cta: a short label just before the link (the circle invitation's "Claim your seat:"), kept with the link when the words are cut. */
        /* No stop link (ADR 0161): the approved template's last line tells members they change what they receive in their portal. */
        $tail = (!empty($m['url']) ? ' ' . (!empty($m['wa_cta']) ? trim((string) $m['wa_cta']) . ' ' : '') . $m['url'] : '');
        /* wa_after: words that come after the link (the circle invitation puts the day's affirmation there); they give way first. */
        $after = trim((string) preg_replace('/\s+/u', ' ', self::unmark((string) ($m['wa_after'] ?? ''))));
        $words = trim((string) preg_replace('/\s+/u', ' ', self::unmark((string) ($m['wa'] ?? $m['sms'] ?? $m['text'] ?? ''))));
        /* Meta refuses a template whose filled-in body passes 1,024 characters: the words give way, never the link or the stop link. */
        $room = min(900, self::WA_MAX - (mb_strlen(self::WA_BODY) - 10) - mb_strlen(self::waParam((string) ($m['title'] ?? '')))) - mb_strlen($tail);
        if ($after !== '') {
            $afterRoom = $room - mb_strlen($words) - 1;
            if ($afterRoom < 40) $after = '';
            elseif (mb_strlen($after) > $afterRoom) $after = rtrim(mb_substr($after, 0, $afterRoom - 1), " ,;:") . '…';
            $room -= $after !== '' ? mb_strlen($after) + 1 : 0;
        }
        if (mb_strlen($words) > $room) {
            $cut = mb_substr($words, 0, max(40, $room - 1));
            $sp = mb_strrpos($cut, ' ');
            $words = rtrim($sp !== false && $sp > mb_strlen($cut) - 40 ? mb_substr($cut, 0, $sp) : $cut, " ,;:") . '…';
        }
        return self::waParam($words . $tail . ($after !== '' ? ' ' . $after : ''));
    }

    private static function whatsapp(array $m): array
    {
        $to = self::e164((string) ($m['phone'] ?? ''));
        $pv = self::waProvider();
        if ($to === null) return self::no($pv, 'No usable phone number.');
        if (!self::whatsappReady()) return self::no($pv, 'WhatsApp is not set up.');
        $base = self::waBase();
        $url = sprintf('%s/%s/%s/messages', $base, 'v24.0', rawurlencode(self::cfg('AV_KAPSO_PHONE_NUMBER_ID')));
        $bp = self::waButtonParts($m);
        $body = json_encode([
            'messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => ltrim($to, '+'), 'type' => 'template',
            'template' => $bp ? [
                'name' => self::WA_COI_TEMPLATE,
                'language' => ['code' => self::cfg('AV_WA_LANGUAGE', 'en')],
                'components' => [
                    ['type' => 'body', 'parameters' => [['type' => 'text', 'text' => self::waParam((string) $m['title'])], ['type' => 'text', 'text' => $bp[0]]]],
                    ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [['type' => 'text', 'text' => $bp[1]]]],
                ],
            ] : [
                'name' => self::waTemplateName(),
                'language' => ['code' => self::cfg('AV_WA_LANGUAGE', 'en')],
                'components' => [['type' => 'body', 'parameters' => [
                    ['type' => 'text', 'text' => self::waParam((string) $m['title'])],
                    ['type' => 'text', 'text' => self::waBody($m)],
                ]]],
            ],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $r = self::http('POST', $url, [self::waAuth(), 'Content-Type: application/json', 'Accept: application/json'], (string) $body);
        $j = json_decode($r['body'], true) ?: [];
        if ($r['status'] >= 200 && $r['status'] < 300) return self::yes($pv, (string) ($j['messages'][0]['id'] ?? ''));
        $err = $j['error'] ?? null;
        $why = (string) (is_array($err) ? ($err['message'] ?? '') : (is_string($err) ? $err : ($j['message'] ?? '')));
        $code = is_array($err) && isset($err['code']) ? (string) $err['code'] : ($r['status'] === 429 ? '429' : '');
        if ($r['status'] === 429 && $code !== '131056' && $code !== '131049') $code = '429';
        return self::no($pv, $r['error'] !== '' ? $r['error'] : ('HTTP ' . $r['status'] . ($why !== '' ? ' ' . mb_substr($why, 0, 200) : '')), $code);
    }

    /* ── Did it arrive? (ADR 0164) ────────────────────────────────────
     * Kapso answers 200 as soon as Meta accepts a message; Meta can still refuse to deliver it
     * a few seconds later (no payment method, template paused, number not on WhatsApp). That
     * refusal is only in the message's status history, so the Studio asks Kapso for it.
     */
    public const KAPSO_PLATFORM = 'https://api.kapso.ai/platform/v1';

    /** What Meta's delivery error codes mean, in words staff can act on. */
    public const WA_CODES = [
        '131026' => 'The number cannot receive WhatsApp (not on WhatsApp, or an old app).',
        '131042' => 'Billing: the WhatsApp Business account has no working payment method. Add one in Meta Business Manager → Billing.',
        '131031' => 'The WhatsApp Business account is locked or restricted by Meta.',
        '131047' => 'Outside the 24-hour window: only an approved template can open a conversation.',
        '131049' => 'Meta held it back to protect the member from too many business messages. Try again tomorrow.',
        '131050' => 'The member has stopped marketing messages from businesses.',
        '131056' => 'Too many messages to this number too quickly.',
        '131000' => 'Meta could not send it (temporary). Try again later.',
        '132000' => 'The template was filled with the wrong number of parts.',
        '132001' => 'The template does not exist at Meta in this language, or is not approved yet.',
        '132005' => 'The filled-in template is too long.',
        '132007' => 'The template breaks a Meta format rule.',
        '132012' => 'A template part is in the wrong format.',
        '132015' => 'Meta paused the template for low quality. Edit and resubmit it.',
        '132016' => 'Meta disabled the template. Make a new one.',
        '130472' => 'Meta left this member out of the message as part of a Meta experiment.',
        '131053' => 'Media in the message could not be uploaded.',
        '368' => 'The account is temporarily blocked for a policy breach.',
        '190' => 'The WhatsApp access token has expired or was revoked. Make a new one (Meta: a System User token; Kapso: reconnect the number) and save it in System → Member messages.',
    ];

    public static function waCodeMeaning(string $code): string
    {
        return self::WA_CODES[$code] ?? '';
    }

    /** "+234 ••• ••• 4567": enough for staff to recognise a test number, not to read a member's line. */
    public static function maskPhone(string $digits): string
    {
        $d = (string) preg_replace('/\D+/', '', $digits);
        return $d === '' ? '' : '+' . substr($d, 0, 3) . ' ••• ••• ' . substr($d, -4);
    }

    /** One message's status, from Kapso's record of it. @return array{ok:bool, status:string, code:string, reason:string, meaning:string, to:string, at:string, error:string} */
    public static function waDelivery(string $wamid): array
    {
        $wamid = trim($wamid);
        $out = ['ok' => false, 'status' => '', 'code' => '', 'reason' => '', 'meaning' => '', 'to' => '', 'at' => '', 'error' => ''];
        if ($wamid === '' || strlen($wamid) > 200) return ['error' => 'No message id to check.'] + $out;
        if (!self::whatsappReady()) return ['error' => 'WhatsApp is not set up.'] + $out;
        if (self::waProvider() === 'meta') return WhatsAppWebhook::delivery($wamid) + $out;
        $r = self::http('GET', rtrim(self::cfg('AV_KAPSO_PLATFORM_URL', self::KAPSO_PLATFORM), '/') . '/whatsapp/messages/' . rawurlencode($wamid),
            ['X-API-Key: ' . self::cfg('AV_KAPSO_API_KEY'), 'Accept: application/json'], '');
        if ($r['status'] === 404) return ['error' => 'Kapso has no record of that message yet. Wait a few seconds and check again.'] + $out;
        if ($r['status'] < 200 || $r['status'] >= 300) return ['error' => $r['error'] !== '' ? $r['error'] : 'Kapso answered HTTP ' . $r['status'] . '.'] + $out;
        $j = json_decode($r['body'], true);
        $msg = is_array($j) ? (is_array($j['data'] ?? null) ? $j['data'] : $j) : [];
        return ['ok' => true] + self::waReadMessage($msg) + $out;
    }

    /** The last failed WhatsApp messages Kapso holds for this number, newest first. @return array{ok:bool, items:list<array>, error:string} */
    public static function waFailures(int $limit = 20): array
    {
        if (!self::whatsappReady()) return ['ok' => false, 'items' => [], 'error' => 'WhatsApp is not set up.'];
        if (self::waProvider() === 'meta') return WhatsAppWebhook::failures($limit);
        $q = http_build_query(['phone_number_id' => self::cfg('AV_KAPSO_PHONE_NUMBER_ID'), 'direction' => 'outbound', 'status' => 'failed', 'limit' => max(1, min(100, $limit))]);
        $r = self::http('GET', rtrim(self::cfg('AV_KAPSO_PLATFORM_URL', self::KAPSO_PLATFORM), '/') . '/whatsapp/messages?' . $q,
            ['X-API-Key: ' . self::cfg('AV_KAPSO_API_KEY'), 'Accept: application/json'], '');
        if ($r['status'] < 200 || $r['status'] >= 300) return ['ok' => false, 'items' => [], 'error' => $r['error'] !== '' ? $r['error'] : 'Kapso answered HTTP ' . $r['status'] . '.'];
        $j = json_decode($r['body'], true);
        $items = [];
        foreach ((array) ($j['data'] ?? []) as $m) if (is_array($m)) $items[] = self::waReadMessage($m);
        return ['ok' => true, 'items' => $items, 'error' => ''];
    }

    /**
     * What Kapso counted on this number since the 1st of the month (ADR 0169): by direction, status, kind of
     * message and day, and the numbers written to most (masked). Kapso's free plan stops at 2,000 a month;
     * this shows where they went. Reads at most $pages × 100 messages, newest first.
     * @return array{ok:bool, error:string, since:string, total:int, complete:bool, direction:array, status:array, kind:array, day:array, top_to:array}
     */
    public static function waUsage(int $pages = 30): array
    {
        $out = ['ok' => false, 'error' => '', 'since' => gmdate('Y-m-01'), 'total' => 0, 'complete' => false, 'direction' => [], 'status' => [], 'kind' => [], 'day' => [], 'top_to' => []];
        if (!self::whatsappReady()) return ['error' => 'WhatsApp is not set up.'] + $out;
        if (self::waProvider() === 'meta') return WhatsAppWebhook::usage() + $out;
        $since = strtotime($out['since'] . ' 00:00:00 UTC');
        $base = rtrim(self::cfg('AV_KAPSO_PLATFORM_URL', self::KAPSO_PLATFORM), '/') . '/whatsapp/messages?';
        $after = ''; $to = [];
        $inc = static function (array &$a, string $k): void { $k = $k === '' ? 'unknown' : $k; $a[$k] = ($a[$k] ?? 0) + 1; };
        for ($p = 0; $p < $pages; $p++) {
            $q = ['phone_number_id' => self::cfg('AV_KAPSO_PHONE_NUMBER_ID'), 'limit' => 100] + ($after !== '' ? ['after' => $after] : []);
            $r = self::http('GET', $base . http_build_query($q), ['X-API-Key: ' . self::cfg('AV_KAPSO_API_KEY'), 'Accept: application/json'], '');
            if ($r['status'] < 200 || $r['status'] >= 300) {
                if ($p === 0) return ['error' => $r['error'] !== '' ? $r['error'] : 'Kapso answered HTTP ' . $r['status'] . '.'] + $out;
                break;
            }
            $j = json_decode($r['body'], true) ?: [];
            $rows = (array) ($j['data'] ?? []);
            $old = false;
            foreach ($rows as $m) {
                if (!is_array($m)) continue;
                $k = is_array($m['kapso'] ?? null) ? $m['kapso'] : [];
                $ts = (string) ($m['timestamp'] ?? $k['created_at'] ?? '');
                $t = ctype_digit($ts) ? (int) $ts : (strtotime($ts) ?: 0);
                if ($t && $t < $since) { $old = true; continue; }
                $out['total']++;
                $dir = strtolower((string) ($k['direction'] ?? $m['direction'] ?? ''));
                $inc($out['direction'], $dir);
                $inc($out['status'], strtolower((string) ($k['status'] ?? $m['status'] ?? '')));
                $tpl = (string) ($m['template']['name'] ?? $k['template_name'] ?? '');
                $inc($out['kind'], $tpl !== '' ? 'template ' . $tpl : (string) ($m['type'] ?? ''));
                if ($t) $inc($out['day'], gmdate('Y-m-d', $t));
                $who = (string) ($dir === 'inbound' ? ($m['from'] ?? '') : ($m['to'] ?? ''));
                if ($who !== '') $inc($to, self::maskPhone($who) . ($dir === 'inbound' ? ' (wrote in)' : ''));
            }
            $after = (string) ($j['paging']['cursors']['after'] ?? $j['meta']['next_cursor'] ?? '');
            if ($old || !$rows || $after === '') { $out['complete'] = true; break; }
        }
        arsort($out['direction']); arsort($out['status']); arsort($out['kind']); ksort($out['day']); arsort($to);
        $out['top_to'] = array_slice($to, 0, 10, true);
        $out['ok'] = true;
        return $out;
    }

    /** status, the latest error, the recipient (masked) and when, from one Kapso message. */
    private static function waReadMessage(array $m): array
    {
        $k = is_array($m['kapso'] ?? null) ? $m['kapso'] : [];
        $status = (string) ($k['status'] ?? $m['status'] ?? '');
        $code = ''; $reason = ''; $to = (string) ($m['to'] ?? ''); $at = (string) ($m['timestamp'] ?? '');
        foreach ((array) ($k['statuses'] ?? []) as $s) {
            if (!is_array($s)) continue;
            if (!empty($s['recipient_id'])) $to = (string) $s['recipient_id'];
            if (!empty($s['errors'][0]) && is_array($s['errors'][0])) {
                $e = $s['errors'][0];
                $code = (string) ($e['code'] ?? '');
                $reason = trim((string) ($e['title'] ?? '') . ((string) ($e['error_data']['details'] ?? $e['message'] ?? '') !== '' ? ': ' . (string) ($e['error_data']['details'] ?? $e['message']) : ''), ': ');
                $at = (string) ($s['timestamp'] ?? $at);
            }
        }
        if (ctype_digit($at)) $at = gmdate('Y-m-d H:i', (int) $at) . ' UTC';
        return ['status' => $status, 'code' => $code, 'reason' => mb_substr($reason, 0, 300), 'meaning' => self::waCodeMeaning($code), 'to' => self::maskPhone($to), 'at' => $at];
    }

    /** @return array{status:int, body:string, error:string} */
    private static function http(string $method, string $url, array $headers, string $body): array
    {
        if (is_callable(self::$transport)) return (self::$transport)($method, $url, $headers, $body);
        if (!function_exists('curl_init')) return ['status' => 0, 'body' => '', 'error' => 'PHP has no curl extension'];
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 8]);
        $out = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = $out === false ? (string) curl_error($ch) : '';
        curl_close($ch);
        return ['status' => $status, 'body' => is_string($out) ? $out : '', 'error' => $err];
    }
}
