{{-- 起伏 · 数据：高高低低的几根柱子，数字写在柱子里 --}}
@php $__list = array_slice($props['items'] ?? [], 0, 6); @endphp
<section class="bp-bars">
  <div class="wrap">
    @include('themes::_kit._title')
    <ul style="--n:{{ max(1, count($__list)) }}">
      @foreach($__list as $__it)
        @php $__l = mb_strlen((string) ($__it['value'] ?? '')); @endphp
        <li data-rv><p>{{ $__it['label'] ?? '' }}</p><b @class(['m' => $__l > 3, 's' => $__l > 5])><span data-count>{{ $__it['value'] ?? '' }}</span>@if(($__it['unit'] ?? '') !== '')<sup>{{ $__it['unit'] }}</sup>@endif</b></li>
      @endforeach
    </ul>
  </div>
</section>
