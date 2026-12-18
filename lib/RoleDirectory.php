<?php
/**
 * lib/RoleDirectory.php — the framework's institutional role directory (§8.2, ADR 0061).
 *
 * The master catalogue of the functions Afrovanguard may appoint people to,
 * sections A–I of the 2027 framework, each with its department, its kind (which
 * decides whether a second admin approves it: Appointments::AUTHORITY) and the
 * responsibility the framework gives it.
 *
 * An appointment may name a role from here (appointments.role_key). It then
 * takes the role's department, kind and responsibilities unless the form says
 * otherwise, and its title defaults to the role's. A title can still be made
 * specific ("STS Media Documentation Officer"): the role says what kind of
 * work it is, the title says where. An appointment with no role key is still
 * allowed, for a function the catalogue does not yet have.
 *
 * Keys are stored: never rename one. Add roles freely; retire one by leaving
 * it here (old appointments still name it).
 */
declare(strict_types=1);

final class RoleDirectory
{
    /** The framework's sections, in its order. */
    public const SECTIONS = [
        'A' => 'Leadership, administration & governance',
        'B' => 'Partnerships, grants & fundraising',
        'C' => 'Media & communications',
        'D' => 'Community engagement & field operations',
        'E' => 'Education, mentorship & development',
        'F' => 'Technology & digital innovation',
        'G' => 'Finance, procurement & logistics',
        'H' => 'Research, strategy & impact',
        'I' => 'Specialised programme roles',
    ];

