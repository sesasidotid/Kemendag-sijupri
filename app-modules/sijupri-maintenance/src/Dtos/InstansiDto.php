<?php

namespace Eyegil\SijupriMaintenance\Dtos;

use Eyegil\Base\Dtos\BaseDto;

class InstansiDto extends BaseDto
{
    public $id;
    public $name;
    public $description;
    public $instansi_type_code;
    public $provinsi_id;
    public $kabupaten_id;
    public $kota_id;

    public function validateSave()
    {
        $this->normalize();
        return $this->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'instansi_type_code' => 'required|string|exists:mnt_instansi_type,code',
        ]);
    }

    public function validateUpdate()
    {
        $this->normalize();
        return $this->validate([
            'id' => 'required|string',
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'instansi_type_code' => 'nullable|string|exists:mnt_instansi_type,code',
            'provinsi_id' => 'nullable|integer',
            'kabupaten_id' => 'nullable|integer',
            'kota_id' => 'nullable|integer',
        ]);
    }

    private function normalize(): void
    {
        $this->name = is_string($this->name) ? trim($this->name) : $this->name;
        $this->description = is_string($this->description) ? trim($this->description) : $this->description;
    }
}