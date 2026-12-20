/**
 * 原型假数据（程序生成，勿改）。业务页只从这里取数，不发任何 HTTP 请求。
 *   import { rows, pageOf, options, label, users, depts, type Row } from '@/proto/data';
 *   const fetch = (q: Record<string, unknown>) => pageOf(rows('hazard'), q);   // 给 <HsTable :fetch>
 */
import type { Page } from '@/hs';

export type Row = Record<string, any> & { id: number };
export interface FieldOption { value: string; label: string; type?: string }
export interface Field { key: string; label: string; type: string; options?: FieldOption[] }
export interface Entity { key: string; name: string; fields: Field[]; rows: Row[] }

export const entities: Record<string, Entity> = {
    "hazard": {
        "key": "hazard",
        "name": "隐患单",
        "fields": [
            {
                "key": "no",
                "label": "单号",
                "type": "string"
            },
            {
                "key": "title",
                "label": "隐患描述",
                "type": "text"
            },
            {
                "key": "area",
                "label": "区域部位",
                "type": "string"
            },
            {
                "key": "source",
                "label": "来源",
                "type": "enum",
                "options": [
                    {
                        "value": "self_report",
                        "label": "员工上报",
                        "type": "info"
                    },
                    {
                        "value": "inspect",
                        "label": "日常巡检",
                        "type": "primary"
                    },
                    {
                        "value": "special",
                        "label": "专项检查",
                        "type": "warning"
                    }
                ]
            },
            {
                "key": "category",
                "label": "分类",
                "type": "enum",
                "options": [
                    {
                        "value": "person",
                        "label": "人-行为",
                        "type": "info"
                    },
                    {
                        "value": "machine",
                        "label": "机-设备",
                        "type": "primary"
                    },
                    {
                        "value": "env",
                        "label": "环-环境",
                        "type": "success"
                    },
                    {
                        "value": "mgmt",
                        "label": "管-管理",
                        "type": "warning"
                    }
                ]
            },
            {
                "key": "level",
                "label": "隐患等级",
                "type": "enum",
                "options": [
                    {
                        "value": "general",
                        "label": "一般隐患",
                        "type": "warning"
                    },
                    {
                        "value": "major",
                        "label": "重大隐患",
                        "type": "danger"
                    }
                ]
            },
            {
                "key": "risk_level",
                "label": "风险等级",
                "type": "enum",
                "options": [
                    {
                        "value": "major_risk",
                        "label": "重大风险",
                        "type": "danger"
                    },
                    {
                        "value": "larger_risk",
                        "label": "较大风险",
                        "type": "warning"
                    },
                    {
                        "value": "general_risk",
                        "label": "一般风险",
                        "type": "info"
                    },
                    {
                        "value": "low_risk",
                        "label": "低风险",
                        "type": "primary"
                    }
                ]
            },
            {
                "key": "status",
                "label": "状态",
                "type": "enum",
                "options": [
                    {
                        "value": "pending",
                        "label": "待受理",
                        "type": "info"
                    },
                    {
                        "value": "rectifying",
                        "label": "整改中",
                        "type": "primary"
                    },
                    {
                        "value": "reviewing",
                        "label": "待复查",
                        "type": "warning"
                    },
                    {
                        "value": "closed",
                        "label": "已闭环",
                        "type": "success"
                    },
                    {
                        "value": "voided",
                        "label": "已作废",
                        "type": "danger"
                    }
                ]
            },
            {
                "key": "reporter",
                "label": "上报人",
                "type": "user"
            },
            {
                "key": "resp_dept",
                "label": "责任部门",
                "type": "dept"
            },
            {
                "key": "resp_user",
                "label": "整改责任人",
                "type": "user"
            },
            {
                "key": "deadline",
                "label": "整改期限",
                "type": "date"
            },
            {
                "key": "overdue",
                "label": "是否逾期",
                "type": "bool"
            },
            {
                "key": "photos",
                "label": "现场照片",
                "type": "attachment"
            },
            {
                "key": "risk_point",
                "label": "关联风险点",
                "type": "string"
            }
        ],
        "rows": [
            {
                "no": "YH-2026-0001",
                "title": "一号厂房配电室两具灭火器压力表指针处于红色区域",
                "area": "一号厂房·配电室",
                "source": "inspect",
                "category": "machine",
                "level": "general",
                "risk_level": "general_risk",
                "status": "closed",
                "reporter": "陈晓芳",
                "resp_dept": "设备工程部",
                "resp_user": "赵磊",
                "deadline": "2026-01-15",
                "overdue": false,
                "photos": "IMG_20260108_093412.jpg",
                "risk_point": "配电室电气火灾",
                "id": 1
            },
            {
                "no": "YH-2026-0002",
                "title": "二号车间行吊限位开关失灵，未及时报修",
                "area": "二号车间·行车轨道",
                "source": "self_report",
                "category": "machine",
                "level": "general",
                "risk_level": "major_risk",
                "status": "reviewing",
                "reporter": "刘志强",
                "resp_dept": "设备工程部",
                "resp_user": "赵磊",
                "deadline": "2026-02-20",
                "overdue": false,
                "photos": "IMG_20260210_142201.jpg",
                "risk_point": "起重作业物体打击",
                "id": 2
            },
            {
                "no": "YH-2026-0003",
                "title": "危化品仓库通风机停运超过48小时未处理",
                "area": "危化品仓库",
                "source": "special",
                "category": "env",
                "level": "major",
                "risk_level": "major_risk",
                "status": "rectifying",
                "reporter": "张伟",
                "resp_dept": "生产运行部",
                "resp_user": "刘志强",
                "deadline": "2026-03-10",
                "overdue": false,
                "photos": "IMG_20260225_110833.jpg",
                "risk_point": "危化品泄漏中毒",
                "id": 3
            },
            {
                "no": "YH-2026-0004",
                "title": "焊工未佩戴防护面罩进行动火作业",
                "area": "一号厂房·焊接工位",
                "source": "inspect",
                "category": "person",
                "level": "general",
                "risk_level": "general_risk",
                "status": "closed",
                "reporter": "孙艳",
                "resp_dept": "生产运行部",
                "resp_user": "刘志强",
                "deadline": "2026-01-25",
                "overdue": false,
                "photos": "IMG_20260118_154009.jpg",
                "risk_point": "动火作业灼烫",
                "id": 4
            },
            {
                "no": "YH-2026-0005",
                "title": "锅炉房燃气报警仪超过检定有效期",
                "area": "动力车间·锅炉房",
                "source": "special",
                "category": "machine",
                "level": "major",
                "risk_level": "major_risk",
                "status": "reviewing",
                "reporter": "张伟",
                "resp_dept": "动力车间",
                "resp_user": "吴海涛",
                "deadline": "2026-03-05",
                "overdue": false,
                "photos": "IMG_20260218_093027.jpg",
                "risk_point": "燃气泄漏爆炸",
                "id": 5
            },
            {
                "no": "YH-2026-0006",
                "title": "三号装置区消防通道被临时料架占用",
                "area": "三号装置区·消防通道",
                "source": "self_report",
                "category": "mgmt",
                "level": "general",
                "risk_level": "larger_risk",
                "status": "pending",
                "reporter": "郑丽",
                "resp_dept": "生产运行部",
                "resp_user": "刘志强",
                "deadline": "2026-03-20",
                "overdue": false,
                "photos": "IMG_20260308_103245.jpg",
                "risk_point": "火灾应急疏散",
                "id": 6
            },
            {
                "no": "YH-2026-0007",
                "title": "电气车间检修平台护栏立柱锈蚀松动",
                "area": "电气车间·检修平台",
                "source": "inspect",
                "category": "machine",
                "level": "general",
                "risk_level": "larger_risk",
                "status": "rectifying",
                "reporter": "孙艳",
                "resp_dept": "电气车间",
                "resp_user": "周明",
                "deadline": "2026-03-15",
                "overdue": false,
                "photos": "IMG_20260301_140511.jpg",
                "risk_point": "高处坠落",
                "id": 7
            },
            {
                "no": "YH-2026-0008",
                "title": "空压站储气罐安全阀校验标签缺失",
                "area": "动力车间·空压站",
                "source": "inspect",
                "category": "machine",
                "level": "general",
                "risk_level": "low_risk",
                "status": "closed",
                "reporter": "张伟",
                "resp_dept": "动力车间",
                "resp_user": "吴海涛",
                "deadline": "2026-02-05",
                "overdue": false,
                "photos": "IMG_20260128_163358.jpg",
                "risk_point": "压力容器爆炸",
                "id": 8
            },
            {
                "no": "YH-2026-0009",
                "title": "检修作业票填写不规范，安全措施栏空白",
                "area": "检维修中心",
                "source": "special",
                "category": "mgmt",
                "level": "general",
                "risk_level": "general_risk",
                "status": "voided",
                "reporter": "郑丽",
                "resp_dept": "检维修中心",
                "resp_user": "郑丽",
                "deadline": "2026-02-28",
                "overdue": false,
                "photos": "IMG_20260222_110044.jpg",
                "risk_point": "检维修作业管理",
                "id": 9
            },
            {
                "no": "YH-2026-0010",
                "title": "罐区围堰排水阀常开，存在物料外泄风险",
                "area": "罐区·围堰",
                "source": "inspect",
                "category": "env",
                "level": "major",
                "risk_level": "major_risk",
                "status": "rectifying",
                "reporter": "张伟",
                "resp_dept": "生产运行部",
                "resp_user": "刘志强",
                "deadline": "2026-02-25",
                "overdue": true,
                "photos": "IMG_20260212_094517.jpg",
                "risk_point": "危化品泄漏中毒",
                "id": 10
            },
            {
                "no": "YH-2026-0011",
                "title": "车间配电柜前堆放纸箱杂物",
                "area": "二号车间·配电柜",
                "source": "self_report",
                "category": "mgmt",
                "level": "general",
                "risk_level": "larger_risk",
                "status": "closed",
                "reporter": "陈晓芳",
                "resp_dept": "生产运行部",
                "resp_user": "刘志强",
                "deadline": "2026-01-30",
                "overdue": false,
                "photos": "IMG_20260122_153012.jpg",
                "risk_point": "电气火灾",
                "id": 11
            },
            {
                "no": "YH-2026-0012",
                "title": "受限空间作业未执行先通风后检测要求",
                "area": "污水站·调节池",
                "source": "special",
                "category": "person",
                "level": "major",
                "risk_level": "major_risk",
                "status": "reviewing",
                "reporter": "孙艳",
                "resp_dept": "检维修中心",
                "resp_user": "郑丽",
                "deadline": "2026-03-08",
                "overdue": false,
                "photos": "IMG_20260226_101150.jpg",
                "risk_point": "受限空间中毒窒息",
                "id": 12
            },
            {
                "no": "YH-2026-0013",
                "title": "一号厂房东侧安全出口指示灯损坏",
                "area": "一号厂房·东安全出口",
                "source": "inspect",
                "category": "env",
                "level": "general",
                "risk_level": "low_risk",
                "status": "rectifying",
                "reporter": "陈晓芳",
                "resp_dept": "设备工程部",
                "resp_user": "赵磊",
                "deadline": "2026-03-18",
                "overdue": false,
                "photos": "IMG_20260305_165540.jpg",
                "risk_point": "疏散设施失效",
                "id": 13
            },
            {
                "no": "YH-2026-0014",
                "title": "叉车超速行驶且未鸣笛示意",
                "area": "厂区主干道",
                "source": "self_report",
                "category": "person",
                "level": "general",
                "risk_level": "larger_risk",
                "status": "closed",
                "reporter": "刘志强",
                "resp_dept": "生产运行部",
                "resp_user": "刘志强",
                "deadline": "2026-02-10",
                "overdue": false,
                "photos": "IMG_20260202_134822.jpg",
                "risk_point": "厂内车辆伤害",
                "id": 14
            },
            {
                "no": "YH-2026-0015",
                "title": "雷电预警后未按预案暂停罐区装卸作业",
                "area": "罐区·装卸栈台",
                "source": "inspect",
                "category": "mgmt",
                "level": "major",
                "risk_level": "major_risk",
                "status": "pending",
                "reporter": "张伟",
                "resp_dept": "生产运行部",
                "resp_user": "刘志强",
                "deadline": "2026-03-22",
                "overdue": false,
                "photos": "IMG_20260309_082633.jpg",
                "risk_point": "装卸静电火灾爆炸",
                "id": 15
            },
            {
                "no": "YH-2026-0016",
                "title": "车间地面油污未清理，多名员工滑倒风险高",
                "area": "检维修中心·机加工区",
                "source": "inspect",
                "category": "env",
                "level": "general",
                "risk_level": "general_risk",
                "status": "pending",
                "reporter": "孙艳",
                "resp_dept": "检维修中心",
                "resp_user": "郑丽",
                "deadline": "2026-03-25",
                "overdue": false,
                "photos": "IMG_20260310_143251.jpg",
                "risk_point": "滑倒摔伤",
                "id": 16
            }
        ]
    },
    "risk_point": {
        "key": "risk_point",
        "name": "风险点清单",
        "fields": [
            {
                "key": "name",
                "label": "风险点名称",
                "type": "string"
            },
            {
                "key": "area",
                "label": "所属区域",
                "type": "string"
            },
            {
                "key": "activity",
                "label": "作业活动",
                "type": "string"
            },
            {
                "key": "risk_desc",
                "label": "风险描述",
                "type": "text"
            },
            {
                "key": "consequence",
                "label": "可能导致的事故后果",
                "type": "text"
            },
            {
                "key": "basis",
                "label": "判定依据",
                "type": "text"
            },
            {
                "key": "risk_level",
                "label": "风险等级",
                "type": "enum",
                "options": [
                    {
                        "value": "major_risk",
                        "label": "重大风险（红）",
                        "type": "danger"
                    },
                    {
                        "value": "larger_risk",
                        "label": "较大风险（橙）",
                        "type": "warning"
                    },
                    {
                        "value": "general_risk",
                        "label": "一般风险（黄）",
                        "type": "info"
                    },
                    {
                        "value": "low_risk",
                        "label": "低风险（蓝）",
                        "type": "primary"
                    }
                ]
            },
            {
                "key": "control_measure",
                "label": "管控措施建议",
                "type": "text"
            }
        ],
        "rows": [
            {
                "name": "配电室电气火灾",
                "area": "一号厂房·配电室",
                "activity": "配电巡检",
                "risk_desc": "线路老化、配电柜内积尘可能导致短路起火",
                "consequence": "火灾、停电停产",
                "basis": "消防设施器材配置不符合标准即判定为一般隐患；线路烧蚀为重大隐患",
                "risk_level": "general_risk",
                "control_measure": "每季度红外测温，年度预防性试验，配置自动灭火装置",
                "id": 1
            },
            {
                "name": "起重作业物体打击",
                "area": "二号车间·行车轨道",
                "activity": "吊装作业",
                "risk_desc": "限位失效、吊索具缺陷或违章指挥导致吊物坠落",
                "consequence": "物体打击、人员伤亡",
                "basis": "安全装置失效属于重大隐患判定情形",
                "risk_level": "major_risk",
                "control_measure": "班前检查限位与吊索具，持证上岗，划定吊装警戒区",
                "id": 2
            },
            {
                "name": "危化品泄漏中毒",
                "area": "危化品仓库",
                "activity": "危化品储存与装卸",
                "risk_desc": "包装破损、通风失效导致物料挥发积聚",
                "consequence": "中毒窒息、环境污染",
                "basis": "重大危险源管理失控判定为重大隐患",
                "risk_level": "major_risk",
                "control_measure": "强制通风联动报警，双人收发，配备正压呼吸器",
                "id": 3
            },
            {
                "name": "动火作业灼烫",
                "area": "一号厂房·焊接工位",
                "activity": "动火作业",
                "risk_desc": "未佩戴防护用品、周边可燃物未清理",
                "consequence": "灼烫、火灾",
                "basis": "动火作业未落实隔离措施判定为一般隐患",
                "risk_level": "general_risk",
                "control_measure": "办理动火票，清理10米内可燃物，配备监火人",
                "id": 4
            },
            {
                "name": "燃气泄漏爆炸",
                "area": "动力车间·锅炉房",
                "activity": "锅炉运行",
                "risk_desc": "燃气报警仪失效或阀门泄漏引发爆炸",
                "consequence": "爆炸、群死群伤",
                "basis": "可燃气体报警装置失效判定为重大隐患",
                "risk_level": "major_risk",
                "control_measure": "报警仪按期检定，点火前吹扫程序，双阀切断",
                "id": 5
            },
            {
                "name": "火灾应急疏散",
                "area": "三号装置区·消防通道",
                "activity": "日常生产",
                "risk_desc": "消防通道占用、疏散指示损坏影响逃生",
                "consequence": "疏散受阻、伤亡扩大",
                "basis": "占用堵塞消防通道判定为较大风险情形",
                "risk_level": "larger_risk",
                "control_measure": "每日巡查通道，严禁堆料，疏散指示灯月检",
                "id": 6
            },
            {
                "name": "高处坠落",
                "area": "电气车间·检修平台",
                "activity": "平台检修",
                "risk_desc": "护栏失效、未系安全带导致高处坠落",
                "consequence": "高处坠落、重伤",
                "basis": "防护设施缺失判定为较大风险情形",
                "risk_level": "larger_risk",
                "control_measure": "护栏年度除锈刷漆，作业前检查，2米以上系挂安全带",
                "id": 7
            },
            {
                "name": "受限空间中毒窒息",
                "area": "污水站·调节池",
                "activity": "受限空间作业",
                "risk_desc": "未检测先进入、通风不足导致有毒气体积聚",
                "consequence": "中毒窒息、死亡",
                "basis": "未执行先通风后检测判定为重大隐患",
                "risk_level": "major_risk",
                "control_measure": "先通风后检测再作业，全程监护，应急救援装备就位",
                "id": 8
            },
            {
                "name": "装卸静电火灾爆炸",
                "area": "罐区·装卸栈台",
                "activity": "危化品装卸",
                "risk_desc": "静电接地失效、装卸流速超限引发静电放电",
                "consequence": "火灾爆炸、重大财产损失",
                "basis": "静电接地设施失效判定为重大隐患",
                "risk_level": "major_risk",
                "control_measure": "装卸前静电接地检测，控制流速，雷雨天气禁止装卸",
                "id": 9
            },
            {
                "name": "厂内车辆伤害",
                "area": "厂区主干道",
                "activity": "叉车运输",
                "risk_desc": "叉车超速、抢行、视线盲区碰撞行人",
                "consequence": "车辆伤害、人员伤亡",
                "basis": "厂内机动车超速行驶判定为较大风险情形",
                "risk_level": "larger_risk",
                "control_measure": "限速5公里，划定人行通道，叉车班前点检",
                "id": 10
            },
            {
                "name": "疏散设施失效",
                "area": "一号厂房·东安全出口",
                "activity": "日常巡查",
                "risk_desc": "应急照明与疏散指示损坏，火灾时影响逃生",
                "consequence": "疏散受阻",
                "basis": "疏散指示标志损坏判定为一般隐患",
                "risk_level": "low_risk",
                "control_measure": "每月测试应急照明，损坏48小时内更换",
                "id": 11
            },
            {
                "name": "压力容器爆炸",
                "area": "动力车间·空压站",
                "activity": "空压机运行",
                "risk_desc": "安全阀失效、超压运行导致储气罐爆炸",
                "consequence": "爆炸、设备损毁",
                "basis": "安全附件标签缺失暂未构成重大隐患，列为低风险跟踪",
                "risk_level": "low_risk",
                "control_measure": "安全阀年度校验，压力表半年检定，运行巡检记录",
                "id": 12
            }
        ]
    },
    "workticket": {
        "key": "workticket",
        "name": "作业票",
        "fields": [
            {
                "key": "no",
                "label": "票号",
                "type": "string"
            },
            {
                "key": "type",
                "label": "作业类型",
                "type": "enum",
                "options": [
                    {
                        "value": "hot_work",
                        "label": "动火作业",
                        "type": "danger"
                    },
                    {
                        "value": "work_height",
                        "label": "高处作业",
                        "type": "warning"
                    },
                    {
                        "value": "confined_space",
                        "label": "受限空间",
                        "type": "danger"
                    }
                ]
            },
            {
                "key": "applicant",
                "label": "申请人",
                "type": "user"
            },
            {
                "key": "dept",
                "label": "申请部门",
                "type": "dept"
            },
            {
                "key": "location",
                "label": "作业地点",
                "type": "string"
            },
            {
                "key": "plan_start",
                "label": "计划开始",
                "type": "datetime"
            },
            {
                "key": "plan_end",
                "label": "计划结束",
                "type": "datetime"
            },
            {
                "key": "status",
                "label": "状态",
                "type": "enum",
                "options": [
                    {
                        "value": "draft",
                        "label": "待提交",
                        "type": "info"
                    },
                    {
                        "value": "approving",
                        "label": "待审批",
                        "type": "warning"
                    },
                    {
                        "value": "approved",
                        "label": "已批准",
                        "type": "success"
                    },
                    {
                        "value": "working",
                        "label": "作业中",
                        "type": "primary"
                    },
                    {
                        "value": "finished",
                        "label": "已完工",
                        "type": "info"
                    },
                    {
                        "value": "rejected",
                        "label": "已驳回",
                        "type": "danger"
                    }
                ]
            },
            {
                "key": "approver",
                "label": "审批人",
                "type": "user"
            },
            {
                "key": "measures",
                "label": "安全措施",
                "type": "text"
            },
            {
                "key": "attachments",
                "label": "附件",
                "type": "attachment"
            }
        ],
        "rows": [
            {
                "no": "DHZ-2026-001",
                "type": "hot_work",
                "applicant": "刘志强",
                "dept": "生产运行部",
                "location": "一号厂房·管廊焊接点",
                "plan_start": "2026-01-12 09:00",
                "plan_end": "2026-01-12 17:00",
                "status": "finished",
                "approver": "张伟",
                "measures": "清除周边可燃物，配备灭火器2具，专人监护",
                "attachments": "动火方案.pdf",
                "id": 1
            },
            {
                "no": "GCZ-2026-002",
                "type": "work_height",
                "applicant": "赵磊",
                "dept": "设备工程部",
                "location": "二号车间·行车梁检修",
                "plan_start": "2026-01-20 08:30",
                "plan_end": "2026-01-21 17:00",
                "status": "finished",
                "approver": "张伟",
                "measures": "系挂五点式安全带，下方设警戒区",
                "attachments": "高处作业方案.pdf",
                "id": 2
            },
            {
                "no": "SXK-2026-003",
                "type": "confined_space",
                "applicant": "郑丽",
                "dept": "检维修中心",
                "location": "污水站·调节池清淤",
                "plan_start": "2026-02-05 09:00",
                "plan_end": "2026-02-06 17:00",
                "status": "finished",
                "approver": "张伟",
                "measures": "先通风30分钟，检测氧含量与有毒气体合格后进入，池外专人监护",
                "attachments": "受限空间方案.pdf",
                "id": 3
            },
            {
                "no": "DHZ-2026-004",
                "type": "hot_work",
                "applicant": "周明",
                "dept": "电气车间",
                "location": "电气车间·母线排检修",
                "plan_start": "2026-02-18 14:00",
                "plan_end": "2026-02-18 18:00",
                "status": "rejected",
                "approver": "张伟",
                "measures": "未办理停电验电手续，退回补办",
                "attachments": "整改说明.pdf",
                "id": 4
            },
            {
                "no": "GCZ-2026-005",
                "type": "work_height",
                "applicant": "吴海涛",
                "dept": "动力车间",
                "location": "锅炉房·烟囱平台除锈",
                "plan_start": "2026-03-02 08:30",
                "plan_end": "2026-03-04 17:00",
                "status": "working",
                "approver": "张伟",
                "measures": "设置安全绳生命线，风力超5级停止作业",
                "attachments": "高处作业方案.pdf",
                "id": 5
            },
            {
                "no": "DHZ-2026-006",
                "type": "hot_work",
                "applicant": "刘志强",
                "dept": "生产运行部",
                "location": "罐区·管线补焊",
                "plan_start": "2026-03-12 09:00",
                "plan_end": "2026-03-12 16:00",
                "status": "approving",
                "approver": "张伟",
                "measures": "可燃气体检测合格，置换吹扫完毕，动火分析每2小时复测",
                "attachments": "动火分析单.pdf",
                "id": 6
            },
            {
                "no": "SXK-2026-007",
                "type": "confined_space",
                "applicant": "赵磊",
                "dept": "设备工程部",
                "location": "三号装置·反应釜内壁检查",
                "plan_start": "2026-03-16 08:30",
                "plan_end": "2026-03-17 17:00",
                "status": "approved",
                "approver": "张伟",
                "measures": "釜内清洗置换合格，佩戴正压式呼吸器备用，双监护人",
                "attachments": "受限空间方案.pdf",
                "id": 7
            },
            {
                "no": "GCZ-2026-008",
                "type": "work_height",
                "applicant": "郑丽",
                "dept": "检维修中心",
                "location": "一号厂房·屋顶照明检修",
                "plan_start": "2026-03-20 13:00",
                "plan_end": "2026-03-20 17:00",
                "status": "draft",
                "approver": "",
                "measures": "使用移动式升降平台，屋檐周边设置警戒线",
                "attachments": "",
                "id": 8
            },
            {
                "no": "DHZ-2026-009",
                "type": "hot_work",
                "applicant": "吴海涛",
                "dept": "动力车间",
                "location": "动力车间·蒸汽管线阀门更换",
                "plan_start": "2026-03-24 09:00",
                "plan_end": "2026-03-24 17:00",
                "status": "approving",
                "approver": "张伟",
                "measures": "管线泄压降温完毕，作业点周边10米可燃物清理",
                "attachments": "动火方案.pdf",
                "id": 9
            },
            {
                "no": "GCZ-2026-010",
                "type": "work_height",
                "applicant": "周明",
                "dept": "电气车间",
                "location": "厂区·路灯线路改造",
                "plan_start": "2026-03-26 08:30",
                "plan_end": "2026-03-27 17:00",
                "status": "approved",
                "approver": "张伟",
                "measures": "使用绝缘登高车，设专人指挥交通",
                "attachments": "施工方案.pdf",
                "id": 10
            },
            {
                "no": "SXK-2026-011",
                "type": "confined_space",
                "applicant": "刘志强",
                "dept": "生产运行部",
                "location": "罐区·储罐内部检验",
                "plan_start": "2026-04-02 09:00",
                "plan_end": "2026-04-03 17:00",
                "status": "draft",
                "approver": "",
                "measures": "清罐置换后气体检测三合格，罐外双人监护",
                "attachments": "",
                "id": 11
            },
            {
                "no": "DHZ-2026-012",
                "type": "hot_work",
                "applicant": "赵磊",
                "dept": "设备工程部",
                "location": "检维修中心·支架预制焊接",
                "plan_start": "2026-04-07 09:00",
                "plan_end": "2026-04-07 17:00",
                "status": "draft",
                "approver": "",
                "measures": "固定动火区作业，配备监火人及灭火器材",
                "attachments": "",
                "id": 12
            }
        ]
    },
    "delay_request": {
        "key": "delay_request",
        "name": "延期申请",
        "fields": [
            {
                "key": "no",
                "label": "申请编号",
                "type": "string"
            },
            {
                "key": "hazard_no",
                "label": "关联隐患",
                "type": "string"
            },
            {
                "key": "applicant",
                "label": "申请人",
                "type": "user"
            },
            {
                "key": "origin_deadline",
                "label": "原期限",
                "type": "date"
            },
            {
                "key": "new_deadline",
                "label": "申请期限",
                "type": "date"
            },
            {
                "key": "reason",
                "label": "延期理由",
                "type": "text"
            },
            {
                "key": "approver",
                "label": "审批人",
                "type": "user"
            },
            {
                "key": "status",
                "label": "结论",
                "type": "enum",
                "options": [
                    {
                        "value": "pending",
                        "label": "待审批",
                        "type": "warning"
                    },
                    {
                        "value": "approved",
                        "label": "通过",
                        "type": "success"
                    },
                    {
                        "value": "rejected",
                        "label": "驳回",
                        "type": "danger"
                    }
                ]
            }
        ],
        "rows": [
            {
                "no": "YQ-2026-001",
                "hazard_no": "YH-2026-0010",
                "applicant": "刘志强",
                "origin_deadline": "2026-02-25",
                "new_deadline": "2026-03-10",
                "reason": "更换阀门所需特殊管材到货延迟，已催办供应商",
                "approver": "张伟",
                "status": "approved",
                "id": 1
            },
            {
                "no": "YQ-2026-002",
                "hazard_no": "YH-2026-0005",
                "applicant": "吴海涛",
                "origin_deadline": "2026-03-05",
                "new_deadline": "2026-03-20",
                "reason": "报警仪返厂检定周期约15个工作日",
                "approver": "张伟",
                "status": "approved",
                "id": 2
            },
            {
                "no": "YQ-2026-003",
                "hazard_no": "YH-2026-0003",
                "applicant": "刘志强",
                "origin_deadline": "2026-03-10",
                "new_deadline": "2026-03-31",
                "reason": "通风机需整机更换，走采购流程",
                "approver": "王建国",
                "status": "pending",
                "id": 3
            },
            {
                "no": "YQ-2026-004",
                "hazard_no": "YH-2026-0007",
                "applicant": "周明",
                "origin_deadline": "2026-03-15",
                "new_deadline": "2026-03-25",
                "reason": "需停产配合检修平台焊接，申请窗口期",
                "approver": "张伟",
                "status": "pending",
                "id": 4
            },
            {
                "no": "YQ-2026-005",
                "hazard_no": "YH-2026-0001",
                "applicant": "赵磊",
                "origin_deadline": "2026-01-15",
                "new_deadline": "2026-02-28",
                "reason": "申请延期补充库存",
                "approver": "张伟",
                "status": "rejected",
                "id": 5
            },
            {
                "no": "YQ-2026-006",
                "hazard_no": "YH-2026-0013",
                "applicant": "赵磊",
                "origin_deadline": "2026-03-18",
                "new_deadline": "2026-03-28",
                "reason": "应急灯具品牌型号需报安全环保部确认后采购",
                "approver": "张伟",
                "status": "pending",
                "id": 6
            },
            {
                "no": "YQ-2026-007",
                "hazard_no": "YH-2026-0012",
                "applicant": "郑丽",
                "origin_deadline": "2026-03-08",
                "new_deadline": "2026-03-29",
                "reason": "外协气体检测机构最早3月底可进场复测",
                "approver": "王建国",
                "status": "pending",
                "id": 7
            },
            {
                "no": "YQ-2026-008",
                "hazard_no": "YH-2026-0006",
                "applicant": "刘志强",
                "origin_deadline": "2026-03-20",
                "new_deadline": "2026-04-05",
                "reason": "料架迁移需协调新库区交付，预计四月上旬完成",
                "approver": "张伟",
                "status": "pending",
                "id": 8
            },
            {
                "no": "YQ-2026-009",
                "hazard_no": "YH-2026-0002",
                "applicant": "赵磊",
                "origin_deadline": "2026-02-20",
                "new_deadline": "2026-03-01",
                "reason": "限位开关备件为进口件，到货周期长",
                "approver": "张伟",
                "status": "approved",
                "id": 9
            },
            {
                "no": "YQ-2026-010",
                "hazard_no": "YH-2026-0015",
                "applicant": "刘志强",
                "origin_deadline": "2026-03-22",
                "new_deadline": "2026-04-08",
                "reason": "装卸臂联锁装置需厂家远程调试排期",
                "approver": "张伟",
                "status": "pending",
                "id": 10
            },
            {
                "no": "YQ-2026-011",
                "hazard_no": "YH-2026-0014",
                "applicant": "刘志强",
                "origin_deadline": "2026-02-10",
                "new_deadline": "2026-02-18",
                "reason": "申请延期开展叉车安全再培训",
                "approver": "张伟",
                "status": "rejected",
                "id": 11
            },
            {
                "no": "YQ-2026-012",
                "hazard_no": "YH-2026-0016",
                "applicant": "郑丽",
                "origin_deadline": "2026-03-25",
                "new_deadline": "2026-04-10",
                "reason": "地面防滑改造需破除环氧层，养护期7天",
                "approver": "张伟",
                "status": "pending",
                "id": 12
            }
        ]
    },
    "audit_log": {
        "key": "audit_log",
        "name": "操作审计日志",
        "fields": [
            {
                "key": "no",
                "label": "日志编号",
                "type": "string"
            },
            {
                "key": "operator",
                "label": "操作人",
                "type": "user"
            },
            {
                "key": "time",
                "label": "操作时间",
                "type": "datetime"
            },
            {
                "key": "object",
                "label": "操作对象",
                "type": "string"
            },
            {
                "key": "action",
                "label": "动作",
                "type": "string"
            },
            {
                "key": "detail",
                "label": "说明",
                "type": "text"
            },
            {
                "key": "before",
                "label": "变更前",
                "type": "text"
            },
            {
                "key": "after",
                "label": "变更后",
                "type": "text"
            }
        ],
        "rows": [
            {
                "no": "LOG-2026-0001",
                "operator": "张伟",
                "time": "2026-01-08 10:20",
                "object": "YH-2026-0001",
                "action": "受理",
                "detail": "定级一般，指派设备工程部赵磊",
                "before": "待受理",
                "after": "整改中",
                "id": 1
            },
            {
                "no": "LOG-2026-0002",
                "operator": "赵磊",
                "time": "2026-01-14 15:40",
                "object": "YH-2026-0001",
                "action": "整改提交",
                "detail": "更换两具MFZ/ABC4灭火器，附整改后照片",
                "before": "整改中",
                "after": "待复查",
                "id": 2
            },
            {
                "no": "LOG-2026-0003",
                "operator": "孙艳",
                "time": "2026-01-15 09:10",
                "object": "YH-2026-0001",
                "action": "复查通过",
                "detail": "现场核验压力表指针位于绿区",
                "before": "待复查",
                "after": "已闭环",
                "id": 3
            },
            {
                "no": "LOG-2026-0004",
                "operator": "张伟",
                "time": "2026-02-12 11:30",
                "object": "YH-2026-0010",
                "action": "定级",
                "detail": "罐区围堰排水阀隐患定级为重大",
                "before": "待受理",
                "after": "整改中",
                "id": 4
            },
            {
                "no": "LOG-2026-0005",
                "operator": "王建国",
                "time": "2026-02-14 16:05",
                "object": "YH-2026-0010",
                "action": "方案审批",
                "detail": "重大隐患治理方案五到位审批通过，挂牌督办",
                "before": "整改中",
                "after": "整改中（督办）",
                "id": 5
            },
            {
                "no": "LOG-2026-0006",
                "operator": "刘志强",
                "time": "2026-02-20 10:45",
                "object": "YH-2026-0010",
                "action": "延期申请",
                "detail": "管材到货延迟，申请延期至3月10日",
                "before": "期限2026-02-25",
                "after": "期限2026-03-10",
                "id": 6
            },
            {
                "no": "LOG-2026-0007",
                "operator": "张伟",
                "time": "2026-02-22 09:15",
                "object": "YH-2026-0009",
                "action": "作废",
                "detail": "与YH-2026-0011重复上报，判定为重复隐患",
                "before": "待受理",
                "after": "已作废",
                "id": 7
            },
            {
                "no": "LOG-2026-0008",
                "operator": "郑丽",
                "time": "2026-02-28 14:20",
                "object": "YH-2026-0012",
                "action": "复查退回",
                "detail": "气体检测记录缺失，退回整改中",
                "before": "待复查",
                "after": "整改中",
                "id": 8
            },
            {
                "no": "LOG-2026-0009",
                "operator": "李静",
                "time": "2026-03-01 08:55",
                "object": "整改时限规则",
                "action": "修改",
                "detail": "重大隐患默认期限由7天调整为15天",
                "before": "7天",
                "after": "15天",
                "id": 9
            },
            {
                "no": "LOG-2026-0010",
                "operator": "系统",
                "time": "2026-03-01 09:00",
                "object": "YH-2026-0010",
                "action": "逾期升级",
                "detail": "原期限已超，升级推送部门负责人及分管领导",
                "before": "-",
                "after": "逾期5天",
                "id": 10
            },
            {
                "no": "LOG-2026-0011",
                "operator": "张伟",
                "time": "2026-03-12 09:30",
                "object": "DHZ-2026-006",
                "action": "审批",
                "detail": "动火作业票审批通过",
                "before": "待审批",
                "after": "已批准",
                "id": 11
            },
            {
                "no": "LOG-2026-0012",
                "operator": "孙艳",
                "time": "2026-03-11 10:10",
                "object": "YH-2026-0002",
                "action": "复查通过",
                "detail": "限位开关已更换并试车正常，销号闭环",
                "before": "待复查",
                "after": "已闭环",
                "id": 12
            }
        ]
    }
};
export const users = [
    {
        "user_id": 1,
        "display_name": "张伟",
        "level": "admin",
        "primary_dept_id": 1,
        "dept_ids": [
            1
        ]
    },
    {
        "user_id": 2,
        "display_name": "王建国",
        "level": "admin",
        "primary_dept_id": 4,
        "dept_ids": [
            4
        ]
    },
    {
        "user_id": 3,
        "display_name": "李静",
        "level": "super_admin",
        "primary_dept_id": 5,
        "dept_ids": [
            5
        ]
    },
    {
        "user_id": 4,
        "display_name": "刘志强",
        "level": "employee",
        "primary_dept_id": 2,
        "dept_ids": [
            2
        ]
    },
    {
        "user_id": 5,
        "display_name": "陈晓芳",
        "level": "employee",
        "primary_dept_id": 4,
        "dept_ids": [
            4
        ]
    },
    {
        "user_id": 6,
        "display_name": "赵磊",
        "level": "employee",
        "primary_dept_id": 3,
        "dept_ids": [
            3
        ]
    },
    {
        "user_id": 7,
        "display_name": "孙艳",
        "level": "employee",
        "primary_dept_id": 1,
        "dept_ids": [
            1
        ]
    },
    {
        "user_id": 8,
        "display_name": "郑丽",
        "level": "employee",
        "primary_dept_id": 8,
        "dept_ids": [
            8
        ]
    },
    {
        "user_id": 9,
        "display_name": "吴海涛",
        "level": "employee",
        "primary_dept_id": 6,
        "dept_ids": [
            6
        ]
    },
    {
        "user_id": 10,
        "display_name": "周明",
        "level": "employee",
        "primary_dept_id": 7,
        "dept_ids": [
            7
        ]
    }
];
export const depts = [
    {
        "id": 1,
        "name": "安全环保部"
    },
    {
        "id": 2,
        "name": "生产运行部"
    },
    {
        "id": 3,
        "name": "设备工程部"
    },
    {
        "id": 4,
        "name": "综合管理部"
    },
    {
        "id": 5,
        "name": "信息管理部"
    },
    {
        "id": 6,
        "name": "动力车间"
    },
    {
        "id": 7,
        "name": "电气车间"
    },
    {
        "id": 8,
        "name": "检维修中心"
    }
];

