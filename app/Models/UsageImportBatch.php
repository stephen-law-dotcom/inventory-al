<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UsageImportBatch extends Model
{
    public const MODE_OPERATIONAL = 'operational';

    public const MODE_HISTORY = 'history';

    protected $guarded = [];

    protected $casts = [
        'total_quantity' => 'float',
        'completed_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function usageLogs()
    {
        return $this->hasMany(UsageLog::class);
    }
}
