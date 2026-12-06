<?php
/**
 * lib/anthem_content.php — the Afrovanguard Anthem ("Africa Arise") and the
 * Afrovanguard Creed. The single source of truth for both words.
 *
 * Read by anthem/index.php (/anthem/) and by lib/ethos_content.php, which takes
 * its creed from here, so the creed reads the same wherever it appears.
 *
 * The words follow the anthem-and-creed slides as supplied (16 slides, December
 * 2026). The chorus is stored in sentence case and set in capitals with CSS, so
 * a screen reader reads it as words rather than spelling it out.
 *
 * Each anthem line is sung in this order, the chorus included each time it is
 * sung. The recording's timings (assets/audio/afrovanguard-anthem.lrc) are
 * matched to these lines one for one, in this order: see lib/Anthem.php.
 */
return [
    'title'    => 'The Afrovanguard Anthem',
    'subtitle' => 'Africa Arise',

    /* [kind, label, lines] — kind is "verse" or "chorus". */
    'anthem' => [
        ['verse', 'Verse 1', [
            'With love and joyful heart,',
            'we sing of the glory we’ve heard',
            'of Mothers and Fathers & Gods,',
            'of a Land of Festival,',
            'Home of Treasures,',
            'League of Legends,',
            'Hub of all Art,',
            'Citadel of Culture,',
            'Court of we Kings!!',
        ]],
        ['chorus', 'Chorus', [
            'Africa arise,',
            'take your place now.',
        ]],
        ['verse', 'Verse 2', [
            'Let’s come together as one,',
            'with one Language of Heart',
            'To seek the glory afar,',
            'And make this Land Haven.',
        ]],
        ['chorus', 'Chorus', [
            'Africa arise,',
            'take your place now.',
        ]],
    ],

    'creed_title' => 'The Afrovanguard Creed',
    'creed' => [
        'I am an African Model.',
        'I am a selfless one.',
        'I generate new project ideas and solutions for my community.',
        'I defend and project Africa’s culture through my Land, Language, and Lifestyle.',
        'I am a force for good and a model of our values.',
        'I help people achieve their goals daily.',
        'I put my environment in order.',
        'I take responsibility for the complacent, the irresponsible, and the uncultured within my space.',
    ],
];
