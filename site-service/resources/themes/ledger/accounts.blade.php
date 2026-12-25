{{-- 账页 · 服务：丁字账。名称写在横线上，左边做什么，右边图标或图 --}}
@php $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, 12)); @endphp
<section @class(['lg-acc', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title')
    <ul class="c{{ count($__list) > 4 ? 3 : (count($__list) === 3 ? 3 : min(2, count($__list))) }}">
      @foreach($__list as $__i => $__it)
        <li data-rv="fade">
          <h3>@include('themes::ledger._a', ['a_it' => $__it, 'a_k' => 'name'])</h3>
          <div class="t"><p>{{ $__it['desc'] ?? '' }} @include('themes::ledger._m', ['m_it' => $__it])</p>
          @if($h->img($__it['image'] ?? null))<div class="k-pic">@include('themes::_kit._img', ['k_src' => $__it['image'], 'k_alt' => $__it['image_alt'] ?? '', 'k_sizes' => '(max-width:768px) 40vw, 180px'])</div>
          @else<i>@if(($__it['icon'] ?? '') !== '')@include('sections::_shared.icon', ['ic_name' => $__it['icon']])@else{{ sprintf('%02d', $__i + 1) }}@endif</i>@endif</div>
        </li>
      @endforeach
    </ul>
  </div>
</section>
