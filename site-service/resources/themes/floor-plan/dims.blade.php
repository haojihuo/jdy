{{-- 户型 · 数据：数字标在尺寸线上 --}}
@php $__list = array_slice($props['items'] ?? [], 0, 6); @endphp
<section class="fp-dims">
  <div class="wrap">
    @include('themes::_kit._title')
    <ul>
      @foreach($__list as $__it)
        <li data-rv="fade"><div class="ln"><i aria-hidden="true"></i><b><span data-count>{{ $__it['value'] ?? '' }}</span>@if(($__it['unit'] ?? '') !== '')<sup>{{ $__it['unit'] }}</sup>@endif</b><i aria-hidden="true"></i></div><p>{{ $__it['label'] ?? '' }}</p></li>
      @endforeach
    </ul>
  </div>
</section>
