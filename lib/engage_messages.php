<?php
/**
 * lib/engage_messages.php — the words of Afrovanguard's member messages.
 *
 * Every declaration ends in the first person and is tied to the ethos
 * (lib/ethos_content.php): one of the nine commitments ("c:…"), the six
 * leadership qualities ("l:…") or the seven values ("v:…"). Each is short
 * enough to travel as two SMS segments and as a WhatsApp parameter.
 *
 * This file is the LIBRARY, not the queue. Lib/Engage.php draws on it:
 *   - "Fill the queue" in the Studio turns the right ones for the coming days
 *     (season first, then the least-used evergreen) into drafts, which a second
 *     person approves as usual;
 *   - the AI rework (lib/EngageAi.php) starts from these, never from nothing;
 *   - if a day still has nothing approved and the reserve is empty, the day's
 *     seasonal or evergreen line is used, so members are never left without one.
 *
 * Seasons: 'md' windows are month-day ranges that wrap the year end; 'moving'
 * ones use per-year dates (Islamic dates follow the moon and are confirmed close
 * to the day: correct them in the Studio if the announcement differs) or a rule
 * ('easter' is computed). Members abroad see the diaspora seasons only if their
 * time zone is outside Africa.
 *
 * Seasons are days and feasts the movement marks, never the weather or the school
 * calendar: a season's lines replace the ethos rotation for every day it lasts,
 * so a months-long season (harmattan, rains, exams) would bury Afrovanguard
 * under a handful of weather lines. Every seasonal line names the movement or
 * its ethos.
 *
 * Tone: provocative, aimed at the member reading it. Most lines open with a
 * pointed question or challenge to the reader ("Who did you blame this week?")
 * and end with the member's own "I" declaration answering it, in the voice of
 * the ethos ("We are radically selfless", "We wage war against corruption")
 * and the creed. Sharp, never insulting; never a deadline in a declaration. The creed and the anthem are quoted, never rewritten.
 */
