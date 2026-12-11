<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;

class Branch extends Model
{
    use HasFactory;

    protected $table = 'branch';

    protected $fillable = [
        'company_id',
        'branch_name',
        'number',
        'is_deleted',
    ];

    protected $casts = [
        'is_deleted' => 'boolean',
    ];

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * Only active (not deleted) branches — this is what index()/show()
     * should use by default so deleted branches disappear from lists.
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_deleted', 0);
    }

    /**
     * Only soft-deleted branches — used for the "Trash" view.
     */
    public function scopeOnlyDeleted(Builder $query): Builder
    {
        return $query->where('is_deleted', 1);
    }
}