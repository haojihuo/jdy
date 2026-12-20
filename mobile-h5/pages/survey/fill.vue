<template>
	<view class="fill" :class="{ 'fill--large': largeFontMode }" :style="themeVars">
		<app-nav-bar :title="navTitle" :subtitle="survey && survey.question_count ? `${survey.question_count} 题` : ''" background="#f4f6fb" fallback-url="/pages/home/index" />

		<!-- 载入 / 未找到 -->
		<view v-if="!survey" class="missing">
			<app-icon :name="loadError ? 'search' : 'loader'" :size="88" color="#cbd5e1" :stroke-width="1.6" />
			<text class="missing-title">{{ loadError ? '未找到问卷' : '正在载入…' }}</text>
			<text v-if="loadError" class="missing-desc">{{ loadError }}</text>
			<view v-if="loadError" class="missing-btn" @click="load"><text class="missing-btn-text">重试</text></view>
		</view>

		<!-- 封面 -->
		<scroll-view v-else-if="step === 'cover'" scroll-y class="fill-scroll">
			<view class="cover">
				<image v-if="survey.cover" class="cover-img" :src="survey.cover" mode="aspectFill" />
				<view class="cover-glow" />
				<view class="cover-tag"><text class="cover-tag-text">{{ isExam ? '在线考试' : '问卷调查' }}</text></view>
				<text class="cover-title">{{ survey.title }}</text>
				<text v-if="survey.description" class="cover-desc">{{ survey.description }}</text>
				<view class="cover-meta">
					<text class="cover-meta-item">{{ survey.question_count }} 题</text>
					<text v-if="isExam && survey.exam.timeLimit" class="cover-meta-item">限时 {{ survey.exam.timeLimit }} 分钟</text>
					<text v-if="isExam && survey.exam.totalScore" class="cover-meta-item">满分 {{ survey.exam.totalScore }} 分</text>
					<text v-if="isExam && survey.exam.passScore" class="cover-meta-item">{{ survey.exam.passScore }} 分及格</text>
					<text class="cover-meta-item">{{ survey.requires_login ? '需登录填写' : '访客可填' }}</text>
				</view>
			</view>

			<!-- 身份 -->
			<view class="identity">
				<view v-if="me" class="identity-card identity-card--on">
					<view class="identity-icon identity-icon--login"><app-icon name="user" :size="36" color="#1d4ed8" /></view>
					<view class="identity-body">
						<text class="identity-name">以 {{ me.user_name || displayName || '企业成员' }} 身份填写</text>
						<text class="identity-desc">{{ companyName || '企业成员' }} · 记录可追溯</text>
					</view>
				</view>
				<view v-else-if="state.need_login" class="identity-card identity-card--on" @click="goLogin">
					<view class="identity-icon identity-icon--login"><app-icon name="user" :size="36" color="#1d4ed8" /></view>
					<view class="identity-body">
						<text class="identity-name">需要登录后填写</text>
						<text class="identity-desc">本问卷仅限发起企业的成员，点此登录</text>
					</view>
					<app-icon name="chevron-right" :size="30" color="#94a3b8" />
				</view>
				<view v-else class="identity-card identity-card--on">
					<view class="identity-icon identity-icon--guest"><app-icon name="id-card" :size="36" color="#b45309" /></view>
					<view class="identity-body">
						<text class="identity-name">访客填写</text>
						<text class="identity-desc">无需登录，提交后不可修改</text>
					</view>
				</view>
			</view>

			<view class="start-wrap">
				<view v-if="!state.open" class="closed">
					<app-icon name="alert-circle" :size="30" color="#b45309" />
					<text class="closed-text">{{ state.message || '问卷当前不可填写' }}</text>
				</view>
				<view v-else-if="state.need_login" class="start" @click="goLogin">
					<text class="start-text">登录后填写</text>
				</view>
				<view v-else class="start" @click="start">
					<text class="start-text">{{ isExam ? '开始答题' : '开始填写' }}</text>
				</view>
				<text class="start-note">{{ isExam && survey.exam.timeLimit ? `点击开始后计时，${survey.exam.timeLimit} 分钟后自动交卷。` : '提交即表示同意问卷数据用于发起方统计分析。' }}</text>
			</view>
		</scroll-view>

		<!-- 答题 -->
		<view v-else-if="step === 'answer'" class="answer">
			<view class="answer-head">
				<view v-if="theme.showProgress !== false" class="answer-progress">
					<view class="answer-progress-fill" :style="{ width: progressPercent + '%' }" />
				</view>
				<view class="answer-head-row">
					<text class="answer-count">{{ answeredCount }} / {{ answerableVisible.length }} 题{{ pages.length > 1 ? ` · 第 ${pageIndex + 1} / ${pages.length} 页` : '' }}</text>
					<view v-if="timerOn" class="answer-timer" :class="{ 'answer-timer--warn': remainSec < 120 }">
						<app-icon name="timer" :size="26" :color="remainSec < 120 ? '#ef4444' : '#0f172a'" />
						<text class="answer-timer-text">{{ timerLabel }}</text>
					</view>
					<text v-else class="answer-count">{{ me ? me.user_name || displayName : '访客' }}</text>
				</view>
			</view>

			<scroll-view scroll-y class="answer-scroll" :scroll-into-view="scrollTarget" scroll-with-animation>
				<view v-for="q in currentPage" :key="q.id" :id="`q-${q.id}`" class="q" :class="{ 'q--missing': !!errors[q.id], 'q--section': q.type === 'section' }">
					<!-- 说明段落 -->
					<template v-if="q.type === 'section'">
						<text class="sec-title">{{ q.title }}</text>
						<text v-if="q.props && q.props.content" class="sec-content">{{ q.props.content }}</text>
					</template>

					<template v-else>
						<view class="q-head">
							<text v-if="theme.showNumber !== false" class="q-index">{{ numbers[q.id] }}</text>
							<view class="q-title-wrap">
								<text class="q-title">{{ q.title }}</text>
								<text v-if="q.description" class="q-desc">{{ q.description }}</text>
								<view class="q-tags">
									<text class="q-type">{{ TYPE_LABEL[q.type] }}</text>
									<text v-if="q.exam && q.exam.score" class="q-score">{{ q.exam.score }} 分</text>
									<text v-if="q.required" class="q-required">必填</text>
									<text v-if="q.type === 'checkbox' && (q.props.min || q.props.max)" class="q-hint">{{ q.props.min ? `至少 ${q.props.min} 项` : '' }}{{ q.props.min && q.props.max ? '，' : '' }}{{ q.props.max ? `最多 ${q.props.max} 项` : '' }}</text>
								</view>
							</view>
						</view>

						<!-- 单选 / 判断 / 量表 -->
						<view v-if="q.type === 'radio' || q.type === 'judge' || q.type === 'scale'" class="opts" :class="{ 'opts--row': q.type === 'judge' }">
							<view v-for="(opt, oi) in q.options" :key="opt.id" class="opt" :class="{ 'opt--on': answers[q.id] === opt.id }" @click="setAnswer(q, opt.id)">
								<view class="opt-mark opt-mark--round" :class="{ 'opt-mark--on': answers[q.id] === opt.id }">
									<text class="opt-mark-text">{{ LETTERS[oi] || oi + 1 }}</text>
								</view>
								<view class="opt-body">
									<image v-if="opt.image" class="opt-img" :src="opt.image" mode="aspectFill" @click.stop="previewImage(opt.image)" />
									<text class="opt-text">{{ opt.label }}</text>
									<input v-if="opt.allowInput && answers[q.id] === opt.id" class="opt-input" :value="otherText(q.id, opt.id)" placeholder="请填写" @input="setOther(q.id, opt.id, $event.detail.value)" @click.stop />
								</view>
							</view>
							<view v-if="q.type === 'scale' && (q.props.lowLabel || q.props.highLabel)" class="scale-labels">
								<text class="scale-label">{{ q.props.lowLabel }}</text>
								<text class="scale-label">{{ q.props.highLabel }}</text>
							</view>
						</view>

						<!-- 多选 -->
						<view v-else-if="q.type === 'checkbox'" class="opts">
							<view v-for="(opt, oi) in q.options" :key="opt.id" class="opt" :class="{ 'opt--on': isChecked(q.id, opt.id) }" @click="toggleMulti(q, opt.id)">
								<view class="opt-mark" :class="{ 'opt-mark--on': isChecked(q.id, opt.id) }">
									<app-icon v-if="isChecked(q.id, opt.id)" name="check" :size="24" color="#fff" :stroke-width="3" />
									<text v-else class="opt-mark-text">{{ LETTERS[oi] || oi + 1 }}</text>
								</view>
								<view class="opt-body">
									<image v-if="opt.image" class="opt-img" :src="opt.image" mode="aspectFill" @click.stop="previewImage(opt.image)" />
									<text class="opt-text">{{ opt.label }}</text>
									<input v-if="opt.allowInput && isChecked(q.id, opt.id)" class="opt-input" :value="otherText(q.id, opt.id)" placeholder="请填写" @input="setOther(q.id, opt.id, $event.detail.value)" @click.stop />
								</view>
							</view>
						</view>

						<!-- 下拉 -->
						<picker v-else-if="q.type === 'select'" mode="selector" :range="optionLabels(q)" :value="selectIndex(q)" @change="setAnswer(q, q.options[$event.detail.value].id)">
							<view class="field" :class="{ 'field--empty': !answers[q.id] }">
								<text class="field-text">{{ answers[q.id] ? optionLabel(q, answers[q.id]) : '请选择' }}</text>
								<app-icon name="chevron-down" :size="28" color="#94a3b8" />
							</view>
						</picker>

						<!-- 单行 / 数字 -->
						<view v-else-if="q.type === 'text' || q.type === 'number'" class="txt">
							<input
								class="txt-line"
								:type="inputType(q)"
								:value="answers[q.id] === undefined || answers[q.id] === null ? '' : String(answers[q.id])"
								:placeholder="q.props.placeholder || (q.type === 'number' ? '请输入数字' : '请输入')"
								:maxlength="q.props.maxLength > 0 ? q.props.maxLength : 1000"
								@input="setAnswer(q, $event.detail.value)"
							/>
							<text v-if="q.type === 'number' && q.props.unit" class="txt-unit">{{ q.props.unit }}</text>
						</view>

						<!-- 多行 -->
						<view v-else-if="q.type === 'textarea'" class="txt">
							<textarea class="txt-input" :value="answers[q.id] || ''" :placeholder="q.props.placeholder || '请输入'" :maxlength="q.props.maxLength > 0 ? q.props.maxLength : 5000" auto-height @input="setAnswer(q, $event.detail.value)" />
							<text v-if="q.props.maxLength > 0" class="txt-count">{{ strLen(answers[q.id]) }} / {{ q.props.maxLength }}</text>
						</view>

						<!-- 日期 -->
						<view v-else-if="q.type === 'date'" class="date-row">
							<picker mode="date" :value="datePart(answers[q.id])" @change="setDate(q, $event.detail.value, timePart(answers[q.id]))">
								<view class="field" :class="{ 'field--empty': !datePart(answers[q.id]) }">
									<text class="field-text">{{ datePart(answers[q.id]) || '选择日期' }}</text>
									<app-icon name="calendar" :size="28" color="#94a3b8" />
								</view>
							</picker>
							<picker v-if="q.props.withTime" mode="time" :value="timePart(answers[q.id]) || '09:00'" @change="setDate(q, datePart(answers[q.id]), $event.detail.value)">
								<view class="field field--time" :class="{ 'field--empty': !timePart(answers[q.id]) }">
									<text class="field-text">{{ timePart(answers[q.id]) || '时间' }}</text>
								</view>
							</picker>
						</view>

						<!-- 评分 -->
						<view v-else-if="q.type === 'rating'" class="rate">
							<view class="rate-row">
								<view v-for="n in q.props.max || 5" :key="n" class="rate-star" @click="setAnswer(q, n)">
									<view v-if="q.props.icon === 'number'" class="rate-num" :class="{ 'rate-num--on': (answers[q.id] || 0) >= n }"><text class="rate-num-text">{{ n }}</text></view>
									<app-icon v-else :name="q.props.icon === 'heart' ? 'heart' : q.props.icon === 'like' ? 'thumbs-up' : 'star'" :size="(q.props.max || 5) > 5 ? 40 : 52" :fill="(answers[q.id] || 0) >= n" :color="(answers[q.id] || 0) >= n ? 'var(--sv-color)' : '#cbd5e1'" />
								</view>
							</view>
							<view class="scale-labels">
								<text class="scale-label">{{ q.props.lowLabel }}</text>
								<text v-if="answers[q.id]" class="rate-label">{{ answers[q.id] }} / {{ q.props.max || 5 }}</text>
								<text class="scale-label">{{ q.props.highLabel }}</text>
							</view>
						</view>

						<!-- NPS -->
						<view v-else-if="q.type === 'nps'" class="nps">
							<view class="nps-row">
								<view v-for="n in 11" :key="n" class="nps-cell" :class="{ 'nps-cell--on': answers[q.id] === n - 1 }" @click="setAnswer(q, n - 1)">
									<text class="nps-cell-text">{{ n - 1 }}</text>
								</view>
							</view>
							<view class="scale-labels">
								<text class="scale-label">{{ q.props.lowLabel || '不可能推荐' }}</text>
								<text class="scale-label">{{ q.props.highLabel || '非常愿意推荐' }}</text>
							</view>
						</view>

						<!-- 滑块 -->
						<view v-else-if="q.type === 'slider'" class="slider-wrap">
							<slider class="slider" :min="q.props.min" :max="q.props.max" :step="q.props.step || 1" :value="answers[q.id] === undefined ? q.props.min : answers[q.id]" activeColor="var(--sv-color)" block-size="24" @change="setAnswer(q, $event.detail.value)" @changing="setAnswer(q, $event.detail.value)" />
							<view class="scale-labels">
								<text class="scale-label">{{ q.props.min }}{{ q.props.unit }}</text>
								<text class="rate-label">{{ answers[q.id] === undefined ? '请拖动选择' : `${answers[q.id]}${q.props.unit || ''}` }}</text>
								<text class="scale-label">{{ q.props.max }}{{ q.props.unit }}</text>
							</view>
						</view>

						<!-- 矩阵 -->
						<view v-else-if="q.type === 'matrix_radio' || q.type === 'matrix_checkbox'" class="matrix">
							<view v-for="row in q.rows" :key="row.id" class="matrix-row">
								<text class="matrix-row-label">{{ row.label }}</text>
								<view class="chips">
									<view v-for="opt in q.options" :key="opt.id" class="chip" :class="{ 'chip--on': matrixOn(q, row.id, opt.id) }" @click="setMatrix(q, row.id, opt.id)">
										<text class="chip-text">{{ opt.label }}</text>
									</view>
								</view>
							</view>
						</view>

						<!-- 排序 -->
						<view v-else-if="q.type === 'sort'" class="sort">
							<text class="sort-hint">按顺序依次点选；点已选项可撤回</text>
							<view v-for="row in q.rows" :key="row.id" class="sort-item" :class="{ 'sort-item--on': sortIndex(q, row.id) > 0 }" @click="toggleSort(q, row.id)">
								<view class="sort-badge" :class="{ 'sort-badge--on': sortIndex(q, row.id) > 0 }"><text class="sort-badge-text">{{ sortIndex(q, row.id) || '' }}</text></view>
								<text class="sort-text">{{ row.label }}</text>
							</view>
						</view>

						<!-- 多项填空 -->
						<view v-else-if="q.type === 'blank'" class="blanks">
							<view v-for="row in q.rows" :key="row.id" class="blank-row">
								<text class="blank-label">{{ row.label }}</text>
								<input class="blank-input" :value="(answers[q.id] && answers[q.id][row.id]) || ''" :placeholder="q.props.placeholder || '请填写'" :maxlength="200" @input="setKeyed(q, row.id, $event.detail.value)" />
							</view>
						</view>

						<!-- 联系方式 -->
						<view v-else-if="q.type === 'contact'" class="blanks">
							<view v-for="f in q.props.fields || ['name', 'phone']" :key="f" class="blank-row">
								<text class="blank-label">{{ CONTACT_LABEL[f] || f }}</text>
								<input class="blank-input" :type="f === 'phone' ? 'number' : 'text'" :value="(answers[q.id] && answers[q.id][f]) || ''" :placeholder="`请输入${CONTACT_LABEL[f] || f}`" :maxlength="100" @input="setKeyed(q, f, $event.detail.value)" />
							</view>
						</view>

						<!-- 附件 -->
						<view v-else-if="q.type === 'file'" class="files">
							<view v-for="(f, fi) in answers[q.id] || []" :key="f.file_id" class="file">
								<app-icon :name="/^image\//.test(f.mime || '') ? 'image' : 'file-text'" :size="30" color="#334155" />
								<text class="file-name">{{ f.name }}</text>
								<text class="file-size">{{ fmtSize(f.size) }}</text>
								<view class="file-del" @click="removeFile(q, fi)"><app-icon name="x" :size="24" color="#94a3b8" /></view>
							</view>
							<view v-if="(answers[q.id] || []).length < (q.props.maxCount || 1)" class="file-add" :class="{ 'file-add--busy': uploading[q.id] }" @click="pickFile(q)">
								<app-icon :name="uploading[q.id] ? 'loader' : 'plus'" :size="30" color="var(--sv-color)" :stroke-width="2.6" />
								<text class="file-add-text">{{ uploading[q.id] ? '上传中…' : q.props.accept === 'image' ? '上传图片' : '上传文件' }}（{{ (answers[q.id] || []).length }}/{{ q.props.maxCount || 1 }}，单个 ≤ {{ q.props.maxSizeMb || maxFileMb }}MB）</text>
							</view>
						</view>

						<!-- 签名 -->
						<view v-else-if="q.type === 'signature'" class="sig">
							<view v-if="answers[q.id] && answers[q.id].length" class="sig-done">
								<image v-if="sigPreview[q.id]" class="sig-img" :src="sigPreview[q.id]" mode="aspectFit" />
								<view class="sig-done-row">
									<app-icon name="check" :size="26" color="#15803d" :stroke-width="3" />
									<text class="sig-done-text">已签名</text>
									<view class="sig-redo" @click="openSignature(q)"><text class="sig-redo-text">重新签</text></view>
								</view>
							</view>
							<view v-else class="sig-btn" @click="openSignature(q)">
								<app-icon name="edit" :size="30" color="var(--sv-color)" />
								<text class="sig-btn-text">{{ q.props.hint || '点击手写签名' }}</text>
							</view>
						</view>

						<text v-if="errors[q.id]" class="q-error">{{ errors[q.id] }}</text>
					</template>
				</view>
				<view class="answer-bottom" />
			</scroll-view>

			<view class="submit-bar">
				<view v-if="pageIndex > 0" class="submit submit--ghost" @click="prevPage"><text class="submit-ghost-text">上一页</text></view>
				<view v-if="pageIndex < pages.length - 1" class="submit" @click="nextPage"><text class="submit-text">下一页</text></view>
				<view v-else class="submit" :class="{ 'submit--disabled': submitting }" @click="submit(false)">
					<text class="submit-text">{{ submitting ? '提交中…' : isExam ? '交卷' : '提交问卷' }}</text>
				</view>
			</view>
		</view>

		<!-- 结果 -->
		<scroll-view v-else scroll-y class="fill-scroll">
			<view class="result">
				<view class="result-card" :class="{ 'result-card--pass': !exam || exam.passed, 'result-card--fail': exam && !exam.passed }">
					<view class="result-icon">
						<app-icon :name="exam && !exam.passed ? 'frown' : 'badge-check'" :size="80" color="#fff" :stroke-width="1.8" />
					</view>
					<text class="result-title">{{ exam ? (exam.passed ? '恭喜，考试通过' : '很遗憾，未及格') : '提交成功' }}</text>
					<view v-if="exam" class="result-score">
						<text class="result-score-num">{{ exam.score }}</text>
						<text class="result-score-unit">/ {{ exam.total }} 分</text>
					</view>
					<text class="result-desc">{{ resultDesc }}</text>
				</view>

				<view v-if="result && result.ending && result.ending.message" class="ending">
					<text class="ending-text">{{ result.ending.message }}</text>
				</view>

				<view v-if="exam && exam.items && exam.items.length" class="review">
					<text class="review-title">答题解析</text>
					<view v-for="it in exam.items" :key="it.id" class="review-item" :class="`review-item--${it.status}`">
						<text class="review-index">{{ it.number || '' }}</text>
						<view class="review-body">
							<text class="review-q">{{ it.title }}</text>
							<text class="review-a">你的答案：{{ it.your || '—' }}</text>
							<text v-if="it.status !== 'right'" class="review-a">正确答案：{{ it.correct || '—' }}</text>
							<text v-if="it.explanation" class="review-exp">解析：{{ it.explanation }}</text>
						</view>
						<view class="review-right">
							<text class="review-score">{{ it.score }}/{{ it.max }}</text>
							<app-icon :name="it.status === 'right' ? 'check' : it.status === 'partial' ? 'minus' : 'x'" :size="28" :color="it.status === 'right' ? '#15803d' : it.status === 'partial' ? '#b45309' : '#dc2626'" :stroke-width="3" />
						</view>
					</view>
				</view>

				<view v-else-if="exam && exam.counts" class="ticket">
					<text class="ticket-title">答题情况</text>
					<view class="ticket-row"><text class="ticket-k">答对</text><text class="ticket-v">{{ exam.counts.right || 0 }} 题</text></view>
					<view class="ticket-row"><text class="ticket-k">部分正确</text><text class="ticket-v">{{ exam.counts.partial || 0 }} 题</text></view>
					<view class="ticket-row"><text class="ticket-k">答错</text><text class="ticket-v">{{ exam.counts.wrong || 0 }} 题</text></view>
					<view class="ticket-row"><text class="ticket-k">未答</text><text class="ticket-v">{{ exam.counts.blank || 0 }} 题</text></view>
				</view>

				<view v-if="result" class="ticket">
					<text class="ticket-title">电子凭证</text>
					<view class="ticket-row"><text class="ticket-k">问卷</text><text class="ticket-v">{{ survey.title }}</text></view>
					<view class="ticket-row"><text class="ticket-k">身份</text><text class="ticket-v">{{ me ? me.user_name || displayName : '访客' }}</text></view>
					<view class="ticket-row"><text class="ticket-k">时间</text><text class="ticket-v">{{ result.submitted_at }}</text></view>
					<view class="ticket-row"><text class="ticket-k">凭证号</text><text class="ticket-v ticket-v--mono">{{ survey.code }}-{{ result.id }}</text></view>
				</view>

				<view class="result-actions">
					<view class="result-act" @click="done">
						<text class="result-act-text">{{ isLoggedIn ? '返回工作台' : '完成' }}</text>
					</view>
				</view>
			</view>
		</scroll-view>

		<!-- 签名板 -->
		<view v-if="sigQuestion" class="mask" @touchmove.stop.prevent>
			<view class="sig-pad">
				<view class="sig-pad-head">
					<text class="sig-pad-title">手写签名</text>
					<text class="sig-pad-tip">请在下方区域横向书写</text>
				</view>
				<!-- #ifdef H5 -->
				<view class="sig-canvas"><SignaturePad ref="sigPadRef" @change="sigHasInk = $event" /></view>
				<!-- #endif -->
				<!-- #ifndef H5 -->
				<canvas canvas-id="sigpad" id="sigpad" class="sig-canvas" disable-scroll @touchstart="sigStart" @touchmove="sigMove" @touchend="sigEnd" />
				<!-- #endif -->
				<view class="sig-pad-actions">
					<view class="sig-pad-act" @click="sigQuestion = null"><text class="sig-pad-act-text">取消</text></view>
					<view class="sig-pad-act" @click="sigClear"><text class="sig-pad-act-text">清除</text></view>
					<view class="sig-pad-act sig-pad-act--primary" :class="{ 'sig-pad-act--disabled': !sigHasInk || sigSaving }" @click="sigConfirm"><text class="sig-pad-primary-text">{{ sigSaving ? '保存中…' : '确认签名' }}</text></view>
				</view>
			</view>
		</view>
	</view>
