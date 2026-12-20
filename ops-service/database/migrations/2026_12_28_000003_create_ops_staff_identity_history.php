<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * R18 第二包补丁（RT1 补测）：换下来的证件留在历史里。
 *   - 历史里的证件不能再登记给别的（没离职的）员工（Identity::assertFree）；
 *   - 对照表 past 字段带上每个账号以前的证件，两人审核时「现在的 + 以前的」有一个相同就当同一个人。
 * 回填：已通过的 staff.identity 单里登记过、但已不是这位员工当前证件的摘要，记成历史。
 * 回填不到的：命令行引导登记（不留单子）后又在界面上换掉的第一张证件（见交接单「过渡期」）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ops_staff_identity_history', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('staff_id')->index();
            $t->char('digest', 64)->index();
            $t->string('hint', 40)->nullable();
            $t->unsignedBigInteger('change_id')->nullable();   // 换掉它的那张变更单
            $t->string('source', 16);                           // change | backfill
            $t->timestamp('retired_at')->nullable();
            $t->timestamps();
            $t->unique(['staff_id', 'digest']);
        });
        if (! Schema::hasColumn('ops_staff', 'identity_digest')) {
            return;
        }
        $current = DB::table('ops_staff')->pluck('identity_digest', 'id');
        foreach (DB::table('ops_role_changes')->where('kind', 'staff.identity')->where('status', 'approved')->orderBy('id')->get() as $c) {
            $p = json_decode((string) $c->payload, true);
            $d = is_array($p) ? (string) ($p['digest'] ?? '') : '';
            $sid = (int) $c->subject_id;
            if ($d === '' || $sid <= 0 || ($current[$sid] ?? null) === $d) {
                continue;
            }
            DB::table('ops_staff_identity_history')->insertOrIgnore(['staff_id' => $sid, 'digest' => $d, 'hint' => $p['hint'] ?? null, 'change_id' => null,
                'source' => 'backfill', 'retired_at' => $c->reviewed_at ?? $c->updated_at, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ops_staff_identity_history');
    }
};
