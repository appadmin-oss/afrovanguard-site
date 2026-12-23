<?php
/**
 * lib/alignment_versions.php — the library's focus versions of the Daily Alignment (ADR 0109).
 *
 * One version for each of the eight focus areas (Aspirations::CATEGORIES) on each day of the
 * week (Alignment::WEEK, 1 = Monday), so a member with a focus always gets words for it, even
 * when nobody has written or approved a version of that day's affirmation. Reviewed with the
 * code, as lib/engage_messages.php is: these count as approved. A version a person wrote and
 * a second person approved for the day still wins (Alignment::variantFor).
 *
 * Each: [statement, reflection question, one action for today]. First person, plain words,
 * no religious words, no dashes, nothing about any one person, no promises.
 */
declare(strict_types=1);

return [
    'education' => [
        1 => ['I study with a purpose. Every lesson I finish brings the future I am building closer.', 'What do you want your learning to make possible by December?', 'Write down the one course, exam or skill that matters most to you this year.'],
        2 => ['I keep my study time like an appointment. Small sessions, kept every day, carry me far.', 'Which hour of your day is best for learning, and is it protected?', 'Study for thirty minutes before you open any messages.'],
        3 => ['I own my progress. When something is hard, I say so early and I ask for help.', 'Is there a topic you have been avoiding because it is hard?', 'Ask a teacher, mentor or classmate one question you have been holding back.'],
        4 => ['What I learn, I share. Teaching others makes my own knowledge stronger.', 'Who around you is learning something you already understand?', 'Explain one idea you know well to someone who is still learning it.'],
        5 => ['I learn better with others. I am glad for the people who study beside me.', 'Who has helped you understand something this year?', 'Thank a teacher or study partner by name for what they taught you.'],
        6 => ['My learning is not only for me. I use what I know to help my community.', 'Where could your knowledge make a difference this week?', 'Offer an hour of tutoring or help with homework to someone younger.'],
        7 => ['I look back on what I learned this week with pride, and I plan the next step calmly.', 'What did you learn this week that you did not know before?', 'Write three things you learned this week, then rest your mind.'],
    ],
    'career' => [
        1 => ['I know the work I want to do, and I take steps towards it every week.', 'Where do you want your career to be a year from now?', 'Write the role you are working towards and one step that leads there.'],
        2 => ['I do my work well even when nobody is watching. My habits are my reputation.', 'Which work habit would make the biggest difference if you kept it daily?', 'Finish your most important work task before anything else today.'],
        3 => ['I keep my word at work. When I commit to a deadline, I meet it or I speak up early.', 'Is anything you promised at work at risk of slipping?', 'Give one honest update on a piece of work that someone is waiting for.'],
        4 => ['I lead from where I stand. My example at work shows others what good looks like.', 'Who at work or in your field could use your encouragement?', 'Share one useful tip or contact with a colleague or someone starting out.'],
        5 => ['I respect the people I work with, and I notice the effort that goes into their results.', 'Whose work this week deserves a word of thanks?', 'Tell a colleague specifically what they did well.'],
        6 => ['My skills are worth sharing. I give some of my time to help others find their way.', 'Who could benefit from what you know about your work?', 'Offer to review a CV or answer career questions for one person.'],
        7 => ['I rest so I can return to my work with fresh energy and clear thinking.', 'What went well in your work this week, and what will you change?', 'Write your reflection on the week at work, then switch off for the day.'],
    ],
    'enterprise' => [
        1 => ['I am building something of value. I know who it serves and why it matters.', 'What problem does your business solve, and for whom?', 'Write one sentence that describes your business and the customer it serves.'],
        2 => ['I run my business with discipline. I track my money, my time and my promises.', 'Which number in your business do you need to watch more closely?', 'Record every sale and expense from this week before the day ends.'],
        3 => ['I am honest with my customers and partners. Trust is the capital I protect most.', 'Is there a customer or supplier you owe an update?', 'Call or message one customer to follow up on an order or a promise.'],
        4 => ['I lead my business with integrity and I help others in business grow too.', 'Who in your network is starting out and could use your advice?', 'Share one lesson from your business with another young entrepreneur.'],
        5 => ['My customers and my community are why my business exists. I treat them with care.', 'Which customer has supported you most, and do they know you are grateful?', 'Thank a loyal customer or supporter by name.'],
        6 => ['My business serves my community. I look for ways to give back from what I build.', 'How could your business help someone in need this month?', 'Plan one way your business can support a community project.'],
        7 => ['I step back to see my business clearly, and I make my next plans with a calm mind.', 'What worked in your business this week, and what did not?', 'Write down one change you will make next week, then take time to rest.'],
    ],
    'technology' => [
        1 => ['I am building digital skills that open doors for me and for my community.', 'What do you want to be able to build or do with technology by December?', 'Choose one digital skill to focus on this month and write it down.'],
        2 => ['I practise a little every day. Steady practice turns new skills into strong ones.', 'How much time did you spend practising your skill this week?', 'Spend thirty focused minutes on a tutorial or project today.'],
        3 => ['I finish what I start. A small project completed teaches me more than many begun.', 'Which project have you left half done?', 'Pick one unfinished project and complete the next small part of it.'],
        4 => ['I share what I know about technology so that others can learn faster than I did.', 'Who around you is curious about the skills you have?', 'Show someone a tool or shortcut that saves you time.'],
        5 => ['I learn from a community, and I make that community kind and welcoming.', 'Who has helped you solve a problem this year?', 'Thank someone who helped you learn, or answer a beginner’s question patiently.'],
        6 => ['I use my digital skills to solve real problems for real people around me.', 'What everyday problem in your community could technology help with?', 'Help one person set up, fix or learn something on their phone or computer.'],
        7 => ['I take time away from screens to rest, think and come back with new ideas.', 'What did you build or learn this week that you are proud of?', 'Write a short note on your progress, then spend an hour offline.'],
    ],
    'leadership' => [
        1 => ['I lead with a clear purpose. I know what I stand for and where I am going.', 'What kind of leader do you want to be known as?', 'Write the three values you want to guide how you lead.'],
        2 => ['I lead by example. The standards I keep for myself are the ones I ask of others.', 'Which habit of yours do others copy, for good or for ill?', 'Be the first to arrive and the best prepared at your next meeting.'],
        3 => ['I take responsibility for the people I lead and for the results we share.', 'Is there a decision you have been putting off?', 'Make one decision you have delayed, and tell those it affects.'],
        4 => ['I grow leaders, not followers. I give others room to try, learn and shine.', 'Who in your team is ready for more responsibility?', 'Hand one task to someone who can grow from it, and support them.'],
        5 => ['I lead with care. People give their best when they know they are valued.', 'Whose effort in your team has gone unnoticed?', 'Recognise one team member publicly for their contribution.'],
        6 => ['Leadership is service. I use my position to make things better for others.', 'Where could your influence open a door for someone else?', 'Use your voice or your network to help one person get a chance.'],
        7 => ['I reflect honestly on how I led this week, and I rest so I can lead well again.', 'When did you lead well this week, and when could you have done better?', 'Write one lesson about leading from this week, then rest.'],
    ],
    'creativity' => [
        1 => ['My creative work has a voice and a purpose. I make things that matter to me.', 'What do you want your creative work to say this year?', 'Write one sentence about the work you most want to make.'],
        2 => ['I show up for my craft even when inspiration is quiet. Practice makes the work.', 'When do you do your best creative work?', 'Spend thirty minutes making something, however small, before the day ends.'],
        3 => ['I finish and share my work. Done and shared teaches me more than perfect and hidden.', 'Which piece are you holding back because it does not feel ready?', 'Finish one small piece and share it with someone you trust.'],
        4 => ['My creativity can inspire others to start. I encourage new voices around me.', 'Who around you has talent that needs encouragement?', 'Tell one young creative what you like about their work.'],
        5 => ['I celebrate the work of other creatives. Their success does not take away from mine.', 'Whose creative work moved you recently?', 'Share or praise another creative’s work by name.'],
        6 => ['I use my creative gifts to tell my community’s stories and to serve its causes.', 'Which story in your community deserves to be told well?', 'Offer your skills to a community project or cause this week.'],
        7 => ['I rest and refill. New ideas come when I give my mind space to wander.', 'What inspired you this week?', 'Spend an hour on something that feeds your creativity: a walk, music or a book.'],
    ],
    'community' => [
        1 => ['I know the change I want to see in my community, and I am part of making it.', 'What would you most like to change in your community?', 'Write down one need in your community you want to help meet this year.'],
        2 => ['I show up for my community consistently. Reliable hands build lasting change.', 'Which commitment to your community do you keep most faithfully?', 'Confirm your next volunteering slot or community activity today.'],
        3 => ['I do my part fully. When I say I will help, people can count on me.', 'Is there a community task you agreed to that needs your attention?', 'Follow up on one community task you said you would do.'],
        4 => ['I bring others along. Change grows when more people choose to help.', 'Who could you invite to serve alongside you?', 'Invite one friend to join you at a community activity.'],
        5 => ['I care for my neighbours. Small acts of kindness hold a community together.', 'Who in your community could use a kind word or a hand this week?', 'Check on a neighbour or elder and ask how you can help.'],
        6 => ['My time is a gift to my community. One hour of service can change someone’s day.', 'Where could your hour make the most difference this week?', 'Give an hour of service to a project or person who needs it.'],
        7 => ['I reflect on the good done this week, and I rest so I can serve again.', 'What difference did your service make this week?', 'Write about one moment of service that mattered, then rest.'],
    ],
    'personal' => [
        1 => ['I take care of myself because my wellbeing is the ground everything else grows on.', 'What would a healthier, calmer you look like by December?', 'Write one wellbeing goal for this month: sleep, movement, food or rest.'],
        2 => ['I keep small healthy habits. Water, sleep, movement and quiet add up.', 'Which healthy habit is easiest for you to keep every day?', 'Drink water, take a short walk and sleep on time tonight.'],
        3 => ['I am honest with myself about how I feel, and I ask for support when I need it.', 'How are you really feeling this week?', 'Talk to someone you trust about one thing on your mind.'],
        4 => ['When I care for myself, I can care for others better. My balance helps those around me.', 'Who looks to you as an example of how to live well?', 'Share one habit that helps you with a friend who is struggling.'],
        5 => ['I surround myself with people who lift me up, and I lift them up in return.', 'Who makes you feel encouraged and safe?', 'Tell one person how much their support means to you.'],
        6 => ['I give what I can without emptying myself. Healthy service lasts longer.', 'Is your giving leaving you tired or fulfilled?', 'Help one person today, then make time for yourself too.'],
        7 => ['I rest without guilt. Renewal is part of the work, not a break from it.', 'What gave you energy this week, and what drained it?', 'Plan a restful evening and keep it free of work.'],
    ],
];
