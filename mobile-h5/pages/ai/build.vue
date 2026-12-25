<template>
	<view class="build" :class="{ 'build--large': largeFontMode }">
		<ai-gate need="write" name="用 AI 搭建系统" />
		<app-nav-bar title="AI 搭建系统" :subtitle="navSubtitle" background="#f4f6fb" :fallback-url="'/pages/home/index'">
			<template #right>
				<!-- #ifdef H5 -->
				<!-- 小程序右上角是系统按钮，再放会压住标题；点数在「我的」里看 -->
				<view v-if="quotaText" class="nav-points" @click="go('/pages/ai/points')">
					<app-icon name="zap" :size="20" color="#c2410c" />
					<text class="nav-points-text">{{ quotaText }}</text>
				</view>
				<!-- #endif -->
			</template>
		</app-nav-bar>

		<!-- 阶段进度条 -->
		<view class="stepper">
			<view
				v-for="(step, idx) in STEPS"
				:key="step.key"
				class="stepper-item"
				:class="{ 'stepper-item--done': idx < stageIndex, 'stepper-item--active': idx === stageIndex }"
			>
				<view class="stepper-dot">
					<app-icon v-if="idx < stageIndex" name="check" :size="22" color="#fff" :stroke-width="3" />
					<text v-else class="stepper-dot-text">{{ idx + 1 }}</text>
				</view>
				<text class="stepper-label">{{ step.label }}</text>
				<view v-if="idx < STEPS.length - 1" class="stepper-line" />
			</view>
		</view>

		<!-- 自检提示条：清单滚走了也看得见有几处，点一下回到清单 -->
		<view v-if="marksVisible" class="pc-strip" :class="marks.errors.length ? 'pc-strip--error' : 'pc-strip--warning'" @click="showIssueList">
			<app-icon :name="marks.errors.length ? 'alert-circle' : 'lightbulb'" :size="26" :color="marks.errors.length ? '#dc2626' : '#b45309'" />
			<text class="pc-strip-text">{{ stripText }}</text>
			<text class="pc-strip-go">看清单</text>
		</view>

		<scroll-view
			scroll-y
			class="build-scroll"
			:scroll-into-view="scrollTarget"
			scroll-with-animation
			:refresher-enabled="stage !== 'ask'"
			:refresher-triggered="refreshing"
			@refresherrefresh="onPullRefresh"
		>
			<!-- 阶段 0：提问 -->
			<view v-if="stage === 'ask'" class="ask">
				<!-- 打开某个会话时没载入成功：说清楚，别悄悄停在提问页 -->
				<view v-if="sessionId && pageError && !busy" class="err" @click="openSession(sessionId)">
					<app-icon name="alert-circle" :size="26" color="#b91c1c" />
					<text class="err-text">这次搭建没有载入成功：{{ pageError }}</text>
					<text class="err-retry">点此重试</text>
				</view>
				<view class="ask-hero">
					<view class="ask-orb" />
					<text class="ask-title">一句话，搭出一套可用的业务系统</text>
					<text class="ask-desc">描述你的业务场景，AI 专家会追问细节、规划目录、生成表单 / 流转 / 打印模板 / 报表，并一键发布到企业云平台。</text>
				</view>

				<view class="ask-box">
					<ai-composer
						ref="askRef"
						v-model="prompt"
						variant="box"
						placeholder="例如：做一套小型设备点检管理：设备台账、日常点检记录、异常处理单（需要主管审批），要能打印点检记录。"
						:maxlength="500"
						:disabled="busy"
						@send="startSession"
						@act="onComposerAct"
					/>
					<view class="ask-footer">
						<text class="ask-count">{{ prompt.length }}/500</text>
						<view class="ask-send" :class="{ 'ask-send--disabled': !prompt.trim() || busy }" @click="askRef.send()">
							<app-icon v-if="activity === 'creating'" name="loader" :size="26" color="#fff" class="spin" />
							<text class="ask-send-text">{{ activity === 'creating' ? '正在创建会话…' : '开始搭建' }}</text>
						</view>
					</view>
				</view>

				<view class="chips">
					<view v-for="tpl in TEMPLATES" :key="tpl" class="chip" @click="prompt = tpl">
						<text class="chip-text">{{ tpl }}</text>
					</view>
				</view>

				<view class="history">
					<view class="history-head">
						<text class="history-title">最近搭建</text>
						<view class="history-refresh" @click="loadSessions">
							<app-icon name="refresh" :size="24" color="#64748b" :class="{ spin: sessionsLoading }" />
							<text class="history-sub">{{ sessionsLoading ? '刷新中' : `${sessions.length} 个会话` }}</text>
						</view>
					</view>
					<view v-if="!sessionsLoading && !sessions.length" class="history-empty">
						<text class="history-empty-text">{{ sessionsError || '还没有搭建记录，在上方描述你的业务开始第一套系统' }}</text>
					</view>
					<view v-for="s in sessions" :key="s.id" class="history-item" @click="openSession(s.id)">
						<view class="history-phase" :class="`history-phase--${phaseTone(s.phase)}`" />
						<view class="history-body">
							<text class="history-name">{{ sessionName(s) }}</text>
							<text class="history-meta">{{ s.phase_label || s.stage_label }} · {{ formatRelativeTime(s.updated_at) }}</text>
						</view>
						<app-icon name="chevron-right" :size="28" color="#cbd5e1" />
					</view>
				</view>
			</view>

			<!-- 阶段 1~3：工作台对话流 -->
			<view v-else class="chat">
				<!-- 空白会话：还没说过需求 -->
				<view v-if="blank && !busy && !timeline.length" class="msg">
					<view class="msg-avatar"><text class="msg-avatar-text">AI</text></view>
					<view class="msg-bubble">
						<text class="msg-text">这里还没说过要做什么。在下面写一句话告诉我，比如要管什么事、谁来填、谁来审批。也可以点一个例子：</text>
						<view class="opts blank-opts">
							<view v-for="tpl in TEMPLATES" :key="tpl" class="opt" @click="revise = `做一套${tpl}`">
								<view class="opt-row"><text class="opt-text">{{ tpl }}</text></view>
							</view>
						</view>
					</view>
				</view>

				<!-- 用户的原始需求（对话记录里已经有这句话就不再重复） -->
				<view v-if="showIntent" class="msg msg--user">
					<view class="msg-bubble">
						<text class="msg-text">{{ session.intent_text }}</text>
					</view>
				</view>

				<!-- 专家 / 系统类型 -->
				<view v-if="expertLine" class="expert-line">
					<app-icon name="badge-check" :size="24" color="#5b21b6" />
					<text class="expert-line-text">{{ expertLine }}</text>
				</view>

				<!-- 载入中 -->
				<view v-if="activity === 'loading' && !timeline.length" class="msg">
					<view class="msg-avatar"><text class="msg-avatar-text">AI</text></view>
					<view class="msg-bubble">
						<view class="status-line status-line--running">
							<view class="status-dot" />
							<text class="status-text">正在载入工作台…</text>
						</view>
					</view>
				</view>

				<!-- 历史过程 -->
				<view v-for="item in timeline" :key="item.id" :id="`t-${item.id}`" class="msg" :class="{ 'msg--user': item.type === 'user' }">
					<view v-if="item.type !== 'user'" class="msg-avatar"><text class="msg-avatar-text">AI</text></view>
					<view class="msg-bubble" :class="{ 'msg-bubble--quiet': item.type === 'status' || item.type === 'thinking' }">
						<!-- 状态行 -->
						<view v-if="item.type === 'status'" class="status-lines">
							<view v-for="line in item.lines" :key="line.key" class="status-line" :class="`status-line--${line.state}`">
								<app-icon v-if="line.state === 'done'" name="check" :size="20" color="#22c55e" :stroke-width="3" />
								<app-icon v-else-if="line.state === 'failed'" name="x" :size="20" color="#dc2626" :stroke-width="3" />
								<view v-else class="status-dot" />
								<text class="status-text">{{ line.text }}</text>
							</view>
						</view>

						<!-- 深度思考（可展开） -->
						<view v-else-if="item.type === 'thinking'" class="think" @click="toggleThink(item.id)">
							<view class="think-head">
								<app-icon name="lightbulb" :size="22" color="#7c3aed" />
								<text class="think-title">深度思考</text>
								<app-icon :name="expanded[item.id] ? 'chevron-up' : 'chevron-down'" :size="22" color="#94a3b8" />
							</view>
							<text class="think-text" :class="{ 'think-text--clamp': !expanded[item.id] }">{{ item.text }}</text>
						</view>

						<!-- 处理完的确认卡，收成一行 -->
						<ai-action-card v-else-if="item.type === 'action'" :action="item.action" />

						<!-- AI 说的话 / 用户的话 -->
						<text v-else class="msg-text">{{ item.text }}</text>

						<!-- 发布的回答：按钮跟着最近那一条，画的是现在能点的，AI 自己不会点 -->
						<view v-if="item.id === publishSayId && publishActions.length" class="bp-actions">
							<view v-for="a in publishActions" :key="a.key" class="bp-btn bp-btn--primary" @click="onPublishAct(a.key)">
								<text class="bp-btn-primary-text">{{ a.label }}</text>
							</view>
						</view>
					</view>
				</view>

				<!-- 等你点头的操作：AI 只提出来，点了「确认」才真的做 -->
				<view v-for="a in openActions" :id="`act-${a.id}`" :key="`act-${a.id}`" class="msg">
					<view class="msg-avatar"><text class="msg-avatar-text">AI</text></view>
					<ai-action-card :action="a" :working="actionWorking[a.id] || ''" @confirm="settleAction(a, 'confirm')" @reject="settleAction(a, 'reject')" />
				</view>

				<!-- 正在进行的回合（直播） -->
				<view v-if="liveVisible" class="msg">
					<view class="msg-avatar msg-avatar--live"><text class="msg-avatar-text">AI</text></view>
					<view class="msg-bubble">
						<text class="msg-expert">{{ live.label || TURN_LABEL[live.kind] || '正在处理' }}</text>
						<view class="status-lines">
							<view v-for="line in live.statusLines" :key="line.key" class="status-line" :class="`status-line--${line.state}`">
								<app-icon v-if="line.state === 'done'" name="check" :size="20" color="#22c55e" :stroke-width="3" />
								<app-icon v-else-if="line.state === 'failed'" name="x" :size="20" color="#dc2626" :stroke-width="3" />
								<view v-else class="status-dot" />
								<text class="status-text">{{ line.text }}</text>
							</view>
							<view v-if="!live.statusLines.length" class="status-line status-line--running">
								<view class="status-dot" />
								<text class="status-text">{{ progressText || '正在处理…' }}</text>
							</view>
						</view>
						<view v-if="live.thinking" class="think" @click="toggleThink('live')">
							<view class="think-head">
								<app-icon name="lightbulb" :size="22" color="#7c3aed" />
								<text class="think-title">深度思考</text>
								<app-icon :name="expanded.live ? 'chevron-up' : 'chevron-down'" :size="22" color="#94a3b8" />
							</view>
							<text class="think-text" :class="{ 'think-text--clamp': !expanded.live }">{{ live.thinking }}</text>
						</view>
						<view v-if="live.items.length" class="live-items">
							<view v-for="(it, i) in live.items" :key="`${it.key}-${i}`" class="live-item">
								<app-icon :name="it.ok ? 'check' : 'x'" :size="18" :color="it.ok ? '#15803d' : '#dc2626'" :stroke-width="3" />
								<text class="live-item-text">{{ it.name }}</text>
							</view>
						</view>
						<text v-for="(s, i) in live.says" :key="`say-${i}`" class="msg-text msg-text--gap">{{ s.text }}</text>
					</view>
				</view>

				<!-- 生成进度（流水线） -->
				<view v-if="pipelineVisible" class="msg">
					<view class="msg-avatar"><text class="msg-avatar-text">AI</text></view>
					<view class="msg-bubble msg-bubble--wide">
						<text class="msg-expert">正在生成系统</text>
						<view class="pub-bar"><view class="pub-bar-fill" :style="{ width: `${pipelinePercent}%` }" /></view>
						<text class="pub-percent">{{ pipelinePercent }}% · {{ pipeline && pipeline.message ? pipeline.message : progressText || '准备中' }}</text>
						<view v-for="st in pipelineStages" :key="st.stage" class="pub-task" :class="{ 'pub-task--done': st.status === 'done', 'pub-task--running': st.status === 'running' }">
							<app-icon
								class="pub-task-icon"
								:name="st.status === 'done' ? 'check' : st.status === 'failed' ? 'x' : 'circle'"
								:size="24"
								:color="st.status === 'done' ? '#22c55e' : st.status === 'failed' ? '#dc2626' : st.status === 'running' ? '#2b6eff' : '#cbd5e1'"
								:stroke-width="st.status === 'done' ? 3 : 2"
							/>
							<text class="pub-task-text">{{ st.label }}</text>
							<text v-if="st.total" class="pub-task-count">{{ st.done_items }}/{{ st.total }}</text>
						</view>
						<view v-if="activity === 'running'" class="bp-actions">
							<view class="bp-btn bp-btn--ghost" :class="{ 'bp-btn--off': stopping }" @click="stopPipeline">
								<app-icon name="stop-circle" :size="26" color="#334155" />
								<text class="bp-btn-ghost-text">{{ stopping ? '正在停，这一段做完就停下' : '停止生成' }}</text>
							</view>
						</view>
					</view>
				</view>

				<!-- 动作卡：需求确认 -->
				<view v-if="card === 'clarify' && clarify" class="msg">
					<view class="msg-avatar"><text class="msg-avatar-text">AI</text></view>
					<view class="msg-bubble msg-bubble--wide">
						<text class="msg-expert">{{ clarifyFollowUp ? '还有几处需要和你确认' : '我对需求的理解' }}</text>
						<text v-if="!clarifyFollowUp" class="msg-text">{{ (clarify.summary || '').trim() || '我先列了一版，请勾选要做的模块，再答下面几题。' }}</text>

						<view v-if="!clarifyFollowUp && clarify.modules.length" class="sect">
							<text class="sect-title">要包含哪些模块（点选）</text>
							<view class="opts">
								<view
									v-for="m in clarify.modules"
									:key="m.key"
									class="opt opt--module"
									:class="{ 'opt--on': draftModules.includes(m.key) }"
									@click="toggleModule(m.key)"
								>
									<view class="opt-row">
										<text class="opt-text">{{ m.name }}</text>
										<text v-if="m.recommended" class="opt-tag">推荐</text>
										<text v-if="m.needsApproval" class="opt-tag opt-tag--amber">审批</text>
										<text v-if="m.needsPrint" class="opt-tag opt-tag--violet">打印</text>
									</view>
									<text v-if="m.description" class="opt-desc">{{ m.description }}</text>
								</view>
							</view>
						</view>

						<view v-for="q in visibleQuestions" :key="q.key" class="sect">
							<text class="sect-title">{{ q.title }}<text v-if="q.required" class="sect-required"> *</text></text>
							<text v-if="q.why" class="sect-why">{{ q.why }}</text>
							<view class="opts">
								<view
									v-for="opt in q.options"
									:key="opt.key"
									class="opt"
									:class="{ 'opt--on': isAnswered(q.key, opt.key) }"
									@click="toggleAnswer(q, opt.key)"
								>
									<view class="opt-row">
										<text class="opt-text">{{ opt.label }}</text>
										<text v-if="opt.recommended" class="opt-tag">推荐</text>
									</view>
								</view>
							</view>
						</view>

						<view class="bp-actions">
							<view class="bp-btn bp-btn--ghost" @click="adoptRecommended">
								<text class="bp-btn-ghost-text">就按推荐的办</text>
							</view>
							<view class="bp-btn bp-btn--primary" @click="confirmClarify">
								<text class="bp-btn-primary-text">确认需求</text>
							</view>
						</view>
						<text class="card-hint">想补充需求？直接在下方输入，我会重新理解一遍。</text>
					</view>
				</view>

				<!-- 第一轮没理解成功：给个按钮再来一次，不自动重跑 -->
				<view v-if="card === 'clarify-retry'" class="msg">
					<view class="msg-avatar"><text class="msg-avatar-text">AI</text></view>
					<view class="msg-bubble">
						<text class="msg-text">上次没有理解完你的需求。可以再试一次，也可以在下面换个说法。</text>
						<view class="bp-actions">
							<view class="bp-btn bp-btn--primary" @click="runClarify()">
								<text class="bp-btn-primary-text">再试一次</text>
							</view>
						</view>
					</view>
				</view>

				<!-- 动作卡：目录待规划（老服务端兜底） -->
				<view v-if="card === 'outline-missing'" class="msg">
					<view class="msg-avatar"><text class="msg-avatar-text">AI</text></view>
					<view class="msg-bubble">
						<text class="msg-text">需求已明确，接下来规划系统目录。</text>
						<view class="bp-actions">
							<view class="bp-btn bp-btn--primary" @click="runOutline">
								<text class="bp-btn-primary-text">规划目录</text>
							</view>
						</view>
					</view>
				</view>

				<!-- 动作卡：目录确认 / 蓝图 / 已发布 -->
				<view v-if="card === 'outline' || card === 'outlined' || card === 'ready' || card === 'needs_fix' || card === 'stopped' || card === 'published'" class="msg">
					<view class="msg-avatar"><text class="msg-avatar-text">AI</text></view>
					<view class="msg-bubble msg-bubble--wide">
						<text class="msg-expert">{{ cardTitle }}</text>
						<!-- 自检：要改的 / 建议的，点一条跳到下面对应的栏目 -->
						<view v-if="marksVisible" id="precheck-list">
							<ai-precheck-list :marks="marks" :open="issuesOpen" :active-id="focus.issueId" :note="listNote" :can-skip="!!skipAction" @toggle="issuesOpen = !issuesOpen" @jump="jumpToIssue" />
						</view>
						<view v-else-if="precheckHint" class="pc-wait" @click="precheckHintRetry && reloadAll()">
							<app-icon :name="precheckHintRetry ? 'refresh' : 'clock'" :size="26" color="#64748b" />
							<text class="pc-wait-text">{{ precheckHint }}</text>
						</view>
						<!-- 生成后的检查：只提醒，不影响发布 -->
						<ai-review-list
							v-if="review && (review.total || review.dismissed)"
							:review="review"
							:open="reviewOpen"
							:busy="busy"
							@toggle="reviewToggled = !reviewOpen"
							@jump="jumpToReview"
							@fix="fixReview"
							@ask="askReview"
							@dismiss="(keys) => settleReview(() => dismissStudioReview(sessionId, keys))"
							@restore="settleReview(() => restoreStudioReview(sessionId))"
						/>
						<view class="bp">
							<view class="bp-head pc-rel">
								<view id="bp-top" class="pc-anchor" />
								<text class="bp-name">{{ view.app && view.app.name ? view.app.name : session.system_name || '新建业务系统' }}</text>
								<text class="bp-sub">{{ session.phase_label }} · {{ view.counts.columns }} 个栏目</text>
							</view>
							<view v-if="focus.issueId && !focus.key" class="pc-focus-note" :class="`pc-focus-note--${focus.level}`">
								<text class="pc-focus-msg">{{ focus.message }}</text>
								<text class="pc-focus-how">{{ focus.note }}</text>
							</view>
							<view class="bp-stats">
								<view class="bp-stat"><text class="bp-stat-num">{{ view.counts.forms }}</text><text class="bp-stat-label">表单</text></view>
								<view class="bp-stat"><text class="bp-stat-num">{{ view.counts.approval_flows }}</text><text class="bp-stat-label">流转</text></view>
								<view class="bp-stat"><text class="bp-stat-num">{{ view.counts.print_templates }}</text><text class="bp-stat-label">打印</text></view>
								<view class="bp-stat"><text class="bp-stat-num">{{ (view.counts.pages || 0) + (view.counts.data_flows || 0) }}</text><text class="bp-stat-label">报表</text></view>
							</view>
							<view v-for="(col, ci) in columnTree" :key="`${ci}-${col.key}`" class="bp-col" :class="[col.level ? `bp-col--${col.level}` : '', focus.key && focus.key === col.key ? 'bp-col--focus' : '']">
								<view class="bp-item pc-rel" :class="{ 'bp-item--child': col.depth > 0 }" :style="{ 'padding-left': `${col.depth * 28}rpx` }" @click="toggleColumn(col)">
									<view :id="`col-${ci}`" class="pc-anchor" />
									<view class="bp-item-icon" :class="`bp-item-icon--${col.tone}`">
										<app-icon :name="col.icon" :size="28" :color="col.color" />
									</view>
									<view class="bp-item-body">
										<text class="bp-item-name">{{ col.name }}</text>
										<text v-if="col.purpose" class="bp-item-desc">{{ col.purpose }}</text>
										<view v-if="col.pills.length" class="pc-pills">
											<view v-for="pill in col.pills" :key="pill.text" class="pc-pill" :class="[`pc-pill--${pill.level}`, pill.child ? 'pc-pill--child' : '']">
												<app-icon :name="pill.level === 'error' ? 'alert-circle' : 'lightbulb'" :size="22" :color="pill.level === 'error' ? '#b91c1c' : '#92400e'" />
												<text class="pc-pill-text">{{ pill.text }}</text>
											</view>
										</view>
									</view>
									<view v-if="col.badge" class="bp-item-status" :class="{ 'bp-item-status--ok': col.badgeOk, 'bp-item-status--bad': col.badgeBad }">
										<text class="bp-item-status-text">{{ col.badge }}</text>
									</view>
									<app-icon v-if="col.canOpen" class="pc-chev" :name="panels[col.key] ? 'chevron-up' : 'chevron-down'" :size="26" color="#94a3b8" />
								</view>

								<!-- 展开：分段（有问题的分段带标记）+ 字段清单 / 成品概况 -->
								<view v-if="panels[col.key]" class="pc-panel">
									<view v-if="panels[col.key].tabs.length > 1 || panels[col.key].marked" class="pc-tabs">
										<view
											v-for="t in panels[col.key].tabs"
											:key="t.key"
											class="pc-tab"
											:class="{ 'pc-tab--on': t.key === panels[col.key].tab, 'pc-tab--error': t.errors > 0, 'pc-tab--warning': !t.errors && t.warnings > 0 }"
											@click="opened[col.key] = t.key"
										>
											<app-icon v-if="t.errors || t.warnings" :name="t.errors ? 'alert-circle' : 'lightbulb'" :size="22" :color="t.errors ? '#dc2626' : '#b45309'" />
											<text class="pc-tab-text">{{ t.label }}{{ t.errors || t.warnings ? ` ${t.errors + t.warnings}` : '' }}</text>
										</view>
									</view>
									<view v-for="it in panels[col.key].loose" :key="it.id" class="pc-issue" :class="[`pc-issue--${it.level}`, it.id === focus.issueId ? 'pc-issue--on' : '']">
										<text class="pc-issue-text"><text class="pc-issue-tag">{{ it.level === 'error' ? '要改' : '建议' }}：</text>{{ it.message }}</text>
										<text v-if="it.suggestion" class="pc-issue-hint">{{ it.suggestion }}</text>
										<text v-if="it.id === focus.issueId" class="pc-issue-how">{{ focus.note }}</text>
									</view>
									<text v-for="(line, li) in panels[col.key].lines" :key="`line-${li}`" class="pc-line">{{ line }}</text>
									<view
										v-for="(f, fi) in panels[col.key].fields"
										:key="`f-${fi}`"
										class="pc-field pc-rel"
										:class="[f.level ? `pc-field--${f.level}` : '', f.focused ? 'pc-field--focus' : '']"
										:style="{ 'margin-left': `${f.depth * 24}rpx` }"
									>
										<view :id="`col-${ci}-f-${fi}`" class="pc-anchor" />
										<view class="pc-field-row">
											<app-icon v-if="f.level" :name="f.level === 'error' ? 'alert-circle' : 'lightbulb'" :size="24" :color="f.level === 'error' ? '#dc2626' : '#b45309'" />
											<text class="pc-field-name">{{ f.label }}</text>
											<text class="pc-field-type">{{ f.meta }}</text>
										</view>
										<view v-for="it in f.items" :key="it.id" class="pc-field-issue">
											<text class="pc-issue-text"><text class="pc-issue-tag">{{ it.level === 'error' ? '要改' : '建议' }}：</text>{{ it.message }}</text>
											<text v-if="it.suggestion" class="pc-issue-hint">{{ it.suggestion }}</text>
											<text v-if="it.id === focus.issueId" class="pc-issue-how">{{ focus.note }}</text>
										</view>
									</view>
								</view>
							</view>
						</view>

						<!-- 停下来了：什么时候接着做由人决定 -->
						<template v-if="card === 'stopped'">
							<text class="card-hint">已经做好的都留着。点「继续生成」会从停下的地方接着做，会用到 AI 点数。</text>
							<view class="bp-actions">
								<view class="bp-btn bp-btn--primary" @click="runPipeline">
									<text class="bp-btn-primary-text">继续生成</text>
								</view>
							</view>
						</template>

						<!-- 自检没过 -->
						<view v-if="card === 'needs_fix'" class="warn">
							<app-icon name="alert-circle" :size="26" color="#b45309" />
							<text class="warn-text">{{ needsFixText }}</text>
						</view>

						<!-- 发布差额（套餐额度不够，少了几张报表） -->
						<!-- H2：发布停在半路（已建了一部分）时，就绪卡上也说清还差什么，按钮改叫「继续发布」 -->
						<view v-if="(card === 'published' || card === 'ready') && session.publish_gap" class="warn">
							<app-icon name="alert-circle" :size="26" color="#b45309" />
							<text class="warn-text">{{ session.publish_gap.message }}</text>
						</view>

						<!-- 照现在的套餐建不出来的，生成之前先说；不拦着往下做 -->
						<view v-if="(card === 'outline' || card === 'outlined') && planNotes.length" class="warn">
							<app-icon name="alert-circle" :size="26" color="#b45309" />
							<text class="warn-text">{{ `照现在的套餐，下面这些可能建不出来，其余照常；升级后能再补上：\n${planNotes.join('\n')}` }}</text>
						</view>

						<!-- 操作 -->
						<view v-if="card === 'outline'" class="bp-actions">
							<view class="bp-btn bp-btn--primary" @click="confirmOutline">
								<text class="bp-btn-primary-text">确认目录，开始生成</text>
							</view>
						</view>
						<view v-if="card === 'needs_fix'" class="bp-actions">
							<view class="bp-btn bp-btn--ghost" @click="runPipeline">
								<text class="bp-btn-ghost-text">继续生成</text>
							</view>
							<view class="bp-btn bp-btn--primary" @click="autofix()">
								<app-icon name="wrench" :size="24" color="#fff" />
								<text class="bp-btn-primary-text">自动修复</text>
							</view>
						</view>
						<view v-if="card === 'needs_fix' && skipAction" class="bp-actions">
							<view class="bp-btn bp-btn--ghost" @click="publishSkip()">
								<text class="bp-btn-ghost-text">{{ skipAction.label }}</text>
							</view>
						</view>
						<view v-if="card === 'outlined'" class="bp-actions">
							<view class="bp-btn bp-btn--primary" @click="runPipeline">
								<text class="bp-btn-primary-text">开始生成</text>
							</view>
						</view>
						<template v-if="card === 'ready'">
							<view v-if="!session.publish_gap" class="demo-toggle" @click="demoData = !demoData">
								<app-icon :name="demoData ? 'check-square' : 'square'" :size="30" :color="demoData ? '#2b6eff' : '#94a3b8'" />
								<view class="demo-toggle-body">
									<text class="demo-toggle-title">发布后生成演示数据</text>
									<text class="demo-toggle-desc">往每张表单写几条示例，报表立刻有东西看（会消耗额外点数）</text>
								</view>
							</view>
							<view class="bp-actions">
								<view class="bp-btn bp-btn--primary" @click="publish">
									<app-icon name="rocket" :size="24" color="#fff" />
									<text class="bp-btn-primary-text">{{ session.publish_gap ? '继续发布' : '一键发布到云平台' }}</text>
								</view>
							</view>
						</template>
						<template v-if="card === 'published'">
							<view class="pub-done">
								<view class="pub-done-card">
									<view class="pub-done-title-row">
										<app-icon name="rocket" :size="32" color="#065f46" />
										<text class="pub-done-title">{{ session.has_unpublished_changes ? '有改动尚未同步' : '系统已发布上线' }}</text>
									</view>
									<text class="pub-done-desc">{{ session.has_unpublished_changes ? '对话修改已记录在蓝图里，点「同步改动」推到正在使用的系统。' : '已出现在「工作 · 云平台系统」，全员可按权限使用。' }}</text>
									<view class="pub-done-row">
										<view v-if="session.has_unpublished_changes" class="pub-done-btn" @click="sync">
											<text class="pub-done-btn-text">同步改动</text>
										</view>
										<view class="pub-done-btn" :class="{ 'pub-done-btn--ghost': session.has_unpublished_changes }" @click="goWork">
											<text :class="session.has_unpublished_changes ? 'pub-done-btn-ghost-text' : 'pub-done-btn-text'">去工作台查看</text>
										</view>
										<view v-if="!session.has_unpublished_changes" class="pub-done-btn pub-done-btn--ghost" @click="reset">
											<text class="pub-done-btn-ghost-text">再搭一套</text>
										</view>
									</view>
								</view>
							</view>
						</template>
						<text v-if="card !== 'published' && card !== 'stopped'" class="card-hint">要改哪里？直接在下方说，例如「异常处理单加一级总经理审批」。</text>
					</view>
				</view>

				<!-- 动作卡：待确认的修改方案 -->
				<view v-if="proposal && !busy" class="msg">
					<view class="msg-avatar"><text class="msg-avatar-text">AI</text></view>
					<view class="msg-bubble msg-bubble--wide">
						<text class="msg-expert">修改方案 · 等你拍板</text>
						<text v-if="proposal.analysis" class="msg-text">{{ proposal.analysis }}</text>
						<view v-if="proposal.plan && proposal.plan.items && proposal.plan.items.length" class="plan">
							<text v-if="proposal.plan.summary" class="plan-summary">{{ proposal.plan.summary }}</text>
							<view v-for="(it, i) in proposal.plan.items" :key="i" class="plan-item">
								<view class="plan-dot" />
								<view class="plan-body">
									<text class="plan-title">{{ it.title }}</text>
									<text v-if="it.detail" class="plan-detail">{{ it.detail }}</text>
								</view>
							</view>
						</view>
						<view v-for="q in proposal.open_questions || []" :key="q.id" class="sect">
							<text class="sect-title">{{ q.text }}</text>
							<view class="opts">
								<view
									v-for="opt in q.options"
									:key="opt"
									class="opt"
									:class="{ 'opt--on': proposalAnswers[q.id] === opt }"
									@click="proposalAnswers[q.id] = opt"
								>
									<view class="opt-row">
										<text class="opt-text">{{ opt }}</text>
										<text v-if="opt === q.recommended" class="opt-tag">推荐</text>
									</view>
								</view>
							</view>
						</view>
						<view class="bp-actions">
							<view class="bp-btn bp-btn--ghost" @click="rejectProposal">
								<text class="bp-btn-ghost-text">不采纳</text>
							</view>
							<view v-if="proposalHasOpenQuestions" class="bp-btn bp-btn--primary" @click="answerProposal">
								<text class="bp-btn-primary-text">按我的选择出方案</text>
							</view>
							<view v-else class="bp-btn bp-btn--primary" @click="acceptProposal">
								<text class="bp-btn-primary-text">同意，执行</text>
							</view>
						</view>
					</view>
				</view>

				<!-- 发布 / 同步进度 -->
				<view v-if="run && (activity === 'publishing' || activity === 'syncing' || !run.finished)" class="msg">
					<view class="msg-avatar"><text class="msg-avatar-text">AI</text></view>
					<view class="msg-bubble msg-bubble--wide">
						<text class="msg-expert">{{ run.kind === 'sync' ? '正在同步改动' : run.kind === 'demo' ? '正在生成演示数据' : '正在发布到云平台' }}</text>
						<view class="pub-bar"><view class="pub-bar-fill" :style="{ width: `${run.percent || 0}%` }" /></view>
						<text class="pub-percent">{{ run.percent || 0 }}% · {{ run.current_step || (run.finished ? '完成' : '排队中') }}</text>
						<view v-for="st in run.steps || []" :key="st.key" class="pub-task" :class="{ 'pub-task--done': st.status === 'done', 'pub-task--running': st.status === 'running' }">
							<app-icon
								class="pub-task-icon"
								:name="st.status === 'done' ? 'check' : st.status === 'failed' ? 'x' : 'circle'"
								:size="24"
								:color="st.status === 'done' ? '#22c55e' : st.status === 'failed' ? '#dc2626' : st.status === 'running' ? '#2b6eff' : '#cbd5e1'"
								:stroke-width="st.status === 'done' ? 3 : 2"
							/>
							<text class="pub-task-text">{{ st.label }}</text>
							<text v-if="st.total" class="pub-task-count">{{ st.done }}/{{ st.total }}</text>
						</view>
					</view>
				</view>

				<!-- 错误条 -->
				<view v-if="pageError" class="err" @click="reloadAll">
					<app-icon name="alert-circle" :size="26" color="#b91c1c" />
					<text class="err-text">{{ pageError }}</text>
					<text class="err-retry">点此刷新</text>
				</view>

				<view id="chat-bottom" class="chat-bottom" />
			</view>
		</scroll-view>

		<!-- 对话输入条 -->
		<view v-if="stage !== 'ask'" class="composer">
			<ai-composer v-model="revise" :session-id="sessionId" :placeholder="composerPlaceholder" :disabled="busy" @send="sendChat" @act="onComposerAct">
				<template #send="{ send }">
					<view class="composer-send" :class="{ 'composer-send--disabled': !revise.trim() || busy }" @click="send">
						<app-icon v-if="busy" name="loader" :size="26" color="#fff" class="spin" />
						<text v-else class="composer-send-text">发送</text>
					</view>
				</template>
			</ai-composer>
		</view>
	</view>
