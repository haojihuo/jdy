<template>
	<view class="app" :class="{ 'app--scroll-locked': isPageScrollLocked }" :style="appStyle">
		<ApprovalDetailSkeleton
			v-if="pageInitializing"
			:show-footer="detailMode === 'todo' || detailMode === 'initiated'"
		/>

		<view v-show="!pageInitializing" class="container">
			<view class="approval-process-bar">
				<view class="approval-process-title">
					<view class="approval-process-title-inner">
						<view class="title-main-row">
							<text class="title-main">{{ approvalItemData.project_title }}</text>
						</view>
						<view class="title-meta-list">
							<view v-if="detailMode === 'done' && myTaskSummary.nodeName" class="title-meta-row">
								<text class="title-meta-label">处理节点</text>
								<text class="title-meta-value">{{ myTaskSummary.nodeName }}</text>
							</view>
							<view v-else-if="currentNodeName" class="title-meta-row">
								<text class="title-meta-label">当前节点</text>
								<text class="title-meta-value">{{ currentNodeName }}</text>
							</view>
							<view v-if="detailMode === 'todo'" class="title-meta-row">
								<text class="title-meta-label">发起人</text>
								<text class="title-meta-value">{{ instance.applicant || '-' }}</text>
							</view>
							<view class="title-meta-row">
								<text class="title-meta-label">来自</text>
								<text class="title-meta-value">{{ systemDisplayName }}</text>
							</view>
							<view class="title-meta-row">
								<text class="title-meta-label">流程版本</text>
								<text class="title-meta-value">{{ flowVersionDisplay }}</text>
							</view>
							<view v-if="detailMode === 'done' && myTaskSummary.resultLabel" class="title-meta-row">
								<text class="title-meta-label">审批结果</text>
								<text
									class="title-meta-value title-meta-value--result"
									:class="resultValueClass"
								>{{ myTaskSummary.resultLabel }}</text>
							</view>
							<view
								v-if="showFlowStatus && instanceStatus"
								class="title-meta-row title-meta-row--badge"
							>
								<text class="title-meta-label">流程状态</text>
								<view
									class="status-badge"
									:style="flowStatusBadgeStyle"
								>
									<text class="status-badge-text">{{ flowStatusLabel }}</text>
								</view>
							</view>
							<view v-if="detailMode === 'initiated' && pendingHandlerText" class="title-meta-row">
								<text class="title-meta-label">当前处理人</text>
								<text class="title-meta-value">{{ pendingHandlerText }}</text>
							</view>
							<view v-if="detailMode === 'done' && myTaskSummary.completedAt" class="title-meta-row">
								<text class="title-meta-label">完成时间</text>
								<text class="title-meta-value">{{ myTaskSummary.completedAt }}</text>
							</view>
							<view v-if="detailMode === 'cc'" class="title-meta-row title-meta-row--badge">
								<text class="title-meta-label">阅读状态</text>
								<text
									class="read-status-tag"
									:class="isRead === '1' ? 'read-status-tag--read' : 'read-status-tag--unread'"
								>{{ isRead === '1' ? '已读' : '未读' }}</text>
							</view>
						</view>
					</view>
				</view>
			</view>

			<view
				v-if="detailMode === 'initiated' && instanceStatus === 'paused'"
				class="paused-warning-bar"
			>
				<text class="paused-warning-text">流程已暂停，请联系管理员处理或撤回后重新发起</text>
			</view>

			<view class="content-tabs">
				<view class="tabs-header">
					<view
						v-for="(tab, idx) in tabTitles"
						:key="idx"
						class="tab-header-item"
						:class="{ 'tab-header-item--active': activeTab === idx }"
						@click="activeTab = idx"
					>
						<text class="tab-header-text">{{ tab }}</text>
					</view>
				</view>

				<view class="content-tabs__body">
				<scroll-view
					:scroll-y="!isPageScrollLocked"
					class="scroll-container"
					:style="scrollContainerStyle"
					:show-scrollbar="false"
				>
					<view class="scroll-inner" :style="scrollInnerStyle">
					<!-- 基本信息 -->
					<view v-if="activeTab === 0" class="approval-process-con">
						<view v-if="formTabError" class="form-tab-empty">
							<text class="form-tab-empty-text">{{ formTabError }}</text>
						</view>
						<template v-else>
							<view v-if="detailMode === 'todo' && canSaveForm" class="approval-form-tip">
								<text class="approval-form-tip-text">本节点允许修改部分字段，可直接审批或先保存修改</text>
							</view>
							<SingleFormPage
								:runtime-fields="runtimeFields"
								:editable="formEditable"
								:form-mode="formEditable ? 'edit' : 'view'"
								empty-text="暂无表单字段"
								:form-data="formData"
							/>
						</template>
					</view>

					<!-- 历史记录（对齐 PC 侧栏 + 移动端原型卡片） -->
					<view v-else class="approval-process-con">
						<view v-if="timelineItems.length !== 0" class="history-list">
							<view
								v-for="(item, index) in timelineItems"
								:key="`${item.time}-${index}`"
								class="history-item"
							>
								<view class="history-axis">
									<view
										class="history-dot"
										:style="{ backgroundColor: getTimelineToneColor(item.tone) }"
									>
										<app-image
											class="history-dot__icon"
											:src="getTimelineIconPath(item.icon)"
											mode="aspectFit"
											:preview="false"
										/>
									</view>
									<view v-if="index < timelineItems.length - 1" class="history-line" />
								</view>
								<view class="history-card">
									<view
										class="history-card__badge"
										:class="`history-card__badge--${item.badgeTone || item.tone}`"
									>{{ item.badge }}</view>
									<text v-if="item.time" class="history-card__time">{{ item.time }}</text>
									<text class="history-card__headline">{{ item.headline }}</text>
									<text class="history-card__desc">{{ item.description }}</text>
									<SignatureImage
										v-if="item.signatureFileId"
										:file-id="item.signatureFileId"
										@preview="handlePreviewSignature"
									/>
								</view>
							</view>
						</view>
						<view v-else class="flex-center zwsj-wrapped">
							<app-image
								class="zwsj-img"
								src="/static/images/zwsj.svg"
								mode="aspectFit"
								:preview="false"
							/>
							<text class="zwsj">暂无记录</text>
						</view>
					</view>
					</view>
				</scroll-view>
				</view>
			</view>
		</view>

		<!-- 发起详情动作区（固定底栏，避免滚到底才看见按钮） -->
		<view v-if="showInitiatedFooter" class="footer-wrapped">
			<view class="footer-actions">
				<view v-if="canEditByInitiator" class="footer-primary-row">
					<button class="footer-btn footer-btn--ghost" @click="handleSaveForm">保存修改</button>
					<button class="footer-btn footer-btn--approve" @click="handleResubmit">
						{{ isRevokedInstance ? '重新提交审批' : '重新提交' }}
					</button>
				</view>
				<view v-if="canRevoke" class="footer-primary-row" :class="{ 'footer-primary-row--gap-top': canEditByInitiator }">
					<button class="footer-btn footer-btn--warn" @click="openActionDialog('revoke')">撤回</button>
				</view>
			</view>
		</view>

		<!-- 待办详情动作区（对齐 PC todo-detail 侧栏动作区） -->
		<view v-if="showFooter" class="footer-wrapped">
			<view class="footer-actions">
				<view v-if="formDirty && canSaveForm" class="footer-unsaved-bar">
					<text class="footer-unsaved-text">已修改内容尚未保存</text>
					<text class="footer-unsaved-save" @click="handleSaveForm">保存</text>
				</view>
				<view v-if="canSaveForm || todoSecondaryActions.length" class="footer-secondary-row">
					<view
						v-if="canSaveForm"
						class="footer-secondary-item"
						@click="handleSaveForm"
					>
						<app-image
							class="footer-secondary-icon"
							src="/static/images/approval-timeline/footer-save.svg"
							mode="aspectFit"
							:preview="false"
						/>
						<text class="footer-secondary-label">保存修改</text>
					</view>
					<view
						v-for="action in todoSecondaryActions"
						:key="action.key"
						class="footer-secondary-item"
						@click="openActionDialog(action.key)"
					>
						<app-image
							class="footer-secondary-icon"
							:src="action.key === 'rollback'
								? '/static/images/approval-timeline/footer-rollback.svg'
								: action.key === 'transfer'
									? '/static/images/approval-timeline/footer-transfer.svg'
									: '/static/images/approval-timeline/footer-addsign.svg'"
							mode="aspectFit"
							:preview="false"
						/>
						<text class="footer-secondary-label">{{ action.label }}</text>
					</view>
				</view>
				<view class="footer-primary-row">
					<button v-if="todoActionLabels.canReject" class="footer-btn footer-btn--reject" @click="handleApproved('2')">{{ todoActionLabels.reject }}</button>
					<button
						v-if="isSignature"
						class="footer-btn footer-btn--approve"
						@click="handleSignature('1')"
					>{{ todoActionLabels.signApprove }}</button>
					<button
						v-else
						class="footer-btn footer-btn--approve"
						@click="handleApproved('1')"
					>{{ todoActionLabels.approve }}</button>
				</view>
			</view>
		</view>

		<!-- 退回 / 转交 / 加签 / 撤回 -->
		<view
			v-if="actionDialog"
			class="popup-mask"
			@click.self="closeActionDialog"
			@touchmove.stop.prevent
		>
			<view class="action-sheet" @click.stop>
				<view class="action-sheet__header">
					<view class="action-sheet__header-main">
						<app-image
							v-if="actionDialogIcon"
							class="action-sheet__header-icon"
							:src="actionDialogIcon"
							mode="aspectFit"
							:preview="false"
						/>
						<text class="action-sheet__title">{{ actionDialogTitle }}</text>
					</view>
					<text class="action-sheet__close" @click="closeActionDialog">×</text>
				</view>

				<view class="action-sheet__body">
					<template v-if="actionDialog === 'rollback'">
						<view class="action-field">
							<text class="action-field__label">
								退回到<text class="action-field__required">*</text>
							</text>
							<view class="action-field__picker" @click="openActionOptionPicker('rollback')">
								<text
									class="action-field__picker-text"
									:class="{ 'action-field__picker-text--placeholder': rollbackPickerIndex === 0 }"
								>{{ rollbackPickerRange[rollbackPickerIndex] }}</text>
								<text class="action-field__arrow">›</text>
							</view>
						</view>
						<view v-if="showRollbackResumeChoice" class="action-resume-row">
							<text
								class="action-resume-opt"
								:class="{ 'action-resume-opt--active': rollbackResumeMode === 'restart' }"
								@click="rollbackResumeMode = 'restart'"
							>重新依次审批</text>
							<text
								class="action-resume-opt"
								:class="{ 'action-resume-opt--active': rollbackResumeMode === 'current' }"
								@click="rollbackResumeMode = 'current'"
							>从当前节点审批</text>
						</view>
						<view class="action-field">
							<text class="action-field__label">
								退回意见<text v-if="actionCommentRequired" class="action-field__required">*</text>
							</text>
							<view class="action-field__textarea-wrap">
								<textarea
									v-model="actionComment"
									class="action-field__textarea"
									:placeholder="actionCommentPlaceholder"
									:maxlength="500"
									@input="clearActionSheetTip"
								/>
								<text class="action-field__counter">{{ actionComment.length }}/500</text>
							</view>
						</view>
					</template>

					<template v-else-if="actionDialog === 'transfer'">
						<view class="action-field">
							<text class="action-field__label">
								转交给<text class="action-field__required">*</text>
							</text>
							<view class="action-field__picker" @click="openActionOptionPicker('transfer')">
								<text
									class="action-field__picker-text"
									:class="{ 'action-field__picker-text--placeholder': transferPickerIndex === 0 }"
								>{{ transferPickerRange[transferPickerIndex] }}</text>
								<text class="action-field__arrow">›</text>
							</view>
						</view>
						<view class="action-field">
							<text class="action-field__label">转交意见</text>
							<view class="action-field__textarea-wrap">
								<textarea
									v-model="actionComment"
									class="action-field__textarea"
									:placeholder="actionCommentPlaceholder"
									:maxlength="500"
									@input="clearActionSheetTip"
								/>
								<text class="action-field__counter">{{ actionComment.length }}/500</text>
							</view>
						</view>
					</template>

					<template v-else-if="actionDialog === 'addsign'">
						<view class="action-field">
							<text class="action-field__label">
								加签方式<text v-if="addSignModes.length > 1" class="action-field__required">*</text>
							</text>
							<view v-if="addSignModes.length > 1" class="action-radio-group">
								<view
									v-for="(mode, idx) in addSignModes"
									:key="mode"
									class="action-radio-item"
									@click="addSignModeIndex = idx; clearActionSheetTip()"
								>
									<view
										class="action-radio-dot"
										:class="{ 'action-radio-dot--active': addSignModeIndex === idx }"
									/>
									<view class="action-radio-content">
										<text class="action-radio-title">{{ ADD_SIGN_MODE_UI[mode]?.label || ADD_SIGN_MODE_LABELS[mode] || mode }}</text>
										<text class="action-radio-desc">{{ ADD_SIGN_MODE_UI[mode]?.desc || '' }}</text>
									</view>
								</view>
							</view>
							<view v-else class="action-dialog-tip action-dialog-tip--inline">
								<text>{{ addSignSingleModeTip }}</text>
							</view>
						</view>
						<view class="action-field">
							<text class="action-field__label">
								加签人<text class="action-field__required">*</text>
							</text>
							<view class="action-check-group">
								<view
									v-for="candidate in addSignCandidates"
									:key="candidate.id"
									class="action-check-item"
									@click="toggleAddSignCandidate(candidate.id)"
								>
									<view
										class="action-check-box"
										:class="{ 'action-check-box--checked': isAddSignCandidateSelected(candidate.id) }"
									>
										<text v-if="isAddSignCandidateSelected(candidate.id)" class="action-check-mark">✓</text>
									</view>
									<text class="action-check-label">{{ candidate.name }}</text>
								</view>
							</view>
						</view>
						<view class="action-field">
							<text class="action-field__label">加签意见</text>
							<view class="action-field__textarea-wrap">
								<textarea
									v-model="actionComment"
									class="action-field__textarea"
									:placeholder="actionCommentPlaceholder"
									:maxlength="500"
									@input="clearActionSheetTip"
								/>
								<text class="action-field__counter">{{ actionComment.length }}/500</text>
							</view>
						</view>
					</template>

					<template v-else-if="actionDialog === 'revoke'">
						<view class="action-dialog-tip">
							<text>撤回后单子作废，可修改后重新提交</text>
						</view>
						<view class="action-field">
							<text class="action-field__label">撤回原因</text>
							<view class="action-field__textarea-wrap">
								<textarea
									v-model="actionComment"
									class="action-field__textarea"
									:placeholder="actionCommentPlaceholder"
									:maxlength="500"
									@input="clearActionSheetTip"
								/>
								<text class="action-field__counter">{{ actionComment.length }}/500</text>
							</view>
						</view>
					</template>

					<ApprovalSignatureBlock
						v-if="signatureConfig.enabled && ['rollback', 'transfer', 'addsign'].includes(actionDialog)"
						ref="actionSignatureRef"
						:enabled="signatureConfig.enabled"
						:required="signatureConfig.required"
						v-model="actionSignatureUrl"
					/>
				</view>

				<view v-if="actionSheetTip" class="action-sheet__tip">
					<text class="action-sheet__tip-text">{{ actionSheetTip }}</text>
				</view>
				<view class="action-sheet__footer">
					<button class="action-sheet__btn action-sheet__btn--cancel" @click="closeActionDialog">取消</button>
					<button class="action-sheet__btn action-sheet__btn--confirm" @click="submitActionDialog">确定</button>
				</view>

				<!-- 选项滚轮（弹层内不用原生 picker，避免 H5 重复边框/点不开） -->
				<view v-if="actionOptionPicker" class="action-option-mask" @click.self="closeActionOptionPicker">
					<view class="action-option-sheet" @click.stop>
						<view class="action-option-sheet__header">
							<text class="action-option-sheet__title">{{ actionOptionPickerTitle }}</text>
							<text class="action-option-sheet__close" @click="closeActionOptionPicker">×</text>
						</view>
						<picker-view
							class="action-option-picker-view"
							:value="[actionOptionTempIndex]"
							indicator-style="height: 44px;"
							@change="onActionOptionPickerChange"
						>
							<picker-view-column>
								<view
									v-for="(item, idx) in actionOptionPickerRange"
									:key="`${actionOptionPicker}-${idx}`"
									class="action-option-picker-item"
								>
									<text class="action-option-picker-item__text">{{ item }}</text>
								</view>
							</picker-view-column>
						</picker-view>
						<view class="action-sheet__footer">
							<button class="action-sheet__btn action-sheet__btn--cancel" @click="closeActionOptionPicker">取消</button>
							<button class="action-sheet__btn action-sheet__btn--confirm" @click="confirmActionOptionPicker">确定</button>
						</view>
					</view>
				</view>
			</view>
		</view>

		<!-- 同意/拒绝弹层（与退回 action-sheet 同结构、同高度） -->
		<view
			v-if="showRight"
			class="popup-mask"
			@click.self="handleApprovedCanCle"
			@touchmove.stop.prevent
		>
			<view class="action-sheet" @click.stop>
				<view class="action-sheet__header">
					<view class="action-sheet__header-main">
						<view
							class="action-sheet__header-badge"
							:class="actionType === '1' ? 'action-sheet__header-badge--approve' : 'action-sheet__header-badge--reject'"
						>
							<app-image
								v-if="actionType === '1'"
								class="action-sheet__header-badge-icon"
								src="/static/images/approval-timeline/check.svg"
								mode="aspectFit"
								:preview="false"
							/>
							<app-image
								v-else
								class="action-sheet__header-badge-icon action-sheet__header-badge-icon--reject"
								src="/static/images/approval-timeline/close.svg"
								mode="aspectFit"
								:preview="false"
							/>
						</view>
						<text class="action-sheet__title">{{ actionType === '1' ? todoActionLabels.approve : todoActionLabels.reject }}</text>
					</view>
					<text class="action-sheet__close" @click="handleApprovedCanCle">×</text>
				</view>
				<view class="action-sheet__body">
					<view class="action-field">
						<text class="action-field__label">
							{{ actionType === '1' ? todoActionLabels.commentLabel : '拒绝原因' }}
						</text>
						<view class="action-field__textarea-wrap">
							<textarea
								v-model="opinionText"
								class="action-field__textarea"
								:placeholder="opinionPlaceholder"
								:maxlength="500"
								@input="clearActionSheetTip"
							/>
							<text class="action-field__counter">{{ opinionText.length }}/500</text>
						</view>
					</view>
					<ApprovalSignatureBlock
						v-if="signatureConfig.enabled && actionType === '2'"
						ref="approveRejectSignatureRef"
						:enabled="signatureConfig.enabled"
						:required="signatureConfig.required"
						v-model="approveRejectSignatureUrl"
					/>
				</view>
				<view v-if="actionSheetTip" class="action-sheet__tip">
					<text class="action-sheet__tip-text">{{ actionSheetTip }}</text>
				</view>
				<view class="action-sheet__footer">
					<button class="action-sheet__btn action-sheet__btn--cancel" @click="handleApprovedCanCle">取消</button>
					<button
						class="action-sheet__btn action-sheet__btn--confirm"
						:class="{ 'action-sheet__btn--reject': actionType === '2' }"
						@click="handleApprovedConfirm"
					>确认</button>
				</view>
			</view>
		</view>

		<!-- 签字弹层 -->
		<view v-if="showSignature" class="popup-mask" @touchmove.stop.prevent>
			<view class="popup-panel popup-panel--signature" @click.stop>
				<view class="popup-Approved-title">
					<text>同意</text>
				</view>
				<view class="progress-indicator">
					<text>步骤 {{ currentStep + 1 }} / 2</text>
					<view class="progress-dot" :class="{ active: currentStep >= 0 }"></view>
					<view class="progress-dot" :class="{ active: currentStep >= 1 }"></view>
				</view>
				<view v-if="currentStep === 0" class="step-content">
					<text class="step-tip">1.请确认签字</text>
					<view class="showSignature-wrapped">
						<SignaturePad
							v-if="isShowSignatureCanvas"
							ref="signaturePadRef"
							class="signature-pad-wrap"
							@change="hasSignatureDrawn = $event"
						/>
						<view
							v-else
							class="showSignature-wrapped showSignature-wrapped--preview"
							@tap.stop="handlePreviewSignature(signatureUrl)"
						>
							<app-image
								:src="signatureUrl"
								class="signature-preview-full"
								mode="widthFix"
								:preview="false"
							/>
						</view>
					</view>
					<view class="popup-signature-button">
						<button
							v-if="!isShowSignatureCanvas"
							class="popup-btn popup-btn--primary"
							@click="handleSignatureAgain"
						>重签</button>
						<button
							v-if="!isShowSignatureCanvas"
							class="popup-btn popup-btn--primary"
							@click="nextStep"
						>下一步</button>
						<button
							v-if="isShowSignatureCanvas"
							class="popup-btn popup-btn--primary"
							:disabled="!hasSignatureDrawn"
							@click="handleSignatureConfirm"
						>确认</button>
						<button
							v-if="isShowSignatureCanvas"
							class="popup-btn popup-btn--danger"
							@click="handleSignatureClear"
						>清空</button>
						<button class="popup-btn popup-btn--default" @click="handleSignatureCanCle(1)">取消</button>
					</view>
				</view>
				<view v-if="currentStep === 1" class="step-content">
					<text class="step-tip">2.请填写同意理由（非必填项）</text>
					<view
						v-if="signatureUrl"
						class="signature-echo-wrap"
						@tap.stop="handlePreviewSignature(signatureUrl)"
					>
						<text class="signature-echo-label">您的签字：</text>
						<app-image
							:src="signatureUrl"
							class="signature-echo-img"
							mode="aspectFit"
							:preview="false"
						/>
					</view>
					<view class="popup-Approved-input">
						<textarea
							v-model="opinionText"
							class="popup-textarea"
							placeholder="请输入理由"
							:maxlength="500"
						/>
					</view>
					<view class="popup-signature-button">
						<button class="popup-btn popup-btn--primary" @click="prevStep">上一步</button>
						<button class="popup-btn popup-btn--primary" @click="handleSignatureSubmit">提交同意</button>
						<button class="popup-btn popup-btn--default" @click="handleSignatureCanCle(2)">取消</button>
					</view>
				</view>
			</view>
		</view>

		<!-- 保存修改成功后刷新详情：全页遮罩，数据加载完再关闭 -->
		<view
			v-if="formSaveRefreshing"
			class="detail-save-mask"
			@touchmove.stop.prevent
		>
			<view class="detail-save-mask__panel">
				<view class="detail-save-mask__spinner" />
				<text class="detail-save-mask__text">刷新中…</text>
			</view>
		</view>

		<!-- 签字大图预览（页内层级，高于签字弹层 z-index:2000） -->
		<view
			v-if="signaturePreviewVisible"
			class="signature-preview-overlay"
			@tap="closeSignaturePreview"
			@touchmove.stop.prevent
		>
			<view class="signature-preview-overlay__toolbar" @tap.stop>
				<text class="signature-preview-overlay__title">查看大图</text>
				<text class="signature-preview-overlay__close" @tap="closeSignaturePreview">×</text>
			</view>
			<view class="signature-preview-overlay__body" @tap.stop>
				<image
					:src="signaturePreviewUrl"
					class="signature-preview-overlay__image"
					mode="aspectFit"
				/>
			</view>
		</view>
	</view>
