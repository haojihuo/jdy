{{-- 胶片 · 数据：取景框里排一行数字 --}}
@php $__list = array_slice($props['items'] ?? [], 0, 6); @endphp
<section class="fs-find">
  <div class="wrap">
    @include('themes::_kit._title')
    <div class="vf"><ul>
      @foreach($__list as $__it)
        <li data-rv="fade"><b><span data-count>{{ $__it['value'] ?? '' }}</span>@if(($__it['unit'] ?? '') !== '')<sup>{{ $__it['unit'] }}</sup>@endif</b><p>{{ $__it['label'] ?? '' }}</p></li>
      @endforeach
    </ul></div>
  </div>
</section>
