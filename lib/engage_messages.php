<?php
/**
 * lib/engage_messages.php — the words of Afrovanguard's member messages.
 *
 * Every declaration is first person and tied to the ethos (lib/ethos_content.php):
 * one of the nine commitments ("c:…"), the six leadership qualities ("l:…"),
 * the seven values ("v:…"), or the creed's spirit ("creed"). Each is short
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
 * Tone: the standard of the Afrovanguard Creed. Short, bold first-person
 * declarations of who the member is and what they take on, written to lift and
 * motivate: identity, leadership, Africa, responsibility for others. Written
 * fresh: never a copy or a padded quote of a creed or anthem line, never a
 * question, a chore, a scolding or a deadline. The creed and the anthem are quoted, never rewritten.
 */
return [

    /* ── Evergreen declarations, tagged to the ethos ─────────────────────── */
    'evergreen' => [
        ['c:dignity', 'I see the worth in every human being, and I defend it wherever it is denied.'],
        ['c:dignity', 'I honour people. I lift the lowly, I correct the proud and I bow to no injustice.'],
        ['c:service', 'I am radically selfless. My skills, my time and my network belong to the work of my people.'],
        ['c:service', 'I lead by serving. Status follows service, and I am always first to serve.'],
        ['c:prosperity', 'I build prosperity that outlives me. When I rise, my community rises with me.'],
        ['c:prosperity', 'I create opportunity where none exists, and I open doors for those coming behind me.'],
        ['c:integrity', 'I wage war against corruption. I do not give it, I do not take it and I do not keep quiet about it.'],
        ['c:integrity', 'My word is my bond. I cannot be bought, bent or bullied.'],
        ['c:culture', 'I am a custodian of a great heritage. I speak it, I wear it, I live it and I pass it on.'],
        ['c:culture', 'I carry Africa with dignity. Wherever I stand, I correct the story the world tells about us.'],
        ['c:governance', 'I build just systems. Where institutions fail, I lead the work of rebuilding them.'],
        ['c:governance', 'I hold power to account, and I speak for those who are not heard.'],
        ['c:peace', 'I am a bridge between peoples. Tribe and tongue will never divide what I am building.'],
        ['c:peace', 'I am an ambassador of excellence. Where there is conflict, I bring justice, dialogue and calm.'],
        ['c:knowledge', 'I renew my mind every day. I learn, I innovate and I lead Africa into the future.'],
        ['c:knowledge', 'I am a solution-maker. Every problem in my community is an idea waiting for me.'],
        ['c:earth', 'I am a steward of the earth. I guard this land for the generations coming after me.'],
        ['l:courage', 'I stand for truth when it costs me, and I stand alone when I must.'],
        ['l:ethics', 'My principles guide every decision I make, under pressure and in private.'],
        ['l:culture-iq', 'I respect every culture, and I command respect for mine.'],
        ['l:responsibility', 'I take ownership of my space. Whatever is wrong around me, I set right.'],
        ['l:influence', 'I am a transformational influence. The people around me grow bolder, better and more disciplined.'],
        ['l:stewardship', 'I am trusted with people, resources and opportunities, and I multiply all three.'],
        ['v:individuation', 'I know who I am and why I am here. I live my purpose without apology.'],
        ['v:individuation', 'I am becoming the fullest version of myself, and I refuse to shrink to fit anyone’s expectations.'],
        ['v:faith', 'I stand on the shoulders of my ancestors, and I build higher than they could reach.'],
        ['v:faith', 'I believe in my roots and in what is possible. Nothing can limit a people who know where they come from.'],
        ['v:diligence', 'I am disciplined. I keep my standards high when no one is watching.'],
        ['v:diligence', 'Excellence is my habit. Whatever my hands find to do, I do to the highest standard.'],
        ['v:accountability', 'I own my actions, my decisions and my results. I make no excuses.'],
        ['v:responsibility', 'I solve problems. I need no permission to make my community better.'],
        ['v:culture', 'I celebrate my culture and I honour the cultures of others.'],
        ['v:communal', 'I rise with my people. No Vanguard is left behind while I stand.'],
        ['v:communal', 'I am my brother’s keeper and my sister’s keeper. My strength is shared.'],
        ['v:communal', 'I build synergy. What we achieve together is greater than anything I could do alone.'],
        ['creed', 'I am a leader in my home, my centre and my nation.'],
        ['creed', 'I raise leaders. Everyone I mentor goes further than I did.'],
        ['creed', 'I set the standard in every room I enter.'],
        ['creed', 'I refuse to let the people around me settle for less. I call them higher, and I show them how.'],
        ['creed', 'I am a force for change in my generation.'],
        ['creed', 'I am Afrovanguard: ethical, competent, culturally grounded and ready to lead.'],
        ['joy', 'I am proud to be African, and I make Africa proud of me.'],
        ['joy', 'I am the generation Africa has been waiting for.'],
    ],

    /* ── Seasons: tailored declarations for the calendar ─────────────────────
       priority: higher wins when windows overlap (a feast beats a weather season).
       audience: 'all' | 'diaspora' (time zone outside Africa) */
    'seasons' => [
        'new_year' => ['label' => 'New Year', 'md' => ['01-01', '01-07'], 'priority' => 80, 'audience' => 'all', 'lines' => [
            'I am a Vanguard. This year I lead higher, serve wider and build greater than ever before.',
            'I enter this year as a Vanguard with purpose, discipline and a vision bigger than myself.',
            'This is my year of excellence. As a Vanguard, I set the standard and I keep it.',
        ]],
        'bhm_us' => ['label' => 'Black History Month', 'md' => ['02-01', '02-29'], 'priority' => 30, 'audience' => 'diaspora', 'lines' => [
            'Wherever I live, I am a Vanguard. I carry Africa’s dignity and I tell her story with power.',
            'I am heir to those who fought for our dignity. As a Vanguard, I honour them by living it fully.',
        ]],
        'bhm_uk' => ['label' => 'Black History Month', 'md' => ['10-01', '10-31'], 'priority' => 30, 'audience' => 'diaspora', 'lines' => [
            'I am a Vanguard abroad, a bridge between home and here. I share our heritage with pride.',
            'I am a guardian of our history. As a Vanguard, I tell Africa’s story with power and truth.',
        ]],
        'ramadan' => ['label' => 'Ramadan', 'moving' => 'ramadan', 'priority' => 50, 'audience' => 'all', 'lines' => [
            'I am a Vanguard of discipline and generosity. In this season, I master myself and give freely.',
            'As a Vanguard, I honour my neighbours who are fasting with kindness and respect.',
            'Self-mastery is the mark of a leader. As a Vanguard, I grow in discipline and generosity this season.',
        ]],
        'eid_fitr' => ['label' => 'Eid al-Fitr', 'moving' => 'eid_fitr', 'priority' => 90, 'audience' => 'all', 'lines' => [
            'Eid Mubarak to my brothers and sisters. As a Vanguard, I celebrate with joy and share with all.',
        ]],
        'eid_adha' => ['label' => 'Eid al-Adha', 'moving' => 'eid_adha', 'priority' => 90, 'audience' => 'all', 'lines' => [
            'Eid Mubarak. As a Vanguard, I celebrate with my neighbours and my centre, and give with an open hand.',
        ]],
        'easter' => ['label' => 'Easter', 'moving' => 'easter', 'priority' => 90, 'audience' => 'all', 'lines' => [
            'This is a season of new beginnings. I rise renewed, a model of our values.',
            'I celebrate with my family and bring hope to my centre and my community.',
        ]],
        'workers_day' => ['label' => 'Workers’ Day', 'md' => ['05-01', '05-01'], 'priority' => 90, 'audience' => 'all', 'lines' => [
            'Africa is built by mighty hands. As a Vanguard, I honour every worker and I work with excellence.',
        ]],
        'africa_day' => ['label' => 'Africa Day', 'md' => ['05-25', '05-25'], 'priority' => 95, 'audience' => 'all', 'lines' => [
            'Happy Africa Day. I am a Vanguard of this continent, and I will see her take her rightful place.',
        ]],
        'childrens_day' => ['label' => 'Children’s Day', 'md' => ['05-27', '05-27'], 'priority' => 90, 'audience' => 'all', 'lines' => [
            'Every child is a future leader. As a Vanguard, I raise the next generation to go further than mine.',
        ]],
        'democracy_day' => ['label' => 'Democracy Day', 'md' => ['06-12', '06-12'], 'priority' => 95, 'audience' => 'all', 'lines' => [
            'I build just and responsible systems. As a Vanguard, I stand for democracy, justice and accountable power.',
        ]],
        'youth_day' => ['label' => 'International Youth Day', 'md' => ['08-12', '08-12'], 'priority' => 95, 'audience' => 'all', 'lines' => [
            'I am the generation Africa has been waiting for. As a Vanguard, I lead now.',
        ]],
        'back_to_school' => ['label' => 'Back to school', 'md' => ['09-07', '09-21'], 'priority' => 25, 'audience' => 'all', 'lines' => [
            'I renew through knowledge. This term, as a Vanguard, I pursue excellence without limit.',
            'I learn to lead. As a Vanguard, I lift my classmates as I climb.',
        ]],
        'independence' => ['label' => 'Independence Day', 'md' => ['10-01', '10-01'], 'priority' => 95, 'audience' => 'all', 'lines' => [
            'Happy Independence Day. As a Vanguard, I love Nigeria and I am building her greatness.',
        ]],
        'christmas' => ['label' => 'Christmas', 'md' => ['12-20', '12-26'], 'priority' => 60, 'audience' => 'all', 'lines' => [
            'In this season of giving, I open my table and my heart, as a Vanguard should.',
            'I share the joy of this season with my family, my centre and my neighbours.',
        ]],
        'year_end' => ['label' => 'Year-end reflection', 'md' => ['12-27', '12-31'], 'priority' => 70, 'audience' => 'all', 'lines' => [
            'I am a force for good. I give thanks for all Afrovanguard built this year, and I am ready to build more.',
            'I celebrate my victories, carry their lessons forward and enter a greater year with my circle beside me.',
        ]],
    ],

    /* Moving dates, first day of the window (Y-m-d) and its length in days.
       Islamic dates are expected dates; confirm each year when the moon is sighted. */
    'moving' => [
        'ramadan' => [2026 => ['2026-02-18', 30], 2027 => ['2027-02-08', 30], 2028 => ['2028-01-28', 30], 2029 => ['2029-01-16', 30], 2030 => ['2030-01-06', 30]],
        'eid_fitr' => [2026 => ['2026-03-20', 2], 2027 => ['2027-03-10', 2], 2028 => ['2028-02-27', 2], 2029 => ['2029-02-15', 2], 2030 => ['2030-02-05', 2]],
        'eid_adha' => [2026 => ['2026-05-27', 2], 2027 => ['2027-05-17', 2], 2028 => ['2028-05-05', 2], 2029 => ['2029-04-24', 2], 2030 => ['2030-04-13', 2]],
    ],

    /* ── Mottos: the line under the greeting on Today (portal/views/today.php),
       one a day in turn (EngageLibrary::motto). Second person, short, and
       in the creed's spirit: it calls the member up. ──────────────────── */
    'mottos' => [
        'Your life is becoming the evidence of your leadership.',
        'Lead where you stand. Africa rises one leader at a time.',
        'Your discipline today is the freedom of your people tomorrow.',
        'Great nations are built by people who keep their word.',
        'You carry the hopes of those who came before you. Carry them high.',
        'The standard you keep is the standard your community will rise to.',
        'Every promise you keep builds the Africa you believe in.',
        'Your character is your loudest message.',
        'Serve boldly. Leaders are remembered for the lives they lift.',
        'Build something that will outlive you.',
        'Your excellence is your contribution to Africa’s story.',
        'You are the proof that integrity still wins.',
        'Small acts, done every day, build great nations.',
        'Your culture is your crown. Wear it with pride.',
        'Where you stand, the standard rises.',
        'Lead with courage. History remembers the brave.',
        'Your work today writes the history your children will read.',
        'The future of Africa has your name on it.',
        'Be the leader you have been waiting for.',
        'Integrity is your inheritance and your legacy.',
        'One incorruptible leader changes a room. One million change a continent.',
        'What you build in private, you will be trusted with in public.',
        'Rise, and lift others as you rise.',
        'Your consistency is your credibility.',
        'Knowledge is your power. Keep sharpening it.',
        'You were born for more than survival. You were born to build.',
        'Take your place. Africa is calling for her leaders.',
        'Your community is stronger because you showed up.',
        'Excellence is who you are becoming.',
        'Lead yourself well, and others will follow.',
        'Your legacy is being written today.',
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
