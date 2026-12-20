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
        "name": "隐患记录",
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
                "key": "source",
                "label": "来源",
                "type": "enum",
                "options": [
                    {
                        "value": "patrol",
                        "label": "巡检",
                        "type": "primary"
                    },
                    {
                        "value": "snap",
                        "label": "随手拍",
                        "type": "info"
                    },
                    {
                        "value": "check",
                        "label": "检查",
                        "type": "warning"
                    },
                    {
                        "value": "supervise",
                        "label": "督查",
                        "type": "danger"
                    }
                ]
            },
            {
                "key": "category",
                "label": "分类",
                "type": "enum",
                "options": [
                    {
                        "value": "man",
                        "label": "人",
                        "type": "info"
                    },
                    {
                        "value": "machine",
                        "label": "机",
                        "type": "info"
                    },
                    {
                        "value": "env",
                        "label": "环",
                        "type": "info"
                    },
                    {
                        "value": "mgmt",
                        "label": "管",
                        "type": "info"
                    }
                ]
            },
            {
                "key": "level",
                "label": "等级",
                "type": "enum",
                "options": [
                    {
                        "value": "major",
                        "label": "重大",
                        "type": "danger"
                    },
                    {
                        "value": "general",
                        "label": "一般",
                        "type": "warning"
                    }
                ]
            },
            {
                "key": "dept",
                "label": "责任部门",
                "type": "dept"
            },
            {
                "key": "owner",
                "label": "整改责任人",
                "type": "user"
            },
            {
                "key": "deadline",
                "label": "整改时限",
                "type": "date"
            },
            {
                "key": "photo",
                "label": "水印照片",
                "type": "attachment"
            },
            {
                "key": "five_places",
                "label": "五到位",
                "type": "text"
            },
            {
                "key": "status",
                "label": "状态",
                "type": "enum",
                "options": [
                    {
                        "value": "open",
                        "label": "待整改",
                        "type": "warning"
                    },
                    {
                        "value": "rectifying",
                        "label": "整改中",
                        "type": "primary"
                    },
                    {
                        "value": "pending_check",
                        "label": "待验收",
                        "type": "info"
                    },
                    {
                        "value": "closed",
                        "label": "已闭环",
                        "type": "success"
                    },
                    {
                        "value": "voided",
                        "label": "作废",
                        "type": "danger"
                    }
                ]
            }
        ],
        "rows": [
            {
                "no": "YH-2026-0001",
                "title": "冲压机急停按钮失灵",
                "source": "patrol",
                "category": "machine",
                "level": "major",
                "dept": "生产部",
                "owner": "王建国",
                "deadline": "2026-01-10",
                "photo": "IMG_2601.jpg",
                "five_places": "措施、责任、资金、时限、预案",
                "status": "rectifying",
                "id": 1
            },
            {
                "no": "YH-2026-0002",
                "title": "仓库消防通道被托盘占用",
                "source": "snap",
                "category": "env",
                "level": "general",
                "dept": "仓储部",
                "owner": "陈志强",
                "deadline": "2026-01-15",
                "photo": "IMG_2602.jpg",
                "five_places": "-",
                "status": "open",
                "id": 2
            },
            {
                "no": "YH-2026-0003",
                "title": "电工未佩戴绝缘手套作业",
                "source": "check",
                "category": "man",
                "level": "general",
                "dept": "生产部",
                "owner": "赵国栋",
                "deadline": "2026-01-18",
                "photo": "IMG_2603.jpg",
                "five_places": "-",
                "status": "pending_check",
                "id": 3
            },
            {
                "no": "YH-2026-0004",
                "title": "配电室应急照明灯损坏",
                "source": "patrol",
                "category": "env",
                "level": "general",
                "dept": "综合办公室",
                "owner": "孙丽",
                "deadline": "2026-02-05",
                "photo": "IMG_2604.jpg",
                "five_places": "-",
                "status": "closed",
                "id": 4
            },
            {
                "no": "YH-2026-0005",
                "title": "叉车制动偏软疑似漏油",
                "source": "snap",
                "category": "machine",
                "level": "major",
                "dept": "仓储部",
                "owner": "陈志强",
                "deadline": "2026-02-12",
                "photo": "IMG_2605.jpg",
                "five_places": "措施、责任、资金、时限、预案",
                "status": "rectifying",
                "id": 5
            },
            {
                "no": "YH-2026-0006",
                "title": "新员工未完成岗前安全培训上岗",
                "source": "check",
                "category": "mgmt",
                "level": "general",
                "dept": "生产部",
                "owner": "王建国",
                "deadline": "2026-02-20",
                "photo": "IMG_2606.jpg",
                "five_places": "-",
                "status": "open",
                "id": 6
            },
            {
                "no": "YH-2026-0007",
                "title": "危化品柜未上锁",
                "source": "supervise",
                "category": "mgmt",
                "level": "major",
                "dept": "仓储部",
                "owner": "陈志强",
                "deadline": "2026-03-01",
                "photo": "IMG_2607.jpg",
                "five_places": "措施、责任、资金、时限、预案",
                "status": "open",
                "id": 7
            },
            {
                "no": "YH-2026-0008",
                "title": "车间安全警示标识褪色",
                "source": "patrol",
                "category": "env",
                "level": "general",
                "dept": "生产部",
                "owner": "刘晓燕",
                "deadline": "2026-03-08",
                "photo": "IMG_2608.jpg",
                "five_places": "-",
                "status": "closed",
                "id": 8
            },
            {
                "no": "YH-2026-0009",
                "title": "脚手架临边防护栏杆缺失",
                "source": "check",
                "category": "env",
                "level": "major",
                "dept": "生产部",
                "owner": "赵国栋",
                "deadline": "2026-03-15",
                "photo": "IMG_2609.jpg",
                "five_places": "措施、责任、资金、时限、预案",
                "status": "pending_check",
                "id": 9
            },
            {
                "no": "YH-2026-0010",
                "title": "作业票未签发先行作业",
                "source": "supervise",
                "category": "mgmt",
                "level": "major",
                "dept": "生产部",
                "owner": "王建国",
                "deadline": "2026-04-02",
                "photo": "IMG_2610.jpg",
                "five_places": "措施、责任、资金、时限、预案",
                "status": "rectifying",
                "id": 10
            },
            {
                "no": "YH-2026-0011",
                "title": "灭火器压力表指针处于红区",
                "source": "snap",
                "category": "machine",
                "level": "general",
                "dept": "综合办公室",
                "owner": "孙丽",
                "deadline": "2026-04-10",
                "photo": "IMG_2611.jpg",
                "five_places": "-",
                "status": "closed",
                "id": 11
            },
            {
                "no": "YH-2026-0012",
                "title": "噪声区域员工未佩戴耳塞",
                "source": "check",
                "category": "man",
                "level": "general",
                "dept": "生产部",
                "owner": "刘晓燕",
                "deadline": "2026-04-18",
                "photo": "IMG_2612.jpg",
                "five_places": "-",
                "status": "open",
                "id": 12
            },
            {
                "no": "YH-2026-0013",
                "title": "升降平台限位开关失效",
                "source": "patrol",
                "category": "machine",
                "level": "major",
                "dept": "生产部",
                "owner": "赵国栋",
                "deadline": "2026-05-06",
                "photo": "IMG_2613.jpg",
                "five_places": "措施、责任、资金、时限、预案",
                "status": "pending_check",
                "id": 13
            },
            {
                "no": "YH-2026-0014",
                "title": "应急演练记录未归档",
                "source": "check",
                "category": "mgmt",
                "level": "general",
                "dept": "综合办公室",
                "owner": "孙丽",
                "deadline": "2026-05-12",
                "photo": "IMG_2614.jpg",
                "five_places": "-",
                "status": "closed",
                "id": 14
            },
            {
                "no": "YH-2026-0015",
                "title": "废油桶露天堆放无防渗措施",
                "source": "snap",
                "category": "env",
                "level": "general",
                "dept": "仓储部",
                "owner": "陈志强",
                "deadline": "2026-05-20",
                "photo": "IMG_2615.jpg",
                "five_places": "-",
                "status": "open",
                "id": 15
            },
            {
                "no": "YH-2026-0016",
                "title": "误报隐患（重复上报）",
                "source": "snap",
                "category": "man",
                "level": "general",
                "dept": "生产部",
                "owner": "刘晓燕",
                "deadline": "2026-05-25",
                "photo": "IMG_2616.jpg",
                "five_places": "-",
                "status": "voided",
                "id": 16
            }
        ]
    },
    "risk_point": {
        "key": "risk_point",
        "name": "风险点/危险源",
        "fields": [
            {
                "key": "code",
                "label": "编号",
                "type": "string"
            },
            {
                "key": "name",
                "label": "风险点名称",
                "type": "string"
            },
            {
                "key": "area",
                "label": "所在区域",
                "type": "dept"
            },
            {
                "key": "accident_type",
                "label": "事故类型",
                "type": "string"
            },
            {
                "key": "factor",
                "label": "因素类别",
                "type": "enum",
                "options": [
                    {
                        "value": "man",
                        "label": "人",
                        "type": "info"
                    },
                    {
                        "value": "machine",
                        "label": "机",
                        "type": "info"
                    },
                    {
                        "value": "env",
                        "label": "环",
                        "type": "info"
                    },
                    {
                        "value": "mgmt",
                        "label": "管",
                        "type": "info"
                    }
                ]
            },
            {
                "key": "method",
                "label": "评价方法",
                "type": "enum",
                "options": [
                    {
                        "value": "LEC",
                        "label": "LEC",
                        "type": "primary"
                    },
                    {
                        "value": "LS",
                        "label": "LS",
                        "type": "primary"
                    },
                    {
                        "value": "JHA",
                        "label": "JHA",
                        "type": "primary"
                    },
                    {
                        "value": "SCL",
                        "label": "SCL",
                        "type": "primary"
                    }
                ]
            },
            {
                "key": "d_value",
                "label": "D值",
                "type": "number"
            },
            {
                "key": "level",
                "label": "四色等级",
                "type": "enum",
                "options": [
                    {
                        "value": "red",
                        "label": "重大风险",
                        "type": "danger"
                    },
                    {
                        "value": "orange",
                        "label": "较大风险",
                        "type": "warning"
                    },
                    {
                        "value": "yellow",
                        "label": "一般风险",
                        "type": "warning"
                    },
                    {
                        "value": "blue",
                        "label": "低风险",
                        "type": "success"
                    }
                ]
            },
            {
                "key": "owner",
                "label": "管控责任人",
                "type": "user"
            }
        ],
        "rows": [
            {
                "code": "FX-001",
                "name": "冲压作业区机械伤害",
                "area": "生产部",
                "accident_type": "机械伤害",
                "factor": "machine",
                "method": "LEC",
                "d_value": 165,
                "level": "red",
                "owner": "王建国",
                "id": 1
            },
            {
                "code": "FX-002",
                "name": "叉车转运碰撞",
                "area": "仓储部",
                "accident_type": "车辆伤害",
                "factor": "machine",
                "method": "LS",
                "d_value": 12,
                "level": "yellow",
                "owner": "陈志强",
                "id": 2
            },
            {
                "code": "FX-003",
                "name": "配电室触电",
                "area": "综合办公室",
                "accident_type": "触电",
                "factor": "env",
                "method": "LEC",
                "d_value": 90,
                "level": "orange",
                "owner": "孙丽",
                "id": 3
            },
            {
                "code": "FX-004",
                "name": "危化品储存火灾爆炸",
                "area": "仓储部",
                "accident_type": "火灾",
                "factor": "env",
                "method": "LEC",
                "d_value": 180,
                "level": "red",
                "owner": "陈志强",
                "id": 4
            },
            {
                "code": "FX-005",
                "name": "高处检修坠落",
                "area": "生产部",
                "accident_type": "高处坠落",
                "factor": "man",
                "method": "JHA",
                "d_value": 108,
                "level": "orange",
                "owner": "赵国栋",
                "id": 5
            },
            {
                "code": "FX-006",
                "name": "噪声性听力损伤",
                "area": "生产部",
                "accident_type": "职业病",
                "factor": "env",
                "method": "LS",
                "d_value": 8,
                "level": "blue",
                "owner": "刘晓燕",
                "id": 6
            },
            {
                "code": "FX-007",
                "name": "有限空间中毒窒息",
                "area": "生产部",
                "accident_type": "中毒窒息",
                "factor": "env",
                "method": "LEC",
                "d_value": 135,
                "level": "orange",
                "owner": "王建国",
                "id": 7
            },
            {
                "code": "FX-008",
                "name": "吊装作业物体打击",
                "area": "生产部",
                "accident_type": "物体打击",
                "factor": "man",
                "method": "JHA",
                "d_value": 72,
                "level": "yellow",
                "owner": "赵国栋",
                "id": 8
            },
            {
                "code": "FX-009",
                "name": "临时用电线路老化",
                "area": "综合办公室",
                "accident_type": "触电",
                "factor": "machine",
                "method": "SCL",
                "d_value": 48,
                "level": "yellow",
                "owner": "孙丽",
                "id": 9
            },
            {
                "code": "FX-010",
                "name": "仓库货架倾倒",
                "area": "仓储部",
                "accident_type": "物体打击",
                "factor": "env",
                "method": "LS",
                "d_value": 6,
                "level": "blue",
                "owner": "陈志强",
                "id": 10
            },
            {
                "code": "FX-011",
                "name": "外包施工交叉作业",
                "area": "生产部",
                "accident_type": "其他伤害",
                "factor": "mgmt",
                "method": "LEC",
                "d_value": 96,
                "level": "orange",
                "owner": "王建国",
                "id": 11
            },
            {
                "code": "FX-012",
                "name": "食堂燃气泄漏",
                "area": "综合办公室",
                "accident_type": "火灾爆炸",
                "factor": "env",
                "method": "SCL",
                "d_value": 60,
                "level": "yellow",
                "owner": "孙丽",
                "id": 12
            }
        ]
    },
    "control_list": {
        "key": "control_list",
        "name": "岗位风险管控清单",
        "fields": [
            {
                "key": "post",
                "label": "岗位",
                "type": "string"
            },
            {
                "key": "risk_point",
                "label": "风险点",
                "type": "string"
            },
            {
                "key": "level",
                "label": "风险等级",
                "type": "enum",
                "options": [
                    {
                        "value": "red",
                        "label": "重大",
                        "type": "danger"
                    },
                    {
                        "value": "orange",
                        "label": "较大",
                        "type": "warning"
                    },
                    {
                        "value": "yellow",
                        "label": "一般",
                        "type": "warning"
                    },
                    {
                        "value": "blue",
                        "label": "低",
                        "type": "success"
                    }
                ]
            },
            {
                "key": "measure_eng",
                "label": "工程技术措施",
                "type": "text"
            },
            {
                "key": "measure_maint",
                "label": "维保措施",
                "type": "text"
            },
            {
                "key": "measure_ops",
                "label": "操作措施",
                "type": "text"
            },
            {
                "key": "measure_emerg",
                "label": "应急措施",
                "type": "text"
            },
            {
                "key": "ctrl_level",
                "label": "管控层级",
                "type": "enum",
                "options": [
                    {
                        "value": "company",
                        "label": "公司级",
                        "type": "danger"
                    },
                    {
                        "value": "workshop",
                        "label": "车间级",
                        "type": "warning"
                    },
                    {
                        "value": "post",
                        "label": "岗位级",
                        "type": "info"
                    }
                ]
            },
            {
                "key": "dept",
                "label": "责任部门",
                "type": "dept"
            },
            {
                "key": "owner",
                "label": "责任人",
                "type": "user"
            }
        ],
        "rows": [
            {
                "post": "冲压操作工",
                "risk_point": "FX-001",
                "level": "red",
                "measure_eng": "双手启动+光电保护",
                "measure_maint": "每周检查急停",
                "measure_ops": "双人操作确认",
                "measure_emerg": "就近按急停并上报",
                "ctrl_level": "company",
                "dept": "生产部",
                "owner": "王建国",
                "id": 1
            },
            {
                "post": "叉车司机",
                "risk_point": "FX-002",
                "level": "yellow",
                "measure_eng": "限速带+反光镜",
                "measure_maint": "月度车辆点检",
                "measure_ops": "限速5km/h鸣笛",
                "measure_emerg": "立即停车保护现场",
                "ctrl_level": "workshop",
                "dept": "仓储部",
                "owner": "陈志强",
                "id": 2
            },
            {
                "post": "电工",
                "risk_point": "FX-003",
                "level": "orange",
                "measure_eng": "联锁接地+验电器",
                "measure_maint": "季度绝缘检测",
                "measure_ops": "停电挂牌上锁",
                "measure_emerg": "切断电源施救",
                "ctrl_level": "company",
                "dept": "综合办公室",
                "owner": "孙丽",
                "id": 3
            },
            {
                "post": "危化品保管员",
                "risk_point": "FX-004",
                "level": "red",
                "measure_eng": "防爆柜+气体报警",
                "measure_maint": "日查报警器",
                "measure_ops": "双人收发登记",
                "measure_emerg": "启动预案疏散",
                "ctrl_level": "company",
                "dept": "仓储部",
                "owner": "陈志强",
                "id": 4
            },
            {
                "post": "维修钳工",
                "risk_point": "FX-005",
                "level": "orange",
                "measure_eng": "安全带挂点",
                "measure_maint": "周检安全带",
                "measure_ops": "作业票+监护",
                "measure_emerg": "绳索救援预案",
                "ctrl_level": "workshop",
                "dept": "生产部",
                "owner": "赵国栋",
                "id": 5
            },
            {
                "post": "冲压操作工",
                "risk_point": "FX-006",
                "level": "blue",
                "measure_eng": "隔声罩+耳塞",
                "measure_maint": "年度听力体检",
                "measure_ops": "全程佩戴耳塞",
                "measure_emerg": "职业健康复查",
                "ctrl_level": "post",
                "dept": "生产部",
                "owner": "刘晓燕",
                "id": 6
            },
            {
                "post": "污水处理工",
                "risk_point": "FX-007",
                "level": "orange",
                "measure_eng": "通风机+四合一检测仪",
                "measure_maint": "月校检测仪",
                "measure_ops": "先通风再检测后作业",
                "measure_emerg": "严禁盲目施救",
                "ctrl_level": "company",
                "dept": "生产部",
                "owner": "王建国",
                "id": 7
            },
            {
                "post": "行车工",
                "risk_point": "FX-008",
                "level": "yellow",
                "measure_eng": "吊索具定期报废",
                "measure_maint": "周检吊具",
                "measure_ops": "禁止斜拉吊物下方站人",
                "measure_emerg": "警戒隔离",
                "ctrl_level": "workshop",
                "dept": "生产部",
                "owner": "赵国栋",
                "id": 8
            },
            {
                "post": "后勤维修工",
                "risk_point": "FX-009",
                "level": "yellow",
                "measure_eng": "线路穿管改造",
                "measure_maint": "半年线路巡检",
                "measure_ops": "带电作业审批",
                "measure_emerg": "断电灭火",
                "ctrl_level": "workshop",
                "dept": "综合办公室",
                "owner": "孙丽",
                "id": 9
            },
            {
                "post": "仓储管理员",
                "risk_point": "FX-010",
                "level": "blue",
                "measure_eng": "货架防撞护脚",
                "measure_maint": "月检货架变形",
                "measure_ops": "重下轻上码放",
                "measure_emerg": "清场设警戒",
                "ctrl_level": "post",
                "dept": "仓储部",
                "owner": "陈志强",
                "id": 10
            },
            {
                "post": "项目经理",
                "risk_point": "FX-011",
                "level": "orange",
                "measure_eng": "物理隔离围挡",
                "measure_maint": "日巡交叉作业面",
                "measure_ops": "错时作业交底",
                "measure_emerg": "统一指挥救援",
                "ctrl_level": "company",
                "dept": "生产部",
                "owner": "王建国",
                "id": 11
            },
            {
                "post": "食堂厨师",
                "risk_point": "FX-012",
                "level": "yellow",
                "measure_eng": "燃气报警联动切断阀",
                "measure_maint": "月检软管阀门",
                "measure_ops": "先关阀后点火",
                "measure_emerg": "关阀通风禁明火",
                "ctrl_level": "workshop",
                "dept": "综合办公室",
                "owner": "孙丽",
                "id": 12
            }
        ]
    },
    "inspection_task": {
        "key": "inspection_task",
        "name": "岗位排查任务",
        "fields": [
            {
                "key": "no",
                "label": "任务号",
                "type": "string"
            },
            {
                "key": "post",
                "label": "岗位",
                "type": "string"
            },
            {
                "key": "item",
                "label": "排查项目",
                "type": "string"
            },
            {
                "key": "freq",
                "label": "频次",
                "type": "enum",
                "options": [
                    {
                        "value": "daily",
                        "label": "每日",
                        "type": "primary"
                    },
                    {
                        "value": "weekly",
                        "label": "每周",
                        "type": "warning"
                    },
                    {
                        "value": "monthly",
                        "label": "每月",
                        "type": "info"
                    }
                ]
            },
            {
                "key": "plan_date",
                "label": "计划日期",
                "type": "date"
            },
            {
                "key": "executor",
                "label": "执行人",
                "type": "user"
            },
            {
                "key": "punch",
                "label": "扫码打卡时间",
                "type": "datetime"
            },
            {
                "key": "found_hazard",
                "label": "发现隐患",
                "type": "bool"
            },
            {
                "key": "status",
                "label": "状态",
                "type": "enum",
                "options": [
                    {
                        "value": "todo",
                        "label": "待执行",
                        "type": "warning"
                    },
                    {
                        "value": "doing",
                        "label": "执行中",
                        "type": "primary"
                    },
                    {
                        "value": "done",
                        "label": "已完成",
                        "type": "success"
                    }
                ]
            }
        ],
        "rows": [
            {
                "no": "PC-2026-0101",
                "post": "冲压操作工",
                "item": "冲压机防护装置点检",
                "freq": "daily",
                "plan_date": "2026-01-05",
                "executor": "刘晓燕",
                "punch": "2026-01-05 08:12",
                "found_hazard": true,
                "status": "done",
                "id": 1
            },
            {
                "no": "PC-2026-0102",
                "post": "叉车司机",
                "item": "叉车日检表",
                "freq": "daily",
                "plan_date": "2026-01-05",
                "executor": "陈志强",
                "punch": "2026-01-05 07:55",
                "found_hazard": false,
                "status": "done",
                "id": 2
            },
            {
                "no": "PC-2026-0103",
                "post": "电工",
                "item": "配电室巡检",
                "freq": "daily",
                "plan_date": "2026-01-06",
                "executor": "赵国栋",
                "punch": "2026-01-06 09:03",
                "found_hazard": true,
                "status": "done",
                "id": 3
            },
            {
                "no": "PC-2026-0104",
                "post": "危化品保管员",
                "item": "危化品柜检查",
                "freq": "daily",
                "plan_date": "2026-01-06",
                "executor": "陈志强",
                "punch": "",
                "found_hazard": false,
                "status": "doing",
                "id": 4
            },
            {
                "no": "PC-2026-0105",
                "post": "仓储管理员",
                "item": "货架周检",
                "freq": "weekly",
                "plan_date": "2026-01-08",
                "executor": "陈志强",
                "punch": "2026-01-08 14:20",
                "found_hazard": false,
                "status": "done",
                "id": 5
            },
            {
                "no": "PC-2026-0106",
                "post": "维修钳工",
                "item": "安全带挂点检查",
                "freq": "weekly",
                "plan_date": "2026-01-09",
                "executor": "赵国栋",
                "punch": "",
                "found_hazard": false,
                "status": "todo",
                "id": 6
            },
            {
                "no": "PC-2026-0107",
                "post": "行车工",
                "item": "吊索具周检",
                "freq": "weekly",
                "plan_date": "2026-01-09",
                "executor": "刘晓燕",
                "punch": "",
                "found_hazard": false,
                "status": "todo",
                "id": 7
            },
            {
                "no": "PC-2026-0108",
                "post": "电工",
                "item": "临时用电线路巡检",
                "freq": "monthly",
                "plan_date": "2026-01-12",
                "executor": "赵国栋",
                "punch": "2026-01-12 10:35",
                "found_hazard": true,
                "status": "done",
                "id": 8
            },
            {
                "no": "PC-2026-0109",
                "post": "冲压操作工",
                "item": "冲压机防护装置点检",
                "freq": "daily",
                "plan_date": "2026-01-13",
                "executor": "刘晓燕",
                "punch": "2026-01-13 08:05",
                "found_hazard": false,
                "status": "done",
                "id": 9
            },
            {
                "no": "PC-2026-0110",
                "post": "叉车司机",
                "item": "叉车日检表",
                "freq": "daily",
                "plan_date": "2026-01-13",
                "executor": "陈志强",
                "punch": "",
                "found_hazard": false,
                "status": "todo",
                "id": 10
            },
            {
                "no": "PC-2026-0111",
                "post": "污水处理工",
                "item": "有限空间通风设备月检",
                "freq": "monthly",
                "plan_date": "2026-01-15",
                "executor": "王建国",
                "punch": "",
                "found_hazard": false,
                "status": "todo",
                "id": 11
            },
            {
                "no": "PC-2026-0112",
                "post": "后勤维修工",
                "item": "消防设施月检",
                "freq": "monthly",
                "plan_date": "2026-01-16",
                "executor": "孙丽",
                "punch": "",
                "found_hazard": false,
                "status": "todo",
                "id": 12
            }
        ]
    },
    "permit": {
        "key": "permit",
        "name": "危险作业票",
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
                        "value": "hot",
                        "label": "动火",
                        "type": "danger"
                    },
                    {
                        "value": "height",
                        "label": "高处",
                        "type": "warning"
                    },
                    {
                        "value": "confined",
                        "label": "有限空间",
                        "type": "danger"
                    },
                    {
                        "value": "power",
                        "label": "临时用电",
                        "type": "primary"
                    },
                    {
                        "value": "lift",
                        "label": "吊装",
                        "type": "info"
                    }
                ]
            },
            {
                "key": "applicant",
                "label": "申请人",
                "type": "user"
            },
            {
                "key": "leader",
                "label": "作业负责人",
                "type": "user"
            },
            {
                "key": "guardian",
                "label": "监护人",
                "type": "user"
            },
            {
                "key": "start_time",
                "label": "计划开始",
                "type": "datetime"
            },
            {
                "key": "measures",
                "label": "措施清单",
                "type": "text"
            },
            {
                "key": "signer",
                "label": "签发人",
                "type": "user"
            },
            {
                "key": "status",
                "label": "状态",
                "type": "enum",
                "options": [
                    {
                        "value": "applied",
                        "label": "已申请",
                        "type": "info"
                    },
                    {
                        "value": "approved",
                        "label": "待审批",
                        "type": "warning"
                    },
                    {
                        "value": "working",
                        "label": "作业中",
                        "type": "primary"
                    },
                    {
                        "value": "closed",
                        "label": "已关闭",
                        "type": "success"
                    },
                    {
                        "value": "cancelled",
                        "label": "已取消",
                        "type": "danger"
                    }
                ]
            }
        ],
        "rows": [
            {
                "no": "ZYP-2026-001",
                "type": "hot",
                "applicant": "刘晓燕",
                "leader": "赵国栋",
                "guardian": "孙丽",
                "start_time": "2026-01-08 09:00",
                "measures": "清理可燃物/灭火器2具/动火分析",
                "signer": "王建国",
                "status": "closed",
                "id": 1
            },
            {
                "no": "ZYP-2026-002",
                "type": "height",
                "applicant": "赵国栋",
                "leader": "赵国栋",
                "guardian": "刘晓燕",
                "start_time": "2026-01-12 14:00",
                "measures": "安全带/警戒区/天气确认",
                "signer": "王建国",
                "status": "working",
                "id": 2
            },
            {
                "no": "ZYP-2026-003",
                "type": "confined",
                "applicant": "王建国",
                "leader": "赵国栋",
                "guardian": "李海峰",
                "start_time": "2026-01-15 08:30",
                "measures": "先通风后检测/气体监测/救援三脚架",
                "signer": "张伟",
                "status": "approved",
                "id": 3
            },
            {
                "no": "ZYP-2026-004",
                "type": "power",
                "applicant": "陈志强",
                "leader": "赵国栋",
                "guardian": "孙丽",
                "start_time": "2026-01-18 10:00",
                "measures": "漏电保护/绝缘检测/警示标识",
                "signer": "",
                "status": "applied",
                "id": 4
            },
            {
                "no": "ZYP-2026-005",
                "type": "lift",
                "applicant": "刘晓燕",
                "leader": "王建国",
                "guardian": "孙丽",
                "start_time": "2026-01-20 09:00",
                "measures": "吊索具检查/禁站吊物下方",
                "signer": "张伟",
                "status": "closed",
                "id": 5
            },
            {
                "no": "ZYP-2026-006",
                "type": "hot",
                "applicant": "陈志强",
                "leader": "赵国栋",
                "guardian": "孙丽",
                "start_time": "2026-02-03 13:30",
                "measures": "动火分析/监护人到位",
                "signer": "王建国",
                "status": "cancelled",
                "id": 6
            },
            {
                "no": "ZYP-2026-007",
                "type": "height",
                "applicant": "赵国栋",
                "leader": "赵国栋",
                "guardian": "刘晓燕",
                "start_time": "2026-02-10 09:00",
                "measures": "安全带/防坠网",
                "signer": "王建国",
                "status": "working",
                "id": 7
            },
            {
                "no": "ZYP-2026-008",
                "type": "confined",
                "applicant": "王建国",
                "leader": "赵国栋",
                "guardian": "李海峰",
                "start_time": "2026-02-18 08:30",
                "measures": "气体检测/通风/监护",
                "signer": "张伟",
                "status": "closed",
                "id": 8
            },
            {
                "no": "ZYP-2026-009",
                "type": "power",
                "applicant": "孙丽",
                "leader": "赵国栋",
                "guardian": "刘晓燕",
                "start_time": "2026-03-02 09:30",
                "measures": "临时配电箱检查",
                "signer": "",
                "status": "applied",
                "id": 9
            },
            {
                "no": "ZYP-2026-010",
                "type": "lift",
                "applicant": "陈志强",
                "leader": "王建国",
                "guardian": "孙丽",
                "start_time": "2026-03-06 14:00",
                "measures": "吊装方案交底/警戒",
                "signer": "张伟",
                "status": "approved",
                "id": 10
            },
            {
                "no": "ZYP-2026-011",
                "type": "hot",
                "applicant": "刘晓燕",
                "leader": "赵国栋",
                "guardian": "孙丽",
                "start_time": "2026-03-12 10:00",
                "measures": "动火分析/灭火器",
                "signer": "王建国",
                "status": "closed",
                "id": 11
            },
            {
                "no": "ZYP-2026-012",
                "type": "height",
                "applicant": "赵国栋",
                "leader": "赵国栋",
                "guardian": "陈志强",
                "start_time": "2026-03-20 09:00",
                "measures": "脚手架验收/安全带",
                "signer": "",
                "status": "applied",
                "id": 12
            }
        ]
    },
    "equipment": {
        "key": "equipment",
        "name": "设备设施台账",
        "fields": [
            {
                "key": "code",
                "label": "设备编号",
                "type": "string"
            },
            {
                "key": "name",
                "label": "设备名称",
                "type": "string"
            },
            {
                "key": "dept",
                "label": "使用部门",
                "type": "dept"
            },
            {
                "key": "is_special",
                "label": "是否特种设备",
                "type": "bool"
            },
            {
                "key": "maint_cycle",
                "label": "维保周期",
                "type": "enum",
                "options": [
                    {
                        "value": "day",
                        "label": "日",
                        "type": "danger"
                    },
                    {
                        "value": "week",
                        "label": "周",
                        "type": "warning"
                    },
                    {
                        "value": "month",
                        "label": "月",
                        "type": "primary"
                    }
                ]
            },
            {
                "key": "last_maint",
                "label": "上次维保",
                "type": "date"
            },
            {
                "key": "next_maint",
                "label": "下次维保",
                "type": "date"
            },
            {
                "key": "keeper",
                "label": "保管人",
                "type": "user"
            },
            {
                "key": "status",
                "label": "状态",
                "type": "enum",
                "options": [
                    {
                        "value": "normal",
                        "label": "正常",
                        "type": "success"
                    },
                    {
                        "value": "repair",
                        "label": "维修中",
                        "type": "warning"
                    },
                    {
                        "value": "idle",
                        "label": "停用",
                        "type": "info"
                    }
                ]
            }
        ],
        "rows": [
            {
                "code": "SB-001",
                "name": "冲压机CY-1",
                "dept": "生产部",
                "is_special": false,
                "maint_cycle": "day",
                "last_maint": "2026-01-05",
                "next_maint": "2026-01-06",
                "keeper": "刘晓燕",
                "status": "normal",
                "id": 1
            },
            {
                "code": "SB-002",
                "name": "叉车CC-3",
                "dept": "仓储部",
                "is_special": true,
                "maint_cycle": "week",
                "last_maint": "2026-01-02",
                "next_maint": "2026-01-09",
                "keeper": "陈志强",
                "status": "repair",
                "id": 2
            },
            {
                "code": "SB-003",
                "name": "行车QD-5t",
                "dept": "生产部",
                "is_special": true,
                "maint_cycle": "week",
                "last_maint": "2025-12-29",
                "next_maint": "2026-01-05",
                "keeper": "赵国栋",
                "status": "normal",
                "id": 3
            },
            {
                "code": "SB-004",
                "name": "空压机KY-2",
                "dept": "生产部",
                "is_special": false,
                "maint_cycle": "month",
                "last_maint": "2025-12-20",
                "next_maint": "2026-01-20",
                "keeper": "赵国栋",
                "status": "normal",
                "id": 4
            },
            {
                "code": "SB-005",
                "name": "升降平台SJ-1",
                "dept": "生产部",
                "is_special": true,
                "maint_cycle": "week",
                "last_maint": "2025-12-30",
                "next_maint": "2026-01-06",
                "keeper": "王建国",
                "status": "normal",
                "id": 5
            },
            {
                "code": "SB-006",
                "name": "储罐WK-10",
                "dept": "仓储部",
                "is_special": true,
                "maint_cycle": "month",
                "last_maint": "2025-12-25",
                "next_maint": "2026-01-25",
                "keeper": "陈志强",
                "status": "normal",
                "id": 6
            },
            {
                "code": "SB-007",
                "name": "配电柜PD-1",
                "dept": "综合办公室",
                "is_special": false,
                "maint_cycle": "week",
                "last_maint": "2026-01-03",
                "next_maint": "2026-01-10",
                "keeper": "孙丽",
                "status": "normal",
                "id": 7
            },
            {
                "code": "SB-008",
                "name": "污水处理泵WS-2",
                "dept": "生产部",
                "is_special": false,
                "maint_cycle": "month",
                "last_maint": "2025-12-18",
                "next_maint": "2026-01-18",
                "keeper": "王建国",
                "status": "normal",
                "id": 8
            },
            {
                "code": "SB-009",
                "name": "焊接机HJ-4",
                "dept": "生产部",
                "is_special": false,
                "maint_cycle": "week",
                "last_maint": "2026-01-04",
                "next_maint": "2026-01-11",
                "keeper": "刘晓燕",
                "status": "normal",
                "id": 9
            },
            {
                "code": "SB-010",
                "name": "货架区A",
                "dept": "仓储部",
                "is_special": false,
                "maint_cycle": "month",
                "last_maint": "2025-12-28",
                "next_maint": "2026-01-28",
                "keeper": "陈志强",
                "status": "normal",
                "id": 10
            },
            {
                "code": "SB-011",
                "name": "老式剪板机JB-1",
                "dept": "生产部",
                "is_special": false,
                "maint_cycle": "month",
                "last_maint": "2025-11-20",
                "next_maint": "2026-01-08",
                "keeper": "赵国栋",
                "status": "idle",
                "id": 11
            },
            {
                "code": "SB-012",
                "name": "锅炉GL-1",
                "dept": "综合办公室",
                "is_special": true,
                "maint_cycle": "day",
                "last_maint": "2026-01-05",
                "next_maint": "2026-01-06",
                "keeper": "孙丽",
                "status": "normal",
                "id": 12
            }
        ]
    },
    "cert": {
        "key": "cert",
        "name": "特种作业人员证书",
        "fields": [
            {
                "key": "person",
                "label": "人员",
                "type": "user"
            },
            {
                "key": "category",
                "label": "作业类别",
                "type": "enum",
                "options": [
                    {
                        "value": "electric",
                        "label": "低压电工",
                        "type": "primary"
                    },
                    {
                        "value": "weld",
                        "label": "熔化焊接",
                        "type": "danger"
                    },
                    {
                        "value": "forklift",
                        "label": "叉车",
                        "type": "warning"
                    },
                    {
                        "value": "crane",
                        "label": "起重指挥",
                        "type": "info"
                    }
                ]
            },
            {
                "key": "cert_no",
                "label": "证号",
                "type": "string"
            },
            {
                "key": "issuer",
                "label": "发证机关",
                "type": "string"
            },
            {
                "key": "expire",
                "label": "有效期至",
                "type": "date"
            },
            {
                "key": "verify",
                "label": "真伪核查",
                "type": "text"
            },
            {
                "key": "status",
                "label": "状态",
                "type": "enum",
                "options": [
                    {
                        "value": "valid",
                        "label": "有效",
                        "type": "success"
                    },
                    {
                        "value": "expiring",
                        "label": "即将到期",
                        "type": "warning"
                    },
                    {
                        "value": "expired",
                        "label": "已过期",
                        "type": "danger"
                    }
                ]
            }
        ],
        "rows": [
            {
                "person": "赵国栋",
                "category": "electric",
                "cert_no": "T320526198801120011",
                "issuer": "市应急管理局",
                "expire": "2027-06-30",
                "verify": "2026-01-02 官网核验通过",
                "status": "valid",
                "id": 1
            },
            {
                "person": "刘晓燕",
                "category": "weld",
                "cert_no": "T320526199204250022",
                "issuer": "市应急管理局",
                "expire": "2026-08-15",
                "verify": "2026-01-03 官网核验通过",
                "status": "expiring",
                "id": 2
            },
            {
                "person": "陈志强",
                "category": "forklift",
                "cert_no": "T320526199009120033",
                "issuer": "市市场监督管理局",
                "expire": "2026-04-01",
                "verify": "2026-01-05 官网核验通过",
                "status": "expiring",
                "id": 3
            },
            {
                "person": "王建国",
                "category": "crane",
                "cert_no": "T320526198506300044",
                "issuer": "市市场监督管理局",
                "expire": "2028-03-20",
                "verify": "2026-01-05 官网核验通过",
                "status": "valid",
                "id": 4
            },
            {
                "person": "孙丽",
                "category": "electric",
                "cert_no": "T320526199311080055",
                "issuer": "市应急管理局",
                "expire": "2027-11-10",
                "verify": "2026-01-06 官网核验通过",
                "status": "valid",
                "id": 5
            },
            {
                "person": "赵国栋",
                "category": "weld",
                "cert_no": "T320526198801120066",
                "issuer": "市应急管理局",
                "expire": "2026-03-01",
                "verify": "2026-01-06 官网核验通过",
                "status": "expiring",
                "id": 6
            },
            {
                "person": "陈志强",
                "category": "crane",
                "cert_no": "T320526199009120077",
                "issuer": "市市场监督管理局",
                "expire": "2026-12-15",
                "verify": "2026-01-08 官网核验通过",
                "status": "valid",
                "id": 7
            },
            {
                "person": "刘晓燕",
                "category": "forklift",
                "cert_no": "T320526199204250088",
                "issuer": "市市场监督管理局",
                "expire": "2025-12-31",
                "verify": "2026-01-02 核验发现已过期",
                "status": "expired",
                "id": 8
            },
            {
                "person": "王建国",
                "category": "electric",
                "cert_no": "T320526198506300099",
                "issuer": "市应急管理局",
                "expire": "2027-02-28",
                "verify": "2026-01-10 官网核验通过",
                "status": "valid",
                "id": 9
            },
            {
                "person": "孙丽",
                "category": "weld",
                "cert_no": "T320526199311080110",
                "issuer": "市应急管理局",
                "expire": "2029-05-01",
                "verify": "2026-01-10 官网核验通过",
                "status": "valid",
                "id": 10
            },
            {
                "person": "赵国栋",
                "category": "crane",
                "cert_no": "T320526198801120121",
                "issuer": "市市场监督管理局",
                "expire": "2027-09-30",
                "verify": "2026-01-12 官网核验通过",
                "status": "valid",
                "id": 11
            },
            {
                "person": "陈志强",
                "category": "electric",
                "cert_no": "T320526199009120132",
                "issuer": "市应急管理局",
                "expire": "2026-06-10",
                "verify": "2026-01-12 官网核验通过",
                "status": "expiring",
                "id": 12
            }
        ]
    },
    "training": {
        "key": "training",
        "name": "培训记录",
        "fields": [
            {
                "key": "plan_name",
                "label": "计划名称",
                "type": "string"
            },
            {
                "key": "type",
                "label": "培训类型",
                "type": "enum",
                "options": [
                    {
                        "value": "pre",
                        "label": "岗前",
                        "type": "info"
                    },
                    {
                        "value": "first",
                        "label": "初训",
                        "type": "primary"
                    },
                    {
                        "value": "refresher",
                        "label": "年度再训",
                        "type": "warning"
                    },
                    {
                        "value": "special",
                        "label": "特种",
                        "type": "danger"
                    }
                ]
            },
            {
                "key": "train_date",
                "label": "培训日期",
                "type": "date"
            },
            {
                "key": "hours",
                "label": "学时",
                "type": "number"
            },
            {
                "key": "trainer",
                "label": "授课人",
                "type": "user"
            },
            {
                "key": "signed",
                "label": "签到人数",
                "type": "number"
            },
            {
                "key": "avg_score",
                "label": "平均成绩",
                "type": "number"
            },
            {
                "key": "status",
                "label": "状态",
                "type": "enum",
                "options": [
                    {
                        "value": "planned",
                        "label": "已计划",
                        "type": "info"
                    },
                    {
                        "value": "notified",
                        "label": "已通知",
                        "type": "primary"
                    },
                    {
                        "value": "signed",
                        "label": "已签到",
                        "type": "warning"
                    },
                    {
                        "value": "examined",
                        "label": "已考试",
                        "type": "primary"
                    },
                    {
                        "value": "archived",
                        "label": "已归档",
                        "type": "success"
                    }
                ]
            }
        ],
        "rows": [
            {
                "plan_name": "2026年度全员安全再训",
                "type": "refresher",
                "train_date": "2026-01-10",
                "hours": 12,
                "trainer": "李海峰",
                "signed": 42,
                "avg_score": 88,
                "status": "examined",
                "id": 1
            },
            {
                "plan_name": "新员工岗前安全教育",
                "type": "pre",
                "train_date": "2026-01-15",
                "hours": 24,
                "trainer": "李海峰",
                "signed": 5,
                "avg_score": 92,
                "status": "examined",
                "id": 2
            },
            {
                "plan_name": "特种作业复训（电工）",
                "type": "special",
                "train_date": "2026-01-20",
                "hours": 8,
                "trainer": "外部讲师",
                "signed": 3,
                "avg_score": 90,
                "status": "examined",
                "id": 3
            },
            {
                "plan_name": "有限空间作业专项培训",
                "type": "first",
                "train_date": "2026-02-05",
                "hours": 16,
                "trainer": "李海峰",
                "signed": 0,
                "avg_score": 0,
                "status": "notified",
                "id": 4
            },
            {
                "plan_name": "车间级消防安全培训",
                "type": "refresher",
                "train_date": "2026-02-18",
                "hours": 4,
                "trainer": "王建国",
                "signed": 0,
                "avg_score": 0,
                "status": "planned",
                "id": 5
            },
            {
                "plan_name": "叉车安全操作培训",
                "type": "first",
                "train_date": "2026-01-28",
                "hours": 12,
                "trainer": "外部讲师",
                "signed": 6,
                "avg_score": 85,
                "status": "archived",
                "id": 6
            },
            {
                "plan_name": "危化品管理培训",
                "type": "special",
                "train_date": "2026-03-05",
                "hours": 8,
                "trainer": "李海峰",
                "signed": 0,
                "avg_score": 0,
                "status": "planned",
                "id": 7
            },
            {
                "plan_name": "班组长安全履职培训",
                "type": "refresher",
                "train_date": "2026-03-12",
                "hours": 8,
                "trainer": "张伟",
                "signed": 0,
                "avg_score": 0,
                "status": "planned",
                "id": 8
            },
            {
                "plan_name": "应急疏散演练前培训",
                "type": "refresher",
                "train_date": "2026-03-20",
                "hours": 4,
                "trainer": "李海峰",
                "signed": 0,
                "avg_score": 0,
                "status": "notified",
                "id": 9
            },
            {
                "plan_name": "转岗人员再培训（陈志强）",
                "type": "pre",
                "train_date": "2026-01-06",
                "hours": 24,
                "trainer": "王建国",
                "signed": 1,
                "avg_score": 95,
                "status": "archived",
                "id": 10
            },
            {
                "plan_name": "机械防护专项培训",
                "type": "first",
                "train_date": "2026-04-08",
                "hours": 8,
                "trainer": "李海峰",
                "signed": 0,
                "avg_score": 0,
                "status": "planned",
                "id": 11
            },
            {
                "plan_name": "安全生产月主题培训",
                "type": "refresher",
                "train_date": "2026-06-01",
                "hours": 8,
                "trainer": "张伟",
                "signed": 0,
                "avg_score": 0,
                "status": "planned",
                "id": 12
            }
        ]
    },
    "emergency_plan": {
        "key": "emergency_plan",
        "name": "应急预案/处置方案",
        "fields": [
            {
                "key": "name",
                "label": "名称",
                "type": "string"
            },
            {
                "key": "version",
                "label": "版本",
                "type": "string"
            },
            {
                "key": "scene",
                "label": "适用场景",
                "type": "string"
            },
            {
                "key": "publish_date",
                "label": "发布日期",
                "type": "date"
            },
            {
                "key": "drill_date",
                "label": "最近演练",
                "type": "date"
            },
            {
                "key": "drill_status",
                "label": "演练状态",
                "type": "enum",
                "options": [
                    {
                        "value": "planned",
                        "label": "待演练",
                        "type": "warning"
                    },
                    {
                        "value": "drilled",
                        "label": "已演练",
                        "type": "primary"
                    },
                    {
                        "value": "assessed",
                        "label": "已评估",
                        "type": "info"
                    },
                    {
                        "value": "improved",
                        "label": "已改进",
                        "type": "success"
                    }
                ]
            },
            {
                "key": "evaluator",
                "label": "评估人",
                "type": "user"
            },
            {
                "key": "supplies_ok",
                "label": "物资完好",
                "type": "bool"
            }
        ],
        "rows": [
            {
                "name": "综合应急预案",
                "version": "V3.0",
                "scene": "全厂综合",
                "publish_date": "2025-06-01",
                "drill_date": "2025-11-15",
                "drill_status": "improved",
                "evaluator": "李海峰",
                "supplies_ok": true,
                "id": 1
            },
            {
                "name": "火灾专项应急预案",
                "version": "V2.1",
                "scene": "仓储部火灾",
                "publish_date": "2025-06-01",
                "drill_date": "2025-10-20",
                "drill_status": "assessed",
                "evaluator": "李海峰",
                "supplies_ok": true,
                "id": 2
            },
            {
                "name": "危化品泄漏处置方案",
                "version": "V1.3",
                "scene": "危化品柜泄漏",
                "publish_date": "2025-08-10",
                "drill_date": "2025-12-05",
                "drill_status": "drilled",
                "evaluator": "",
                "supplies_ok": true,
                "id": 3
            },
            {
                "name": "机械伤害现场处置方案",
                "version": "V1.2",
                "scene": "冲压车间",
                "publish_date": "2025-08-10",
                "drill_date": "2026-03-15",
                "drill_status": "planned",
                "evaluator": "",
                "supplies_ok": true,
                "id": 4
            },
            {
                "name": "触电事故现场处置方案",
                "version": "V1.1",
                "scene": "配电室/车间用电",
                "publish_date": "2025-08-10",
                "drill_date": "2025-09-18",
                "drill_status": "improved",
                "evaluator": "李海峰",
                "supplies_ok": true,
                "id": 5
            },
            {
                "name": "有限空间中毒窒息处置方案",
                "version": "V2.0",
                "scene": "污水池",
                "publish_date": "2025-06-01",
                "drill_date": "2026-04-10",
                "drill_status": "planned",
                "evaluator": "",
                "supplies_ok": false,
                "id": 6
            },
            {
                "name": "高处坠落处置方案",
                "version": "V1.0",
                "scene": "检修作业",
                "publish_date": "2025-09-01",
                "drill_date": "2025-08-20",
                "drill_status": "assessed",
                "evaluator": "王建国",
                "supplies_ok": true,
                "id": 7
            },
            {
                "name": "特种设备事故处置方案",
                "version": "V1.0",
                "scene": "行车/叉车/锅炉",
                "publish_date": "2025-09-01",
                "drill_date": "2025-12-20",
                "drill_status": "drilled",
                "evaluator": "",
                "supplies_ok": true,
                "id": 8
            },
            {
                "name": "食堂燃气泄漏处置方案",
                "version": "V1.1",
                "scene": "员工食堂",
                "publish_date": "2025-10-01",
                "drill_date": "2026-02-25",
                "drill_status": "planned",
                "evaluator": "",
                "supplies_ok": true,
                "id": 9
            },
            {
                "name": "防汛防台应急预案",
                "version": "V2.0",
                "scene": "汛期全厂",
                "publish_date": "2025-05-20",
                "drill_date": "2025-06-15",
                "drill_status": "improved",
                "evaluator": "李海峰",
                "supplies_ok": true,
                "id": 10
            },
            {
                "name": "停电应急处置方案",
                "version": "V1.0",
                "scene": "全厂突发停电",
                "publish_date": "2025-10-01",
                "drill_date": "2025-11-30",
                "drill_status": "drilled",
                "evaluator": "",
                "supplies_ok": true,
                "id": 11
            },
            {
                "name": "群体性突发事件处置方案",
                "version": "V1.0",
                "scene": "全厂治安",
                "publish_date": "2025-11-01",
                "drill_date": "",
                "drill_status": "planned",
                "evaluator": "",
                "supplies_ok": true,
                "id": 12
            }
        ]
    },
    "accident": {
        "key": "accident",
        "name": "事故记录",
        "fields": [
            {
                "key": "no",
                "label": "编号",
                "type": "string"
            },
            {
                "key": "time",
                "label": "发生时间",
                "type": "datetime"
            },
            {
                "key": "location",
                "label": "地点",
                "type": "string"
            },
            {
                "key": "brief",
                "label": "简要经过",
                "type": "text"
            },
            {
                "key": "injured",
                "label": "伤/亡人数",
                "type": "number"
            },
            {
                "key": "loss",
                "label": "直接损失(元)",
                "type": "money"
            },
            {
                "key": "handler",
                "label": "处理人",
                "type": "user"
            },
            {
                "key": "status",
                "label": "状态",
                "type": "enum",
                "options": [
                    {
                        "value": "reported",
                        "label": "已报告",
                        "type": "warning"
                    },
                    {
                        "value": "handling",
                        "label": "处置中",
                        "type": "primary"
                    },
                    {
                        "value": "investigating",
                        "label": "调查中",
                        "type": "info"
                    },
                    {
                        "value": "report_done",
                        "label": "报告已生成",
                        "type": "primary"
                    },
                    {
                        "value": "rectifying",
                        "label": "整改中",
                        "type": "warning"
                    },
                    {
                        "value": "closed",
                        "label": "已闭环",
                        "type": "success"
                    }
                ]
            }
        ],
        "rows": [
            {
                "no": "SG-2026-001",
                "time": "2026-01-03 10:20",
                "location": "冲压车间",
                "brief": "员工手指轻微划伤",
                "injured": 1,
                "loss": 500,
                "handler": "李海峰",
                "status": "closed",
                "id": 1
            },
            {
                "no": "SG-2026-002",
                "time": "2026-01-12 14:35",
                "location": "仓储部月台",
                "brief": "托盘倒塌砸中推车",
                "injured": 0,
                "loss": 1200,
                "handler": "李海峰",
                "status": "report_done",
                "id": 2
            },
            {
                "no": "SG-2026-003",
                "time": "2026-01-20 09:10",
                "location": "生产部配电间",
                "brief": "短路跳闸冒烟",
                "injured": 0,
                "loss": 3000,
                "handler": "张伟",
                "status": "rectifying",
                "id": 3
            },
            {
                "no": "SG-2026-004",
                "time": "2026-02-02 16:00",
                "location": "厂区道路",
                "brief": "叉车与货车刮擦",
                "injured": 0,
                "loss": 2000,
                "handler": "李海峰",
                "status": "investigating",
                "id": 4
            },
            {
                "no": "SG-2026-005",
                "time": "2026-02-10 11:05",
                "location": "食堂",
                "brief": "油锅起火（已扑灭）",
                "injured": 0,
                "loss": 800,
                "handler": "孙丽",
                "status": "handling",
                "id": 5
            },
            {
                "no": "SG-2025-011",
                "time": "2025-12-18 15:40",
                "location": "冲压车间",
                "brief": "物料坠落虚惊事件",
                "injured": 0,
                "loss": 0,
                "handler": "李海峰",
                "status": "closed",
                "id": 6
            },
            {
                "no": "SG-2025-012",
                "time": "2025-12-25 08:50",
                "location": "仓储部",
                "brief": "叉车碰撞货架立柱",
                "injured": 0,
                "loss": 1500,
                "handler": "李海峰",
                "status": "closed",
                "id": 7
            },
            {
                "no": "SG-2026-006",
                "time": "2026-02-20 13:25",
                "location": "生产部检修平台",
                "brief": "高处作业工具坠落",
                "injured": 0,
                "loss": 0,
                "handler": "李海峰",
                "status": "reported",
                "id": 8
            },
            {
                "no": "SG-2025-010",
                "time": "2025-11-30 10:15",
                "location": "污水处理站",
                "brief": "泵体泄漏废水外溢",
                "injured": 0,
                "loss": 600,
                "handler": "王建国",
                "status": "closed",
                "id": 9
            },
            {
                "no": "SG-2025-009",
                "time": "2025-11-08 09:30",
                "location": "锅炉房",
                "brief": "压力表异常报警",
                "injured": 0,
                "loss": 0,
                "handler": "孙丽",
                "status": "closed",
                "id": 10
            },
            {
                "no": "SG-2026-007",
                "time": "2026-03-02 08:05",
                "location": "冲压车间",
                "brief": "员工脚部扭伤",
                "injured": 1,
                "loss": 900,
                "handler": "李海峰",
                "status": "reported",
                "id": 11
            },
            {
                "no": "SG-2025-008",
                "time": "2025-10-15 17:20",
                "location": "仓库",
                "brief": "叉车充电起火（初期扑灭）",
                "injured": 0,
                "loss": 4500,
                "handler": "张伟",
                "status": "closed",
                "id": 12
            }
        ]
    },
    "regulation": {
        "key": "regulation",
        "name": "法规库条目",
        "fields": [
            {
                "key": "name",
                "label": "名称",
                "type": "string"
            },
            {
                "key": "doc_no",
                "label": "文号",
                "type": "string"
            },
            {
                "key": "effect_date",
                "label": "生效日期",
                "type": "date"
            },
            {
                "key": "category",
                "label": "类别",
                "type": "enum",
                "options": [
                    {
                        "value": "law",
                        "label": "法律",
                        "type": "danger"
                    },
                    {
                        "value": "regulation",
                        "label": "法规",
                        "type": "warning"
                    },
                    {
                        "value": "rule",
                        "label": "规章",
                        "type": "primary"
                    },
                    {
                        "value": "standard",
                        "label": "标准",
                        "type": "info"
                    }
                ]
            },
            {
                "key": "applies",
                "label": "适用本厂",
                "type": "bool"
            },
            {
                "key": "has_update",
                "label": "有更新",
                "type": "bool"
            },
            {
                "key": "owner",
                "label": "跟踪人",
                "type": "user"
            }
        ],
        "rows": [
            {
                "name": "中华人民共和国安全生产法",
                "doc_no": "主席令第88号",
                "effect_date": "2021-09-01",
                "category": "law",
                "applies": true,
                "has_update": false,
                "owner": "李海峰",
                "id": 1
            },
            {
                "name": "生产安全事故报告和调查处理条例",
                "doc_no": "国务院令第493号",
                "effect_date": "2007-06-01",
                "category": "regulation",
                "applies": true,
                "has_update": false,
                "owner": "李海峰",
                "id": 2
            },
            {
                "name": "工贸企业有限空间作业安全规定",
                "doc_no": "应急管理部令第13号",
                "effect_date": "2024-01-01",
                "category": "rule",
                "applies": true,
                "has_update": false,
                "owner": "李海峰",
                "id": 3
            },
            {
                "name": "特种作业人员安全技术培训考核管理规定",
                "doc_no": "应急管理部令第80号修订",
                "effect_date": "2024-07-01",
                "category": "rule",
                "applies": true,
                "has_update": true,
                "owner": "李海峰",
                "id": 4
            },
            {
                "name": "危险化学品安全管理条例",
                "doc_no": "国务院令第645号",
                "effect_date": "2013-12-07",
                "category": "regulation",
                "applies": true,
                "has_update": false,
                "owner": "陈志强",
                "id": 5
            },
            {
                "name": "GB/T 33000-2016 企业安全生产标准化基本规范",
                "doc_no": "GB/T 33000-2016",
                "effect_date": "2017-04-01",
                "category": "standard",
                "applies": true,
                "has_update": false,
                "owner": "李海峰",
                "id": 6
            },
            {
                "name": "GB 6441-1986 企业职工伤亡事故分类",
                "doc_no": "GB 6441-1986",
                "effect_date": "1987-02-01",
                "category": "standard",
                "applies": true,
                "has_update": false,
                "owner": "李海峰",
                "id": 7
            },
            {
                "name": "特种设备安全监察条例",
                "doc_no": "国务院令第549号",
                "effect_date": "2009-05-01",
                "category": "regulation",
                "applies": true,
                "has_update": false,
                "owner": "赵国栋",
                "id": 8
            },
            {
                "name": "工贸企业重大事故隐患判定标准",
                "doc_no": "应急管理部令第10号",
                "effect_date": "2023-05-15",
                "category": "rule",
                "applies": true,
                "has_update": false,
                "owner": "李海峰",
                "id": 9
            },
            {
                "name": "生产经营单位安全培训规定",
                "doc_no": "原安监总局令第3号",
                "effect_date": "2006-03-01",
                "category": "rule",
                "applies": true,
                "has_update": true,
                "owner": "李海峰",
                "id": 10
            },
            {
                "name": "工伤保险条例",
                "doc_no": "国务院令第586号",
                "effect_date": "2011-01-01",
                "category": "regulation",
                "applies": true,
                "has_update": false,
                "owner": "孙丽",
                "id": 11
            },
            {
                "name": "GB 30871-2022 危险化学品企业特殊作业安全规范",
                "doc_no": "GB 30871-2022",
                "effect_date": "2023-03-01",
                "category": "standard",
                "applies": false,
                "has_update": false,
                "owner": "李海峰",
                "id": 12
            }
        ]
    },
    "duty": {
        "key": "duty",
        "name": "全员责任制台账",
        "fields": [
            {
                "key": "post",
                "label": "岗位",
                "type": "string"
            },
            {
                "key": "person",
                "label": "责任人",
                "type": "user"
            },
            {
                "key": "dept",
                "label": "部门",
                "type": "dept"
            },
            {
                "key": "duty_text",
                "label": "安全职责摘要",
                "type": "text"
            },
            {
                "key": "standard",
                "label": "考核标准",
                "type": "text"
            },
            {
                "key": "score",
                "label": "考核得分",
                "type": "number"
            },
            {
                "key": "reward",
                "label": "奖惩记录",
                "type": "text"
            },
            {
                "key": "status",
                "label": "公示状态",
                "type": "enum",
                "options": [
                    {
                        "value": "public",
                        "label": "公示中",
                        "type": "success"
                    },
                    {
                        "value": "archived",
                        "label": "已归档",
                        "type": "info"
                    }
                ]
            }
        ],
        "rows": [
            {
                "post": "厂长",
                "person": "张伟",
                "dept": "综合办公室",
                "duty_text": "安全生产第一责任人，签批关键节点",
                "standard": "季度专项排查≥4次",
                "score": 96,
                "reward": "2025年度安全先进",
                "status": "public",
                "id": 1
            },
            {
                "post": "安全管理员",
                "person": "李海峰",
                "dept": "综合办公室",
                "duty_text": "全局安全编辑、隐患定级与督办",
                "standard": "闭环率≥95%",
                "score": 93,
                "reward": "-",
                "status": "public",
                "id": 2
            },
            {
                "post": "生产部部长",
                "person": "王建国",
                "dept": "生产部",
                "duty_text": "本部门指派整改、督办、验收",
                "standard": "超期隐患为0",
                "score": 90,
                "reward": "季度奖励500元",
                "status": "public",
                "id": 3
            },
            {
                "post": "冲压班组长",
                "person": "刘晓燕",
                "dept": "生产部",
                "duty_text": "班组日常排查执行、随手拍上报",
                "standard": "排查完成率100%",
                "score": 88,
                "reward": "-",
                "status": "public",
                "id": 4
            },
            {
                "post": "仓储管理员",
                "person": "陈志强",
                "dept": "仓储部",
                "duty_text": "仓储区域风险管控措施落实",
                "standard": "漏检0次",
                "score": 82,
                "reward": "漏检1次通报",
                "status": "public",
                "id": 5
            },
            {
                "post": "验收人",
                "person": "吴桂英",
                "dept": "生产部",
                "duty_text": "隐患独立验收、复拍核验",
                "standard": "验收及时率≥98%",
                "score": 94,
                "reward": "-",
                "status": "public",
                "id": 6
            },
            {
                "post": "设备管理员",
                "person": "赵国栋",
                "dept": "生产部",
                "duty_text": "设备台账与维保、特种设备日周月",
                "standard": "维保按期率100%",
                "score": 89,
                "reward": "-",
                "status": "public",
                "id": 7
            },
            {
                "post": "后勤主管",
                "person": "孙丽",
                "dept": "综合办公室",
                "duty_text": "办公区消防与食堂燃气安全",
                "standard": "月检按时完成",
                "score": 91,
                "reward": "-",
                "status": "public",
                "id": 8
            },
            {
                "post": "电工",
                "person": "赵国栋",
                "dept": "生产部",
                "duty_text": "持证作业、临时用电规范",
                "standard": "违章0次",
                "score": 92,
                "reward": "-",
                "status": "archived",
                "id": 9
            },
            {
                "post": "叉车司机",
                "person": "陈志强",
                "dept": "仓储部",
                "duty_text": "持证驾驶、限速礼让",
                "standard": "事故0起",
                "score": 78,
                "reward": "刮擦事故考核200元",
                "status": "archived",
                "id": 10
            },
            {
                "post": "污水处理工",
                "person": "王建国",
                "dept": "生产部",
                "duty_text": "有限空间作业规范执行",
                "standard": "作业票齐全",
                "score": 90,
                "reward": "-",
                "status": "archived",
                "id": 11
            },
            {
                "post": "食堂厨师",
                "person": "孙丽",
                "dept": "综合办公室",
                "duty_text": "燃气先关阀后点火",
                "standard": "隐患0起",
                "score": 87,
                "reward": "-",
                "status": "public",
                "id": 12
            }
        ]
    }
};
export const users = [
    {
        "user_id": 1,
        "display_name": "张伟",
        "level": "super_admin",
        "primary_dept_id": 3,
        "dept_ids": [
            3
        ]
    },
    {
        "user_id": 2,
        "display_name": "李海峰",
        "level": "admin",
        "primary_dept_id": 3,
        "dept_ids": [
            3
        ]
    },
    {
        "user_id": 3,
        "display_name": "王建国",
        "level": "admin",
        "primary_dept_id": 1,
        "dept_ids": [
            1
        ]
    },
    {
        "user_id": 4,
        "display_name": "刘晓燕",
        "level": "employee",
        "primary_dept_id": 1,
        "dept_ids": [
            1
        ]
    },
    {
        "user_id": 5,
        "display_name": "陈志强",
        "level": "employee",
        "primary_dept_id": 2,
        "dept_ids": [
            2
        ]
    },
    {
        "user_id": 6,
        "display_name": "吴桂英",
        "level": "admin",
        "primary_dept_id": 1,
        "dept_ids": [
            1
        ]
    },
    {
        "user_id": 7,
        "display_name": "赵国栋",
        "level": "admin",
        "primary_dept_id": 1,
        "dept_ids": [
            1
        ]
    },
    {
        "user_id": 8,
        "display_name": "孙丽",
        "level": "employee",
        "primary_dept_id": 3,
        "dept_ids": [
            3
        ]
    }
];
export const depts = [
    {
        "id": 1,
        "name": "生产部"
    },
    {
        "id": 2,
        "name": "仓储部"
    },
    {
        "id": 3,
        "name": "综合办公室"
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
