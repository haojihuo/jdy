{{-- 发展历程 · 横向（节点多时可左右滑动） --}}
@php($__list = array_slice($props['items'] ?? [], 0, 30))
<section @class(['s-tl', 'v-horizontal', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('sections::_shared.title', ['t_title' => $props['title'] ?? '', 't_sub' => $props['subtitle'] ?? '', 't_intro' => $props['intro'] ?? ''])
    <div class="hs" data-hs>
      <button class="hs-btn prev" type="button" aria-label="向左滚动">‹</button>
      <ol class="hs-track s-tl-h" tabindex="0" aria-label="{{ $props['title'] ?? '发展历程' }}">
        @foreach($__list as $__it)
          <li>
            <span class="yr">{{ $__it['year'] ?? '' }}</span>
            <i class="dot" aria-hidden="true"></i>
            <h3>{{ $__it['title'] ?? '' }}</h3>
            @if(($__it['desc'] ?? '') !== '')<p>{{ $__it['desc'] }}</p>@endif
          </li>
        @endforeach
      </ol>
      <button class="hs-btn next" type="button" aria-label="向右滚动">›</button>
    </div>
  </div>
</section>