</template>

<script setup>
import { ref, reactive, computed, nextTick, onUnmounted, watch } from 'vue'
import { onLoad } from '@dcloudio/uni-app'
import AiActionCard from '@/components/ai-action-card/ai-action-card.vue'
import AiComposer from '@/components/ai-composer/ai-composer.vue'
import AiGate from '@/components/ai-gate/ai-gate.vue'
import { saveTeam } from '@/api/ai-composer.js'
import AiPrecheckList from '@/components/ai-precheck-list/ai-precheck-list.vue'
import AiReviewList from '@/components/ai-review-list/ai-review-list.vue'
import { openGap } from '@/utils/ai/mention-store.js'
import { useUiModeStore } from '@/store/ui-mode.js'
import {
	fetchAiQuota,
	fetchStudioSessions,
	createStudioSession,
	fetchStudioView,
	fetchStudioMessages,
	generateStudioClarify,
	answerStudioClarify,
	adoptStudioRecommended,
	generateStudioOutline,
	confirmStudioStage,
	startStudioPipeline,
	stopStudioPipeline,
	autofixStudioPipeline,
	dismissStudioReview,
	restoreStudioReview,
	fixStudioReview,
	skipStudioBroken,
	chatStudio,
	fetchStudioPendingProposal,
	answerStudioProposal,
	acceptStudioProposal,
	rejectStudioProposal,
	publishStudio,
	syncStudio,
	fetchStudioPublishStatus,
	fetchStudioActions,
	fetchStudioAction,
	confirmStudioAction,
	rejectStudioAction,
	isQuotaError,
	showQuotaModal
} from '@/api/ai.js'
import {
	createAbort,
	emptyTurn,
	followTurn,
	pollPipeline,
	waitForRun,
	waitForDemoRun,
	sleep,
	PHASE_STEP,
	STAGE_PROGRESS_TEXT,
	TURN_LABEL,
	formatRelativeTime,
	toFeedSession
} from '@/utils/ai/studio.js'
import { actionState } from '@/utils/ai/action-view.js'
import { buildPrecheckMarks, childMark, columnTabs, findField, flatFields, locateIssue, blockingSummary } from '@/utils/ai/precheck-marks.js'