</template>

<script setup>
import { ref, computed, reactive, nextTick, provide, shallowRef, watch, onBeforeUnmount, getCurrentInstance } from 'vue'
import { onLoad, onReady, onShow, onHide } from '@dcloudio/uni-app'
import {
	isPageScrollLocked,
	createScrollHold
} from '@/utils/ui/page-scroll-lock.js'
import { getNavBarHeight, resolveVisiblePageFrame } from '@/utils/ui/nav.js'
import SingleFormPage from '@/pages/runtime/form/components/SingleFormPage.vue'
import SignaturePad from '@/components/signature/SignaturePad.vue'
import SignatureImage from '@/components/signature/SignatureImage.vue'
import ApprovalSignatureBlock from '@/components/signature/ApprovalSignatureBlock.vue'
import ApprovalDetailSkeleton from '@/pages/approval/components/ApprovalDetailSkeleton.vue'
import {
	fetchFormDefinition,
	fetchFormInstanceDetail,
	parseRecordPayload,
	patchFormInstance
} from '@/api/form.js'
import {
	fetchInstanceDetail,
	postTaskAction,
	postTaskRead,
	postInstanceRevoke
} from '@/api/approval.js'
import {
	parseDefinitionSchema,
	buildRuntimeFieldList,
	resetFormModel,
	applyRecordToModel,
	pruneHiddenRelationValues,
	canUseRuntimeWidget,
	buildSubmitPayload,
	findUploadingFieldMessage,
	validateFormModel
} from '@/pages/runtime/form/runtime-form.js'
import { useRuntimeDefaults } from '@/pages/runtime/form/use-runtime-defaults.js'
import { flattenRuntimeFields } from '@/utils/form-runtime/schema/runtime-field-tree.js'
import {
	getApprovalInstanceStatusLabel,
	getApprovalInstanceStatusBadgeStyle,
	shouldShowDetailFlowStatus,
	resolveDetailInstanceStatus,
	resolveDetailCurrentNode
} from '@/utils/approval/instance-status.js'
import {
	parseApprovalDetailQuery,
	getApprovalListPathByMode,
	getApprovalListNavTitle
} from '@/utils/approval/detail-query.js'
import {
	readRollbackConfig,
	readSignatureConfig,
	resolveHiddenFieldIds,
	resolveEditableFieldIds,
	applyApprovalFieldPermissions,
	ROLLBACK_TARGET_INITIATOR
} from '@/utils/approval/detail-form.js'
import {
	uploadApprovalSignature,
	validateSignatureRequired
} from '@/utils/approval/signature.js'
import {
	resolveCanAct,
	buildTodoSecondaryActions,
	resolveInitiatedFormActions,
	TODO_PRIMARY_ACTION_LABELS,
	TASK_PRIMARY_ACTION
} from '@/utils/approval/detail-actions.js'
import { kindActionLabels } from '@/utils/approval/node-kind.js' // jdy2-r4
import { advanceLoaded, keepLoaded, pickBaseValues, pickChangedPayload } from '@/utils/approval/changed-payload.js'
import { describeActionFailure, describeKeptFormulas, describeSaveFailure } from '@/utils/approval/save-failure.js'
import {
	approvalResultLabel,
	buildApprovalTimelineItems,
	getTimelineIconPath,
	getTimelineToneColor
} from '@/utils/approval/detail-timeline.js'
import {
	buildApprovalSystemNameMap,
	formatApprovalDateTime,
	formatApprovalFlowVersion,
	formatPlatformUserName,
	loadPlatformUserNameMap,
	loadApprovalColumnNameMap
} from '@/utils/approval/list-display.js'
import { useSystemStore } from '@/store/system.js'
import { readApprovalStartProblem, showApprovalStartProblem } from '@/utils/approval/start-result.js'

