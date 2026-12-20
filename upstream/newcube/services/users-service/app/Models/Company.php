<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Company extends Model
{
    protected $fillable = [
        'name',
    ];

    /**
     * @return HasMany<UserCompany, $this>
     */
    public function userCompanies(): HasMany
    {
        return $this->hasMany(UserCompany::class, 'company_id', 'id');
    }
}