const uiStore = useUiModeStore()
const largeFontMode = computed(() => uiStore.largeFontMode)

const STEPS = [
	{ key: 'ask', label: '提问' },
	{ key: 'clarify', label: '需求确认' },
	{ key: 'blueprint', label: '生成蓝图' },
	{ key: 'publish', label: '发布上线' }
]
const TEMPLATES = [
	'厂区访客与动火作业审批系统',
	'设备点检与报修维保管理',
	'员工培训与在线考试管理',
	'供应商准入与采购合同协同'
]
const TURN_ACTIVITY = { clarify: 'clarifying', review: 'clarifying', outline: 'outlining', chat: 'modifying', pipeline: 'running' }
const NODE_META = {
	group: { icon: 'folder', tone: 'group', color: '#475569' },
	form: { icon: 'list', tone: 'form', color: '#1d4ed8' },
	flow_form: { icon: 'git-branch', tone: 'flow', color: '#b45309' },
	dashboard: { icon: 'layout', tone: 'dashboard', color: '#15803d' },
	aggregate: { icon: 'chart-bar', tone: 'dashboard', color: '#15803d' }
}

// ---------- 状态 ----------

const prompt = ref('')
const revise = ref('')
const demoData = ref(false)
const scrollTarget = ref('')
const refreshing = ref(false)

const sessionId = ref(0)
const view = ref(null)
const messages = ref([])
const proposal = ref(null)
const proposalAnswers = reactive({})
/** AI 提出来等人确认的操作 */
const actions = ref([])
/** 点过的卡：id → 'confirm' | 'reject'，锁住按钮，连点只交一次 */
const actionWorking = reactive({})
const settledHere = reactive({})
const stopping = ref(false)
const run = ref(null)
const pipeline = ref(null)
const live = reactive(emptyTurn())
const expanded = reactive({})

/** '' | loading | creating | clarifying | outlining | running | modifying | publishing | syncing */
const activity = ref('')
const progressText = ref('')
const pageError = ref('')
const busy = computed(() => activity.value !== '')

const sessions = ref([])
const sessionsLoading = ref(false)
const sessionsError = ref('')

const quota = ref(null)
const quotaText = computed(() => {
	const q = quota.value
	if (!q) return ''
	if (q.unlimited || !q.enforced) return `已用 ${Math.round(Number(q.used) || 0)}`
	return `${Math.max(0, Math.round(Number(q.remaining) || 0))}`
})

let abort = createAbort()

// 本地的需求确认草稿
const draftModules = ref([])
const draftAnswers = reactive({})
let draftVersion = ''

// ---------- 派生 ----------

const session = computed(() => (view.value && view.value.session) || null)
const clarify = computed(() => (view.value && view.value.clarify) || null)

/** 空白会话：在电脑上点了「新建」还没说需求 */
const blank = computed(() => {
	const s = session.value
	return !!s && !String(s.intent_text || '').trim()
})
const showIntent = computed(() => {
	const text = String((session.value && session.value.intent_text) || '').trim()
	return !!text && !timeline.value.some((item) => item.type === 'user' && item.text.trim() === text)
})
const sessionName = (s) => s.system_name || s.title || s.intent_text || '还没说要做什么'

/** 人按了停止（手机或电脑上都算）：只摆「继续生成」，不自动接着跑 */
const progressStopped = computed(() => {
	const s = session.value
	return !!(s && s.progress && s.progress.status === 'aborted' && !['import', 'done'].includes(s.stage))
})

const stage = computed(() => {
	const s = session.value
	if (!s) return 'ask'
	return PHASE_STEP[s.phase] || 'clarify'
})
const stageIndex = computed(() => (blank.value ? 0 : STEPS.findIndex((x) => x.key === stage.value)))
const navSubtitle = computed(() => {
	const s = session.value
	if (!s) return '对话式生成表单 / 流转 / 报表'
	if (blank.value) return '等你说需求'
	return s.phase_label || STEPS[stageIndex.value]?.label || ''
})

const expertLine = computed(() => {
	const ex = session.value && session.value.expert
	if (!ex) return ''
	const name = ex.name || (ex.routing && ex.routing.expert_name)
	const type = ex.routing && ex.routing.system_type
	if (name) return type ? `${name} · ${type}` : `${name} 为你服务`
	return type ? `${type} · 通用专家为你服务` : ''
})

/** 历史过程：服务端 conversation 消息 → 可渲染的时间线 */
const timeline = computed(() => {
	const out = []
	for (const m of messages.value) {
		const p = m.payload || {}
		if (m.role === 'user') {
			if (m.content) out.push({ id: m.id, type: 'user', text: m.content })
			continue
		}
		if (m.kind === 'status' && Array.isArray(p.lines) && p.lines.length) {
			out.push({ id: m.id, type: 'status', lines: p.lines })
			continue
		}
		if (m.kind === 'thinking') {
			const text = Array.isArray(p.scopes)
				? p.scopes.map((s) => (s.label ? `【${s.label}】\n` : '') + (s.text || '')).join('\n\n').trim()
				: String(m.content || '').trim()
			if (text) out.push({ id: m.id, type: 'thinking', text })
			continue
		}
		if (m.content) out.push({ id: m.id, type: 'say', text: m.content })
		actions.value
			.filter((a) => a.message_id === m.id && !isOpenAction(a))
			.forEach((a) => out.push({ id: `a${a.id}`, type: 'action', action: a }))
	}
	return out
})

