<?php

namespace App\Models\Geo;

use App\Models\Listing\Listing;
use App\Models\User;
use Database\Factories\Geo\NeighbourhoodFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Neighbourhood extends Model
{
    /** @use HasFactory<NeighbourhoodFactory> */
    use HasFactory;

    protected $fillable = [
        'city_id',
        'name',
        'slug',
        'lat',
        'lng',
        'is_active',
        'is_ignored',
        'status',
        'source',
        'submitted_by_user_id',
        'osm_id',
        'listings_count',
        'users_count',
    ];

    protected $hidden = [
        'submitted_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'is_ignored' => 'boolean',
            'lat' => 'float',
            'lng' => 'float',
            'listings_count' => 'integer',
            'users_count' => 'integer',
        ];
    }

    public function submittedByUser()
    {
        return $this->belongsTo(User::class, 'submitted_by_user_id');
    }

    public function isVerified(): bool
    {
        return $this->status === 'verified';
    }

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    public function getUsersCountAttribute(): int
    {
        return (int) ($this->attributes['users_count'] ?? 0);
    }

    public function getListingsCountAttribute(): int
    {
        return (int) ($this->attributes['listings_count'] ?? 0);
    }

    public function city()
    {
        return $this->belongsTo(City::class);
    }

    public function users()
    {
        return $this->hasMany(User::class);
    }

    public function listings()
    {
        return $this->hasMany(Listing::class, 'neighbourhood', 'name');
    }
}
