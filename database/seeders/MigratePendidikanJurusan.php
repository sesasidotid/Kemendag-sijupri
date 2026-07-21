<?php

namespace Database\Seeders;

use Carbon\Carbon;
use Eyegil\SijupriSiap\Models\JF;
use Eyegil\SijupriSiap\Models\RiwayatPendidikan;
use Eyegil\SijupriUkom\Models\ParticipantUkom;
use Eyegil\WorkflowBase\Models\PendingTask;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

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

            foreach (PendingTask::where("workflow_template", "approvalUkom")->get() as $key => $pendingTask) {
                $objectTask = $pendingTask->objectTask;
                if (property_exists($objectTask->object, "participant_status") && property_exists($objectTask->object, "pendidikan_terakhir_code") && $objectTask->object->participant_status === "jf") {
                    $objectTask->object = self::changeJurusanInObject($objectTask->object);
                    $objectTask->old_object = self::changeJurusanInObject($objectTask->old_object);
                    $objectTask->prev_object = self::changeJurusanInObject($objectTask->prev_object);

                    $objectTask->save();
                }
            }
        });
    }

    private static function changeJurusanInObject($data)
    {
        // Convert stdClass to array
        if ($data instanceof \stdClass) {
            $data = (array) $data;
        }

        // Skip anything that's still not array
        if (!is_array($data)) {
            return $data;
        }

        $riwayatPendidikan = RiwayatPendidikan::where("nip", $data['nip'])
                    ->where("pendidikan_code", $data['pendidikan_terakhir_code'])
                    ->first();
        if ($riwayatPendidikan) {
            $data['jurusan'] = $riwayatPendidikan->jurusan;
        }

        return $data;
    }
}