    /** key => [section, title, department, kind, responsibility] */
    public const ROLES = [
        // A. Leadership, administration and governance
        'institutional_coordinator' => ['A', 'Institutional Coordinator', 'administration', 'coordinator', 'Coordinates institutional operations'],
        'department_lead'           => ['A', 'Department Lead', 'administration', 'lead', 'Supervises a major functional department'],
        'project_director'          => ['A', 'Project Director', 'projects', 'lead', 'Provides strategic project direction'],
        'project_manager'           => ['A', 'Project Manager', 'projects', 'lead', 'Manages project execution'],
        'project_coordinator'       => ['A', 'Project Coordinator', 'projects', 'coordinator', 'Coordinates day-to-day activities'],
        'administrative_officer'    => ['A', 'Administrative Officer', 'administration', 'officer', 'Handles administration and records'],
        'secretary'                 => ['A', 'Secretary', 'administration', 'officer', 'Meeting records and correspondence'],
        'compliance_officer'        => ['A', 'Compliance Officer', 'administration', 'officer', 'Supports policy and standards compliance'],
        'me_officer'                => ['A', 'Monitoring and Evaluation Officer', 'research', 'officer', 'Tracks project outcomes'],
        'operations_officer'        => ['A', 'Operations Officer', 'administration', 'officer', 'Coordinates operational activities'],
        // B. Partnerships, grants and fundraising
        'partnerships_lead'         => ['B', 'Partnerships Lead', 'partnerships', 'lead', 'Develops institutional relationships'],
        'partnership_officer'       => ['B', 'Partnership Officer', 'partnerships', 'officer', 'Manages partner engagement'],
        'grant_writer'              => ['B', 'Grant Proposal Writer', 'partnerships', 'officer', 'Prepares grant proposals'],
        'grant_researcher'          => ['B', 'Grant Researcher', 'partnerships', 'officer', 'Identifies funding opportunities'],
        'fundraising_officer'       => ['B', 'Fundraising Officer', 'partnerships', 'officer', 'Mobilises financial resources'],
        'sponsorship_officer'       => ['B', 'Sponsorship Officer', 'partnerships', 'officer', 'Secures sponsorships'],
        'donor_relations_officer'   => ['B', 'Donor Relations Officer', 'partnerships', 'officer', 'Maintains donor relationships'],
        'business_dev_officer'      => ['B', 'Business Development Officer', 'partnerships', 'officer', 'Identifies growth opportunities'],
        'stakeholder_officer'       => ['B', 'Stakeholder Relations Officer', 'partnerships', 'officer', 'Manages external relationships'],
        'proposal_coordinator'      => ['B', 'Proposal Development Coordinator', 'partnerships', 'coordinator', 'Coordinates proposal development'],
        // C. Media and communications
        'communications_lead'       => ['C', 'Communications Lead', 'communications', 'lead', 'Directs communication activities'],
        'pr_officer'                => ['C', 'Public Relations Officer', 'communications', 'officer', 'Manages public relations'],
        'content_writer'            => ['C', 'Content Writer', 'communications', 'officer', 'Develops written content'],
        'social_media_manager'      => ['C', 'Social Media Manager', 'communications', 'officer', 'Manages social platforms'],
        'graphic_designer'          => ['C', 'Graphic Designer', 'communications', 'officer', 'Creates visual materials'],
        'photographer'              => ['C', 'Photographer', 'communications', 'officer', 'Documents activities through photography'],
        'videographer'              => ['C', 'Videographer', 'communications', 'officer', 'Records project activities'],
        'video_editor'              => ['C', 'Video Editor', 'communications', 'officer', 'Edits video content'],
        'media_documentation'       => ['C', 'Media Documentation Officer', 'communications', 'officer', 'Maintains media records'],
        'digital_marketing'         => ['C', 'Digital Marketing Officer', 'communications', 'officer', 'Manages digital campaigns'],
        'brand_strategist'          => ['C', 'Brand Strategist', 'communications', 'officer', 'Supports brand positioning'],
        'communications_officer'    => ['C', 'Communications Officer', 'communications', 'officer', 'Coordinates internal and external messages'],
        // D. Community engagement and field operations
        'community_lead'            => ['D', 'Community Engagement Lead', 'community', 'lead', 'Directs community engagement'],
        'mobilisation_officer'      => ['D', 'Community Mobilisation Officer', 'community', 'officer', 'Mobilises community participation'],
        'field_officer'             => ['D', 'Field Officer', 'community', 'officer', 'Conducts physical field activities'],
        'community_liaison'         => ['D', 'Community Liaison Officer', 'community', 'officer', 'Maintains local relationships'],
        'school_engagement'         => ['D', 'School Engagement Officer', 'community', 'officer', 'Engages schools and educational institutions'],
        'outreach_officer'          => ['D', 'Outreach Officer', 'community', 'officer', 'Conducts outreach activities'],
        'volunteer_mobilisation'    => ['D', 'Volunteer Mobilisation Officer', 'community', 'officer', 'Recruits and mobilises volunteers'],
        'field_research_officer'    => ['D', 'Field Research Officer', 'community', 'officer', 'Collects field information'],
        'welfare_officer'           => ['D', 'Welfare Officer', 'community', 'officer', 'Supports participant welfare'],
        'community_visitor'         => ['D', 'Community Visitor', 'community', 'volunteer', 'Conducts approved community visits'],
        // E. Education, mentorship and development
        'education_lead'            => ['E', 'Education Programme Lead', 'education', 'lead', 'Oversees educational programmes'],
        'mentorship_coordinator'    => ['E', 'Mentorship Coordinator', 'education', 'coordinator', 'Coordinates mentorship'],
        'mentor'                    => ['E', 'Mentor', 'education', 'mentor', 'Provides guidance and support'],
        'instructor'                => ['E', 'Instructor', 'education', 'instructor', 'Delivers instruction'],
        'facilitator'               => ['E', 'Facilitator', 'education', 'instructor', 'Leads learning sessions'],
        'curriculum_developer'      => ['E', 'Curriculum Developer', 'education', 'officer', 'Develops learning materials'],
        'training_coordinator'      => ['E', 'Training Coordinator', 'education', 'coordinator', 'Organises training activities'],
        'career_mentor'             => ['E', 'Career Development Mentor', 'education', 'mentor', 'Supports career development'],
        'youth_dev_officer'         => ['E', 'Youth Development Officer', 'education', 'officer', 'Coordinates youth development'],
        'ld_officer'                => ['E', 'Learning and Development Officer', 'education', 'officer', 'Tracks learning and capacity building'],
        // F. Technology and digital innovation
        'technology_lead'           => ['F', 'Technology Lead', 'technology', 'lead', 'Oversees technology initiatives'],
        'web_developer'             => ['F', 'Web Developer', 'technology', 'officer', 'Develops websites'],
        'software_developer'        => ['F', 'Software Developer', 'technology', 'officer', 'Builds digital systems'],
        'ux_designer'               => ['F', 'UI/UX Designer', 'technology', 'officer', 'Designs digital experiences'],
        'it_support'                => ['F', 'IT Support Officer', 'technology', 'officer', 'Provides technical support'],
        'data_analyst'              => ['F', 'Data Analyst', 'technology', 'officer', 'Analyses organisational data'],
        'database_admin'            => ['F', 'Database Administrator', 'technology', 'officer', 'Maintains databases'],
        'cybersecurity_officer'     => ['F', 'Cybersecurity Officer', 'technology', 'officer', 'Supports information security'],
        'digital_skills_instructor' => ['F', 'Digital Skills Instructor', 'technology', 'instructor', 'Teaches digital skills'],
        'portal_admin'              => ['F', 'Portal Administrator', 'technology', 'officer', 'Manages portal operations'],
        // G. Finance, procurement and logistics
        'finance_lead'              => ['G', 'Finance Lead', 'finance', 'lead', 'Oversees financial operations'],
        'accountant'                => ['G', 'Accountant', 'finance', 'officer', 'Maintains financial records'],
        'financial_officer'         => ['G', 'Financial Officer', 'finance', 'officer', 'Handles financial administration'],
        'budget_officer'            => ['G', 'Budget Officer', 'finance', 'officer', 'Prepares and monitors budgets'],
        'procurement_officer'       => ['G', 'Procurement Officer', 'finance', 'officer', 'Coordinates procurement'],
        'logistics_coordinator'     => ['G', 'Logistics Coordinator', 'finance', 'coordinator', 'Manages logistical requirements'],
        'inventory_officer'         => ['G', 'Inventory Officer', 'finance', 'officer', 'Maintains asset records'],
        'events_coordinator'        => ['G', 'Events Coordinator', 'finance', 'coordinator', 'Coordinates events'],
        // H. Research, strategy and impact
        'research_lead'             => ['H', 'Research Lead', 'research', 'lead', 'Directs research activities'],
        'research_officer'          => ['H', 'Research Officer', 'research', 'officer', 'Conducts research'],
        'policy_researcher'         => ['H', 'Policy Researcher', 'research', 'officer', 'Examines policies and institutional issues'],
        'strategic_planning'        => ['H', 'Strategic Planning Officer', 'research', 'officer', 'Supports strategic planning'],
        'impact_officer'            => ['H', 'Impact Assessment Officer', 'research', 'officer', 'Assesses outcomes'],
        'documentation_officer'     => ['H', 'Documentation Officer', 'research', 'officer', 'Maintains project documentation'],
        'reporting_officer'         => ['H', 'Reporting Officer', 'research', 'officer', 'Prepares reports'],
        'data_collection_officer'   => ['H', 'Data Collection Officer', 'research', 'officer', 'Collects information'],
        'knowledge_officer'         => ['H', 'Knowledge Management Officer', 'research', 'officer', 'Organises institutional knowledge'],
        // I. Specialised programme roles (activated by the nature of a programme)
        'music_director'            => ['I', 'Music Director', 'programmes', 'lead', 'Directs a music programme'],
        'choir_coordinator'         => ['I', 'Choir Coordinator', 'programmes', 'coordinator', 'Coordinates a choir'],
        'music_instructor'          => ['I', 'Music Instructor', 'programmes', 'instructor', 'Teaches music'],
        'chess_instructor'          => ['I', 'Chess Instructor', 'programmes', 'instructor', 'Teaches chess'],
        'arts_instructor'           => ['I', 'Arts Instructor', 'programmes', 'instructor', 'Teaches the arts'],
        'cultural_coordinator'      => ['I', 'Cultural Programme Coordinator', 'programmes', 'coordinator', 'Coordinates a cultural programme'],
        'sports_coordinator'        => ['I', 'Sports Coordinator', 'programmes', 'coordinator', 'Coordinates sports activities'],
        'entrepreneurship_facilitator' => ['I', 'Entrepreneurship Facilitator', 'programmes', 'instructor', 'Leads entrepreneurship sessions'],
        'business_mentor'           => ['I', 'Business Mentor', 'programmes', 'mentor', 'Mentors enterprise participants'],
        'competition_coordinator'   => ['I', 'Competition Coordinator', 'programmes', 'coordinator', 'Coordinates a competition'],
        'awards_coordinator'        => ['I', 'Awards Coordinator', 'programmes', 'coordinator', 'Coordinates awards'],
        'adjudicator'               => ['I', 'Adjudicator or Judge', 'programmes', 'officer', 'Judges a competition or award'],
        'programme_host'            => ['I', 'Programme Host', 'programmes', 'volunteer', 'Hosts a programme'],
        'event_presenter'           => ['I', 'Event Presenter', 'programmes', 'volunteer', 'Presents at an event'],
    ];