</template>

<script setup>
import { ref, computed, reactive, onUnmounted, nextTick } from 'vue'
import { onLoad, onShow } from '@dcloudio/uni-app'
import { useUiModeStore } from '@/store/ui-mode.js'
import { useUserStore } from '@/store/user.js'
import { redirectToLogin } from '@/router/guard.js'
import { fetchFill, submitFill, uploadFillFile } from '@/api/survey.js'
// #ifdef H5
import SignaturePad from '@/components/signature/SignaturePad.vue'
import { openH5FilePicker } from '@/utils/field/h5-file-picker.js'
import { dataUrlToBlob } from '@/utils/approval/signature.js'
// #endif
import { ANSWERABLE, TYPE_LABEL, CONTACT_LABEL, visibleIds, paginate, validate, hasValue, numbering } from '@/utils/survey/logic.js'

const uiStore = useUiModeStore()
const userStore = useUserStore()
const largeFontMode = computed(() => uiStore.largeFontMode)

const LETTERS = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I', 'J', 'K', 'L']

const code = ref('')
const survey = ref(null)
const state = ref({ open: false, reason: '', message: '', requires_login: false, logged_in: false, need_login: false })
const me = ref(null)
const authed = ref(false)
const maxFileMb = ref(10)
const loadError = ref('')
const step = ref('cover')
const answers = reactive({})
const others = reactive({})
const errors = reactive({})
const uploading = reactive({})
const sigPreview = reactive({})
const pageIndex = ref(0)
const scrollTarget = ref('')
const submitting = ref(false)
const result = ref(null)
const exam = ref(null)
const remainSec = ref(0)
let startedAt = null
let timer = null

