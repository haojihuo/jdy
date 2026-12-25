{{-- 区块标题：读区块自己的 title / subtitle / intro；k_more 右侧「更多」按钮 --}}
@if(($props['title'] ?? '') !== '' || ($props['subtitle'] ?? '') !== '' || ($props['intro'] ?? '') !== '')
<div class="s-title k-title" data-rv>
  <div>
    @if(($props['subtitle'] ?? '') !== '')<small>{{ $props['subtitle'] }}</small>@endif
    @if(($props['title'] ?? '') !== '')<h2>{{ $props['title'] }}</h2>@endif
  </div>
  @if(($props['intro'] ?? '') !== '')<p>{{ $props['intro'] }}</p>@endif
  @if(!empty($k_more))@include('themes::_kit._btn', ['k_btn' => $k_more, 'k_cls' => 'k-link'])@endif
</div>
@endif
