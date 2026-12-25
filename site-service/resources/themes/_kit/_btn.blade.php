{{-- 按钮：k_btn {text, link}、k_cls 样式类 --}}
@php $__kh = $h->url($k_btn['link'] ?? null); @endphp
@if(($k_btn['text'] ?? '') !== '' && $__kh)<a class="{{ $k_cls ?? 'btn' }}" href="{{ $__kh }}" @if($h->isExternal($__kh)) target="_blank" rel="noopener" @endif><span>{{ $k_btn['text'] }}</span><svg class="k-arr" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 12h15M13 6l6 6-6 6"/></svg></a>@endif
