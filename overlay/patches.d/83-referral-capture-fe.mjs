/**
 * 83-referral-capture-fe.mjs —— PR2 包（服务商推广：注册 → 建企业链路）的上游锚点补丁。
 * 契约 product/19（D3、D7、§2），方案 product/18 §2.2；交接单 product/promo-handoff/PR2.md。
 *
 * 功能都在 overlay 新文件里，这里只做「挂上去」：
 *   newcube/backend/bootstrap/providers.php        +1 行：注册网关 Jdy2ReferralServiceProvider（Jdy2ReferralCapture 中间件 + spool 重投命令）
 *   vueweb/src/views/login/modules/register.vue    3 处：注册接口换成 /auth/sms/register（带 ref_ticket）；验证码换成 scene=register 的新接口；
 *                                                  标题下挂「由 XX 邀请」横幅（jdy2-referral-banner.vue，同时把 ?t= 存进 localStorage）
 *   vueweb/src/service/api/auth.ts                  2 处：建企业请求带上 ref_ticket（localStorage / cookie 里的推广票据，没有就不带）
 * 上游老注册入口 /auth/register、/auth/sms/send(scene=register) 由网关守卫常关（会读 SMS_FIXED_CODE），所以 PC 必须换到新入口。
 * marker 一律 `jdy2-pr2:` 前缀；幂等（marker 在即跳过）。
 */
export default function referralCapturePatches({ newcube, vueweb, path, patch, patchReplaceAll }) {
  if (newcube) {
    patch({
      file: path.join(newcube, 'backend', 'bootstrap/providers.php'),
      marker: 'jdy2-pr2: referral provider',
      anchor: 'App\\Providers\\AppServiceProvider::class,',
      insert: '\n    App\\Providers\\Jdy2ReferralServiceProvider::class, // jdy2-pr2: referral provider',
    });
  }

  if (!vueweb) return;
  const register = path.join(vueweb, 'src/views/login/modules/register.vue');
  const authApi = path.join(vueweb, 'src/service/api/auth.ts');

  // ---------- 注册面板 ----------
  patchReplaceAll({
    file: register,
    marker: 'jdy2-pr2: register api',
    search: "import { fetchAuthRegister } from '@/service/api/auth';",
    replacement:
      "import { fetchJdy2Register as fetchAuthRegister } from '@/service/api/jdy2-register'; // jdy2-pr2: register api\n" +
      "import Jdy2ReferralBanner from './jdy2-referral-banner.vue';",
    expect: 1,
  });
  patchReplaceAll({
    file: register,
    marker: 'jdy2-pr2: register captcha',
    search: "import { useCaptcha } from '@/hooks/business/captcha';",
    replacement:
      "import { useJdy2RegisterCaptcha as useCaptcha } from '@/hooks/business/jdy2-register-captcha'; // jdy2-pr2: register captcha",
    expect: 1,
  });
  patch({
    file: register,
    marker: 'jdy2-pr2: banner',
    anchor: '<h2 class="register-panel__title">注册</h2>',
    insert: '\n    <!-- jdy2-pr2: banner -->\n    <Jdy2ReferralBanner />',
  });

  // ---------- 建企业请求带推广票据 ----------
  patch({
    file: authApi,
    marker: 'jdy2-pr2: ref ticket import',
    anchor: "import { getAuthorization } from '../request/shared';",
    insert: "\nimport { getRefTicket } from '@/utils/jdy2-ref-ticket'; // jdy2-pr2: ref ticket import",
  });
  patchReplaceAll({
    file: authApi,
    marker: 'jdy2-pr2: create enterprise ref ticket',
    // search 要在打完之后消失（patchReplaceAll 靠「marker 在且 search 不在」判断已打过）
    search: '      plan_id: payload.plan_id,\n    },\n  );',
    replacement:
      '      plan_id: payload.plan_id,\n' +
      '      ref_ticket: getRefTicket() || undefined, // jdy2-pr2: create enterprise ref ticket\n' +
      '    },\n  );',
    expect: 1,
  });
}
