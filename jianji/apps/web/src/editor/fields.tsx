import { useEffect, useRef, useState, type ReactNode } from 'react';

export function Field({ label, children, hint, htmlFor }: { label: string; children: ReactNode; hint?: ReactNode; htmlFor?: string }) {
  return (
    <div className="fld">
      <label htmlFor={htmlFor}>{label}</label>
      {children}
      {hint && <div className="hint">{hint}</div>}
    </div>
  );
}

/** 数字输入：聚焦时保留用户正在输入的文本，失焦或回车时规范化 */
export function NumInput(props: { id?: string; value: number; onChange: (v: number) => void; step?: number; min?: number; max?: number; digits?: number; disabled?: boolean }) {
  const { value, onChange, step = 1, min = -Infinity, max = Infinity, digits = 2 } = props;
  const fmt = (v: number) => String(Math.round(v * 10 ** digits) / 10 ** digits);
  const [text, setText] = useState(fmt(value));
  const focused = useRef(false);
  useEffect(() => {
    if (!focused.current) setText(fmt(value));
  }, [value]);
  const commit = (s: string) => {
    const n = Number(s);
    if (s.trim() !== '' && Number.isFinite(n)) onChange(Math.min(max, Math.max(min, n)));
  };
  return (
    <input
      id={props.id}
      type="number"
      step={step}
      min={Number.isFinite(min) ? min : undefined}
      max={Number.isFinite(max) ? max : undefined}
      value={text}
      disabled={props.disabled}
      onFocus={() => (focused.current = true)}
      onBlur={() => {
        focused.current = false;
        setText(fmt(value));
      }}
      onChange={(e) => {
        setText(e.target.value);
        commit(e.target.value);
      }}
      onKeyDown={(e) => {
        if (e.key === 'Enter') (e.target as HTMLInputElement).blur();
      }}
    />
  );
}

/** 颜色 + 透明度，输出 #RRGGBB 或 #RRGGBBAA */
export function ColorInput({ id, value, onChange, alpha = false, disabled }: { id?: string; value: string; onChange: (v: string) => void; alpha?: boolean; disabled?: boolean }) {
  const rgb = value.slice(0, 7);
  const a = value.length === 9 ? parseInt(value.slice(7, 9), 16) / 255 : 1;
  const set = (c: string, al: number) => {
    const hex = Math.round(Math.max(0, Math.min(1, al)) * 255)
      .toString(16)
      .padStart(2, '0');
    onChange(alpha && hex !== 'ff' ? `${c}${hex}` : c);
  };
  return (
    <div className="colorin">
      <input id={id} type="color" value={rgb} disabled={disabled} onChange={(e) => set(e.target.value, a)} />
      <span className="mono">{rgb.toUpperCase()}</span>
      {alpha && (
        <input
          type="range"
          min={0}
          max={100}
          value={Math.round(a * 100)}
          disabled={disabled}
          title={`不透明度 ${Math.round(a * 100)}%`}
          onChange={(e) => set(rgb, Number(e.target.value) / 100)}
        />
      )}
    </div>
  );
}

export function Toggle({ checked, onChange, label, disabled, id }: { checked: boolean; onChange: (v: boolean) => void; label: string; disabled?: boolean; id?: string }) {
  return (
    <label className="toggle">
      <input id={id} type="checkbox" checked={checked} disabled={disabled} onChange={(e) => onChange(e.target.checked)} /> {label}
    </label>
  );
}
