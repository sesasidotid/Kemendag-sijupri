<?php

namespace Database\Seeders;

use Eyegil\SijupriUkom\Models\ParticipantUkom;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ParticipantUkomUpdateJenjangCodeSeeder extends Seeder
{
    private bool $dryRun = true; // ubah ke false setelah hasil dry run dicek

    public function run(): void
    {
        $list = [
            '198302242009031007' => 'JJ3',
            '198102042006041012' => 'JJ3',
            '197804272011011005' => 'JJ5',
            '198304122010012012' => 'JJ5',
            '198502102011012025' => 'JJ5',
            '197704122010011012' => 'JJ5',
            '197508062010011013' => 'JJ5',
            '197809202011011007' => 'JJ5',
            '197704132016051001' => 'JJ2',
        ];

        $problems = [];
        $changes = [];

        DB::transaction(function () use ($list, &$problems, &$changes) {
            foreach ($list as $nip => $jenjangCode) {
                $participant = ParticipantUkom::where('nip', $nip)
                    ->where('inactive_flag', false)
                    ->where('delete_flag', false)
                    ->latest('date_created')
                    ->first();

                if (! $participant) {
                    $problems[] = "$nip: peserta tidak ditemukan";
                    continue;
                }

                $old = $participant->next_jenjang_code;

                if ($old === $jenjangCode) {
                    continue; // sudah sesuai
                }

                $changes[] = [
                    'nip' => $nip,
                    'participant_id' => $participant->id,
                    'old' => $old,
                    'new' => $jenjangCode,
                ];

                if ($this->dryRun) {
                    continue;
                }

                ParticipantUkom::where('id', $participant->id)
                    ->update(['next_jenjang_code' => $jenjangCode]);
            }
        });

        Log::info('Ubah next_jenjang_code peserta UKOM', [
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