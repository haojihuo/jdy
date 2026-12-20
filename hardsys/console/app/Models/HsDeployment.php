<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HsDeployment extends Model
{
    protected $table = 'hs_deployments';

    protected $guarded = [];

    protected $casts = [
        'system_id' => 'int',
        'cpus' => 'float',
        'memory_mb' => 'int',
        'pids_limit' => 'int',
        'instances' => 'int',
        'concurrency' => 'int',
        'sandbox_id' => 'int',
        'created_by' => 'int',
        'deployed_at' => 'datetime',
    ];

    public function system(): BelongsTo
    {
        return $this->belongsTo(HsSystem::class, 'system_id');
    }

    public function sandbox(): BelongsTo
    {
        return $this->belongsTo(HsSandbox::class, 'sandbox_id');
    }

    public function appendLog(string $line): void
    {
        $this->log = rtrim((string) $this->log)."\n[".now()->format('H:i:s').'] '.$line;
        $this->save();
    }
}
