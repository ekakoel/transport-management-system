<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VehicleModel extends Model
{
    protected $table = 'vehicle_models';
    protected $fillable = ['id', 'name', 'capacity', 'status', 'notes'];

    public function units()
    {
        return $this->hasMany(VehicleUnit::class, 'vehicle_model_id');
    }
}
