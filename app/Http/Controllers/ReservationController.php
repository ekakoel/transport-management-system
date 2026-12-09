<?php

namespace App\Http\Controllers;

use App\Models\Driver;
use App\Models\EmergencyContact;
use App\Models\Reservation;
use App\Models\ServiceType;
use App\Models\Spk;
use App\Models\TransportService;
use App\Models\Vehicle;
use App\Models\VehicleModel;
use App\Models\VehicleUnit;
use App\Support\ScheduleConflict;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ReservationController extends Controller
{
    public function index(Request $request)
    {
        $today = now('Asia/Makassar')->toDateString();
        $query = Reservation::with(['requester', 'serviceType']);
        if ($request->filled('status')) $query->where('status', $request->string('status')->toString());
        if ($request->filled('q')) {
            $term = $request->string('q')->toString();
            $query->where(function ($q) use ($term) {
                $q->where('reservation_number', 'like', "%{$term}%")
                  ->orWhere('order_number', 'like', "%{$term}%")
                  ->orWhere('customer_name', 'like', "%{$term}%")
                  ->orWhereHas('requester', fn ($u) => $u->where('name', 'like', "%{$term}%"));
            });
        }
        $reservations = $query
            ->where('user_id', $request->user()->id)
            ->orderByRaw('CASE WHEN service_date >= ? THEN 0 ELSE 1 END', [$today])
            ->orderByRaw('CASE WHEN service_date >= ? THEN service_date END ASC', [$today])
            ->orderByRaw('CASE WHEN service_date < ? THEN service_date END DESC', [$today])
            ->paginate(15)
            ->withQueryString();
        $pendingReservation = Reservation::whereDate('service_date',">=", $today)
            ->where('user_id', $request->user()->id)
            ->whereIn('status', ['Pending'])
            ->get();
        $approvedReservation = Reservation::whereDate('service_date',">=", $today)
            ->where('user_id', $request->user()->id)
            ->whereIn('status', ['Approved'])
            ->get();
        $rejectedReservation = Reservation::whereDate('service_date',">=", $today)
            ->where('user_id', $request->user()->id)
            ->whereIn('status', ['Rejected'])
            ->get();
        return view('reservations.index', compact(
            'reservations',
            'pendingReservation',
            'approvedReservation',
            'rejectedReservation',
            'today'
        ));
    }

    public function create()
    {
        return view('reservations.create', [
            'types' => ServiceType::where('is_active', 1)->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'service_type_id' => ['required', 'exists:service_types,id'],
            'customer_name' => ['required', 'string', 'max:150'],
            'order_number' => ['nullable', 'string', 'max:100'],
            'guest_count' => ['required', 'integer', 'min:1', 'max:100'],
            'guests' => ['nullable', 'array', 'max:100'],
            'guests.*.name' => ['nullable', 'required_with:guests.*.gender', 'string', 'max:150'],
            'guests.*.gender' => ['nullable', 'required_with:guests.*.name', Rule::in(['Male', 'Female'])],
            'guests.*.age_category' => ['nullable', 'required_with:guests.*.name', Rule::in(['Adult', 'Children'])],
            'guests.*.phone' => ['nullable', 'string', 'max:40'],
            'service_date' => ['required', 'date', 'after_or_equal:today'],
            'service_end_date' => ['required', 'date', 'after_or_equal:service_date'],
            'itinerary_stops' => ['required', 'array', 'min:1', 'max:40'],
            'itinerary_stops.*.name' => ['required', 'string', 'max:150'],
            'itinerary_stops.*.visit_time' => ['required', 'date_format:H:i'],
            'itinerary_stops.*.note' => ['nullable', 'string', 'max:500'],
            'itinerary_stops.*.google_maps_url' => ['required', 'url', 'max:500', 'regex:#^https?://(maps\.app\.goo\.gl|goo\.gl|www\.google\.com|maps\.google\.com)/#i'],
            'notes' => ['nullable', 'string', 'max:3000'],
        ]);

        $guests = array_values(array_filter($data['guests'] ?? [], fn ($guest) => !empty($guest['name'])));
        unset($data['guests']);

        $itineraryStops = array_values(array_filter($data['itinerary_stops'] ?? [], fn ($stop) => !empty($stop['name'])));
        unset($data['itinerary_stops']);
        $data['itinerary'] = $itineraryStops;

        $reservation = DB::transaction(function () use ($data, $guests, $request) {
            $reservation = Reservation::create($data + [
                'reservation_number' => 'RSV-' . now('Asia/Makassar')->format('ymd') . '-' . Str::upper(Str::random(6)),
                'user_id' => $request->user()->id,
                'status' => 'Pending',
            ]);

            foreach ($guests as $guest) {
                $reservation->guests()->create($guest);
            }

            return $reservation;
        });

        return redirect()->route('reservations.show', $reservation)
            ->with('success', 'Reservasi layanan berhasil dikirim untuk ditinjau admin.');
    }

    public function show(Request $request, Reservation $reservation)
    {
        $isAdmin = in_array(strtolower((string) $request->user()->role), ['admin', 'owner', 'manager'], true);
        $isOwner = (int) $reservation->user_id === (int) $request->user()->id;
        $canViewShared = strtolower((string) $request->user()->role) === 'reservation'
            && in_array($reservation->status, ['Pending', 'Approved'], true);
        abort_unless($isAdmin || $isOwner || $canViewShared, 403);

        $reservation->load(['serviceType', 'requester', 'transportService', 'reviewer', 'guests']);
        return view('reservations.show', [
            'reservation' => $reservation,
            'isAdmin' => $isAdmin,
            'isOwner' => $isOwner,
            'canEditReservation' => $this->canEditReservation($request, $reservation),
            'drivers' => $isAdmin ? Driver::where('is_active', 1)->orderBy('name')->get() : collect(),
            'vehicles' => $isAdmin ? VehicleModel::with('units')->where('status', 'Available')->orderBy('name')->get() : collect(),
            'defaultEmergencyContact' => $isAdmin ? EmergencyContact::activeDefault() : null,
        ]);
    }

    public function edit(Request $request, Reservation $reservation)
    {
        abort_unless($this->canEditReservation($request, $reservation), 403);

        $isAdmin = $this->isAdmin($request);
        $reservation->load(['guests', 'serviceType']);

        return view('reservations.edit', [
            'reservation' => $reservation,
            'isAdmin' => $isAdmin,
            'types' => ServiceType::where('is_active', 1)
                ->orWhere('id', $reservation->service_type_id)
                ->orderBy('name')
                ->get(),
        ]);
    }

    public function update(Request $request, Reservation $reservation)
    {
        $isAdmin = $this->isAdmin($request);

        abort_unless($this->canEditReservation($request, $reservation), 403, 'Reservasi ini tidak dapat diubah.');

        $data = $request->validate([
            'service_type_id' => ['required', 'exists:service_types,id'],
            'customer_name' => ['required', 'string', 'max:150'],
            'order_number' => ['nullable', 'string', 'max:100'],
            'guest_count' => ['required', 'integer', 'min:1', 'max:100'],
            'guests' => ['nullable', 'array', 'max:100'],
            'guests.*.name' => ['nullable', 'required_with:guests.*.gender', 'string', 'max:150'],
            'guests.*.gender' => ['nullable', 'required_with:guests.*.name', Rule::in(['Male', 'Female'])],
            'guests.*.age_category' => ['nullable', 'required_with:guests.*.name', Rule::in(['Adult', 'Children'])],
            'guests.*.phone' => ['nullable', 'string', 'max:40'],
            'service_date' => ['required', 'date', 'after_or_equal:today'],
            'service_end_date' => ['required', 'date', 'after_or_equal:service_date'],
            'itinerary_stops' => ['required', 'array', 'min:1', 'max:40'],
            'itinerary_stops.*.name' => ['required', 'string', 'max:150'],
            'itinerary_stops.*.visit_time' => ['required', 'date_format:H:i'],
            'itinerary_stops.*.note' => ['nullable', 'string', 'max:500'],
            'itinerary_stops.*.google_maps_url' => ['required', 'url', 'max:500', 'regex:#^https?://(maps\.app\.goo\.gl|goo\.gl|www\.google\.com|maps\.google\.com)/#i'],
            'notes' => ['nullable', 'string', 'max:3000'],
        ]);

        $guests = array_values(array_filter($data['guests'] ?? [], fn ($guest) => !empty($guest['name'])));
        unset($data['guests']);

        $itineraryStops = array_values(array_filter($data['itinerary_stops'] ?? [], fn ($stop) => !empty($stop['name'])));
        unset($data['itinerary_stops']);
        $data['itinerary'] = $itineraryStops;

        DB::transaction(function () use ($request, $reservation, $data, $guests) {
            $locked = Reservation::whereKey($reservation->id)->lockForUpdate()->firstOrFail();
            abort_unless($this->canEditReservation($request, $locked), 403, 'Reservasi ini tidak dapat diubah.');

            $locked->update($data);
            $locked->guests()->delete();

            foreach ($guests as $guest) {
                $locked->guests()->create($guest);
            }
        });

        return redirect()->route($isAdmin ? 'admin.reservations.show' : 'reservations.show', $reservation)
            ->with('success', 'Data reservasi berhasil diperbarui.');
    }

    private function isAdmin(Request $request): bool
    {
        return in_array(strtolower((string) $request->user()->role), ['admin', 'owner', 'manager'], true);
    }

    private function canEditReservation(Request $request, Reservation $reservation): bool
    {
        return (int) $reservation->user_id === (int) $request->user()->id
            && $reservation->status === 'Pending'
            && now('Asia/Makassar')->toDateString() <= $reservation->service_date->format('Y-m-d');
    }

    public function cancel(Request $request, Reservation $reservation)
    {
        DB::transaction(function () use ($request, $reservation) {
            $locked = Reservation::whereKey($reservation->id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $locked->user_id === (int) $request->user()->id, 403, 'Anda tidak berhak membatalkan reservasi ini.');
            abort_unless($locked->status === 'Pending', 422, 'Hanya reservasi Pending yang dapat dibatalkan.');

            $locked->update(['status' => 'Cancelled']);
        });

        return redirect()->route('reservations.index')->with('success', 'Reservasi berhasil dibatalkan.');
    }

    public function adminIndex(Request $request)
    {
        $today = now('Asia/Makassar')->toDateString();
        $query = Reservation::with(['requester', 'serviceType']);
        if ($request->filled('status')) $query->where('status', $request->string('status')->toString());
        if ($request->filled('q')) {
            $term = $request->string('q')->toString();
            $query->where(function ($q) use ($term) {
                $q->where('reservation_number', 'like', "%{$term}%")
                  ->orWhere('order_number', 'like', "%{$term}%")
                  ->orWhere('customer_name', 'like', "%{$term}%")
                  ->orWhereHas('requester', fn ($u) => $u->where('name', 'like', "%{$term}%"));
            });
        }
        $reservations = $query
            ->where('status','Pending')
            ->where('service_date','>=',$today)
            ->orderByRaw('CASE WHEN service_date >= ? THEN 0 ELSE 1 END', [$today])
            ->orderByRaw('CASE WHEN service_date >= ? THEN service_date END ASC', [$today])
            ->orderByRaw('CASE WHEN service_date < ? THEN service_date END DESC', [$today])
            ->paginate(20)
            ->withQueryString();
        $todayActiveReservations = Reservation::whereDate('service_date', $today)
            ->whereIn('status', ['Approved'])
            ->with(['requester', 'serviceType', 'transportService'])
            ->orderBy('service_date')
            ->get();
        $layananReservationsAkanDatang = Reservation::whereDate('service_date','>', $today)
            ->whereIn('status', ['Approved'])
            ->with(['requester', 'serviceType', 'transportService'])
            ->orderBy('service_date')
            ->get();
        $layananReservationsMenungguDiproses= Reservation::where('status', 'Pending')
            ->whereDate('service_date','>', $today)
            ->with(['requester', 'serviceType', 'transportService'])
            ->orderBy('service_date')
            ->get();
        $layananReservationsExpired = Reservation::whereDate('service_date','<', $today)
            ->with(['requester', 'serviceType', 'transportService'])
            ->orderByDesc('service_date')
            ->paginate(20)
            ->withQueryString();
        return view('reservations.admin-index', compact(
            'reservations', 
            'todayActiveReservations',
            'layananReservationsAkanDatang',
            'layananReservationsMenungguDiproses',
            'layananReservationsExpired'
        ));
    }

    public function approve(Request $request, Reservation $reservation)
    {
        abort_unless($reservation->status === 'Pending', 422, 'Reservasi ini sudah diproses.');

        $data = $request->validate([
            'order_number' => ['nullable', 'string', 'max:100'],
            'driver_id' => ['required', 'exists:drivers,id'],
            'vehicle_id' => ['required', 'exists:vehicles,id'],
            'plate_number' => ['required', 'string', 'max:30', 'not_regex:/^\s*$/'],
            'admin_notes' => ['nullable', 'string', 'max:3000'],
        ]);

        $contact = EmergencyContact::activeDefault();
        if (! $contact) {
            return back()->withInput()->withErrors([
                'emergency_contact' => 'Tidak ada Kontak Darurat aktif yang ditandai sebagai Default. Atur kontak default sebelum menyetujui reservasi layanan.',
            ]);
        }

        $driver = Driver::where('is_active', 1)->findOrFail($data['driver_id']);
        $vehicle = VehicleModel::where('status', 'Available')->where('legacy_vehicle_id', $data['vehicle_id'])->firstOrFail();
        $vehicleUnit = VehicleUnit::resolveForModel((int) $vehicle->id, $data['plate_number']);
        $start = $reservation->service_date->toDateString();
        $end = $reservation->service_end_date->toDateString();

        $itineraryStops = $reservation->itinerary;
        if (is_string($itineraryStops)) {
            $itineraryStops = json_decode($itineraryStops, true);
        }
        if (!is_array($itineraryStops) || count($itineraryStops) < 1) {
            return back()->withErrors(['itinerary' => 'Reservasi harus memiliki minimal satu destinasi dengan waktu kunjungan dan short link Google Maps.']);
        }
        $itineraryStops = array_values($itineraryStops);
        foreach ($itineraryStops as $stop) {
            $mapUrl = (string) ($stop['google_maps_url'] ?? '');
            if (empty($stop['name']) || !preg_match('/^\d{2}:\d{2}$/', (string) ($stop['visit_time'] ?? '')) ||
                !filter_var($mapUrl, FILTER_VALIDATE_URL) ||
                !preg_match('#^https?://(maps\.app\.goo\.gl|goo\.gl|www\.google\.com|maps\.google\.com)/#i', $mapUrl)) {
                return back()->withErrors(['itinerary' => 'Setiap destinasi harus memiliki nama, waktu kunjungan, dan short link Google Maps yang valid.']);
            }
        }
        $stopTimes = array_column($itineraryStops, 'visit_time');
        $startTime = min($stopTimes);
        $endTime = max($stopTimes);

        // Validasi bentrok memakai rentang jam itinerary, bukan seluruh tanggal.
        $driverConflict = ScheduleConflict::findDriverConflict($driver->id, $start, $end, $startTime, $endTime);
        $vehicleConflict = ScheduleConflict::findVehicleConflict($vehicleUnit->id, $start, $end, $startTime, $endTime);
        $conflictErrors = [];
        if ($driverConflict) $conflictErrors['driver_id'] = 'Driver sudah memiliki jadwal pada ' . ScheduleConflict::describe($driverConflict) . ' (' . $driverConflict->service_code . ').';
        if ($vehicleConflict) $conflictErrors['vehicle_id'] = 'Unit ' . $vehicleUnit->plate_number . ' sudah memiliki jadwal pada ' . ScheduleConflict::describe($vehicleConflict) . ' (' . $vehicleConflict->service_code . ').';
        if ($conflictErrors) return back()->withInput()->withErrors($conflictErrors);

        $rawToken = Str::random(64);
        $service = DB::transaction(function () use ($reservation, $data, $request, $rawToken, $start, $end, $startTime, $endTime, $contact, $vehicleUnit) {
            $locked = Reservation::whereKey($reservation->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->status === 'Pending', 422, 'Reservasi ini sudah diproses.');

            $service = TransportService::create([
                'service_code' => 'TMS-' . now('Asia/Makassar')->format('ymd') . '-' . Str::upper(Str::random(5)),
                'customer_name' => $locked->customer_name,
                'reservation_id' => $locked->id,
                'customer_phone' => $locked->requester?->phone,
                'guest_count' => $locked->guest_count,
                'service_type_id' => $locked->service_type_id,
                'service_date' => $start,
                'service_end_date' => $end,
                'start_time' => $startTime,
                'end_time' => $endTime,
                'notes' => trim(($locked->notes ?? '') . (($data['admin_notes'] ?? '') ? "\nAdmin: " . $data['admin_notes'] : '')),
                'driver_id' => $data['driver_id'],
                'vehicle_id' => $vehicle->legacy_vehicle_id,
                'vehicle_model_id' => $vehicle->id,
                'vehicle_unit_id' => $vehicleUnit->id,
                'plate_number' => $vehicleUnit->plate_number,
                'status' => 'Published',
                'created_by' => $request->user()->id,
            ]);

            foreach ($locked->guests as $guest) {
                $service->guests()->create(['name'=>$guest->name,'gender'=>$guest->gender,'age_category'=>$guest->age_category,'phone'=>$guest->phone]);
            }

            $lockedStops = $locked->itinerary;
            if (is_string($lockedStops)) {
                $lockedStops = json_decode($lockedStops, true);
            }
            foreach ((array) $lockedStops as $i => $stop) {
                $service->stops()->create([
                    'name' => $stop['name'],
                    'visit_time' => $stop['visit_time'],
                    'google_maps_url' => $stop['google_maps_url'],
                    'address' => null,
                    'sort_order' => $i + 1,
                    'status' => 'Planned',
                    'added_by_driver' => false,
                ]);
            }

            $spk = Spk::create([
                'transport_service_id' => $service->id,
                'spk_number' => 'SPK-' . now('Asia/Makassar')->format('Ymd') . '-' . str_pad((string) $service->id, 5, '0', STR_PAD_LEFT),
                'token_hash' => hash('sha256', $rawToken),
                'published_at' => now(),
                'emergency_name' => $contact->name,
                'emergency_phone' => $contact->phone,
                'emergency_whatsapp' => $contact->whatsapp,
            ]);

            $locked->update([
                'status' => 'Approved',
                'order_number' => $data['order_number'] ?? $locked->order_number,
                'admin_notes' => $data['admin_notes'] ?? null,
                'transport_service_id' => $service->id,
                'reviewed_by' => $request->user()->id,
                'reviewed_at' => now(),
            ]);

            session()->flash('new_spk_url', route('public.spk.number.show', [$spk->id, $spk->spk_number]));
            return $service;
        });

        return redirect()->route('services.show', $service)->with('success', 'Reservasi disetujui. Layanan Transportasi dan SPK berhasil dibuat.');
    }

    public function reject(Request $request, Reservation $reservation)
    {
        abort_unless($reservation->status === 'Pending', 422, 'Reservasi ini sudah diproses.');
        $data = $request->validate(['reject_admin_notes' => ['required', 'string', 'max:3000']]);

        DB::transaction(function () use ($request, $reservation, $data) {
            $locked = Reservation::whereKey($reservation->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->status === 'Pending', 422, 'Reservasi ini sudah diproses.');

            $locked->update([
                'status' => 'Rejected',
                'admin_notes' => $data['reject_admin_notes'],
                'reviewed_by' => $request->user()->id,
                'reviewed_at' => now(),
            ]);
        });

        return redirect()->route('admin.reservations.index')->with('success', 'Reservasi ditolak dan alasan disimpan.');
    }
}