/** 某实体的全部假数据（拷贝一份，页面可随意增删改，刷新即复原） */
const live: Record<string, Row[]> = {};
export function rows(entity: string): Row[] {
  if (!live[entity]) live[entity] = (entities[entity]?.rows ?? []).map((r) => ({ ...r }));
  return live[entity];
}
export function fields(entity: string): Field[] {
  return entities[entity]?.fields ?? [];
}
/** 枚举字段的选项 */
export function options(entity: string, field: string): FieldOption[] {
  return fields(entity).find((f) => f.key === field)?.options ?? [];
}
/** 枚举值 → 中文 */
export function label(entity: string, field: string, value: unknown): string {
  return options(entity, field).find((o) => o.value === value)?.label ?? String(value ?? '');
}
/** 枚举值 → el-tag type */
export function tagType(entity: string, field: string, value: unknown): '' | 'success' | 'warning' | 'danger' | 'info' | 'primary' {
  return (options(entity, field).find((o) => o.value === value)?.type as any) || '';
}
export function userName(id: number | null | undefined): string {
  return users.find((u) => u.user_id === id)?.display_name ?? '';
}
export function deptName(id: number | null | undefined): string {
  return depts.find((d) => d.id === id)?.name ?? '';
}
/**
 * 模拟服务端分页：q 里的 keyword 对所有字符串字段模糊匹配；其它键按字段精确匹配（逗号分隔 = 任一）；page / page_size 分页。
 * 带 120ms 延迟，让 loading 态能看见。
 */
