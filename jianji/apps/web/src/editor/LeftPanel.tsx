import { AUDIO_LIBRARY, codePointLength, referencedKeys, varKeyRe, type TemplateDoc, type VariableDef } from '@zhenyin/engine';
import { useState } from 'react';
import type { AssetView } from '../api';
import { Field, NumInput, Toggle } from './fields';
import { TYPE_ICON, newVariable, renameVariable } from './model';

export type AddKind = 'text' | 'image' | 'shape' | 'sticker' | 'qrcode' | 'mosaic' | 'audio';

interface Props {
  doc: TemplateDoc;
  commit: (f: (d: TemplateDoc) => TemplateDoc, key?: string) => void;
  testValues: Record<string, string>;
  setTestValue: (k: string, v: string) => void;
  imageAssets: AssetView[];
  audioAssets: AssetView[];
  onUploadImage: () => Promise<AssetView | null>;
  onUploadAudio: () => Promise<AssetView | null>;
  selected: string | null;
  onSelect: (id: string) => void;
  onAdd: (kind: AddKind) => void;
  readOnly: boolean;
  toast: (m: string) => void;
}

const ADD_BUTTONS: { kind: AddKind; icon: string; label: string }[] = [
  { kind: 'text', icon: 'T', label: '文字' },
  { kind: 'image', icon: '▣', label: '图片' },
  { kind: 'shape', icon: '■', label: '形状' },
  { kind: 'sticker', icon: '★', label: '贴纸' },
  { kind: 'qrcode', icon: '▦', label: '二维码' },
  { kind: 'mosaic', icon: '▒', label: '打码' },
  { kind: 'audio', icon: '♪', label: '音频' },
];

export function LeftPanel(p: Props) {
  const [editing, setEditing] = useState<string | null>(null);
  const used = referencedKeys(p.doc);
  const addVar = (type: 'text' | 'image' | 'audio') => {
    const v = newVariable(p.doc, type);
    p.commit((d) => ({ ...d, variables: [...d.variables, v] }));
    setEditing(v.key);
  };
  return (
    <aside className="ed-left">
      <fieldset disabled={p.readOnly} className="plain">
        <div className="pnl">
          <div className="pnl-h">添加</div>
          <div className="addrow grid">
            {ADD_BUTTONS.map((b) => (
              <button key={b.kind} className="addbtn" data-testid={`add-${b.kind}`} onClick={() => p.onAdd(b.kind)}>
                <b>{b.icon}</b>
                {b.label}
              </button>
            ))}
          </div>
        </div>
        <div className="pnl">
          <div className="pnl-h">
            <span>变量与测试数据</span>
            <span className="pnl-actions">
              <button className="lnk" data-testid="add-var-text" onClick={() => addVar('text')}>+文本</button>
              <button className="lnk" onClick={() => addVar('image')}>+图片</button>
              <button className="lnk" data-testid="add-var-audio" onClick={() => addVar('audio')}>+音频</button>
            </span>
          </div>
          {p.doc.variables.length === 0 && <div className="empty">还没有变量。变量是出片时由调用方传入的内容，例如标题、价格、Logo。</div>}
          {p.doc.variables.map((v) => (
            <VarCard
              key={v.key}
              v={v}
              used={used.has(v.key)}
              editing={editing === v.key}
              setEditing={(on) => setEditing(on ? v.key : null)}
              {...p}
              onRename={(to) => {
                if (to === v.key) return true;
                if (!varKeyRe.test(to)) {
                  p.toast('变量名只能用小写字母、数字、下划线，且以字母开头');
                  return false;
                }
                if (p.doc.variables.some((x) => x.key === to)) {
                  p.toast(`变量名 ${to} 已存在`);
                  return false;
                }
                p.commit((d) => renameVariable(d, v.key, to));
                p.setTestValue(to, p.testValues[v.key] ?? '');
                setEditing(to);
                return true;
              }}
            />
          ))}
        </div>
      </fieldset>
      <div className="pnl">
        <div className="pnl-h">图层（上方的在最上层）</div>
        <div className="layer-list">
          {[...p.doc.layers].reverse().map((l) => (
            <div key={l.id} className={`li${l.id === p.selected ? ' on' : ''}`} onClick={() => p.onSelect(l.id)}>
              <span className="ic">{TYPE_ICON[l.type]}</span>
              <span className="nm">{l.name}</span>
              {l.sfx && <span className="tag" title="出现时有音效">♪</span>}
            </div>
          ))}
          {p.doc.audio.tracks.map((a) => (
            <div key={a.id} className={`li audio${a.id === p.selected ? ' on' : ''}`} onClick={() => p.onSelect(a.id)}>
              <span className="ic">♪</span>
              <span className="nm">{a.name}</span>
            </div>
          ))}
        </div>
      </div>
    </aside>
  );
}

