<?php

namespace App\Services\Master;

use App\Helpers\GenerateCode;
use App\Models\Master\Employee;
use App\Models\Master\Position;
use App\Traits\LogActivity;

class EmployeeService
{
    use LogActivity;

    protected $service;

    public function __construct(Employee $employee)
    {
        $this->service = $employee;
    }

    public function findAll($filters = [])
    {
        return $this->findAllQuery($filters)->get();
    }

    public function findAllQuery($filters = [])
    {
        $query = $this->service->with(['position'])->latest();

        if (! empty($filters['positionCode'])) {
            $query->where('positionCode', $filters['positionCode']);
        }

        if (isset($filters['status']) && $filters['status'] !== '' && $filters['status'] !== null) {
            $query->where('status', $filters['status']);
        }

        return $query;
    }

    /**
     * Driver internal (posisi "Driver") yang masih aktif.
     * Dipakai dropdown Laporan Gaji Supir.
     */
    public function findInternalDriver()
    {
        $internalDriverCode = Position::where('name', 'Driver')->value('code') ?? 'KP_240823034043';

        return $this->service->where('positionCode', $internalDriverCode)
            ->where('status', 1)
            ->with(['position'])
            ->orderBy('name')
            ->get();
    }

    public function findDriver($onlyActive = true)
    {
        $query = $this->service->whereIn('positionCode', ['KP_240823034043', 'FPS250612034049'])->with(['position'])->orderBy('name');

        if ($onlyActive) {
            $query->where('status', 1);
        }

        return $query->get();
    }

    public function toggleStatus($id, $title)
    {
        $employee = $this->getById($id);
        if (! $employee) {
            return null;
        }

        $this->logActivity($title, $employee, 'Before Toggle Status');

        $newStatus = (int) $employee->status === 1 ? 0 : 1;
        $employee->status = $newStatus;
        $employee->save();

        $this->logActivity($title, $employee, 'After Toggle Status: '.($newStatus === 1 ? 'Aktif' : 'Nonaktif'));

        return $employee;
    }

    public function getById($id)
    {
        return $this->service->where('id', $id)->first();
    }

    public function store($request, $title)
    {
        $data = $request->only($this->service->getFillable());
        $data['code'] = GenerateCode::generateCode('TE');
        $data['sim'] = isset($data['sim']) && trim((string) $data['sim']) !== '' ? trim((string) $data['sim']) : null;
        $data = $this->normalizeResignDate($data);
        $result = $this->service->create($data);

        $this->logActivity($title, $result, 'Create');
    }

    public function update($request, $id, $title)
    {
        $this->logActivity($title, $this->getById($id), 'Before Update');

        $data = $request->only($this->service->getFillable());
        if (array_key_exists('sim', $data)) {
            $data['sim'] = trim((string) $data['sim']) !== '' ? trim((string) $data['sim']) : null;
        }
        $data = $this->normalizeResignDate($data);
        $this->service->where('id', $id)->update($data);

        $this->logActivity($title, $this->getById($id), 'After Update');
    }

    /**
     * Tanggal berhenti kerja kosong disimpan sebagai null.
     * Bila tanggal berhenti diisi, karyawan otomatis berstatus nonaktif.
     */
    private function normalizeResignDate(array $data): array
    {
        if (array_key_exists('resignDate', $data)) {
            $data['resignDate'] = ! empty($data['resignDate']) ? $data['resignDate'] : null;

            if ($data['resignDate'] !== null) {
                $data['status'] = 0;
            }
        }

        return $data;
    }

    public function destroy($id, $title)
    {
        $this->logActivity($title, $this->getById($id), 'Delete');

        $this->service->where('id', $id)->delete();
    }
}
