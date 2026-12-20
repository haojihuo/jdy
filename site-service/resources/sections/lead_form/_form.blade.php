{{-- 留言表单主体。提交到 S1 公开接口 $h->api('lead')（限流 + 蜂罐 hp 字段 + 渲染时间戳 t）；有脚本时异步提交并显示成功提示，无脚本时普通 POST。
     字段名：fields[<key>]，key 只取枚举内的值；另带 section、page 两个隐藏字段。 --}}
@php
  $__types = ['name' => ['text', 20, 'name'], 'phone' => ['tel', 30, 'tel'], 'company' => ['text', 60, 'organization'], 'email' => ['email', 80, 'email'], 'need' => ['text', 60, 'off'], 'message' => ['textarea', 1000, 'off'], 'address' => ['text', 100, 'street-address']];
  $__labels = ['name' => '姓名', 'phone' => '电话', 'company' => '公司名称', 'email' => '邮箱', 'need' => '需要的服务', 'message' => '需求描述', 'address' => '地址'];
  $__fields = [];
  foreach (array_slice($props['fields'] ?? [], 0, 8) as $__f) {
      $__k = $__f['key'] ?? null;
      if (is_string($__k) && isset($__types[$__k])) { $__fields[$__k] = $__f; }
  }
  $__sid = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($section['id'] ?? 'lead'));
  // 写不进表单（424）时给访客的联系方式：取站点「联系方式」里的电话 / 邮箱
  $__ct = $site['contact'] ?? [];
  $__ctTel = $h->tel($__ct['phone'] ?? null);
  $__ctMail = (($__ct['email'] ?? '') !== '' && filter_var($__ct['email'], FILTER_VALIDATE_EMAIL)) ? $__ct['email'] : '';
  $__ctMailSep = $__ctTel ? '，' : '：';
@endphp
@if(($site['lead_enabled'] ?? true) === false)
<p class="s-lead-off">在线留言暂未开放，请通过电话或邮件联系我们。</p>
@else
<form class="s-lead-form" action="{{ $h->api('lead') }}" method="post" data-lead>
  <input type="hidden" name="section" value="{{ $__sid }}">
  <input type="hidden" name="page" value="{{ $page['key'] ?? '' }}">
  <input type="hidden" name="t" value="{{ time() }}">
  <div class="hp" aria-hidden="true"><label>请勿填写此项<input type="text" name="hp" tabindex="-1" autocomplete="off"></label></div>
  @foreach($__fields as $__k => $__f)
    @php
      [$__t, $__max, $__ac] = $__types[$__k];
      $__lab = ($__f['label'] ?? '') !== '' ? $__f['label'] : $__labels[$__k];
      $__req = !empty($__f['required']);
    @endphp
    <label @class(['fl', 'wide' => $__t === 'textarea'])>
      <span>{{ $__lab }}@if($__req)<em aria-hidden="true">*</em>@endif</span>
      @if($__t === 'textarea')
        <textarea name="fields[{{ $__k }}]" maxlength="{{ $__max }}" rows="4" placeholder="{{ $__f['placeholder'] ?? '' }}" @if($__req) required @endif></textarea>
      @else
        <input type="{{ $__t }}" name="fields[{{ $__k }}]" maxlength="{{ $__max }}" autocomplete="{{ $__ac }}" placeholder="{{ $__f['placeholder'] ?? '' }}" @if($__req) required @endif>
      @endif
      <small class="fe" data-fe="{{ $__k }}" hidden role="alert"></small>
    </label>
  @endforeach
  <p class="err wide" data-err hidden role="alert">提交没有成功，请稍后再试，或直接电话联系我们。</p>
  <p class="err wide" data-fail hidden role="alert">提交没成功，请直接电话联系我们@if($__ctTel)：<a href="{{ $__ctTel }}">{{ (string) $__ct['phone'] }}</a>@endif{{ '' }}@if($__ctMail !== ''){{ $__ctMailSep }}邮箱 <a href="mailto:{{ $__ctMail }}">{{ $__ctMail }}</a>@endif{{ '' }}。您填的内容还保留在表单里。</p>
  <button type="submit" class="btn btn-p wide">{{ ($props['submit_text'] ?? '') !== '' ? $props['submit_text'] : '提交' }}</button>
  @if(($props['note'] ?? '') !== '')<p class="note wide">{{ $props['note'] }}</p>@endif
</form>
<div class="s-lead-ok" data-ok hidden role="status">@include('sections::_shared.icon', ['ic_name' => 'check']) {{ ($props['success_text'] ?? '') !== '' ? $props['success_text'] : '提交成功，我们会尽快与您联系。' }}</div>
@endif
