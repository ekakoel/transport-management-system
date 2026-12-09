<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TransportService extends Model
{
    protected $fillable = [
        'service_code',
        'customer_name',
        'customer_phone',
        'guest_count',
        'reservation_id',
        'service_type_id',
        'service_date',
        'service_end_date',
        'plate_number',
        'start_time',
        'end_time',
        'notes',
        'driver_id',
        'vehicle_id',
        'vehicle_model_id',
        'vehicle_unit_id',
        'status',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'service_date' => 'date',
            'service_end_date' => 'date',
            'guest_count' => 'integer',
        ];
    }

    public function isPast(): bool
    {
        $endDate = $this->service_end_date ?? $this->service_date;

        return $endDate !== null
            && now('Asia/Makassar')->toDateString() > $endDate->format('Y-m-d');
    }

    public function isLocked(): bool
    {
        $endDate = $this->service_end_date ?? $this->service_date;

        return $endDate === null
            || $this->isPast()
            || in_array($this->status, ['Completed', 'Cancelled', 'Expired'], true);
    }

    public function reservation()
    {
        return $this->hasOne(Reservation::class, 'transport_service_id');
    }

    public function guests()
    {
        return $this->hasMany(ServiceGuest::class, 'transport_service_id');
    }

    public function driver()
    {
        return $this->belongsTo(Driver::class);
    }

    public function vehicle()
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function vehicleModel()
    {
        return $this->belongsTo(VehicleModel::class, 'vehicle_model_id');
    }

    public function vehicleUnit()
    {
        return $this->belongsTo(VehicleUnit::class, 'vehicle_unit_id');
    }

    public function serviceType()
    {
        return $this->belongsTo(ServiceType::class);
    }

    public function stops()
    {
        return $this->hasMany(
            ItineraryStop::class,
            'transport_service_id',
            'id'
        )->orderBy('sort_order');
    }

    public function spk()
    {
        return $this->hasOne(Spk::class, 'transport_service_id', 'id');
    }
}
