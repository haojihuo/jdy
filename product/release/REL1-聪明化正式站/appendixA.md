
#### 聪明化（116）

| 文件 | 新/改 | 经手的部署批次 | 本次怎么发 |
|---|---|---|---|
| app/Billing/GenerationEstimate.php | 改 | N111 F4 | 开发服现版 |
| app/Billing/QuotaService.php | 改 | N111 | 开发服现版 |
| app/Domain/Actions/ActionOutcome.php | 改 | F2 | 开发服现版 |
| app/Domain/Actions/Data/Conditions.php | 改 | F2 | 开发服现版 |
| app/Domain/Actions/Data/RelatedRecords.php | 改 | F2 | 开发服现版 |
| app/Domain/CapabilityFit/CapabilityCatalog.php | 改 | AI1 | 开发服现版 |
| app/Domain/Expert/AnswerLimits.php | 新 | MERGE F2 | 开发服现版 |
| app/Domain/Expert/ExpertTeam.php | 改 | AI1 | 开发服现版 |
| app/Domain/Expert/OutlinePhase.php | 改 | N111 MERGE FIX18 | 开发服现版 |
| app/Domain/Expert/PlainReply.php | 新 | AI2 AI3 N111 F2 F4 | 开发服现版 |
| app/Domain/Expert/PlatformFacts.php | 新 | AI2 AI3 | 开发服现版 |
| app/Domain/Expert/UserWish.php | 改 | N111 FIX18 | 开发服现版 |
| app/Domain/Generation/Artifacts/Dashboard/DashboardDesignPrompt.php | 新 | MERGE | 开发服现版 |
| app/Domain/Generation/Artifacts/Dashboard/DashboardDesigner.php | 新 | MERGE | 开发服现版 |
| app/Domain/Generation/Artifacts/Dashboard/DashboardLayout.php | 新 | MERGE | 开发服现版 |
| app/Domain/Generation/Artifacts/Dashboard/DashboardThemes.php | 新 | MERGE | 开发服现版 |
| app/Domain/Generation/Artifacts/Dashboard/WidgetSpec.php | 新 | MERGE F2 | 开发服现版 |
| app/Domain/Generation/Artifacts/DataFlowBuilder.php | 改 | AI3 MERGE | 开发服现版 |
| app/Domain/Generation/Artifacts/DataFlowCatalog.php | 改 | AI3 MERGE | 开发服现版 |
| app/Domain/Generation/Artifacts/GenericDataFlows.php | 改 | N111 MERGE | 开发服现版 |
| app/Domain/Generation/Artifacts/PageBuilder.php | 改 | N111 MERGE | 开发服现版 |
| app/Domain/Generation/Artifacts/PlatformFormula.php | 新 | MERGE F5 | 开发服现版 |
| app/Domain/Generation/Artifacts/PrintLayout.php | 新 | MERGE | 开发服现版 |
| app/Domain/Generation/Artifacts/PrintTemplateBuilder.php | 改 | MERGE | 开发服现版 |
| app/Domain/Generation/Artifacts/RankingDataFlows.php | 新 | AI3 | 开发服现版 |
| app/Domain/Generation/Artifacts/ReportDraft.php | 新 | MERGE | 开发服现版 |
| app/Domain/Generation/Artifacts/ReportInference.php | 新 | MERGE | 开发服现版 |
| app/Domain/Generation/Artifacts/ReportSpec.php | 新 | MERGE F2 | 开发服现版 |
| app/Domain/Generation/Chat/DataQuestion.php | 新 | MERGE | 开发服现版 |
| app/Domain/Generation/Chat/Intent.php | 改 | AI1 | 开发服现版 |
| app/Domain/Generation/Chat/IntentRouter.php | 改 | AI1 AI2 AI3 D5 MERGE F2 | 开发服现版 |
| app/Domain/Generation/Chat/NothingDoable.php | 新 | AI3 | 开发服现版 |
| app/Domain/Generation/Chat/OutlineEdit.php | 新 | F4 F5 | 开发服现版 |
| app/Domain/Generation/Contract/ChoiceLiterals.php | 新 | MERGE | 开发服现版 |
| app/Domain/Generation/Contract/ColumnTreeNormalizer.php | 改 | F4 F5 | 开发服现版 |
| app/Domain/Generation/Contract/CountWhere.php | 新 | F4 | 开发服现版 |
| app/Domain/Generation/Contract/FieldNormalizer.php | 改 | MERGE F4 | 开发服现版 |
| app/Domain/Generation/Contract/FormulaNormalizer.php | 改 | MERGE | 开发服现版 |
| app/Domain/Generation/DemoData/DemoDataPlan.php | 改 | MERGE | 开发服现版 |
| app/Domain/Generation/DemoData/DemoDataRowValidator.php | 改 | F2 | 开发服现版 |
| app/Domain/Generation/DemoData/DemoDataService.php | 改 | MERGE | 开发服现版 |
| app/Domain/Generation/DemoData/DemoDataShaper.php | 新 | MERGE | 开发服现版 |
| app/Domain/Generation/DocRules/DocRuleCheck.php | 新 | MERGE | 开发服现版 |
| app/Domain/Generation/DocRules/DocRuleFields.php | 新 | MERGE F2 | 开发服现版 |
| app/Domain/Generation/DocRules/DocRuleInference.php | 新 | MERGE | 开发服现版 |
| app/Domain/Generation/DocRules/DocRuleMapper.php | 新 | MERGE | 开发服现版 |
| app/Domain/Generation/DocRules/DocRulePayload.php | 新 | MERGE | 开发服现版 |
| app/Domain/Generation/DocRules/DocRuleSaid.php | 新 | MERGE | 开发服现版 |
| app/Domain/Generation/DocRules/DocRuleSkip.php | 新 | F5c | 开发服现版 |
| app/Domain/Generation/DocRules/DocRuleStage.php | 新 | MERGE FIX18 | 开发服现版 |
| app/Domain/Generation/DocRules/DocRuleWish.php | 新 | MERGE FIX18 F5 F5c | 开发服现版 |
| app/Domain/Generation/DocRules/DocRules.php | 新 | MERGE FIX18 F2 F5c | 开发服现版 |
| app/Domain/Generation/Modify/BlueprintPatcher.php | 改 | AI1 AI2 AI3 D5 N111 MERGE F2 | 开发服现版 |
| app/Domain/Generation/Modify/ChangeDiff.php | 新 | AI2 D5 MERGE FIX18 F2 | 开发服现版 |
| app/Domain/Generation/Modify/ChangeGuard.php | 新 | AI3 D5 | 开发服现版 |
| app/Domain/Generation/Modify/FakeCapability.php | 新 | AI1 | 开发服现版 |
| app/Domain/Generation/Modify/FieldLocator.php | 新 | AI3 | 开发服现版 |
| app/Domain/Generation/Modify/LastChange.php | 新 | AI2 D5 | 开发服现版 |
| app/Domain/Generation/Modify/ModifyHonesty.php | 新 | MERGE F5 F5c | 开发服现版 |
| app/Domain/Generation/Modify/ModifyOps.php | 改 | AI1 AI2 MERGE | 开发服现版 |
| app/Domain/Generation/Modify/ModifyScope.php | 改 | AI3 MERGE | 开发服现版 |
| app/Domain/Generation/Modify/NoApprovalWish.php | 新 | F2 | 开发服现版 |
| app/Domain/Generation/Modify/OnlyThese.php | 新 | FIX18 | 开发服现版 |
| app/Domain/Generation/Modify/Ops/ApprovalOps.php | 新 | MERGE | 开发服现版 |
| app/Domain/Generation/Modify/Ops/DashboardDescriber.php | 新 | MERGE FIX18 | 开发服现版 |
| app/Domain/Generation/Modify/Ops/DashboardDiff.php | 新 | MERGE FIX18 | 开发服现版 |
| app/Domain/Generation/Modify/Ops/DashboardOps.php | 新 | MERGE F2 | 开发服现版 |
| app/Domain/Generation/Modify/Ops/DocRuleDiff.php | 新 | MERGE FIX18 F2 | 开发服现版 |
| app/Domain/Generation/Modify/Ops/DocRuleOps.php | 新 | MERGE F2 F5 F5c | 开发服现版 |
| app/Domain/Generation/Modify/Ops/FieldSense.php | 新 | MERGE | 开发服现版 |
| app/Domain/Generation/Modify/Ops/FormOps.php | 新 | MERGE F2 | 开发服现版 |
| app/Domain/Generation/Modify/Ops/PrintOps.php | 新 | MERGE | 开发服现版 |
| app/Domain/Generation/Modify/Ops/ReportCoverage.php | 新 | MERGE | 开发服现版 |
| app/Domain/Generation/Modify/Ops/ReportIntent.php | 新 | MERGE | 开发服现版 |
| app/Domain/Generation/Modify/Ops/ReportOps.php | 新 | MERGE F2 | 开发服现版 |
| app/Domain/Generation/Modify/RequirementLocks.php | 新 | AI1 | 开发服现版 |
| app/Domain/Generation/Modify/StepFields.php | 新 | D5 | 开发服现版 |
| app/Domain/Generation/Plan/DashboardPlanDiff.php | 新 | MERGE FIX18 F2 | 开发服现版 |
| app/Domain/Generation/Precheck/Rules/FieldRules.php | 改 | AI1 | 开发服现版 |
| app/Domain/Generation/Precheck/Rules/RelationRules.php | 改 | F4 | 开发服现版 |
| app/Domain/Generation/Prompt/ClarifyPrompt.php | 改 | AI1 N111 MERGE | 开发服现版 |
| app/Domain/Generation/Prompt/ClarifyReviewPrompt.php | 改 | AI1 | 开发服现版 |
| app/Domain/Generation/Prompt/DemoDataPrompt.php | 改 | MERGE | 开发服现版 |
| app/Domain/Generation/Prompt/ExpertClarifyPrompt.php | 改 | AI1 | 开发服现版 |
| app/Domain/Generation/Prompt/ExpertModuleOutlinePrompt.php | 改 | N111 | 开发服现版 |
| app/Domain/Generation/Prompt/FieldsPrompt.php | 改 | MERGE F4 F5 | 开发服现版 |
| app/Domain/Generation/Prompt/IntentPrompt.php | 改 | AI1 AI3 | 开发服现版 |
| app/Domain/Generation/Prompt/ModifyPrompt.php | 改 | AI1 AI3 D5 MERGE FIX18 F5 | 开发服现版 |
| app/Domain/Generation/Prompt/OutlinePrompt.php | 改 | N111 | 开发服现版 |
| app/Domain/Generation/Prompt/PlatformPrimer.php | 改 | AI1 | 开发服现版 |
| app/Domain/Generation/Stages/ArtifactsService.php | 改 | N111 MERGE FIX18 | 开发服现版 |
| app/Domain/Generation/Stages/ClarifyService.php | 改 | AI1 AI3 N111 MERGE | 开发服现版 |
| app/Domain/Generation/Stages/OutlineService.php | 改 | AI3 N111 MERGE FIX18 F2 F4 F5 | 开发服现版 |
| app/Domain/Generation/Stages/RelationsService.php | 改 | N111 F4 | 开发服现版 |
| app/Domain/Generation/Turn/ClarifyReply.php | 新 | AI3 FIX18 | 开发服现版 |
| app/Domain/Generation/Turn/ReasoningRelay.php | 改 | F3 F4 F5 F5b F5c | 开发服现版 |
| app/Domain/Generation/Turn/TurnNarrator.php | 改 | AI2 D5 N111 F3 F5 | 开发服现版 |
| app/Domain/Requirements/FieldsStageRequirements.php | 改 | N111 | 开发服现版 |
| app/Domain/Requirements/RequirementEnforcer.php | 改 | AI1 | 开发服现版 |
| app/Domain/Research/QueryPrivacy.php | 改 | F2 | 开发服现版 |
| app/Domain/Rules/RulePrompt.php | 改 | F2 | 开发服现版 |
| app/Http/Controllers/OutlineController.php | 改 | N111 | 开发服现版 |
| app/Http/Controllers/TurnController.php | 改 | AI1 | 开发服现版 |
| app/Infrastructure/Llm/ModelGateway.php | 改 | F2 | 开发服现版 |
| app/Jobs/RunOutlineJob.php | 改 | N111 F2 | 开发服现版 |
| app/Publish/BlueprintImporter.php | 改 | MERGE F4 | 开发服现版 |
| app/Publish/DemoData/DemoDataSeeder.php | 改 | MERGE | 开发服现版 |
| app/Publish/DocgenClient.php | 新 | MERGE | 开发服现版 |
| app/Publish/ImportProgress.php | 改 | MERGE | 开发服现版 |
| app/Publish/PageSchemaBuilder.php | 改 | MERGE | 开发服现版 |
| app/Publish/Sync/DocRuleSync.php | 新 | MERGE | 开发服现版 |
| app/Support/Text.php | 新 | F2 | 开发服现版 |
| app/Tools/Binding/ToolAutoBinder.php | 改 | AI3 | 开发服现版 |
| config/ai_generation.php | 改 | N111 F4 | 开发服现版 |
| config/atomic.php | 改 | MERGE | 开发服现版 |
| resources/experts/safety_production.json | 改 | N111 | 开发服现版 |

