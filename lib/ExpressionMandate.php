<?php
/**
 * lib/ExpressionMandate.php — what each of the seven Expressions is for (ADR 0144).
 *
 * From the Seven Expressions brief (owner, 19 December 2026), written for the public page:
 * the mandate, what the Expression is responsible for, the projects and programmes it runs,
 * its part in 2027 and its 2027 target where the brief sets one. The brief's internal
 * routine (weekly meetings and their minutes) stays off the public pages.
 *
 * projects/_detail.php prints it as the "Mandate" section; tests/expressionmandate.test.php
 * keeps every Expression complete and the copy free of dashes.
 */
declare(strict_types=1);

final class ExpressionMandate
{
    /** What the seven Expressions are, said once for every page. */
    public const IDEA = 'Afrovanguard (Ambassadors for Community, Tech and Cultural Advancements) works through seven Expressions. Each one is a division of the same institution, with its own mandate, its own team and its own record, and none of them stands alone.';

    /** What every Expression answers to the institution for. */
    public const OWES = [
        'Lives by Afrovanguard’s values in its work and its people.',
        'Sets a yearly plan with targets it can be held to.',
        'Keeps its team and its records in order, open for anyone to check.',
        'Reports on its work every month.',
        'Finds its own partners and its own funding.',
        'Works with the other six Expressions on shared work.',
        'Shows a contribution that can be measured.',
        'Trains the people who will take over from its leaders.',
        'Acts with integrity, in money and in word.',
    ];

    /** Projects and programmes that have a page of their own. */
    public const LINKS = [
        'STS-LCASP' => '/projects/sts/lcasp/',
        'NGG Club' => 'https://next.afrovanguard.org.ng/',
        'Africa GATES Awards' => 'https://afg.afrovanguard.org.ng',
    ];

    /** The line the brief closes on. */
    public const CLOSE = 'To preserve what is valuable, advance what is possible, protect what is essential and project what is worthy of humanity.';

