<?php

namespace App\SiteDelegate\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 代建发起的「确认发布」申请（site_delegate_publish_requests）。客户批准 = 以客户身份发布当时的草稿。
 *
 * @property int $id
 * @property string $request_no
 * @property int $grant_id
 * @property int $company_id
 * @property string $status
 * @property int $site_revision
 */
class DelegatePublishRequest extends Model
{
    protected $table = 'site_delegate_publish_requests';

    protected $guarded = ['id'];

    protected $casts = [
        'grant_id' => 'integer',
        'company_id' => 'integer',
        'site_id' => 'integer',
        'partner_subject_id' => 'integer',
        'requested_by' => 'integer',
        'site_revision' => 'integer',
        'decided_by' => 'integer',
        'result_version' => 'integer',
        'decided_at' => 'datetime',
    ];
}
