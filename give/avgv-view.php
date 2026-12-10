<?php
/**
 * give/avgv-view.php — what the /give/ page (row 9, prefix avgv-) reads and how it orders it.
 *
 * The data is the same as give/index.php v1 read: Appeals::published, ::summary,
 * ::currentNeedsAll, ::needsTotal and the standing catalogue (appeal_id 0).
 * What is new is that a database failure is caught here and reported as a state,
 * so the page can say "we couldn't load the appeals" instead of a blank 500.
 */
declare(strict_types=1);

/** Everything the page shows, or the empty shape plus error=true. */
function avgv_load(): array
{
    $empty = [
        'error' => false, 'appeals' => [], 'summary' => ['appeals' => 0, 'raised' => 0, 'goal' => 0, 'donors' => 0],
        'needs' => [], 'need_total' => ['count' => 0, 'today' => 0, 'week' => 0],
        'item_cats' => [], 'item_sum' => ['total' => 0, 'open' => 0, 'covered' => 0, 'outstanding_ngn' => 0, 'goods_left' => 0],
        'queue' => [],
    ];
    try {
        /* Appeals' readers swallow their own failures and return []. Ask the store once,
           directly, so "the database is down" reads as an error, not as "nothing to give to". */
        Appeals::ensure();
        Database::pdo()->query('SELECT COUNT(*) FROM av_appeals')->fetchColumn();
        return [
            'error'      => false,
            'appeals'    => avgv_sort(Appeals::published(120)),
            'summary'    => Appeals::summary(),
            'needs'      => Appeals::currentNeedsAll(6),
            'need_total' => Appeals::needsTotal(),
            /* Standing items (appeal_id 0) are the organisation's own running needs. */
            'item_cats'  => array_map('avgv_item_order', Appeals::itemsByCategory(['appeal_id' => 0, 'limit' => 120])),
            'item_sum'   => Appeals::itemsSummary(['appeal_id' => 0, 'limit' => 120]),
            /* Where a gift goes first: GivePlace's urgency order, the same one
               "give an amount" fills and Chioma recommends from. */
            'queue'      => GivePlace::queue(5),
        ];
    } catch (Throwable $e) {
        error_log('[give] index load failed: ' . $e->getMessage());
        return ['error' => true] + $empty;
    }
}

/**
 * Live first, then urgent, then ending soon, then the rest; featured first within a rank.
 * A funded or closed appeal stays on the page, at the bottom (v1 order, unchanged).
 */
function avgv_sort(array $appeals): array
{
    $rank = static function (array $a): int {
        if ((string) ($a['status'] ?? '') !== 'live') return 3;
        if (!empty($a['urgent'])) return 0;
        $s = Appeals::state($a);
        if ($s['ending_soon'] && !$s['ended']) return 1;
        return 2;
    };
    usort($appeals, static function (array $x, array $y) use ($rank): int {
        $r = $rank($x) <=> $rank($y);
        return $r !== 0 ? $r : ((int) ($y['featured'] ?? 0)) <=> ((int) ($x['featured'] ?? 0));
    });
    return $appeals;
}

/** The small label above an appeal tile. */
function avgv_kicker(array $a, array $st): string
{
    if ((string) ($a['status'] ?? '') === 'funded') return 'Funded';
    if (!empty($a['urgent'])) return 'Urgent';
    if (!empty($st['ending_soon']) && empty($st['ended'])) {
        $d = (int) $st['days_left'];
        return $d === 0 ? 'Last day' : ($d === 1 ? '1 day left' : $d . ' days left');
    }
    return ucfirst((string) ($a['kind'] ?? 'Appeal')) ?: 'Appeal';
}

/** The needs-board label for a cadence. */
function avgv_need_when(string $cadence): string
{
    return $cadence === 'daily' ? 'Today' : ($cadence === 'weekly' ? 'This week' : 'Still needed');
}

/** A width for a progress bar: 0–100, never negative, never past full. */
function avgv_pct($p): int
{
    return max(0, min(100, (int) ($p ?? 0)));
}

/** The line under the lead appeal's figures: donors and time left, whichever exist. */
function avgv_lead_meta(array $st): string
{
    $bits = [];
    if ((int) ($st['donors'] ?? 0) > 0) $bits[] = number_format((int) $st['donors']) . ((int) $st['donors'] === 1 ? ' donor' : ' donors');
    $d = $st['days_left'] ?? null;
    if ($d !== null && empty($st['ended'])) $bits[] = $d === 0 ? 'last day' : ($d === 1 ? '1 day left' : $d . ' days left');
    return implode(' · ', $bits);
}

/**
 * Within a category: open before covered, and among the open, the ones close
 * enough to finish first (GivePlace::finishable) — a ₦3,000 gap is the
 * cheapest whole outcome on the list. Otherwise the order staff set holds;
 * the sort is stable, so the catalogue still reads the way it was written.
 */
function avgv_item_order(array $items): array
{
    $rank = static function (array $it): int {
        if (empty($it['is_open'])) return 2;
        $money = (string) $it['kind'] === 'money' && (int) $it['qty_needed'] > 0;
        return ($money && GivePlace::finishable(['remaining' => (int) $it['line_ngn'], 'total' => (int) $it['qty_needed'] * (int) $it['unit_cost']])) ? 0 : 1;
    };
    $i = 0;
    $keyed = array_map(static function (array $it) use (&$i, $rank): array { return [$rank($it), $i++, $it]; }, $items);
    usort($keyed, static fn(array $x, array $y): int => [$x[0], $x[1]] <=> [$y[0], $y[1]]);
    return array_column($keyed, 2);
}

/**
 * The amount a visitor asked to place, from ?give= — so a link (Chioma's, a
 * shared one) and the form without JavaScript land on the page with the plan
 * already drawn. Whole naira, or 0 for none.
 */
function avgv_give_amount(array $get): int
{
    /* The no-script form sends both the chip and the "Other" box: a typed amount wins. */
    $raw = trim((string) ($get['give_other'] ?? '')) !== '' ? (string) $get['give_other'] : (string) ($get['give'] ?? '');
    $g = preg_replace('/[^0-9]/', '', $raw);
    return $g === '' ? 0 : (int) min(GivePlace::MAX_NGN + 1, (int) substr($g, 0, 9));
}

/** The one target a link points the sheet at (?for=item:12), if it is real and open. */
function avgv_give_for(array $get): ?array
{
    $k = (string) ($get['for'] ?? '');
    return preg_match('/^(need|item):[1-9][0-9]{0,9}$/', $k) ? GivePlace::target($k) : null;
}

/**
 * Is the viewer staff who can edit appeals? The same test give/manage.php
 * makes before it lets anybody in — so the page never offers a link the
 * console would refuse.
 */
function avgv_staff(): bool
{
    try {
        return function_exists('av_admin_role') && av_admin_role() !== ''
            && class_exists('AdminRoles') && AdminRoles::hasCap('money');
    } catch (Throwable $e) { return false; }
}

/** "₦4,000 finishes this" — or nothing, when the figure would not help. */
function avgv_finish_line(array $t): string
{
    return !empty($t['finish']) ? Appeals::naira((int) $t['remaining']) . ' finishes this' : '';
}
