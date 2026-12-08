<?php
/**
 * lib/philosophy_content.php — the words of /philosophy/ ("Afrovanguardism"):
 * the definition, the seven tenets, who Afrovanguards are, the Afrovanguardist
 * Creed and how to live it. The single source of truth for that page and its
 * plain-text version (philosophy/index.php?format=txt).
 *
 * Source: the organisation's brief on Afrovanguardism (December 2026), edited
 * for the web. The seven tenet names and the five portrait names are the
 * organisation's own and are kept exactly; "Magnetically Magnetic" is shown as
 * "Magnetic Leaders". The tenets are the seven core values of the ethos
 * (lib/ethos_content.php) put to work, in the brief's order.
 *
 * The four-line Afrovanguardist Creed is NOT the eight-line Afrovanguard Creed
 * ("I am an African Model…", lib/anthem_content.php). Both are shown, each
 * under its own name, until the organisation decides how they relate.
 *
 * Afrovanguard is not a religious organisation: Faith here follows the ethos's
 * own definition (belief in our roots and the confidence to build on them).
 *
 * The examples under each tenet are illustrations of the tenet in a member's
 * life, not reports of named people.
 */
return [
    'definition' => 'Afrovanguardism is a way of living as a force for good. Its seven tenets help ordinary people take charge of their own growth and lead lasting change in their communities, across Africa and beyond.',

    'lede' => 'It starts on an ordinary day: owning what you do, finishing what you start and building with the people around you. Practised daily, it turns ordinary people into the ones their communities rely on to move things forward.',

    /* [name, the idea in one line, paragraph, [sphere, example]] — names exactly as the organisation gave them. */
    'tenets' => [
        ['Accountability Fuels Leadership',
         'Own your actions and their effects, and people will trust you to lead.',
         'Leadership starts with ownership. When you take full responsibility for what you do and what it causes, and you explain the reasons behind your choices, people learn they can rely on you. That trust is where influence begins.',
         ['Education', 'A class captain whose study group misses a deadline says so first, explains what went wrong and sets a new date. The next term, the group asks her to lead again.']],
        ['Responsibility Unlocks Creativity',
         'Once a problem is yours to solve, you start finding answers.',
         'Responsibility moves you from reacting to shaping. Instead of waiting for someone else to fix things, you look for solutions others have missed, and you begin to make opportunities rather than wait for them.',
         ['Entrepreneurship', 'A trader tired of losing stock to power cuts pools money with neighbouring stalls for a shared solar freezer, then rents space in it to the rest of the market.']],
        ['Communal Spirit Creates Synergy',
         'Together we achieve what none of us could alone.',
         'Working together multiplies what each person can do. Separate efforts become shared wins, and the growth they produce outlasts any one of us, reaching the generations that follow.',
         ['Community', 'Neighbours on one street give two Saturday mornings to clearing a drain that floods their homes every rainy season. The same group now runs a monthly clean-up and has started a savings circle.']],
        ['Diligence Breeds Excellence',
         'Steady effort turns talent into mastery.',
         'Talent is where you start. Practice, repeated and refined, is what turns it into mastery, lifts your work above the ordinary and produces results people did not think were possible.',
         ['Technology', 'A learner on a coding course builds one small app every week for six months. By the end, a local business is paying her to fix its website.']],
        ['Faith Drives Limitless Possibilities',
         'Belief in where you come from gives you the courage to attempt what has not been done.',
         'Faith, as we use the word, is a deep belief in our roots, our ancestry and the generations before us, and the confidence to build on them. It is the conviction that holds when the outcome is uncertain, and it gives you the courage to start work whose results you cannot yet see.',
         ['Media', 'A young filmmaker with no studio shoots a short film on a borrowed phone, convinced that the stories from her grandmother’s town deserve a screen. She shows it in a community hall, and the audience funds the next one.']],
        ['Individuation Cultivates Uniqueness',
         'Know who you are as an African, and your difference becomes your edge.',
         'Individuation is the work of discovering who you are and growing into it. When you embrace your identity as an African, and what is particular to you, you find ideas no one else would have. That is how people become trailblazers instead of followers.',
         ['Art', 'A designer stops copying foreign trends and builds a clothing line on the adire patterns her mother taught her. Buyers come to her because nobody else makes what she makes.']],
        ['Cultural Appreciation Grounds Progress',
         'Your heritage gives you a foundation to innovate without losing yourself.',
         'Honouring your heritage anchors your ambitions in wisdom tested over generations. It lets you try new things without losing sight of who you are, and it joins history to vision, which is what forward-looking leaders are made of.',
         ['Technology', 'A team building a learning app records its lessons in Yoruba, Hausa and Igbo as well as English, so children can learn in the language they think in.']],
    ],

    'who_intro' => 'Afrovanguards are the trailblazers of a new Africa: innovators and visionaries who break barriers and build with purpose. They are the pioneers of Africa’s renaissance, and you will recognise them in five ways.',

    /* [name, portrait] — "Magnetic Leaders" is the brief's "Magnetically Magnetic". */
    'portraits' => [
        ['The Architects of Tomorrow', 'They set trends rather than follow them. They see Africa as the future, and every project they start is a step towards an era when Africa leads in technology, culture and global influence.'],
        ['Cultural Warriors and Reclaimers', 'The heartbeat of the renaissance. Proud, unapologetically African and globally relevant, they are redefining what African culture means in the modern world.'],
        ['Radical Changemakers', 'They question the status quo. They disrupt the systems that hold Africa back and bring new ideas into education, entrepreneurship, media and every other sector. They are the engine of change.'],
        ['Magnetic Leaders', 'People notice them. Their energy and conviction draw others in, and what they start, others want to be part of.'],
        ['Visionary Entrepreneurs and Game-Changers', 'They build enterprises, shape economies and leave legacies, using innovation to change their communities and Africa’s place in the global economy.'],
    ],

    'who_close' => 'Afrovanguards are part of a world waking up to Africa’s power, purpose and potential.',

    'creed_title' => 'The Afrovanguardist Creed',
    'creed' => [
        'We are pioneers, unyielding in our pursuit of a better world.',
        'We are guardians, preserving the dignity of our heritage while advancing the future.',
        'We are builders, creating systems of justice, innovation and opportunity.',
        'We are forces for good, shaping lives, rewriting narratives and leaving legacies.',
    ],

    'living_intro' => 'To live as an Afrovanguardist is to practise these tenets every day until they become part of who you are. It means leading, creating and inspiring with courage wherever you work: in education, entrepreneurship, art, media, technology and public life. Small, steady practice is what makes a person a lasting force for change.',

    /* [tenet, practice] — one habit per tenet, small enough to start today. */
    'practices' => [
        ['Accountability', 'End each day with one honest question: what did I promise, and did I deliver? Where you fell short, say so and set a new date.'],
        ['Responsibility', 'Choose one problem near you that everyone complains about and nobody owns. Write down a first step and take it this week.'],
        ['Communal Spirit', 'Pass on one skill, contact or opportunity to someone else every week.'],
        ['Diligence', 'Give your craft a fixed time every day, even 30 minutes, and keep a record of it.'],
        ['Faith', 'Start the thing you have been waiting to feel sure about. Write down why it matters and keep the note where you will see it.'],
        ['Individuation', 'Notice what you do differently from the people around you, and build on it instead of hiding it.'],
        ['Cultural Appreciation', 'Learn something from an elder each month, such as a proverb, a recipe, a craft or a piece of family history, and use your language at home and online.'],
    ],

    'close' => 'Afrovanguardism is the heartbeat of a new Africa, and that Africa is being built now, one ordinary day at a time.',
];
