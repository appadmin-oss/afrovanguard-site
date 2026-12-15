<?php
/**
 * tests/loveexchangefeed.test.php — Love Exchange needs from Africa GATES in the
 * newsletter (lib/LoveExchangeFeed.php, ADR 0033).
 *
 * Pinned: nothing without an https GATES site; only needs open for help; references in
 * the LX form only; links built here, never taken from the feed; tags and long text cut;
 * unknown kinds dropped; a feed that is down or broken gives no section and no error;
 * the feed is cached, not read on every call.
 */
declare(strict_types=1);

$keep = getenv('LOVEX_SITE_URL');
putenv('LOVEX_SITE_URL');
ck('lovex: no GATES site set, no needs', LoveExchangeFeed::open(3, static fn() => '[]', true) === []);
putenv('LOVEX_SITE_URL=http://gates.example');
ck('lovex: a site that is not https is ignored', LoveExchangeFeed::site() === '');
putenv('LOVEX_SITE_URL=https://gates.example/');
ck('lovex: an https site is used, without its last slash', LoveExchangeFeed::site() === 'https://gates.example');

$feed = json_encode(['needs' => [
    ['ref' => 'LX-7K3Q9M', 'status' => 'checked', 'kind' => 'education', 'summary' => 'School <b>uniform</b> for a 9-year-old', 'station' => 'Egbeda', 'url' => 'https://evil.example/x'],
    ['ref' => 'LX-7K3Q9M', 'status' => 'checked', 'kind' => 'education', 'summary' => 'The same again', 'station' => 'Egbeda'],
    ['ref' => 'LX-ABCDE1', 'status' => 'checked', 'kind' => 'food', 'summary' => 'A 1 is not in the alphabet', 'station' => 'Ayobo'],
    ['ref' => 'LX-22222Z', 'status' => 'matched', 'kind' => 'food', 'summary' => 'Already matched', 'station' => 'Ayobo'],
    ['ref' => 'LX-33333Y', 'status' => 'checked', 'kind' => 'cash', 'summary' => 'A kind that is not one', 'station' => 'Ayobo'],
    ['ref' => 'LX-44444X', 'status' => 'checked', 'kind' => 'food', 'summary' => str_repeat('rice ', 60), 'station' => 'Ijaiye'],
    ['ref' => 'javascript:alert(1)', 'status' => 'checked', 'kind' => 'food', 'summary' => 'Bad ref'],
]]);
$calls = 0;
$fetch = static function (string $url) use ($feed, &$calls): ?string { $calls++; return str_ends_with($url, '/love-exchange/needs.json') ? $feed : null; };
$n = LoveExchangeFeed::open(10, $fetch, true);
$refs = array_column($n, 'ref');
ck('lovex: only needs open for help, each once, in the LX form, of a known kind', $refs === ['LX-7K3Q9M', 'LX-44444X']);
ck('lovex: the link is built here from the site and the ref, not the feed', ($n[0]['url'] ?? '') === 'https://gates.example/love-exchange/needs/LX-7K3Q9M');
ck('lovex: tags are stripped', ($n[0]['title'] ?? '') === 'School uniform for a 9-year-old');
ck('lovex: the summary is cut at 160', mb_strlen($n[1]['title'] ?? '') <= 160);
ck('lovex: the kind is named', ($n[0]['kind'] ?? '') === 'Education');
$c0 = $calls;
LoveExchangeFeed::open(3, $fetch);
ck('lovex: within six hours the cache answers, the feed is not read again', $calls === $c0);
ck('lovex: at most three in the newsletter', count(LoveExchangeFeed::open(3, $fetch)) <= 3);
$s = LoveExchangeFeed::section($fetch);
ck('lovex: the newsletter section names Love Exchange and ends with a link to every need', $s && str_contains($s['heading'], 'Love Exchange') && end($s['items'])['url'] === 'https://gates.example/love-exchange/needs');
ck('lovex: a feed that is down gives nothing', LoveExchangeFeed::open(3, static fn() => null, true) === []);
ck('lovex: a broken feed gives nothing', LoveExchangeFeed::open(3, static fn() => '<html>oops', true) === []);
ck('lovex: a bare list is read too', count(LoveExchangeFeed::parse(json_encode([['ref' => 'LX-55555W', 'kind' => 'health', 'summary' => 'Glasses for reading']]), 'https://g.example')) === 1);
Database::metaSet('lovex_feed', '');
$keep === false ? putenv('LOVEX_SITE_URL') : putenv('LOVEX_SITE_URL=' . $keep);
