<script setup lang="ts">
import { computed, watch } from 'vue';
import { CircleCheckFilled, Iphone, Link, OfficeBuilding, User } from '@element-plus/icons-vue';
import logoIcon from '@/assets/imgs/logo_icon.png';
import AvatarCropper from './components/profile/AvatarCropper.vue';
import ProfileHeader from './components/profile/ProfileHeader.vue';
import WechatBindDialog from './components/profile/WechatBindDialog.vue';
import WeixinOaBindDialog from './components/profile/WeixinOaBindDialog.vue';
import { useAvatar } from './composables/useAvatar';
import { usePersonalProfile } from './composables/usePersonalProfile';

defineOptions({ name: 'UserCenterPersonalCenter' });

interface InfoField {
  label: string;
  value: string;
  status?: 'active' | 'inactive';
}

type InfoCardTheme = 'blue' | 'green' | 'orange';

interface InfoCard {
  key: string;
  title: string;
  icon: typeof User;
  theme: InfoCardTheme;
  fields: InfoField[];
}

const {
  loading,
  bindingWechat,
  unbindingWechat,
  wechatBindDialogVisible,
  weixinOaBindDialogVisible,
  unbindingWeixinOa,
  userInfo,
  maskedPhone,
  isAccountActive,
  handleBindWechat,
  handleUnbindWechat,
  completeWechatBind,
  handleBindWeixinOa,
  handleUnbindWeixinOa,
  completeWeixinOaBind,
} = usePersonalProfile(logoIcon);

const {
  avatarUrl,
  cropperVisible,
  cropSourceUrl,
  uploading,
  fileInputRef,
  openPicker,
  onFileSelected,
  closeCropper,
  confirmCropUpload,
} = useAvatar(userInfo.avatar);

watch(avatarUrl, (url) => {
  userInfo.avatar = url;
});

watch(
  () => userInfo.avatar,
  (url) => {
    if (url && url !== avatarUrl.value) {
      avatarUrl.value = url;
    }
  },
);

const profileMeta = computed(() => [
  { icon: Iphone, label: '手机号', value: maskedPhone.value || '—' },
  { icon: OfficeBuilding, label: '所属机构', value: userInfo.organization || '—' },
]);

const infoCards = computed<InfoCard[]>(() => [
  {
    key: 'account',
    title: '账号信息',
    icon: User,
    theme: 'blue',
    fields: [{ label: '手机号', value: maskedPhone.value || '—' }],
  },
  {
    key: 'organization',
    title: '组织信息',
    icon: OfficeBuilding,
    theme: 'green',
    fields: [{ label: '所属机构', value: userInfo.organization || '—' }],
  },
  {
    key: 'status',
    title: '状态信息',
    icon: CircleCheckFilled,
    theme: 'orange',
    fields: [
      { label: '用户角色', value: userInfo.role || '—' },
      {
        label: '账号状态',
        value: userInfo.accountStatus,
        status: isAccountActive.value ? 'active' : 'inactive',
      },
      {
        label: '微信登录绑定',
        value: userInfo.wechatBound ? '已绑定' : '未绑定',
        status: userInfo.wechatBound ? 'active' : 'inactive',
      },
      {
        label: '企业服务号',
        value: userInfo.weixinOaBound ? '已绑定' : '未绑定',
        status: userInfo.weixinOaBound ? 'active' : 'inactive',
      },
    ],
  },
]);
</script>

