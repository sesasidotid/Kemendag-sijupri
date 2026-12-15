<?php

namespace Eyegil\SijupriMaintenance\Services;

use Eyegil\Base\Exceptions\BusinessException;
use Eyegil\Base\Pageable;
use Eyegil\SijupriMaintenance\Dtos\InstansiDto;
use Eyegil\SijupriMaintenance\Models\Instansi;
use Eyegil\SijupriMaintenance\Models\KabupatenKota;
use Eyegil\SijupriMaintenance\Models\Provinsi;
use Illuminate\Support\Facades\DB;

class InstansiService
{
    /** Tipe yang boleh ditambahkan manual. Instansi daerah (IT3-IT5) dibuat otomatis dari menu Provinsi / Kab-Kota. */
    private const MANUAL_TYPES = ['IT1', 'IT2'];

    public function findSearch(Pageable $pageable)
    {
        $pageable->addEqual('delete_flag', false);
        return $pageable->setOrderQueries(function (Pageable $instance, $query) {
            if (empty($instance->sort)) {
                $query->orderBy($instance->getTable() . '.date_created', 'desc');
            }
        })->search(Instansi::class);
    }

    public function findAll()
    {
        return Instansi::where('delete_flag', false)
            ->where('inactive_flag', false)
            ->get();
    }

    public function findById($id)
    {
        return Instansi::findOrThrowNotFound($id);
    }

    public function findByInstansiTypeCode($instansi_type_code)
    {
        return Instansi::where('instansi_type_code', $instansi_type_code)
            ->where('delete_flag', false)
            ->get();
    }

    public function findByProvinsiId($provinsi_id)
    {
        return Instansi::where('provinsi_id', $provinsi_id)
            ->where('delete_flag', false)
            ->get();
    }

    public function findByKabupatenKotaiId($kabupaten_kota_id)
    {
        return Instansi::where(function ($query) use ($kabupaten_kota_id) {
            $query->where('kabupaten_id', $kabupaten_kota_id)
                ->orWhere('kota_id', $kabupaten_kota_id);
        })
            ->where('delete_flag', false)
            ->get();
    }

    /**
     * Ringkasan data yang masih memakai instansi ini.
     */
    public function findUsage($id)
    {
        $this->findActiveById($id);

        $unitKerja = DB::table('mnt_unit_kerja')
            ->where('instansi_id', $id)
            ->where('delete_flag', false)
            ->count();

        $userInstansi = DB::table('siap_user_instansi')
            ->where('instansi_id', $id)
            ->where('delete_flag', false)
            ->count();

        $pesertaUkom = DB::table('ukm_participant')
            ->where('instansi_id', $id)
            ->count();

        $jf = DB::table('siap_jf as j')
            ->join('mnt_unit_kerja as uk', 'uk.id', '=', 'j.unit_kerja_id')
            ->where('uk.instansi_id', $id)
            ->where('j.delete_flag', false)
            ->count();

        $isUsed = ($unitKerja + $userInstansi + $pesertaUkom) > 0;

        return [
            'unit_kerja' => $unitKerja,
            'user_instansi' => $userInstansi,
            'peserta_ukom' => $pesertaUkom,
            'jf' => $jf,
            'can_delete' => !$isUsed,
            'can_change_type_region' => !$isUsed,
        ];
    }

    public function save(InstansiDto $instansiDto)
    {
        return DB::transaction(function () use ($instansiDto) {
            $userContext = user_context();

            if (!in_array($instansiDto->instansi_type_code, self::MANUAL_TYPES, true)) {
                throw new BusinessException(
                    "Instansi daerah (provinsi/kabupaten/kota) dibuat otomatis melalui menu Provinsi atau Kabupaten/Kota",
                    "INS-00002",
                    null,
                    422
                );
            }

            $this->assertNameAvailable($instansiDto->name);

            $instansi = new Instansi();
            $instansi->name = $instansiDto->name;
            $instansi->description = $instansiDto->description;
            $instansi->instansi_type_code = $instansiDto->instansi_type_code;
            $instansi->provinsi_id = null;
            $instansi->kabupaten_id = null;
            $instansi->kota_id = null;
            $instansi->created_by = $userContext->id;
            $instansi->saveWithUUid();

            return $instansi;
        });
    }

