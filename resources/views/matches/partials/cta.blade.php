{{--
    Match page call-to-action button (replaces the plain "… →" text links).
    Params: $href, $label, $icon (table|medical|swap|ticket|chart), $go (optional data-rb-go tab), $size ('block' full width | 'inline').
--}}
@php
    $ctaIcons = [
        'table'   => '<path d="M8 21h8M12 17v4M7 4h10v5a5 5 0 0 1-10 0z"/><path d="M17 5h2a2 2 0 0 1 0 4h-2M7 5H5a2 2 0 0 0 0 4h2"/>',
        'medical' => '<rect x="3" y="3" width="18" height="18" rx="5"/><path d="M12 8v8M8 12h8"/>',
        'swap'    => '<path d="M7 4 3 8l4 4"/><path d="M3 8h13a4 4 0 0 1 4 4"/><path d="m17 20 4-4-4-4"/><path d="M21 16H8a4 4 0 0 1-4-4"/>',
        'ticket'  => '<path d="M4 7a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2v2a2 2 0 0 0 0 4v2a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2v-2a2 2 0 0 0 0-4z"/><path d="M14 5v12" stroke-dasharray="2 2"/>',
        'chart'   => '<path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/>',
    ];
    $ctaSize = $size ?? 'block';
@endphp
<a class="rb-cta rb-cta--{{ $ctaSize }}" href="{{ $href }}" @if(!empty($go)) data-rb-go="{{ $go }}" @endif>
    <span class="rb-cta__ic" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">{!! $ctaIcons[$icon] ?? $ctaIcons['chart'] !!}</svg></span>
    <span class="rb-cta__lbl">{{ $label }}</span>
    <span class="rb-cta__arr" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14M13 6l6 6-6 6"/></svg></span>
</a>
