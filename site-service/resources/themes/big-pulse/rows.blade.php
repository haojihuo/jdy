{{-- 起伏 · 服务：上面一条斜着跑的走马灯，下面一行一个大字，鼠标经过整行变色 --}}
@php
  $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, 12));
  $__names = array_filter(array_map(fn ($x) => (string) ($x['name'] ?? ''), $__list));
  $__rep = max(1, (int) ceil(30 / max(1, mb_strlen(implode('', $__names)))));
@endphp
<section class="bp-rows">
  @if(count($__names) > 1)
  <div class="mq" aria-hidden="true"><div class="run">@for($__k = 0; $__k < 2; $__k++)<p>@for($__r = 0; $__r < $__rep; $__r++)@foreach($__names as $__j => $__t)<span @class(['o' => ($__j + $__r) % 2])>{{ $__t }}</span>@endforeach @endfor</p>@endfor</div></div>
  @endif
  <div class="wrap">@include('themes::_kit._title')</div>
  <ul>
    @foreach($__list as $__i => $__it)
      <li data-rv="{{ $__i % 2 ? 'right' : 'left' }}">
        <div class="wrap">
          <h3 @class(['m' => mb_strlen((string) ($__it['name'] ?? '')) > 6, 's' => mb_strlen((string) ($__it['name'] ?? '')) > 11])>@include('themes::big-pulse._a', ['a_it' => $__it, 'a_k' => 'name'])</h3>
          <div class="ds"><p>{{ $__it['desc'] ?? '' }}</p>@include('themes::big-pulse._m', ['a_it' => $__it])</div>
          @if($h->img($__it['image'] ?? null))<div class="k-pic">@include('themes::_kit._img', ['k_src' => $__it['image'], 'k_kind' => 'wide', 'k_alt' => $__it['image_alt'] ?? '', 'k_sizes' => '(max-width:768px) 40vw, 300px'])</div>@endif
        </div>
      </li>
    @endforeach
  </ul>
</section>
