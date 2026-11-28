<?php

/**
 * Self-checks for the web tools, no network: the provider call is a stub.
 * php -d zend.assertions=1 scripts/test-web-tools.php
 */

use Wszdb\FlarumAiChat\WebTools;

require __DIR__ . '/../src/Endpoint.php';
require __DIR__ . '/../src/WebTools.php';

// the domain list: lines or commas, scheme and path dropped, junk refused
assert(WebTools::domains("chdk.fandom.com\nhttps://build.chdk.photos/x, ,nonsense") === ['chdk.fandom.com', 'build.chdk.photos'], 'domains parse');
assert(WebTools::domains('') === [], 'empty is empty');

$d = ['chdk.fandom.com'];
assert(WebTools::allowedUrl('https://chdk.fandom.com/wiki/Lua', $d), 'a listed host passes');
assert(WebTools::allowedUrl('https://www.chdk.fandom.com/wiki/Lua', $d), 'a sub-domain passes');
assert(!WebTools::allowedUrl('https://evilchdk.fandom.com/', $d), 'a look-alike suffix is refused');
assert(!WebTools::allowedUrl('https://chdk.fandom.com.evil.example/', $d), 'a look-alike prefix is refused');
assert(!WebTools::allowedUrl('https://user@chdk.fandom.com/', $d), 'credentials in the url are refused');
assert(!WebTools::allowedUrl('https://chdk.fandom.com:8443/', $d), 'an explicit port is refused');
assert(!WebTools::allowedUrl('file:///etc/passwd', $d) && !WebTools::allowedUrl(42, $d), 'other schemes and types are refused');

// search: one site: query per domain, the model's own site: terms dropped,
// results off the list filtered out, duplicates once
$calls = [];
$post = function (string $path, array $body) use (&$calls): array {
    $calls[] = [$path, $body];

    return $path === '/web_search'
        ? ['search_result' => [
            ['title' => 'Lua Reference', 'link' => 'https://chdk.fandom.com/wiki/Lua/Lua_Reference', 'content' => "get_buildinfo\n returns digic"],
            ['title' => 'Spam', 'link' => 'https://elsewhere.example/', 'content' => 'x'],
            ['title' => 'Lua Reference', 'link' => 'https://chdk.fandom.com/wiki/Lua/Lua_Reference', 'content' => 'dup'],
        ]]
        : ['reader_result' => ['content' => "Page | Wiki\n\n- Explore\n- Sign in\n\n## get_buildinfo\n\n" . str_repeat('x', 7000) . "\nCommunity content is available under CC-BY-SA\nFooter links"]];
};

$web = new WebTools(['chdk.fandom.com', 'build.chdk.photos'], $post);
$out = $web->run('web_search', ['query' => 'site:evil.example digic  version']);
assert(count($calls) === 2, 'one search per domain');
assert($calls[0][1]['search_query'] === 'site:chdk.fandom.com digic version', 'the site: term is ours alone');
assert($calls[1][1]['search_query'] === 'site:build.chdk.photos digic version', 'second domain searched');
assert(substr_count($out, 'https://chdk.fandom.com/wiki/Lua/Lua_Reference') === 1, 'a duplicate hit shows once');
assert(!str_contains($out, 'elsewhere.example'), 'an off-list result is dropped');
assert(str_contains($web->run('web_search', ['query' => '']), 'error'), 'an empty query is refused');
assert(str_contains($web->run('web_search', ['query' => str_repeat('a', 121)]), 'error'), 'an over-long query is refused');

// read: only listed hosts reach the provider; chrome trimmed, cut to budget
$calls = [];
assert(str_contains($web->run('read_page', ['url' => 'https://elsewhere.example/']), 'error') && $calls === [], 'an off-list page is never fetched');
$page = $web->run('read_page', ['url' => 'https://chdk.fandom.com/wiki/Lua/Lua_Reference']);
assert(str_starts_with($page, "Page | Wiki\n\n## get_buildinfo"), 'the navigation before the first heading is dropped');
assert(!str_contains($page, 'Sign in'), 'site chrome is gone');
assert(!str_contains($page, 'Footer links'), 'the site footer is dropped');
assert(str_ends_with($page, '[page cut here]') && mb_strlen($page) <= WebTools::READ_CHARS + 20, 'cut to budget');

assert($web->handles('read_page') && $web->handles('web_search') && !$web->handles('read_thread'), 'it claims only its own tools');
assert(count($web->definitions()) === 2 && str_contains($web->definitions()[0]['function']['description'], 'chdk.fandom.com, build.chdk.photos'), 'definitions name the domains');

echo "ok\n";
