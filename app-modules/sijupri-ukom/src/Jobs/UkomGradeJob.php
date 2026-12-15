<?php

namespace Eyegil\SijupriUkom\Jobs;

use Eyegil\SijupriUkom\Enums\ExamTypes;
use Eyegil\SijupriUkom\Models\ExamGrade;
use Eyegil\SijupriUkom\Models\ParticipantRoomUkom;
use Eyegil\SijupriUkom\Models\ParticipantSchedule;
use Eyegil\SijupriUkom\Models\UkomFormula;
use Eyegil\SijupriUkom\Models\UkomGrade;
use Eyegil\SijupriUkom\Services\ExamGradeService;
use Illuminate\Support\Facades\DB;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class UkomGradeJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;
    public $tries = 1;

    public $timeout = 1000;

    protected $file_grade;

    protected array $examTypeCodes;

    protected $participantId;

    public function __construct($examTypeCodes = [ExamTypes::CAT->value, ExamTypes::WAWANCARA->value, ExamTypes::MAKALAH->value, ExamTypes::SEMINAR->value, ExamTypes::PORTOFOLIO->value, ExamTypes::PRAKTIK->value, ExamTypes::STUDI_KASUS->value], $participantId = null)
    {
        Log::info("call grading job : " . json_encode($examTypeCodes));
        $this->examTypeCodes = $examTypeCodes;
        $this->participantId = $participantId;
    }

    public function handle(
        ExamGradeService $examGradeService,
    ) {
        DB::transaction(function () use ($examGradeService) {

            Log::info("job ukom grade executing");

            $mainQuery = ParticipantSchedule::with([
                "examSchedule",
                "participantUkom"
            ]);

            if ($this->participantId) {
                $mainQuery->where("participant_id", $this->participantId);
            }

            $participantUkomList = $mainQuery->whereHas("examSchedule", function ($query) {
                $codes = array_diff($this->examTypeCodes, [ExamTypes::CAT->value]);

                if (!empty($codes)) {
                    $query->where(function ($q) use ($codes) {
                        $q->where("exam_type_code", ExamTypes::CAT->value)
                            ->whereHas("examAttendance", function ($q2) {
                                $q2->whereNotNull("finish_at");
                            })
                            ->orWhere(function ($q2) use ($codes) {
                                $q2->whereIn("exam_type_code", $codes)
                                    ->where("end_time", "<", now());
                            });
                    });
                } else {
                    $query->where("exam_type_code", ExamTypes::CAT->value)
                        ->whereHas("examAttendance", function ($q2) {
                            $q2->whereNotNull("finish_at");
                        });
                }
            })
                ->whereHas("examSchedule.roomUkom", function ($query) {
                    $query->where("delete_flag", false)
                        ->where("inactive_flag", false);
                })
                ->get()->each(function (ParticipantSchedule $participantSchedule) use (&$participantUkomKeys, $examGradeService) {
                    try {
                        $examSchedule = $participantSchedule->examSchedule;

                        Log::info("called : " . $examSchedule->exam_type_code);
                        Log::info("participant : " . $participantSchedule->participant_id);

                        if ($examSchedule->exam_type_code == ExamTypes::CAT->value) {
                            $examGradeService->gradeCatByParticipantSchedule($participantSchedule);
                        } else if ($examSchedule->exam_type_code == ExamTypes::WAWANCARA->value) {
                            $examGradeService->gradeWawancaraByParticipantSchedule($participantSchedule);
                        } else if ($examSchedule->exam_type_code == ExamTypes::MAKALAH->value) {
                            $examGradeService->gradeMakalahByParticipantSchedule($participantSchedule);
                        } else if ($examSchedule->exam_type_code == ExamTypes::SEMINAR->value) {
                            $examGradeService->gradeSeminarByParticipantSchedule($participantSchedule);
                        } else if ($examSchedule->exam_type_code == ExamTypes::PORTOFOLIO->value) {
                            $examGradeService->gradePortofolioByParticipantSchedule($participantSchedule);
                        } else if ($examSchedule->exam_type_code == ExamTypes::PRAKTIK->value) {
                            $examGradeService->gradePraktikByParticipantSchedule($participantSchedule);
                        } else if ($examSchedule->exam_type_code == ExamTypes::STUDI_KASUS->value) {
                            $examGradeService->gradeStudiKasusByParticipantSchedule($participantSchedule);
                        }
                    } catch (\Throwable $th) {
                        Log::info("error when grading " . $examSchedule->exam_type_code . " on participant id " . $participantSchedule->participant_id);
                        throw $th;
                    }
                })
                ->pluck('participantUkom')
                ->unique('id')
                ->values();

            foreach ($participantUkomList as $key => $participantUkom) {
                $participantRoomUkom = $participantUkom->participantRoomUkom;

                $ukomGrade = UkomGrade::firstOrNew([
                    'room_ukom_id' => $participantRoomUkom->room_id,
                    'participant_id' => $participantUkom->id,
                ]);

                $this->calculatev2($ukomGrade->jpm === null, $participantRoomUkom, $ukomGrade, ...$this->getExamGrades($participantUkom, $participantRoomUkom, $examGradeService));
            }
        });
    }

    private function calculatev2(bool $isMansoskulSkip, ParticipantRoomUkom $participantRoomUkom, UkomGrade $ukomGrade, ?ExamGrade $examGradeCat, ?ExamGrade $examGradeWawancara, ?ExamGrade $examGradeMakalah, ?ExamGrade $examGradeSeminar, ?ExamGrade $examGradePraktik, ?ExamGrade $examGradePortofolio, ?ExamGrade $examGradeStudiKasus)
    {
       // $roomUkom = $participantRoomUkom->roomUkom;

        //$ukomFormula = UkomFormula::where("jabatan_code", $roomUkom->jabatan_code)
        //    ->where("jenjang_code", $roomUkom->jenjang_code)
        //    ->first();
           

        $participant = $participantRoomUkom->participantUkom;

        $ukomFormula = UkomFormula::where("jabatan_code", $participant->next_jabatan_code)
           ->where("jenjang_code", $participant->next_jenjang_code)
           ->first();

        if ($examGradeCat) {
            $ukomGrade->cat_grade_id = $examGradeCat->id;
            if ($examGradeCat->score != null) {
                $ukomGrade->nb_cat = (((float) $examGradeCat->score ?? 0) * (float) $ukomFormula->cat_percentage) / 100;
            }
        } else
            $ukomGrade->nb_cat = null;

        if ($examGradeWawancara) {
            $ukomGrade->wawancara_grade_id = $examGradeWawancara->id;
            if ($examGradeWawancara->score != null) {
                $ukomGrade->nb_wawancara = (((float) $examGradeWawancara->score ?? 0) * (float) $ukomFormula->wawancara_percentage) / 100;
            }
        } else
            $ukomGrade->nb_wawancara = null;

        if ($examGradeSeminar && $examGradeMakalah) {
            $ukomGrade->makalah_grade_id = $examGradeMakalah->id;
            $ukomGrade->seminar_grade_id = $examGradeSeminar->id;
            if ($examGradeMakalah->score != null && $examGradeSeminar->score != null) {
                $ukomGrade->nb_seminar = ((((float) $examGradeSeminar->score ?? 0) + ((float) $examGradeMakalah->score ?? 0)) * (float) $ukomFormula->seminar_percentage) / 100;
            }
        } else
            $ukomGrade->nb_seminar = null;

        if ($examGradePraktik) {
            $ukomGrade->praktik_grade_id = $examGradePraktik->id;
            if ($examGradePraktik->score != null) {
                $ukomGrade->nb_praktik = (((float) $examGradePraktik->score ?? 0) * (float) $ukomFormula->praktik_percentage) / 100;
            }
        } else
            $ukomGrade->nb_praktik = null;

        if ($examGradePortofolio) {
            $ukomGrade->portofolio_grade_id = $examGradePortofolio->id;
            if ($examGradePortofolio->score != null) {
                $ukomGrade->nb_portofolio = (((float) $examGradePortofolio->score ?? 0) * (float) $ukomFormula->portofolio_percentage) / 100;
            }
        } else
            $ukomGrade->nb_portofolio = null;

        if ($examGradeStudiKasus) {
            $ukomGrade->studi_kasus_grade_id = $examGradeStudiKasus->id;
            if ($examGradeStudiKasus->score != null) {
                $ukomGrade->nb_studi_kasus = (((float) $examGradeStudiKasus->score ?? 0) * (float) $ukomFormula->studi_kasus_percentage) / 100;
            }
        } else
            $ukomGrade->nb_studi_kasus = null;

        Log::debug("examCat: " . $ukomGrade->nb_cat);
        Log::debug("examWawancara: " . $ukomGrade->nb_wawancara);
        Log::debug("examSeminar: " . $ukomGrade->nb_seminar);
        Log::debug("examPraktik: " . $ukomGrade->nb_praktik);
        Log::debug("examPortofolio: " . $ukomGrade->nb_portofolio);

        $ukomGrade->ukt = ($ukomGrade->nb_cat ?? 0) + ($ukomGrade->nb_wawancara ?? 0) + ($ukomGrade->nb_seminar ?? 0) + ($ukomGrade->nb_praktik ?? 0) + ($ukomGrade->nb_portofolio ?? 0) + ($ukomGrade->nb_studi_kasus ?? 0);
        Log::debug("ukt: " . $ukomGrade->ukt);
        $ukomGrade->nb_ukt = ((float) $ukomGrade->ukt * (float) $ukomFormula->ukt_percentage) / 100;

        if (!$isMansoskulSkip) {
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
        } else {
            $ukomGrade->grade = $ukomGrade->ukt;
            if (
                // (float) $ukomGrade->grade >= (float) $ukomFormula->grade_threshold
                // &&
                (float) $ukomGrade->ukt >= (float) $ukomFormula->ukt_threshold
            ) {
                $ukomGrade->status = 'Lulus Uji Kompetensi';
                $ukomGrade->passed = true;
            } else {
                $ukomGrade->status = 'Tidak Lulus Uji Kompetensi';
                $ukomGrade->passed = false;
            }
        }

        $ukomGrade->room_ukom_id = $participantRoomUkom->room_id;
        $ukomGrade->participant_id = $participantRoomUkom->participant_id;

        if ($ukomGrade->id)
            $ukomGrade->save();
        else
            $ukomGrade->saveWithUuid();
    }

    private function getExamGrades($participant, $participantRoomUkom, ExamGradeService $examGradeService): array
    {
        return array_map(
            fn($type) => $examGradeService->findByExamTypeCodeAndRoomUkomIdParticipantNipLatest(
                $type,
                $participantRoomUkom->room_id,
                $participant->nip
            ),
            [
                ExamTypes::CAT->value,
                ExamTypes::WAWANCARA->value,
                ExamTypes::MAKALAH->value,
                ExamTypes::SEMINAR->value,
                ExamTypes::PRAKTIK->value,
                ExamTypes::PORTOFOLIO->value,
                ExamTypes::STUDI_KASUS->value,
            ]
        );
    }
}