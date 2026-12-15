<?php

namespace Database\Seeders;

use Eyegil\SijupriUkom\Models\ExamGrade;
use Eyegil\SijupriUkom\Models\ParticipantUkom;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ParticipantUkomUpdateExamGradeStudiKasusSeeder extends Seeder
{
    private bool $dryRun = true; // ubah ke false setelah hasil dry run dicek

    public function run(): void
    {
        $list = [
            '198601042010031001' => 75,
            '198908022015031003' => 75,
            '198112092010011015' => 85,
            '198209232011011004' => 90,
            '199704062020122012' => 98,
            '199402022019031009' => 90,
            '198110122014031001' => 90,
            '199008242015031001' => 65,
            '198408062006041004' => 70,
            '198406032010011009' => 66,
            '198302242009031007' => 80,
            '198102042006041012' => 95,
            '197804272011011005' => 70,
            '198304122010012012' => 80,
            '198502102011012025' => 80,
            '197704122010011012' => 80,
            '198103142015041001' => 70,
            '197701032010012001' => 87,
            '197904042009092002' => 95,
            '198502042015042001' => 97,
            '197702182001121002' => 95,
            '197508062010011013' => 97,
            '197809202011011007' => 90,
            '198811212011011003' => 60,
            '197704132016051001' => 85,
            '197609152006041018' => 85,
            '197404012009011009' => 95

        ];

        $problems = [];
        $changes = [];

        DB::transaction(function () use ($list, &$problems, &$changes) {
            foreach ($list as $nip => $newScore) {
                $participant = ParticipantUkom::where('nip', $nip)
                    ->where('inactive_flag', false)
                    ->where('delete_flag', false)
                    ->latest('date_created')
                    ->first();

                if (! $participant) {
                    $problems[] = "$nip: peserta tidak ditemukan";
                    continue;
                }

                $grades = ExamGrade::where('participant_id', $participant->id)
                    ->where('inactive_flag', false)
                    ->where('delete_flag', false)
                    ->whereHas('examSchedule', fn ($q) => $q->where('exam_type_code', 'STUDI_KASUS'))
                    ->get();

                if ($grades->count() !== 1) {
                    $problems[] = "$nip: ExamGrade studi kasus aktif = {$grades->count()} (harus tepat 1)";
                    continue;
                }

                $grade = $grades->first();

                $changes[] = [
                    'nip' => $nip,
                    'participant_id' => $participant->id,
                    'exam_grade_id' => $grade->id,
                    'old' => $grade->score,
                    'new' => $newScore,
                ];

                if ($this->dryRun) {
                    continue;
                }

                ExamGrade::where('id', $grade->id)->update(['score' => $newScore]);
            }
        });

        Log::info('Ubah nilai studi kasus peserta UKOM', [
            'dry_run' => $this->dryRun,
            'changes' => $changes,
        ]);

        foreach ($changes as $c) {
            $this->command?->info(json_encode($c));
        }
        foreach ($problems as $p) {
            Log::warning($p);
            $this->command?->warn($p);
        }

        $this->command?->info(
            ($this->dryRun ? '[DRY RUN] ' : '') . count($changes) . ' peserta diubah, ' . count($problems) . ' masalah.'
        );
    }
}