#### 新专家（6）

| 文件 | 新/改 | 经手的部署批次 | 本次怎么发 |
|---|---|---|---|
| database/seeders/AiExpertSeeder.php | 改 | MERGE | 开发服现版 |
| resources/experts/mfg_quality.json | 新 | MERGE F4 F5 | 开发服现版 |
| resources/experts/project_management.json | 新 | MERGE | 开发服现版 |
| resources/experts/tools/mfg_quality_aql_plan_rows.csv | 新 | MERGE | 开发服现版 |
| resources/experts/tools/mfg_quality_gen.py | 新 | MERGE F4 F5 | 开发服现版 |
| resources/experts/tools/project_management_gen.py | 新 | MERGE | 开发服现版 |

#### AI 鼠标搭建（52）

| 文件 | 新/改 | 经手的部署批次 | 本次怎么发 |
|---|---|---|---|
| app/Console/Commands/CubePruneCommand.php | 新 | aimouse-bak aimouse-bak2 aimouse-bak3 | 开发服现版 |
| app/Domain/Actions/Data/DemoGate.php | 改 | aimouse-bak aimouse-bak2 aimouse-bak3 | 开发服现版 |
| app/Domain/CubeBuild/ActionCatalog.php | 新 | aimouse-bak aimouse-bak2 aimouse-bak3 | 开发服现版 |
| app/Domain/CubeBuild/BatchStore.php | 新 | aimouse-bak aimouse-bak2 aimouse-bak3 | 开发服现版 |
| app/Domain/CubeBuild/BatchValidator.php | 新 | aimouse-bak aimouse-bak2 aimouse-bak3 | 开发服现版 |
| app/Domain/CubeBuild/BoundSession.php | 新 | aimouse-bak aimouse-bak2 aimouse-bak3 | 开发服现版 |
| app/Domain/CubeBuild/Contracts/CubePlanner.php | 新 | aimouse-bak aimouse-bak2 aimouse-bak3 | 开发服现版 |
| app/Domain/CubeBuild/Contracts/PlanChunk.php | 新 | aimouse-bak aimouse-bak2 aimouse-bak3 | 开发服现版 |
| app/Domain/CubeBuild/Contracts/ReplanResult.php | 新 | aimouse-bak aimouse-bak2 aimouse-bak3 | 开发服现版 |
| app/Domain/CubeBuild/CubeError.php | 新 | aimouse-bak aimouse-bak2 aimouse-bak3 | 开发服现版 |
| app/Domain/CubeBuild/CubeEvents.php | 新 | aimouse-bak aimouse-bak2 aimouse-bak3 | 开发服现版 |
| app/Domain/CubeBuild/Http/CubeTicketController.php | 新 | aimouse-bak aimouse-bak2 aimouse-bak3 | 开发服现版 |
| app/Domain/CubeBuild/LeaseService.php | 新 | aimouse-bak aimouse-bak2 aimouse-bak3 | 开发服现版 |
| app/Domain/CubeBuild/Models/CubeBatch.php | 新 | aimouse-bak aimouse-bak2 aimouse-bak3 | 开发服现版 |
| app/Domain/CubeBuild/Models/CubeBinding.php | 新 | aimouse-bak aimouse-bak2 aimouse-bak3 | 开发服现版 |
| app/Domain/CubeBuild/Models/CubeEvent.php | 新 | aimouse-bak aimouse-bak2 aimouse-bak3 | 开发服现版 |
| app/Domain/CubeBuild/Models/CubeObject.php | 新 | aimouse-bak aimouse-bak2 aimouse-bak3 | 开发服现版 |
| app/Domain/CubeBuild/Models/CubeRun.php | 新 | aimouse-bak aimouse-bak2 aimouse-bak3 | 开发服现版 |
| app/Domain/CubeBuild/Models/CubeStep.php | 新 | aimouse-bak aimouse-bak2 aimouse-bak3 | 开发服现版 |
| app/Domain/CubeBuild/Models/CubeSystem.php | 新 | aimouse-bak aimouse-bak2 aimouse-bak3 | 开发服现版 |
| app/Domain/CubeBuild/Models/CubeTicket.php | 新 | aimouse-bak aimouse-bak2 aimouse-bak3 | 开发服现版 |
| app/Domain/CubeBuild/Plan/ApprovalSteps.php | 新 | aimouse-bak aimouse-bak2 aimouse-bak3 | 开发服现版 |
| app/Domain/CubeBuild/Plan/BlueprintCubePlanner.php | 新 | aimouse-bak aimouse-bak2 aimouse-bak3 | 开发服现版 |
| app/Domain/CubeBuild/Plan/Canvas.php | 新 | aimouse-bak aimouse-bak2 aimouse-bak3 | 开发服现版 |
| app/Domain/CubeBuild/Plan/CanvasMerge.php | 新 | aimouse-bak aimouse-bak2 aimouse-bak3 | 开发服现版 |
| app/Domain/CubeBuild/Plan/Drawing.php | 新 | aimouse-bak aimouse-bak2 aimouse-bak3 | 开发服现版 |
| app/Domain/CubeBuild/Plan/Estimator.php | 新 | aimouse-bak aimouse-bak2 aimouse-bak3 | 开发服现版 |
| app/Domain/CubeBuild/Plan/FieldSupport.php | 新 | aimouse-bak aimouse-bak2 aimouse-bak3 | 开发服现版 |
| app/Domain/CubeBuild/Plan/FormState.php | 新 | aimouse-bak aimouse-bak2 aimouse-bak3 | 开发服现版 |
| app/Domain/CubeBuild/Plan/FormSteps.php | 新 | aimouse-bak aimouse-bak2 aimouse-bak3 | 开发服现版 |
| app/Domain/CubeBuild/Plan/History.php | 新 | aimouse-bak aimouse-bak2 aimouse-bak3 | 开发服现版 |
| app/Domain/CubeBuild/Plan/Notes.php | 新 | aimouse-bak aimouse-bak2 aimouse-bak3 | 开发服现版 |
| app/Domain/CubeBuild/Plan/RuleBasis.php | 新 | aimouse-bak aimouse-bak2 aimouse-bak3 | 开发服现版 |
| app/Domain/CubeBuild/Plan/Text.php | 新 | aimouse-bak aimouse-bak2 aimouse-bak3 | 开发服现版 |
| app/Domain/CubeBuild/Reality.php | 新 | aimouse-bak aimouse-bak2 aimouse-bak3 | 开发服现版 |
| app/Domain/CubeBuild/RunService.php | 新 | aimouse-bak aimouse-bak2 aimouse-bak3 | 开发服现版 |
| app/Domain/CubeBuild/Summary.php | 新 | aimouse-bak aimouse-bak2 aimouse-bak3 | 开发服现版 |
| app/Domain/CubeBuild/SystemReader.php | 新 | aimouse-bak aimouse-bak2 aimouse-bak3 | 开发服现版 |
| app/Domain/CubeBuild/TicketService.php | 新 | aimouse-bak aimouse-bak2 aimouse-bak3 | 开发服现版 |
| app/Domain/Generation/GenerationFailedException.php | 改 | aimouse-bak aimouse-bak2 aimouse-bak3 | 开发服现版 |
| app/Http/Controllers/DemoDataController.php | 改 | aimouse-bak aimouse-bak2 aimouse-bak3 | 开发服现版 |
| app/Infrastructure/DeepSeek/DeepSeekClient.php | 改 | aimouse-bak aimouse-bak2 aimouse-bak3 | 开发服现版 |
| app/Infrastructure/DeepSeek/DeepSeekException.php | 改 | aimouse-bak aimouse-bak2 aimouse-bak3 | 开发服现版 |
| app/Infrastructure/Llm/DispatchGate.php | 新 | aimouse-bak aimouse-bak2 aimouse-bak3 | 开发服现版 |
| app/Providers/AppServiceProvider.php | 改 | aimouse-bak aimouse-bak2 aimouse-bak3 | 开发服现版 |
| config/cube_build.php | 新 | aimouse-bak aimouse-bak2 aimouse-bak3 | 开发服现版 |
| database/migrations/2026_12_28_100001_create_ai_cube_tables.php | 新 | aimouse-bak aimouse-bak2 aimouse-bak3 | 开发服现版 |
| routes/ai_rules.php | 改 | aimouse-bak2 aimouse-bak3 | 开发服现版 |
| routes/cube_build.php | 新 | aimouse-bak aimouse-bak2 aimouse-bak3 | 开发服现版 |
| routes/studio_actions.php | 改 | aimouse-bak2 aimouse-bak3 | 开发服现版 |
| routes/studio_chat.php | 改 | aimouse-bak2 aimouse-bak3 | 开发服现版 |
| routes/studio_experts.php | 改 | aimouse-bak2 aimouse-bak3 | 开发服现版 |

