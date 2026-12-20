<script setup lang="ts">
import { computed } from 'vue';
import type { Question } from '../../types';

/** 联系方式：按 props.fields 渲染表单项，值 {name, phone, email, company} */
const props = defineProps<{ q: Question; modelValue: Record<string, string> | undefined }>();
const emit = defineEmits<{ (e: 'update:modelValue', v: Record<string, string> | undefined): void }>();

const META: Record<string, { label: string; placeholder: string; type: string; inputmode: string; maxlength: number }> = {
  name: { label: '姓名', placeholder: '请输入姓名', type: 'text', inputmode: 'text', maxlength: 50 },
  phone: { label: '手机号', placeholder: '请输入 11 位手机号', type: 'tel', inputmode: 'tel', maxlength: 11 },
  email: { label: '邮箱', placeholder: 'name@example.com', type: 'email', inputmode: 'email', maxlength: 100 },
  company: { label: '单位', placeholder: '请输入单位名称', type: 'text', inputmode: 'text', maxlength: 100 },
};

const fields = computed<string[]>(() => (Array.isArray(props.q.props?.fields) && props.q.props.fields.length ? props.q.props.fields : ['name', 'phone']));
const val = computed(() => props.modelValue ?? {});

function set(f: string, v: string) {
  const next = { ...val.value, [f]: v };
  if (!v) delete next[f];
  emit('update:modelValue', Object.keys(next).length ? next : undefined);
}
</script>

<template>
  <div class="contact">
    <label v-for="f in fields" :key="f" class="contact__field">
      <span class="contact__label">{{ META[f]?.label ?? f }}</span>
      <input
        :type="META[f]?.type ?? 'text'"
        :inputmode="(META[f]?.inputmode ?? 'text') as any"
        :maxlength="META[f]?.maxlength ?? 100"
        :placeholder="META[f]?.placeholder ?? ''"
        :value="val[f] ?? ''"
        autocomplete="off"
        @input="set(f, ($event.target as HTMLInputElement).value)"
      />
    </label>
  </div>
</template>

<style scoped>
.contact {
  display: flex;
  flex-direction: column;
  gap: 10px;
}
.contact__field {
  display: flex;
  align-items: center;
  gap: 10px;
}
.contact__label {
  flex-shrink: 0;
  width: 56px;
  font-size: 14.5px;
  color: var(--text-2);
}
</style>
