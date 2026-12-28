<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class CrmCustomer extends Model
{
    use HasFactory;

    protected $fillable = ['display_name', 'phone', 'email', 'country', 'preferred_language'];

    protected $hidden = ['phone', 'email', 'client_id', 'creation_fingerprint'];

    protected function casts(): array
    {
        return ['phone' => 'encrypted', 'email' => 'encrypted', 'creation_fingerprint' => 'encrypted', 'archived_at' => 'immutable_datetime'];
    }

    public function sources(): HasMany
    {
        return $this->hasMany(CrmCustomerSource::class);
    }
}
