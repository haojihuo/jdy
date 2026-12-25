{{-- 公示 · 办事：两列大行，字大、整行可点 --}}
@php $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, 12)); @endphp
<section @class(['nb-guide', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title')
    <ul @class(['one' => count($__list) < 2, 'odd' => count($__list) % 2 === 1])>
      @foreach($__list as $__i => $__it)
        @php $__pic = $h->img($__it['image'] ?? null); $__ico = !$__pic && ($__it['icon'] ?? '') !== ''; @endphp
        <li @class(['pi' => $__pic, 'ic' => $__ico])>
          @if($__pic)<div class="k-pic">@include('themes::_kit._img', ['k_src' => $__it['image'], 'k_alt' => $__it['image_alt'] ?? '', 'k_sizes' => '(max-width:768px) 100vw, 200px'])</div>
          @elseif($__ico)<i>@include('sections::_shared.icon', ['ic_name' => $__it['icon']])</i>@endif
          <div><h3>@include('themes::notice-board._a', ['a_it' => $__it, 'a_k' => 'name'])</h3>@if(($__it['desc'] ?? '') !== '')<p>{{ $__it['desc'] }}</p>@endif @include('themes::notice-board._m', ['m_it' => $__it])</div>
        </li>
      @endforeach
    </ul>
  </div>
</section>