<template>
  <div
    class="profile-page-shell h-full min-h-0 w-full flex flex-col flex-1 overflow-hidden bg-white"
  >
    <div
      v-loading="
        loading ||
        (bindingWechat && !wechatBindDialogVisible) ||
        unbindingWechat ||
        unbindingWeixinOa
      "
      class="profile-page min-h-0 flex-1 overflow-y-auto"
    >
      <ProfileHeader
        :avatar="avatarUrl"
        :name="userInfo.name"
        :role="userInfo.role"
        :meta="profileMeta"
        @edit-avatar="openPicker"
      />

      <input
        ref="fileInputRef"
        type="file"
        accept=".jpg,.jpeg,.png,image/jpeg,image/png"
        class="profile-avatar-input"
        @change="onFileSelected"
      />

      <section class="profile-info">
        <h2 class="profile-info__title">我的信息</h2>

        <div class="profile-info__cards">
          <article
            v-for="card in infoCards"
            :key="card.key"
            class="info-card card-wrapper"
            :class="`info-card--${card.theme}`"
          >
            <div class="info-card__watermark" aria-hidden="true">
              <ElIcon><component :is="card.icon" /></ElIcon>
            </div>

            <header class="info-card__header">
              <span class="info-card__icon-wrap">
                <ElIcon class="info-card__icon"><component :is="card.icon" /></ElIcon>
              </span>
              <div class="info-card__heading">
                <h3 class="info-card__title">{{ card.title }}</h3>
                <i class="info-card__underline" />
              </div>
            </header>

            <div
              class="info-card__body"
              :class="{ 'info-card__body--single': card.fields.length === 1 }"
            >
              <div v-for="field in card.fields" :key="field.label" class="info-field">
                <span class="info-field__label">{{ field.label }}</span>
                <span
                  v-if="field.status"
                  class="info-field__value info-field__value--status"
                  :class="`is-${field.status}`"
                >
                  <i class="info-field__status-dot" />
                  {{ field.value }}
                </span>
                <span v-else class="info-field__value">{{ field.value }}</span>
              </div>
            </div>
          </article>
        </div>

        <section class="profile-wechat card-wrapper">
          <div class="profile-wechat__header">
            <span class="profile-wechat__icon-wrap">
              <ElIcon><Link /></ElIcon>
            </span>
            <div>
              <h3 class="profile-wechat__title">微信登录绑定</h3>
              <p class="profile-wechat__desc">
                绑定后可使用微信扫码登录，并在企业内部组织显示为已绑定状态。
              </p>
            </div>
          </div>
          <div class="profile-wechat__actions">
            <ElTag :type="userInfo.wechatBound ? 'success' : 'info'" effect="plain">
              {{ userInfo.wechatBound ? '已绑定微信' : '未绑定微信' }}
            </ElTag>
            <ElButton
              v-if="!userInfo.wechatBound"
              type="primary"
              :loading="bindingWechat"
              @click="handleBindWechat"
            >
              绑定微信
            </ElButton>
            <ElButton
              v-else
              type="danger"
              plain
              :loading="unbindingWechat"
              @click="handleUnbindWechat"
            >
              解绑微信
            </ElButton>
          </div>
        </section>

        <section class="profile-wechat card-wrapper">
          <div class="profile-wechat__header">
            <span class="profile-wechat__icon-wrap">
              <ElIcon><Link /></ElIcon>
            </span>
            <div>
              <h3 class="profile-wechat__title">企业服务号绑定</h3>
              <p class="profile-wechat__desc">
                绑定当前企业公众号后，接收消息/推送列表将优先显示你的企业姓名；与上方扫码登录绑定互不影响。
              </p>
            </div>
          </div>
          <div class="profile-wechat__actions">
            <ElTag :type="userInfo.weixinOaBound ? 'success' : 'info'" effect="plain">
              {{ userInfo.weixinOaBound ? '已绑定企业服务号' : '未绑定企业服务号' }}
            </ElTag>
            <ElButton v-if="!userInfo.weixinOaBound" type="primary" @click="handleBindWeixinOa">
              绑定企业服务号
            </ElButton>
            <ElButton
              v-else
              type="danger"
              plain
              :loading="unbindingWeixinOa"
              @click="handleUnbindWeixinOa"
            >
              解绑企业服务号
            </ElButton>
          </div>
        </section>
      </section>
    </div>

    <AvatarCropper
      v-model:visible="cropperVisible"
      :source-url="cropSourceUrl"
      :uploading="uploading"
      @confirm="confirmCropUpload"
      @cancel="closeCropper"
    />

    <WechatBindDialog
      v-model:visible="wechatBindDialogVisible"
      :loading="bindingWechat"
      @success="completeWechatBind"
    />

    <WeixinOaBindDialog
      v-model:visible="weixinOaBindDialogVisible"
      @success="completeWeixinOaBind"
    />
  </div>
</template>

<style scoped lang="scss">
.profile-avatar-input {
  position: absolute;
  width: 0;
  height: 0;
  overflow: hidden;
  pointer-events: none;
  opacity: 0;
}

.profile-page {
  display: flex;
  flex-direction: column;
  gap: 20px;
  min-height: 100%;
}

.profile-info {
  flex: 1;
}

.profile-info__title {
  position: relative;
  padding-left: 12px;
  margin: 0 0 16px;
  font-size: 16px;
  font-weight: 600;
  line-height: 1.4;
  color: var(--el-text-color-primary);

  &::before {
    position: absolute;
    top: 2px;
    bottom: 2px;
    left: 0;
    width: 4px;
    border-radius: 2px;
    background: var(--el-color-primary);
    content: '';
  }
}

.profile-info__cards {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 16px;
}

.profile-wechat {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
  margin-top: 16px;
  padding: 20px 24px;
}

.profile-wechat__header {
  display: flex;
  gap: 14px;
  align-items: flex-start;
}

