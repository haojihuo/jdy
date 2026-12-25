{{-- 手画线条：ik 取 ring 圈 / wave 波浪线。滚动或加载时像用笔画出来 --}}
@if($ik === 'ring')<svg class="bb-ink ring" viewBox="0 0 300 100" preserveAspectRatio="none" aria-hidden="true"><path pathLength="1" d="M206 9C120 -4 14 12 8 50c-6 36 96 46 168 42 70-4 122-22 116-50C286 12 190 2 84 14"/></svg>
@else<svg class="bb-ink wave" viewBox="0 0 300 14" preserveAspectRatio="none" aria-hidden="true"><path pathLength="1" d="M3 9C40 2 74 12 112 7s74-6 108 0 52 3 77-1"/></svg>@endif
