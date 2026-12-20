{{-- 团队 · 人员卡片 --}}
@php
  $__list = array_slice($props['items'] ?? [], 0, 24);
  $__n = max(2, min(5, (int) ($props['per_row'] ?? 4)));
@endphp
<section @class(['s-team', 'v-cards', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('sections::_shared.title', ['t_title' => $props['title'] ?? '', 't_sub' => $props['subtitle'] ?? '', 't_intro' => $props['intro'] ?? ''])
    <ul class="s-team-grid" style="--n:{{ $__n }}">
      @foreach($__list as $__it)
        <li class="s-member">
          <div class="pic">@include('sections::_shared.img', ['i_src' => $__it['photo'] ?? null, 'i_alt' => $__it['name'] ?? '', 'i_sizes' => '(max-width:768px) 50vw, 260px', 'i_cls' => '', 'i_label' => mb_substr((string) ($__it['name'] ?? ''), 0, 1), 'i_eager' => false])</div>
          <h3>{{ $__it['name'] ?? '' }}</h3>
          @if(($__it['role'] ?? '') !== '')<span class="role">{{ $__it['role'] }}</span>@endif
          @if(($__it['bio'] ?? '') !== '')<p>{{ $__it['bio'] }}</p>@endif
        </li>
      @endforeach
    </ul>
  </div>
</section>
