{{-- 证书单项（ct_it 证书、ct_zoom 点击放大） --}}
@php($__im = $h->img($ct_it['image'] ?? null))
<figure class="s-cert">
  @if($ct_zoom && $__im)<a class="pic" href="{{ $__im['src'] }}" data-lightbox aria-label="{{ $ct_it['title'] ?? '' }}">@else<div class="pic">@endif
    @include('sections::_shared.img', ['i_src' => $ct_it['image'] ?? null, 'i_alt' => ($ct_it['image_alt'] ?? '') !== '' ? $ct_it['image_alt'] : ($ct_it['title'] ?? ''), 'i_sizes' => '(max-width:768px) 50vw, 260px', 'i_cls' => '', 'i_label' => '证书图片', 'i_eager' => false])
  @if($ct_zoom && $__im)</a>@else</div>@endif
  <figcaption>{{ $ct_it['title'] ?? '' }}</figcaption>
</figure>