const isLoggedIn = computed(() => !!(userStore.token && userStore.companyId))
const displayName = computed(() => {
	const info = userStore.userInfo || {}
	return info.name || info.realname || info.username || ''
})
const companyName = computed(() => (userStore.userInfo && userStore.userInfo.companyName) || '')

const isExam = computed(() => !!(survey.value && survey.value.exam && survey.value.exam.enabled))
const theme = computed(() => (survey.value && survey.value.theme) || {})
const themeVars = computed(() => `--sv-color: ${theme.value.color || '#10b981'}`)
const navTitle = computed(() => (survey.value ? (isExam.value ? '在线考试' : '填写问卷') : '问卷'))
const questions = computed(() => (survey.value && Array.isArray(survey.value.questions) ? survey.value.questions : []))
const numbers = computed(() => numbering(questions.value))

const visibleSet = computed(() => new Set(visibleIds(questions.value, answers)))
const pages = computed(() => paginate(questions.value, visibleSet.value, theme.value.onePerPage === true))
const currentPage = computed(() => pages.value[Math.min(pageIndex.value, pages.value.length - 1)] || [])
const answerableVisible = computed(() => questions.value.filter((q) => ANSWERABLE[q.type] && visibleSet.value.has(q.id)))
const answeredCount = computed(() => answerableVisible.value.filter((q) => hasValue(q, answers[q.id])).length)
const progressPercent = computed(() => (answerableVisible.value.length ? Math.round((answeredCount.value / answerableVisible.value.length) * 100) : 0))

