{{-- 首屏标题：最后半句单独包起来，外面画一个圈；读屏软件读整句 --}}
@php
  $__t = (string) ($hd_t ?? '');
  $__cut = max((int) mb_strrpos($__t, '，'), (int) mb_strrpos($__t, '：'));
  $__a = $__cut > 0 && $__cut < mb_strlen($__t) - 1 ? mb_substr($__t, 0, $__cut + 1) : '';
  $__b = $__a === '' ? $__t : mb_substr($__t, $__cut + 1);
  $__ring = $__a !== '' && mb_strlen($__b) <= 9;
@endphp
@if($__ring)<span aria-hidden="true">{{ $__a }}<em>{{ $__b }}@include('themes::blackboard._ink', ['ik' => 'ring'])</em></span><span class="sr-only">{{ $__t }}</span>@else{{ $__t }}@endif
