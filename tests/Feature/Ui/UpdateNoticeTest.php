<?php

namespace Tests\Feature\Ui;

use App\Livewire\UpdateNotice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;
use Tests\Unit\Services\UpdateCheckerTest;

class UpdateNoticeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['automation.version' => '1.1.0', 'automation.update_check.enabled' => true]);
    }

    public function test_the_top_bar_shows_newer_releases_with_notes_in_both_languages(): void
    {
        Http::fake(['api.github.com/*' => Http::response([
            UpdateCheckerTest::release('v1.3.0', "<!-- en -->\n## New features\n- Dark charts\n<!-- ms -->\n## Ciri baru\n- Carta gelap"),
            UpdateCheckerTest::release('v1.2.0', "## Fixes\n- Cancel works <script>alert(1)</script>"),
            UpdateCheckerTest::release('v1.1.0', '## Old'),
        ])]);

        Livewire::withoutLazyLoading()->test(UpdateNotice::class)
            ->assertSee('v1.3.0')
            ->assertSee('available')
            ->assertSeeHtml('data-update-notice')
            ->assertSee("What's new", false)
            ->assertSee('2 newer releases')
            ->assertSeeHtml('<h2>New features</h2>')
            ->assertSeeHtml('<h2>Ciri baru</h2>')
            ->assertSee('Not written in Bahasa Melayu for this release', false)
            ->assertSeeHtml('<h2>Fixes</h2>')
            ->assertDontSeeHtml('<script>alert')
            ->assertDontSee('## Old')
            ->assertSee('git pull && docker compose pull && docker compose up -d')
            ->assertSeeHtml('href="https://github.com/aj686/api-automation/releases/tag/v1.3.0"');
    }

    public function test_nothing_in_the_top_bar_when_up_to_date_off_or_dev(): void
    {
        Http::fake(['api.github.com/*' => Http::response([UpdateCheckerTest::release('v1.1.0')])]);
        Livewire::withoutLazyLoading()->test(UpdateNotice::class)->assertDontSeeHtml('data-update-notice')->assertDontSeeHtml('<dialog');

        config(['automation.version' => 'dev']);
        Livewire::withoutLazyLoading()->test(UpdateNotice::class)->assertDontSeeHtml('data-update-notice');

        config(['automation.version' => '1.0.0', 'automation.update_check.enabled' => false]);
        Livewire::withoutLazyLoading()->test(UpdateNotice::class)->assertDontSeeHtml('data-update-notice');
    }

    public function test_the_settings_line_says_why(): void
    {
        Http::fake(['api.github.com/*' => Http::response([UpdateCheckerTest::release('v1.2.0', '## New')])]);

        Livewire::withoutLazyLoading()->test(UpdateNotice::class, ['placement' => 'settings'])->assertSee('1.1.0')->assertSee('v1.2.0 is available.')->assertSee("What's new", false);

        Cache::flush();
        config(['automation.version' => '1.2.0']);
        Livewire::withoutLazyLoading()->test(UpdateNotice::class, ['placement' => 'settings'])->assertSee('Up to date');

        config(['automation.version' => 'dev']);
        Livewire::withoutLazyLoading()->test(UpdateNotice::class, ['placement' => 'settings'])->assertSee('development build');

        config(['automation.version' => '1.0.0', 'automation.update_check.enabled' => false]);
        Livewire::withoutLazyLoading()->test(UpdateNotice::class, ['placement' => 'settings'])->assertSee('AUTOMATION_UPDATE_CHECK=false');
    }

    public function test_pages_defer_it_so_github_never_holds_up_a_page(): void
    {
        Http::fake();

        $this->get('/settings')->assertOk()->assertSee('Version');
        $this->get('/projects')->assertOk();

        Http::assertNothingSent();
    }
}