const timerOn = computed(() => isExam.value && Number(survey.value.exam.timeLimit) > 0)
const timerLabel = computed(() => {
	const s = Math.max(0, remainSec.value)
	return `${String(Math.floor(s / 60)).padStart(2, '0')}:${String(s % 60).padStart(2, '0')}`
})

const resultDesc = computed(() => {
	const r = result.value
	if (!r) return ''
	const used = startedAt ? fmtDuration(Date.now() - startedAt) : ''
	if (exam.value) return `${exam.value.pass_score} 分及格${used ? ` · 用时 ${used}` : ''}${r.timed_out ? ' · 超时自动交卷' : ''}`
	return `共 ${answerableVisible.value.length} 题${used ? ` · 用时 ${used}` : ''}`
})

const toast = (title) => uni.showToast({ title, icon: 'none', duration: 2200 })
const strLen = (s) => Array.from(String(s || '')).length
const fmtSize = (n) => (n > 1024 * 1024 ? `${(n / 1024 / 1024).toFixed(1)}MB` : `${Math.max(1, Math.round(n / 1024))}KB`)
const fmtDuration = (ms) => {
	const s = Math.round(ms / 1000)
	return s < 60 ? `${s} 秒` : `${Math.floor(s / 60)} 分 ${s % 60} 秒`
}

// ---------- 载入 ----------

async function load() {
	loadError.value = ''
	survey.value = null
	try {
		let payload
		if (isLoggedIn.value) {
			try {
				payload = await fetchFill(code.value, true)
				authed.value = true
			} catch (e) {
				// 不是本企业的成员 / 登录态失效：公开问卷仍可按访客填
				if (e && (e.statusCode === 401 || e.statusCode === 403 || e.message === 'Unauthorized')) {
					payload = await fetchFill(code.value, false)
					authed.value = false
				} else throw e
			}
		} else {
			payload = await fetchFill(code.value, false)
			authed.value = false
		}
		survey.value = payload.survey
		state.value = payload.state || state.value
		me.value = authed.value ? payload.me : null
		maxFileMb.value = (payload.limits && payload.limits.max_file_mb) || 10
	} catch (e) {
		loadError.value = e && e.statusCode === 404 ? `编码 ${code.value || '为空'} 的问卷不存在或已删除` : (e && e.message) || '载入失败，请稍后重试'
	}
}

const goLogin = () => redirectToLogin(`/pages/survey/fill?code=${encodeURIComponent(code.value)}`)

// ---------- 答题 ----------

const start = () => {
	if (!state.value.open) return
	if (!questions.value.length) {
		toast('问卷还没有题目')
		return
	}
	step.value = 'answer'
	pageIndex.value = 0
	startedAt = Date.now()
	if (timerOn.value) {
		remainSec.value = Number(survey.value.exam.timeLimit) * 60
		timer = setInterval(() => {
			remainSec.value -= 1
			if (remainSec.value <= 0) {
				clearInterval(timer)
				timer = null
				toast('时间到，已自动交卷')
				submit(true)
			}
		}, 1000)
	}
}

const setAnswer = (q, v) => {
	answers[q.id] = v
	if (errors[q.id]) delete errors[q.id]
}
const isChecked = (qid, oid) => Array.isArray(answers[qid]) && answers[qid].includes(oid)
const toggleMulti = (q, oid) => {
	const cur = Array.isArray(answers[q.id]) ? answers[q.id].slice() : []
	const i = cur.indexOf(oid)
	if (i >= 0) cur.splice(i, 1)
	else {
		if (q.props.max > 0 && cur.length >= q.props.max) {
			toast(`最多选择 ${q.props.max} 项`)
			return
		}
		cur.push(oid)
	}
	setAnswer(q, cur)
}
const otherText = (qid, oid) => (others[qid] && others[qid][oid]) || ''
const setOther = (qid, oid, v) => {
	if (!others[qid]) others[qid] = {}
	others[qid][oid] = v
}
const optionLabels = (q) => (q.options || []).map((o) => o.label)
const optionLabel = (q, id) => {
	const o = (q.options || []).find((x) => x.id === id)
	return o ? o.label : ''
}
const selectIndex = (q) => Math.max(0, (q.options || []).findIndex((o) => o.id === answers[q.id]))
const inputType = (q) => (q.type === 'number' || (q.props && q.props.format === 'number') ? 'digit' : q.props && q.props.format === 'phone' ? 'number' : 'text')
const datePart = (v) => (v ? String(v).slice(0, 10) : '')
const timePart = (v) => (v && String(v).length >= 16 ? String(v).slice(11, 16) : '')
const setDate = (q, d, t) => {
	if (!d) return
	setAnswer(q, q.props.withTime ? `${d} ${t || '09:00'}` : d)
}
const matrixOn = (q, rid, oid) => {
	const row = answers[q.id] && answers[q.id][rid]
	return q.type === 'matrix_radio' ? row === oid : Array.isArray(row) && row.includes(oid)
}
const setMatrix = (q, rid, oid) => {
	const cur = { ...(answers[q.id] || {}) }
	if (q.type === 'matrix_radio') cur[rid] = oid
	else {
		const list = Array.isArray(cur[rid]) ? cur[rid].slice() : []
		const i = list.indexOf(oid)
		if (i >= 0) list.splice(i, 1)
		else list.push(oid)
		cur[rid] = list
	}
	setAnswer(q, cur)
}
const sortIndex = (q, rid) => (Array.isArray(answers[q.id]) ? answers[q.id].indexOf(rid) + 1 : 0)
const toggleSort = (q, rid) => {
	const cur = Array.isArray(answers[q.id]) ? answers[q.id].slice() : []
	const i = cur.indexOf(rid)
	if (i >= 0) cur.splice(i)
	else cur.push(rid)
	setAnswer(q, cur)
}
const setKeyed = (q, key, v) => {
	setAnswer(q, { ...(answers[q.id] || {}), [key]: v })
}
const previewImage = (src) => uni.previewImage({ urls: [src] })

// ---------- 附件 ----------