export function pageOf<T extends Row>(list: T[], q: Record<string, unknown>): Promise<Page<T>> {
  let out = list;
  for (const [k, v] of Object.entries(q)) {
    if (v === undefined || v === null || v === '' || k === 'page' || k === 'page_size') continue;
    if (k === 'keyword') {
      const kw = String(v);
      out = out.filter((r) => Object.values(r).some((x) => typeof x === 'string' && x.includes(kw)));
      continue;
    }
    const set = String(v).split(',');
    out = out.filter((r) => k in r && set.includes(String(r[k])));
  }
  const page = Number(q.page ?? 1);
  const size = Number(q.page_size ?? 20);
  const items = out.slice((page - 1) * size, page * size);
  return new Promise((resolve) => setTimeout(() => resolve({ items, total: out.length, page, page_size: size }), 120));
}
/** 新增一行（id 自增），返回新行 */
export function insert(entity: string, data: Record<string, unknown>): Row {
  const list = rows(entity);
  const row = { ...data, id: Math.max(0, ...list.map((r) => r.id)) + 1 } as Row;
  list.unshift(row);
  return row;
}
export function update(entity: string, id: number, data: Record<string, unknown>): Row | undefined {
  const row = rows(entity).find((r) => r.id === id);
  if (row) Object.assign(row, data);
  return row;
}
export function remove(entity: string, id: number): void {
  const list = rows(entity);
  const i = list.findIndex((r) => r.id === id);
  if (i >= 0) list.splice(i, 1);
}
/** 按某字段分组计数（看板 / 统计页用） */
export function countBy(entity: string, field: string): Array<{ value: string; label: string; count: number }> {
  const map = new Map<string, number>();
  for (const r of rows(entity)) map.set(String(r[field] ?? ''), (map.get(String(r[field] ?? '')) ?? 0) + 1);
  const opts = options(entity, field);
  return [...map.entries()].map(([value, count]) => ({ value, label: opts.find((o) => o.value === value)?.label ?? value, count }));
}
