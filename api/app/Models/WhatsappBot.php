<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WhatsappBot extends Model
{
    protected $fillable = ['user_id', 'enabled', 'timezone', 'business_hours', 'welcome_text', 'fallback_text', 'away_text', 'handoff_keywords', 'handoff_text', 'handoff_minutes'];

    protected $casts = ['enabled' => 'boolean', 'business_hours' => 'array', 'handoff_keywords' => 'array'];
}
