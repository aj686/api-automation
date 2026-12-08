{{-- "What's new" (D-047). Notes come from GitHub, rendered without raw HTML or unsafe links (UpdateChecker::html). --}}
<div x-data="{
        latest: @js($latest),
        dismissed: false,
        lang: 'en',
        copied: false,
        init() {
            try {
                this.dismissed = this.latest !== null && localStorage.getItem('update-dismissed') === this.latest;
                if (localStorage.getItem('release-notes-lang') === 'ms') this.lang = 'ms';
            } catch (e) {}
        },
        dismiss() { this.dismissed = true; try { localStorage.setItem('update-dismissed', this.latest); } catch (e) {} },
        choose(language) { this.lang = language; try { localStorage.setItem('release-notes-lang', language); } catch (e) {} },
        copy() {
            const text = this.$refs.command.innerText;
            const done = () => { this.copied = true; setTimeout(() => this.copied = false, 1500); };
            if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(text).then(done); return; }
            const range = document.createRange(); range.selectNodeContents(this.$refs.command);
            const sel = window.getSelection(); sel.removeAllRanges(); sel.addRange(range);
            document.execCommand('copy'); sel.removeAllRanges(); done();
        },
     }" @class(['contents' => $placement === 'bar'])>

    @if ($placement === 'bar')
        @if ($latest)
            <div x-show="! dismissed" class="flex shrink-0 items-center rounded-full bg-accent-50 text-xs font-medium text-accent-800 ring-1 ring-inset ring-accent-600/30">
                <button type="button" x-on:click="$refs.dialog.showModal()" data-update-notice
                        class="flex items-center gap-1 rounded-l-full py-1 pl-2 pr-1.5 hover:bg-accent-100" title="See what is new in {{ $latest }}">
                    <x-icon name="sparkle" class="size-4" />
                    <span>v{{ $latest }}<span class="hidden sm:inline"> available</span></span>
                </button>
                <button type="button" x-on:click="dismiss()" class="rounded-r-full p-1 hover:bg-accent-100" title="Hide until the next version">
                    <x-icon name="x" class="size-3.5" />
                    <span class="sr-only">Hide the notice for v{{ $latest }}</span>
                </button>
            </div>
        @endif
    @else
        <dl class="grid grid-cols-[12rem_1fr] gap-x-4 gap-y-1">
            <dt class="text-zinc-500">This version</dt>
            <dd class="font-mono">{{ $current }}</dd>
            <dt class="text-zinc-500">Updates</dt>
            <dd>
                @if (! $enabled)
                    @if (\App\Services\UpdateChecker::version($current) === null)
                        Not checked: this is a development build, not a release image.
                    @else
                        Not checked: <code>AUTOMATION_UPDATE_CHECK=false</code>.
                    @endif
                @elseif ($latest)
                    <span class="font-medium text-accent-800">v{{ $latest }} is available.</span>
                    <button type="button" x-on:click="$refs.dialog.showModal()" class="ml-1 text-accent-700 hover:underline">What's new</button>
                @else
                    Up to date (checked against GitHub releases at most every {{ config('automation.update_check.cache_hours') }} hours).
                @endif
            </dd>
        </dl>
    @endif

    @if ($latest)
        <dialog x-ref="dialog" aria-labelledby="whats-new-title" x-on:click.self="$el.close()"
                class="m-auto w-[min(42rem,calc(100vw-2rem))] max-h-[min(40rem,calc(100vh-2rem))] rounded-lg border border-zinc-200 bg-surface p-0 text-sm text-zinc-900 shadow-xl backdrop:bg-black/40">
            <div class="flex max-h-[inherit] flex-col">
                <div class="flex items-center gap-2 border-b border-zinc-200 px-4 py-3">
                    <h2 id="whats-new-title" class="flex-1 font-semibold">What's new</h2>
                    <div role="group" aria-label="Language" class="inline-flex rounded border border-zinc-300 text-xs">
                        @foreach ($languages as $code => $label)
                            <button type="button" x-on:click="choose(@js($code))" x-bind:aria-pressed="lang === @js($code)" lang="{{ $code }}"
                                    class="px-2 py-1 [&:not(:first-child)]:border-l [&:not(:first-child)]:border-zinc-300 aria-pressed:bg-primary aria-pressed:font-medium aria-pressed:text-white">{{ $label }}</button>
                        @endforeach
                    </div>
                    <button type="button" x-on:click="$refs.dialog.close()" class="rounded p-1 text-zinc-600 hover:bg-zinc-100" autofocus>
                        <x-icon name="x" class="size-4" /><span class="sr-only">Close</span>
                    </button>
                </div>

                <div class="min-h-0 flex-1 space-y-5 overflow-y-auto px-4 py-3">
                    <p class="text-xs text-zinc-600">You run <span class="font-mono">{{ $current }}</span>. {{ count($releases) === 1 ? 'One newer release:' : count($releases).' newer releases:' }}</p>

                    @foreach ($releases as $release)
                        <article wire:key="release-{{ $release['version'] }}" class="border-t border-zinc-100 pt-3 first-of-type:border-0 first-of-type:pt-0">
                            <h3 class="flex flex-wrap items-baseline gap-x-2 font-semibold">
                                <span>v{{ $release['version'] }}</span>
                                @if ($release['name'] !== 'v'.$release['version'])
                                    <span class="font-normal text-zinc-700">{{ $release['name'] }}</span>
                                @endif
                                @if ($release['published_at'])
                                    <time class="text-xs font-normal text-zinc-500" datetime="{{ $release['published_at'] }}">{{ \Illuminate\Support\Carbon::parse($release['published_at'])->format('j M Y') }}</time>
                                @endif
                            </h3>
                            @foreach ($languages as $code => $label)
                                <div x-show="lang === @js($code)" @if ($code !== 'en') x-cloak @endif lang="{{ $code }}">
                                    @php($html = $release['html'][$code] ?? null)
                                    @if ($html === null && $code !== 'en')
                                        <p class="mt-1 text-xs text-zinc-500">Not written in {{ $label }} for this release — shown in English.</p>
                                        @php($html = $release['html']['en'])
                                    @endif
                                    @if (trim(strip_tags($html)) === '')
                                        <p class="mt-1 text-zinc-500">No notes for this release.</p>
                                    @else
                                        <div class="mt-1 wrap-anywhere [&_a]:text-accent-700 [&_a]:underline [&_code]:rounded [&_code]:bg-zinc-100 [&_code]:px-1 [&_code]:font-mono [&_code]:text-xs [&_h1]:mt-3 [&_h1]:font-semibold [&_h2]:mt-3 [&_h2]:font-semibold [&_h3]:mt-2 [&_h3]:font-medium [&_li]:mt-0.5 [&_ol]:list-decimal [&_ol]:pl-5 [&_p]:mt-1 [&_pre]:overflow-x-auto [&_ul]:list-disc [&_ul]:pl-5">{!! $html !!}</div>
                                    @endif
                                </div>
                            @endforeach
                            <a href="{{ $release['url'] }}" target="_blank" rel="noopener noreferrer" class="mt-2 inline-block text-xs text-accent-700 hover:underline">Open on GitHub →</a>
                        </article>
                    @endforeach
                </div>

                <div class="border-t border-zinc-200 px-4 py-3">
                    <p class="mb-1 text-xs font-medium text-zinc-700">How to update (in the folder you cloned):</p>
                    <div class="flex items-center gap-2">
                        <code x-ref="command" class="min-w-0 flex-1 overflow-x-auto whitespace-nowrap rounded bg-code px-2 py-1.5 font-mono text-xs text-code-fg">git pull &amp;&amp; docker compose pull &amp;&amp; docker compose up -d</code>
                        <button type="button" x-on:click="copy()" class="shrink-0 rounded px-2 py-1 text-xs text-accent-700 hover:bg-zinc-100" x-text="copied ? 'Copied' : 'Copy'">Copy</button>
                    </div>
                    <p class="mt-1 text-xs text-zinc-500">Your data stays; database changes run when the app starts.</p>
                </div>
            </div>
        </dialog>
    @endif
</div>