return [

    /* ── Evergreen declarations, tagged to the ethos ─────────────────────── */
    'evergreen' => [
        ['c:dignity', 'Who did you look down on yesterday? Today I treat the cleaner and the commissioner with the same respect.'],
        ['c:dignity', 'You call yourself a leader, so how do you treat people who can do nothing for you? Today I honour every one of them.'],
        ['c:service', 'When did you last serve someone who could never pay you back? Today I do it, and I tell no one.'],
        ['c:service', 'A title with no service is a costume. Today I earn mine by carrying someone else’s load.'],
        ['c:service', 'Still waiting for government to fix your street? I stopped waiting. Today I fix one thing myself.'],
        ['c:service', 'You joined Afrovanguard. Have you served on a single project yet? Today I sign up for one.'],
        ['c:prosperity', 'How much longer will you only talk about your business idea? Today I make the first sale or build the first skill.'],
        ['c:prosperity', 'Getting rich alone is easy. Today I build with a ladder behind me for the next Vanguard.'],
        ['c:prosperity', 'Your parents survived so you could do more than survive. Today I do the work that makes my community prosper.'],
        ['c:integrity', 'Would you take the bribe if nobody would ever know? Today I refuse every shortcut, seen or unseen.'],
        ['c:integrity', 'You curse corrupt politicians, then cut corners yourself. Today my small choices are as clean as the ones I demand.'],
        ['c:integrity', 'Corruption ends with me. I will not take what is not mine, and I will not look away when others do.'],
        ['c:culture', 'When did you last speak your mother tongue with pride? Today I speak it out loud, wherever I am.'],
        ['c:culture', 'Do your children know your language, or only English? Today I teach one word to someone younger.'],
        ['c:culture', 'You are the heir of kingdoms. Stop acting like a spectator. Today I build like an heir.'],
        ['c:governance', 'How many complaints did you post online this month, and how many meetings did you attend? Today I attend, ask, vote or volunteer.'],
        ['c:governance', 'Broken systems wait for someone to fix them. Today I stop waiting for that someone and start.'],
        ['c:governance', 'Leaders work for you. When did you last ask one a hard question? Today I do it, politely and on the record.'],
        ['c:peace', 'Do you still judge people by their tribe? Today I stand beside someone from another tribe and build.'],
        ['c:peace', 'Can you disagree without insulting anyone? Today I argue with facts and listen to understand.'],
        ['c:knowledge', 'When did you last finish a book? Today I read, learn and question something I was told to accept.'],
        ['c:knowledge', 'The world is changing faster than your skills. Today I learn one thing that makes me harder to replace.'],
        ['c:earth', 'How much plastic did you throw away this week? Today I refuse one bag and clear one gutter.'],
        ['c:earth', 'This land fed your ancestors. What are you giving back? Today I plant something and pick up what others dropped.'],
        ['l:courage', 'What truth have you been too scared to say? Today I say it, kindly and clearly, even if my voice shakes.'],
        ['l:ethics', 'Your values are only real when they cost you something. Today, when it is hard, I choose right over easy.'],
        ['l:culture-iq', 'Do you only respect people who are like you? Today I meet another culture with curiosity, and make sure mine is respected too.'],
        ['l:responsibility', 'Is your room, your street or your group chat better because you were there? Today I make sure it is.'],
        ['l:influence', 'Someone younger is copying you right now. Would you be proud of what they learn? Today I give them something worth copying.'],
        ['l:stewardship', 'Where did your time and money go this week? Today I spend both like someone trusted with them.'],
        ['v:individuation', 'Whose life are you living, yours or the one people expect? Today I take one bold step toward my own purpose.'],
        ['v:individuation', 'The world has low expectations of African youth. Are you meeting them? Today I blow straight past them.'],
        ['v:faith', 'Your ancestors built kingdoms with less than you hold in your hand. What is your excuse? Today I build.'],
        ['v:faith', 'Your ancestors dreamt of you. Are you living up to that dream? Today I stop wasting it on excuses.'],
        ['v:diligence', 'How many things have you started and never finished? Today I finish one.'],
        ['v:diligence', 'Average is crowded. Today I do the small things so well that nobody can ignore them.'],
        ['v:diligence', 'Who owns your morning, you or your phone? Today I have a plan before nine and I work it.'],
        ['v:accountability', 'Who did you blame this week? No excuses, no “it’s the system”. Today I own my results.'],
        ['v:accountability', 'When you fall short, do you hide or own it? Today I say so first, fix it fast and come back stronger.'],
        ['v:responsibility', 'You keep waiting for someone to solve your community’s problems. You are that someone. Today I take one on.'],
        ['v:culture', 'Is your culture something you only wear to parties? Today I live it in how I speak, dress and honour my elders.'],
        ['v:communal', 'When did you last check on another Vanguard? Today I lift one Afrovanguard.'],
        ['v:communal', 'Someone in your circle is struggling and you have not noticed. Today I find them.'],
        ['v:communal', 'Your centre is only as strong as the people who show up. Today I show up for Egbeda, Ayobo and wherever we gather.'],
        ['v:communal', 'Are you a member or a Vanguard? Today I show up for my centre, my circle and my community.'],
        ['creed', 'You said “I am an African Model.” Would your street agree? Today I give them proof.'],
        ['creed', 'You called yourself a force for good. Who felt that force yesterday? Today I make it hard to miss.'],
        ['creed', 'The creed says I take responsibility for the complacent in my space. Am I one of them? Today I wake up, then wake someone else.'],
        ['creed', 'Do you defend Africa’s culture through your Land, Language and Lifestyle, or only say you do? Today I do all three.'],
        ['creed', 'When did you last bring a new idea to your community? Today I write one down and share it.'],
        ['creed', 'The creed says I put my environment in order. Look at your room. Today I start there.'],
        ['creed', 'Afrovanguard raises ethical, competent leaders. Is that you yet? Today I act like one.'],
        ['joy', 'Africa is rising. Are you rising with her, or watching? Today I walk like I am part of it.'],
        ['joy', 'You have come further than you think, and you are capable of far more than you are doing. Today I go after more.'],
    ],

    /* ── Seasons: tailored declarations for the calendar ─────────────────────
       priority: higher wins when windows overlap (a feast beats a weather season).
       audience: 'all' | 'diaspora' (time zone outside Africa) */
    'seasons' => [
        'new_year' => ['label' => 'New Year', 'md' => ['01-01', '01-07'], 'priority' => 80, 'audience' => 'all', 'lines' => [
            'New year, same excuses? Not this time. This year I build, serve and lead as a Vanguard.',
            'How many of last year’s resolutions did you keep? This year, as a Vanguard, I deliver.',
            'This year I keep my word, finish what I start and lift one Afrovanguard every week.',
        ]],
        'bhm_us' => ['label' => 'Black History Month', 'md' => ['02-01', '02-29'], 'priority' => 30, 'audience' => 'diaspora', 'lines' => [
            'If you do not tell Africa’s story, someone will tell it wrong. This month I tell it myself, as a Vanguard.',
            'Our ancestors fought for your dignity. Are you living it? This month I live the Afrovanguard ethos fully.',
        ]],
        'bhm_uk' => ['label' => 'Black History Month', 'md' => ['10-01', '10-31'], 'priority' => 30, 'audience' => 'diaspora', 'lines' => [
            'Do your neighbours know anything true about Africa? This month they learn it from a Vanguard who lives it.',
            'How much of our history can you actually teach? As a Vanguard abroad, I learn one more chapter and teach it today.',
        ]],
        'ramadan' => ['label' => 'Ramadan', 'moving' => 'ramadan', 'priority' => 50, 'audience' => 'all', 'lines' => [
            'Discipline is easy to admire and hard to practise. This season I practise it beside my neighbours, as a Vanguard.',
            'As a Vanguard, I treat my neighbours who are fasting with kindness and respect.',
            'Who are you sharing with this season? As a Vanguard, I give with an open hand.',
        ]],
        'eid_fitr' => ['label' => 'Eid al-Fitr', 'moving' => 'eid_fitr', 'priority' => 90, 'audience' => 'all', 'lines' => [
            'Eid Mubarak to my brothers and sisters. I celebrate with joy and, as a Vanguard, share with those in need.',
        ]],
        'eid_adha' => ['label' => 'Eid al-Adha', 'moving' => 'eid_adha', 'priority' => 90, 'audience' => 'all', 'lines' => [
            'Eid Mubarak. I celebrate with my neighbours and my centre, and give with an open hand.',
        ]],
        'easter' => ['label' => 'Easter', 'moving' => 'easter', 'priority' => 90, 'audience' => 'all', 'lines' => [
            'A fresh start is always possible. What will you start again today? I rise again as a model of our values.',
            'I celebrate with my family and bring hope to my centre and my community.',
        ]],
        'workers_day' => ['label' => 'Workers’ Day', 'md' => ['05-01', '05-01'], 'priority' => 90, 'audience' => 'all', 'lines' => [
            'Africa was built by hard hands. Do you honour the people who serve you? As a Vanguard, I stand up for their fair pay.',
        ]],
        'africa_day' => ['label' => 'Africa Day', 'md' => ['05-25', '05-25'], 'priority' => 95, 'audience' => 'all', 'lines' => [
            'Happy Africa Day. The world keeps underestimating this continent. Are you helping it? As a Vanguard, I prove it wrong.',
        ]],
        'childrens_day' => ['label' => 'Children’s Day', 'md' => ['05-27', '05-27'], 'priority' => 90, 'audience' => 'all', 'lines' => [
            'Which child have you mentored this year? Today, as a Vanguard, I tell a young person they can lead this nation.',
        ]],
        'democracy_day' => ['label' => 'Democracy Day', 'md' => ['06-12', '06-12'], 'priority' => 95, 'audience' => 'all', 'lines' => [
            'Democracy dies when good people stay home. Did you vote last time? As a Vanguard, I show up and hold leaders to account.',
        ]],
        'youth_day' => ['label' => 'International Youth Day', 'md' => ['08-12', '08-12'], 'priority' => 95, 'audience' => 'all', 'lines' => [
            'They call you a leader of tomorrow to keep you waiting. Are you waiting? As a Vanguard, I am leading today.',
        ]],
        'back_to_school' => ['label' => 'Back to school', 'md' => ['09-07', '09-21'], 'priority' => 25, 'audience' => 'all', 'lines' => [
            'A new term starts. Will this one end like the last? I set my goals and keep them, because Vanguards finish.',
            'Which classmate has everyone given up on? I help them. That is the Afrovanguard way.',
        ]],
        'independence' => ['label' => 'Independence Day', 'md' => ['10-01', '10-01'], 'priority' => 95, 'audience' => 'all', 'lines' => [
            'Happy Independence Day. Waving a flag is easy. What have you built for Nigeria? As a Vanguard, I build her.',
        ]],
        'christmas' => ['label' => 'Christmas', 'md' => ['12-20', '12-26'], 'priority' => 60, 'audience' => 'all', 'lines' => [
            'Who in your street is spending Christmas alone? This year I make room at the table for them, as a Vanguard should.',
            'I share the joy of this season with my family, my centre and my neighbours.',
        ]],
        'year_end' => ['label' => 'Year-end reflection', 'md' => ['12-27', '12-31'], 'priority' => 70, 'audience' => 'all', 'lines' => [
            'What did you actually build this year? I count my wins, own my losses and bring both to my circle.',
            'Afrovanguard built a lot this year. How much of it was you? Next year I build more.',
        ]],
    ],

    /* Moving dates, first day of the window (Y-m-d) and its length in days.
       Islamic dates are expected dates; confirm each year when the moon is sighted. */
    'moving' => [
        'ramadan' => [2026 => ['2026-02-18', 30], 2027 => ['2027-02-08', 30], 2028 => ['2028-01-28', 30], 2029 => ['2029-01-16', 30], 2030 => ['2030-01-06', 30]],
        'eid_fitr' => [2026 => ['2026-03-20', 2], 2027 => ['2027-03-10', 2], 2028 => ['2028-02-27', 2], 2029 => ['2029-02-15', 2], 2030 => ['2030-02-05', 2]],
        'eid_adha' => [2026 => ['2026-05-27', 2], 2027 => ['2027-05-17', 2], 2028 => ['2028-05-05', 2], 2029 => ['2029-04-24', 2], 2030 => ['2030-04-13', 2]],
    ],

    /* ── Welcome series: days 0, 1, 3, 7, 10, 14 ────────────────────────── */
    'onboarding' => [
        [0, 'Welcome home, {first}', 'You are now part of a movement raising ethical, competent, culturally grounded leaders. Everything you need is in your portal. Start on Today.', '/portal/', 'Open Today'],
        [1, 'A declaration every morning', 'Each morning there is a new affirmation on Today. If you would like it sent to you, choose a time, and it will reach you wherever you are.', '/portal/#membership', 'Choose a time'],
        [3, 'How involved do you want to be?', 'Stay connected, grow yourself, serve on a project or lead others. Every one counts, and you can change your mind at any time.', '/portal/#volunteer', 'See the options'],
        [7, 'One useful thing this week', 'Pick one small thing to do this week: an open assignment, a project that needs hands, a session to attend. Finish it before you take on more.', '/portal/#volunteer', 'Find something to do'],
        [10, 'You are not alone here', 'Your centre lead and the team are in the directory. If you are stuck, waiting on someone or unsure what to do next, ask us. We are glad to help.', '/portal/directory.php', 'Open the directory'],
        [14, 'Two weeks in. What next?', 'Thank you for being here, {first}. Choose your next step: a goal, a project, an accountability partner, or simply staying connected.', '/portal/', 'Choose your next step'],
    ],

    /* ── Coming back after a quiet spell (the "quiet" level) ───────────── */
    'welcome_back' => [
        ['We miss you, {first}', 'You do not need to catch up on anything. Today’s affirmation is waiting for you, and so are your people.'],
        ['Your seat is still here', 'Life gets full, and that is fine. When you are ready, pick one thing that fits the time you have.'],
    ],

    /* ── Openers for the digest's note, as a starting point the team edits ── */
    'digest_openers' => [
        'Good morning, Vanguards. Here is what is on this week, and where you can help.',
        'A new week has started. Here is what you need to know, and where you can serve.',
        'Thank you for everything you did last week. Here is what is ahead.',
    ],

    /* ── Birthdays (the member chose to be greeted) ─────────────────────── */
    'birthday' => [
        'Happy birthday, {first}. The whole Afrovanguard family is celebrating you today, and we are glad you are one of us.',
        'Happy birthday, {first}. We are proud to walk with you, and we wish you a year of good health and good work.',
    ],
];
