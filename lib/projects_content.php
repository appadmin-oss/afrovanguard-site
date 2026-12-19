<?php
/**
 * projects_content.php — the seven Afrovanguard expressions, one source of truth.
 *
 * Expressions, not projects (owner, 2026-12-18): the seven are now called expressions, so
 * "project" means only the work members run under them (lib/WorkProjects.php). Paths
 * stay /projects/<slug>/ for now.
 *
 * Projects, not programmes (owner, 2026-11-05): Street-To-Stardom, Techome,
 * MediaPro, Kingdom Advancement Project, Africa GATES, Business Executive Club
 * and Career Hub. Programmes run UNDER a project and are listed on it in
 * 'programmes' — Next Generation Genius and LCASP (formerly the Alimosho Summer
 * School) are Street-To-Stardom's. The Academy is the learning platform, not a
 * project.
 *
 * Copy from design/Afrovanguard Projects.dc.html and Afrovanguard Project.dc.html
 * (REPLACEMENT_MAP row 6), ported as data. Read by:
 *   - projects/_detail.php   /projects/<slug>/ for every entry with 'local' => true
 *   - projects/index.html    static cards; tests/projects.test.php keeps them in step
 *   - Appeals::projects()    the programmes an appeal may be filed against (local only)
 *
 * Keys: abbr, name, cat (filter category), status, selective (gold dot +
 * application entry; otherwise green dot + open registration), img, href,
 * ext (another site: opens in a new tab), local (has a page here), d, tags,
 * mail (Talk to the team), gallery (optional, How to join images),
 * programmes (optional: [name, href, description] for each programme run under it;
 *            href '' when the programme has no page of its own).
 * Order is the design's card order.
 */
declare(strict_types=1);

$img = static fn (string $f): string => '/Images/' . $f;

return [
    'sts' => [
        'abbr' => 'STS', 'name' => 'Street-To-Stardom', 'cat' => 'Arts & Media',
        'art' => '/assets/img/expressions/art-sts-1920.webp',
        'status' => 'Year-round', 'selective' => false,
        'img' => '/assets/img/expressions/sts-2560.webp', 'href' => '/projects/sts/', 'ext' => false, 'local' => true,
        'd' => 'STS turns raw talent in music, dance and the performing arts into professional-grade careers, through relentless practice.',
        'tags' => ['Music', 'Dance', 'Performing Arts', 'Free'],
        'mail' => 'sts@afrovanguard.org.ng',
        'programmes' => [
            ['Next Generation Genius', 'https://next.afrovanguard.org.ng/',
             'Stretches exceptional young minds through competitive challenges, scholarships and residential programming.'],
            ['LCASP (Lagos Community Schools Advancement Project)', '/projects/sts/lcasp/',
             'Formerly the Alimosho Summer School, renamed as it grows beyond Alimosho: skills, values and mentorship at community centres across Lagos.'],
        ],
    ],
    'techhome' => [
        'abbr' => 'Techome', 'name' => 'Techome', 'cat' => 'Technology',
        'art' => '/assets/img/expressions/art-techhome-1920.webp',
        'status' => 'Ongoing intake', 'selective' => false,
        'img' => '/assets/img/expressions/techhome-2560.webp', 'href' => '/projects/techhome/', 'ext' => false, 'local' => true,
        'd' => 'Training the next generation of African developers, designers and tech entrepreneurs, right here in Alimosho.',
        'tags' => ['Web Dev', 'Design', 'Entrepreneurship', 'Free'],
        'mail' => 'tech@afrovanguard.org.ng',
    ],
    'mediapro' => [
        'abbr' => 'MediaPro', 'name' => 'MediaPro', 'cat' => 'Arts & Media',
        'art' => '/assets/img/expressions/art-mediapro-1920.webp',
        'status' => 'Active', 'selective' => false,
        'img' => '/assets/img/expressions/art-mediapro-1920.webp', 'href' => '/projects/mediapro/', 'ext' => false, 'local' => true,
        'd' => 'Developing journalists, content creators, videographers and digital storytellers who will shape how Africa is seen and heard.',
        'tags' => ['Journalism', 'Video', 'Content Creation'],
        'mail' => 'media@afrovanguard.org.ng',
    ],
    'kap' => [
        'abbr' => 'KAP', 'name' => 'Kingdom Advancement Project', 'cat' => 'Culture',
        'art' => '/assets/img/expressions/art-kap-1920.webp',
        'status' => 'Heritage-first', 'selective' => true,
        'img' => '/assets/img/expressions/kap-1920.webp', 'href' => '/projects/kap/', 'ext' => false, 'local' => true,
        'd' => 'Promoting the cultures of African kingdoms: cultural intelligence, leadership protocol and ethics, heritage development, and the traditional institutions that support leaders.',
        'tags' => ['Heritage', 'Culture', 'Leadership'],
        'mail' => 'kingdom@afrovanguard.org.ng',
    ],
    'africa-gates' => [
        'abbr' => 'GATES', 'name' => 'Africa GATES', 'cat' => 'Leadership',
        'art' => '/assets/img/expressions/art-africa-gates-1920.webp',
        'status' => 'Active', 'selective' => false,
        'img' => $img('gates1.png'), 'href' => 'https://afg.afrovanguard.org.ng', 'ext' => true, 'local' => false,
        'd' => 'Where Africa recognises its people: nominate someone who makes a difference, the community votes, judges score the finalists, and the honour stays on a verified public record.',
        'tags' => ['Awards', 'Nominations', 'Verified honours'],
        'mail' => 'gates@afrovanguard.org.ng',
    ],
    'bec' => [
        'abbr' => 'BEC', 'name' => 'Business Executive Club', 'cat' => 'Business',
        'art' => '/assets/img/expressions/art-bec-1920.webp',
        'status' => 'Active', 'selective' => false,
        'img' => $img(rawurlencode('Afrovanguard Volunteers Get-Together- Lagos ChapterOn December 8th, 2024, the Lagos Chapter of  (1)') . '.webp'),
        'href' => '/projects/bec/', 'ext' => false, 'local' => true,
        'd' => 'Rooms with seasoned executives, live pitch competitions, and the commercial instincts needed to grow lasting enterprises.',
        'tags' => ['Pitching', 'Executives', 'Enterprise'],
        'mail' => 'bec@afrovanguard.org.ng',
    ],
    'career-hub' => [
        'abbr' => 'Career Hub', 'name' => 'Career Hub', 'cat' => 'Business',
        'art' => '/assets/img/expressions/art-career-hub-1920.webp',
        'status' => 'Active', 'selective' => false,
        'img' => $img('career1.png'), 'href' => '/projects/career-hub/', 'ext' => false, 'local' => true,
        'd' => 'CV workshops, interview coaching, sector mentorship, and direct connections to employers hiring young Nigerians.',
        'tags' => ['CV Coaching', 'Mentorship', 'Job Placement'],
        'mail' => 'careers@afrovanguard.org.ng',
    ],
];
