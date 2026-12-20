<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HsScope extends Model
{
    protected $table = 'hs_scopes';

    protected $guarded = [];

    protected $casts = ['system_id' => 'int', 'enabled' => 'bool'];

    /** 支持的 scope 清单（内部 SDK 接口按此逐请求校验）。标「签名已定」的：base-kit PlatformClient 有方法，控制面暂回 501，第 4 批 b 接实现 */
    public const KNOWN = [
        'platform.users.read' => '读企业成员（选人、显示姓名）',
        'platform.org.read' => '读部门树',
        'platform.perms.read' => '解析当前用户在本系统的权限点与数据范围',
        'platform.messages.send' => '发站内信（PlatformClient::notify，签名已定）',
        'platform.workflow.start' => '发起平台审批（PlatformClient::startApproval，签名已定）',
        'platform.workflow.tasks' => '读 / 处理审批待办（PlatformClient::myTasks / actTask，签名已定）',
        'platform.forms.read' => '读平台表单数据（待定）',
        'platform.forms.write' => '写平台表单数据（待定）',
    ];

    /** 签名已定、实现未接的 scope（控制面回 501；工作台 scope 页显示「即将开通」） */
    public const PENDING = ['platform.messages.send', 'platform.workflow.start', 'platform.workflow.tasks', 'platform.forms.read', 'platform.forms.write'];

    /** 新系统默认开的 scope */
    public const DEFAULT_ENABLED = ['platform.users.read', 'platform.org.read', 'platform.perms.read'];
}
