<?php
/** The dated items of the 2027 session calendar (ADR 0073), as Afrovanguard events the
 *  office can edit in the Studio: the children's summer training (2–27 August) and the
 *  Exhibition, Principal Awards and Incorruptible Child Award (28 August). The rest of the
 *  outline has no dates yet and stays off the calendar. Adds each only if an event with
 *  that title is not already on that day. Never edit once it has run — fix forward. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    SiteEvents::ensure();
    $st = $main->prepare('SELECT COUNT(*) FROM av_site_events WHERE title = ? AND starts_at LIKE ?');
    $events = [
        ['title' => 'Children’s Summer Training', 'category' => 'Learning', 'starts_at' => '2027-08-02', 'ends_at' => '2027-08-27', 'all_day' => 1,
         'summary' => 'Four weeks of training for children in the Summer 2027 session.'],
        ['title' => 'Exhibition, Principal Awards and Incorruptible Child Award', 'category' => 'Community', 'starts_at' => '2027-08-28', 'ends_at' => '', 'all_day' => 1,
         'summary' => 'The close of the children’s summer training: their exhibition, the Principal Awards and the Incorruptible Child Award.'],
    ];
    foreach ($events as $ev) {
        $ev += ['audience' => 'public', 'status' => 'published'];
        $st->execute([$ev['title'], $ev['starts_at'] . '%']);
        if ((int) $st->fetchColumn() > 0) continue;
        $r = SiteEvents::save($ev, 'migration 0036');
        if (empty($r['ok'])) throw new RuntimeException('0036: ' . ($r['error'] ?? 'not saved'));
    }
}];
