{{-- 总图 · 业态：整幅的大卡片，往下滚时一张压住一张 --}}
@php $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, 12)); $__any = array_filter($__list, fn ($x) => $h->img($x['image'] ?? null) !== null) !== []; @endphp
<section @class(['mp-stack', 'np' => !$__any, 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">@include('themes::_kit._title')</div>
  <ol>
    @foreach($__list as $__i => $__it)
      <li style="--i:{{ $__i }}">
        <div class="tx"><i aria-hidden="true">{{ sprintf('%02d', $__i + 1) }}</i><div><h3>@include('themes::masterplan._a', ['a_it' => $__it, 'a_k' => 'name'])</h3>@if(($__it['desc'] ?? '') !== '')<p>{{ $__it['desc'] }}</p>@endif @include('themes::masterplan._m', ['m_it' => $__it])</div></div>
        @if($__any)<div class="k-pic k-zoom">@include('themes::_kit._img', ['k_src' => $__it['image'] ?? null, 'k_kind' => 'wide', 'k_alt' => $__it['image_alt'] ?? '', 'k_sizes' => '(max-width:768px) 100vw, 860px', 'k_n' => $__i])</div>@endif
      </li>
    @endforeach
  </ol>
</section>
