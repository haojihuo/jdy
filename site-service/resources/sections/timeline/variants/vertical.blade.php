{{-- 发展历程 · 竖向（电脑端左右交错，手机端单侧） --}}
@php($__list = array_slice($props['items'] ?? [], 0, 30))
<section @class(['s-tl', 'v-vertical', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('sections::_shared.title', ['t_title' => $props['title'] ?? '', 't_sub' => $props['subtitle'] ?? '', 't_intro' => $props['intro'] ?? ''])
    <ol class="s-tl-v">
      @foreach($__list as $__it)
        <li>
          <div class="card">
            <span class="yr">{{ $__it['year'] ?? '' }}</span>
            <h3>{{ $__it['title'] ?? '' }}</h3>
            @if(($__it['desc'] ?? '') !== '')<p>{{ $__it['desc'] }}</p>@endif
          </div>
        </li>
      @endforeach
    </ol>
  </div>
</section>