#### 计划模式（23）

| 文件 | 新/改 | 经手的部署批次 | 本次怎么发 |
|---|---|---|---|
| app/Domain/Generation/Blueprint/BlueprintRepository.php | 改 | PLAN | 开发服现版 |
| app/Domain/Generation/Import/ImportRunService.php | 改 | PLAN | 开发服现版 |
| app/Domain/Generation/ImportRunStatus.php | 改 | PLAN | 开发服现版 |
| app/Domain/Generation/Plan/DataImpact.php | 新 | PLAN PLANSEC | 开发服现版 |
| app/Domain/Generation/Plan/EditMode.php | 新 | PLAN | 开发服现版 |
| app/Domain/Generation/Plan/PlainFieldType.php | 新 | PLAN | 开发服现版 |
| app/Domain/Generation/Plan/PlanInvalids.php | 新 | PLAN | 开发服现版 |
| app/Domain/Generation/Plan/PlannedFields.php | 新 | PLANTRIAL | 开发服现版 |
| app/Domain/Generation/Plan/ResolveSentences.php | 新 | PLAN | 开发服现版 |
| app/Domain/Generation/StudioCaps.php | 改 | PLAN | 开发服现版 |
| app/Models/AiGenMessage.php | 改 | PLAN | 开发服现版 |
| app/Models/AiGenPlan.php | 新 | PLAN | 开发服现版 |
| app/Models/AiGenSyncStep.php | 新 | PLAN | 开发服现版 |
| app/Publish/Sync/SyncIncompleteException.php | 新 | PLAN | 开发服现版 |
| app/Publish/Sync/SyncJournal.php | 新 | PLAN | 开发服现版 |
| app/Publish/Sync/SyncPlatform.php | 新 | PLAN | 开发服现版 |
| app/Publish/SyncOutcome.php | 改 | PLAN | 开发服现版 |
| bootstrap/app.php | 改 | PLANSEC | 开发服现版 |
| config/ai_models.php | 改 | PLAN | 开发服现版 |
| database/migrations/2026_12_30_100001_add_edit_mode_to_ai_gen_tables.php | 新 | PLAN | 开发服现版 |
| database/migrations/2026_12_30_100002_create_ai_gen_plans_table.php | 新 | PLAN | 开发服现版 |
| database/migrations/2026_12_30_100003_create_ai_gen_sync_steps_table.php | 新 | PLAN | 开发服现版 |
| routes/studio_plan.php | 新 | PLAN | 开发服现版 |