.profile-wechat__icon-wrap {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 40px;
  height: 40px;
  color: var(--el-color-primary);
  background: rgb(64 158 255 / 10%);
  border-radius: 10px;
}

.profile-wechat__title {
  margin: 0 0 6px;
  font-size: 16px;
  font-weight: 600;
  color: var(--el-text-color-primary);
}

.profile-wechat__desc {
  margin: 0;
  font-size: 13px;
  line-height: 1.6;
  color: var(--el-text-color-secondary);
}

.profile-wechat__actions {
  display: flex;
  flex-shrink: 0;
  gap: 12px;
  align-items: center;
}

.info-card {
  position: relative;
  display: flex;
  flex-direction: column;
  min-height: 148px;
  padding: 20px 22px;
  overflow: hidden;
  background: #fff;
  border: 1px solid var(--el-border-color-lighter);
}

.info-card--blue {
  background: linear-gradient(160deg, #f0f7ff 0%, #fafcff 100%);
}

.info-card--green {
  background: linear-gradient(160deg, #f0fdf6 0%, #fafffc 100%);
}

.info-card--orange {
  background: linear-gradient(160deg, #fff8f0 0%, #fffcfa 100%);
}

.info-card__watermark {
  position: absolute;
  right: -8px;
  bottom: -12px;
  font-size: 88px;
  line-height: 1;
  opacity: 0.06;
  pointer-events: none;
}

.info-card--blue .info-card__watermark {
  color: #409eff;
}

.info-card--green .info-card__watermark {
  color: #22c55e;
}

.info-card--orange .info-card__watermark {
  color: #f59e0b;
}

.info-card__header {
  display: flex;
  flex-shrink: 0;
  gap: 10px;
  align-items: flex-start;
  margin-bottom: 18px;
}

.info-card__icon-wrap {
  display: flex;
  flex-shrink: 0;
  align-items: center;
  justify-content: center;
  width: 36px;
  height: 36px;
  border-radius: 10px;
}

.info-card--blue .info-card__icon-wrap {
  color: #409eff;
  background: rgb(64 158 255 / 12%);
}

.info-card--green .info-card__icon-wrap {
  color: #22c55e;
  background: rgb(34 197 94 / 12%);
}

.info-card--orange .info-card__icon-wrap {
  color: #f59e0b;
  background: rgb(245 158 11 / 12%);
}

.info-card__icon {
  font-size: 18px;
}

.info-card__heading {
  min-width: 0;
  padding-top: 2px;
}

.info-card__title {
  margin: 0;
  font-size: 15px;
  font-weight: 600;
  line-height: 1.3;
  color: var(--el-text-color-primary);
}

.info-card__underline {
  display: block;
  width: 28px;
  height: 3px;
  margin-top: 6px;
  border-radius: 999px;
}

.info-card--blue .info-card__underline {
  background: #409eff;
}

.info-card--green .info-card__underline {
  background: #22c55e;
}

.info-card--orange .info-card__underline {
  background: #f59e0b;
}

.info-card__body {
  display: flex;
  flex: 1;
  gap: 24px;
  align-items: flex-start;
}

.info-card__body--single {
  align-items: center;
}

.info-field {
  display: flex;
  flex: 1;
  flex-direction: column;
  gap: 8px;
  min-width: 0;
}

.info-field__label {
  font-size: 13px;
  line-height: 1.4;
  color: var(--el-text-color-secondary);
}

.info-field__value {
  font-size: 15px;
  font-weight: 500;
  line-height: 1.5;
  color: var(--el-text-color-primary);
  word-break: break-all;
}

.info-card__body--single .info-field__value {
  font-size: 16px;
  line-height: 1.55;
}

.info-field__value--status {
  display: inline-flex;
  gap: 6px;
  align-items: center;
  width: fit-content;
  font-weight: 500;
}

.info-field__value--status.is-active {
  color: #059669;
}

.info-field__value--status.is-inactive {
  color: #dc2626;
}

.info-field__status-dot {
  width: 7px;
  height: 7px;
  border-radius: 50%;
  background: currentcolor;
}

@media (max-width: 1100px) {
  .profile-info__cards {
    grid-template-columns: 1fr;
  }

  .profile-wechat {
    flex-direction: column;
    align-items: flex-start;
  }

  .profile-wechat__actions {
    width: 100%;
    justify-content: flex-end;
  }
}

@media (max-width: 640px) {
  .info-card__body {
    flex-direction: column;
    gap: 16px;
  }

  .profile-wechat__actions {
    flex-wrap: wrap;
    justify-content: flex-start;
  }
}
</style>
