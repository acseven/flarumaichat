<?php

namespace Wszdb\FlarumAiChat;

use Flarum\Settings\SettingsRepositoryInterface;

/**
 * Web search and page reading as function tools, run on the server through
 * z.ai's standalone search (`/web_search`, engine search-prime) and reader
 * (`/reader`) endpoints.
 *
 * Why not the provider-native `web_search` tool entry: on GLM models it is
 * accepted and silently ignored (no search block comes back, and the model
 * says it cannot browse), on the coding endpoint and on the general one.
 * The standalone endpoints answer the same key.
 *
 * Both tools are held to the admin's domain list. Search gets a `site:` term
 * per domain (search-prime ignores `search_domain_filter`) and every result
 * off the list is dropped; a page is read only when its host is on the list.
 * The fetch is made by the provider, never by this server, so a model-chosen
 * url is not a request-forgery primitive here. An empty domain list means no
 * web tools at all, not the whole web: a tool the model calls on its own needs
 * a fence.
 */
class WebTools
{
    private const MAX_QUERY_CHARS = 120;
    private const MAX_RESULTS = 5;
    private const SNIPPET_CHARS = 300;
    public const READ_CHARS = 6000;

    /**
     * @param string[] $domains lower-case host names
     * @param \Closure(string $path, array $body): array $post one call to the
     *        provider, decoded JSON back
     */
    public function __construct(private array $domains, private \Closure $post)
    {
    }

    /**
     * The tools for this site, or null when web search is off or no domain
     * is listed.
     */
    public static function fromSettings(SettingsRepositoryInterface $settings): ?self
    {
        $domains = self::domains((string) $settings->get('wszdb-flarumaichat.web_search_domains'));

        if (!$settings->get('wszdb-flarumaichat.web_search') || $domains === []) {
            return null;
        }

        $base = rtrim(Endpoint::assertSafe($settings->get('wszdb-flarumaichat.base_uri')), '/');
        $key = (string) $settings->get('wszdb-flarumaichat.api_key');

        $post = function (string $path, array $body) use ($base, $key): array {
            $response = (new \GuzzleHttp\Client(['timeout' => 30]))->post($base . $path, [
                'headers' => ['Authorization' => 'Bearer ' . $key],
                'json' => $body,
            ]);

            return json_decode((string) $response->getBody(), true) ?: [];
        };

        return new self($domains, $post);
    }

    /**
     * The admin's list: one domain per line or comma, scheme and path dropped.
     *
     * @return string[]
     */
    public static function domains(string $raw): array
    {
        $list = [];

        foreach (preg_split('/[\r\n,]+/', $raw) as $entry) {
            $entry = strtolower(trim($entry));
            $host = parse_url(str_contains($entry, '://') ? $entry : "https://$entry", PHP_URL_HOST);

            if (is_string($host) && preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $host)) {
                $list[$host] = true;
            }
        }

        return array_keys($list);
    }

    /**
     * An https or http url whose host is a listed domain or a sub-domain of one.
     */
    public static function allowedUrl(mixed $url, array $domains): bool
    {
        if (!is_string($url) || strlen($url) > 500) {
            return false;
        }

        $parts = parse_url($url);
        $host = strtolower($parts['host'] ?? '');

        if (!in_array($parts['scheme'] ?? '', ['http', 'https'], true) || isset($parts['user']) || isset($parts['port'])) {
            return false;
        }

        foreach ($domains as $domain) {
            if ($host === $domain || str_ends_with($host, '.' . $domain)) {
                return true;
            }
        }

        return false;
    }

    public function definitions(): array
    {
        $where = implode(', ', $this->domains);

        return [
            [
                'type' => 'function',
                'function' => [
                    'name' => 'web_search',
                    'description' => "Search the web pages of $where. Returns titles, urls and short snippets.",
                    'parameters' => [
                        'type' => 'object',
                        'properties' => ['query' => ['type' => 'string', 'description' => 'plain search terms']],
                        'required' => ['query'],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'read_page',
                    'description' => "Read one web page of $where by its url, as text.",
                    'parameters' => [
                        'type' => 'object',
                        'properties' => ['url' => ['type' => 'string', 'description' => 'the full url']],
                        'required' => ['url'],
                    ],
                ],
            ],
        ];
    }

    public function handles(string $name): bool
    {
        return in_array($name, ['web_search', 'read_page'], true);
    }

    public function run(string $name, array $args): string
    {
        return $name === 'read_page' ? $this->read($args) : $this->search($args);
    }

    private function search(array $args): string
    {
        $query = is_string($args['query'] ?? null) ? trim(preg_replace('/\s+/', ' ', $args['query'])) : '';
        // the model does not choose the site: terms
        $query = trim((string) preg_replace('/\bsite:\S*/i', '', $query));

        if ($query === '' || mb_strlen($query) > self::MAX_QUERY_CHARS) {
            return self::error('query must be plain search terms, at most ' . self::MAX_QUERY_CHARS . ' characters');
        }

        $lines = [];
        $seen = [];

        foreach ($this->domains as $domain) {
            $found = ($this->post)('/web_search', [
                'search_engine' => 'search-prime',
                'search_query' => "site:$domain $query",
                'count' => self::MAX_RESULTS,
            ]);

            foreach ($found['search_result'] ?? [] as $hit) {
                $link = $hit['link'] ?? null;

                if (!self::allowedUrl($link, $this->domains) || isset($seen[$link])) {
                    continue;
                }
                $seen[$link] = true;

                $snippet = mb_substr(trim(preg_replace('/\s+/', ' ', (string) ($hit['content'] ?? ''))), 0, self::SNIPPET_CHARS);
                $lines[] = trim((string) ($hit['title'] ?? '')) . "\n$link\n$snippet";
            }
        }

        return $lines ? implode("\n\n", array_slice($lines, 0, self::MAX_RESULTS * 2)) : 'nothing found';
    }

    private function read(array $args): string
    {
        $url = $args['url'] ?? null;

        if (!self::allowedUrl($url, $this->domains)) {
            return self::error('only pages of ' . implode(', ', $this->domains) . ' can be read');
        }

        $page = ($this->post)('/reader', ['url' => $url, 'return_format' => 'markdown', 'retain_images' => false]);
        $text = (string) ($page['reader_result']['content'] ?? '');

        if (trim($text) === '') {
            return self::error('the page could not be read');
        }

        return self::trimPage($text);
    }

    /**
     * Site chrome before the first heading is dropped, then the page is cut
     * to budget, marked when cut.
     */
    public static function trimPage(string $text): string
    {
        $text = (string) preg_replace("/\n{3,}/", "\n\n", str_replace("\r", '', $text));

        // the page title line, then skip the navigation down to the first heading
        $title = strtok($text, "\n");
        // no PREG_OFFSET_MATCH: not every PHP build defines it
        if (preg_match('/\A(.+?)^#{1,3} /ms', $text, $m)) {
            $text = $title . "\n\n" . substr($text, strlen($m[1]));
        }

        // and the site footer, from the licence line down (wikis carry one)
        foreach (['Community content is available under', 'Content is available under'] as $footer) {
            if (($at = strpos($text, $footer)) !== false) {
                $text = rtrim(substr($text, 0, $at));
                break;
            }
        }

        return mb_strlen($text) > self::READ_CHARS
            ? mb_substr($text, 0, self::READ_CHARS) . "\n[page cut here]"
            : $text;
    }

    private static function error(string $message): string
    {
        return (string) (json_encode(['error' => $message]) ?: '{"error":"failed"}');
    }
}