async function uploadPaths(q, items) {
	uploading[q.id] = true
	const got = Array.isArray(answers[q.id]) ? answers[q.id].slice() : []
	try {
		for (const it of items) {
			const limitMb = q.props.maxSizeMb || maxFileMb.value
			if (it.size && it.size > limitMb * 1024 * 1024) {
				toast(`${it.name || '文件'} 超过 ${limitMb}MB`)
				continue
			}
			const f = await uploadFillFile(code.value, authed.value, q.id, it.file || it.path, it.name)
			got.push(f)
		}
		setAnswer(q, got)
	} catch (e) {
		toast((e && e.message) || '上传失败')
	} finally {
		uploading[q.id] = false
	}
}

const pickFile = (q) => {
	if (uploading[q.id]) return
	const room = (q.props.maxCount || 1) - (answers[q.id] || []).length
	if (room <= 0) return
	// #ifdef H5
	// 手机浏览器：原生 <input type=file>（图片题带 image/*，系统菜单里有「拍照」）
	openH5FilePicker({ accept: q.props.accept === 'image' ? 'image/*' : '', multiple: room > 1 }).then((items) => {
		if (!items.length) return
		if (items.length > room) toast(`最多还能传 ${room} 个，已取前 ${room} 个`)
		uploadPaths(q, items.slice(0, room))
	})
	return
	// #endif
	if (q.props.accept === 'image') {
		uni.chooseImage({
			count: room,
			sizeType: ['compressed'],
			success: (res) => uploadPaths(q, res.tempFiles.map((f) => ({ path: f.path, size: f.size, name: `IMG_${Date.now()}.jpg` })))
		})
		return
	}
	// #ifdef MP-WEIXIN
	uni.chooseMessageFile({
		count: room,
		type: 'all',
		success: (res) => uploadPaths(q, res.tempFiles.map((f) => ({ path: f.path, size: f.size, name: f.name })))
	})
	// #endif
	// #ifndef MP-WEIXIN
	uni.chooseImage({ count: room, success: (res) => uploadPaths(q, res.tempFiles.map((f) => ({ path: f.path, size: f.size, name: `IMG_${Date.now()}.jpg` }))) })
	// #endif
}
const removeFile = (q, i) => {
	const cur = (answers[q.id] || []).slice()
	cur.splice(i, 1)
	setAnswer(q, cur)
}

// ---------- 签名 ----------

const sigQuestion = ref(null)
const sigHasInk = ref(false)
const sigSaving = ref(false)
let sigCtx = null
let sigLast = null

// #ifdef H5
const sigPadRef = ref(null)
// #endif
const openSignature = (q) => {
	sigQuestion.value = q
	sigHasInk.value = false
	// #ifdef H5
	nextTick(() => nextTick(() => sigPadRef.value?.init()))
	return
	// #endif
	nextTick(() => {
		sigCtx = uni.createCanvasContext('sigpad')
		sigCtx.setStrokeStyle('#0f172a')
		sigCtx.setLineWidth(4)
		sigCtx.setLineCap('round')
		sigCtx.setLineJoin('round')
		sigCtx.setFillStyle('#ffffff')
		sigCtx.fillRect(0, 0, 2000, 2000)
		sigCtx.draw()
	})
}
const sigPoint = (e) => {
	const t = (e.touches && e.touches[0]) || (e.changedTouches && e.changedTouches[0])
	return t ? { x: t.x, y: t.y } : null
}
const sigStart = (e) => {
	sigLast = sigPoint(e)
}
const sigMove = (e) => {
	const p = sigPoint(e)
	if (!p || !sigLast || !sigCtx) return
	sigCtx.beginPath()
	sigCtx.moveTo(sigLast.x, sigLast.y)
	sigCtx.lineTo(p.x, p.y)
	sigCtx.stroke()
	sigCtx.draw(true)
	sigLast = p
	sigHasInk.value = true
}
const sigEnd = () => {
	sigLast = null
}
const sigClear = () => {
	// #ifdef H5
	sigPadRef.value?.clear()
	sigHasInk.value = false
	return
	// #endif
	if (!sigCtx) return
	sigCtx.setFillStyle('#ffffff')
	sigCtx.fillRect(0, 0, 2000, 2000)
	sigCtx.draw()
	sigHasInk.value = false
}
const sigConfirm = () => {
	if (!sigHasInk.value || sigSaving.value || !sigQuestion.value) return
	const q = sigQuestion.value
	sigSaving.value = true
	// #ifdef H5
	Promise.resolve(sigPadRef.value?.confirm())
		.then(async (dataUrl) => {
			const name = `signature-${Date.now()}.png`
			const blob = dataUrlToBlob(dataUrl)
			const f = await uploadFillFile(code.value, authed.value, q.id, blob, name)
			sigPreview[q.id] = dataUrl
			setAnswer(q, [f])
			sigQuestion.value = null
		})
		.catch((e) => toast((e && e.message) || '签名上传失败'))
		.finally(() => { sigSaving.value = false })
	return
	// #endif
	uni.canvasToTempFilePath({
		canvasId: 'sigpad',
		fileType: 'png',
		success: async (res) => {
			try {
				const f = await uploadFillFile(code.value, authed.value, q.id, res.tempFilePath, `signature-${Date.now()}.png`)
				sigPreview[q.id] = res.tempFilePath
				setAnswer(q, [f])
				sigQuestion.value = null
			} catch (e) {
				toast((e && e.message) || '签名上传失败')
			} finally {
				sigSaving.value = false
			}
		},
		fail: () => {
			sigSaving.value = false
			toast('签名生成失败')
		}
	})
}

// ---------- 校验 / 翻页 / 提交 ----------

function validatePage(list) {
	let first = ''
	for (const q of list) {
		if (!ANSWERABLE[q.type]) continue
		const msg = validate(q, answers[q.id])
		if (msg) {
			errors[q.id] = msg
			if (!first) first = q.id
		} else if (errors[q.id]) delete errors[q.id]
	}
	if (first) {
		scrollTarget.value = ''
		nextTick(() => {
			scrollTarget.value = `q-${first}`
		})
		toast('还有题目未完成')
	}
	return !first
}

const nextPage = () => {
	if (!validatePage(currentPage.value)) return
	pageIndex.value = Math.min(pages.value.length - 1, pageIndex.value + 1)
	scrollTarget.value = ''
	nextTick(() => {
		const q = currentPage.value[0]
		if (q) scrollTarget.value = `q-${q.id}`
	})
}
const prevPage = () => {
	pageIndex.value = Math.max(0, pageIndex.value - 1)
}

function buildPayload(timeout) {
	const out = {}
	const oth = {}
	for (const q of answerableVisible.value) {
		if (!hasValue(q, answers[q.id])) continue
		out[q.id] = answers[q.id]
		if (others[q.id]) oth[q.id] = others[q.id]
	}
	return {
		answers: out,
		others: oth,
		duration_sec: startedAt ? Math.round((Date.now() - startedAt) / 1000) : 0,
		started_at: startedAt ? new Date(startedAt).toISOString() : null,
		timeout: !!timeout
	}
}

async function submit(timeout) {
	if (submitting.value) return
	if (!timeout) {
		// 全部可见题都校验一遍（跨页）
		const all = answerableVisible.value
		if (!validatePage(all)) {
			const firstErr = all.find((q) => errors[q.id])
			const pi = pages.value.findIndex((p) => p.some((q) => q.id === firstErr.id))
			if (pi >= 0) pageIndex.value = pi
			return
		}
		if (isExam.value) {
			const ok = await new Promise((resolve) => uni.showModal({ title: '确认交卷', content: '交卷后不能再修改答案。', confirmText: '交卷', success: (r) => resolve(!!r.confirm) }))
			if (!ok) return
		}
	}
	submitting.value = true
	if (timer) {
		clearInterval(timer)
		timer = null
	}
	try {
		const r = await submitFill(code.value, authed.value, buildPayload(timeout))
		result.value = r
		exam.value = r && r.exam ? r.exam : null
		step.value = 'result'
	} catch (e) {
		const body = e && e.body
		if (body && body.errors && typeof body.errors === 'object') {
			Object.keys(body.errors).forEach((qid) => {
				const m = body.errors[qid]
				errors[qid] = Array.isArray(m) ? m[0] : String(m)
			})
			toast('有题目未通过校验，请检查')
		} else {
			toast((e && e.message) || '提交失败，请重试')
		}
		if (timeout) step.value = 'cover'
	} finally {
		submitting.value = false
	}
}

