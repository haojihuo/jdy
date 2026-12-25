{{-- 平面图里的家具线稿：按房间名认，认不出来就画一盆植物；f_t 标题 --}}
@if(preg_match('/客厅|起居|沙发/u', $f_t) === 1)
<rect x="14" y="58" width="72" height="26" rx="5"/><path d="M14 68H8v16h6M86 68h6v16h-6M38 58v26M62 58v26"/><rect x="34" y="28" width="32" height="16" rx="2"/>
@elseif(preg_match('/餐/u', $f_t) === 1)
<rect x="28" y="36" width="44" height="28" rx="3"/><rect x="34" y="22" width="12" height="9" rx="2"/><rect x="54" y="22" width="12" height="9" rx="2"/><rect x="34" y="69" width="12" height="9" rx="2"/><rect x="54" y="69" width="12" height="9" rx="2"/>
@elseif(preg_match('/卧|床|儿童/u', $f_t) === 1)
<rect x="26" y="18" width="48" height="66" rx="3"/><rect x="31" y="23" width="17" height="12" rx="3"/><rect x="52" y="23" width="17" height="12" rx="3"/><path d="M26 44h48M12 20h9v12h-9zM79 20h9v12h-9z"/>
@elseif(preg_match('/厨/u', $f_t) === 1)
<path d="M10 16h80v20H30v48H10z"/><rect x="38" y="20" width="18" height="12" rx="2"/><circle cx="68" cy="26" r="4"/><circle cx="80" cy="26" r="4"/><rect x="14" y="48" width="12" height="18" rx="2"/>
@elseif(preg_match('/卫|浴|洗/u', $f_t) === 1)
<rect x="12" y="16" width="30" height="66" rx="10"/><circle cx="27" cy="28" r="3"/><ellipse cx="70" cy="66" rx="11" ry="14"/><path d="M58 82h24"/><rect x="58" y="16" width="26" height="18" rx="5"/>
@elseif(preg_match('/书|工作|办公/u', $f_t) === 1)
<rect x="16" y="22" width="68" height="24" rx="2"/><path d="M40 30h20M44 58a10 10 0 1 0 12 0"/><path d="M12 84h76M22 76v8M34 76v8M46 76v8M58 76v8M70 76v8"/>
@elseif(preg_match('/玄关|门|鞋/u', $f_t) === 1)
<rect x="12" y="16" width="20" height="66" rx="2"/><path d="M12 38h20M12 60h20M50 78h34M56 70h10M70 70h10"/>
@else
<circle cx="50" cy="50" r="8"/><path d="M50 42c-4-12 4-20 0-26M50 58c4 12-4 20 0 26M42 50c-12 4-20-4-26 0M58 50c12-4 20 4 26 0M44 44c-10-4-12-12-18-16M56 56c10 4 12 12 18 16M56 44c4-10 12-12 16-18M44 56c-4 10-12 12-16 18"/>
@endif
