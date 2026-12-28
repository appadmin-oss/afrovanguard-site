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
 *   - expressions/index.html    static cards; tests/projects.test.php keeps them in step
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
        'img' => '/assets/img/expressions/art-sts-1920.webp', 'href' => '/projects/sts/', 'ext' => false, 'local' => true,
        'd' => 'Preserves our values by raising an incorruptible generation: children, and the parents, mentors and instructors who form them. Home of the NGG Club and the Summer Impact School.',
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
        'img' => '/assets/img/expressions/art-techhome-1920.webp', 'href' => '/projects/techhome/', 'ext' => false, 'local' => true,
        'd' => 'Protects our values through technology: builds our own digital infrastructure, trains young people in code and design, and helps community organisations go digital.',
        'tags' => ['Web Dev', 'Design', 'Entrepreneurship', 'Free'],
        'mail' => 'tech@afrovanguard.org.ng',
    ],
    'mediapro' => [
        'abbr' => 'MediaPro', 'name' => 'MediaPro', 'cat' => 'Arts & Media',
        'art' => '/assets/img/expressions/art-mediapro-1920.webp',
        'status' => 'Active', 'selective' => false,
        'img' => '/assets/img/expressions/art-mediapro-1920.webp', 'href' => '/projects/mediapro/', 'ext' => false, 'local' => true,
        'd' => 'Keeps our story: documents every project, archives our history, and tells what we do and why through writing, film, photography and design.',
        'tags' => ['Journalism', 'Video', 'Content Creation'],
        'mail' => 'media@afrovanguard.org.ng',
    ],
    'kap' => [
        'abbr' => 'KAP', 'name' => 'Kingdom Advancement Project', 'cat' => 'Culture',
        'art' => '/assets/img/expressions/art-kap-1920.webp',
        'status' => 'Heritage-first', 'selective' => true,
        'img' => '/assets/img/expressions/art-kap-1920.webp', 'href' => '/projects/kap/', 'ext' => false, 'local' => true,
        'd' => 'Preserves our kingdoms and cultures and turns them into lasting value, through festivals, heritage work and partnership with traditional institutions.',
        'tags' => ['Heritage', 'Culture', 'Leadership'],
        'mail' => 'kingdom@afrovanguard.org.ng',
    ],
    'africa-gates' => [
        'abbr' => 'GATES', 'name' => 'Africa GATES', 'cat' => 'Leadership',
        'art' => '/assets/img/expressions/art-africa-gates-1920.webp',
        'status' => 'Active', 'selective' => false,
        'img' => '/assets/img/expressions/art-africa-gates-1920.webp', 'href' => '/projects/africa-gates/', 'ext' => false, 'local' => true,
        'site' => ['https://afg.afrovanguard.org.ng', 'afg.afrovanguard.org.ng'],
        'd' => 'Projects our values and culture through entertainment: discovers and manages talent, runs the Africa GATES Awards, and brings communities together on its stages.',
        'tags' => ['Talent', 'Entertainment', 'Awards'],
        'mail' => 'gates@afrovanguard.org.ng',
    ],
    'bec' => [
        'abbr' => 'BEC', 'name' => 'Business Executive Club', 'cat' => 'Business',
        'art' => '/assets/img/expressions/art-bec-1920.webp',
        'status' => 'Active', 'selective' => false,
        'img' => '/assets/img/expressions/art-bec-1920.webp',
        'href' => '/projects/bec/', 'ext' => false, 'local' => true,
        'd' => 'Treats enterprise as stewardship: builds accountable business leaders, sustainable wealth and businesses that outlive their founders.',
        'tags' => ['Pitching', 'Executives', 'Enterprise'],
        'mail' => 'bec@afrovanguard.org.ng',
    ],
    'career-hub' => [
        'abbr' => 'Career Hub', 'name' => 'Career Hub', 'cat' => 'Business',
        'art' => '/assets/img/expressions/art-career-hub-1920.webp',
        'status' => 'Active', 'selective' => false,
        'img' => '/assets/img/expressions/art-career-hub-1920.webp', 'href' => '/projects/career-hub/', 'ext' => false, 'local' => true,
        'd' => 'Trains citizens in service, accountability and responsibility: mentorship, volunteering, internships and the professional skills to serve well.',
        'tags' => ['CV Coaching', 'Mentorship', 'Job Placement'],
        'mail' => 'careers@afrovanguard.org.ng',
    ],
];
