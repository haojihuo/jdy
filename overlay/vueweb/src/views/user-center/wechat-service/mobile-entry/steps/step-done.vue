<script setup lang="ts">
import { ref } from 'vue';
import { CircleCheckFilled } from '@element-plus/icons-vue';
import { ElMessage } from 'element-plus';
import { copyWithTip, downloadQrPoster } from '@/components/mobile-entry/h5-entry';
import type { WeixinBindDto } from '@/service/api/weixin-bind';

defineOptions({ name: 'BindStepDone' });

const props = defineProps<{ bind: WeixinBindDto }>();
const emit = defineEmits<{ exit: [] }>();

const NOTICE =
  '公司手机办公可以从公众号进了：打开公众号，点底部菜单。第一次要输一次手机号和密码，之后点开就自动登录。';
const working = ref(false);

async function download() {
  if (working.value) return;
  working.value = true;
  try {
    await downloadQrPoster(props.bind.h5_url, props.bind.company_name ?? '');
  } catch {
    ElMessage.error('图片没有生成，请换个浏览器再试');
  } finally {
    working.value = false;
  }
}
</script>

<template>
  <section class="wxb-done" data-test="bind-done">
    <ElIcon class="wxb-done__icon"><CircleCheckFilled /></ElIcon>
    <h3>公众号绑好了</h3>
    <p class="wxb-done__lead">员工打开你们的公众号，点底部菜单就能办公。</p>

    <div class="wxb-done__box">
      <p class="wxb-done__strong">提醒员工：第一次从公众号进入，要输一次手机号和密码，之后自动登录。</p>
      <p>这段话可以直接发到员工群：</p>
      <blockquote>{{ NOTICE }}</blockquote>
      <ElButton type="primary" plain data-test="copy-notice" @click="copyWithTip(NOTICE)">
        复制这段话
      </ElButton>
    </div>

    <div class="wxb-done__actions">
      <ElButton type="primary" size="large" data-test="primary" @click="emit('exit')">完成</ElButton>
      <ElButton size="large" :loading="working" @click="download">下载二维码图片</ElButton>
    </div>
  </section>
</template>
