<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VehicleModel extends Model
{
    protected $table = 'vehicle_models';
    protected $fillable = ['legacy_vehicle_id', 'name', 'capacity', 'status', 'notes'];

    public function units()
    {
        return $this->hasMany(VehicleUnit::class, 'vehicle_model_id');
    }

    public function services()
    {
        return $this->hasMany(TransportService::class, 'vehicle_model_id');
    }

    public function legacyVehicle()
    {
        return $this->belongsTo(Vehicle::class, 'legacy_vehicle_id');
    }
}
