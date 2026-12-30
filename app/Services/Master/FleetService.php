<?php

namespace App\Services\Master;

use App\Helpers\GenerateCode;
use App\Models\Master\Fleet;
use App\Models\Master\FleetPicture;
use App\Models\Master\FleetPlateHistory;
use App\Traits\LogActivity;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class FleetService
{
    use LogActivity;

    protected $service;

    public function __construct(Fleet $fleet)
    {
        $this->service = $fleet;
    }

    public function findAll()
    {
        return $this->service->with(['type', 'brand', 'company', 'driver'])->get();
    }

    public function findAllQuery()
    {
        return $this->service->query()->with(['type', 'brand', 'company', 'driver']);
    }

    public function getById($id)
    {
        return $this->service->where('id', $id)->with(['pictures', 'type', 'brand', 'company', 'driver'])->first();
    }

    public function store($request, $title)
    {
        $barcode = null;
        if ($request->barcode) {
            $file = $request->barcode;

            $fileExtension = $file->getClientOriginalExtension();
            $barcode = Str::random(25).'.'.$fileExtension;

            $path = 'fleet/barcode';

            Storage::disk('public')->putFileAs($path, $file, $barcode);
        }

        $vehicleRegistrationNumber = null;
        if ($request->vehicleRegistrationNumber) {
            $file = $request->vehicleRegistrationNumber;

            $fileExtension = $file->getClientOriginalExtension();
            $vehicleRegistrationNumber = Str::random(25).'.'.$fileExtension;

            $path = 'fleet/vehicleRegistrationNumber';

            Storage::disk('public')->putFileAs($path, $file, $vehicleRegistrationNumber);
        }

        $data = $this->service->create([
            'plateNumber' => $request->plateNumber,
            'year' => $request->year,
            'engineNumber' => $request->engineNumber,
            'frameNumber' => $request->frameNumber,
            'fleetBrandCode' => $request->fleetBrandCode,
            'fleetTypeCode' => $request->fleetTypeCode,
            'vehicleRegistrationNumber' => $vehicleRegistrationNumber,
            'barcode' => $barcode,
            'vehicleRegistrationDueDate' => $request->vehicleRegistrationDueDate,
            'driverCode' => $request->driverCode,
            'fleetCompanyCode' => $request->fleetCompanyCode,
            'vehicleTax' => $request->vehicleTax,
            'vehicleKir' => $request->vehicleKir,
            'code' => GenerateCode::generateCode('FMSF'),
        ]);

        if (isset($request->fleetPicture)) {
            if (count($request->fleetPicture) > 0) {
                foreach ($request->fleetPicture as $item) {
                    $file = $item;
                    $fileExtension = $file->getClientOriginalExtension();

                    $fleetPicture = Str::random(25).'.'.$fileExtension;

                    $path = 'fleet/fleetPicture';

                    Storage::disk('public')->putFileAs($path, $file, $fleetPicture);

                    FleetPicture::create([
                        'code' => GenerateCode::generateCode('FFP', true),
                        'fleetCode' => $data->code,
                        'fleetPicture' => $fleetPicture,
                    ]);
                }
            }
        }

        $this->logActivity($title, $data, 'Create');
    }

    public function update($request, $id, $title)
    {
        $this->logActivity($title, $this->getById($id), 'Before Update');

        $data = $this->getById($id);

        foreach ($request->file('fleetPicture', []) as $idPicture => $file) {
            if ($file) {
                // Ambil data lama
                $existingPicture = FleetPicture::where('id', $idPicture)->first();

                if ($existingPicture) {
                    // Hapus file lama dari storage
                    Storage::disk('public')->delete('fleet/fleetPicture/'.$existingPicture->fleetPicture);

                    // Hapus data lama dari database
                    $existingPicture->delete();
                }

                // Simpan file baru
                $fileExtension = $file->getClientOriginalExtension();

                $newFileName = Str::random(25).'.'.$fileExtension;

                $path = 'fleet/fleetPicture';

                Storage::disk('public')->putFileAs($path, $file, $newFileName);

                // Insert data baru ke database
                FleetPicture::create([
                    'code' => GenerateCode::generateCode('FFP', true),
                    'fleetCode' => $data->code,
                    'fleetPicture' => $newFileName,
                ]);
            }
        }

        if (isset($request->newFleetPicture)) {
            if (count($request->newFleetPicture) > 0) {
                foreach ($request->newFleetPicture as $item) {
                    $file = $item;
                    $fileExtension = $file->getClientOriginalExtension();

                    $newFleetPicture = Str::random(25).'.'.$fileExtension;

                    $path = 'fleet/fleetPicture';

                    Storage::disk('public')->putFileAs($path, $file, $newFleetPicture);

                    FleetPicture::create([
                        'code' => GenerateCode::generateCode('FFP', true),
                        'fleetCode' => $data->code,
                        'fleetPicture' => $newFleetPicture,
                    ]);
                }
            }
        }

        $barcode = $data->barcode;

        if ($request->barcode) {
            $file = $request->barcode;

            $fileExtension = $file->getClientOriginalExtension();
            $barcode = Str::random(25).'.'.$fileExtension;

            $path = 'fleet/barcode/';
            if ($data->barcode) {
                Storage::disk('public')->delete($path.$data->barcode);
            }

            Storage::disk('public')->putFileAs($path, $file, $barcode);
        }

        $vehicleRegistrationNumber = $data->vehicleRegistrationNumber;

        if ($request->vehicleRegistrationNumber) {
            $file = $request->vehicleRegistrationNumber;
            $fileExtension = $file->getClientOriginalExtension();

            $vehicleRegistrationNumber = Str::random(25).'.'.$fileExtension;

            $path = 'fleet/vehicleRegistrationNumber/';
            if ($data->vehicleRegistrationNumber) {
                Storage::disk('public')->delete($path.$data->vehicleRegistrationNumber);
            }

            Storage::disk('public')->putFileAs($path, $file, $vehicleRegistrationNumber);
        }

        // Catat riwayat pergantian nomor polisi jika plateNumber berubah
        $oldPlate = trim((string) ($data->plateNumber ?? ''));
        $newPlate = trim((string) ($request->plateNumber ?? ''));
        if ($newPlate !== '' && $oldPlate !== '' && strtoupper($oldPlate) !== strtoupper($newPlate)) {
            FleetPlateHistory::create([
                'fleet_id' => $data->id,
                'fleet_code' => $data->code,
                'old_plate_number' => $oldPlate,
                'new_plate_number' => $newPlate,
                'change_date' => $request->plate_change_date ? \Carbon\Carbon::parse($request->plate_change_date)->format('Y-m-d') : now()->toDateString(),
                'reason' => $request->plate_change_reason ?? null,
                'changed_by' => Auth::user()?->name ?? 'System',
            ]);
        }

        $this->service->where('id', $id)->update([
            'plateNumber' => $request->plateNumber,
            'year' => $request->year,
            'engineNumber' => $request->engineNumber,
            'frameNumber' => $request->frameNumber,
            'fleetBrandCode' => $request->fleetBrandCode,
            'fleetTypeCode' => $request->fleetTypeCode,
            'vehicleRegistrationNumber' => $vehicleRegistrationNumber,
            'barcodeNumber' => $request->barcodeNumber,
            'vehicleRegistrationDueDate' => $request->vehicleRegistrationDueDate,
            'barcode' => $barcode,
            'driverCode' => $request->driverCode,
            'fleetCompanyCode' => $request->fleetCompanyCode,
            'vehicleTax' => $request->vehicleTax,
            'vehicleKir' => $request->vehicleKir,
        ]);

        $this->logActivity($title, $this->getById($id), 'After Update');
    }

    public function destroy($id, $title)
    {
        $this->logActivity($title, $this->getById($id), 'Delete');

        $this->service->where('id', $id)->delete();
    }

    public function destroyMultiple($request, $title)
    {
        foreach ($request->fleet as $item) {
            $this->logActivity($title, $this->getById($item), 'Delete');

            $this->service->where('id', $item)->delete();
        }
    }
}
