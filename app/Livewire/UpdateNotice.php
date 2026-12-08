<?php

namespace App\Livewire;

use App\Services\UpdateChecker;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Defer;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * "What's new" (decisions.md D-047): a top-bar pill when a newer release
 * exists, or a version line on the Settings page; both open the release
 * notes in English or Bahasa Melayu. Deferred, so a slow GitHub never
 * holds up the page.
 */
#[Defer]
class UpdateNotice extends Component
{
    /** 'bar' (top bar) or 'settings'. */
    #[Locked]
    public string $placement = 'bar';

    public function placeholder(): string
    {
        return '<div hidden></div>';
    }

    public function render(UpdateChecker $checker): View
    {
        $releases = array_map(fn (array $release) => [
            ...$release,
            'html' => array_map(fn (string $markdown) => UpdateChecker::html($markdown), $release['notes']),
        ], $checker->newerReleases());

        return view('livewire.update-notice', [
            'current' => $checker->currentVersion(),
            'enabled' => $checker->enabled(),
            'releases' => $releases,
            'latest' => $releases[0]['version'] ?? null,
            'languages' => UpdateChecker::LANGUAGES,
            'repository' => $checker->repository(),
        ]);
    }
}