const systemStore = useSystemStore()

const tabTitles = ['基本信息', '历史记录']
const activeTab = ref(0)

const paramApprovalType = ref('1')
const detailMode = ref('todo')
const approvalTag = ref('')
const taskId = ref('')
const instanceId = ref('')
const isRead = ref('0')

const systemId = ref('')
const columnId = ref('')
const recordId = ref('')
const formTabError = ref('')

const approvalItemData = ref({ project_title: '', node_name: '' })
const runtimeFields = ref([])
const runtimeFlatFields = shallowRef([])
const definitionId = ref('')
const formData = reactive({})
const formBaselineKey = ref('')
const instance = ref({})
const instanceRaw = ref(null)
const userNameMap = ref({})
const timelineItems = ref([])

provide('runtimeFlatFields', runtimeFlatFields)
provide('runtimeUploadScope', () => ({
	systemId: systemId.value,
	columnId: columnId.value,
	recordId: recordId.value
}))

const pageInitializing = ref(true)
const formSaveRefreshing = ref(false)

const runWithActionLoading = async (task, title = '处理中…') => {
	uni.showLoading({ title, mask: true })
	try {
		await task()
	} finally {
		uni.hideLoading()
	}
}

const actionType = ref('')
const opinionText = ref('')
const showRight = ref(false)

const actionDialog = ref('')
const actionComment = ref('')
const rollbackPickerIndex = ref(0)
const rollbackResumeMode = ref('restart')
const transferPickerIndex = ref(0)
const addSignModeIndex = ref(0)
const addSignSelectedIds = ref([])
/** 弹层内选项滚轮（替代原生 picker，修复 H5 双线/无法点击） */
const actionOptionPicker = ref('')
const actionOptionTempIndex = ref(0)
const actionSheetTip = ref('')

const showSignature = ref(false)
const currentStep = ref(0)
const signaturePadRef = ref(null)
const signatureUrl = ref('')
const isShowSignatureCanvas = ref(true)
const hasSignatureDrawn = ref(false)
const signaturePreviewVisible = ref(false)
const signaturePreviewUrl = ref('')
const pageInstance = getCurrentInstance()
const overlayScrollHold = createScrollHold()
const pageContentHeight = ref(0)
const pageContentOffset = ref(0)
const scrollAreaHeight = ref(0)
const actionSignatureUrl = ref('')
const approveRejectSignatureUrl = ref('')
const actionSignatureRef = ref(null)
const approveRejectSignatureRef = ref(null)

const showFooter = computed(() =>
	!pageInitializing.value && detailMode.value === 'todo' && canAct.value
)

const showInitiatedFooter = computed(() =>
	!pageInitializing.value
	&& detailMode.value === 'initiated'
	&& activeTab.value === 0
	&& showInitiatedFormActions.value
)

const myTask = computed(() => {
	if (!instanceRaw.value) return null
	const payload = instanceRaw.value
	if (payload.my_task) return payload.my_task
	if (payload.current_task) return payload.current_task
	if (!taskId.value || !payload.tasks) return null
	return payload.tasks.find(
		(item) => String(item.id || item.task_id) === String(taskId.value)
	) || null
})

const instanceStatus = computed(() => {
	if (!instanceRaw.value) return ''
	return resolveDetailInstanceStatus(
		instanceRaw.value,
		detailMode.value,
		myTask.value
	)
})

const showFlowStatus = computed(() => shouldShowDetailFlowStatus(detailMode.value))

// jdy2-r4: 告知确认 / 下发办理的按钮说法
const todoActionLabels = computed(() => kindActionLabels(instanceRaw.value?.flow_snapshot, activeNodeId.value, TODO_PRIMARY_ACTION_LABELS))

const flowStatusLabel = computed(() => getApprovalInstanceStatusLabel(instanceStatus.value))

const flowStatusBadgeStyle = computed(() => getApprovalInstanceStatusBadgeStyle(instanceStatus.value))

const opinionPlaceholder = computed(() => {
	return actionType.value === '2' ? '请输入拒绝原因（可选）' : '请输入意见（选填）'
})

/** 对齐 PC：空意见传 comment: null */
const normalizeActionComment = (value) => {
	const text = String(value ?? '').trim()
	return text || null
}

const flowVersionDisplay = computed(() => {
	return formatApprovalFlowVersion(instanceRaw.value?.flow_version) || '-'
})

const systemDisplayName = computed(() => {
	const sid = String(systemId.value || instanceRaw.value?.system_id || '').trim()
	const fromPayload = instanceRaw.value?.system_name || instanceRaw.value?.system_title
	if (fromPayload) return fromPayload
	if (!sid) return '-'
	const map = buildApprovalSystemNameMap(systemStore.accessibleSystems || [])
	return map[sid] || `系统#${sid}`
})

const currentNodeName = computed(() => {
	if (!instanceRaw.value) return ''
	return resolveDetailCurrentNode(instanceRaw.value, detailMode.value, myTask.value)
})

const FOOTER_PAD_TOP = 28
const FOOTER_PAD_BOTTOM = 20
const FOOTER_BUTTON = 88
const FOOTER_ROW_GAP = 20
const FOOTER_SECONDARY = 108 + 24
const FOOTER_UNSAVED = 80
const FOOTER_CLEARANCE = 24

function footerContentHeight(rows) {
	const buttonHeight = FOOTER_BUTTON * rows + FOOTER_ROW_GAP * Math.max(0, rows - 1)
	return FOOTER_PAD_TOP + FOOTER_PAD_BOTTOM + buttonHeight + FOOTER_CLEARANCE
}

/** 滚动区底部留白：固定底栏高度 + 安全区，保证最后一项能滚到操作栏上方 */
const scrollInnerStyle = computed(() => {
	if (showInitiatedFooter.value) {
		const rows = canEditByInitiator.value && canRevoke.value ? 2 : 1
		return { paddingBottom: `calc(${footerContentHeight(rows)}rpx + env(safe-area-inset-bottom))` }
	}
	if (!showFooter.value) {
		return { paddingBottom: 'env(safe-area-inset-bottom)' }
	}
	let base = footerContentHeight(1)
	if (canSaveForm.value || todoSecondaryActions.value.length) {
		base += FOOTER_SECONDARY
	}
	if (formDirty.value && canSaveForm.value) {
		base += FOOTER_UNSAVED
	}
	return { paddingBottom: `calc(${base}rpx + env(safe-area-inset-bottom))` }
})

const appStyle = computed(() => {
	if (!pageContentHeight.value) return {}
	const style = {
		height: `${pageContentHeight.value}px`,
		maxHeight: `${pageContentHeight.value}px`,
		minHeight: '0px'
	}
	if (pageContentOffset.value > 0) {
		style.marginTop = `${pageContentOffset.value}px`
	}
	return style
})

const scrollContainerStyle = computed(() => {
	if (!scrollAreaHeight.value) return {}
	return {
		height: `${scrollAreaHeight.value}px`,
		flex: 'none'
	}
})

const DETAIL_PAGE_SELECTOR = 'uni-page[data-page="pages/approval/detail"]'

function readVisiblePageHeight() {
	// #ifdef H5
	if (typeof document !== 'undefined' && typeof window !== 'undefined') {
		const visual = window.visualViewport
		const visualTop = visual && visual.offsetTop ? visual.offsetTop : 0
		const visualHeight = (visual && visual.height) || window.innerHeight || 0
		const pages = document.querySelectorAll(DETAIL_PAGE_SELECTOR)
		const pageEl = pages.length ? pages[pages.length - 1] : null
		const pageBody = pageEl ? pageEl.querySelector('uni-page-body') : null
		const head = pageEl ? pageEl.querySelector('uni-page-head') : null
		const bodyRect = pageBody && pageBody.getBoundingClientRect()
		const headRect = head && head.getBoundingClientRect()
		const frame = resolveVisiblePageFrame({
			visualTop,
			visualHeight,
			bodyTop: bodyRect && bodyRect.height > 0 ? bodyRect.top : null,
			bodyBottom: bodyRect && bodyRect.height > 0 ? bodyRect.bottom : null,
			headBottom: headRect ? headRect.bottom : null,
			navFallback: getNavBarHeight()
		})
		pageContentOffset.value = frame.offset
		return frame.height
	}
	// #endif
	pageContentOffset.value = 0
	return Math.round(Number(uni.getSystemInfoSync().windowHeight) || 0)
}

function applyScrollAreaHeight(appRect, tabsRect) {
	if (!appRect || !tabsRect || !(tabsRect.height > 0)) return false
	const height = Math.floor(appRect.bottom - tabsRect.bottom)
	if (!(height > 0)) return false
	scrollAreaHeight.value = height
	return true
}

