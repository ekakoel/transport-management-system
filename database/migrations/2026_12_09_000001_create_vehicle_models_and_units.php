<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vehicle_models', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('legacy_vehicle_id')->unique();
            $table->string('name', 150);
            $table->unsignedSmallInteger('capacity')->default(4);
            $table->string('status', 30)->default('Available');
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->foreign('legacy_vehicle_id')->references('id')->on('vehicles');
        });

        Schema::create('vehicle_model_legacy_map', function (Blueprint $table) {
            $table->unsignedBigInteger('legacy_vehicle_id')->primary();
            $table->unsignedBigInteger('vehicle_model_id');
            $table->foreign('legacy_vehicle_id')->references('id')->on('vehicles');
            $table->foreign('vehicle_model_id')->references('id')->on('vehicle_models');
            $table->index('vehicle_model_id', 'vehicle_model_legacy_model_index');
        });

        $modelMap = [];
        $modelStatuses = [];
        $statusPriority = ['Inactive' => 0, 'Assigned' => 1, 'Maintenance' => 2, 'Available' => 3];
        $legacyVehicles = DB::table('vehicles')->orderBy('id')->get();
        foreach ($legacyVehicles as $legacyVehicle) {
            $normalizedName = strtoupper(preg_replace('/\s+/', ' ', trim($legacyVehicle->name)));
            $key = $normalizedName;

            if (! isset($modelMap[$key])) {
                $modelMap[$key] = DB::table('vehicle_models')->insertGetId([
                    'legacy_vehicle_id' => $legacyVehicle->id,
                    'name' => trim($legacyVehicle->name),
                    'capacity' => $legacyVehicle->capacity,
                    'status' => $legacyVehicle->status,
                    'notes' => $legacyVehicle->notes,
                    'created_at' => $legacyVehicle->created_at,
                    'updated_at' => $legacyVehicle->updated_at,
                ]);
                $modelStatuses[$key] = $legacyVehicle->status;
            } elseif (($statusPriority[$legacyVehicle->status] ?? 0) > ($statusPriority[$modelStatuses[$key]] ?? 0)) {
                $modelStatuses[$key] = $legacyVehicle->status;
                DB::table('vehicle_models')->where('id', $modelMap[$key])->update(['status' => $legacyVehicle->status]);
            }

            DB::table('vehicle_model_legacy_map')->insert([
                'legacy_vehicle_id' => $legacyVehicle->id,
                'vehicle_model_id' => $modelMap[$key],
            ]);
        }

        Schema::create('vehicle_units', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('vehicle_model_id');
            $table->string('plate_number', 30);
            $table->string('plate_number_normalized', 30)->unique('vehicle_units_plate_normalized_unique');
            $table->string('status', 30)->default('Available');
            $table->timestamps();
            $table->foreign('vehicle_model_id')->references('id')->on('vehicle_models');
            $table->index('vehicle_model_id', 'vehicle_units_model_index');
        });

        $services = DB::table('transport_services')
            ->whereNotNull('plate_number')->where('plate_number', '<>', '')
            ->orderBy('id')->get(['vehicle_id', 'plate_number']);

        foreach ($services as $service) {
            $modelId = DB::table('vehicle_model_legacy_map')
                ->where('legacy_vehicle_id', $service->vehicle_id)
                ->value('vehicle_model_id');
            if (! $modelId) continue;

            $plate = strtoupper(trim($service->plate_number));
            $normalized = preg_replace('/\s+/', '', $plate);
            if ($normalized === '') continue;

            $existingUnit = DB::table('vehicle_units')
                ->where('plate_number_normalized', $normalized)
                ->first();

            if (! $existingUnit) {
                DB::table('vehicle_units')->insert([
                    'vehicle_model_id' => $modelId,
                    'plate_number' => $plate,
                    'plate_number_normalized' => $normalized,
                    'status' => 'Available',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        Schema::table('transport_services', function (Blueprint $table) {
            $table->unsignedBigInteger('vehicle_model_id')->nullable()->after('vehicle_id');
            $table->unsignedBigInteger('vehicle_unit_id')->nullable()->after('vehicle_model_id');
            $table->index('vehicle_unit_id', 'services_vehicle_unit_index');
            $table->foreign('vehicle_model_id')->references('id')->on('vehicle_models');
            $table->foreign('vehicle_unit_id')->references('id')->on('vehicle_units');
        });

        DB::statement('UPDATE transport_services ts INNER JOIN vehicle_model_legacy_map lm ON lm.legacy_vehicle_id = ts.vehicle_id SET ts.vehicle_model_id = lm.vehicle_model_id');
        DB::statement("UPDATE transport_services ts INNER JOIN vehicle_units vu ON vu.plate_number_normalized = UPPER(REPLACE(TRIM(ts.plate_number), ' ', '')) AND vu.vehicle_model_id = ts.vehicle_model_id SET ts.vehicle_unit_id = vu.id WHERE ts.plate_number IS NOT NULL AND ts.plate_number <> ''");

        if (Schema::hasColumn('vehicles', 'ownership_type')) {
            Schema::table('vehicles', function (Blueprint $table) {
                $table->dropColumn('ownership_type');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('vehicles', 'ownership_type')) {
            Schema::table('vehicles', function (Blueprint $table) {
                $table->string('ownership_type', 20)->default('Company');
            });
        }

        Schema::table('transport_services', function (Blueprint $table) {
            $table->dropForeign(['vehicle_unit_id']);
            $table->dropForeign(['vehicle_model_id']);
            $table->dropIndex('services_vehicle_unit_index');
            $table->dropColumn(['vehicle_model_id', 'vehicle_unit_id']);
        });
        Schema::dropIfExists('vehicle_units');
        Schema::dropIfExists('vehicle_model_legacy_map');
        Schema::dropIfExists('vehicle_models');
    }
};
