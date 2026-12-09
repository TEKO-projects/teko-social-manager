<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WhatsappContact extends Model
{
    protected $fillable = ['user_id', 'wa_id', 'name', 'last_inbound_at', 'welcomed_at', 'last_away_at', 'paused_until', 'handoff_at', 'fallback_count'];

    protected $casts = ['last_inbound_at' => 'datetime', 'welcomed_at' => 'datetime', 'last_away_at' => 'datetime', 'paused_until' => 'datetime', 'handoff_at' => 'datetime'];
}