function measureScrollAreaFromDom() {
	// #ifdef H5
	if (typeof document === 'undefined') return
	const pages = document.querySelectorAll(DETAIL_PAGE_SELECTOR)
	const pageEl = pages.length ? pages[pages.length - 1] : null
	if (!pageEl) return
	applyScrollAreaHeight(
		pageEl.querySelector('.app')?.getBoundingClientRect(),
		pageEl.querySelector('.tabs-header')?.getBoundingClientRect()
	)
	// #endif
}

function measureScrollArea() {
	const query = pageInstance
		? uni.createSelectorQuery().in(pageInstance)
		: uni.createSelectorQuery()
	query.select('.app').boundingClientRect()
	query.select('.tabs-header').boundingClientRect()
	query.exec((res) => {
		if (applyScrollAreaHeight(res && res[0], res && res[1])) return
		measureScrollAreaFromDom()
	})
}

let layoutTimer = null
let viewportListening = false
let detailAlive = true

function scheduleScrollLayout() {
	if (!detailAlive) return
	if (layoutTimer) clearTimeout(layoutTimer)
	layoutTimer = setTimeout(() => {
		layoutTimer = null
		if (!detailAlive) return
		pageContentHeight.value = readVisiblePageHeight()
		nextTick(() => {
			if (!detailAlive || pageInitializing.value) return
			measureScrollArea()
		})
	}, 0)
}

function bindViewportListener() {
	// #ifdef H5
	if (viewportListening || typeof window === 'undefined') return
	viewportListening = true
	window.addEventListener('resize', scheduleScrollLayout)
	if (window.visualViewport) {
		window.visualViewport.addEventListener('resize', scheduleScrollLayout)
	}
	if (document.fonts && document.fonts.ready) {
		document.fonts.ready.then(() => {
			if (viewportListening) scheduleScrollLayout()
		})
	}
	// #endif
}

function unbindViewportListener() {
	if (layoutTimer) {
		clearTimeout(layoutTimer)
		layoutTimer = null
	}
	// #ifdef H5
	if (!viewportListening || typeof window === 'undefined') return
	viewportListening = false
	window.removeEventListener('resize', scheduleScrollLayout)
	if (window.visualViewport) {
		window.visualViewport.removeEventListener('resize', scheduleScrollLayout)
	}
	// #endif
}

const showInitiatedFormActions = computed(() => {
	const { showSaveResubmit, showRevoke } = resolveInitiatedFormActions({
		detailMode: detailMode.value,
		instance: instanceRaw.value
	})
	return showSaveResubmit || showRevoke
})

const canAct = computed(() =>
	resolveCanAct(instanceRaw.value, taskId.value, detailMode.value, myTask.value)
)

const todoSecondaryActions = computed(() =>
	buildTodoSecondaryActions({
		canRollback: canRollback.value,
		canTransfer: canTransfer.value,
		canAddSign: canAddSign.value,
		rollbackLabel: rollbackConfig.value.label
	})
)

const activeNodeId = computed(() => {
	return myTask.value?.node_id || instanceRaw.value?.current_node_id || ''
})

const hiddenFieldIds = computed(() => {
	if (!instanceRaw.value) return new Set()
	return resolveHiddenFieldIds(instanceRaw.value, myTask.value)
})

const editableFieldIds = computed(() => {
	if (!instanceRaw.value) return new Set()
	return resolveEditableFieldIds(instanceRaw.value)
})

const canEditByInitiator = computed(() => {
	if (detailMode.value !== 'initiated' || !instanceRaw.value) return false
	const status = String(instanceRaw.value.status || instanceRaw.value.instance_status || '').toLowerCase()
	return status === 'returned' || status === 'revoked'
})

const isRevokedInstance = computed(() => {
	return String(instanceRaw.value?.status || instanceRaw.value?.instance_status || '').toLowerCase() === 'revoked'
})

const canRevoke = computed(() => {
	if (detailMode.value !== 'initiated' || !instanceRaw.value) return false
	if (canEditByInitiator.value) return false
	return instanceRaw.value?.can_revoke === true
})

const rollbackConfig = computed(() => readRollbackConfig(instanceRaw.value?.flow_snapshot, activeNodeId.value))

const signatureConfig = computed(() =>
	readSignatureConfig(instanceRaw.value?.flow_snapshot, activeNodeId.value)
)

/** 节点开启手写签名时，同意走签字流程；拒绝与其它操作在各自弹层内签名 */
const isSignature = computed(() => signatureConfig.value.enabled)

const rollbackTargets = computed(() => instanceRaw.value?.rollback_targets || [])

const canRollback = computed(() => {
	return canAct.value && rollbackConfig.value.enabled && rollbackTargets.value.length > 0
})

const transferCandidates = computed(() => {
	return (instanceRaw.value?.transfer_candidates || []).map((id) => ({
		id,
		name: formatPlatformUserName(userNameMap.value, id)
	}))
})

const canTransfer = computed(() => canAct.value && transferCandidates.value.length > 0)

const addSignCandidates = computed(() => {
	return (instanceRaw.value?.add_sign_candidates || []).map((id) => ({
		id,
		name: formatPlatformUserName(userNameMap.value, id)
	}))
})

const addSignModes = computed(() => instanceRaw.value?.add_sign_modes || [])

const canAddSign = computed(() => {
	return canAct.value && addSignCandidates.value.length > 0 && addSignModes.value.length > 0
})

const canSaveForm = computed(() => {
	if (detailMode.value === 'todo') return canAct.value && editableFieldIds.value.size > 0
	if (canEditByInitiator.value) return true
	return false
})

const formEditable = computed(() => canSaveForm.value)

// 审批中改数据，公式跟着重算；空值保持空，不补默认值
const { rememberLoadedRecord, initRuntimeDefaults, pauseRuntimeDefaults } = useRuntimeDefaults({
	runtimeFields,
	formData,
	mode: computed(() => (formEditable.value ? 'edit' : 'view')),
	editable: formEditable,
	payloadMode: computed(() => (canEditByInitiator.value ? 'edit' : 'approval'))
})

/** 审批人只交节点授权的字段；发起人改退回 / 撤回的单子按普通编辑交，算好的公式一起存 */
const buildFormPayload = () => buildSubmitPayload(
	runtimeFields.value,
	formData,
	runtimeFlatFields.value,
	{ mode: canEditByInitiator.value ? 'edit' : 'approval' }
)

const serializeFormState = () => {
	try {
		const { root_values, subform_values } = buildFormPayload()
		return JSON.stringify({ root_values, subform_values })
	} catch {
		return ''
	}
}

const formDirty = computed(() => {
	if (!canSaveForm.value) return false
	return serializeFormState() !== formBaselineKey.value
})

/** 打开时接口给的原样值，不加工：保存时告诉服务端「改之前是什么」 */
let loadedRaw = null
/** 刚才那次保存，哪几个公式没有重新计算；没有就是空 */
let keptTip = ''

const captureFormBaseline = () => {
	formBaselineKey.value = serializeFormState()
}

const myTaskSummary = computed(() => {
	if (detailMode.value !== 'done' || !myTask.value) {
		return { nodeName: '', resultLabel: '', completedAt: '' }
	}
	return {
		nodeName: myTask.value.node_name || myTask.value.node_id || '',
		resultLabel: approvalResultLabel(myTask.value.action),
		completedAt: formatApprovalDateTime(
			myTask.value.completed_at || instanceRaw.value?.ended_at || ''
		)
	}
})

const resultValueClass = computed(() => {
	const label = myTaskSummary.value.resultLabel || ''
	if (label.includes('拒绝')) return 'title-meta-value--bad'
	if (label.includes('同意') || label.includes('通过')) return 'title-meta-value--ok'
	return ''
})

const pendingHandlerText = computed(() => {
	// 实例详情接口不带 pending_assignee_ids（那是列表接口的字段），按 tasks 里「审批类型 + 待处理」的任务取处理人，
	// 与列表 pendingAssigneesOf 同口径；以前详情页恒显示「-」而列表有人名（E10 P2-10）
	const raw = instanceRaw.value || {}
	let ids = raw.pending_assignee_ids || raw.pendingAssigneeIds || []
	if (!ids.length && Array.isArray(raw.tasks)) {
		ids = [...new Set(raw.tasks
			.filter((t) => t && String(t.status) === 'pending' && (!t.task_type || t.task_type === 'approve'))
			.map((t) => t.assignee_id)
			.filter((id) => id !== undefined && id !== null && id !== ''))]
	}
	if (!ids.length) return '-'
	return ids.map((id) => formatPlatformUserName(userNameMap.value, id)).join('、')
})

const rollbackTargetLabels = computed(() => {
	return rollbackTargets.value.map((item) => item.node_name || item.node_id || '节点')
})

const transferCandidateLabels = computed(() => transferCandidates.value.map((item) => item.name))

const ROLLBACK_PICKER_PLACEHOLDER = '请选择退回的节点'
const TRANSFER_PICKER_PLACEHOLDER = '请选择转交的成员'

/** picker 首项占位，index 0 = 未选；真实数据 index - 1 */
const rollbackPickerRange = computed(() => {
	if (!rollbackTargetLabels.value.length) return [ROLLBACK_PICKER_PLACEHOLDER]
	return [ROLLBACK_PICKER_PLACEHOLDER, ...rollbackTargetLabels.value]
})

const transferPickerRange = computed(() => {
	if (!transferCandidateLabels.value.length) return [TRANSFER_PICKER_PLACEHOLDER]
	return [TRANSFER_PICKER_PLACEHOLDER, ...transferCandidateLabels.value]
})

const selectedRollbackTarget = computed(() => {
	const idx = rollbackPickerIndex.value
	if (idx <= 0) return null
	return rollbackTargets.value[idx - 1] || null
})

const selectedTransferCandidate = computed(() => {
	const idx = transferPickerIndex.value
	if (idx <= 0) return null
	return transferCandidates.value[idx - 1] || null
})

const actionOptionPickerRange = computed(() => {
	if (actionOptionPicker.value === 'rollback') return rollbackPickerRange.value
	if (actionOptionPicker.value === 'transfer') return transferPickerRange.value
	return []
})

const actionOptionPickerTitle = computed(() => {
	const map = {
		rollback: '选择退回节点',
		transfer: '选择转交成员'
	}
	return map[actionOptionPicker.value] || ''
})

const ADD_SIGN_MODE_LABELS = {
	before: '前加签',
	after: '后加签',
	parallel: '新增负责人'
}

/** 加签方式弹窗展示文案（仅 UI） */
const ADD_SIGN_MODE_UI = {
	before: { label: '前加签', desc: '当前节点前增加审批人' },
	after: { label: '后加签', desc: '当前节点后增加审批人' },
	parallel: { label: '新增负责人', desc: '与当前节点审批人一起审批' }
}

const addSignSingleModeTip = computed(() => {
	const mode = addSignModes.value[0]
	if (!mode) return ''
	const ui = ADD_SIGN_MODE_UI[mode]
	if (ui) return `${ui.label}：${ui.desc}`
	return ADD_SIGN_MODE_LABELS[mode] || mode
})

const isAddSignCandidateSelected = (id) => {
	return addSignSelectedIds.value.includes(String(id))
}

const toggleAddSignCandidate = (id) => {
	clearActionSheetTip()
	const sid = String(id)
	if (addSignSelectedIds.value.includes(sid)) {
		addSignSelectedIds.value = addSignSelectedIds.value.filter((item) => item !== sid)
		return
	}
	addSignSelectedIds.value = [...addSignSelectedIds.value, sid]
}

const actionDialogIcon = computed(() => {
	const map = {
		rollback: '/static/images/approval-timeline/footer-rollback.svg',
		transfer: '/static/images/approval-timeline/footer-transfer.svg',
		addsign: '/static/images/approval-timeline/footer-addsign.svg'
	}
	return map[actionDialog.value] || ''
})

const showRollbackResumeChoice = computed(() => {
	const target = selectedRollbackTarget.value
	return rollbackConfig.value.resumeMode === 'actor'
		&& String(target?.node_id || '') === ROLLBACK_TARGET_INITIATOR
})