const done = () => {
	if (isLoggedIn.value) uni.reLaunch({ url: '/pages/work/index' })
	else uni.reLaunch({ url: '/pages/home/index' })
}

onLoad((query) => {
	const q = query || {}
	let c = q.code || q.scene || ''
	try {
		c = decodeURIComponent(c)
	} catch (e) {
		// 原样
	}
	// 三种来源：?code=XXX（站内跳转）、扫网页二维码 scene=https://.../s/XXX、扫小程序码 scene=s=XXX（见 api/mp.js fetchWxacode）
	const m = String(c).match(/\/s\/([A-Za-z0-9_-]+)/) || String(c).match(/^s=([A-Za-z0-9_-]+)$/)
	code.value = m ? m[1] : String(c).trim()
	load()
})

onShow(() => {
	// 从登录页回来：按登录态重拉
	if (survey.value && state.value.need_login && isLoggedIn.value) load()
})

onUnmounted(() => {
	if (timer) clearInterval(timer)
})
</script>

<style scoped>
.fill {
	height: 100vh;
	background: #f4f6fb;
	display: flex;
	flex-direction: column;
	--sv-color: #10b981;
}

.fill-scroll {
	flex: 1;
	min-height: 0;
}

.missing {
	flex: 1;
	display: flex;
	flex-direction: column;
	align-items: center;
	justify-content: center;
	padding: 0 60rpx;
}

.missing-title {
	margin-top: 20rpx;
	font-size: 30rpx;
	font-weight: 700;
	color: #334155;
}

.missing-desc {
	margin-top: 10rpx;
	font-size: 23rpx;
	color: #94a3b8;
	text-align: center;
	line-height: 1.6;
}

.missing-btn {
	margin-top: 24rpx;
	padding: 12rpx 36rpx;
	border-radius: 999rpx;
	background: var(--sv-color);
}

.missing-btn-text {
	font-size: 24rpx;
	color: #fff;
	font-weight: 700;
}

