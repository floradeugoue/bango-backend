<?php

namespace App\Models\Support;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ContactMessage extends Model
{
    use HasFactory;

    protected $fillable = [
        'topic',
        'name',
        'email',
        'message',
        'locale',
        'recipient_email',
        'ip_address',
        'user_agent',
    ];
}
