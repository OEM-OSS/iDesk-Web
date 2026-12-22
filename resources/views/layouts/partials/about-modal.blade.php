{{-- About dialog, opened from the version in the sidebar footer. Only the
     people who see that version line get it. --}}
@if (auth()->user()?->consoleAllows('setting'))
    @php
        $aboutVersion = config('idesk.build_version');
        $aboutReleased = config('idesk.released_at');
        $aboutUpgrade = \App\Support\UpdateChecker::upgradeAvailable();
        $aboutChecked = \App\Support\UpdateChecker::latestVersion() !== null;
    @endphp
    <div class="modal fade" id="rd-about" tabindex="-1" aria-labelledby="rd-about-title" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered rd-about-dialog">
            <div class="modal-content rd-about">
                <button type="button" class="btn-close rd-about-close" data-bs-dismiss="modal" aria-label="{{ __('common.close') }}"></button>

                <img src="{{ \App\Support\Asset::url('assets/images/idesk-sm.svg') }}" alt="" width="64" height="64" class="rd-about-logo">
                <h5 class="rd-about-title" id="rd-about-title">iDesk</h5>
                <div class="rd-about-version">{{ __('nav.about_version', ['version' => $aboutVersion]) }}</div>
                <div class="rd-about-released rd-mono">API {{ config('idesk.api_version') }} · {{ config('idesk.build_channel') }}</div>
                @if ($aboutReleased)
                    <div class="rd-about-released">{{ __('nav.about_released', ['date' => \Illuminate\Support\Carbon::parse($aboutReleased)->locale(app()->getLocale())->isoFormat('LL')]) }}</div>
                @endif

                @if ($aboutUpgrade)
                    <div class="rd-about-status rd-about-status-new">
                        <i class="ri-download-cloud-2-line"></i>
                        <span>{{ __('nav.about_new_version', ['version' => $aboutUpgrade]) }}</span>
                    </div>
                @elseif (\App\Support\UpdateChecker::enabled())
                    <div class="rd-about-status {{ $aboutChecked ? 'rd-about-status-ok' : 'rd-about-status-unknown' }}">
                        @if ($aboutChecked)
                            <i class="ri-check-line"></i><span>{{ __('nav.up_to_date') }}</span>
                        @else
                            <i class="rd-dot rd-dot-lg"></i><span>{{ __('nav.release_check_unavailable') }}</span>
                        @endif
                    </div>
                @endif

                <div class="rd-about-foot">
                    <x-distribution-links />
                    <p>{{ __('nav.about_copyright', ['year' => now()->year, 'author' => 'Marc Pope']) }}</p>
                </div>
            </div>
        </div>
    </div>
@endif