/* 封面 */
.cover {
	position: relative;
	overflow: hidden;
	margin: 14rpx 28rpx 0;
	border-radius: 28rpx;
	padding: 40rpx 32rpx;
	background: linear-gradient(135deg, var(--sv-color), #0f172a 160%);
	box-shadow: 0 14rpx 32rpx rgba(15, 23, 42, 0.2);
}

.cover-img {
	position: absolute;
	inset: 0;
	width: 100%;
	height: 100%;
	opacity: 0.35;
}

.cover-glow {
	position: absolute;
	right: -80rpx;
	top: -80rpx;
	width: 300rpx;
	height: 300rpx;
	border-radius: 50%;
	background: radial-gradient(circle, rgba(255, 255, 255, 0.35), rgba(255, 255, 255, 0) 70%);
}

.cover-tag {
	position: relative;
	display: inline-flex;
	padding: 6rpx 18rpx;
	border-radius: 999rpx;
	background: rgba(255, 255, 255, 0.2);
}

.cover-tag-text {
	font-size: 20rpx;
	color: #fff;
	font-weight: 700;
}

.cover-title {
	position: relative;
	display: block;
	margin-top: 18rpx;
	font-size: 38rpx;
	font-weight: 800;
	color: #fff;
	line-height: 1.35;
}

.cover-desc {
	position: relative;
	display: block;
	margin-top: 12rpx;
	font-size: 24rpx;
	color: rgba(255, 255, 255, 0.85);
	line-height: 1.6;
}

.cover-meta {
	position: relative;
	display: flex;
	flex-direction: row;
	flex-wrap: wrap;
	gap: 10rpx 20rpx;
	margin-top: 22rpx;
}

.cover-meta-item {
	font-size: 21rpx;
	color: rgba(255, 255, 255, 0.8);
}

.identity {
	margin: 20rpx 28rpx 0;
}

.identity-card {
	display: flex;
	flex-direction: row;
	align-items: center;
	background: #fff;
	border-radius: 20rpx;
	padding: 22rpx;
	border: 2rpx solid transparent;
}

.identity-card--on {
	border-color: var(--sv-color);
}

.identity-icon {
	width: 72rpx;
	height: 72rpx;
	border-radius: 18rpx;
	display: flex;
	align-items: center;
	justify-content: center;
	margin-right: 18rpx;
}

.identity-icon--login { background: #dbeafe; }
.identity-icon--guest { background: #fef3c7; }

.identity-body { flex: 1; min-width: 0; }

.identity-name {
	display: block;
	font-size: 27rpx;
	font-weight: 700;
	color: #0f172a;
}

.identity-desc {
	display: block;
	margin-top: 4rpx;
	font-size: 21rpx;
	color: #64748b;
}

.start-wrap {
	padding: 30rpx 28rpx 60rpx;
}

.start {
	height: 92rpx;
	border-radius: 46rpx;
	background: var(--sv-color);
	display: flex;
	align-items: center;
	justify-content: center;
	box-shadow: 0 10rpx 24rpx rgba(16, 185, 129, 0.3);
}

.start-text {
	font-size: 30rpx;
	color: #fff;
	font-weight: 800;
}

.start-note {
	display: block;
	margin-top: 16rpx;
	text-align: center;
	font-size: 20rpx;
	color: #94a3b8;
	line-height: 1.5;
}

.closed {
	display: flex;
	flex-direction: row;
	align-items: center;
	gap: 10rpx;
	padding: 20rpx;
	border-radius: 16rpx;
	background: #fffbeb;
	border: 1rpx solid #fde68a;
}

.closed-text {
	flex: 1;
	font-size: 24rpx;
	color: #92400e;
	line-height: 1.5;
}

/* 答题 */
.answer {
	flex: 1;
	min-height: 0;
	display: flex;
	flex-direction: column;
}

.answer-head {
	padding: 10rpx 28rpx 12rpx;
	background: #fff;
	border-bottom: 1rpx solid #eef2f7;
}

.answer-progress {
	height: 8rpx;
	border-radius: 4rpx;
	background: #e2e8f0;
	overflow: hidden;
}

.answer-progress-fill {
	height: 100%;
	background: var(--sv-color);
	transition: width 0.3s ease;
}

.answer-head-row {
	display: flex;
	flex-direction: row;
	align-items: center;
	justify-content: space-between;
	margin-top: 10rpx;
}

.answer-count {
	font-size: 22rpx;
	color: #64748b;
}

.answer-timer {
	display: flex;
	flex-direction: row;
	align-items: center;
	gap: 6rpx;
	padding: 4rpx 14rpx;
	border-radius: 999rpx;
	background: #f1f5f9;
}

.answer-timer--warn {
	background: #fee2e2;
}

.answer-timer-text {
	font-size: 24rpx;
	font-weight: 700;
	color: #0f172a;
	font-variant-numeric: tabular-nums;
}

.answer-timer--warn .answer-timer-text { color: #dc2626; }

.answer-scroll {
	flex: 1;
	min-height: 0;
}

.q {
	margin: 16rpx 28rpx 0;
	background: #fff;
	border-radius: 20rpx;
	padding: 24rpx;
	border: 2rpx solid transparent;
}

.q--missing {
	border-color: #fca5a5;
	background: #fff7f7;
}

.q--section {
	background: transparent;
	padding: 10rpx 8rpx 0;
}

.sec-title {
	display: block;
	font-size: 30rpx;
	font-weight: 800;
	color: #0f172a;
}

.sec-content {
	display: block;
	margin-top: 8rpx;
	font-size: 24rpx;
	color: #475569;
	line-height: 1.6;
	white-space: pre-wrap;
}

.q-head {
	display: flex;
	flex-direction: row;
	align-items: flex-start;
}

.q-index {
	min-width: 44rpx;
	height: 44rpx;
	border-radius: 12rpx;
	background: var(--sv-color);
	color: #fff;
	font-size: 22rpx;
	font-weight: 800;
	text-align: center;
	line-height: 44rpx;
	margin-right: 14rpx;
	flex-shrink: 0;
	padding: 0 8rpx;
	box-sizing: border-box;
}

.q-title-wrap { flex: 1; min-width: 0; }

.q-title {
	display: block;
	font-size: 28rpx;
	font-weight: 700;
	color: #0f172a;
	line-height: 1.5;
}

.q-desc {
	display: block;
	margin-top: 6rpx;
	font-size: 22rpx;
	color: #64748b;
	line-height: 1.5;
}

.q-tags {
	display: flex;
	flex-direction: row;
	flex-wrap: wrap;
	gap: 8rpx;
	margin-top: 8rpx;
}

.q-type,
.q-score,
.q-required,
.q-hint {
	font-size: 19rpx;
	padding: 2rpx 10rpx;
	border-radius: 6rpx;
}

.q-type { background: #f1f5f9; color: #475569; }
.q-score { background: #ede9fe; color: #5b21b6; }
.q-required { background: #fee2e2; color: #b91c1c; }
.q-hint { background: #ecfeff; color: #0e7490; }

.q-error {
	display: block;
	margin-top: 12rpx;
	font-size: 22rpx;
	color: #dc2626;
}

/* 选项 */
.opts {
	margin-top: 18rpx;
	display: flex;
	flex-direction: column;
	gap: 12rpx;
}

.opts--row {
	flex-direction: row;
}

.opts--row .opt { flex: 1; }

.opt {
	display: flex;
	flex-direction: row;
	align-items: center;
	padding: 18rpx;
	border-radius: 16rpx;
	background: #f8fafc;
	border: 2rpx solid #e2e8f0;
}

.opt--on {
	border-color: var(--sv-color);
	background: #f0fdf4;
}

.opt-mark {
	width: 44rpx;
	height: 44rpx;
	border-radius: 10rpx;
	background: #fff;
	border: 2rpx solid #cbd5e1;
	display: flex;
	align-items: center;
	justify-content: center;
	margin-right: 16rpx;
	flex-shrink: 0;
}

.opt-mark--round { border-radius: 50%; }

.opt-mark--on {
	background: var(--sv-color);
	border-color: var(--sv-color);
}

.opt-mark-text {
	font-size: 22rpx;
	font-weight: 700;
	color: #64748b;
}

.opt-mark--on .opt-mark-text { color: #fff; }

.opt-body { flex: 1; min-width: 0; }

.opt-img {
	width: 100%;
	height: 240rpx;
	border-radius: 12rpx;
	margin-bottom: 10rpx;
	background: #e2e8f0;
}

.opt-text {
	font-size: 26rpx;
	color: #1e293b;
	line-height: 1.5;
}

.opt-input {
	margin-top: 10rpx;
	height: 64rpx;
	padding: 0 16rpx;
	border-radius: 10rpx;
	background: #fff;
	border: 1rpx solid #e2e8f0;
	font-size: 24rpx;
}

.scale-labels {
	display: flex;
	flex-direction: row;
	justify-content: space-between;
	align-items: center;
	margin-top: 10rpx;
}

.scale-label {
	font-size: 20rpx;
	color: #94a3b8;
}

/* 字段 */
.field {
	margin-top: 18rpx;
	height: 80rpx;
	border-radius: 14rpx;
	background: #f8fafc;
	border: 2rpx solid #e2e8f0;
	display: flex;
	flex-direction: row;
	align-items: center;
	justify-content: space-between;
	padding: 0 20rpx;
}

.field-text {
	font-size: 26rpx;
	color: #0f172a;
}

.field--empty .field-text { color: #94a3b8; }

.date-row {
	display: flex;
	flex-direction: row;
	gap: 12rpx;
}

.date-row picker { flex: 1; }
.field--time { min-width: 180rpx; }

.txt {
	margin-top: 18rpx;
	position: relative;
}

.txt-line {
	height: 80rpx;
	padding: 0 20rpx;
	border-radius: 14rpx;
	background: #f8fafc;
	border: 2rpx solid #e2e8f0;
	font-size: 26rpx;
	color: #0f172a;
}

.txt-unit {
	position: absolute;
	right: 20rpx;
	top: 22rpx;
	font-size: 24rpx;
	color: #64748b;
}

.txt-input {
	width: 100%;
	min-height: 160rpx;
	padding: 18rpx 20rpx;
	border-radius: 14rpx;
	background: #f8fafc;
	border: 2rpx solid #e2e8f0;
	font-size: 26rpx;
	color: #0f172a;
	box-sizing: border-box;
	line-height: 1.6;
}

.txt-count {
	display: block;
	text-align: right;
	margin-top: 6rpx;
	font-size: 20rpx;
	color: #94a3b8;
}

/* 评分 / NPS / 滑块 */
.rate {
	margin-top: 18rpx;
}

.rate-row {
	display: flex;
	flex-direction: row;
	flex-wrap: wrap;
	gap: 8rpx;
}

.rate-star {
	padding: 6rpx;
}

.rate-num {
	width: 60rpx;
	height: 60rpx;
	border-radius: 50%;
	background: #f1f5f9;
	display: flex;
	align-items: center;
	justify-content: center;
}

.rate-num--on { background: var(--sv-color); }

.rate-num-text {
	font-size: 24rpx;
	font-weight: 700;
	color: #475569;
}

.rate-num--on .rate-num-text { color: #fff; }

.rate-label {
	font-size: 22rpx;
	color: var(--sv-color);
	font-weight: 700;
}

.nps {
	margin-top: 18rpx;
}

.nps-row {
	display: flex;
	flex-direction: row;
	gap: 6rpx;
}

.nps-cell {
	flex: 1;
	height: 68rpx;
	border-radius: 10rpx;
	background: #f1f5f9;
	display: flex;
	align-items: center;
	justify-content: center;
}

.nps-cell--on { background: var(--sv-color); }

.nps-cell-text {
	font-size: 22rpx;
	font-weight: 700;
	color: #475569;
}

.nps-cell--on .nps-cell-text { color: #fff; }

.slider-wrap {
	margin-top: 10rpx;
}

.slider {
	margin: 0;
}

/* 矩阵 */
.matrix {
	margin-top: 10rpx;
}

.matrix-row {
	padding: 14rpx 0;
	border-top: 1rpx solid #f1f5f9;
}

.matrix-row-label {
	display: block;
	font-size: 24rpx;
	color: #334155;
	font-weight: 600;
	margin-bottom: 10rpx;
}

.chips {
	display: flex;
	flex-direction: row;
	flex-wrap: wrap;
	gap: 10rpx;
}

.chip {
	padding: 10rpx 20rpx;
	border-radius: 999rpx;
	background: #f1f5f9;
	border: 2rpx solid transparent;
}

.chip--on {
	background: #f0fdf4;
	border-color: var(--sv-color);
}

.chip-text {
	font-size: 23rpx;
	color: #334155;
}

.chip--on .chip-text {
	color: var(--sv-color);
	font-weight: 700;
}

/* 排序 */
.sort {
	margin-top: 14rpx;
}

.sort-hint {
	display: block;
	font-size: 20rpx;
	color: #94a3b8;
	margin-bottom: 10rpx;
}

.sort-item {
	display: flex;
	flex-direction: row;
	align-items: center;
	padding: 16rpx;
	border-radius: 14rpx;
	background: #f8fafc;
	border: 2rpx solid #e2e8f0;
	margin-bottom: 10rpx;
}

.sort-item--on {
	border-color: var(--sv-color);
	background: #f0fdf4;
}

.sort-badge {
	width: 44rpx;
	height: 44rpx;
	border-radius: 50%;
	background: #fff;
	border: 2rpx solid #cbd5e1;
	display: flex;
	align-items: center;
	justify-content: center;
	margin-right: 16rpx;
}

.sort-badge--on {
	background: var(--sv-color);
	border-color: var(--sv-color);
}

.sort-badge-text {
	font-size: 22rpx;
	font-weight: 800;
	color: #fff;
}

.sort-text {
	font-size: 26rpx;
	color: #1e293b;
}

/* 填空 / 联系方式 */
.blanks {
	margin-top: 14rpx;
}

.blank-row {
	display: flex;
	flex-direction: row;
	align-items: center;
	padding: 10rpx 0;
}

.blank-label {
	width: 160rpx;
	font-size: 24rpx;
	color: #334155;
	flex-shrink: 0;
}

.blank-input {
	flex: 1;
	height: 72rpx;
	padding: 0 18rpx;
	border-radius: 12rpx;
	background: #f8fafc;
	border: 2rpx solid #e2e8f0;
	font-size: 25rpx;
}

/* 附件 */
.files {
	margin-top: 14rpx;
}

.file {
	display: flex;
	flex-direction: row;
	align-items: center;
	gap: 12rpx;
	padding: 14rpx 16rpx;
	border-radius: 12rpx;
	background: #f8fafc;
	margin-bottom: 10rpx;
}

.file-name {
	flex: 1;
	min-width: 0;
	font-size: 24rpx;
	color: #0f172a;
	white-space: nowrap;
	overflow: hidden;
	text-overflow: ellipsis;
}

.file-size {
	font-size: 20rpx;
	color: #94a3b8;
}

.file-del { padding: 6rpx; }

.file-add {
	display: flex;
	flex-direction: row;
	align-items: center;
	justify-content: center;
	gap: 10rpx;
	height: 88rpx;
	border-radius: 14rpx;
	border: 2rpx dashed #a7f3d0;
	background: #f0fdf4;
}

.file-add--busy { opacity: 0.6; }

.file-add-text {
	font-size: 22rpx;
	color: #047857;
}

/* 签名 */
.sig {
	margin-top: 14rpx;
}

.sig-btn {
	display: flex;
	flex-direction: row;
	align-items: center;
	justify-content: center;
	gap: 10rpx;
	height: 120rpx;
	border-radius: 14rpx;
	border: 2rpx dashed #a7f3d0;
	background: #f0fdf4;
}

.sig-btn-text {
	font-size: 24rpx;
	color: #047857;
}

.sig-done {
	border-radius: 14rpx;
	border: 2rpx solid #e2e8f0;
	overflow: hidden;
}

.sig-img {
	width: 100%;
	height: 220rpx;
	background: #fff;
}

.sig-done-row {
	display: flex;
	flex-direction: row;
	align-items: center;
	gap: 8rpx;
	padding: 12rpx 16rpx;
	background: #f8fafc;
}

.sig-done-text {
	flex: 1;
	font-size: 22rpx;
	color: #15803d;
}

.sig-redo {
	padding: 6rpx 16rpx;
	border-radius: 999rpx;
	background: #fff;
	border: 1rpx solid #e2e8f0;
}

.sig-redo-text {
	font-size: 21rpx;
	color: #334155;
}

.mask {
	position: fixed;
	inset: 0;
	background: rgba(15, 23, 42, 0.55);
	z-index: 50;
	display: flex;
	flex-direction: column;
	justify-content: flex-end;
}

.sig-pad {
	background: #fff;
	border-radius: 28rpx 28rpx 0 0;
	padding: 24rpx 24rpx calc(24rpx + env(safe-area-inset-bottom));
}

.sig-pad-head {
	display: flex;
	flex-direction: row;
	align-items: baseline;
	justify-content: space-between;
	margin-bottom: 14rpx;
}

.sig-pad-title {
	font-size: 30rpx;
	font-weight: 800;
	color: #0f172a;
}

.sig-pad-tip {
	font-size: 21rpx;
	color: #94a3b8;
}

.sig-canvas {
	width: 100%;
	height: 420rpx;
	border-radius: 16rpx;
	border: 2rpx dashed #cbd5e1;
	background: #fff;
}

.sig-pad-actions {
	display: flex;
	flex-direction: row;
	gap: 12rpx;
	margin-top: 18rpx;
}

.sig-pad-act {
	flex: 1;
	height: 80rpx;
	border-radius: 40rpx;
	background: #f1f5f9;
	display: flex;
	align-items: center;
	justify-content: center;
}

.sig-pad-act--primary {
	flex: 1.6;
	background: var(--sv-color);
}

.sig-pad-act--disabled { opacity: 0.5; }

.sig-pad-act-text {
	font-size: 25rpx;
	color: #334155;
	font-weight: 600;
}

.sig-pad-primary-text {
	font-size: 26rpx;
	color: #fff;
	font-weight: 700;
}

.answer-bottom { height: 40rpx; }

.submit-bar {
	flex-shrink: 0;
	display: flex;
	flex-direction: row;
	gap: 12rpx;
	padding: 16rpx 28rpx;
	padding-bottom: calc(16rpx + env(safe-area-inset-bottom));
	background: #fff;
	border-top: 1rpx solid #eef2f7;
}

.submit {
	flex: 1;
	height: 84rpx;
	border-radius: 42rpx;
	background: var(--sv-color);
	display: flex;
	align-items: center;
	justify-content: center;
}

.submit--ghost {
	flex: 0.6;
	background: #f1f5f9;
}

.submit--disabled { opacity: 0.6; }

.submit-text {
	font-size: 28rpx;
	color: #fff;
	font-weight: 800;
}

.submit-ghost-text {
	font-size: 26rpx;
	color: #334155;
	font-weight: 600;
}

/* 结果 */
.result {
	padding: 14rpx 28rpx 60rpx;
}

.result-card {
	border-radius: 28rpx;
	padding: 44rpx 30rpx;
	display: flex;
	flex-direction: column;
	align-items: center;
	background: linear-gradient(135deg, var(--sv-color), #0f172a 180%);
	box-shadow: 0 14rpx 32rpx rgba(15, 23, 42, 0.2);
}

.result-card--fail {
	background: linear-gradient(135deg, #f97316, #7c2d12 180%);
}

.result-icon { margin-bottom: 10rpx; }

.result-title {
	font-size: 34rpx;
	font-weight: 800;
	color: #fff;
}

.result-score {
	display: flex;
	flex-direction: row;
	align-items: baseline;
	margin-top: 10rpx;
}

.result-score-num {
	font-size: 80rpx;
	font-weight: 800;
	color: #fff;
	line-height: 1;
}

.result-score-unit {
	font-size: 24rpx;
	color: rgba(255, 255, 255, 0.8);
	margin-left: 8rpx;
}

.result-desc {
	margin-top: 14rpx;
	font-size: 22rpx;
	color: rgba(255, 255, 255, 0.85);
	text-align: center;
}

.ending {
	margin-top: 16rpx;
	padding: 20rpx 24rpx;
	border-radius: 18rpx;
	background: #fff;
}

.ending-text {
	font-size: 25rpx;
	color: #334155;
	line-height: 1.6;
	white-space: pre-wrap;
}

.review {
	margin-top: 16rpx;
	background: #fff;
	border-radius: 20rpx;
	padding: 24rpx;
}

.review-title,
.ticket-title {
	display: block;
	font-size: 28rpx;
	font-weight: 800;
	color: #0f172a;
	margin-bottom: 12rpx;
}

.review-item {
	display: flex;
	flex-direction: row;
	align-items: flex-start;
	padding: 16rpx 0;
	border-top: 1rpx solid #f1f5f9;
}

.review-index {
	min-width: 40rpx;
	font-size: 22rpx;
	font-weight: 700;
	color: #94a3b8;
}

.review-body { flex: 1; min-width: 0; }

.review-q {
	display: block;
	font-size: 25rpx;
	color: #0f172a;
	line-height: 1.5;
}

.review-a {
	display: block;
	margin-top: 4rpx;
	font-size: 22rpx;
	color: #64748b;
}

.review-exp {
	display: block;
	margin-top: 6rpx;
	font-size: 22rpx;
	color: #0e7490;
	line-height: 1.5;
}

.review-right {
	display: flex;
	flex-direction: column;
	align-items: flex-end;
	gap: 4rpx;
	margin-left: 10rpx;
}

.review-score {
	font-size: 21rpx;
	color: #475569;
	font-weight: 700;
}

.ticket {
	margin-top: 16rpx;
	background: #fff;
	border-radius: 20rpx;
	padding: 24rpx;
}

.ticket-row {
	display: flex;
	flex-direction: row;
	padding: 10rpx 0;
	border-top: 1rpx solid #f1f5f9;
}

.ticket-k {
	width: 140rpx;
	font-size: 23rpx;
	color: #94a3b8;
}

.ticket-v {
	flex: 1;
	font-size: 23rpx;
	color: #0f172a;
}

.ticket-v--mono {
	font-family: Menlo, Consolas, monospace;
}

.result-actions {
	margin-top: 24rpx;
}

.result-act {
	height: 88rpx;
	border-radius: 44rpx;
	background: #fff;
	border: 2rpx solid #e2e8f0;
	display: flex;
	align-items: center;
	justify-content: center;
}

.result-act-text {
	font-size: 27rpx;
	color: #334155;
	font-weight: 700;
}

.fill--large .q-title { font-size: 32rpx; }
.fill--large .opt-text { font-size: 30rpx; }
.fill--large .cover-title { font-size: 42rpx; }
.fill--large .field-text,
.fill--large .txt-line,
.fill--large .txt-input,
.fill--large .blank-input { font-size: 30rpx; }
</style>
