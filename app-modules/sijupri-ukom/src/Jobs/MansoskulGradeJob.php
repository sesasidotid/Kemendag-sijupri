<?php

namespace Eyegil\SijupriUkom\Jobs;

use Eyegil\SijupriUkom\Enums\ExamTypesMansoskul;
use Eyegil\SijupriUkom\Models\ExamGradeMansoskul;
use Eyegil\SijupriUkom\Models\ParticipantRoomUkom;
use Eyegil\SijupriUkom\Models\UkomFormula;
use Eyegil\SijupriUkom\Models\UkomGrade;
use Eyegil\SijupriUkom\Services\ParticipantUkomService;
use Eyegil\StorageBase\Services\StorageService;
use Eyegil\StorageSystem\Services\StorageSystemService;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class MansoskulGradeJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;
    public $tries = 1;

    public $timeout = 1000;

    protected $file_grade;

    protected array $examTypeCodes;

    protected $participantId;

    public function __construct($file)
    {
        $this->file_grade = $file;
    }

    public function handle(
        ParticipantUkomService $participantUkomService,
        StorageService $storageService,
        StorageSystemService $storageSystemService,
    ): void {
        DB::transaction(function () use ($participantUkomService, $storageService, $storageSystemService) {
            $objectName = $storageService->putObjectFromBase64WithFilename(
                "system",
                "ukom",
                "grade_" . now()->format('YmdHis'),
                $this->file_grade
            );
            $filePath = storage_path('app/' . $storageSystemService->getFileLocation("ukom", $objectName));

            try {
                $spreadsheet = IOFactory::load($filePath);
                $sheet = $spreadsheet->getActiveSheet();
                $rows = [];
                foreach ($sheet->getRowIterator() as $row) {
                    $rowData = [];
                    $cellIterator = $row->getCellIterator();
                    $cellIterator->setIterateOnlyExistingCells(false);

                    foreach ($cellIterator as $cell) {
                        $rowData[] = $cell->getValue();
                    }
                    $rows[] = $rowData;
                }

                foreach ($rows as $index => $values) {
                    if ($index === 0)
                        continue;

                    $nipOrEmail = trim($values[0]);
                    Log::info("Processing participant: $nipOrEmail");

                    $participant = $participantUkomService->findByNipOrEmailLatest($nipOrEmail);
                    if (!$participant) {
                        Log::warning("Participant not found: $nipOrEmail");
                        continue;
                    }

                    $participantRoomUkom = $participant->participantRoomUkom;
                    if (!$participantRoomUkom) {
                        Log::warning("No room assigned for participant: $nipOrEmail");
                        continue;
                    }

                    $ukomGrade = UkomGrade::where([
                        'room_ukom_id' => $participantRoomUkom->room_id,
                        'participant_id' => $participant->id,
                    ])->first();

                    if (!$ukomGrade) {
                        Log::warning("ukom grade not found: $nipOrEmail");
                        continue;
                    }

                    $this->processMansoskulGrades($values, $participantRoomUkom, $participant);

                    $ukomGrade->score = $values[10];
                    $ukomGrade->jpm = $values[11];

                    $this->calculate($participantRoomUkom, $ukomGrade);
                    $participant->save();
                }
            } finally {
                if (file_exists($filePath))
                    unlink($filePath);
            }
        });
    }

    private function processMansoskulGrades(array $values, $participantRoomUkom, $participant): void
    {
        $mansoskulTypes = [
            ExamTypesMansoskul::INTEGRITAS->value,
            ExamTypesMansoskul::KERJASAMA->value,
            ExamTypesMansoskul::KOMUNIKASI->value,
            ExamTypesMansoskul::ORIENTASI_HASIL->value,
            ExamTypesMansoskul::PELAYANAN_PUBLIK->value,
            ExamTypesMansoskul::PENGEMBANGAN_DIRI->value,
            ExamTypesMansoskul::MENGELOLA_PERUBAHAN->value,
            ExamTypesMansoskul::PENGAMBILAN_KEPUTUSAN->value,
            ExamTypesMansoskul::PEREKAT_BANGSA->value,
        ];

        foreach ($mansoskulTypes as $i => $type) {
            $score = isset($values[1 + $i]) ? (trim($values[1 + $i]) == '-' ? null : $values[1 + $i]) : 0;

	    $grade = ExamGradeMansoskul::where("exam_type_mansoskul_code", $type)
                ->where("room_ukom_id", $participantRoomUkom->room_id)
                ->where("participant_id", $participant->id)->first() ?? new ExamGradeMansoskul();
            $grade->fromArray([
                'exam_type_mansoskul_code' => $type,
                'room_ukom_id' => $participantRoomUkom->room_id,
                'participant_id' => $participant->id,
                'score' => $score
	    ]);

	    if ($grade->exists) {
    		$grade->save();
	    } else {
    		$grade->saveWithUuid();
	    }

        }
    }

    private function calculate(ParticipantRoomUkom $participantRoomUkom, UkomGrade $ukomGrade)
    {
        $roomUkom = $participantRoomUkom->roomUkom;

        $ukomFormula = UkomFormula::where("jabatan_code", $roomUkom->jabatan_code)
            ->where("jenjang_code", $roomUkom->jenjang_code)
            ->first();

        Log::info("examCat: " . $ukomGrade->nb_cat);
        Log::info("examWawancara: " . $ukomGrade->nb_wawancara);
        Log::info("examSeminar: " . $ukomGrade->nb_seminar);
        Log::info("examPraktik: " . $ukomGrade->nb_praktik);
        Log::info("examPortofolio: " . $ukomGrade->nb_portofolio);

        $ukomGrade->ukmsk = ((float) $ukomGrade->jpm * (float) $ukomFormula->ukmsk_percentage) / 100;
        $ukomGrade->grade = (float) $ukomGrade->nb_ukt + (float) $ukomGrade->ukmsk;

        if (
            (float) $ukomGrade->grade >= (float) $ukomFormula->grade_threshold
            &&
            (float) $ukomGrade->ukt >= (float) $ukomFormula->ukt_threshold
            &&
            (float) $ukomGrade->jpm >= (float) $ukomFormula->jpm_threshold
        ) {
            $ukomGrade->status = 'Lulus Uji Kompetensi';
            $ukomGrade->passed = true;
        } else {
            $ukomGrade->status = 'Tidak Lulus Uji Kompetensi';
            $ukomGrade->passed = false;
        }

        $ukomGrade->save();
    }
}