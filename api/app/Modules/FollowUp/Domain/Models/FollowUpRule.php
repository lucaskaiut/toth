<?php

namespace App\Modules\FollowUp\Domain\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FollowUpRule extends Model
{
    protected $fillable = [
        'company_id',
        'name',
        'delay_hours',
        'template_name',
        'template_language',
        'message_content',
        'is_active',
        'position',
    ];

    protected function casts(): array
    {
        return [
            'delay_hours' => 'integer',
            'is_active' => 'boolean',
            'position' => 'integer',
        ];
    }

    public function schedules(): HasMany
    {
        return $this->hasMany(FollowUpSchedule::class);
    }
}
