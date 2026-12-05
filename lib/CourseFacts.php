<?php
/**
 * lib/CourseFacts.php — the one source for what a course page states about a
 * course: how long it takes, how it is delivered, its pass mark and its price.
 *
 * Why: the course pages drew these from different places and contradicted
 * themselves — "12 weeks" from a free-text label beside "1 hr 35 min total"
 * from the lessons and "suggested 3 weeks" from the module count; a pass mark
 * of 70% on the page and 67% in the quiz; a course taken online labelled
 * "In-person"; a paid course whose structured data said it was free.
 *
 * The rules:
 *
 *   · LENGTH is the lessons' stated minutes added up — the only figure
 *     anybody measured. A suggested pace in weeks is shown only when staff
 *     set one (courses.pace_weeks); it is never made up from the module count.
 *   · DELIVERY of a course with lessons here is "Online, self-paced": that is
 *     how it is taken. The free-text `format`, `duration` and `location`
 *     describe the programme the course belongs to; when that programme meets
 *     in person they are shown as such ("Also runs in person: 12 weeks,
 *     Alimosho, Lagos"), never as the course's own delivery or length. A
 *     course with no lessons yet is only that programme, so its own labels
 *     stand.
 *   · PASS MARK is CourseRules::passMark — the course's, for every quiz too.
 *   · PRICE comes from the access rule and price_ngn, in naira. The free-text
 *     `price` label is not read: it said "Free" on a paid course.
 */
declare(strict_types=1);

final class CourseFacts
{
    /** "1 hr 35 min" / "45 min". */
    public static function minutes(int $m): string
    {
        if ($m <= 0) return '';
        return $m >= 60 ? (intdiv($m, 60) . ' hr' . ($m % 60 ? ' ' . ($m % 60) . ' min' : '')) : $m . ' min';
    }

    /**
     * Everything a page states about the course.
     *
     *   lessons, minutes   counted from the curriculum
     *   length             "1 hr 35 min of lessons" (or the programme's own label when there are no lessons)
     *   pace               "about 4 weeks" only when staff set pace_weeks, else ''
     *   delivery           "Online, self-paced" for a course with lessons
     *   programme          "In person: 12 weeks · Alimosho, Lagos" for the programme it belongs to, or ''
     *   pass_mark          the course's pass mark
     *   price              ['label', 'note', 'free' => bool, 'amount' => int naira|null, 'currency' => 'NGN']
     */
    public static function of(array $course, ?array $curriculum = null): array
    {
        $curriculum = $curriculum ?? (empty($course['id']) ? [] : (new LmsRepository())->curriculum((int) $course['id']));
        $lessons = 0; $mins = 0;
        foreach ($curriculum as $m) foreach ($m['lessons'] as $l) { $lessons++; $mins += max(0, (int) ($l['duration_min'] ?? 0)); }
        $format = trim((string) ($course['format'] ?? ''));
        $label = trim((string) ($course['duration'] ?? ''));
        $where = trim((string) ($course['location'] ?? ''));
        $inPerson = $format !== '' && strcasecmp($format, 'Online') !== 0;
        $pace = (int) ($course['pace_weeks'] ?? 0);

        if ($lessons > 0) {
            $length = $mins > 0 ? self::minutes($mins) . ' of lessons' : avac_plural_safe($lessons, 'lesson');
            $delivery = 'Online, self-paced';
            $programme = $inPerson ? trim($format . ($label !== '' ? ': ' . $label : '') . ($where !== '' ? ' · ' . $where : '')) : '';
        } else {
            $length = $label;
            $delivery = $format;
            $programme = '';
        }
        return [
            'lessons' => $lessons, 'minutes' => $mins, 'length' => $length,
            'pace' => $pace > 0 ? 'about ' . $pace . ' week' . ($pace === 1 ? '' : 's') : '',
            'pace_weeks' => $pace,
            'delivery' => $delivery, 'programme' => $programme,
            'location' => ($lessons > 0 && !$inPerson) ? '' : $where,
            'pass_mark' => CourseRules::passMark($course),
            'price' => self::price($course),
        ];
    }

    /** What it costs, in one currency, from the access rule. */
    public static function price(array $course): array
    {
        $access = (string) ($course['access_type'] ?? 'open');
        $ngn = (int) ($course['price_ngn'] ?? 0);
        if ($access === 'paid') {
            return $ngn > 0
                ? ['label' => '₦' . number_format($ngn), 'note' => 'One-time fee in naira (NGN) · certificate included · free for Academy members.', 'free' => false, 'amount' => $ngn, 'currency' => 'NGN']
                : ['label' => 'Paid', 'note' => 'The fee has not been set yet — contact the Academy.', 'free' => false, 'amount' => null, 'currency' => 'NGN'];
        }
        if ($access === 'membership') {
            $headline = class_exists('AcademyDonation') ? AcademyDonation::headline() : 'Members only';
            $note = class_exists('AcademyDonation') ? AcademyDonation::note() : 'Included with Academy membership.';
            return ['label' => $headline, 'note' => $note, 'free' => false, 'amount' => class_exists('AcademyDonation') ? AcademyDonation::fromNgn() : null, 'currency' => 'NGN'];
        }
        if ($access === 'restricted') return ['label' => 'Restricted', 'note' => 'Invite or pass required.', 'free' => false, 'amount' => null, 'currency' => 'NGN'];
        return ['label' => 'Free', 'note' => '', 'free' => true, 'amount' => 0, 'currency' => 'NGN'];
    }
}

/** "1 lesson" / "6 lessons" without depending on the Academy page helpers. */
function avac_plural_safe(int $n, string $word): string
{
    return $n . ' ' . $word . ($n === 1 ? '' : 's');
}
