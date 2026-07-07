<?php

namespace Database\Seeders;

use Carbon\Carbon;
use Eyegil\SijupriSiap\Models\RiwayatPendidikan;
use Eyegil\SijupriUkom\Models\ParticipantUkom;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class MigratePendidikanJurusan extends Seeder
{
    public static function run(): void
    {
        DB::transaction(function () {
            $participantUkomList = ParticipantUkom::whereBetween("date_created", [
                Carbon::create(2026, 1, 1)->startOfDay(),
                Carbon::create(2026, 5, 31)->endOfDay(),
            ])->get();

            foreach ($participantUkomList as $key => $participantUkom) {
                $riwayatPendidikan = RiwayatPendidikan::where("nip", $participantUkom->nip)
                    ->where("pendidikan_code", $participantUkom->pendidikan_terakhir_code)
                    ->first();
                if ($riwayatPendidikan) {
                    $participantUkom->jurusan = $riwayatPendidikan->jurusan;
                    $participantUkom->save();
                }
            }
        });
    }
}
