{{-- 发布 · css 画的软件界面：ui_k 取 0 日历格 / 1 名单 / 2 看板。纯装饰，不写字 --}}
@php $ui_k = (int) ($ui_k ?? 0) % 3; @endphp
<div class="rn-ui u{{ $ui_k }}" aria-hidden="true">
  <div class="sd"><b></b>@for($__u = 0; $__u < 6; $__u++)<i></i>@endfor</div>
  <div class="mn">
    <div class="hd"><b></b><i></i><em></em></div>
    @if($ui_k === 0)<div class="cal">@for($__u = 0; $__u < 35; $__u++)<span>@if(in_array($__u % 11, [1, 4, 6, 9], true))<i class="q{{ $__u % 4 }}"></i>@endif</span>@endfor</div>
    @elseif($ui_k === 1)<div class="rows">@for($__u = 0; $__u < 7; $__u++)<p><i></i><b style="width:{{ [22, 30, 18, 26, 24, 32, 20][$__u] }}%"></b><s></s><em class="q{{ $__u % 3 }}"></em></p>@endfor</div>
    @else<div class="kan">@foreach([3, 2, 4, 1] as $__c)<div><b></b>@for($__u = 0; $__u < $__c; $__u++)<p class="q{{ ($__u + $__c) % 4 }}"><i></i><s></s></p>@endfor</div>@endforeach</div>@endif
  </div>
</div>