const actionDialogTitle = computed(() => {
	const map = {
		rollback: rollbackConfig.value.label || '退回',
		transfer: '转交',
		addsign: '加签',
		revoke: '撤回'
	}
	return map[actionDialog.value] || ''
})

const actionCommentRequired = computed(() => {
	if (actionDialog.value === 'rollback') return rollbackConfig.value.commentRequired
	return false
})

const actionCommentPlaceholder = computed(() => {
	if (actionDialog.value === 'rollback') {
		return rollbackConfig.value.commentRequired ? '请输入退回意见' : '请输入退回意见（选填）'
	}
	if (actionDialog.value === 'transfer') return '请输入转交意见（选填）'
	if (actionDialog.value === 'addsign') return '请输入加签意见（选填）'
	if (actionDialog.value === 'revoke') return '撤回原因（可选）'
	return '请输入意见'
})

const normalizeInstanceFormData = (formData) => {
	if (!formData || typeof formData !== 'object') return {}
	if (formData.root_values || formData.subform_values) {
		return { ...(formData.root_values || {}), ...(formData.subform_values || {}) }
	}
	return formData
}

const syncTimelineFromInstance = (payload) => {
	timelineItems.value = buildApprovalTimelineItems(payload, userNameMap.value)
}

const loadFormTabFromInstance = async (payload) => {
	if (!systemId.value) {
		formTabError.value = '未关联表单（缺少 systemId）'
		runtimeFields.value = []
		return
	}
	if (!columnId.value && !definitionId.value) {
		formTabError.value = '未关联表单（缺少 columnId / definitionId）'
		runtimeFields.value = []
		return
	}

	formTabError.value = ''
	runtimeFields.value = []
	try {
		const defPayload = await fetchFormDefinition(
			systemId.value,
			columnId.value,
			definitionId.value
		)
		const {
			title,
			fieldSchema,
			definitionId: defId
		} = parseDefinitionSchema(defPayload)

		if (title && !approvalItemData.value.project_title) {
			approvalItemData.value.project_title = title
		}
		if (defId) {
			definitionId.value = String(defId)
		}

		let fields = buildRuntimeFieldList(fieldSchema)
		if (!fields.length) {
			formTabError.value = '暂无表单字段'
			return
		}
		if (!canUseRuntimeWidget(fields)) {
			formTabError.value = '该表单含暂未支持的字段类型'
			return
		}

		fields = applyApprovalFieldPermissions(fields, {
			hiddenIds: hiddenFieldIds.value,
			editableIds: canAct.value ? editableFieldIds.value : null,
			editAll: canEditByInitiator.value
		})

		pauseRuntimeDefaults()
		runtimeFields.value = fields
		runtimeFlatFields.value = flattenRuntimeFields(fields)
		const recordMode = formEditable.value ? 'edit' : 'view'
		resetFormModel(fields, formData, runtimeFlatFields.value, recordMode)

		const snapshotValues = normalizeInstanceFormData(payload.form_data)
		loadedRaw = keepLoaded(payload.form_data, payload.form_data?._subforms)
		const hasHiddenFields = Array.isArray(payload.hidden_field_ids) && payload.hidden_field_ids.length > 0

		if (!hasHiddenFields && recordId.value && definitionId.value) {
			try {
				const recordPayload = await fetchFormInstanceDetail({
					systemId: systemId.value,
					columnId: columnId.value,
					definitionId: definitionId.value,
					mongoInstanceId: recordId.value
				})
				loadedRaw = keepLoaded(recordPayload?.root_values, recordPayload?.subform_values)
				applyRecordToModel(
					fields,
					parseRecordPayload(recordPayload),
					formData
				)
			} catch {
				applyRecordToModel(fields, snapshotValues, formData)
			}
		} else if (Object.keys(snapshotValues).length > 0) {
			applyRecordToModel(fields, snapshotValues, formData)
		}

		rememberLoadedRecord()
		pruneHiddenRelationValues(fields, formData, recordMode, runtimeFlatFields.value)
		captureFormBaseline()
		await initRuntimeDefaults()
	} catch (e) {
		runtimeFields.value = []
		formTabError.value = e?.message || '加载表单失败'
	}
}

const loadApprovalDetail = async () => {
	const query = { system_id: systemId.value }
	if (taskId.value && detailMode.value !== 'initiated') {
		query.task_id = taskId.value
	}

	const [payload, names] = await Promise.all([
		fetchInstanceDetail(instanceId.value, query),
		loadPlatformUserNameMap(userNameMap.value)
	])
	userNameMap.value = names
	instanceRaw.value = payload

	const sid = systemId.value || payload.system_id || ''
	const cid = payload.column_id || columnId.value || ''
	const columnNameMap = await loadApprovalColumnNameMap(
		sid && cid ? [{ systemId: sid, columnId: cid }] : [],
		{}
	)
	const columnTitle = columnNameMap[`${sid}:${cid}`] || ''

	if (detailMode.value === 'cc' && taskId.value) {
		postTaskRead(taskId.value, { system_id: sid })
			.then(() => {
				isRead.value = '1'
			})
			.catch(() => {})
	} else if (detailMode.value === 'cc') {
		isRead.value = payload.read_at ? '1' : (isRead.value || '0')
	}

	const matchedTask = taskId.value
		? (payload.tasks || []).find((t) => String(t.id || t.task_id) === String(taskId.value))
		: null
	const nodeName = detailMode.value === 'done' || detailMode.value === 'cc'
		? (matchedTask?.node_name || payload.current_node_name || '')
		: (payload.current_node_name || '')
	const title = columnTitle
		|| payload.title
		|| payload.column_name
		|| payload.form_name
		|| (payload.id ? `审批 #${payload.id}` : '审批详情')

	approvalItemData.value = {
		project_title: title,
		node_name: nodeName
	}
	instance.value = {
		applicant: formatPlatformUserName(userNameMap.value, payload.initiator_id)
			|| payload.initiator_name
			|| payload.applicant
			|| payload.creator_name
			|| '',
		start_time: formatApprovalDateTime(payload.created_at || payload.started_at || payload.start_time)
	}

	columnId.value = cid || columnId.value || ''
	recordId.value = payload.form_instance_id || payload.record_id || recordId.value || ''
	definitionId.value = payload.form_definition_id || definitionId.value || ''

	await loadFormTabFromInstance(payload)
	syncTimelineFromInstance(payload)
}

const goBackToList = () => {
	const url = getApprovalListPathByMode(detailMode.value)
	uni.navigateBack({
		fail: () => {
			uni.redirectTo({ url })
		}
	})
}

const saveFormEdits = async (submitMode) => {
	if (!recordId.value || !definitionId.value) {
		throw new Error('缺少表单实例信息')
	}
	// 没传完的附件不算改动，不先拦的话会悄悄丢掉
	const uploadingMessage = findUploadingFieldMessage(runtimeFields.value, formData, runtimeFlatFields.value)
	if (uploadingMessage) throw new Error(uploadingMessage)
	pruneHiddenRelationValues(runtimeFields.value, formData, 'edit', runtimeFlatFields.value)
	if (submitMode === 'submit') {
		const result = validateFormModel(runtimeFields.value, formData, runtimeFlatFields.value)
		if (!result.ok) {
			throw new Error(result.message || '请完善表单')
		}
	} else if (!formDirty.value) {
		return
	}
	// 审批人只发改过的字段：没动过的旧值发回去会盖掉别人刚改的。发起人改退回 / 撤回的单子是整张重交，照旧全发
	const partial = !submitMode && !canEditByInitiator.value
	let values = buildFormPayload()
	if (partial && formBaselineKey.value) {
		values = pickChangedPayload(JSON.parse(formBaselineKey.value), values)
		if (!values) return
	}
	const { root_values, subform_values } = values
	const payload = {
		systemId: systemId.value,
		columnId: columnId.value,
		definitionId: definitionId.value,
		mongoInstanceId: recordId.value,
		root_values,
		subform_values,
		...(partial ? pickBaseValues(loadedRaw, values) : {})
	}
	if (submitMode === 'submit') {
		payload.submit_mode = 'submit'
	}
	keptTip = ''
	let res
	try {
		res = await patchFormInstance(payload)
	} catch (e) {
		throw Object.assign(e, { atSave: true })
	}
	loadedRaw = advanceLoaded(loadedRaw, values, res)
	keptTip = describeKeptFormulas(res)
	return res || {}
}

/** 有公式没重算：别让人以为批的是新值，先问一声。返回 false 表示先不办 */
const confirmKept = async (loadingTitle) => {
	if (!keptTip) return true
	const content = `内容已保存，但${keptTip}。要继续办理吗？`
	uni.hideLoading()
	const go = await new Promise((resolve) => uni.showModal({ title: '请确认', content, confirmText: '继续', cancelText: '先不办', success: (r) => resolve(r.confirm === true), fail: () => resolve(false) }))
	if (go) {
		uni.showLoading({ title: loadingTitle, mask: true })
		return true
	}
	closeActionDialog()
	showRight.value = false
	await loadApprovalDetail().catch(() => {})
	return false
}

/** 说得清的失败：弹层开着就写在弹层里，否则用弹窗，免得一闪就没。返回 false 表示照原来的提示 */
const showFailure = async (e, { saved = false, acting = true, sheet = false } = {}) => {
	const failure = e?.atSave ? describeSaveFailure(e, acting) : acting ? describeActionFailure(e, saved) : null
	if (!failure) return false
	if (sheet && !failure.gone) {
		showActionSheetTip(failure.text)
		return true
	}
	await new Promise((resolve) => uni.showModal({ title: failure.title, content: failure.text, showCancel: false, confirmText: '知道了', complete: resolve }))
	if (failure.gone) {
		closeActionDialog()
		showRight.value = false
		await loadApprovalDetail().catch(() => {})
	}
	return true
}

const handleSaveForm = async () => {
	const uploadingMessage = findUploadingFieldMessage(runtimeFields.value, formData, runtimeFlatFields.value)
	if (uploadingMessage || !formDirty.value) {
		uni.showToast({ title: uploadingMessage || '表单没有改动', icon: 'none' })
		return
	}
	try {
		uni.showLoading({ title: '保存中…', mask: true })
		await saveFormEdits()
		captureFormBaseline()
		uni.hideLoading()
		if (!keptTip) uni.showToast({ title: '已保存', icon: 'success' })
		formSaveRefreshing.value = true
		try {
			await loadApprovalDetail()
		} catch (reloadErr) {
			uni.showToast({ title: reloadErr?.message || '刷新详情失败', icon: 'none' })
		}
		if (keptTip) uni.showModal({ title: '已保存', content: `${keptTip}。`, showCancel: false, confirmText: '知道了' })
	} catch (e) {
		uni.hideLoading()
		if (await showFailure(e, { acting: false })) return
		uni.showToast({ title: e?.message || '保存失败', icon: 'none' })
	} finally {
		formSaveRefreshing.value = false
	}
}

const handleResubmit = async () => {
	try {
		let startProblem = null
		await runWithActionLoading(async () => {
			startProblem = readApprovalStartProblem(await saveFormEdits('submit'))
			if (startProblem) return
			uni.showToast({ title: '已重新提交', icon: 'success' })
			if (isRevokedInstance.value) {
				setTimeout(() => goBackToList(), 500)
				return
			}
			await loadApprovalDetail()
		}, '提交中…')
		if (startProblem) {
			await showApprovalStartProblem(startProblem)
			// 退回草稿的单据要去列表「草稿」里接着改，这一页已经没有可操作的了
			if (startProblem.isDraft) goBackToList()
			else await loadApprovalDetail()
		}
	} catch (e) {
		uni.showToast({ title: e?.message || '重新提交失败', icon: 'none' })
	}
}

const showActionSheetTip = (message) => {
	actionSheetTip.value = message
}

const clearActionSheetTip = () => {
	actionSheetTip.value = ''
}

const resetInlineSignature = () => {
	actionSignatureUrl.value = ''
	approveRejectSignatureUrl.value = ''
	actionSignatureRef.value?.reset?.()
	approveRejectSignatureRef.value?.reset?.()
}

