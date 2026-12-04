<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProviderRequestFile extends Model
{
    protected $fillable = ['name', 'path', 'size'];

    protected $hidden = ['path'];
}
