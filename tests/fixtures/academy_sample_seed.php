<?php
/**
 * tests/fixtures/academy_sample_seed.php — TEST DATA ONLY. Loads the sample
 * courses (academy_sample_courses.php) into the test suite's throwaway
 * database. Called by tests/run.php; never by the site.
 */
declare(strict_types=1);

function av_seed_courses(PDO $pdo, bool $fresh = false): void
{
    $courses = require __DIR__ . '/academy_sample_courses.php';
    $pdo->beginTransaction();
    try {
        if ($fresh) $pdo->exec('DELETE FROM courses');
        $cols = ['slug','title','summary','body_html','cover_url','category','level','format',
                 'duration','price','location','gradient','outcomes','cta_url','featured','status','sort'];
        $ph = implode(',', array_map(fn($c) => ":$c", $cols));
        $st = $pdo->prepare(Database::insertIgnoreExpr('courses', implode(',', $cols), $ph));
        foreach ($courses as $c) {
            $st->execute([
                ':slug' => $c['slug'], ':title' => $c['title'], ':summary' => $c['summary'] ?? '',
                ':body_html' => $c['body_html'] ?? '', ':cover_url' => $c['cover_url'] ?? null,
                ':category' => $c['category'] ?? 'Programme', ':level' => $c['level'] ?? 'All levels',
                ':format' => $c['format'] ?? 'In-person', ':duration' => $c['duration'] ?? '',
                ':price' => $c['price'] ?? 'Free', ':location' => $c['location'] ?? 'Alimosho, Lagos',
                ':gradient' => $c['gradient'] ?? 'g-gold', ':outcomes' => $c['outcomes'] ?? '',
                ':cta_url' => $c['cta_url'] ?? null, ':featured' => !empty($c['featured']) ? 1 : 0,
                ':status' => $c['status'] ?? 'published', ':sort' => $c['sort'] ?? 0,
            ]);
        }
        $pdo->commit();
    } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
}