const openActionDialog = (type) => {
	actionDialog.value = type
	actionComment.value = ''
	actionOptionPicker.value = ''
	actionSheetTip.value = ''
	rollbackPickerIndex.value = 0
	rollbackResumeMode.value = 'restart'
	transferPickerIndex.value = 0
	addSignModeIndex.value = 0
	addSignSelectedIds.value = []
	resetInlineSignature()
	nextTick(() => actionSignatureRef.value?.initPad?.())
}

const closeActionDialog = () => {
	actionOptionPicker.value = ''
	actionDialog.value = ''
	actionComment.value = ''
	actionSheetTip.value = ''
	resetInlineSignature()
}

const openActionOptionPicker = (type) => {
	const rangeMap = {
		rollback: rollbackPickerRange.value,
		transfer: transferPickerRange.value
	}
	const range = rangeMap[type] || []
	if (range.length <= 1) {
		showActionSheetTip('暂无选项')
		return
	}
	clearActionSheetTip()
	actionOptionPicker.value = type
	if (type === 'rollback') actionOptionTempIndex.value = rollbackPickerIndex.value
	else if (type === 'transfer') actionOptionTempIndex.value = transferPickerIndex.value
}

const closeActionOptionPicker = () => {
	actionOptionPicker.value = ''
}

const onActionOptionPickerChange = (e) => {
	actionOptionTempIndex.value = Number(e.detail.value?.[0]) || 0
}

const confirmActionOptionPicker = () => {
	if (actionOptionPicker.value === 'rollback') {
		rollbackPickerIndex.value = actionOptionTempIndex.value
	} else if (actionOptionPicker.value === 'transfer') {
		transferPickerIndex.value = actionOptionTempIndex.value
	}
	clearActionSheetTip()
	actionOptionPicker.value = ''
}

const resolveSignatureFileIdForSubmit = async (signatureDataUrl) => {
	if (!signatureConfig.value.enabled) return undefined
	const tip = validateSignatureRequired(signatureConfig.value, !!signatureDataUrl)
	if (tip) {
		throw new Error(tip)
	}
	if (!signatureDataUrl) return undefined
	return uploadApprovalSignature(signatureDataUrl, instanceId.value)
}

const buildActionDialogPayload = () => {
	if (actionDialog.value === 'revoke') {
		return {
			revoke: true,
			comment: normalizeActionComment(actionComment.value)
		}
	}

	const comment = normalizeActionComment(actionComment.value)
	let data = { system_id: systemId.value, comment }

	if (actionDialog.value === 'rollback') {
		const target = selectedRollbackTarget.value
		if (!target?.node_id) {
			return { error: '请选择退回节点' }
		}
		if (actionCommentRequired.value && !actionComment.value.trim()) {
			return { error: '请填写退回意见' }
		}
		data = {
			...data,
			action: 'rollback',
			target_node_id: target.node_id,
			resume_mode: showRollbackResumeChoice.value ? rollbackResumeMode.value : undefined
		}
	} else if (actionDialog.value === 'transfer') {
		const candidate = selectedTransferCandidate.value
		if (!candidate?.id) {
			return { error: '请选择转交人' }
		}
		data = { ...data, action: 'transfer', assignee_id: candidate.id }
	} else if (actionDialog.value === 'addsign') {
		const mode = addSignModes.value[addSignModeIndex.value]
		if (!mode) {
			return { error: '请选择加签方式' }
		}
		if (!addSignSelectedIds.value.length) {
			return { error: '请选择加签人' }
		}
		data = {
			...data,
			action: 'addsign',
			assignee_ids: addSignSelectedIds.value.map((id) => {
				const num = Number(id)
				return Number.isNaN(num) ? id : num
			}),
			sign_mode: mode
		}
	} else {
		return { error: '未知操作' }
	}

	return { data }
}

const askSaveFormFirst = () => new Promise((resolve) => {
	uni.showModal({
		title: '表单改动还没保存',
		content: '要把刚才的改动一起保存吗？',
		confirmText: '保存',
		cancelText: '不保存',
		success: (res) => resolve(res.confirm === true),
		fail: () => resolve(false)
	})
})

const submitActionDialog = async () => {
	const payload = buildActionDialogPayload()
	if (payload.error) {
		showActionSheetTip(payload.error)
		return
	}
	clearActionSheetTip()

	// 退回 / 转交 / 加签不会带上表单改动，先问一声，免得填好的内容悄悄没了
	const saveFirst = !payload.revoke && formDirty.value && await askSaveFormFirst()
	let saved = false

	try {
		await runWithActionLoading(async () => {
			if (saveFirst) {
				saved = !!(await saveFormEdits())
				captureFormBaseline()
				if (saved && !(await confirmKept('处理中…'))) return
			}
			if (payload.revoke) {
				await postInstanceRevoke(instanceId.value, {
					system_id: systemId.value,
					comment: payload.comment
				})
				uni.showToast({ title: '已撤回', icon: 'success' })
				closeActionDialog()
				await loadApprovalDetail()
				return
			}

			const signatureFileId = await resolveSignatureFileIdForSubmit(actionSignatureUrl.value)
			const actionData = { ...payload.data }
			if (signatureFileId != null && signatureFileId !== '') {
				actionData.signature_file_id = signatureFileId
			}

			await postTaskAction(taskId.value, actionData)
			uni.showToast({ title: '操作成功', icon: 'success' })
			closeActionDialog()
			goBackToList()
		}, '提交中…')
	} catch (e) {
		if (!payload.revoke && await showFailure(e, { saved, sheet: !!actionDialog.value })) return
		const message = e?.message || '操作失败'
		if (actionDialog.value) {
			showActionSheetTip(message)
		} else {
			uni.showToast({ title: message, icon: 'none' })
		}
	}
}

const syncNavigationTitle = () => {
	uni.setNavigationBarTitle({
		title: getApprovalListNavTitle({
			approvalType: paramApprovalType.value,
			mode: detailMode.value
		})
	})
}

const fetchData = async () => {
	pageInitializing.value = true
	try {
		await loadApprovalDetail()
		syncNavigationTitle()
	} catch (e) {
		formTabError.value = e?.message || '加载审批详情失败'
		uni.showToast({ title: formTabError.value, icon: 'none' })
	} finally {
		pageInitializing.value = false
	}
}

const handleApproved = (type) => {
	actionType.value = type
	showRight.value = true
	opinionText.value = ''
	actionSheetTip.value = ''
	resetInlineSignature()
	nextTick(() => approveRejectSignatureRef.value?.initPad?.())
}

const submitDoAction = async () => {
	if (!taskId.value) {
		uni.showToast({ title: '缺少 taskId', icon: 'none' })
		return
	}

	const savedSignature = signatureUrl.value || approveRejectSignatureUrl.value
	const savedOpinion = opinionText.value.trim()
	const loadingTitle = actionType.value === '1' ? '提交中…' : '拒绝中…'
	let saved = false

	try {
		await runWithActionLoading(async () => {
			if (canSaveForm.value) {
				saved = !!(await saveFormEdits())
				captureFormBaseline()
				if (saved && !(await confirmKept(loadingTitle))) return
			}

			const data = {
				system_id: systemId.value,
				action: actionType.value === '1' ? TASK_PRIMARY_ACTION.approve : TASK_PRIMARY_ACTION.reject,
				comment: normalizeActionComment(savedOpinion)
			}
			const signatureFileId = await resolveSignatureFileIdForSubmit(savedSignature)
			if (signatureFileId != null && signatureFileId !== '') {
				data.signature_file_id = signatureFileId
			}
			const res = await postTaskAction(taskId.value, data)

			if (actionType.value === '1' && isSignature.value && savedSignature) {
				activeTab.value = 1
			}

			showRight.value = false
			showSignature.value = false
			currentStep.value = 0
			uni.showToast({
				title: actionType.value === '1' ? todoActionLabels.value.done : '已拒绝',
				icon: 'success'
			})
			opinionText.value = ''
			resetSignatureState()
			resetInlineSignature()

			// 待办详情：同意/拒绝后回到列表（与转交/加签一致；拒绝后实例非 running 也不留详情页）
			if (detailMode.value === 'todo') {
				setTimeout(() => goBackToList(), 500)
			} else {
				await loadApprovalDetail()
			}
		}, loadingTitle)
	} catch (e) {
		if (await showFailure(e, { saved, sheet: showRight.value })) return
		if (showRight.value) {
			showActionSheetTip(e?.message || '操作失败')
		} else {
			uni.showToast({ title: e?.message || '操作失败', icon: 'none' })
		}
	}
}

const handleApprovedConfirm = () => {
	clearActionSheetTip()
	submitDoAction()
}

const handleApprovedCanCle = () => {
	showRight.value = false
	opinionText.value = ''
	actionSheetTip.value = ''
	resetInlineSignature()
}

const handlePreviewSignature = (url) => {
	if (!url) return
	signaturePreviewUrl.value = url
	signaturePreviewVisible.value = true
}

const closeSignaturePreview = () => {
	signaturePreviewVisible.value = false
}

const initSignaturePad = () => {
	nextTick(() => {
		nextTick(() => {
			signaturePadRef.value?.init()
		})
	})
}

const resetSignatureState = () => {
	signatureUrl.value = ''
	isShowSignatureCanvas.value = true
	hasSignatureDrawn.value = false
	signaturePadRef.value?.clear()
}

const handleSignature = () => {
	actionType.value = '1'
	showSignature.value = true
	currentStep.value = 0
	opinionText.value = ''
	isShowSignatureCanvas.value = signatureUrl.value === ''
	if (isShowSignatureCanvas.value) {
		initSignaturePad()
	}
}

const handleSignatureConfirm = async () => {
	try {
		const url = await signaturePadRef.value?.confirm()
		signatureUrl.value = url
		isShowSignatureCanvas.value = false
		nextStep()
	} catch (err) {
		uni.showToast({ title: err.message || '请先签署您的姓名', icon: 'none' })
	}
}

const handleSignatureAgain = () => {
	isShowSignatureCanvas.value = true
	initSignaturePad()
}

const handleSignatureClear = () => {
	signaturePadRef.value?.clear()
	hasSignatureDrawn.value = false
}

const nextStep = () => {
	if (currentStep.value < 1) currentStep.value++
}

const prevStep = () => {
	if (currentStep.value > 0) {
		currentStep.value--
		isShowSignatureCanvas.value = signatureUrl.value === ''
		if (isShowSignatureCanvas.value) {
			initSignaturePad()
		}
	}
}

const handleSignatureSubmit = () => {
	if (!signatureUrl.value) {
		uni.showToast({ title: '请先完成签字', icon: 'none' })
		return
	}
	submitDoAction()
}

const handleSignatureCanCle = (status) => {
	if (status === 1 && isShowSignatureCanvas.value) {
		handleSignatureClear()
	} else {
		resetSignatureState()
	}
	opinionText.value = ''
	showSignature.value = false
	currentStep.value = 0
}

const isOverlayOpen = computed(() =>
	!!actionDialog.value || showRight.value || showSignature.value || signaturePreviewVisible.value
)

watch(isOverlayOpen, (open) => {
	if (open) overlayScrollHold.hold()
	else overlayScrollHold.release()
})

watch(pageInitializing, (initializing) => {
	if (!initializing) scheduleScrollLayout()
})

onReady(() => {
	bindViewportListener()
	scheduleScrollLayout()
})

onShow(() => {
	if (!detailAlive) return
	scheduleScrollLayout()
	if (isOverlayOpen.value) overlayScrollHold.hold()
})

onHide(() => {
	overlayScrollHold.release()
})

onBeforeUnmount(() => {
	detailAlive = false
	unbindViewportListener()
	overlayScrollHold.release()
})

onLoad((options) => {
	try {
		const parsed = parseApprovalDetailQuery(options)
		paramApprovalType.value = parsed.approvalType
		detailMode.value = parsed.mode
		syncNavigationTitle()
		taskId.value = parsed.taskId
		instanceId.value = parsed.instanceId
		systemId.value = parsed.systemId
		columnId.value = parsed.columnId
		recordId.value = parsed.recordId
		isRead.value = parsed.isRead
		approvalTag.value = options.approvalTag || ''
		fetchData()
	} catch (e) {
		pageInitializing.value = false
		formTabError.value = e?.message || '参数错误'
		uni.showToast({ title: formTabError.value, icon: 'none' })
	}
})
</script>