    /**
     * slug => [
     *   'mandate' => one paragraph,
     *   'part'    => its part in 2027, finishing "In 2027, <abbr> …",
     *   'does'    => what it is responsible for: [short title, sentence],
     *   'groups'  => its projects and programmes by purpose: [group, what the group is for, [names]],
     *   'target'  => [figure, what, where] or null,
     *   'measure' => how it judges itself, or '',
     * ]
     */
    public const ALL = [
        'sts' => [
            'mandate' => 'Street-To-Stardom keeps Afrovanguard’s values alive by raising an incorruptible generation. It works on both sides of a child’s upbringing: the children themselves, and the parents, mentors and instructors who shape them.',
            'part' => 'develops the people',
            'does' => [
                ['Parents and mentors', 'Trains parents, mentors and instructors to hand on the values they hold.'],
                ['Character', 'Raises children in integrity, accountability, diligence, responsibility and care for their community.'],
                ['Whole education', 'Teaches character alongside academic, creative and technical skills.'],
                ['Talent', 'Finds gifted children early and gives their talent room to grow.'],
                ['Mentorship', 'Runs mentorship across generations, so those it mentors come back to mentor others.'],
                ['Proof of change', 'Measures how far each child’s character and competence have changed.'],
            ],
            'groups' => [
                ['For children', 'Year-round and holiday programmes where children learn skills and values together.', ['STS-LCASP', 'NGG Club', 'Summer Training School', 'Youth Bootcamps', 'Character and Leadership Development']],
                ['For the adults around them', 'The parents, mentors and instructors a child learns from.', ['Parent Development and Engagement', 'Mentor and Instructor Development']],
                ['Talent and progress', 'Finding what a child is good at, and checking how far they have come.', ['Talent Discovery and Development', 'Student Transformation Test']],
                ['For the community', 'Learning that reaches beyond the classroom.', ['Community Learning and Advancement Programmes']],
            ],
            'target' => ['1,500', 'children', 'across Alimosho, Isolo and Agege'],
            'measure' => 'STS judges itself by how much people change, not by how many enrol.',
        ],
        'techhome' => [
            'mandate' => 'Techome protects Afrovanguard’s values through technology. It builds and runs the institution’s own digital systems, so that the community creates, owns and maintains its technology instead of renting it from someone else.',
            'part' => 'builds the technology',
            'does' => [
                ['Own infrastructure', 'Builds and runs Afrovanguard’s own digital systems.'],
                ['Knowledge kept safe', 'Keeps the institution’s knowledge in systems it controls.'],
                ['Useful software', 'Builds software for problems the community actually has.'],
                ['Digital skills', 'Teaches young people to code, to design and to stay safe online.'],
                ['Responsible use', 'Holds technology to account: privacy, safety and honest use.'],
                ['Support for the six', 'Gives the other six Expressions the technology they need.'],
                ['Local builders', 'Grows local people who can build and repair technology themselves.'],
            ],
            'groups' => [
                ['Training', 'Skills young people can earn a living with.', ['Afrotech', 'Web Development', 'Application Development', 'Software Development and Coding', 'Graphics and Digital Design']],
                ['Safety and literacy', 'The basics everyone online needs.', ['Digital Literacy', 'Cybersecurity and Digital Safety']],
                ['Building for others', 'Technology for community organisations and for the institution itself.', ['NGO Digital Transformation', 'Afrovanguard Digital Infrastructure', 'Community Technology Development', 'Technology Innovation and Practical Solutions']],
            ],
            'target' => ['10', 'NGOs', 'in Alimosho, with advanced websites and applications of their own'],
            'measure' => '',
        ],
        'mediapro' => [
            'mandate' => 'MediaPro keeps Afrovanguard’s story. It documents and archives what the institution does, and tells the public what it does and why, in writing, film, photography and design.',
            'part' => 'preserves the narratives',
            'does' => [
                ['Archives', 'Keeps the institution’s archives and records.'],
                ['Documentation', 'Documents every project, the people in it and how they changed.'],
                ['Storytelling', 'Writes, films, photographs and designs the institution’s stories.'],
                ['One identity', 'Keeps one name, one look and one message across all seven Expressions.'],
                ['A lasting archive', 'Builds a digital archive that will outlast any one team.'],
                ['Reporting', 'Reports impact to partners in a form they can check.'],
                ['Visibility', 'Makes sure the work of every Expression is seen.'],
            ],
            'groups' => [
                ['Recording the work', 'What happened, who was there and what changed.', ['Institutional Documentation', 'Project and Event Documentation', 'Photography and Visual Documentation', 'Institutional Archives and Records']],
                ['Telling the story', 'Writing, film and design for the public.', ['Digital Content Writing and Publishing', 'Video Production and Documentaries', 'Graphics and Creative Design', 'Community Impact Stories']],
                ['Reaching people', 'How the institution speaks to the press and the public.', ['Brand Communication', 'Media and Public Relations', 'Digital Media Campaigns']],
            ],
            'target' => null,
            'measure' => '',
        ],
        'kap' => [
            'mandate' => 'The Kingdom Advancement Project preserves Africa’s kingdoms and cultures and turns them into lasting value. Festivals, heritage work and partnership with traditional institutions carry the culture to young people and give it an economic future.',
            'part' => 'preserves kingdoms and cultures',
            'does' => [
                ['Documentation', 'Documents kingdoms, their history and their customs.'],
                ['Identity', 'Helps communities keep their cultural identity.'],
                ['Festivals', 'Holds cultural festivals.'],
                ['Income from culture', 'Creates income from culture, through craft, tourism and events.'],
                ['Tourism', 'Promotes cultural tourism and heritage sites.'],
                ['Traditional institutions', 'Works with traditional rulers and their institutions.'],
                ['Young people', 'Passes cultural knowledge from elders to young people.'],
                ['Culture as an asset', 'Treats culture as something worth investing in.'],
            ],
            'groups' => [
                ['Preserving heritage', 'Recording what a kingdom knows before it is lost.', ['Kingdom and Cultural Heritage Preservation', 'Cultural Documentation and Research', 'Traditional Institution Engagement']],
                ['Celebrating it', 'Festivals, performance and exhibitions open to everyone.', ['African Cultural Festivals', 'Indigenous Music, Dance and Performing Arts', 'Cultural Exhibitions', 'Community Heritage Celebrations']],
                ['Making it last', 'Income for the culture and for its next generation.', ['Cultural Tourism and Heritage Promotion', 'Traditional Craft and Enterprise Development', 'Cultural Education and Intergenerational Knowledge Transfer']],
            ],
            'target' => null,
            'measure' => '',
        ],
        'africa-gates' => [
            'mandate' => 'Africa GATES, the Global Approach to Entertainment Services, carries Afrovanguard’s values and culture through entertainment. It finds and manages talent, and its stages bring communities together.',
            'part' => 'brings communities together',
            'does' => [
                ['Talent', 'Discovers, manages and promotes talent.'],
                ['Values on stage', 'Uses its stages to carry Afrovanguard’s values.'],
                ['Community', 'Brings communities together at shared events.'],
                ['Paying its way', 'Builds entertainment services that cover their costs and add to the institution’s income.'],
                ['Opportunity', 'Opens doors for the talents it manages.'],
                ['Industry', 'Partners with the creative industry.'],
                ['Reach', 'Connects talent to national and international stages.'],
                ['Peace', 'Uses entertainment to build peace between neighbours.'],
            ],
            'groups' => [
                ['Flagship events', 'The nights the community gathers for.', ['Alimosho Carol Concert and Awards', 'Africa GATES Awards', 'Community Entertainment Festivals']],
                ['Talent', 'From discovery to a career on stage.', ['Talent Discovery and Management', 'Artist and Performer Development', 'Talent Showcases and Performances']],
                ['The industry', 'Running events and building connections.', ['Entertainment and Event Management', 'Creative Industry Networking', 'Entertainment Partnerships', 'Global Creative Industry Connections']],
            ],
            'target' => null,
            'measure' => '',
        ],
        'bec' => [
            'mandate' => 'The Business Executive Club treats enterprise as stewardship. It builds business leaders who answer for their wealth, and businesses strong enough to outlive their founders.',
            'part' => 'develops accountable enterprise',
            'does' => [
                ['Network', 'Brings business owners into one network.'],
                ['Leadership', 'Trains entrepreneurs and executives to lead and manage.'],
                ['Mentorship', 'Mentors businesses through each stage of growth.'],
                ['Cooperative savings', 'Runs cooperative savings for members’ enterprises.'],
                ['Investment', 'Prepares businesses to take on investment.'],
                ['Succession', 'Plans succession, so a business survives its founder.'],
                ['Accountability', 'Teaches financial accountability.'],
                ['Community', 'Builds enterprises that serve their community.'],
            ],
            'groups' => [
                ['Starting and leading', 'The skills to start a business and run it well.', ['Entrepreneurship Development', 'Business Leadership and Management Training', 'Business Mentorship']],
                ['Growing', 'Money, partners and the readiness to grow.', ['BEC Network', 'Business Networking and Partnerships', 'Cooperative Savings and Enterprise Development', 'Investment Readiness', 'Business Growth and Sustainability']],
                ['Lasting', 'Businesses that answer for their money and outlive their founders.', ['Succession Planning', 'Financial Accountability and Stewardship', 'Community Enterprise Development']],
            ],
            'target' => null,
            'measure' => '',
        ],
        'career-hub' => [
            'mandate' => 'Career Hub develops citizens who serve, who answer for their work and who take responsibility. It treats service as faithfulness to people, and gives young people the skills to serve well.',
            'part' => 'develops service',
            'does' => [
                ['Career guidance', 'Mentors young people on their careers.'],
                ['Professional skills', 'Builds professional and leadership skills.'],
                ['Volunteers', 'Develops volunteers.'],
                ['Work experience', 'Places people in internships and work experience.'],
                ['Employability', 'Trains people for the jobs that are out there.'],
                ['Service', 'Teaches service and accountability at work.'],
                ['Networks', 'Builds professional networks.'],
                ['Placement', 'Connects people to jobs.'],
            ],
            'groups' => [
                ['Learning to serve', 'Service and leadership, starting in the community.', ['Community Influencers Master Class (CIMC)', 'Leadership Development', 'Volunteer Development', 'Service and Accountability Training']],
                ['Getting ready for work', 'Guidance and skills before the first job.', ['Career Mentorship and Guidance', 'Professional Development', 'Employability and Skills Development']],
                ['Into work', 'Experience, contacts and a place to start.', ['Internship and Work Experience', 'Professional Networking', 'Career Opportunities and Placement']],
            ],
            'target' => null,
            'measure' => '',
        ],
    ];

    /** @return array{mandate:string,part:string,does:list<array{0:string,1:string}>,groups:list<array>,runs:list<string>,target:?array,measure:string}|null */
    public static function of(string $slug): ?array
    {
        $m = self::ALL[$slug] ?? null;
        if ($m === null) return null;
        $m['runs'] = array_merge(...array_map(static fn(array $g): array => $g[2], $m['groups']));
        return $m;
    }

    /** "In 2027, STS develops the people; Techome builds the technology; …" with $slug's own part first. */
    public static function parts(array $projects): array
    {
        $out = [];
        foreach (self::ALL as $s => $m) $out[$s] = [(string) ($projects[$s]['abbr'] ?? $s), $m['part'], (string) ($projects[$s]['href'] ?? '')];
        return $out;
    }
}