#### R1 权限（5）

| 文件 | 新/改 | 经手的部署批次 | 本次怎么发 |
|---|---|---|---|
| app/Acl/CompanyProbe.php | 改 | R1 | 不发（保留正式站现版） |
| app/Domain/Guide/Http/GuideGate.php | 改 | R1 | 不发（保留正式站现版） |
| app/Domain/Memory/Http/MemoriesController.php | 改 | R1d | 不发（保留正式站现版） |
| app/Http/Controllers/AclController.php | 改 | R1 | 不发（保留正式站现版） |
| app/Http/Support/SessionOwner.php | 新 | R1b | 不发（保留正式站现版） |

#### PT 点数（6）

| 文件 | 新/改 | 经手的部署批次 | 本次怎么发 |
|---|---|---|---|
| app/Billing/PointsClient.php | 新 | PT1 | 开发服现版 |
| app/Billing/PointsGate.php | 新 | PT1 PT2 PT3 | 开发服现版 |
| app/Jobs/RunToolBatchJob.php | 改 | PT2 | 不发（保留正式站现版） |
| app/Jobs/RunToolWorkflowJob.php | 改 | PT2 | 不发（保留正式站现版） |
| app/Tools/Runtime/HazardStep.php | 改 | PT2 | 不发（保留正式站现版） |
| config/points.php | 新 | PT1 PT3 | 开发服现版 |

