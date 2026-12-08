<?php
/**
 * lib/engage_messages.php — the words of Afrovanguard's member messages.
 *
 * Every declaration is first person, warm, and tied to the ethos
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
 * Tone: joyful, proud, concrete. Never shame, never guilt, never a deadline in a
 * declaration. The creed and the anthem are quoted, never rewritten.
 */
return [

    /* ── Evergreen declarations, tagged to the ethos ─────────────────────── */
    'evergreen' => [
        ['c:dignity', 'I see the worth in every person I meet today, and I treat them that way.'],
        ['c:dignity', 'My life is bound to the lives around me. When my community rises, I rise with it.'],
        ['c:dignity', 'I speak to people the way I want my children to be spoken to: with honour.'],
        ['c:service', 'I lead by serving. Today someone’s load will be lighter because I showed up.'],
        ['c:service', 'I give my skills freely and spend my time wisely. Today I use both to help someone.'],
        ['c:service', 'I do not wait to be asked. I see the need, and I meet it.'],
        ['c:prosperity', 'I build wealth that lifts other people, and I measure my success by the people it lifts.'],
        ['c:prosperity', 'Today I finish one useful task for my community.'],
        ['c:prosperity', 'My prosperity comes from discipline and skill, built up a little every day.'],
        ['c:integrity', 'My word is my bond. What I promise today, I deliver.'],
        ['c:integrity', 'I choose what is right over what is easy, even when nobody is watching.'],
        ['c:integrity', 'Corruption ends with me. I will not take what is not mine, and I will not look away.'],
        ['c:culture', 'I carry my heritage with pride. I speak my language and keep our ways alive at home.'],
        ['c:culture', 'I learn one thing about my roots today, and I share it with someone younger.'],
        ['c:culture', 'Africa is not behind. My generation will show the world what we can build.'],
        ['c:governance', 'When a system is broken, I help build a better one.'],
        ['c:governance', 'I take part as a citizen: I vote, and I speak up when something is wrong.'],
        ['c:peace', 'Where there is tension, I bring calm and get people talking.'],
        ['c:peace', 'I disagree with respect, and I listen to understand before I answer.'],
        ['c:knowledge', 'I am a lifelong learner. Today I will learn something that makes me more useful.'],
        ['c:knowledge', 'I stay curious. I ask questions, and I teach what I learn.'],
        ['c:earth', 'I look after the earth: I waste less and I plant more.'],
        ['c:earth', 'I take care of the land that feeds me, so it can feed the children who come after me.'],
        ['l:courage', 'I have the courage to say what is true, kindly and clearly, even when my voice shakes.'],
        ['l:ethics', 'Today my values guide my decisions, even under pressure.'],
        ['l:culture-iq', 'I meet people from every background with respect, and I learn from their world.'],
        ['l:responsibility', 'I leave every room better than I found it.'],
        ['l:influence', 'I inspire by example. Someone is watching how I live, and I will make it worth copying.'],
        ['l:stewardship', 'I take good care of what I am trusted with: my time, my money and the people who rely on me.'],
        ['v:individuation', 'I know who I am and why I am here. Today I take one step toward my purpose.'],
        ['v:individuation', 'I am becoming the best version of myself, in my own way.'],
        ['v:faith', 'I stand on the shoulders of those who came before me, and I build boldly on their foundation.'],
        ['v:faith', 'My ancestors dreamt of me. I live today as the answer to their hopes.'],
        ['v:diligence', 'I do the small things well today, because that is how the big things get done.'],
        ['v:diligence', 'I finish what I start. Today I close one open loop.'],
        ['v:diligence', 'I am disciplined with my time, and I start each morning with a plan.'],
        ['v:accountability', 'I own my actions and their results, without excuses.'],
        ['v:accountability', 'When I fall short, I say so, I make it right and I do better.'],
        ['v:responsibility', 'I solve problems. Today I take on one in my community.'],
        ['v:culture', 'I celebrate my culture and honour the cultures of others.'],
        ['v:communal', 'We rise together. I will encourage one person in Afrovanguard today.'],
        ['v:communal', 'I am my brother’s keeper and my sister’s keeper. Nobody in my circle walks alone.'],
        ['v:communal', 'My centre is my family. I bring my best to Egbeda, to Ayobo, and wherever we gather.'],
        ['creed', 'I am an African Model. I am a selfless one. Today I live like it.'],
        ['creed', 'I am a force for good and a model of our values, at home, at work and online.'],
        ['creed', 'I help people achieve their goals daily. Today, I ask someone what they are working on.'],
        ['creed', 'I put my environment in order. Today I clear my space and plan my day.'],
        ['joy', 'I choose joy today, and I share it with the people I meet.'],
        ['joy', 'I am grateful for this day, for my people and for the work in front of me.'],
        ['joy', 'I am proud of how far I have come, and excited for where I am going.'],
    ],

    /* ── Seasons: tailored declarations for the calendar ─────────────────────
       priority: higher wins when windows overlap (a feast beats a weather season).
       audience: 'all' | 'diaspora' (time zone outside Africa) */
    'seasons' => [
        'new_year' => ['label' => 'New Year', 'md' => ['01-01', '01-07'], 'priority' => 80, 'audience' => 'all', 'lines' => [
            'It is a new year, and I will fill it with work I am proud of.',
            'This year I will finish what I start, keep my word and lift someone every week.',
            'I enter this year grateful for last year’s lessons and bold about this year’s work.',
        ]],
        'harmattan' => ['label' => 'Harmattan', 'md' => ['11-20', '02-15'], 'priority' => 10, 'audience' => 'all', 'lines' => [
            'The harmattan is dry, but my spirit is not. I stay kind and keep working.',
            'Even in the dusty season I keep my eyes on my people and my work.',
            'This harmattan I drink water, rest well and check on the people around me.',
        ]],
        'bhm_us' => ['label' => 'Black History Month', 'md' => ['02-01', '02-29'], 'priority' => 30, 'audience' => 'diaspora', 'lines' => [
            'Wherever I live, I carry Africa with me. This month I tell our story with pride.',
            'I honour those who fought for my dignity by living it fully today.',
        ]],
        'bhm_uk' => ['label' => 'Black History Month', 'md' => ['10-01', '10-31'], 'priority' => 30, 'audience' => 'diaspora', 'lines' => [
            'I am a bridge between home and here. This month I share our heritage with my neighbours.',
            'This month I learn one more chapter of our history and teach it with confidence.',
        ]],
        'ramadan' => ['label' => 'Ramadan', 'moving' => 'ramadan', 'priority' => 50, 'audience' => 'all', 'lines' => [
            'In this season of discipline and giving, I practise patience and share what I have.',
            'I treat my neighbours who are fasting with kindness and respect.',
            'This season I practise self-control, and I give generously.',
        ]],
        'eid_fitr' => ['label' => 'Eid al-Fitr', 'moving' => 'eid_fitr', 'priority' => 90, 'audience' => 'all', 'lines' => [
            'Eid Mubarak to my brothers and sisters. I celebrate with joy and share with those in need.',
        ]],
        'eid_adha' => ['label' => 'Eid al-Adha', 'moving' => 'eid_adha', 'priority' => 90, 'audience' => 'all', 'lines' => [
            'Eid Mubarak. I celebrate with my neighbours and give with an open hand.',
        ]],
        'easter' => ['label' => 'Easter', 'moving' => 'easter', 'priority' => 90, 'audience' => 'all', 'lines' => [
            'This holiday reminds me that a fresh start is always possible. I begin again today.',
            'I celebrate the holiday with my family and bring hope to the people around me.',
        ]],
        'workers_day' => ['label' => 'Workers’ Day', 'md' => ['05-01', '05-01'], 'priority' => 90, 'audience' => 'all', 'lines' => [
            'I honour every worker who builds our nation, and I do my own work well.',
        ]],
        'africa_day' => ['label' => 'Africa Day', 'md' => ['05-25', '05-25'], 'priority' => 95, 'audience' => 'all', 'lines' => [
            'Happy Africa Day. I am proud of this continent, and I am working to make it prouder of me.',
        ]],
        'childrens_day' => ['label' => 'Children’s Day', 'md' => ['05-27', '05-27'], 'priority' => 90, 'audience' => 'all', 'lines' => [
            'Every child deserves a mentor. Today I will encourage a young person to dream big.',
        ]],
        'exams' => ['label' => 'Exam season', 'md' => ['04-20', '06-20'], 'priority' => 20, 'audience' => 'all', 'lines' => [
            'I prepare with discipline and sit my exams with calm confidence. I have done the work.',
            'This exam season I give the students around me quiet to study and a listening ear.',
            'I study today for the leader I will be tomorrow.',
        ]],
        'democracy_day' => ['label' => 'Democracy Day', 'md' => ['06-12', '06-12'], 'priority' => 95, 'audience' => 'all', 'lines' => [
            'Democracy takes work. I play my part as an informed, honest citizen.',
        ]],
        'rainy_season' => ['label' => 'Rainy season', 'md' => ['06-21', '09-30'], 'priority' => 10, 'audience' => 'all', 'lines' => [
            'The rains bring growth, and I plant good habits to grow with them.',
            'Rain or shine, I show up for my people.',
            'When the rains are heavy, I check that my neighbours are safe and dry.',
        ]],
        'youth_day' => ['label' => 'International Youth Day', 'md' => ['08-12', '08-12'], 'priority' => 95, 'audience' => 'all', 'lines' => [
            'People call us the leaders of tomorrow. I am leading today.',
        ]],
        'back_to_school' => ['label' => 'Back to school', 'md' => ['09-07', '09-21'], 'priority' => 25, 'audience' => 'all', 'lines' => [
            'A new term starts. I set my goals and I keep them.',
            'I learn with purpose this term, and I help a classmate who is struggling.',
        ]],
        'independence' => ['label' => 'Independence Day', 'md' => ['10-01', '10-01'], 'priority' => 95, 'audience' => 'all', 'lines' => [
            'Happy Independence Day. I love Nigeria, and I show it by building her.',
        ]],
        'christmas' => ['label' => 'Christmas', 'md' => ['12-20', '12-26'], 'priority' => 60, 'audience' => 'all', 'lines' => [
            'This Christmas I give generously and make room at the table for someone.',
            'I share the joy of this season with my family and my neighbours.',
        ]],
        'year_end' => ['label' => 'Year-end reflection', 'md' => ['12-27', '12-31'], 'priority' => 70, 'audience' => 'all', 'lines' => [
            'I am grateful for this year, and I am ready for the next one.',
            'I celebrate my wins this year and learn from my losses.',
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
