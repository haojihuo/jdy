{{-- 服务/业务宫格 · 左图右文 --}}
@php
  $__list = array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, 12);
  $__lt = (string) ($props['link_text'] ?? '');
@endphp
<section @class(['s-svc', 'v-side', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('sections::_shared.title', ['t_title' => $props['title'] ?? '', 't_sub' => $props['subtitle'] ?? '', 't_intro' => $props['intro'] ?? ''])
    <ul class="s-svc-side">
      @foreach($__list as $__it)
        @php($__u = $h->url($__it['url'] ?? ($__it['link'] ?? null)))
        <li class="s-svc-item">
          <div class="pic">@include('sections::_shared.img', ['i_src' => $__it['image'] ?? null, 'i_alt' => $__it['image_alt'] ?? ($__it['name'] ?? ''), 'i_sizes' => '(max-width:768px) 40vw, 220px', 'i_cls' => '', 'i_label' => $__it['name'] ?? '', 'i_eager' => false])</div>
          <div class="tx">
            <h3>{{ $__it['name'] ?? '' }}</h3>
            @if(($__it['desc'] ?? '') !== '')<p>{{ $__it['desc'] }}</p>@endif
            @if($__u && $__lt !== '')<a class="lk" href="{{ $__u }}" @if($h->isExternal($__u)) target="_blank" rel="noopener" @endif>{{ $__lt }} <span aria-hidden="true">→</span><span class="sr-only">{{ $__it['name'] ?? '' }}</span></a>@endif
          </div>
        </li>
      @endforeach
    </ul>
  </div>
</section>
