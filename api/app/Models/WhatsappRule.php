<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WhatsappRule extends Model
{
    protected $fillable = ['user_id', 'name', 'enabled', 'keywords', 'reply_text', 'buttons', 'media_url', 'position'];

    protected $casts = ['enabled' => 'boolean', 'keywords' => 'array', 'buttons' => 'array'];
}
