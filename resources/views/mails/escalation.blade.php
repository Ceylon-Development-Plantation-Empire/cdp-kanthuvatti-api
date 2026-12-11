@foreach($locales as $locale)
    <p><b>{{ __('escalation.heading', [], $locale) }}</b></p>
    <p>{{ $title }}: {{ $record }}</p>
    <p>{{ __('escalation.action', [], $locale) }}</p>
    @if(!$loop->last)<hr>@endif
@endforeach
