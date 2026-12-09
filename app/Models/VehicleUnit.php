<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class VehicleUnit extends Model
{
    protected $fillable = ['vehicle_model_id', 'plate_number', 'plate_number_normalized', 'status'];

    public function vehicleModel()
    {
        return $this->belongsTo(VehicleModel::class, 'vehicle_model_id');
    }

    public function services()
    {
        return $this->hasMany(TransportService::class, 'vehicle_unit_id');
    }

    public static function resolveForModel(int $modelId, string $plateNumber): self
    {
        $plate = strtoupper(trim($plateNumber));
        $normalized = strtoupper(preg_replace('/\s+/', '', $plate));
        if ($normalized === '') {
            throw ValidationException::withMessages(['plate_number' => 'Nomor polisi wajib diisi.']);
        }

        $unit = static::where('plate_number_normalized', $normalized)->first();

        if ($unit && (int) $unit->vehicle_model_id !== $modelId) {
            throw ValidationException::withMessages([
                'plate_number' => 'Nomor polisi tersebut sudah terdaftar pada model kendaraan lain.',
            ]);
        }

        if ($unit && $unit->status !== 'Available') {
            throw ValidationException::withMessages([
                'plate_number' => 'Unit kendaraan ini sedang ' . strtolower($unit->status) . ' dan tidak dapat ditugaskan.',
            ]);
        }

        return $unit ?: static::create([
            'vehicle_model_id' => $modelId,
            'plate_number' => $plate,
            'plate_number_normalized' => $normalized,
            'status' => 'Available',
        ]);
    }
}