#### R3 上下文（14）

| 文件 | 新/改 | 经手的部署批次 | 本次怎么发 |
|---|---|---|---|
| app/Domain/Context/Conversation/ConversationContext.php | 新 | R3 R3b | 不发（保留正式站现版） |
| app/Domain/Context/Conversation/ConversationMemory.php | 新 | R3 | 不发（保留正式站现版） |
| app/Domain/Context/Conversation/ConversationSource.php | 新 | R3 R3b | 不发（保留正式站现版） |
| app/Domain/Context/Conversation/ConversationUnit.php | 新 | R3 | 不发（保留正式站现版） |
| app/Domain/Context/Http/ConversationController.php | 新 | R3 R3b | 不发（保留正式站现版） |
| app/Domain/Guide/GuideAgent.php | 改 | R3b | 不发（保留正式站现版） |
| app/Domain/Guide/GuideRetriever.php | 改 | R3b | 不发（保留正式站现版） |
| app/Domain/Guide/GuideService.php | 改 | R3 | 不发（保留正式站现版） |
| app/Domain/Guide/Http/GuideChatController.php | 改 | R3b | 不发（保留正式站现版） |
| app/Domain/Guide/Http/GuideConversationController.php | 新 | R3 R3b | 不发（保留正式站现版） |
| app/Insight/InsightService.php | 改 | R3 R3b | 不发（保留正式站现版） |
| config/guide.php | 改 | R3b | 不发（保留正式站现版） |
| database/migrations/2026_12_31_200001_create_ai_conversation_memories_table.php | 新 | R3 | dev（可选，空表） |
| routes/guide.php | 改 | R3 | 不发（保留正式站现版） |

