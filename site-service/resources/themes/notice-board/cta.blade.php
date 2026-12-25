{{-- 公示 · 号召：值班电话，数字放到最大 --}}
@php $__ph = $site['contact']['phone'] ?? ''; $__tel = $h->tel($__ph); $__bg = $h->img($props['background_image'] ?? null); @endphp
<section @class(['nb-cta', 'pic' => $__bg])>
  @if($__bg)<div class="k-pic">@include('themes::_kit._img', ['k_src' => $props['background_image'], 'k_n' => 1, 'k_kind' => 'wide', 'k_sizes' => '(max-width:900px) 100vw, 50vw'])</div>@endif
  <div class="wrap"><div class="tx"><h2>{{ $props['title'] ?? '' }}</h2>
    @if($__tel)<a class="num" href="{{ $__tel }}">{{ $__ph }}</a>@endif
    @if(($props['subtitle'] ?? '') !== '')<p>{{ $props['subtitle'] }}</p>@endif
    @include('themes::_kit._btn', ['k_btn' => $props['button'] ?? [], 'k_cls' => 'btn'])</div></div>
</section>