    public function update(InstansiDto $instansiDto)
    {
        return DB::transaction(function () use ($instansiDto) {
            $userContext = user_context();
            $instansi = $this->findActiveById($instansiDto->id);

            $currentType = $instansi->instansi_type_code;
            $newType = $instansiDto->instansi_type_code ?: $currentType;
            $current = [
                'provinsi_id' => $instansi->provinsi_id,
                'kabupaten_id' => $instansi->kabupaten_id,
                'kota_id' => $instansi->kota_id,
            ];
            $requested = [
                'provinsi_id' => $instansiDto->provinsi_id,
                'kabupaten_id' => $instansiDto->kabupaten_id,
                'kota_id' => $instansiDto->kota_id,
            ];

            $typeChanged = $newType !== $currentType;
            // Wilayah utama diganti padahal sebelumnya sudah terisi (mengisi wilayah kosong tidak dihitung).
            // Provinsi untuk IT4/IT5 diturunkan dari kab/kota, jadi yang dicek hanya field utamanya.
            $mainField = ['IT3' => 'provinsi_id', 'IT4' => 'kabupaten_id', 'IT5' => 'kota_id'][$currentType] ?? null;
            $regionReplaced = !$typeChanged && $mainField !== null
                && $requested[$mainField] !== null
                && $current[$mainField] !== null
                && (string) $requested[$mainField] !== (string) $current[$mainField];

            if ($typeChanged || $regionReplaced) {
                $usage = $this->findUsage($instansi->id);
                if (!$usage['can_change_type_region']) {
                    throw new BusinessException(
                        "Tipe dan wilayah instansi tidak dapat diubah karena masih memiliki " . $this->describeUsage($usage),
                        "INS-00003",
                        null,
                        422
                    );
                }
            }

            // Tipe berubah: wilayah lama tidak dibawa; selain itu wilayah lama dipakai bila tidak dikirim.
            $region = [];
            foreach ($requested as $field => $value) {
                $region[$field] = $value ?? ($typeChanged ? null : $current[$field]);
            }
            $resolved = $this->resolveRegion($newType, $region, $current);

            if (mb_strtolower($instansiDto->name) !== mb_strtolower(trim((string) $instansi->name))) {
                $this->assertNameAvailable($instansiDto->name, $instansi->id);
            }

            $instansi->name = $instansiDto->name;
            if ($instansiDto->description !== null) {
                $instansi->description = $instansiDto->description;
            }
            $instansi->instansi_type_code = $newType;
            $instansi->provinsi_id = $resolved['provinsi_id'];
            $instansi->kabupaten_id = $resolved['kabupaten_id'];
            $instansi->kota_id = $resolved['kota_id'];
            $instansi->updated_by = $userContext->id;
            $instansi->save();

            return $instansi;
        });
    }

    public function delete($id)
    {
        return DB::transaction(function () use ($id) {
            $userContext = user_context();
            $instansi = $this->findActiveById($id);

            $usage = $this->findUsage($id);
            if (!$usage['can_delete']) {
                throw new BusinessException(
                    "Instansi tidak dapat dihapus karena masih memiliki " . $this->describeUsage($usage),
                    "INS-00004",
                    null,
                    422
                );
            }

            $instansi->updated_by = $userContext->id;
            $instansi->delete_flag = true;
            $instansi->save();

            return $instansi;
        });
    }

    private function findActiveById($id)
    {
        $instansi = $this->findById($id);
        if ($instansi->delete_flag) {
            throw new BusinessException("Instansi sudah dihapus", "INS-00001", null, 404);
        }
        return $instansi;
    }

    private function assertNameAvailable(string $name, ?string $exceptId = null): void
    {
        $exists = Instansi::where('delete_flag', false)
            ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower(trim($name))])
            ->when($exceptId, fn ($query) => $query->where('id', '!=', $exceptId))
            ->exists();

        if ($exists) {
            throw new BusinessException("Nama instansi sudah digunakan", "INS-00005", null, 422);
        }
    }

    /**
     * Menyesuaikan wilayah dengan tipe instansi:
     * IT1/IT2 tanpa wilayah, IT3 wajib provinsi, IT4 wajib kabupaten, IT5 wajib kota.
     * Provinsi untuk IT4/IT5 diambil dari kabupaten/kota-nya.
     */
    private function resolveRegion(string $type, array $region, array $current): array
    {
        $fail = function (string $message) {
            throw new BusinessException($message, "INS-00006", null, 422);
        };

        switch ($type) {
            case 'IT3':
                if (!$region['provinsi_id'] || !Provinsi::find($region['provinsi_id'])) {
                    $fail("Instansi provinsi wajib memiliki provinsi yang valid");
                }
                return ['provinsi_id' => (int) $region['provinsi_id'], 'kabupaten_id' => null, 'kota_id' => null];

            case 'IT4':
            case 'IT5':
                $field = $type === 'IT4' ? 'kabupaten_id' : 'kota_id';
                $label = $type === 'IT4' ? 'kabupaten' : 'kota';
                $kabKota = $region[$field] ? KabupatenKota::find($region[$field]) : null;
                if (!$kabKota) {
                    $fail("Instansi {$label} wajib memiliki {$label} yang valid");
                }
                // Jenis kab/kota hanya diperiksa bila wilayahnya baru dipilih (data lama tidak dipaksa).
                $isNewSelection = (string) $region[$field] !== (string) $current[$field];
                if ($isNewSelection && strtoupper((string) $kabKota->type) !== strtoupper($label === 'kabupaten' ? 'KABUPATEN' : 'KOTA')) {
                    $fail("Wilayah yang dipilih bukan {$label}");
                }
                return [
                    'provinsi_id' => (int) $kabKota->provinsi_id,
                    'kabupaten_id' => $type === 'IT4' ? (int) $kabKota->id : null,
                    'kota_id' => $type === 'IT5' ? (int) $kabKota->id : null,
                ];

            default:
                return ['provinsi_id' => null, 'kabupaten_id' => null, 'kota_id' => null];
        }
    }

    private function describeUsage(array $usage): string
    {
        $parts = [];
        if ($usage['unit_kerja'] > 0) $parts[] = $usage['unit_kerja'] . " unit kerja";
        if ($usage['user_instansi'] > 0) $parts[] = $usage['user_instansi'] . " user instansi";
        if ($usage['peserta_ukom'] > 0) $parts[] = $usage['peserta_ukom'] . " data peserta UKom";
        return implode(", ", $parts);
    }
}