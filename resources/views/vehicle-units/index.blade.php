@extends('layouts.app')

@section('title', 'Vehicle Units')

@section('content')
    <header class="main-header">
        <div>
            <div class="service-create-eyebrow"><span></span> FLEET MANAGEMENT</div>
            <h1>Vehicle Units</h1>
            <p>Kelola setiap unit fisik kendaraan dan nomor polisinya.</p>
        </div>
    </header>

    @if (session('success'))
        <div class="main-notice mb-3"><div><strong>{{ session('success') }}</strong></div></div>
    @endif
    @if ($errors->any())
        <div class="main-notice mb-3" role="alert">
            <div><strong>Periksa kembali data berikut:</strong>
                <ul class="mb-0">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
            </div>
        </div>
    @endif

    <section class="service-create-card mb-3">
        <div class="service-create-section-header">
            <div>
                <h2>Tambah Vehicle Unit</h2>
                <p>Daftarkan nomor polisi untuk model kendaraan yang sudah tersedia.</p>
            </div>
        </div>
        <form method="POST" action="{{ route('vehicle-units.store') }}">
            @csrf
            <div class="service-create-fields">
                <div class="service-create-field">
                    <label for="vehicle_model_id">Model Kendaraan <span>*</span></label>
                    <select id="vehicle_model_id" name="vehicle_model_id" required>
                        <option value="">Pilih model kendaraan</option>
                        @foreach ($vehicleModels as $model)
                            <option value="{{ $model->id }}" @selected(old('vehicle_model_id') == $model->id)>{{ $model->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="service-create-field">
                    <label for="plate_number">Nomor Polisi <span>*</span></label>
                    <input id="plate_number" name="plate_number" value="{{ old('plate_number') }}" placeholder="Contoh: DK 1234 ABC" maxlength="30" required>
                </div>
                <div class="service-create-field">
                    <label for="status">Status <span>*</span></label>
                    <select id="status" name="status" required>
                        @foreach (['Available', 'Maintenance', 'Inactive'] as $status)
                            <option value="{{ $status }}" @selected(old('status', 'Available') === $status)>{{ $status }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
            <div class="tms-modal-footer" style="justify-content:flex-end">
                <button type="submit" class="tms-modal-btn tms-modal-btn-primary">Simpan Unit</button>
            </div>
        </form>
    </section>

    <section class="service-create-card">
        <div class="service-create-section-header">
            <div><h2>Daftar Vehicle Units</h2><p>{{ $units->total() }} unit terdaftar.</p></div>
        </div>
        <div class="services-table-scroll">
            <table class="services-table">
                <thead><tr><th>Model</th><th>Nomor Polisi</th><th>Status</th><th>Aksi</th></tr></thead>
                <tbody>
                    @forelse ($units as $unit)
                        <tr>
                            <td><strong>{{ $unit->vehicleModel?->name ?? 'Model tidak tersedia' }}</strong></td>
                            <td>
                                <form id="unit-update-{{ $unit->id }}" method="POST" action="{{ route('vehicle-units.update', $unit) }}">
                                    @csrf
                                    @method('PUT')
                                    <input name="plate_number" value="{{ $unit->plate_number }}" maxlength="30" required aria-label="Nomor polisi {{ $unit->plate_number }}" style="max-width:190px">
                                </form>
                            </td>
                            <td>
                                <select name="status" form="unit-update-{{ $unit->id }}" aria-label="Status unit {{ $unit->plate_number }}">
                                    @foreach (['Available', 'Maintenance', 'Inactive'] as $status)
                                        <option value="{{ $status }}" @selected($unit->status === $status)>{{ $status }}</option>
                                    @endforeach
                                </select>
                            </td>
                            <td style="white-space:nowrap">
                                <button type="submit" form="unit-update-{{ $unit->id }}" class="services-detail-btn">Simpan</button>
                                @if (strtolower((string) auth()->user()->role) === 'admin')
                                    <form method="POST" action="{{ route('vehicle-units.destroy', $unit) }}" style="display:inline" onsubmit="return confirm('Hapus unit {{ $unit->plate_number }}? Unit yang memiliki riwayat layanan tidak dapat dihapus.')">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="service-reject-btn">Hapus</button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4" style="text-align:center;padding:28px">Belum ada vehicle unit terdaftar.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($units->hasPages())
            <div class="tms-pagination-shell">{{ $units->links() }}</div>
        @endif
    </section>
@endsection
