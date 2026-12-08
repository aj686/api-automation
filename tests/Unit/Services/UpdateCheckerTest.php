<?php

namespace Tests\Unit\Services;

use App\Services\UpdateChecker;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class UpdateCheckerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['automation.version' => '1.1.0', 'automation.update_check.enabled' => true, 'automation.update_check.repository' => 'aj686/api-automation']);
    }

    /** @return array<string, mixed> one release as GitHub's API returns it */
    public static function release(string $tag, string $body = '', array $extra = []): array
    {
        return ['tag_name' => $tag, 'name' => 'API Automation', 'draft' => false, 'prerelease' => false,
            'published_at' => '2026-12-08T13:41:45Z', 'html_url' => 'https://github.com/aj686/api-automation/releases/tag/'.$tag, 'body' => $body, ...$extra];
    }

    private function fakeReleases(array $releases): void
    {
        Http::fake(['api.github.com/*' => Http::response($releases)]);
    }

    public function test_only_newer_published_x_y_z_releases_newest_first(): void
    {
        $this->fakeReleases([
            self::release('v1.1.0'),
            self::release('v1.3.0'),
            self::release('1.0.0'),
            self::release('v1.2.0'),
            self::release('v1.4.0', extra: ['draft' => true]),
            self::release('v1.5.0-rc1', extra: ['prerelease' => true]),
            self::release('nightly'),
        ]);

        $this->assertSame(['1.3.0', '1.2.0'], array_column((new UpdateChecker)->newerReleases(), 'version'));
        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.github.com/repos/aj686/api-automation/releases?per_page=30'
            && $request->hasHeader('User-Agent', 'api-automation-update-check'));
    }

    public function test_up_to_date_gives_nothing(): void
    {
        $this->fakeReleases([self::release('v1.1.0'), self::release('1.0.0')]);

        $this->assertSame([], (new UpdateChecker)->newerReleases());
    }

    public function test_github_is_asked_once_per_cache_period(): void
    {
        $this->fakeReleases([self::release('v1.2.0')]);

        (new UpdateChecker)->newerReleases();
        (new UpdateChecker)->newerReleases();

        Http::assertSentCount(1);
    }

    public function test_a_failure_shows_nothing_and_is_not_retried_on_every_page(): void
    {
        Http::fake(['api.github.com/*' => Http::failedConnection()]);

        $this->assertSame([], (new UpdateChecker)->newerReleases());
        $this->assertSame([], (new UpdateChecker)->newerReleases());
        Http::assertSentCount(1);
    }

    public function test_an_error_answer_shows_nothing(): void
    {
        Http::fake(['api.github.com/*' => Http::response(['message' => 'API rate limit exceeded'], 403)]);

        $this->assertSame([], (new UpdateChecker)->newerReleases());
    }

    public function test_it_never_asks_when_off_on_a_dev_build_or_with_a_strange_repository(): void
    {
        Http::fake();

        config(['automation.update_check.enabled' => false]);
        $this->assertSame([], (new UpdateChecker)->newerReleases());

        config(['automation.update_check.enabled' => true, 'automation.version' => 'dev']);
        $this->assertSame([], (new UpdateChecker)->newerReleases());

        config(['automation.version' => '1.1.0', 'automation.update_check.repository' => 'evil.example/x?y=1']);
        $this->assertFalse((new UpdateChecker)->enabled());

        Http::assertNothingSent();
    }

    public function test_notes_split_into_english_and_malay(): void
    {
        $this->assertSame(['en' => '## New'], UpdateChecker::notes('## New'));
        $this->assertSame(['en' => '## New', 'ms' => '## Baru'], UpdateChecker::notes("<!-- en -->\n## New\n<!-- ms -->\n## Baru\n"));
        $this->assertSame(['en' => '## New', 'ms' => '## Baru'], UpdateChecker::notes("## New\n<!--ms-->\n## Baru"), 'text before any marker is English');
        $this->assertSame(['en' => ''], UpdateChecker::notes("<!-- ms -->\n"), 'an empty Malay part is left out');
    }

    public function test_notes_html_has_no_raw_html_or_unsafe_links(): void
    {
        $html = UpdateChecker::html("## Fixed\n- one <script>alert(1)</script>\n- [x](javascript:alert(1)) [ok](https://example.com)");

        $this->assertStringContainsString('<h2>Fixed</h2>', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertStringContainsString('href="https://example.com"', $html);
    }

    public function test_versions(): void
    {
        $this->assertSame('1.2.0', UpdateChecker::version('v1.2.0'));
        $this->assertSame('1.2.0', UpdateChecker::version('1.2.0'));
        $this->assertNull(UpdateChecker::version('dev'));
        $this->assertNull(UpdateChecker::version('1.2'));
        $this->assertNull(UpdateChecker::version('v1.2.0-rc1'));
    }

    public function test_a_release_link_that_is_not_github_is_ignored(): void
    {
        $this->fakeReleases([self::release('v1.2.0', extra: ['html_url' => 'https://evil.example/'])]);

        $this->assertSame([], (new UpdateChecker)->newerReleases());
    }
}
