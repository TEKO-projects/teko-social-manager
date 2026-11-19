<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

class ScheduledPost extends Model
{
    protected $fillable = [
        'platform',
        'type',
        'caption',
        'media_urls',
        'scheduled_at',
        'status',
        'error_message',
        'meta_post_id',
        'ig_token',
        'ig_user_id',
        'fb_token',
        'fb_page_id',
        'campaign_id',
        'feed_position',
        'attempts',
        'retry_at',
    ];

    protected $casts = [
        'media_urls' => 'array',
        'scheduled_at' => 'datetime',
        'retry_at' => 'datetime',
    ];

    protected $hidden = [
        'ig_token',
        'fb_token',
    ];

    /** Guarda siempre en la zona de la app: una fecha con desfase (ej. -04:00) no debe perder sus horas. */
    protected function scheduledAt(): Attribute
    {
        return Attribute::make(
            set: fn ($value) => $value ? Carbon::parse($value)->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s') : null,
        );
    }
}