/** 最近一条说发布的回答 */
const publishSayId = computed(() => {
	const last = [...messages.value].reverse().find((m) => m.role !== 'user' && m.payload && m.payload.card === 'publish')
	return last ? last.id : 0
})
/** 现在能点的发布按钮（服务端按真实记录算）；忙的时候不摆 */
const publishActions = computed(() => {
	const facts = session.value && session.value.publish_facts
	return facts && !busy.value && Array.isArray(facts.actions) ? facts.actions : []
})
/** 剩下的错都能先不建时，服务端才给这个按钮 */
const skipAction = computed(() => publishActions.value.find((a) => a.key === 'publish_skip') || null)
function onPublishAct(key) {
	if (key === 'sync') sync()
	else if (key === 'fix') autofix()
	else if (key === 'publish_skip') publishSkip()
	else publish()
}
/** 有问题的先不建：逐条列给人看，点了才拿掉，再走平常的发布 */
function publishSkip() {
	const items = session.value.publish_facts.skippable || []
	uni.showModal({
		title: '有问题的先不建',
		content: `下面这几样先不建，其余照常发布：\n${items.map((i) => `· ${i.name}：${i.reason}`).join('\n')}\n不扣点，以后可以在检查建议里一样一样补上。`,
		confirmText: '去发布',
		cancelText: '再看看',
		success: async (res) => {
			if (!res.confirm) return
			const done = await guard('modifying', '没改成', async () => {
				const out = await skipStudioBroken(sessionId.value)
				await reloadAll()
				return out
			})
			if (done) publish()
		}
	})
}
const planNotes = computed(() => ((view.value && view.value.plan_notes) || []).map((t) => t.replace(/^- /, '· ')))

/** 有步骤没有审批人：三个办法摆到输入框上面；点过「先不管」又没变的不再冒出来 */
watch(
	() => JSON.stringify((session.value && session.value.publish_facts && session.value.publish_facts.approver_steps) || []),
	(now) => {
		if (sessionId.value) openGap(Number(sessionId.value), JSON.parse(now))
	},
	{ immediate: true }
)

/** 检查建议：没发布的先展开，在用的系统收着 */
const review = computed(() => (session.value && !busy.value && ['ready', 'published'].includes(session.value.phase) ? session.value.review || null : null))
const reviewToggled = ref(null)
const reviewOpen = computed(() => (reviewToggled.value === null ? !!session.value && session.value.phase !== 'published' : reviewToggled.value))

function jumpToReview(item) {
	const place = item.places[0]
	const flow = item.rule.startsWith('tier_')
	jumpToIssue({
		id: `review-${item.key}`,
		level: 'warning',
		message: item.text,
		key: place.form,
		tab: flow ? 'flow' : 'form',
		tabLabel: flow ? '审批' : '表单',
		fieldId: flow ? '' : place.field
	})
}
function askReview(text) {
	revise.value = revise.value.trim() ? `${revise.value.trim()}\n${text}` : text
	toast('已填到下面的输入框，您看过再发')
}
async function settleReview(run) {
	await guard('modifying', '没记住', async () => {
		await run()
		await refreshView()
	})
}
/** 程序直接改，不扣点；先给看改什么 */
function fixReview(item) {
	const lines = item.fix.preview || []
	const more = lines.length > 5 ? `\n还有 ${lines.length - 5} 处同样的改动` : ''
	const live = session.value && session.value.phase === 'published' ? '\n正在用的系统要再点「同步改动」才会变。' : ''
	uni.showModal({
		title: '这样改',
		content: `${lines.slice(0, 5).join('\n')}${more}\n不扣点，改完可以在电脑上撤回。${live}`,
		confirmText: '改吧',
		cancelText: '先不改',
		success: async (res) => {
			if (!res.confirm) return
			const done = await guard('modifying', '没改成', async () => {
				progressText.value = '正在改'
				const out = await fixStudioReview(sessionId.value, item.keys)
				await reloadAll()
				return out
			})
			if (done) toast(done.fixed ? `改好了 ${done.fixed} 处` : '这几处已经改过了')
		}
	})
}

function isOpenAction(a) {
	const state = actionState(a)
	return state === 'pending' || state === 'executing'
}

const openActions = computed(() => {
	const linked = new Set(messages.value.map((m) => m.id))
	// 没挂在哪句话下面的，处理完也留在原处，让人看到结果
	return actions.value.filter((a) => isOpenAction(a) || (settledHere[a.id] && !linked.has(a.message_id)))
})

const liveVisible = computed(() => live.status === 'running' || (live.status === 'failed' && !!live.id))

const pipelineVisible = computed(() => {
	if (activity.value === 'running') return true
	const p = pipeline.value
	return !!(p && (p.status === 'running' || p.status === 'queued' || p.alive))
})
const pipelinePercent = computed(() => Math.max(0, Math.min(100, Math.round(Number(pipeline.value && pipeline.value.percent) || 0))))
const pipelineStages = computed(() => (pipeline.value && Array.isArray(pipeline.value.stages) ? pipeline.value.stages : []))

/** 当前该摆出来的动作卡 */
const card = computed(() => {
	const s = session.value
	if (!s || busy.value || liveVisible.value) return ''
	if (proposal.value) return ''
	if (run.value && !run.value.finished) return ''
	if (progressStopped.value && ['generating', 'outlined', 'needs_fix', 'published'].includes(s.phase)) return 'stopped'
	switch (s.phase) {
		case 'drafting':
			if (clarify.value && (clarify.value.modules.length || clarify.value.questions.length)) return 'clarify'
			return !blank.value && s.turn && s.turn.status === 'failed' ? 'clarify-retry' : ''
		case 'clarified':
			return view.value.columns && view.value.columns.length ? 'outline' : 'outline-missing'
		case 'outlined':
			// 目录已确认但流水线没在跑（例如上次被停掉）：给一个「开始生成」
			return 'outlined'
		case 'generating':
			// 后台没在跑却还写着生成中：上次断在半路，由人决定要不要接着做
			return 'stopped'
		case 'needs_fix':
			return 'needs_fix'
		case 'ready':
			return 'ready'
		case 'published':
		case 'archived':
			return 'published'
		default:
			return ''
	}
})
const cardTitle = computed(() => ({
	outline: '目录规划好了，确认后整套系统自动生成',
	outlined: '目录已确认，可以开始生成',
	ready: '蓝图已生成，自检通过',
	needs_fix: '生成完了，但自检没有通过',
	stopped: progressStopped.value ? '已停止' : '上次没有做完',
	published: '发布记录'
})[card.value] || '')

const clarifyFollowUp = computed(() => {
	const c = clarify.value
	return !!(c && Array.isArray(c.follow_up_keys) && c.follow_up_keys.length)
})
const visibleQuestions = computed(() => {
	const c = clarify.value
	if (!c) return []
	if (clarifyFollowUp.value) return c.questions.filter((q) => c.follow_up_keys.includes(q.key))
	return c.questions
})

const needsFixText = computed(() => {
	const s = session.value
	const pc = view.value && view.value.precheck
	if (pc && pc.summary && pc.summary.errors) return `自检发现 ${pc.summary.errors} 处问题，可以让 AI 自动修一轮，或用一句话告诉它怎么改。`
	return (s && s.last_error) || '有几张表单没有生成完整，可以让 AI 自动修一轮。'
})

// ---------- 自检标色（和电脑端同一口径，规则在 utils/ai/precheck-marks.js） ----------

/** 摆着目录的几张卡；别的时候没有栏目可标 */
const TREE_CARDS = ['outline', 'outlined', 'ready', 'needs_fix', 'stopped', 'published']
const precheck = computed(() => (view.value && view.value.precheck) || null)
const marks = computed(() => buildPrecheckMarks(precheck.value && precheck.value.ran !== false ? precheck.value.issues : [], view.value && view.value.columns))
const marksVisible = computed(() => TREE_CARDS.includes(card.value) && marks.value.total > 0)
const stripText = computed(() => {
	const parts = []
	if (marks.value.errors.length) parts.push(`${marks.value.errors.length} 处要改`)
	if (marks.value.warnings.length) parts.push(`${marks.value.warnings.length} 条建议`)
	return `自检：${parts.join('，')}${marks.value.errors.length ? '' : '，不影响发布'}`
})
/** 最近一次刷新没成功：页面上还是老结果，要说出来 */
const viewStale = ref(false)
const listNote = computed(() => {
	if (viewStale.value) return '刚才没有刷新成功，这里还是上一次的结果。下拉可以再刷新一次。'
	return card.value === 'stopped' ? '这是上一次自检的结果，继续生成后会重新检查。' : ''
})
const precheckHintRetry = computed(() => !precheck.value)
const precheckHint = computed(() => {
	if (!['ready', 'needs_fix', 'stopped', 'published'].includes(card.value)) return ''
	if (!precheck.value) return '自检结果没有取到，点这里再取一次。'
	if (precheck.value.ran === false && card.value !== 'published') return '自检还没有跑完。跑完后，有问题的栏目会在下面标出来。'
	return ''
})

/** 有要改的默认展开清单；只有建议时收着，别吓人 */
const issuesOpen = ref(false)
watch(
	() => marks.value.errors.length,
	(n, old) => {
		if (n > 0 && !old) issuesOpen.value = true
	}
)

/** 展开的栏目：key → 看哪个分段 */
const opened = reactive({})
/** 刚从清单跳过来的那一条 */
const focus = reactive({ issueId: '', key: '', fieldId: '', level: '', message: '', note: '' })
const clearFocus = () => Object.assign(focus, { issueId: '', key: '', fieldId: '', level: '', message: '', note: '' })
function resetMarks() {
	clearFocus()
	Object.keys(opened).forEach((k) => delete opened[k])
	issuesOpen.value = false
	viewStale.value = false
}

function toggleColumn(col) {
	if (!col.canOpen) {
		// 分组自己没问题、下面的栏目有：带过去看该先改的那一条
		if (col.firstInside) jumpToIssue(col.firstInside)
		return
	}
	if (opened[col.key] !== undefined) {
		delete opened[col.key]
		if (focus.key === col.key) clearFocus()
		return
	}
	// 先看有问题的那一段，要改的优先
	const mark = marks.value.byColumn[col.key]
	opened[col.key] = mark ? mark.items[0].tab : ''
}

const panels = computed(() => {
	const v = view.value
	const out = {}
	if (!v || !Array.isArray(v.columns)) return out
	v.columns.forEach((c) => {
		if (!c.key || opened[c.key] === undefined || out[c.key]) return
		const mark = marks.value.byColumn[c.key]
		const items = mark ? mark.items : []
		const tabs = columnTabs(c, v, mark)
		const tab = tabs.some((t) => t.key === opened[c.key]) ? opened[c.key] : tabs.length ? tabs[0].key : ''
		const mine = items.filter((it) => it.tab === tab)
		const form = (v.forms || {})[c.key]
		const all = tab === 'form' ? flatFields(form) : []
		const placed = new Set()
		const fields = all.map((f) => {
			const own = mine.filter((it) => findField(all, it) === f)
			own.forEach((it) => placed.add(it.id))
			return {
				...f,
				items: own,
				level: own.some((it) => it.level === 'error') ? 'error' : own.length ? 'warning' : '',
				focused: focus.key === c.key && !!focus.fieldId && focus.fieldId === f.id,
				meta: [f.type === f.label ? '' : f.type, f.required ? '必填' : '', f.hidden ? '隐藏' : ''].filter(Boolean).join(' · ')
			}
		})
		out[c.key] = { tabs, tab, marked: items.length > 0, loose: mine.filter((it) => !placed.has(it.id)), fields, lines: panelLines(tab, c, v, fields.length) }
	})
	return out
})

/** 手机上只看个大概：有什么、有几样；改要去电脑上 */
function panelLines(tab, column, v, fieldCount) {
	const rows = (list) => (Array.isArray(list) ? list.filter((x) => x && x.column_key === column.key) : [])
	const none = '这里还没有做出来。'
	if (tab === 'form') return fieldCount ? [] : [(v.field_failures || {})[column.key] ? '这张表单的字段没有生成成功。' : '这张表单还没有字段。']
	if (tab === 'flow') {
		const list = rows(v.approval_flows)
		return list.length ? list.map((f) => `流转一共 ${Number(f.node_count) || 0} 个节点。流程图在电脑上看和改。`) : [none]
	}
	if (tab === 'print') {
		const list = rows(v.print_templates)
		return list.length ? list.map((p) => `打印模板：${p.name || '没有名称'}`).concat('版式在电脑上看和改。') : [none]
	}
	if (tab === 'data_flow') {
		const list = rows(v.data_flows)
		return list.length ? list.map((d) => `报表数据：${d.name || '没有名称'}`).concat('取数过程在电脑上看和改。') : [none]
	}
	if (tab === 'page') {
		const list = rows(v.pages)
		return list.length ? list.map((p) => (p.widget_count ? `这一页有 ${p.widget_count} 个图表和文字块。` : '这一页已经做好。')).concat('页面设计在电脑上看和改。') : [none]
	}
	return []
}

const scrollTo = (id) => {
	scrollTarget.value = ''
	nextTick(() => nextTick(() => (scrollTarget.value = id)))
}
function showIssueList() {
	issuesOpen.value = true
	scrollTo('precheck-list')
}

/** 点一条问题：展开那一栏、切到那一段、标出那个字段，并写明在哪改 */
function jumpToIssue(item) {
	const at = locateIssue(item, view.value && view.value.columns, view.value)
	Object.assign(focus, { issueId: item.id, key: at.key, fieldId: at.fieldId, level: item.level, message: item.message, note: at.note })
	if (at.index < 0) {
		scrollTo('bp-top')
		return
	}
	opened[at.key] = at.tab
	const panel = panels.value[at.key]
	const fi = at.fieldId && panel ? panel.fields.findIndex((f) => f.focused) : -1
	scrollTo(fi >= 0 ? `col-${at.index}-f-${fi}` : `col-${at.index}`)
}