#### R4 流转（11）

| 文件 | 新/改 | 经手的部署批次 | 本次怎么发 |
|---|---|---|---|
| resources/guide/kb/account.json | 改 | - | 不发（保留正式站现版） |
| resources/guide/kb/approval.json | 改 | - | 不发（保留正式站现版） |
| resources/guide/kb/data.json | 改 | - | 不发（保留正式站现版） |
| resources/guide/kb/form.json | 改 | - | 不发（保留正式站现版） |
| resources/guide/kb/integration.json | 改 | - | 不发（保留正式站现版） |
| resources/guide/kb/market.json | 改 | - | 不发（保留正式站现版） |
| resources/guide/kb/partner.json | 改 | - | 不发（保留正式站现版） |
| resources/guide/kb/platform.json | 改 | - | 不发（保留正式站现版） |
| resources/guide/kb/print.json | 改 | - | 不发（保留正式站现版） |
| resources/guide/kb/scenario.json | 改 | - | 不发（保留正式站现版） |
| resources/guide/kb/tools.json | 改 | - | 不发（保留正式站现版） |

#### XA 附件按消息（4）

| 文件 | 新/改 | 经手的部署批次 | 本次怎么发 |
|---|---|---|---|
| app/Domain/Attachments/AttachmentScope.php | 新 | XA | 开发服现版 |
| app/Domain/Context/SessionContext.php | 改 | XA | 开发服现版 |
| app/Domain/Requirements/AttachmentTables.php | 改 | XA | 开发服现版 |
| database/migrations/2026_12_29_100001_add_attach_scope_to_sessions.php | 新 | XA | 开发服现版 |

#### 测试/杂项（5）

| 文件 | 新/改 | 经手的部署批次 | 本次怎么发 |
|---|---|---|---|
| .phpunit.result.cache | 新 | - | 不发（保留正式站现版） |
| resources/guide/kb/._. | 新 | - | 不发（保留正式站现版） |
| tests/Feature/AiAccessControlTest.php | 改 | - | 不发（保留正式站现版） |
| tests/Feature/PointsGateTest.php | 新 | - | 不发（保留正式站现版） |
| tests/Feature/R1AiAppPermTest.php | 新 | - | 不发（保留正式站现版） |

#### AI 鼠标搭建+计划模式（3）

