{{-- 长桌 · 菜单：对折的菜单，中间书脊竖写标题、放一只盘子；鼠标指到哪道菜，盘子里换哪张图 --}}
@php
  $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, 12));
  $__half = (int) ceil(count($__list) / 2);
@endphp
<section @class(['lt-menu', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    <div @class(['card', 'one' => count($__list) < 2]) data-tabs="hover">
      <div class="spine">
        @if(($props['title'] ?? '') !== '')<h2 @class(['long' => mb_strlen((string) $props['title']) > 9])>{{ $props['title'] }}</h2>@endif
        @if($__list !== [])
        <div class="plate" aria-hidden="true">
          @foreach($__list as $__i => $__it)
            <div @class(['pn', 'on' => $__i === 0]) data-pane>@if($h->img($__it['image'] ?? null))@include('themes::_kit._img', ['k_src' => $__it['image'], 'k_sizes' => '260px'])@else<span>{{ mb_substr((string) ($__it['name'] ?? ''), 0, 1) }}</span>@endif</div>
          @endforeach
        </div>
        @endif
      </div>
      @foreach([array_slice($__list, 0, $__half), array_slice($__list, $__half)] as $__side => $__part)
        @if($__part !== [])
        <ul class="side{{ $__side }}">
          @foreach($__part as $__it)
            <li @class(['long' => mb_strlen((string) ($__it['desc'] ?? '')) > 12]) data-tab data-rv="fade"><h3>@include('themes::long-table._a', ['a_it' => $__it, 'a_k' => 'name'])</h3>@if(($__it['desc'] ?? '') !== '')<i aria-hidden="true"></i><p>{{ $__it['desc'] }}</p>@endif @include('themes::long-table._m', ['a_it' => $__it])</li>
          @endforeach
        </ul>
        @endif
      @endforeach
    </div>
    @if(($props['intro'] ?? '') !== '' || ($props['subtitle'] ?? '') !== '')<p class="ps">{{ $props['intro'] ?? '' }} {{ $props['subtitle'] ?? '' }}</p>@endif
  </div>
</section>