const columnTree = computed(() => {
	const v = view.value
	if (!v || !Array.isArray(v.columns)) return []
	const flows = new Set((v.approval_flows || []).map((f) => f.column_key))
	const prints = new Set((v.print_templates || []).map((p) => p.column_key))
	const failures = v.field_failures || {}
	const forms = v.forms || {}
	return v.columns.map((c) => {
		const meta = NODE_META[c.node_type] || NODE_META.form
		let badge = ''
		let badgeOk = false
		let badgeBad = false
		if (c.node_type === 'form' || c.node_type === 'flow_form') {
			if (failures[c.key]) {
				badge = '待修复'
				badgeBad = true
			} else if (forms[c.key]) {
				const n = flatFields(forms[c.key]).filter((f) => !f.depth).length
				badge = n ? `${n} 字段` : '已生成'
				badgeOk = true
			}
			const extra = []
			if (flows.has(c.key)) extra.push('审批')
			if (prints.has(c.key)) extra.push('打印')
			if (extra.length) badge = badge ? `${badge} · ${extra.join('/')}` : extra.join('/')
		}
		const mark = marks.value.byColumn[c.key] || { errors: 0, warnings: 0 }
		const inside = c.node_type === 'group' ? childMark(c.key, v.columns, marks.value.byColumn) : { errors: 0, warnings: 0, first: null }
		const pills = []
		if (mark.errors) pills.push({ level: 'error', text: `${mark.errors} 处要改` })
		if (mark.warnings) pills.push({ level: 'warning', text: `${mark.warnings} 条建议` })
		if (inside.errors) pills.push({ level: 'error', child: true, text: `下面有 ${inside.errors} 处要改` })
		if (inside.warnings) pills.push({ level: 'warning', child: true, text: `下面有 ${inside.warnings} 条建议` })
		return {
			key: c.key,
			level: mark.errors ? 'error' : mark.warnings ? 'warning' : '',
			pills,
			firstInside: inside.first,
			canOpen: !!c.key && (c.node_type !== 'group' || mark.errors + mark.warnings > 0),
			name: c.name || '没有名字的栏目',
			purpose: c.purpose || '',
			depth: Number(c.depth) || (c.parent_key ? 1 : 0),
			icon: meta.icon,
			tone: meta.tone,
			color: meta.color,
			badge,
			badgeOk,
			badgeBad
		}
	})
})

const proposalHasOpenQuestions = computed(() => !!(proposal.value && Array.isArray(proposal.value.open_questions) && proposal.value.open_questions.length))

const composerPlaceholder = computed(() => {
	if (busy.value) return progressText.value || 'AI 正在处理…'
	if (blank.value) return '说说你想管什么事，例如：设备每天点检'
	if (stage.value === 'clarify') return '补充需求，我会重新理解一遍'
	if (stage.value === 'publish') return '继续修改，例如：点检记录加拍照字段'
	return '一句话修改，例如：审批加一级总经理'
})

// ---------- 工具 ----------

const go = (url) => uni.navigateTo({ url })
const goWork = () => uni.reLaunch({ url: '/pages/work/index' })
const toast = (title) => uni.showToast({ title, icon: 'none', duration: 2200 })
const toggleThink = (id) => {
	expanded[id] = !expanded[id]
}
const phaseTone = (phase) => (phase === 'published' ? 'published' : phase === 'ready' || phase === 'outlined' || phase === 'clarified' || phase === 'needs_fix' ? 'ready' : 'clarified')

const scrollBottom = () => {
	nextTick(() => {
		scrollTarget.value = ''
		nextTick(() => {
			scrollTarget.value = 'chat-bottom'
		})
	})
}

/** 把错误落成用户能看懂的一句话；额度类错误引导去套餐页 */
const fail = (error, fallback) => {
	const message = (error && error.message) || fallback
	if (isQuotaError(error)) {
		// G2：点数模式说清「这次要 / 可用 / 还差」几点，引导去买点数；老口径文案不变
		showQuotaModal(error, '看点数')
		return
	}
	pageError.value = message
	toast(message)
}

/** 包一段动作：设置忙碌态、吞错、恢复 */
async function guard(label, fallback, fn) {
	if (busy.value) return null
	activity.value = label
	pageError.value = ''
	try {
		return await fn()
	} catch (error) {
		fail(error, fallback)
		return null
	} finally {
		activity.value = ''
		progressText.value = ''
	}
}

// ---------- 载入 ----------

async function refreshQuota() {
	quota.value = await fetchAiQuota().catch(() => quota.value)
	if (quota.value) uiStore.applyAiQuota(quota.value)
}

async function loadSessions() {
	sessionsLoading.value = true
	sessionsError.value = ''
	try {
		const list = await fetchStudioSessions()
		sessions.value = Array.isArray(list) ? list : []
		uiStore.replaceBuildSessions(sessions.value.map((s) => toFeedSession(s)))
	} catch (error) {
		sessionsError.value = (error && error.message) || '载入会话失败'
	} finally {
		sessionsLoading.value = false
	}
}

async function refreshView() {
	let next
	try {
		next = await fetchStudioView(sessionId.value)
	} catch (error) {
		viewStale.value = true
		throw error
	}
	viewStale.value = false
	// 问题清单换了一批，上次跳到哪就不算数了
	const before = JSON.stringify(precheck.value && precheck.value.issues)
	view.value = next
	if (JSON.stringify(next.precheck && next.precheck.issues) !== before) clearFocus()
	pipeline.value = (next.session && next.session.progress) || pipeline.value
	syncDraft(next.clarify)
	syncFeed(next)
}

async function refreshMessages() {
	const list = await fetchStudioMessages(sessionId.value)
	messages.value = Array.isArray(list) ? list : []
}

async function refreshProposal() {
	proposal.value = await fetchStudioPendingProposal(sessionId.value).catch(() => null)
	Object.keys(proposalAnswers).forEach((k) => delete proposalAnswers[k])
	if (proposal.value && Array.isArray(proposal.value.open_questions)) {
		proposal.value.open_questions.forEach((q) => {
			if (q.recommended) proposalAnswers[q.id] = q.recommended
		})
	}
}

async function refreshActions() {
	const list = await fetchStudioActions(sessionId.value).catch(() => null)
	if (Array.isArray(list)) actions.value = list
}

function putAction(next) {
	if (!next || !next.id) return
	const i = actions.value.findIndex((a) => a.id === next.id)
	if (i >= 0) actions.value.splice(i, 1, next)
	else actions.value.push(next)
}

async function loadAction(id) {
	if (!id) return
	putAction(await fetchStudioAction(sessionId.value, id).catch(() => null))
	scrollBottom()
}

/** 确认 / 取消：先锁按钮再发请求。没连上时去服务端看一眼真实状态，还在等才放开 */
async function settleAction(action, verb) {
	const id = action.id
	if (actionWorking[id]) return
	actionWorking[id] = verb
	settledHere[id] = true
	const sid = sessionId.value
	try {
		putAction(await (verb === 'confirm' ? confirmStudioAction(sid, id) : rejectStudioAction(sid, id)))
	} catch (error) {
		const fresh = (error && error.body && error.body.data) || null
		if (fresh && fresh.id === id) {
			putAction(fresh)
			toast((error && error.message) || '这张卡已经处理过了')
		} else {
			const now = await fetchStudioAction(sid, id).catch(() => null)
			if (now) putAction(now)
			if (!now || now.status === 'pending') toast((error && error.message) || '没有连上，请再点一次')
		}
	}
	// 还在执行就等它出结果，别让人以为没反应
	for (let i = 0; i < 60 && sid === sessionId.value && !abort.aborted; i += 1) {
		const cur = actions.value.find((a) => a.id === id)
		if (!cur || cur.status !== 'executing') break
		await sleep(2000)
		putAction(await fetchStudioAction(sid, id).catch(() => null))
	}
	delete actionWorking[id]
	if (sid !== sessionId.value) return
	const done = actions.value.find((a) => a.id === id)
	if (done && done.status !== 'pending') await reloadAll()
}

async function reloadAll() {
	try {
		await Promise.all([refreshView(), refreshMessages(), refreshProposal(), refreshActions()])
		pageError.value = ''
	} catch (error) {
		pageError.value = (error && error.message) || '载入工作台失败'
	}
	scrollBottom()
}

/** 首页「AI 智造动态」的缓存跟着真实会话走 */
function syncFeed(v) {
	const s = v && v.session
	if (!s) return
	uiStore.prependBuildSession(
		toFeedSession(s, {
			formsCount: (v.counts && v.counts.forms) || 0,
			flowsCount: (v.counts && v.counts.approval_flows) || 0,
			dashboardsCount: (v.counts && v.counts.pages) || 0,
			printsCount: (v.counts && v.counts.print_templates) || 0
		})
	)
}

/** 需求确认草稿只在澄清内容变化时重置，别把用户点了一半的选择冲掉 */
function syncDraft(c) {
	if (!c) return
	const version = JSON.stringify([c.selected_module_keys, c.answers, c.follow_up_keys, c.questions.map((q) => q.key)])
	if (version === draftVersion) return
	draftVersion = version
	draftModules.value = Array.isArray(c.selected_module_keys) && c.selected_module_keys.length
		? [...c.selected_module_keys]
		: c.modules.filter((m) => m.selected || m.recommended).map((m) => m.key)
	Object.keys(draftAnswers).forEach((k) => delete draftAnswers[k])
	c.questions.forEach((q) => {
		const given = c.answers && c.answers[q.key]
		if (Array.isArray(given) && given.length) {
			draftAnswers[q.key] = [...given]
			return
		}
		const rec = q.options.filter((o) => o.recommended).map((o) => o.key)
		if (rec.length) draftAnswers[q.key] = q.type === 'single' ? [rec[0]] : rec
	})
}

async function openSession(id) {
	abort.aborted = true
	abort = createAbort()
	sessionId.value = Number(id)
	view.value = null
	messages.value = []
	proposal.value = null
	actions.value = []
	stopping.value = false
	run.value = null
	pipeline.value = null
	Object.assign(live, emptyTurn())
	draftVersion = ''
	pageError.value = ''
	resetMarks()

	activity.value = 'loading'
	try {
		await reloadAll()
	} finally {
		activity.value = ''
	}
	await bootstrap()
}

/**
 * 进入工作台后接上没跑完的事：
 *  - 刚创建的会话还停在 intent：直接跑第一轮需求理解（空白会话除外）
 *  - 流水线还在后台跑：订阅进度。停掉的、断在半路的不自动接着跑，免得不知不觉用掉点数
 *  - 其它回合还在跑：从头回放
 *  - 发布 / 同步在网关队列里：接着等
 */
async function bootstrap() {
	const s = session.value
	if (!s) return

	// 空白会话等人先开口；说过需求、还没开始理解的才直接跑第一轮
	if (s.stage === 'intent' && !s.turn) {
		if (!blank.value) await runClarify()
		return
	}

	const pipelineTurn = s.turn && s.turn.kind === 'pipeline' && s.turn.status === 'running' && s.turn.alive
	if (pipelineTurn || (s.progress && s.progress.alive)) {
		await runPipeline()
		return
	}

	if (s.turn && s.turn.status === 'running' && s.turn.alive) {
		await guard(TURN_ACTIVITY[s.turn.kind] || 'modifying', '载入工作台失败', async () => {
			await followAndReload(s.turn)
			return true
		})
		await afterTurnMaybePipeline()
		return
	}

	if (s.is_busy) {
		await waitUntilIdle()
		return
	}

	await resumePendingRun()
}

async function waitUntilIdle() {
	await guard('modifying', '载入工作台失败', async () => {
		const deadline = Date.now() + 10 * 60 * 1000
		while (Date.now() < deadline && !abort.aborted) {
			await sleep(2000)
			await refreshView()
			const now = session.value
			if (!now || !now.is_busy) break
			if (now.progress && now.progress.alive) {
				activity.value = ''
				await runPipeline()
				return true
			}
		}
		await reloadAll()
		return true
	})
}

async function resumePendingRun() {
	const status = await fetchStudioPublishStatus(sessionId.value).catch(() => null)
	const pending = status && status.run
	if (pending && !pending.finished) {
		run.value = pending
		const isSync = pending.kind === 'sync'
		await guard(isSync ? 'syncing' : 'publishing', isSync ? '同步失败' : '发布失败', async () => {
			run.value = await waitForRun(sessionId.value, pending.id, { abort, onTick: (r) => (run.value = r) })
			await reloadAll()
			return true
		})
	}
}

// ---------- 回合 ----------

/** 跟着一个回合跑到头并刷新；失败抛错 */
async function followAndReload(turn) {
	if (!turn || turn.status !== 'running') {
		await reloadAll()
		return null
	}
	progressText.value = TURN_LABEL[turn.kind] ? `正在${TURN_LABEL[turn.kind]}` : '正在处理'
	const final = await followTurn(sessionId.value, turn, live, {
		abort,
		onEvent: (event) => {
			if (event.event === 'card' && event.payload && event.payload.kind === 'action') loadAction(Number(event.payload.action_id))
			if (event.event === 'progress' && event.payload && Array.isArray(event.payload.stages)) pipeline.value = event.payload
			if (event.event === 'say' || event.event === 'item_done' || event.event === 'status') scrollBottom()
		}
	})
	const failed = live.status === 'failed' || (final && final.status === 'failed')
	const reason = (final && final.message) || live.message || '生成失败'
	const result = live.result
	await reloadAll()
	Object.assign(live, emptyTurn())
	if (failed) throw new Error(reason)
	return result
}

async function runTurn(label, fallback, start) {
	return guard(label, fallback, async () => {
		const accepted = await start()
		await followAndReload(accepted && accepted.turn)
		return accepted || {}
	})
}

/** 回合跑完会话可能已经进了流水线（例如方案执行完接着重跑字段） */
async function afterTurnMaybePipeline() {
	const s = session.value
	if (!s) return
	const running = s.turn && s.turn.kind === 'pipeline' && s.turn.status === 'running' && s.turn.alive
	if (running || (s.progress && s.progress.alive)) {
		await runPipeline()
		return
	}
	// 空白会话说完第一句，后台会接着跑下一段，跟上去看
	if (s.turn && s.turn.status === 'running' && s.turn.alive) {
		await guard(TURN_ACTIVITY[s.turn.kind] || 'modifying', '载入工作台失败', async () => {
			await followAndReload(s.turn)
			return true
		})
	}
}

// ---------- 第一步：创建会话 ----------

async function startSession() {
	const text = prompt.value.trim()
	if (!text || busy.value) return
	const created = await guard('creating', '创建会话失败', () => createStudioSession({ intent_text: text }))
	if (!created || !created.id) return
	// E4：第一页就选了专家的，建好会话马上设上；没设上不挡路，进去以后还能再选
	const expertId = askRef.value && askRef.value.pendingExpert()
	if (expertId) await saveTeam(created.id, { lead_id: expertId, member_ids: [] }).catch(() => toast('专家没有选上，进去以后可以再选一次'))
	prompt.value = ''
	await openSession(created.id)
	refreshQuota()
}

