<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * "What's new": asks GitHub for releases newer than the running version
 * (decisions.md D-047). One cached GET, at most every cache_hours; a failure
 * is cached for an hour and shows nothing. Never runs on a "dev" build
 * (the webstack checkout) or with AUTOMATION_UPDATE_CHECK=false.
 *
 * Release notes are the release's description on GitHub. A section that
 * starts with <!-- ms --> is the Bahasa Melayu text; <!-- en --> (or no
 * marker at all) is English.
 */
final class UpdateChecker
{
    public const CACHE_KEY = 'update-check:releases';

    public const LANGUAGES = ['en' => 'English', 'ms' => 'Bahasa Melayu'];

    private const VERSION = '/^v?(\d+\.\d+\.\d+)$/';

    private const REPOSITORY = '/^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/';

    public function currentVersion(): string
    {
        return (string) config('automation.version');
    }

    public function enabled(): bool
    {
        return (bool) config('automation.update_check.enabled')
            && self::version($this->currentVersion()) !== null
            && preg_match(self::REPOSITORY, $this->repository()) === 1;
    }

    public function repository(): string
    {
        return (string) config('automation.update_check.repository');
    }

    /**
     * Releases newer than the running version, newest first.
     *
     * @return list<array{version: string, name: string, published_at: ?string, url: string, notes: array<string, string>}>
     */
    public function newerReleases(): array
    {
        if (! $this->enabled()) {
            return [];
        }

        $current = self::version($this->currentVersion());

        return array_values(array_filter($this->releases(), fn (array $release) => version_compare($release['version'], $current, '>')));
    }

    /**
     * Published, non-prerelease releases with an x.y.z tag, newest first.
     *
     * @return list<array{version: string, name: string, published_at: ?string, url: string, notes: array<string, string>}>
     */
    public function releases(): array
    {
        $cached = Cache::get(self::CACHE_KEY);
        if (is_array($cached)) {
            return $cached;
        }

        try {
            $response = Http::timeout((int) config('automation.update_check.timeout_seconds'))
                ->connectTimeout((int) config('automation.update_check.timeout_seconds'))
                ->acceptJson()
                ->withUserAgent('api-automation-update-check')
                ->get('https://api.github.com/repos/'.$this->repository().'/releases', ['per_page' => 30]);
            $releases = $response->successful() && is_array($response->json()) ? $this->parse($response->json()) : null;
        } catch (ConnectionException) {
            $releases = null;
        }

        Cache::put(self::CACHE_KEY, $releases ?? [], $releases === null
            ? now()->addHour()
            : now()->addHours((int) config('automation.update_check.cache_hours')));

        return $releases ?? [];
    }

    /**
     * Splits a release description into its languages (raw Markdown).
     *
     * @return array<string, string> 'en' always, 'ms' when the notes have it
     */
    public static function notes(string $body): array
    {
        $parts = preg_split('/<!--\s*(en|ms)\s*-->/i', $body, -1, PREG_SPLIT_DELIM_CAPTURE);
        $notes = ['en' => trim($parts[0])];

        for ($i = 1; $i < count($parts); $i += 2) {
            $language = strtolower($parts[$i]);
            $notes[$language] = trim(($language === 'en' && $notes['en'] !== '' ? $notes['en']."\n\n" : '').$parts[$i + 1]);
        }

        return array_filter($notes, fn (string $text, string $language) => $language === 'en' || $text !== '', ARRAY_FILTER_USE_BOTH);
    }

    /** Markdown to HTML without raw HTML or javascript:/data: links: the notes come from the internet. */
    public static function html(string $markdown): string
    {
        return (string) Str::markdown($markdown, ['html_input' => 'strip', 'allow_unsafe_links' => false]);
    }

    /** "v1.2.0" or "1.2.0" → "1.2.0"; anything else (dev, 1.2, 1.2.0-rc1) → null. */
    public static function version(string $tag): ?string
    {
        return preg_match(self::VERSION, trim($tag), $match) === 1 ? $match[1] : null;
    }

    /**
     * @param  array<mixed>  $payload
     * @return list<array{version: string, name: string, published_at: ?string, url: string, notes: array<string, string>}>
     */
    private function parse(array $payload): array
    {
        $releases = [];

        foreach ($payload as $release) {
            if (! is_array($release) || ($release['draft'] ?? false) || ($release['prerelease'] ?? false)) {
                continue;
            }
            $version = self::version((string) ($release['tag_name'] ?? ''));
            $url = (string) ($release['html_url'] ?? '');
            if ($version === null || ! str_starts_with($url, 'https://github.com/')) {
                continue;
            }

            $releases[] = [
                'version' => $version,
                'name' => Str::limit(trim((string) ($release['name'] ?? '')) ?: 'v'.$version, 100),
                'published_at' => is_string($release['published_at'] ?? null) ? $release['published_at'] : null,
                'url' => $url,
                'notes' => self::notes(Str::limit((string) ($release['body'] ?? ''), 20_000)),
            ];
        }

        usort($releases, fn (array $a, array $b) => version_compare($b['version'], $a['version']));

        return $releases;
    }
}
