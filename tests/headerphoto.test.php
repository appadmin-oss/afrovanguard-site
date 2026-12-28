<?php
/**
 * tests/headerphoto.test.php — the site header's account button shows the member's own photo:
 * their card photo, else their team profile photo, cropped small on Cloudinary; nothing for an
 * address the card would not accept, and nothing for no one. Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$sfx = bin2hex(random_bytes(3));
$db = Database::pdo();
$mk = static function (string $name) use ($db, $sfx): int {
    $db->prepare("INSERT INTO lms_users (name, email, password_hash, role, status) VALUES (?, ?, 'x', 'member', 'active')")
       ->execute([$name, strtolower(str_replace(' ', '.', $name)) . '.hp' . $sfx . '@av.test']);
    return (int) $db->lastInsertId();
};
$a = $mk('Photo Ada'); $b = $mk('Plain Bola'); $c = $mk('Odd Chidi');
Prefs::set($a, 'card_photo', 'https://res.cloudinary.com/demo/image/upload/v1/members/ada.jpg');
Prefs::set($c, 'card_photo', 'https://evil.example/x.jpg');

$pa = CardPhoto::headerPhoto($a);
ck('header photo: a member with a card photo gets it, cropped small on their face',
   $pa === 'https://res.cloudinary.com/demo/image/upload/c_fill,g_face,w_96,h_96,f_auto,q_auto/v1/members/ada.jpg');
ck('header photo: a member with no photo gets none (the initial shows)', CardPhoto::headerPhoto($b) === '');
ck('header photo: an address the card would not accept is never sent to the page', CardPhoto::headerPhoto($c) === '');
ck('header photo: no account, no photo', CardPhoto::headerPhoto(0) === '');
Prefs::set($b, 'card_photo', '/uploads/cards/bola_1.jpg');
ck('header photo: a photo uploaded to the site is used as it is', CardPhoto::headerPhoto($b) === '/uploads/cards/bola_1.jpg');

$js = (string) file_get_contents(AV_ROOT . '/assets/site/avh.js');
ck('header: the page shows only photos from the site or Cloudinary, and falls back to the initial',
   str_contains($js, 'res\\.cloudinary\\.com') && str_contains($js, "addEventListener('error'") && str_contains($js, "img.alt = ''"));