// ---------- 需求确认 ----------

async function runClarify(supplement) {
	const ok = await runTurn('clarifying', '理解需求失败', () => generateStudioClarify(sessionId.value, supplement))
	refreshQuota()
	return ok !== null
}

const toggleModule = (key) => {
	const i = draftModules.value.indexOf(key)
	if (i >= 0) draftModules.value.splice(i, 1)
	else draftModules.value.push(key)
}
const isAnswered = (qKey, optKey) => Array.isArray(draftAnswers[qKey]) && draftAnswers[qKey].includes(optKey)
const toggleAnswer = (q, optKey) => {
	const cur = Array.isArray(draftAnswers[q.key]) ? draftAnswers[q.key] : []
	if (q.type === 'single') {
		draftAnswers[q.key] = cur.includes(optKey) ? [] : [optKey]
		return
	}
	draftAnswers[q.key] = cur.includes(optKey) ? cur.filter((k) => k !== optKey) : [...cur, optKey]
}

async function confirmClarify() {
	if (busy.value) return
	const missing = visibleQuestions.value.find((q) => q.required && !(Array.isArray(draftAnswers[q.key]) && draftAnswers[q.key].length))
	if (missing) {
		toast(`请先回答「${missing.title}」`)
		return
	}
	if (!clarifyFollowUp.value && !draftModules.value.length) {
		toast('至少选择一个模块')
		return
	}
	const answers = {}
	Object.keys(draftAnswers).forEach((k) => {
		if (Array.isArray(draftAnswers[k]) && draftAnswers[k].length) answers[k] = draftAnswers[k]
	})
	const accepted = await runTurn('clarifying', '确认需求失败', () =>
		answerStudioClarify(sessionId.value, { selected_module_keys: draftModules.value, answers, confirm: true })
	)
	refreshQuota()
	if (!accepted) return
	if (!accepted.turn && session.value && session.value.stage === 'outline' && !(view.value.columns && view.value.columns.length)) {
		await runOutline()
	}
}

async function adoptRecommended() {
	if (busy.value) return
	const accepted = await runTurn('clarifying', '采用推荐答案失败', () => adoptStudioRecommended(sessionId.value, true))
	refreshQuota()
	if (!accepted) return
	if (!accepted.turn && session.value && session.value.stage === 'outline' && !(view.value.columns && view.value.columns.length)) {
		await runOutline()
	}
}

// ---------- 目录 ----------

async function runOutline() {
	await runTurn('outlining', '规划目录失败', () => generateStudioOutline(sessionId.value))
	refreshQuota()
}

async function confirmOutline() {
	if (busy.value) return
	const ok = await guard('outlining', '确认目录失败', async () => {
		await confirmStudioStage(sessionId.value)
		await refreshView()
		return true
	})
	if (!ok) return
	await runPipeline()
}

// ---------- 自动流水线 ----------

function applyProgress(p) {
	if (!p) return
	pipeline.value = p
	progressText.value = p.message || STAGE_PROGRESS_TEXT[p.stage] || '正在生成'
}

async function runPipeline() {
	if (busy.value) return
	activity.value = 'running'
	pageError.value = ''
	try {
		progressText.value = STAGE_PROGRESS_TEXT[(session.value && session.value.stage) || ''] || '正在生成'
		const started = await startStudioPipeline(sessionId.value)
		applyProgress(started.progress)
		scrollBottom()

		if (started.done && !(started.progress && started.progress.status === 'queued')) {
			await reloadAll()
		} else {
			const turn = started.session && started.session.turn
			if (turn && turn.kind === 'pipeline' && turn.status === 'running') {
				await followAndReload(turn)
			} else {
				await pollPipeline(sessionId.value, { abort, onProgress: applyProgress })
				await reloadAll()
			}
		}
	} catch (error) {
		await reloadAll().catch(() => {})
		// 会话自己退回了目录确认那一步：界面已经把确认卡摆出来了，别再补一条红条
		if (!(session.value && session.value.phase === 'clarified')) fail(error, '生成失败')
	} finally {
		activity.value = ''
		progressText.value = ''
		refreshQuota()
	}

	stopping.value = false
	// 自检没过先自动修一轮。人按了停止的不修：那会接着用点数
	if (session.value && session.value.phase === 'needs_fix' && !progressStopped.value) await autofix(true)
}

async function autofix(silent = false) {
	if (busy.value) return
	const ok = await guard('running', '自动修复失败', async () => {
		progressText.value = '正在自动修复'
		await autofixStudioPipeline(sessionId.value)
		await reloadAll()
		return true
	})
	if (!ok) {
		stopping.value = false
		return
	}
	if (session.value && session.value.phase === 'needs_fix' && silent) {
		stopping.value = false
		toast('自动修复后仍有问题，可以用一句话告诉 AI 怎么改')
		return
	}
	// 修的时候人按了停止（或在电脑上停了），就停在这里
	if (stopping.value || progressStopped.value) {
		stopping.value = false
		return
	}
	await runPipelineOnce()
	stopping.value = false
}

/** 自动修复之后再跑一次，不再递归自动修 */
async function runPipelineOnce() {
	if (busy.value) return
	activity.value = 'running'
	try {
		const started = await startStudioPipeline(sessionId.value)
		applyProgress(started.progress)
		if (started.done && !(started.progress && started.progress.status === 'queued')) {
			await reloadAll()
			return
		}
		const turn = started.session && started.session.turn
		if (turn && turn.kind === 'pipeline' && turn.status === 'running') await followAndReload(turn)
		else {
			await pollPipeline(sessionId.value, { abort, onProgress: applyProgress })
			await reloadAll()
		}
	} catch (error) {
		await reloadAll().catch(() => {})
		fail(error, '生成失败')
	} finally {
		activity.value = ''
		progressText.value = ''
		refreshQuota()
	}
}

/** 请求停止后接着看进度，等后台真停下来再换成「继续生成」，不提前假装停了 */
function stopPipeline() {
	if (stopping.value) return
	uni.showModal({
		title: '停止生成？',
		content: '正在做的这一段做完就停。做好的都会留着，想继续时再点「继续生成」。',
		confirmText: '停止',
		cancelText: '接着做',
		success: async (res) => {
			if (!res.confirm || stopping.value) return
			stopping.value = true
			try {
				await stopStudioPipeline(sessionId.value)
			} catch (error) {
				stopping.value = false
				toast((error && error.message) || '没有停下来，请再点一次')
			}
		}
	})
}

// ---------- 对话修改 ----------

const askRef = ref(null)

/** E4：输入框「/」菜单里选的动作。会改线上系统的先问一声，不直接执行 */
async function onComposerAct(action) {
	if (action.type === 'focus') showIssueList()
	else if (action.type === 'create') reset()
	else if (action.type === 'open' && action.page === 'session') await openSession(action.session_id)
	else if (action.type === 'experts') await reloadAll()
	else if (action.type === 'publish') {
		const syncing = !!(session.value && session.value.phase === 'published' && !session.value.publish_gap)
		uni.showModal({
			title: syncing ? '同步到系统' : '发布到系统',
			content: syncing ? '会把刚才的改动更新到已经在用的系统里。' : '发布后企业里有权限的人就能用。已经建好的部分不会重复建。',
			confirmText: syncing ? '同步' : '发布',
			cancelText: '再看看',
			success: (r) => {
				if (r.confirm) (syncing ? sync : publish)()
			}
		})
	}
}

async function sendChat() {
	const text = revise.value.trim()
	if (!text || busy.value) return
	revise.value = ''

	// 需求确认阶段的一句话是「补充需求」，重新理解一遍
	// 空白会话的第一句话走对话接口，由它定下需求再往下走
	if (stage.value === 'clarify' && !blank.value) {
		if (!(await runClarify(text))) revise.value = revise.value || text
		return
	}

	const result = await guard('modifying', '修改失败', async () => {
		progressText.value = blank.value ? '正在理解你的需求' : '正在理解你的修改'
		const res = await chatStudio(sessionId.value, text)
		if (res && res.turn !== undefined) {
			await followAndReload(res.turn)
		} else {
			await reloadAll()
		}
		return res || {}
	})
	refreshQuota()
	if (!result) {
		// E4：没发出去的话放回输入框（要选「是哪位」时也在那里选）
		revise.value = revise.value || text
		return
	}
	await afterTurnMaybePipeline()
}

async function answerProposal() {
	const p = proposal.value
	if (!p || busy.value) return
	const answers = {}
	Object.keys(proposalAnswers).forEach((k) => {
		if (proposalAnswers[k]) answers[k] = proposalAnswers[k]
	})
	await guard('modifying', '提交答案失败', async () => {
		const res = await answerStudioProposal(sessionId.value, p.id, answers)
		if (res && res.turn !== undefined) await followAndReload(res.turn)
		else await reloadAll()
		return true
	})
}

async function acceptProposal() {
	const p = proposal.value
	if (!p || busy.value) return
	const ok = await guard('modifying', '执行方案失败', async () => {
		progressText.value = '正在按方案修改'
		await acceptStudioProposal(sessionId.value, p.id)
		await reloadAll()
		return true
	})
	refreshQuota()
	if (!ok) return
	await afterTurnMaybePipeline()
}

async function rejectProposal() {
	const p = proposal.value
	if (!p || busy.value) return
	await guard('modifying', '操作失败', async () => {
		await rejectStudioProposal(sessionId.value, p.id)
		await reloadAll()
		return true
	})
}

// ---------- 发布 / 同步 ----------

async function publish() {
	if (busy.value) return
	// 和电脑端一样：有要改的先不发，说清是哪几栏，把清单摆出来
	if (marks.value.errors.length) {
		showIssueList()
		uni.showModal({
			title: '还不能发布',
			content: `自检还有 ${marks.value.errors.length} 处要先改：${blockingSummary(marks.value)}。点清单里的一条，可以跳到要改的地方。`,
			confirmText: '看清单',
			showCancel: false
		})
		return
	}
	// H2：继续上一趟没发布完的，系统已经在了，不再链演示数据
	const wantDemo = demoData.value && !(session.value && session.value.publish_gap)
	const result = await guard('publishing', '发布失败', async () => {
		progressText.value = '正在发布到系统'
		const accepted = await publishStudio(sessionId.value, { demo_data: wantDemo })
		run.value = accepted.run
		scrollBottom()
		const finished = accepted.run.finished
			? accepted.run
			: await waitForRun(sessionId.value, accepted.run.id, { abort, onTick: (r) => (run.value = r) })
		run.value = finished
		await reloadAll()

		let demo = null
		// H2：带硬错误的部分发布后端不链演示数据，别空等
		const gapNow = session.value && session.value.publish_gap
		const softOnly = finished.status === 'partially_succeeded' && (!gapNow || !gapNow.kind || gapNow.kind === 'soft')
		if (wantDemo && (finished.status === 'succeeded' || softOnly)) {
			progressText.value = '正在生成演示数据'
			demo = await waitForDemoRun(sessionId.value, finished.id, { abort, onTick: (r) => (run.value = r) })
		}
		return { run: finished, demo }
	})
	refreshQuota()
	loadSessions()
	if (!result) return

	if (result.run.status === 'succeeded') {
		toast('已发布，系统可以在「工作」里使用了')
	} else if (session.value && session.value.publish_gap) {
		const gap = session.value.publish_gap
		toast(!gap.kind || gap.kind === 'soft' ? gap.message : '还没发布完，卡片上写了还差什么，处理后点「继续发布」')
	} else {
		toast('发布过程中有对象没建成，请查看失败清单后重试')
	}
	if (wantDemo) {
		const d = result.demo
		if (!d) toast('演示数据任务没有按时开始，稍后可在 PC 工作台再试')
		else if (d.status === 'succeeded') toast(`演示数据已就绪${d.rows_written ? `，共 ${d.rows_written} 条` : ''}`)
		else toast('演示数据部分生成，可稍后再生成一次')
	}
	run.value = null
}

async function sync() {
	if (busy.value) return
	const result = await guard('syncing', '同步失败', async () => {
		progressText.value = '正在同步改动'
		const accepted = await syncStudio(sessionId.value)
		run.value = accepted.run
		const finished = accepted.run.finished
			? accepted.run
			: await waitForRun(sessionId.value, accepted.run.id, { abort, onTick: (r) => (run.value = r) })
		run.value = finished
		await reloadAll()
		return finished
	})
	refreshQuota()
	if (!result) return
	toast(result.status === 'succeeded' ? '改动已同步到系统' : '同步有部分没成功，请稍后重试')
	run.value = null
}

// ---------- 其它 ----------

async function onPullRefresh() {
	refreshing.value = true
	try {
		if (sessionId.value) await reloadAll()
	} finally {
		refreshing.value = false
	}
}

const reset = () => {
	abort.aborted = true
	abort = createAbort()
	sessionId.value = 0
	view.value = null
	messages.value = []
	proposal.value = null
	actions.value = []
	stopping.value = false
	run.value = null
	pipeline.value = null
	Object.assign(live, emptyTurn())
	prompt.value = ''
	revise.value = ''
	pageError.value = ''
	resetMarks()
	loadSessions()
}

onLoad(async (query) => {
	refreshQuota()
	const id = Number(query && query.session)
	if (id > 0) {
		loadSessions()
		await openSession(id)
		return
	}
	if (query && query.q) {
		prompt.value = decodeURIComponent(query.q)
	}
	await loadSessions()
})

onUnmounted(() => {
	abort.aborted = true
})
</script>

<style scoped>
.build {
	height: 100vh;
	background: #f4f6fb;
	display: flex;
	flex-direction: column;
}

.spin {
	animation: spin 1s linear infinite;
}

@keyframes spin {
	from { transform: rotate(0deg); }
	to { transform: rotate(360deg); }
}

.bp-btn--off {
	opacity: 0.6;
}

.blank-opts {
	margin-top: 16rpx;
}

