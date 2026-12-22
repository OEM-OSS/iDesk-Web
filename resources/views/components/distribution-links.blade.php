@if (is_file(public_path('idesk-license.txt')))
    <a href="{{ url('/idesk-license.txt') }}" target="_blank" rel="noopener">{{ __('nav.about_license') }}</a>
@else
    {{ __('nav.about_license') }}
@endif
