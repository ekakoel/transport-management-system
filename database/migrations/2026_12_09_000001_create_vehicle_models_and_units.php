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
            $table->unsignedBigInteger('id')->primary();
            $table->string('name', 150);
            $table->unsignedSmallInteger('capacity')->default(4);
            $table->string('status', 30)->default('Available');
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        DB::table('vehicle_models')->insertUsing(
            ['id', 'name', 'capacity', 'status', 'notes', 'created_at', 'updated_at'],
            DB::table('vehicles')->select('id', 'name', 'capacity', 'status', 'notes', 'created_at', 'updated_at')
        );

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
            $plate = strtoupper(trim($service->plate_number));
            $normalized = preg_replace('/\s+/', '', $plate);
            if ($normalized === '') continue;

            $unit = DB::table('vehicle_units')->where('plate_number_normalized', $normalized)->first();
            if (! $unit) {
                $modelExists = DB::table('vehicle_models')->where('id', $service->vehicle_id)->exists();
                if (! $modelExists) continue;
                DB::table('vehicle_units')->insert([
                    'vehicle_model_id' => $service->vehicle_id,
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

        DB::statement('UPDATE transport_services SET vehicle_model_id = vehicle_id');
        DB::statement("UPDATE transport_services ts INNER JOIN vehicle_units vu ON vu.plate_number_normalized = UPPER(REPLACE(TRIM(ts.plate_number), ' ', '')) AND vu.vehicle_model_id = ts.vehicle_id SET ts.vehicle_unit_id = vu.id WHERE ts.plate_number IS NOT NULL AND ts.plate_number <> ''");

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
        Schema::dropIfExists('vehicle_models');
    }
};
