{{-- 晨诊 · 科室：一整块楼层索引，格子之间只用细线 --}}
@php $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, 12)); @endphp
<section @class(['mc-dept', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    <div class="hd" data-rv>
      @if(($props['title'] ?? '') !== '')<h2>{{ $props['title'] }}</h2>@endif
      @if(($props['subtitle'] ?? '') !== '')<p class="st">{{ $props['subtitle'] }}</p>@endif
      @if(($props['intro'] ?? '') !== '')<p>{{ $props['intro'] }}</p>@endif
    </div>
    <ul style="--n:{{ count($__list) > 4 ? (count($__list) % 4 === 0 || count($__list) > 9 ? 4 : 3) : max(1, count($__list)) }}">
      @foreach($__list as $__i => $__it)
        <li data-rv>
          @if($h->img($__it['image'] ?? null))<div class="k-pic">@include('themes::_kit._img', ['k_src' => $__it['image'], 'k_alt' => $__it['image_alt'] ?? '', 'k_sizes' => '(max-width:768px) 60px, 300px'])</div>
          @else<i class="ic">@include('sections::_shared.icon', ['ic_name' => ($__it['icon'] ?? '') !== '' ? $__it['icon'] : 'heart'])</i>@endif
          <div><h3>@include('themes::morning-clinic._a', ['a_it' => $__it, 'a_k' => 'name'])</h3>
          @if(($__it['desc'] ?? '') !== '')<p>{{ $__it['desc'] }}</p>@endif @include('themes::morning-clinic._m', ['m_it' => $__it])</div>
        </li>
      @endforeach
    </ul>
  </div>
</section>
