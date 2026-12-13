<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InstagramAccountInsight extends Model
{
    protected $fillable = ['start_date', 'end_date', 'metric', 'aggregation', 'instagram_account_id', 'instagram_user_id', 'provider'];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['synced_at' => 'immutable_datetime', 'value' => 'integer'];
    }
}
