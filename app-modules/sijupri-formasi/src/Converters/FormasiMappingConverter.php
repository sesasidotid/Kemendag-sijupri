<?php

namespace Eyegil\SijupriFormasi\Converters;

use Eyegil\SijupriFormasi\Models\FormasiDetail;
use Eyegil\SijupriFormasi\Models\FormasiMapping;
use Illuminate\Support\Collection;

class FormasiMappingConverter
{
    /**
     * Ringkas FormasiMapping suatu FormasiDetail (jabatan), dikelompokkan per jenjang tujuan peserta.
     *
     * @param FormasiDetail $formasiDetail
     * @param Collection<int, FormasiMapping> $formasiMappings koleksi FormasiMapping milik $formasiDetail,
     *        sebaiknya sudah eager-load relasi 'participant.nextJenjang'
     */
    public static function toMappingFormatByJabatan(
        FormasiDetail $formasiDetail,
        Collection $formasiMappings
    ): array {
        $grouped = $formasiMappings->groupBy(
            fn (FormasiMapping $mapping) => $mapping->participant?->next_jenjang_code
        );

        $jenjangList = [];

        foreach ($formasiDetail->formasiResultList as $result) {
            $mappings = $grouped->get($result->jenjang_code, collect());

            $sampleParticipant = $mappings->first()?->participant;

            $jenjangList[] = [
                'jenjangCode' => $result->jenjang_code,
                'jenjangName' => $result->jenjang?->name ?? $sampleParticipant?->nextJenjang?->name,
                'usulan' => $result->result ?? 0,
                'terisi' => $mappings->count() ?? 0
            ];
        }

        return [
            'jabatanCode' => $formasiDetail->jabatan_code,
            'jabatanName' => $formasiDetail->jabatan?->name,
            'jenjangList' => $jenjangList,
        ];
    }
}