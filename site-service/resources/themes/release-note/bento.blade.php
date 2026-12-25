{{-- 发布 · 功能：大小不一的格子墙，鼠标走到哪格哪格亮一点；没图的格子里画一小块界面 --}}
@php $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, 12)); $__c = count($__list); @endphp
<section @class(['rn-bento', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title')
    <ul class="r{{ $__c % 6 }} n{{ min($__c, 7) }}" data-spot>
      @foreach($__list as $__i => $__it)
        <li data-rv class="q{{ $__i % 4 }}">
          <div class="tx"><h3>@include('themes::release-note._a', ['a_it' => $__it, 'a_k' => 'name'])</h3>@if(($__it['desc'] ?? '') !== '')<p>{{ $__it['desc'] }}</p>@endif @include('themes::release-note._m', ['m_it' => $__it])</div>
          @if($h->img($__it['image'] ?? null))<div class="k-pic">@include('themes::_kit._img', ['k_src' => $__it['image'], 'k_alt' => $__it['image_alt'] ?? '', 'k_sizes' => '(max-width:768px) 100vw, 640px'])</div>
          @else<div class="mini m{{ $__i % 4 }}" aria-hidden="true">@for($__u = 0; $__u < [14, 3, 7, 3][$__i % 4]; $__u++)<i></i>@endfor</div>@endif
        </li>
      @endforeach
    </ul>
  </div>
</section>