    public static function has(string $key): bool { return isset(self::ROLES[$key]); }

    /** One role, shaped; null when the key is not in the directory. */
    public static function get(string $key): ?array
    {
        if (!isset(self::ROLES[$key])) return null;
        [$sec, $title, $dept, $kind, $duty] = self::ROLES[$key];
        return ['key' => $key, 'section' => $sec, 'section_label' => self::SECTIONS[$sec], 'title' => $title, 'department' => $dept,
                'kind' => $kind, 'duties' => $duty, 'authority' => Appointments::carriesAuthority($kind)];
    }

    /** Every role, in the framework's order: what the Studio's role picker lists. */
    public static function all(): array
    {
        return array_values(array_map(fn($k) => self::get($k), array_keys(self::ROLES)));
    }

    /**
     * The directory with how many people hold each role now: what the Studio's
     * role directory shows, so a vacant function is visible. Counts only.
     */
    public static function withHolders(): array
    {
        Appointments::ensure();
        $n = [];
        foreach (Database::pdo()->query("SELECT role_key, COUNT(*) AS n FROM appointments WHERE status = 'active' AND role_key <> '' GROUP BY role_key")->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $n[(string) $r['role_key']] = (int) $r['n'];
        }
        return array_map(fn($r) => $r + ['holders' => $n[$r['key']] ?? 0], self::all());
    }
}
