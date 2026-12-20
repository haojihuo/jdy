{{-- 图片（共用）：合法图片输出 <img>（含 srcset/懒加载），否则输出主题渐变占位块。
     参数：i_src 图片（字符串或 {src,srcset,width,height}）、i_alt 替代文字、i_sizes、i_cls 附加类（模板内写死）、i_label 占位文字、i_eager 首屏图不懒加载 --}}
@php($__im = $h->img($i_src ?? null))
@if($__im)
<img class="s-pic {{ $i_cls ?? '' }}" src="{{ $__im['src'] }}"@if($__im['srcset']) srcset="{{ $__im['srcset'] }}" sizes="{{ $i_sizes ?? '100vw' }}"@endif alt="{{ $i_alt ?? '' }}"@if($__im['width'] && $__im['height']) width="{{ (int) $__im['width'] }}" height="{{ (int) $__im['height'] }}"@endif @if(!empty($i_eager))fetchpriority="high"@else loading="lazy"@endif decoding="async">
@else
<div class="s-img {{ $i_cls ?? '' }}"@if(($i_alt ?? '') !== '') role="img" aria-label="{{ $i_alt }}"@else aria-hidden="true"@endif><span>{{ $i_label ?? '' }}</span></div>
@endif