| 文件 | 新/改 | 经手的部署批次 | 本次怎么发 |
|---|---|---|---|
| app/Http/Controllers/ImportController.php | 改 | aimouse-bak aimouse-bak2 aimouse-bak3 PLAN | 开发服现版 |
| app/Http/Controllers/PublishController.php | 改 | aimouse-bak aimouse-bak2 aimouse-bak3 PLAN | 开发服现版 |
| routes/api.php | 改 | aimouse-bak aimouse-bak2 aimouse-bak3 PLAN | 开发服现版 |

#### AI 鼠标搭建+计划模式+R3 上下文+R1 权限（1）

| 文件 | 新/改 | 经手的部署批次 | 本次怎么发 |
|---|---|---|---|
| app/Http/Controllers/SessionController.php | 改 | aimouse-bak2 aimouse-bak3 PLANSEC R3b R1b | 用 R3b 之前的版本：/root/jdy2-preR3b-20261217-111157/ai-service.tar（不含 R3b、R1b） |

#### AI 鼠标搭建+计划模式+聪明化（1）

| 文件 | 新/改 | 经手的部署批次 | 本次怎么发 |
|---|---|---|---|
| app/Domain/Generation/SessionService.php | 改 | aimouse-bak aimouse-bak2 aimouse-bak3 PLAN N111 | 开发服现版 |

#### AI 鼠标搭建+计划模式+聪明化+R3 上下文+PT 点数（1）

| 文件 | 新/改 | 经手的部署批次 | 本次怎么发 |
|---|---|---|---|
| app/Http/Middleware/PlanGate.php | 改 | aimouse-bak aimouse-bak2 aimouse-bak3 PLAN N111 R3 PT1 | 开发服现版 |

#### AI 鼠标搭建+R1 权限（8）

| 文件 | 新/改 | 经手的部署批次 | 本次怎么发 |
|---|---|---|---|
| app/Acl/AclService.php | 改 | aimouse-bak2 aimouse-bak3 R1 | 用 R1 之前的版本：/root/jdy2-preR1-20261217-103942/files/ai-service/… |
| app/Domain/CubeBuild/CubeAccess.php | 新 | aimouse-bak aimouse-bak2 aimouse-bak3 R1 | 用 R1 之前的版本：/root/jdy2-preR1-20261217-103942/files/ai-service/… |
| app/Domain/CubeBuild/CubeAudit.php | 新 | aimouse-bak2 aimouse-bak3 R1d | 用 R1d 之前的版本：/root/jdy2-preR1d-20261217-123924/files/… |
| app/Domain/CubeBuild/Http/BoundSessionGuard.php | 新 | aimouse-bak2 aimouse-bak3 R1b | 用 R1b 之前的版本：/root/jdy2-preR1b-20261217-120525/files/… |
| app/Domain/CubeBuild/Http/CubeBuildController.php | 新 | aimouse-bak aimouse-bak2 aimouse-bak3 R1 R1b R1d | 用 R1 之前的版本：/root/jdy2-preR1-20261217-103942/files/ai-service/… |
| app/Http/Controllers/QuotaController.php | 改 | aimouse-bak2 aimouse-bak3 R1b R1d | 用 R1b 之前的版本：/root/jdy2-preR1b-20261217-120525/files/… |
| app/Http/Controllers/SystemsController.php | 改 | aimouse-bak aimouse-bak2 aimouse-bak3 R1b | 用 R1b 之前的版本：/root/jdy2-preR1b-20261217-120525/files/… |
| app/Http/Middleware/AiAccessControl.php | 改 | aimouse-bak2 aimouse-bak3 R1 R1b | 用 R1 之前的版本：/root/jdy2-preR1-20261217-103942/files/ai-service/… |

#### AI 鼠标搭建+R3 上下文（1）

| 文件 | 新/改 | 经手的部署批次 | 本次怎么发 |
|---|---|---|---|
| routes/ai_context.php | 改 | aimouse-bak2 aimouse-bak3 R3 | 用 R3 之前的版本：/root/jdy2-preR3-20261217-104012/ai-service/… |

#### AI 鼠标搭建+聪明化（3）

| 文件 | 新/改 | 经手的部署批次 | 本次怎么发 |
|---|---|---|---|
| app/Domain/Generation/GenerationRunner.php | 改 | aimouse-bak aimouse-bak2 aimouse-bak3 AI3 | 开发服现版 |
| app/Domain/Generation/Stages/FieldsService.php | 改 | aimouse-bak aimouse-bak2 aimouse-bak3 MERGE F4 | 开发服现版 |
| app/Jobs/RunClarifyJob.php | 改 | aimouse-bak aimouse-bak2 aimouse-bak3 AI3 F5 | 开发服现版 |

#### AI 鼠标搭建+聪明化+计划模式（1）

| 文件 | 新/改 | 经手的部署批次 | 本次怎么发 |
|---|---|---|---|
| app/Jobs/RunChatJob.php | 改 | aimouse-bak aimouse-bak2 aimouse-bak3 AI2 AI3 PLAN PLANSEC F3 F4 F5 F5b | 开发服现版 |

#### 计划模式+聪明化（16）

