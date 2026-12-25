{{-- 总图 · 入驻单位：楼下大堂的水牌，一行一家 --}}
@php $__list = array_slice($props['items'] ?? [], 0, 48); @endphp
<section @class(['mp-ten', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title')
    <ul>@foreach($__list as $__it)@php $__u = $h->url($__it['link'] ?? null); @endphp<li>@if($__u)<a href="{{ $__u }}" @if($h->isExternal($__u)) target="_blank" rel="noopener" @endif>@endif @if($h->img($__it['logo'] ?? null))<span class="lg">@include('themes::_kit._img', ['k_src' => $__it['logo'], 'k_alt' => '', 'k_sizes' => '120px'])</span>@endif<span>{{ $__it['name'] ?? '' }}</span>@if($__u)</a>@endif</li>@endforeach</ul>
  </div>
</section>
