<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class Vehicle extends Model {
 protected $fillable=['name','capacity','status','notes'];
 public function services(){return $this->hasMany(TransportService::class);}
 public function vehicleModel(){return $this->belongsTo(VehicleModel::class, 'id', 'legacy_vehicle_id');}
}