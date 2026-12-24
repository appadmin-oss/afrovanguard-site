<?php
/**
 * lib/AiModels.php — which model a provider is asked for, when the one set has been retired.
 *
 * Providers retire models on dates of their own. Groq shut down llama-3.3-70b-versatile on
 * 16 August 2026 and Google shut down gemini-2.0-flash on 1 June 2026: both were this site's
 * defaults, Groq leads the bulk route, so member-message drafting, rework and wish checks all
 * failed ("the AI is not working"), and the card-photo and offline-payment checks with them.
 *
 * So every client asks here for its model (pick):
 *   - a model on the RETIRED list is never sent; the provider's first current successor is;
 *   - a model a provider answers as gone (gone(): decommissioned, not found, does not exist…)
 *     is remembered (ai_models_gone, for GONE_DAYS) and AvRouter retries the same provider
 *     with the next successor at once, so the next retirement does not take the AI down.
 * A model set in System → AI is still used first while it answers. Nothing here invents a
 * model: the successors are the ones each provider names as the replacement.
 */
declare(strict_types=1);

final class AiModels
{
    /** Shut down by the provider. Never sent. */
    public const RETIRED = [
        'groq'      => ['llama-3.3-70b-versatile', 'llama-3.1-70b-versatile', 'llama-3.1-8b-instant', 'llama3-70b-8192', 'llama3-8b-8192',
                        'mixtral-8x7b-32768', 'gemma2-9b-it', 'gemma-7b-it'],
        'gemini'    => ['gemini-2.0-flash', 'gemini-2.0-flash-lite', 'gemini-2.0-flash-001', 'gemini-1.5-flash', 'gemini-1.5-pro', 'gemini-1.0-pro', 'gemini-pro'],
        'openai'    => ['gpt-3.5-turbo', 'gpt-4', 'gpt-4-turbo', 'gpt-4o'],
        'anthropic' => ['claude-3-opus-20240229', 'claude-3-sonnet-20240229', 'claude-3-haiku-20240307', 'claude-3-5-sonnet-20240620', 'claude-3-5-sonnet-20241022'],
    ];

    /** The replacements each provider names, best first. Tried in turn after the model set. */
    public const NEXT = [
        'groq'      => ['openai/gpt-oss-120b', 'openai/gpt-oss-20b', 'qwen/qwen3.6-27b'],
        'gemini'    => ['gemini-3.6-flash', 'gemini-2.5-flash'],
        'openai'    => ['gpt-4o-mini', 'gpt-5-mini', 'gpt-4.1-mini'],
        'anthropic' => ['claude-haiku-5-5', 'claude-sonnet-5-6'],
    ];

    /** How long a model a provider called gone is skipped before it is tried again. */
    public const GONE_DAYS = 30;

    /** handle => [model => true], learned this request (and loaded from the table). */
    private static array $gone = [];
    private static bool $loaded = false;

    /** What the provider's answer says when the model itself is the problem. */
    public static function gone(string $error): bool
    {
        return (bool) preg_match('/decommission|deprecated|no longer (?:available|supported)|model[_ ]not[_ ]found|does not exist|is not found|not found for api version|unknown model|invalid model|model .{0,80} not (?:found|supported)|not supported for generatecontent/i', $error);
    }

    /** Every model worth trying for this provider, in order: the one set, then its successors. */
    public static function candidates(string $handle, string $configured): array
    {
        self::load();
        $out = [];
        foreach (array_merge([trim($configured)], self::NEXT[$handle] ?? []) as $m) {
            if ($m === '' || in_array($m, self::RETIRED[$handle] ?? [], true) || isset(self::$gone[$handle][$m]) || in_array($m, $out, true)) continue;
            $out[] = $m;
        }
        return $out;
    }

    /** The model to send now. With every candidate used up, the one set (its error is the useful one). */
    public static function pick(string $handle, string $configured): string
    {
        return self::candidates($handle, $configured)[0] ?? trim($configured);
    }

    /** True when there is another model to try after marking this one gone. */
    public static function markGone(string $handle, string $model, string $error): bool
    {
        if ($model === '') return false;
        self::load();
        self::$gone[$handle][$model] = true;
        try {
            self::ensure();
            $db = Database::pdo();
            $db->prepare('DELETE FROM ai_models_gone WHERE handle = ? AND model = ?')->execute([$handle, $model]);
            $db->prepare('INSERT INTO ai_models_gone (handle, model, error, at) VALUES (?,?,?,?)')
               ->execute([$handle, mb_substr($model, 0, 120), mb_substr($error, 0, 300), gmdate('Y-m-d H:i:s')]);
        } catch (Throwable $e) { /* remembering is best-effort: the retry below still happens */ }
        return true;
    }

    /** For the AI Ops board and System → AI: models skipped because a provider called them gone. */
    public static function goneList(): array
    {
        try {
            self::ensure();
            return Database::pdo()->query('SELECT handle, model, error, at FROM ai_models_gone ORDER BY at DESC')->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) { return []; }
    }

    /** Tests: forget what was learned. */
    public static function reset(): void { self::$gone = []; self::$loaded = false; }

    public static function ensure(): void
    {
        Database::execSchema(Database::pdo(), "CREATE TABLE IF NOT EXISTS ai_models_gone (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            handle VARCHAR(40) NOT NULL DEFAULT '',
            model VARCHAR(120) NOT NULL DEFAULT '',
            error VARCHAR(300) NOT NULL DEFAULT '',
            at VARCHAR(32) NOT NULL DEFAULT ''
        )");
    }

    private static function load(): void
    {
        if (self::$loaded) return;
        self::$loaded = true;
        if (!class_exists('Database')) return;
        try {
            self::ensure();
            $st = Database::pdo()->prepare('SELECT handle, model FROM ai_models_gone WHERE at >= ?');
            $st->execute([gmdate('Y-m-d H:i:s', time() - self::GONE_DAYS * 86400)]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) self::$gone[(string) $r['handle']][(string) $r['model']] = true;
        } catch (Throwable $e) { /* no database: the RETIRED list still applies */ }
    }
}
