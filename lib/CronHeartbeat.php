<?php
/**
 * lib/CronHeartbeat.php — knowing when the scheduled jobs stopped (audit 2026-12-05, finding 19).
 *
 * Reminders, sweeps, escalations and the daily backup all ride tasks/cron.php,
 * run every five minutes by the host. When the host's cron stops, nothing on
 * the site breaks visibly; the work just quietly isn't done. Two signals:
 *
 *   · health.php reports `cron`: ok (a tick in the last 20 minutes), late, or
 *     never — so the external uptime check alerts while it is still down.
 *   · When the ticks come back after more than an hour away, the first tick
 *     tells the Super Admins how long it was gone, and audits it, so a gap
 *     nobody was watching for is still seen.
 */
declare(strict_types=1);

final class CronHeartbeat
{
    private const META = 'cron_last_tick';
    /** Ticks are every five minutes; four missed is late. */
    public const LATE_AFTER = 1200;
    /** A gap longer than this is reported when the ticks resume. */
    public const GAP_ALERT = 3600;

    /** Record this tick. Reports (and returns) the gap since the last one when it was long. */
    public static function beat(?int $now = null): array
    {
        $now ??= time();
        $last = (int) (Database::metaGet(self::META) ?? 0);
        Database::metaSet(self::META, (string) $now);
        $gap = $last > 0 ? $now - $last : 0;
        if ($gap <= self::GAP_ALERT) return ['gap_min' => intdiv(max(0, $gap), 60), 'alerted' => false];
        $from = gmdate('Y-m-d H:i', $last) . ' UTC'; $to = gmdate('Y-m-d H:i', $now) . ' UTC';
        $mins = intdiv($gap, 60);
        $span = $mins >= 120 ? round($mins / 60, 1) . ' hours' : $mins . ' minutes';
        $title = 'The scheduled jobs were not running for ' . $span;
        $body = "Nothing ran tasks/cron.php from $from to $to. Reminders, escalations, sweeps and the daily backup due in that time were not done then; "
              . 'the ones that catch up have run on this tick. If this was not planned, check the host\'s cron entry (tools/cpanel-cron-setup.md) '
              . 'and the uptime check on health.php, which reports cron as "late" while it is down.';
        if (class_exists('AdminAudit')) { try { AdminAudit::log('system', 'cron_gap', 'cron', "$from → $to ($span)", null, 'system'); } catch (Throwable $e) {} }
        $sent = 0;
        if (class_exists('AdminRoles') && class_exists('Mailer')) {
            foreach (AdminRoles::superadmins() as $to2) {
                try { if (Mailer::send($to2, $title, '<p><b>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</b></p><p>' . htmlspecialchars($body, ENT_QUOTES, 'UTF-8') . '</p>')) $sent++; }
                catch (Throwable $e) { error_log('[cron] gap mail: ' . $e->getMessage()); }
            }
        }
        error_log('[cron] ' . $title . " ($from → $to)");
        return ['gap_min' => $mins, 'alerted' => true, 'told' => $sent];
    }

    /** For health.php: ok, late or never, and how many minutes since the last tick. */
    public static function status(?int $now = null): array
    {
        $now ??= time();
        $last = (int) (Database::metaGet(self::META) ?? 0);
        if ($last <= 0) return ['state' => 'never', 'age_min' => null];
        $age = max(0, $now - $last);
        return ['state' => $age > self::LATE_AFTER ? 'late' : 'ok', 'age_min' => intdiv($age, 60)];
    }
}
