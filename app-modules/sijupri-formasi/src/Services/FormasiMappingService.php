<?php

namespace Eyegil\SijupriFormasi\Services;

use Eyegil\SijupriFormasi\Dtos\FormasiMappingDto;
use Eyegil\SijupriFormasi\Enums\FormasiStatus;
use Eyegil\SijupriFormasi\Models\Formasi;
use Eyegil\SijupriFormasi\Models\FormasiDetail;
use Eyegil\SijupriFormasi\Models\FormasiMapping;
use Eyegil\SijupriUkom\Models\ParticipantUkom;
use Eyegil\SijupriUkom\Models\UkomGrade;
use Eyegil\SijupriUkom\Services\ParticipantRoomUkomService;
use Eyegil\SijupriUkom\Services\ParticipantUkomService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class FormasiMappingService
{
    public function __construct(
        private FormasiService $formasiService,
        private FormasiDetailService $formasiDetailService,
        private ParticipantUkomService $participantUkomService
    ) {
    }

    /**
     * Sinkronisasi mapping untuk seluruh Formasi yang berstatus ACTIVE.
     * Dipanggil dari scheduler (tanpa parameter).
     */
    public function syncAllActiveFormasi(): void
    {
        $formasiIds = Formasi::query()
            ->where('formasi_status', FormasiStatus::ACTIVE->value)
            ->pluck('id');

        foreach ($formasiIds as $formasiId) {
            try {
                $this->syncByFormasi($formasiId);
            } catch (\Throwable $th) {
                Log::error("Gagal sync mapping untuk formasi {$formasiId}: " . $th->getMessage());
            }
        }
    }

    /**
     * Sinkronisasi seluruh mapping berdasarkan Formasi ACTIVE
     */
    public function syncByFormasi(string $formasiId): void
    {
        DB::transaction(function () use ($formasiId) {
            $formasi = $this->formasiService->findById($formasiId);

            // hapus mapping lama
            $this->deleteByFormasi($formasiId);

            $details = $this->formasiDetailService->findByFormasiId($formasiId);

            foreach ($details as $detail) {
                $this->syncDetail($formasi, $detail);
            }
        });
    }

    /**
     * Sinkronisasi mapping untuk satu ParticipantUkom
     *
     * Dipanggil misalnya setelah UkomGrade participant di-update (baru lulus / retake).
     * Mapping dicari berdasarkan:
     * - Formasi yang unit_kerja_id-nya sama dengan unit_kerja_id participant
     * - Formasi berstatus ACTIVE
     * - FormasiDetail yang jabatan_code-nya sama dengan next_jabatan_code participant
     * - Participant harus punya UkomGrade dengan passed = true (ambil yang paling baru)
     */
    public function syncByParticipant(string $participantId): void
    {
        DB::transaction(function () use ($participantId) {
            $participant = $this->participantUkomService->findById($participantId);

            // hapus mapping lama punya participant ini dulu
            $this->deleteByParticipant($participantId);

            // ambil UkomGrade lulus terbaru (antisipasi is_mengulang / retake)
            $grade = UkomGrade::query()
                ->where('participant_id', $participantId)
                ->where('passed', true)
                ->where('status', 'Lulus Uji Kompetensi')
                ->orderByDesc('date_created')
                ->first();

            if (!$grade) {
                // belum lulus, tidak perlu mapping
                return;
            }

            // cari FormasiDetail yang cocok lewat Formasi ACTIVE milik unit kerja participant
            $detail = FormasiDetail::query()
                ->where('jabatan_code', $participant->next_jabatan_code)
                ->whereHas('formasi', function ($q) use ($participant) {
                    $q->where('unit_kerja_id', $participant->unit_kerja_id)
                    ->where('formasi_status', FormasiStatus::ACTIVE->value);
                })
                ->first();

            if (!$detail) {
                // tidak ada formasi aktif yang cocok
                return;
            }

            $mappingDto = (new FormasiMappingDto())->fromArray([
                'formasi_detail_id' => $detail->id,
                'participant_id' => $participantId,
                'ukom_grade_id' => $grade->id,
            ]);

            $this->create($mappingDto);
        });
    }

    /**
     * Sinkronisasi satu detail formasi
     *
     * Mapping dibuat untuk ParticipantUkom yang:
     * - unit_kerja_id-nya sama dengan unit_kerja_id milik Formasi
     * - next_jabatan_code-nya sama dengan jabatan_code milik FormasiDetail
     * - punya UkomGrade dengan passed = true (diambil yang paling baru bila lebih dari satu / mengulang)
     */
    protected function syncDetail(Formasi $formasi, FormasiDetail $detail): void
    {
        $participantIds = ParticipantUkom::query()
            ->where('unit_kerja_id', $formasi->unit_kerja_id)
            ->where('next_jabatan_code', $detail->jabatan_code)
            ->pluck('id');

        if ($participantIds->isEmpty()) {
            return;
        }

        // ambil UkomGrade lulus terbaru per participant (antisipasi is_mengulang / retake)
        $passedGrades = UkomGrade::query()
            ->whereIn('participant_id', $participantIds)
            ->where('passed', true)
            ->where('status', 'Lulus Uji Kompetensi')
            ->orderByDesc('date_created')
            ->get()
            ->unique('participant_id');

        foreach ($passedGrades as $grade) {
            // safety: jangan bikin mapping dobel untuk participant yang sama
            if ($this->existsByParticipant($grade->participant_id)) {
                continue;
            }

            $mappingDto = (new FormasiMappingDto())->fromArray([
                'formasi_detail_id' => $detail->id,
                'participant_id' => $grade->participant_id,
                'ukom_grade_id' => $grade->id,
            ]);

            $this->create($mappingDto);
        }
    }

    /**
     * Create record mapping
     */
    public function create(FormasiMappingDto $dto)
    {
        $dto->validateCreate();

        $mapping = new FormasiMapping();
        $mapping->fill((array) $dto);
        $mapping->saveWithUUid();

        return $mapping;
    }

    public function deleteByFormasi(string $formasiId): void
    {
        FormasiMapping::whereHas('formasiDetail', function ($q) use ($formasiId) {
            $q->where('formasi_id', $formasiId);
        })->delete();
    }

    public function deleteByParticipant(string $participantId): void
    {
        FormasiMapping::where('participant_id', $participantId)->delete();
    }

    public function findByParticipant(string $participantId)
    {
        return FormasiMapping::where('participant_id', $participantId)->first();
    }

    public function existsByParticipant(string $participantId): bool
    {
        return FormasiMapping::where('participant_id', $participantId)->exists();
    }

    public function countByFormasiDetail(string $formasiDetailId): int
    {
        return FormasiMapping::where('formasi_detail_id', $formasiDetailId)->count();
    }

    public function testScheduler()
    {
        Log::info('dapapdada');
    }
}