<style>
page {
	height: 100%;
	overflow: hidden;
}
</style>

<style scoped>
.app {
	overflow: hidden;
	height: 100%;
	display: flex;
	flex-direction: column;
	background: #f5f7fb;
	box-sizing: border-box;
}

.app--scroll-locked {
	overflow: hidden;
}

.app--scroll-locked .scroll-container {
	pointer-events: none;
	touch-action: none;
}

.detail-save-mask {
	position: fixed;
	inset: 0;
	z-index: 150;
	display: flex;
	align-items: center;
	justify-content: center;
	background: rgba(255, 255, 255, 0.72);
}

.detail-save-mask__panel {
	display: flex;
	flex-direction: column;
	align-items: center;
	gap: 16rpx;
}

.detail-save-mask__text {
	font-size: 26rpx;
	color: #969799;
}

.detail-save-mask__spinner {
	width: 64rpx;
	height: 64rpx;
	border: 5rpx solid #eef3ff;
	border-top-color: #377fff;
	border-radius: 50%;
	animation: detail-save-mask-spin 0.75s linear infinite;
}

@keyframes detail-save-mask-spin {
	to {
		transform: rotate(360deg);
	}
}

.heigth100 {
	height: 100%;
}

.flex-center {
	display: flex;
	justify-content: center;
	align-items: center;
}

.flex-between {
	display: flex;
	justify-content: space-between;
	align-items: stretch;
	gap: 8rpx;
}

.form-tab-empty {
	padding: 48rpx 32rpx;
	text-align: center;
}

.form-tab-empty-text {
	font-size: 28rpx;
	color: #969799;
	line-height: 1.6;
}

.container {
	flex: 1;
	display: flex;
	flex-direction: column;
	min-height: 0;
	height: 100%;
	box-sizing: border-box;
}

