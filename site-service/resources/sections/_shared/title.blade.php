{{-- 区块标题（共用）。参数：t_title 标题、t_sub 英文副标题、t_intro 导语、t_tag 标题标签（默认 h2） --}}
@if(($t_title ?? '') !== '' || ($t_sub ?? '') !== '' || ($t_intro ?? '') !== '')
<div class="s-title">
  @if(($t_title ?? '') !== '')<h2>{{ $t_title }}</h2>@endif
  @if(($t_sub ?? '') !== '')<small>{{ $t_sub }}</small>@endif
  @if(($t_intro ?? '') !== '')<p>{{ $t_intro }}</p>@endif
</div>
@endif