.nav-points {
	padding: 6rpx 16rpx;
	border-radius: 999rpx;
	background: #fff7ed;
	border: 1rpx solid #fed7aa;
	display: flex;
	flex-direction: row;
	align-items: center;
	gap: 4rpx;
}

.nav-points-text {
	font-size: 22rpx;
	color: #c2410c;
	font-weight: 700;
}

.stepper {
	display: flex;
	flex-direction: row;
	padding: 20rpx 28rpx 10rpx;
	flex-shrink: 0;
}

.stepper-item {
	flex: 1;
	display: flex;
	flex-direction: column;
	align-items: center;
	position: relative;
}

.stepper-dot {
	width: 40rpx;
	height: 40rpx;
	border-radius: 50%;
	background: #e2e8f0;
	display: flex;
	align-items: center;
	justify-content: center;
	z-index: 1;
}

.stepper-dot-text {
	font-size: 20rpx;
	color: #64748b;
	font-weight: 700;
}

.stepper-item--active .stepper-dot {
	background: linear-gradient(135deg, #2b6eff, #00d2ff);
	box-shadow: 0 0 0 8rpx rgba(43, 110, 255, 0.15);
}

.stepper-item--done .stepper-dot {
	background: #22c55e;
}

.stepper-item--active .stepper-dot-text,
.stepper-item--done .stepper-dot-text {
	color: #fff;
}

.stepper-label {
	margin-top: 8rpx;
	font-size: 20rpx;
	color: #94a3b8;
}

.stepper-item--active .stepper-label {
	color: #2b6eff;
	font-weight: 700;
}

.stepper-line {
	position: absolute;
	top: 20rpx;
	left: 50%;
	width: 100%;
	height: 2rpx;
	background: #e2e8f0;
}

.stepper-item--done .stepper-line {
	background: #86efac;
}

.build-scroll {
	flex: 1;
	min-height: 0;
}

/* ---------- 提问 ---------- */

.ask {
	padding: 10rpx 28rpx 40rpx;
}

.ask-hero {
	position: relative;
	border-radius: 32rpx;
	padding: 44rpx 32rpx 36rpx;
	background: linear-gradient(135deg, #1e3a8a 0%, #2b6eff 55%, #00b4ff 100%);
	overflow: hidden;
	box-shadow: 0 16rpx 36rpx rgba(43, 110, 255, 0.3);
}

.ask-orb {
	position: absolute;
	right: -60rpx;
	top: -60rpx;
	width: 240rpx;
	height: 240rpx;
	border-radius: 50%;
	background: radial-gradient(circle, rgba(255, 255, 255, 0.45), rgba(255, 255, 255, 0) 70%);
}

.ask-title {
	display: block;
	font-size: 38rpx;
	font-weight: 800;
	color: #fff;
	line-height: 1.3;
}

.ask-desc {
	display: block;
	margin-top: 14rpx;
	font-size: 24rpx;
	color: rgba(255, 255, 255, 0.85);
	line-height: 1.6;
}

.ask-box {
	margin-top: 22rpx;
	background: #fff;
	border-radius: 28rpx;
	padding: 24rpx;
	box-shadow: 0 6rpx 20rpx rgba(15, 23, 42, 0.05);
}

.ask-input {
	width: 100%;
	min-height: 180rpx;
	font-size: 28rpx;
	color: #0f172a;
	line-height: 1.6;
	box-sizing: border-box;
}

.ask-footer {
	display: flex;
	flex-direction: row;
	align-items: center;
	justify-content: space-between;
	margin-top: 16rpx;
}

.ask-count {
	font-size: 20rpx;
	color: #94a3b8;
}

.ask-send {
	padding: 16rpx 30rpx;
	border-radius: 999rpx;
	background: linear-gradient(135deg, #2b6eff, #00d2ff);
	box-shadow: 0 8rpx 20rpx rgba(43, 110, 255, 0.3);
	display: flex;
	flex-direction: row;
	align-items: center;
	gap: 10rpx;
}

.ask-send--disabled {
	opacity: 0.45;
	box-shadow: none;
}

.ask-send-text {
	font-size: 26rpx;
	color: #fff;
	font-weight: 700;
}

.chips {
	display: flex;
	flex-direction: row;
	flex-wrap: wrap;
	gap: 12rpx;
	margin-top: 20rpx;
}

.chip {
	padding: 12rpx 22rpx;
	border-radius: 999rpx;
	background: #fff;
	border: 1rpx solid #e2e8f0;
}

.chip-text {
	font-size: 22rpx;
	color: #334155;
}

.history {
	margin-top: 30rpx;
	background: #fff;
	border-radius: 28rpx;
	padding: 24rpx;
}

.history-head {
	display: flex;
	flex-direction: row;
	justify-content: space-between;
	align-items: center;
	margin-bottom: 14rpx;
}

.history-title {
	font-size: 30rpx;
	font-weight: 700;
	color: #0f172a;
}

.history-refresh {
	display: flex;
	flex-direction: row;
	align-items: center;
	gap: 6rpx;
	padding: 6rpx 0 6rpx 16rpx;
}

.history-sub {
	font-size: 22rpx;
	color: #94a3b8;
}

.history-empty {
	padding: 30rpx 0 10rpx;
}

.history-empty-text {
	font-size: 23rpx;
	color: #94a3b8;
	line-height: 1.6;
}

.history-item {
	display: flex;
	flex-direction: row;
	align-items: center;
	padding: 18rpx 0;
	border-top: 1rpx solid #f1f5f9;
}

.history-phase {
	width: 14rpx;
	height: 14rpx;
	border-radius: 50%;
	margin-right: 18rpx;
	flex-shrink: 0;
}

.history-phase--published { background: #22c55e; }
.history-phase--ready { background: #2b6eff; }
.history-phase--clarified { background: #f59e0b; }

.history-body { flex: 1; min-width: 0; }

.history-name {
	display: block;
	font-size: 27rpx;
	font-weight: 600;
	color: #0f172a;
	white-space: nowrap;
	overflow: hidden;
	text-overflow: ellipsis;
}

.history-meta {
	display: block;
	margin-top: 4rpx;
	font-size: 21rpx;
	color: #94a3b8;
}

/* ---------- 对话流 ---------- */

.chat {
	padding: 10rpx 28rpx 30rpx;
}

.msg {
	display: flex;
	flex-direction: row;
	margin-bottom: 22rpx;
}

.msg--user {
	justify-content: flex-end;
}

.msg-avatar {
	width: 60rpx;
	height: 60rpx;
	border-radius: 20rpx;
	background: linear-gradient(135deg, #2b6eff, #00d2ff);
	display: flex;
	align-items: center;
	justify-content: center;
	margin-right: 14rpx;
	flex-shrink: 0;
}

.msg-avatar--live {
	animation: avatar-glow 1.4s ease-in-out infinite;
}

@keyframes avatar-glow {
	0%, 100% { box-shadow: 0 0 0 0 rgba(43, 110, 255, 0.35); }
	50% { box-shadow: 0 0 0 10rpx rgba(43, 110, 255, 0); }
}

.msg-avatar-text {
	font-size: 22rpx;
	color: #fff;
	font-weight: 800;
}

.msg-bubble {
	max-width: 86%;
	background: #fff;
	border-radius: 8rpx 26rpx 26rpx 26rpx;
	padding: 20rpx 22rpx;
	box-shadow: 0 4rpx 14rpx rgba(15, 23, 42, 0.04);
}

.msg-bubble--wide {
	flex: 1;
	max-width: none;
	min-width: 0;
}

.msg-bubble--quiet {
	background: #f8fafc;
	box-shadow: none;
	border: 1rpx solid #eef2f7;
}

.msg--user .msg-bubble {
	background: linear-gradient(135deg, #2b6eff, #3b82f6);
	border-radius: 26rpx 8rpx 26rpx 26rpx;
	max-width: 80%;
}

.msg-expert {
	display: block;
	font-size: 20rpx;
	color: #2b6eff;
	font-weight: 700;
	margin-bottom: 8rpx;
}

.msg-text {
	display: block;
	font-size: 27rpx;
	color: #0f172a;
	line-height: 1.6;
}

.msg-text--gap {
	margin-top: 10rpx;
}

.msg--user .msg-text {
	color: #fff;
}

.expert-line {
	display: flex;
	flex-direction: row;
	align-items: center;
	gap: 8rpx;
	margin: -6rpx 0 20rpx;
	padding: 10rpx 18rpx;
	align-self: flex-start;
	border-radius: 999rpx;
	background: #f1ecff;
}

.expert-line-text {
	font-size: 21rpx;
	color: #5b21b6;
	font-weight: 600;
}

/* 状态行 */
.status-lines {
	display: flex;
	flex-direction: column;
	gap: 10rpx;
}

.status-line {
	display: flex;
	flex-direction: row;
	align-items: center;
	gap: 10rpx;
}

.status-dot {
	width: 16rpx;
	height: 16rpx;
	border-radius: 50%;
	background: #2b6eff;
	margin: 0 2rpx;
	animation: pulse 1s ease-in-out infinite;
}

.status-text {
	font-size: 23rpx;
	color: #334155;
}

.status-line--running .status-text {
	color: #2b6eff;
}

.status-line--failed .status-text {
	color: #dc2626;
}

@keyframes pulse {
	0%, 100% { transform: scale(1); opacity: 1; }
	50% { transform: scale(1.5); opacity: 0.6; }
}

/* 深度思考 */
.think {
	margin-top: 4rpx;
}

.think-head {
	display: flex;
	flex-direction: row;
	align-items: center;
	gap: 6rpx;
}

.think-title {
	flex: 1;
	font-size: 21rpx;
	color: #7c3aed;
	font-weight: 700;
}

.think-text {
	display: block;
	margin-top: 8rpx;
	font-size: 23rpx;
	color: #64748b;
	line-height: 1.6;
	white-space: pre-wrap;
}

.think-text--clamp {
	display: -webkit-box;
	-webkit-box-orient: vertical;
	-webkit-line-clamp: 2;
	overflow: hidden;
	white-space: normal;
}

.live-items {
	margin-top: 12rpx;
	display: flex;
	flex-direction: row;
	flex-wrap: wrap;
	gap: 8rpx;
}

.live-item {
	display: flex;
	flex-direction: row;
	align-items: center;
	gap: 4rpx;
	padding: 6rpx 14rpx;
	border-radius: 999rpx;
	background: #f0fdf4;
}

.live-item-text {
	font-size: 20rpx;
	color: #15803d;
}

/* 分组标题 / 选项 */
.sect {
	margin-top: 18rpx;
}

.sect-title {
	display: block;
	font-size: 24rpx;
	font-weight: 700;
	color: #0f172a;
	margin-bottom: 10rpx;
}

.sect-required {
	color: #dc2626;
}

.sect-why {
	display: block;
	font-size: 21rpx;
	color: #94a3b8;
	margin: -4rpx 0 10rpx;
	line-height: 1.5;
}

.opts {
	display: flex;
	flex-direction: column;
	gap: 10rpx;
}

.opt {
	padding: 14rpx 20rpx;
	border-radius: 16rpx;
	background: #f8fafc;
	border: 1rpx solid #e2e8f0;
}

.opt--on {
	background: #eff6ff;
	border-color: #2b6eff;
}

.opt-row {
	display: flex;
	flex-direction: row;
	align-items: center;
	flex-wrap: wrap;
	gap: 8rpx;
}

.opt-text {
	font-size: 24rpx;
	color: #334155;
	line-height: 1.5;
}

.opt--on .opt-text {
	color: #1d4ed8;
	font-weight: 600;
}

.opt-desc {
	display: block;
	margin-top: 4rpx;
	font-size: 21rpx;
	color: #94a3b8;
	line-height: 1.5;
}

.opt-tag {
	font-size: 18rpx;
	padding: 2rpx 10rpx;
	border-radius: 999rpx;
	background: #dcfce7;
	color: #15803d;
}

.opt-tag--amber {
	background: #fef3c7;
	color: #b45309;
}

.opt-tag--violet {
	background: #ede9fe;
	color: #6d28d9;
}

.card-hint {
	display: block;
	margin-top: 14rpx;
	font-size: 21rpx;
	color: #94a3b8;
	line-height: 1.5;
}

.warn {
	display: flex;
	flex-direction: row;
	align-items: flex-start;
	gap: 10rpx;
	margin-top: 14rpx;
	padding: 14rpx 18rpx;
	border-radius: 16rpx;
	background: #fffbeb;
	border: 1rpx solid #fde68a;
}

.warn-text {
	flex: 1;
	font-size: 22rpx;
	color: #92400e;
	line-height: 1.5;
}

.err {
	display: flex;
	flex-direction: row;
	align-items: center;
	gap: 10rpx;
	margin: 6rpx 0 20rpx;
	padding: 16rpx 20rpx;
	border-radius: 18rpx;
	background: #fef2f2;
	border: 1rpx solid #fecaca;
}

.err-text {
	flex: 1;
	font-size: 22rpx;
	color: #991b1b;
	line-height: 1.5;
}

.err-retry {
	font-size: 22rpx;
	color: #b91c1c;
	font-weight: 700;
}

/* 蓝图 / 目录 */
.bp {
	margin-top: 6rpx;
	border-radius: 22rpx;
	background: #f8fafc;
	border: 1rpx solid #e2e8f0;
	padding: 20rpx;
}

.bp-head {
	margin-bottom: 14rpx;
}

.bp-name {
	display: block;
	font-size: 30rpx;
	font-weight: 800;
	color: #0f172a;
}

.bp-sub {
	display: block;
	font-size: 21rpx;
	color: #64748b;
	margin-top: 4rpx;
}

.bp-stats {
	display: flex;
	flex-direction: row;
	gap: 10rpx;
	margin-bottom: 14rpx;
}

.bp-stat {
	flex: 1;
	background: #fff;
	border-radius: 14rpx;
	padding: 12rpx 0;
	display: flex;
	flex-direction: column;
	align-items: center;
}

.bp-stat-num {
	font-size: 30rpx;
	font-weight: 800;
	color: #2b6eff;
}

.bp-stat-label {
	font-size: 20rpx;
	color: #64748b;
}

.bp-item {
	display: flex;
	flex-direction: row;
	align-items: center;
	padding: 12rpx 0;
	border-top: 1rpx solid #eef2f7;
}

.bp-item-icon {
	width: 52rpx;
	height: 52rpx;
	border-radius: 14rpx;
	display: flex;
	align-items: center;
	justify-content: center;
	margin-right: 14rpx;
	flex-shrink: 0;
}

.bp-item-icon--group { background: #e2e8f0; }
.bp-item-icon--form { background: #dbeafe; }
.bp-item-icon--flow { background: #fef3c7; }
.bp-item-icon--dashboard { background: #dcfce7; }

.bp-item-body { flex: 1; min-width: 0; }

.bp-item-name {
	display: block;
	font-size: 25rpx;
	font-weight: 600;
	color: #0f172a;
}

.bp-item--child .bp-item-name {
	font-weight: 500;
}

.bp-item-desc {
	display: block;
	font-size: 20rpx;
	color: #64748b;
	margin-top: 2rpx;
	line-height: 1.45;
}

.bp-item-status {
	padding: 4rpx 12rpx;
	border-radius: 999rpx;
	background: #f1f5f9;
	margin-left: 10rpx;
	flex-shrink: 0;
}

.bp-item-status--ok {
	background: #dcfce7;
}

.bp-item-status--bad {
	background: #fee2e2;
}

.bp-item-status-text {
	font-size: 18rpx;
	color: #475569;
}

.bp-item-status--ok .bp-item-status-text {
	color: #15803d;
}

.bp-item-status--bad .bp-item-status-text {
	color: #b91c1c;
}

.bp-actions {
	display: flex;
	flex-direction: row;
	gap: 14rpx;
	margin-top: 18rpx;
}

.bp-btn {
	flex: 1;
	height: 76rpx;
	border-radius: 38rpx;
	display: flex;
	flex-direction: row;
	align-items: center;
	justify-content: center;
	gap: 8rpx;
}

.bp-btn--ghost {
	background: #fff;
	border: 1rpx solid #cbd5e1;
}

.bp-btn--primary {
	background: linear-gradient(135deg, #2b6eff, #00d2ff);
	box-shadow: 0 8rpx 20rpx rgba(43, 110, 255, 0.3);
}

.bp-btn-ghost-text {
	font-size: 25rpx;
	color: #334155;
	font-weight: 600;
}

.bp-btn-primary-text {
	font-size: 25rpx;
	color: #fff;
	font-weight: 700;
}

.demo-toggle {
	display: flex;
	flex-direction: row;
	align-items: flex-start;
	gap: 12rpx;
	margin-top: 16rpx;
	padding: 14rpx 16rpx;
	border-radius: 16rpx;
	background: #f8fafc;
}

.demo-toggle-body { flex: 1; }

.demo-toggle-title {
	display: block;
	font-size: 24rpx;
	color: #0f172a;
	font-weight: 600;
}

.demo-toggle-desc {
	display: block;
	margin-top: 2rpx;
	font-size: 20rpx;
	color: #94a3b8;
	line-height: 1.5;
}

/* 方案 */
.plan {
	margin-top: 12rpx;
	padding: 14rpx 16rpx;
	border-radius: 16rpx;
	background: #f8fafc;
}

.plan-summary {
	display: block;
	font-size: 23rpx;
	color: #334155;
	margin-bottom: 8rpx;
	line-height: 1.5;
}

.plan-item {
	display: flex;
	flex-direction: row;
	align-items: flex-start;
	gap: 10rpx;
	padding: 6rpx 0;
}

.plan-dot {
	width: 12rpx;
	height: 12rpx;
	border-radius: 50%;
	background: #2b6eff;
	margin-top: 12rpx;
	flex-shrink: 0;
}

.plan-body { flex: 1; }

.plan-title {
	display: block;
	font-size: 24rpx;
	color: #0f172a;
	font-weight: 600;
}

.plan-detail {
	display: block;
	font-size: 21rpx;
	color: #64748b;
	line-height: 1.5;
}

/* 进度 */
.pub-bar {
	height: 14rpx;
	border-radius: 7rpx;
	background: #e2e8f0;
	overflow: hidden;
}

.pub-bar-fill {
	height: 100%;
	border-radius: 7rpx;
	background: linear-gradient(90deg, #2b6eff, #00d2ff);
	transition: width 0.5s ease;
}

.pub-percent {
	display: block;
	margin-top: 10rpx;
	font-size: 22rpx;
	color: #2b6eff;
	font-weight: 700;
}

.pub-task {
	display: flex;
	flex-direction: row;
	align-items: center;
	margin-top: 10rpx;
}

.pub-task-icon {
	margin-right: 10rpx;
}

.pub-task-text {
	flex: 1;
	font-size: 23rpx;
	color: #94a3b8;
}

.pub-task--done .pub-task-text {
	color: #334155;
}

.pub-task--running .pub-task-text {
	color: #2b6eff;
	font-weight: 600;
}

.pub-task-count {
	font-size: 20rpx;
	color: #94a3b8;
}

.pub-done {
	margin-top: 14rpx;
}

.pub-done-card {
	border-radius: 22rpx;
	background: linear-gradient(135deg, #ecfdf5, #d1fae5);
	padding: 22rpx;
}

.pub-done-title-row {
	display: flex;
	flex-direction: row;
	align-items: center;
	gap: 10rpx;
}

.pub-done-title {
	font-size: 28rpx;
	font-weight: 800;
	color: #065f46;
}

.pub-done-desc {
	display: block;
	margin-top: 8rpx;
	font-size: 22rpx;
	color: #047857;
	line-height: 1.5;
}

.pub-done-row {
	display: flex;
	flex-direction: row;
	gap: 12rpx;
	margin-top: 16rpx;
}

.pub-done-btn {
	flex: 1;
	height: 68rpx;
	border-radius: 34rpx;
	background: #059669;
	display: flex;
	align-items: center;
	justify-content: center;
}

.pub-done-btn--ghost {
	background: #fff;
}

.pub-done-btn-text {
	font-size: 24rpx;
	color: #fff;
	font-weight: 700;
}

.pub-done-btn-ghost-text {
	font-size: 24rpx;
	color: #065f46;
	font-weight: 600;
}

.chat-bottom {
	height: 20rpx;
}

/* 输入条 */
.composer {
	flex-shrink: 0;
	display: flex;
	flex-direction: row;
	align-items: center;
	padding: 16rpx 24rpx;
	padding-bottom: calc(16rpx + env(safe-area-inset-bottom));
	background: #fff;
	border-top: 1rpx solid #eef2f7;
}

.composer-input {
	flex: 1;
	height: 76rpx;
	border-radius: 38rpx;
	background: #f1f5f9;
	padding: 0 26rpx;
	font-size: 26rpx;
	color: #0f172a;
}

.composer-send {
	margin-left: 14rpx;
	padding: 0 30rpx;
	height: 76rpx;
	border-radius: 38rpx;
	background: #2b6eff;
	display: flex;
	align-items: center;
	justify-content: center;
}

.composer-send--disabled {
	opacity: 0.4;
}

.composer-send-text {
	font-size: 26rpx;
	color: #fff;
	font-weight: 700;
}

/* ---------- 自检标色：红 = 要改，橙 = 建议；都配图标和文字，不只靠颜色 ---------- */
.pc-strip {
	display: flex;
	flex-direction: row;
	align-items: center;
	gap: 10rpx;
	min-height: 72rpx;
	margin: 6rpx 28rpx 8rpx;
	padding: 8rpx 20rpx;
	box-sizing: border-box;
	border-radius: 16rpx;
	flex-shrink: 0;
}

.pc-strip--error { background: #fef2f2; border: 2rpx solid #fca5a5; }
.pc-strip--warning { background: #fffbeb; border: 2rpx solid #fcd34d; }

.pc-strip-text {
	flex: 1;
	min-width: 0;
	font-size: 24rpx;
	font-weight: 700;
	color: #92400e;
}

.pc-strip--error .pc-strip-text { color: #b91c1c; }
.pc-strip-go { font-size: 23rpx; color: #2b6eff; flex-shrink: 0; }

.pc-wait {
	display: flex;
	flex-direction: row;
	align-items: flex-start;
	gap: 10rpx;
	margin-top: 10rpx;
	padding: 16rpx 18rpx;
	border-radius: 16rpx;
	background: #f1f5f9;
}

.pc-wait-text { flex: 1; font-size: 23rpx; color: #475569; line-height: 1.5; }

.pc-rel { position: relative; }

/* 滚动落点比内容高一点，跳过去时上面留出空，看得到是哪一栏 */
.pc-anchor {
	position: absolute;
	left: 0;
	top: -24rpx;
	width: 2rpx;
	height: 2rpx;
	pointer-events: none;
}

.pc-field .pc-anchor { top: -200rpx; }

.bp-col {
	margin: 0 -12rpx;
	padding: 0 12rpx;
	border-left: 6rpx solid transparent;
	border-radius: 10rpx;
}

.bp-col--error { background: #fef2f2; border-left-color: #dc2626; }
.bp-col--warning { background: #fffbeb; border-left-color: #d97706; }
.bp-col--focus { box-shadow: 0 0 0 3rpx #2b6eff; }
.bp-item-name { word-break: break-word; overflow-wrap: anywhere; }
.pc-chev { margin-left: 8rpx; flex-shrink: 0; }

.pc-pills {
	display: flex;
	flex-direction: row;
	flex-wrap: wrap;
	gap: 8rpx;
	margin-top: 6rpx;
}

.pc-pill {
	display: flex;
	flex-direction: row;
	align-items: center;
	gap: 4rpx;
	padding: 2rpx 12rpx;
	border-radius: 999rpx;
	background: #fde68a;
}

.pc-pill--error { background: #fecaca; }
.pc-pill-text { font-size: 21rpx; font-weight: 700; color: #78350f; }
.pc-pill--error .pc-pill-text { color: #991b1b; }

/* 分组自己没问题、下面的栏目有：只描边，和栏目自己的区分开 */
.pc-pill--child { background: transparent; border: 2rpx solid #d97706; }
.pc-pill--child.pc-pill--error { border-color: #dc2626; }

.pc-panel { padding: 4rpx 0 16rpx; }

.pc-tabs {
	display: flex;
	flex-direction: row;
	flex-wrap: wrap;
	gap: 10rpx;
	margin-bottom: 12rpx;
}

.pc-tab {
	display: flex;
	flex-direction: row;
	align-items: center;
	gap: 6rpx;
	min-height: 64rpx;
	padding: 0 20rpx;
	border-radius: 14rpx;
	border: 2rpx solid #e2e8f0;
	background: #fff;
}

.pc-tab-text { font-size: 23rpx; color: #475569; }
.pc-tab--error { border-color: #fca5a5; }
.pc-tab--error .pc-tab-text { color: #b91c1c; }
.pc-tab--warning { border-color: #fcd34d; }
.pc-tab--warning .pc-tab-text { color: #92400e; }
.pc-tab--on { border-color: #2b6eff; background: #eff6ff; }
.pc-tab--on .pc-tab-text { font-weight: 700; }

.pc-issue,
.pc-focus-note {
	margin-bottom: 10rpx;
	padding: 14rpx 16rpx;
	border-radius: 12rpx;
	background: #fff;
	border: 2rpx solid #fcd34d;
}

.pc-issue--error,
.pc-focus-note--error { border-color: #fca5a5; }

.pc-issue-text,
.pc-issue-hint,
.pc-issue-how,
.pc-focus-msg,
.pc-focus-how,
.pc-line {
	display: block;
	line-height: 1.5;
	word-break: break-word;
	overflow-wrap: anywhere;
}

.pc-issue-text,
.pc-focus-msg { font-size: 24rpx; color: #0f172a; }
.pc-issue-tag { font-weight: 700; color: #92400e; }
.pc-issue--error .pc-issue-tag,
.pc-field--error .pc-issue-tag { color: #b91c1c; }
.pc-issue-hint { font-size: 22rpx; color: #64748b; }
.pc-issue-how,
.pc-focus-how { margin-top: 4rpx; font-size: 22rpx; font-weight: 600; color: #1d4ed8; }
.pc-line { margin-bottom: 8rpx; font-size: 23rpx; color: #475569; }

.pc-field {
	margin-bottom: 8rpx;
	padding: 12rpx 14rpx;
	border-radius: 12rpx;
	border: 2rpx solid #eef2f7;
	background: #fff;
}

.pc-field--error { border-color: #f87171; background: #fef2f2; }
.pc-field--warning { border-color: #fbbf24; background: #fffbeb; }
.pc-issue--on,
.pc-field--focus,
.pc-focus-note { animation: pc-flash 0.7s ease-in-out 3; }
.pc-issue--on,
.pc-field--focus { box-shadow: 0 0 0 4rpx #2b6eff; }

@keyframes pc-flash {
	50% { box-shadow: 0 0 0 10rpx rgba(43, 110, 255, 0.35); }
}

.pc-field-row { display: flex; flex-direction: row; align-items: center; gap: 8rpx; }
.pc-field-name { flex: 1; min-width: 0; font-size: 25rpx; color: #0f172a; word-break: break-word; overflow-wrap: anywhere; }
.pc-field-type { font-size: 21rpx; color: #64748b; flex-shrink: 0; }
.pc-field-issue { margin-top: 6rpx; }

.build--large .ask-title { font-size: 44rpx; }
.build--large .ask-desc { font-size: 28rpx; }
.build--large .ask-input { font-size: 32rpx; }
.build--large .msg-text { font-size: 31rpx; }
.build--large .opt-text { font-size: 28rpx; }
.build--large .status-text { font-size: 27rpx; }
.build--large .think-text { font-size: 27rpx; }
.build--large .sect-title { font-size: 28rpx; }
.build--large .bp-item-name { font-size: 29rpx; }
.build--large .bp-item-desc { font-size: 24rpx; }
.build--large .composer-input { font-size: 30rpx; }
.build--large .pc-strip-text,
.build--large .pc-pill-text { font-size: 27rpx; }
.build--large .pc-issue-text,
.build--large .pc-field-name { font-size: 29rpx; }
</style>
