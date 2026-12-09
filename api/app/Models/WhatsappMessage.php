<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WhatsappMessage extends Model
{
    protected $fillable = ['user_id', 'whatsapp_contact_id', 'author', 'body'];
}