function VarCard(p: Props & { v: VariableDef; used: boolean; editing: boolean; setEditing: (on: boolean) => void; onRename: (to: string) => boolean }) {
  const { v } = p;
  const [keyDraft, setKeyDraft] = useState(v.key);
  const val = p.testValues[v.key] ?? '';
  const n = codePointLength(val);
  const set = (patch: Partial<VariableDef>) => p.commit((d) => ({ ...d, variables: d.variables.map((x) => (x.key === v.key ? { ...x, ...patch } : x)) }), `var:${v.key}`);
  return (
    <div className="var" data-testid={`var-${v.key}`}>
      <div className="var-top">
        <span className="vchip">{`{{${v.key}}}`}</span>
        <span className="vtype">{v.label} · {{ text: '文本', image: '图片', audio: '音频' }[v.type]}{!p.used && ' · 未使用'}</span>
        <button className="lnk" onClick={() => p.setEditing(!p.editing)}>{p.editing ? '收起' : '设置'}</button>
      </div>
      {v.type === 'text' ? (
        <>
          <input data-testid={`test-${v.key}`} aria-label={`${v.label} 测试值`} value={val} placeholder={v.default ?? '输入测试值'} onChange={(e) => p.setTestValue(v.key, e.target.value)} />
          <div className={`cnt${n > v.max_len ? ' over' : ''}`}>
            {n} / {v.max_len}
            {n > v.max_len && ' · 超过上限，API 会返回 422'}
          </div>
        </>
      ) : v.type === 'image' ? (
        <div className="row-inline">
          <select aria-label={`${v.label} 测试图片`} value={val} onChange={(e) => p.setTestValue(v.key, e.target.value)}>
            <option value="">（选择测试图片）</option>
            {p.imageAssets.map((a) => (
              <option key={a.id} value={`asset:${a.id}`}>{a.original_name || a.id}</option>
            ))}
          </select>
          <button
            className="ebtn sm"
            onClick={async () => {
              const a = await p.onUploadImage();
              if (a) p.setTestValue(v.key, `asset:${a.id}`);
            }}
          >
            上传
          </button>
        </div>
      ) : (
        <div className="row-inline">
          <select aria-label={`${v.label} 测试音频`} value={val} onChange={(e) => p.setTestValue(v.key, e.target.value)}>
            <option value="">（选择测试音频）</option>
            <optgroup label="内置">
              {AUDIO_LIBRARY.map((a) => (
                <option key={a.id} value={`lib:${a.id}`}>{a.kind === 'bgm' ? '音乐' : '音效'} · {a.label}</option>
              ))}
            </optgroup>
            {p.audioAssets.length > 0 && (
              <optgroup label="已上传">
                {p.audioAssets.map((a) => (
                  <option key={a.id} value={`asset:${a.id}`}>{a.original_name || a.id}</option>
                ))}
              </optgroup>
            )}
          </select>
          <button
            className="ebtn sm"
            onClick={async () => {
              const a = await p.onUploadAudio();
              if (a) p.setTestValue(v.key, `asset:${a.id}`);
            }}
          >
            上传
          </button>
        </div>
      )}
      {p.editing && (
        <div className="var-edit">
          <Field label="变量名（API 传参用）">
            <input
              value={keyDraft}
              onChange={(e) => setKeyDraft(e.target.value.toLowerCase())}
              onBlur={() => {
                if (!p.onRename(keyDraft)) setKeyDraft(v.key);
              }}
              onKeyDown={(e) => e.key === 'Enter' && (e.target as HTMLInputElement).blur()}
            />
          </Field>
          <Field label="显示名称">
            <input value={v.label} maxLength={40} onChange={(e) => set({ label: e.target.value || v.key })} />
          </Field>
          <div className="row2">
            {v.type === 'text' && (
              <Field label="长度上限">
                <NumInput value={v.max_len} min={1} max={500} digits={0} onChange={(x) => set({ max_len: Math.round(x) })} />
              </Field>
            )}
            <Field label="必填">
              <Toggle label="调用时必须传" checked={v.required} onChange={(x) => set({ required: x })} />
            </Field>
          </div>
          <Field label="默认值（不传时使用）">
            <input value={v.default ?? ''} maxLength={500} placeholder="留空表示无默认值" onChange={(e) => set({ default: e.target.value === '' ? undefined : e.target.value })} />
          </Field>
          <button
            className="ebtn sm danger"
            onClick={() => {
              if (p.used) {
                p.toast(`变量 {{${v.key}}} 还在被图层使用，请先从图层里移除`);
                return;
              }
              p.commit((d) => ({ ...d, variables: d.variables.filter((x) => x.key !== v.key) }));
            }}
          >
            删除变量
          </button>
        </div>
      )}
    </div>
  );
}
