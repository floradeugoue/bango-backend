<?php

namespace App\Models\Support;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ContactRequest extends Model
{
    use HasFactory;

    protected $fillable = [
        'type',
        'name',
        'contact',
        'city',
        'neighbourhood',
        'units_count',
        'links',
        'message',
        'locale',
        'consent',
        'ip_address',
        'user_agent',
    ];

    protected function casts(): array
    {
        return [
            'units_count' => 'integer',
            'links' => 'array',
            'consent' => 'boolean',
        ];
    }
}