| 文件 | 新/改 | 经手的部署批次 | 本次怎么发 |
|---|---|---|---|
| app/Domain/Generation/Modify/ExecutionReport.php | 新 | PLAN PLANTRIAL MERGE FIX18 F4 | 开发服现版 |
| app/Domain/Generation/Plan/PlanDiff.php | 新 | PLAN PLANTRIAL N111 MERGE | 开发服现版 |
| app/Domain/Generation/Plan/PlanGuard.php | 新 | PLAN PLANTRIAL N111 | 开发服现版 |
| app/Domain/Generation/Plan/PlanPreview.php | 新 | PLAN PLANTRIAL N111 MERGE | 开发服现版 |
| app/Domain/Generation/Plan/PlanReconciler.php | 新 | PLAN PLANTRIAL N111 | 开发服现版 |
| app/Domain/Generation/Plan/PlanService.php | 新 | PLAN PLANSEC PLANTRIAL N111 MERGE | 开发服现版 |
| app/Domain/Generation/Plan/PlatformRefs.php | 新 | PLAN MERGE | 开发服现版 |
| app/Domain/Generation/Plan/ReferenceIndex.php | 新 | PLAN N111 MERGE | 开发服现版 |
| app/Http/Controllers/ChatController.php | 改 | PLAN N111 F5 | 开发服现版 |
| app/Http/Controllers/PlanController.php | 新 | PLAN PLANSEC N111 | 开发服现版 |
| app/Jobs/ImportBlueprintJob.php | 改 | PLAN MERGE | 开发服现版 |
| app/Publish/BlueprintSyncer.php | 改 | PLAN MERGE | 开发服现版 |
| app/Publish/Sync/SyncExecutor.php | 新 | PLAN MERGE | 开发服现版 |
| app/Publish/Sync/SyncPrecheck.php | 新 | PLAN MERGE | 开发服现版 |
| app/Publish/Sync/SyncRollback.php | 新 | PLAN MERGE | 开发服现版 |
| app/Publish/Sync/SyncSteps.php | 新 | PLAN MERGE | 开发服现版 |

#### R4 流转+聪明化（1）

| 文件 | 新/改 | 经手的部署批次 | 本次怎么发 |
|---|---|---|---|
| resources/guide/kb/ai.json | 改 | MERGE | 不发（保留正式站现版） |

#### 聪明化+计划模式（8）

| 文件 | 新/改 | 经手的部署批次 | 本次怎么发 |
|---|---|---|---|
| app/Domain/Generation/Chat/CapabilityAnswer.php | 新 | AI3 PLANTRIAL MERGE F4 | 开发服现版 |
| app/Domain/Generation/Chat/ProposalService.php | 改 | AI1 AI3 PLAN D5 PLANTRIAL N111 MERGE FIX18 F2 | 开发服现版 |
| app/Domain/Generation/Modify/CapabilityGaps.php | 新 | AI2 AI3 PLANTRIAL MERGE FIX18 | 开发服现版 |
| app/Domain/Generation/Prompt/ProposalPrompt.php | 改 | AI1 AI3 PLAN D5 MERGE F5 | 开发服现版 |
| app/Domain/Generation/Turn/TurnStream.php | 改 | AI1 PLAN F4 F5 F5b | 开发服现版 |
| app/Domain/Requirements/RequirementParser.php | 改 | AI1 PLAN D5 | 开发服现版 |
| app/Domain/Requirements/ScopeLimits.php | 新 | AI3 D5 PLANTRIAL N111 | 开发服现版 |
| app/Http/Presenters/GenerationPresenter.php | 改 | AI1 PLAN N111 MERGE | 开发服现版 |

#### 聪明化+PT 点数（1）

| 文件 | 新/改 | 经手的部署批次 | 本次怎么发 |
|---|---|---|---|
| app/Jobs/RunPipelineJob.php | 改 | AI1 N111 PT1 | 开发服现版 |

#### 聪明化+R3 上下文（1）

| 文件 | 新/改 | 经手的部署批次 | 本次怎么发 |
|---|---|---|---|
| app/Domain/Generation/Modify/ModifyService.php | 改 | AI1 AI2 AI3 D5 N111 R3 MERGE F2 F4 F5 | 开发服现版，但 historyText() 方法体换回 R3 之前（见 §2.3） |

#### XA 附件按消息+计划模式（1）

| 文件 | 新/改 | 经手的部署批次 | 本次怎么发 |
|---|---|---|---|
| app/Models/AiGenSession.php | 改 | XA PLAN | 开发服现版 |

#### XA 附件按消息+聪明化（1）

| 文件 | 新/改 | 经手的部署批次 | 本次怎么发 |
|---|---|---|---|
| app/Domain/Requirements/RequirementService.php | 改 | XA D5 | 开发服现版 |

#### XA 附件按消息+聪明化+计划模式（2）

| 文件 | 新/改 | 经手的部署批次 | 本次怎么发 |
|---|---|---|---|
| app/Domain/Generation/Chat/ChatService.php | 改 | XA AI1 AI2 AI3 PLAN D5 MERGE F3 F4 F5 | 开发服现版 |
| app/Domain/Generation/Turn/StudioSender.php | 改 | XA AI1 AI3 PLAN | 开发服现版 |
