{{-- 导航：logo + 名称（站点品牌信息） --}}
@php($__logo = $h->img($site['brand']['logo'] ?? null))
<a class="s-logo" href="{{ $h->url('page:home') }}">
  @if($__logo)<img src="{{ $__logo['src'] }}" alt="{{ $site['name'] ?? '' }}" height="40">@else<i aria-hidden="true">{{ mb_substr((string) (($site['brand']['logo_text'] ?? '') !== '' ? $site['brand']['logo_text'] : ($site['short_name'] ?? ($site['name'] ?? ''))), 0, 2) }}</i>@endif
  @if(($props['show_name'] ?? true) || !$__logo)<span>{{ $site['name'] ?? '' }}</span>@endif
</a>
