<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = ['company_cert_profiles', 'company_cert_applications'];

    public function up(): void
    {
        foreach (self::TABLES as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->string('legal_representative', 64)->nullable()->after('register_address')->comment('法定代表人');
                $table->string('business_address', 512)->nullable()->after('industry')->comment('经营地址');
            });
        }

        foreach (self::TABLES as $tableName) {
            DB::table($tableName)
                ->where(function ($query) {
                    $query->whereNotNull('area')->where('area', '!=', '')
                        ->orWhere(function ($inner) {
                            $inner->whereNotNull('detail_address')->where('detail_address', '!=', '');
                        });
                })
                ->orderBy('id')
                ->chunkById(200, function ($rows) use ($tableName) {
                    foreach ($rows as $row) {
                        $parts = array_values(array_filter([
                            is_string($row->area ?? null) ? trim($row->area) : '',
                            is_string($row->detail_address ?? null) ? trim($row->detail_address) : '',
                        ], fn (string $part) => $part !== ''));

                        if ($parts === []) {
                            continue;
                        }

                        DB::table($tableName)
                            ->where('id', $row->id)
                            ->update(['business_address' => implode(' ', $parts)]);
                    }
                });
        }

        foreach (self::TABLES as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->dropColumn(['area', 'detail_address', 'coordinate']);
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->string('area', 128)->nullable()->after('register_address')->comment('所属区域');
                $table->string('detail_address', 255)->nullable()->after('area')->comment('详细地址');
                $table->string('coordinate', 64)->nullable()->after('legal_phone')->comment('坐标（lng,lat）');
            });
        }

        foreach (self::TABLES as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->dropColumn(['legal_representative', 'business_address']);
            });
        }
    }
};