.approval-process-bar {
	display: flex;
	padding: 24rpx 24rpx 20rpx;
	z-index: 1;
	background: linear-gradient(180deg, #1989fa 0%, #dbeafe 42%, #f5f7fb 100%);
}

.approval-process-title {
	width: 100%;
	background: #fff;
	margin: 0;
	border-radius: 16rpx;
	padding: 32rpx 28rpx;
	box-shadow: 0 8rpx 24rpx rgba(25, 137, 250, 0.08);
	box-sizing: border-box;
}

.approval-process-title-inner {
	width: 100%;
}

.title-main-row {
	display: flex;
	align-items: flex-start;
	justify-content: space-between;
	gap: 16rpx;
	margin-bottom: 20rpx;
}

.title-main {
	flex: 1;
	min-width: 0;
	font-size: 30rpx;
	font-weight: 600;
	color: #323233;
	line-height: 1.5;
}

.title-inline-badge {
	flex-shrink: 0;
	margin-top: 2rpx;
}

.title-meta-list {
	display: flex;
	flex-direction: column;
	gap: 12rpx;
}

.title-meta-row {
	display: flex;
	align-items: flex-start;
	font-size: 24rpx;
	line-height: 1.5;
}

.title-meta-row--badge {
	align-items: center;
}

.title-meta-label {
	flex-shrink: 0;
	width: 132rpx;
	color: #969799;
}

.title-meta-label::after {
	content: '：';
}

.title-meta-value {
	flex: 1;
	min-width: 0;
	color: #323233;
	word-break: break-all;
}

.title-meta-value--ok {
	color: #67c23a;
	font-weight: 500;
}

.title-meta-value--bad {
	color: #f56c6c;
	font-weight: 500;
}

.title-meta-value--result {
	font-weight: 500;
}

.status-badge {
	padding: 4rpx 12rpx;
	border-radius: 8rpx;
	border-width: 1px;
	border-style: solid;
	box-sizing: border-box;
}

.status-badge-text {
	font-size: 22rpx;
	line-height: 1.4;
}

.paused-warning-bar {
	margin: 0 30rpx 16rpx;
	padding: 20rpx 24rpx;
	background: #fdf6ec;
	border: 1px solid #f5dab1;
	border-radius: 8rpx;
	box-sizing: border-box;
}

.paused-warning-text {
	font-size: 24rpx;
	color: #e6a23c;
	line-height: 1.5;
}

.read-status-tag {
	font-size: 22rpx;
	color: #fff;
	padding: 4rpx 14rpx;
	border-radius: 8rpx;
	line-height: 1.4;
}

.read-status-tag--unread {
	background: #9e9e9e;
}

.read-status-tag--read {
	background: #4caf50;
}

.content-tabs {
	flex: 1;
	display: flex;
	flex-direction: column;
	min-height: 0;
	overflow: hidden;
	background: #f5f7fb;
}

.content-tabs__body {
	flex: 1;
	display: flex;
	flex-direction: column;
	min-height: 0;
	overflow: hidden;
}

.tabs-header {
	display: flex;
	flex-shrink: 0;
	border-bottom: 1px solid #eee;
	background: #fff;
}

.tab-header-item {
	flex: 1;
	text-align: center;
	padding: 24rpx 0;
}

.tab-header-item--active {
	border-bottom: 4rpx solid #377fff;
}

.tab-header-text {
	font-size: 28rpx;
	color: #646566;
}

.tab-header-item--active .tab-header-text {
	color: #377fff;
	font-weight: 500;
}

.scroll-container {
	position: relative;
	flex: 1;
	min-height: 0;
	width: 100%;
	overflow: hidden;
	background: #f5f7fb;
}

/* H5 的 scroll-view 内容层默认 height:100%，手机 WebView 不会因此产生可滚动高度 */
/* #ifdef H5 */
.scroll-container :deep(.uni-scroll-view) {
	height: 100%;
	max-height: 100%;
	-webkit-overflow-scrolling: touch;
	overscroll-behavior: contain;
}

.scroll-container :deep(.uni-scroll-view-content) {
	height: auto !important;
	min-height: 100%;
}
/* #endif */

.scroll-inner {
	min-height: 100%;
	box-sizing: border-box;
}

.approval-process-con {
	background: #f5f7fb;
	padding: 24rpx;
	box-sizing: border-box;
}

.zwsj-wrapped {
	text-align: center;
	margin: 160rpx auto;
	flex-direction: column;
}

.zwsj-img {
	width: 200rpx;
	height: 200rpx;
	margin-bottom: 16rpx;
}

.zwsj {
	text-align: center;
	color: #b5b8bc;
	font-size: 28rpx;
}

.history-list {
	padding: 4rpx 0;
}

.history-item {
	display: flex;
	align-items: stretch;
	padding-bottom: 24rpx;
}

.history-item:last-child {
	padding-bottom: 0;
}

.history-axis {
	width: 56rpx;
	display: flex;
	flex-direction: column;
	align-items: center;
	flex-shrink: 0;
	padding-top: 28rpx;
}

.history-dot {
	width: 44rpx;
	height: 44rpx;
	border-radius: 50%;
	display: flex;
	align-items: center;
	justify-content: center;
	flex-shrink: 0;
}

.history-dot__icon {
	width: 24rpx;
	height: 24rpx;
}

.history-line {
	flex: 1;
	width: 0;
	border-left: 2rpx dashed #dcdfe6;
	min-height: 32rpx;
	margin: 8rpx 0;
}

.history-card {
	position: relative;
	flex: 1;
	min-width: 0;
	margin-left: 12rpx;
	padding: 24rpx 120rpx 24rpx 24rpx;
	background: #fff;
	border: 1px solid #ebeef5;
	border-radius: 16rpx;
	box-sizing: border-box;
}

.history-card__badge {
	position: absolute;
	top: 20rpx;
	right: 20rpx;
	padding: 4rpx 16rpx;
	font-size: 22rpx;
	line-height: 1.45;
	border-radius: 8rpx;
	white-space: nowrap;
}

.history-card__badge--start {
	color: #409eff;
	background: #ecf5ff;
}

.history-card__badge--ok {
	color: #67c23a;
	background: #f0f9eb;
}

.history-card__badge--warn {
	color: #e6a23c;
	background: #fdf6ec;
}

.history-card__badge--bad {
	color: #f56c6c;
	background: #fef0f0;
}

.history-card__time {
	display: block;
	font-size: 24rpx;
	color: #909399;
	line-height: 1.4;
	margin-bottom: 12rpx;
}

.history-card__headline {
	display: block;
	font-size: 28rpx;
	color: #303133;
	font-weight: 500;
	line-height: 1.45;
	margin-bottom: 8rpx;
	word-break: break-all;
}

.history-card__desc {
	display: block;
	font-size: 26rpx;
	color: #606266;
	line-height: 1.45;
	word-break: break-all;
}

.approval-form-tip {
	margin-bottom: 16rpx;
	padding: 16rpx 20rpx;
	background: #eef3ff;
	border-radius: 12rpx;
}

.approval-form-tip-text {
	font-size: 24rpx;
	color: #377fff;
	line-height: 1.5;
}

.footer-primary-row--gap-top {
	margin-top: 20rpx;
}

.footer-wrapped {
	position: fixed;
	bottom: 0;
	left: 0;
	right: 0;
	background: #fff;
	border-top: none;
	border-radius: 32rpx 32rpx 0 0;
	padding: 28rpx 32rpx 20rpx;
	padding-bottom: calc(20rpx + env(safe-area-inset-bottom));
	z-index: 100;
	box-shadow: 0 -4rpx 24rpx rgba(15, 23, 42, 0.06);
}

.footer-actions {
	display: flex;
	flex-direction: column;
	gap: 0;
}

.footer-unsaved-bar {
	display: flex;
	align-items: center;
	justify-content: space-between;
	margin-bottom: 16rpx;
	padding: 12rpx 16rpx;
	background: #eff6ff;
	border-radius: 12rpx;
}

.footer-unsaved-text {
	font-size: 24rpx;
	color: #1677ff;
}

.footer-unsaved-save {
	font-size: 24rpx;
	color: #1677ff;
	font-weight: 600;
}

.footer-secondary-row {
	display: flex;
	align-items: stretch;
	min-height: 108rpx;
	margin-bottom: 24rpx;
}

.footer-secondary-item {
	flex: 1;
	display: flex;
	flex-direction: column;
	align-items: center;
	justify-content: center;
	padding: 8rpx 0;
	background: transparent;
	box-sizing: border-box;
}

.footer-secondary-item + .footer-secondary-item {
	border-left: 1px solid #e8ecf0;
}

.footer-secondary-icon {
	width: 40rpx;
	height: 40rpx;
	margin-bottom: 10rpx;
	flex-shrink: 0;
}

.footer-secondary-label {
	font-size: 24rpx;
	color: #334155;
	line-height: 1.3;
	font-weight: 400;
}

.footer-primary-row {
	display: flex;
	gap: 20rpx;
}

.footer-btn {
	flex: 1;
	height: 88rpx;
	padding: 0;
	margin: 0;
	font-size: 30rpx;
	font-weight: 500;
	line-height: 88rpx;
	border-radius: 16rpx;
	box-sizing: border-box;
}

.footer-btn::after {
	border: none;
}

.footer-btn--reject {
	color: #f5222d;
	background: #fff;
	border: 1px solid #f5222d;
}

.footer-btn--approve {
	color: #fff;
	background: #1677ff;
	border: none;
}

.footer-btn--ghost {
	color: #323233;
	background: #fff;
	border: 1px solid #ebedf0;
}

.footer-btn--warn {
	color: #ee0a24;
	background: #fff;
	border: 1px solid #ee0a24;
}

.action-sheet {
	position: relative;
	width: 100%;
	background: #fff;
	border-radius: 32rpx 32rpx 0 0;
	padding-bottom: env(safe-area-inset-bottom);
	box-sizing: border-box;
}

.action-sheet__header-badge {
	width: 40rpx;
	height: 40rpx;
	border-radius: 50%;
	display: flex;
	align-items: center;
	justify-content: center;
	flex-shrink: 0;
}

.action-sheet__header-badge--approve {
	background: #1677ff;
}

.action-sheet__header-badge--reject {
	background: #fee2e2;
}

.action-sheet__header-badge-icon {
	width: 24rpx;
	height: 24rpx;
}

.action-sheet__header-badge-icon--reject {
	filter: brightness(0) saturate(100%) invert(27%) sepia(93%) saturate(4151%) hue-rotate(346deg) brightness(96%) contrast(93%);
}

.action-sheet__btn--reject {
	background: #f5222d;
}

.action-sheet__header {
	display: flex;
	align-items: center;
	justify-content: space-between;
	padding: 32rpx 32rpx 24rpx;
	border-bottom: 1px solid #eef1f5;
}

.action-sheet__header-main {
	display: flex;
	align-items: center;
	gap: 12rpx;
	min-width: 0;
}

.action-sheet__header-icon {
	width: 40rpx;
	height: 40rpx;
	flex-shrink: 0;
}

.action-sheet__title {
	font-size: 36rpx;
	font-weight: 600;
	color: #111827;
	line-height: 1.4;
}

.action-sheet__close {
	width: 56rpx;
	height: 56rpx;
	line-height: 52rpx;
	text-align: center;
	font-size: 44rpx;
	color: #94a3b8;
	flex-shrink: 0;
}

.action-sheet__body {
	padding: 28rpx 32rpx 8rpx;
	box-sizing: border-box;
}

.action-field {
	margin-bottom: 28rpx;
}

.action-field:last-child {
	margin-bottom: 0;
}

.action-field__label {
	display: block;
	margin-bottom: 12rpx;
	font-size: 26rpx;
	color: #64748b;
	line-height: 1.4;
}

.action-field__required {
	margin-left: 4rpx;
	font-size: 26rpx;
	color: #f5222d;
	line-height: 1;
}

.action-field__picker {
	display: flex;
	align-items: center;
	justify-content: space-between;
	min-height: 88rpx;
	padding: 0 24rpx;
	background: #fff;
	border: 1px solid #e5eaf0;
	border-radius: 16rpx;
	box-sizing: border-box;
	cursor: pointer;
}

.action-field__picker-text {
	flex: 1;
	min-width: 0;
	font-size: 28rpx;
	color: #334155;
	line-height: 1.4;
}

.action-field__picker-text--placeholder {
	color: #94a3b8;
}

.action-field__arrow {
	flex-shrink: 0;
	margin-left: 12rpx;
	font-size: 32rpx;
	color: #cbd5e1;
	line-height: 1;
}

.action-field__textarea-wrap {
	position: relative;
	background: #fff;
	border: 1px solid #e5eaf0;
	border-radius: 16rpx;
	overflow: hidden;
}

.action-field__textarea {
	width: 100%;
	min-height: 200rpx;
	padding: 20rpx 24rpx 52rpx;
	font-size: 28rpx;
	color: #334155;
	line-height: 1.5;
	box-sizing: border-box;
	background: transparent;
}

.action-field__counter {
	position: absolute;
	right: 20rpx;
	bottom: 16rpx;
	font-size: 24rpx;
	color: #94a3b8;
	line-height: 1.4;
}

.action-radio-group {
	display: flex;
	flex-direction: column;
	gap: 20rpx;
}

.action-radio-item {
	display: flex;
	align-items: flex-start;
	gap: 16rpx;
}

.action-radio-dot {
	flex-shrink: 0;
	width: 36rpx;
	height: 36rpx;
	margin-top: 4rpx;
	border: 2px solid #cbd5e1;
	border-radius: 50%;
	box-sizing: border-box;
}

.action-radio-dot--active {
	border-color: #1677ff;
	background: #1677ff;
	box-shadow: inset 0 0 0 6rpx #fff;
}

.action-radio-content {
	flex: 1;
	min-width: 0;
}

.action-radio-title {
	display: block;
	font-size: 28rpx;
	color: #334155;
	line-height: 1.45;
	font-weight: 500;
}

.action-radio-desc {
	display: block;
	margin-top: 4rpx;
	font-size: 24rpx;
	color: #94a3b8;
	line-height: 1.45;
}

.action-check-group {
	display: flex;
	flex-direction: column;
	gap: 16rpx;
	max-height: 320rpx;
	overflow-y: auto;
}

.action-check-item {
	display: flex;
	align-items: center;
	gap: 16rpx;
	padding: 8rpx 0;
}

.action-check-box {
	flex-shrink: 0;
	width: 36rpx;
	height: 36rpx;
	border: 2px solid #cbd5e1;
	border-radius: 8rpx;
	box-sizing: border-box;
	display: flex;
	align-items: center;
	justify-content: center;
}

.action-check-box--checked {
	border-color: #1677ff;
	background: #1677ff;
}

.action-check-mark {
	font-size: 22rpx;
	color: #fff;
	line-height: 1;
}

.action-check-label {
	flex: 1;
	min-width: 0;
	font-size: 28rpx;
	color: #334155;
	line-height: 1.45;
}

.action-dialog-tip--inline {
	padding: 0;
	margin-top: -8rpx;
}

.action-resume-row {
	display: flex;
	gap: 16rpx;
	margin: -8rpx 0 28rpx;
}

.action-resume-opt {
	flex: 1;
	text-align: center;
	padding: 16rpx;
	font-size: 26rpx;
	border-radius: 16rpx;
	background: #f8fafc;
	border: 1px solid #e5eaf0;
	color: #64748b;
	box-sizing: border-box;
}

.action-resume-opt--active {
	background: #eff6ff;
	border-color: #bfdbfe;
	color: #1677ff;
}

.action-dialog-tip {
	padding: 0 0 28rpx;
	font-size: 26rpx;
	color: #64748b;
	line-height: 1.5;
}

.action-sheet__tip {
	padding: 0 32rpx 16rpx;
	box-sizing: border-box;
}

.action-sheet__tip-text {
	display: block;
	padding: 16rpx 20rpx;
	font-size: 26rpx;
	line-height: 1.45;
	color: #f5222d;
	text-align: center;
	background: #fff1f0;
	border-radius: 12rpx;
}

.action-sheet__footer {
	display: flex;
	gap: 20rpx;
	padding: 24rpx 32rpx 32rpx;
	border-top: 1px solid #eef1f5;
	box-sizing: border-box;
}

.action-sheet__btn {
	flex: 1;
	height: 88rpx;
	margin: 0;
	padding: 0;
	font-size: 30rpx;
	font-weight: 500;
	line-height: 88rpx;
	border-radius: 16rpx;
	box-sizing: border-box;
}

.action-sheet__btn::after {
	border: none;
}

.action-sheet__btn--cancel {
	color: #64748b;
	background: #f5f6f8;
	border: 1px solid #e5eaf0;
}

.action-sheet__btn--confirm {
	color: #fff;
	background: #1677ff;
	border: none;
}

.action-option-mask {
	position: absolute;
	left: 0;
	right: 0;
	top: 0;
	bottom: 0;
	z-index: 20;
	background: #fff;
	display: flex;
	flex-direction: column;
	border-radius: 32rpx 32rpx 0 0;
	overflow: hidden;
}

.action-option-sheet {
	flex: 1;
	width: 100%;
	min-height: 0;
	display: flex;
	flex-direction: column;
	background: #fff;
}

.action-option-sheet__header {
	display: flex;
	align-items: center;
	justify-content: space-between;
	flex-shrink: 0;
	padding: 32rpx 32rpx 24rpx;
	border-bottom: 1px solid #eef1f5;
}

.action-option-sheet__title {
	font-size: 36rpx;
	font-weight: 600;
	color: #111827;
	line-height: 1.4;
}

.action-option-sheet__close {
	width: 56rpx;
	height: 56rpx;
	line-height: 52rpx;
	text-align: center;
	font-size: 44rpx;
	color: #94a3b8;
}

.action-option-sheet .action-sheet__footer {
	flex-shrink: 0;
	margin-top: auto;
}

.action-option-picker-view {
	flex: 1;
	width: 100%;
	height: 0;
	min-height: 240rpx;
}

.action-option-picker-item {
	display: flex;
	align-items: center;
	justify-content: center;
	height: 44px;
}

.action-option-picker-item__text {
	font-size: 30rpx;
	color: #334155;
	line-height: 44px;
}

.popup-mask {
	position: fixed;
	top: 0;
	left: 0;
	right: 0;
	bottom: 0;
	background: rgba(0, 0, 0, 0.5);
	z-index: 1200;
	display: flex;
	align-items: flex-end;
}

.popup-panel {
	width: 100%;
	background: #fff;
	border-radius: 24rpx 24rpx 0 0;
	padding-bottom: env(safe-area-inset-bottom);
}

.popup-Approved-title {
	color: #666;
	padding: 21rpx 0 0 33rpx;
	font-size: 32rpx;
}

.popup-Approved-input {
	border: 1px solid #f1f1f1;
	margin: 23rpx;
}

.popup-textarea {
	width: 100%;
	min-height: 320rpx;
	padding: 16rpx;
	font-size: 28rpx;
	box-sizing: border-box;
}

.popup-Approved-button {
	display: flex;
}

.popup-btn {
	flex: 1;
	border-radius: 0;
	font-size: 30rpx;
}

.popup-btn--primary {
	background: #1989fa;
	color: #fff;
}

.popup-btn--default {
	background: #ccc;
	color: #333;
}

.progress-indicator {
	display: flex;
	justify-content: center;
	align-items: center;
	gap: 20rpx;
	margin-top: 40rpx;
	font-size: 28rpx;
	color: #666;
}

.progress-dot {
	width: 16rpx;
	height: 16rpx;
	border-radius: 50%;
	background: #ddd;
}

.progress-dot.active {
	background: #4caf50;
}

.step-tip {
	display: block;
	font-size: 28rpx;
	color: #767676;
	margin: 23rpx;
}

.showSignature-wrapped {
	border: 1px solid #000;
	background-color: #f5f5f5;
	margin: 23rpx;
	height: 400rpx;
	overflow: hidden;
}

.signature-pad-wrap {
	width: 100%;
	height: 100%;
}

.signature-preview-full {
	width: 100%;
	height: 100%;
}

.signature-echo-wrap {
	margin: 0 23rpx 16rpx;
	padding: 20rpx;
	border: 1px solid #ebedf0;
	border-radius: 12rpx;
	background: #fafafa;
	cursor: pointer;
}

.signature-echo-label {
	display: block;
	font-size: 26rpx;
	color: #646566;
	margin-bottom: 12rpx;
}

.signature-echo-img {
	display: block;
	width: 280rpx;
	height: 120rpx;
	background: #fff;
	border: 1px solid #eee;
}

.popup-btn--danger {
	background: #ee0a24;
	color: #fff;
}

.popup-btn[disabled] {
	opacity: 0.5;
}

.signature-preview-overlay {
	position: fixed;
	top: 0;
	left: 0;
	right: 0;
	bottom: 0;
	z-index: 3000;
	background: rgba(0, 0, 0, 0.92);
	display: flex;
	flex-direction: column;
}

.signature-preview-overlay__toolbar {
	display: flex;
	align-items: center;
	justify-content: space-between;
	padding: calc(20rpx + env(safe-area-inset-top)) 32rpx 20rpx;
	flex-shrink: 0;
}

.signature-preview-overlay__title {
	font-size: 28rpx;
	color: rgba(255, 255, 255, 0.88);
}

.signature-preview-overlay__close {
	width: 64rpx;
	height: 64rpx;
	line-height: 60rpx;
	text-align: center;
	font-size: 48rpx;
	color: #fff;
}

.signature-preview-overlay__body {
	flex: 1;
	display: flex;
	align-items: center;
	justify-content: center;
	padding: 32rpx;
	box-sizing: border-box;
	min-height: 0;
}

.signature-preview-overlay__image {
	width: 100%;
	max-height: 100%;
	background: #fff;
	border-radius: 12rpx;
	padding: 24rpx;
	box-sizing: border-box;
}

.popup-signature-button {
	display: flex;
	flex-wrap: wrap;
	justify-content: center;
	padding: 20rpx;
	gap: 16rpx;
}
</style>
