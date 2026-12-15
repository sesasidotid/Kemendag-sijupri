<?php

namespace Eyegil\SijupriMaintenance\Services;

use Eyegil\Base\Exceptions\BusinessException;
use Eyegil\Base\Pageable;
use Eyegil\SijupriMaintenance\Dtos\UnitKerjaDto;
use Eyegil\SijupriMaintenance\Models\UnitKerja;
use Illuminate\Support\Facades\DB;

class UnitKerjaService
{
    private const WORKFLOW_LABELS = [
        'formasi_task' => 'Pengajuan Formasi',
        'jf_task' => 'Pengajuan Data JF',
        'participant_ukom_task' => 'Pendaftaran UKom',
        'akp_task' => 'AKP',
        'ukom_resignation_task' => 'Pengunduran Diri UKom',
    ];

    public function findSearch(Pageable $pageable)
    {
        $pageable->addEqual('delete_flag', false);
        return $pageable->with(['instansi'])->searchHas(UnitKerja::class, ['instansi']);
    }

    public function findAll()
    {
        return UnitKerja::where('delete_flag', false)
            ->where('inactive_flag', false)
            ->get();
    }

    public function findById($id)
    {
        return UnitKerja::findOrThrowNotFound($id);
    }

    public function findByInstansiId($instansi_id)
    {
        return UnitKerja::where("instansi_id", $instansi_id)
            ->where('delete_flag', false)
            ->get();
    }

    /**
     * Ringkasan data yang masih memakai unit kerja ini.
     * Dipakai untuk menentukan apakah unit kerja boleh dihapus / dipindah instansi.
     */
    public function findUsage($id)
    {
        $this->findActiveById($id);

        $jf = DB::table('siap_jf')
            ->where('unit_kerja_id', $id)
            ->where('delete_flag', false)
            ->count();

        $userUnitKerja = DB::table('siap_user_unit_kerja')
            ->where('unit_kerja_id', $id)
            ->where('delete_flag', false)
            ->count();

        $formasi = DB::table('for_formasi')
            ->where('unit_kerja_id', $id)
            ->where('delete_flag', false)
            ->count();

        $pendingTaskRows = DB::table('wf_pending_task as pt')
            ->join('wf_object_task as ot', 'ot.id', '=', 'pt.object_task_id')
            ->where('pt.task_status', 'PENDING')
            ->where('pt.delete_flag', false)
            ->where(function ($query) use ($id) {
                $query->where('pt.object_group', $id)
                    ->orWhereRaw('ot.object::text like ?', ['%' . $id . '%']);
            })
            ->groupBy('pt.workflow_name')
            ->select('pt.workflow_name', DB::raw('count(*) as total'))
            ->get();

        $pendingTasks = $pendingTaskRows->map(function ($row) {
            return [
                'workflow_name' => $row->workflow_name,
                'label' => self::WORKFLOW_LABELS[$row->workflow_name] ?? $row->workflow_name,
                'total' => (int) $row->total,
            ];
        })->values()->all();

        $pendingTaskTotal = array_sum(array_column($pendingTasks, 'total'));

        return [
            'jf' => $jf,
            'user_unit_kerja' => $userUnitKerja,
            'formasi' => $formasi,
            'pending_task' => $pendingTaskTotal,
            'pending_task_list' => $pendingTasks,
            'can_delete' => ($jf + $userUnitKerja + $formasi + $pendingTaskTotal) === 0,
            'can_change_instansi' => ($jf + $userUnitKerja + $formasi) === 0,
        ];
    }

    public function save(UnitKerjaDto $unitKerjaDto)
    {
        return DB::transaction(function () use ($unitKerjaDto) {
            $userContext = user_context();

            $unitKerja = new UnitKerja();
            $unitKerja->fromArray($unitKerjaDto->toArray());
            $unitKerja->created_by = $userContext->id;

            $unitKerja->saveWithUUid();

            return $unitKerja;
        });
    }

    public function update(UnitKerjaDto $unitKerjaDto)
    {
        return DB::transaction(function () use ($unitKerjaDto) {
            $userContext = user_context();

            $unitKerja = $this->findActiveById($unitKerjaDto->id);

            if ($unitKerjaDto->instansi_id && $unitKerjaDto->instansi_id !== $unitKerja->instansi_id) {
                $usage = $this->findUsage($unitKerja->id);
                if (!$usage['can_change_instansi']) {
                    throw new BusinessException(
                        "Instansi tidak dapat diubah karena unit kerja masih memiliki " . $this->describeUsage($usage, false),
                        "UKJ-00002",
                        null,
                        422
                    );
                }
            }

            $unitKerja->fromArray($unitKerjaDto->toArray());
            $unitKerja->updated_by = $userContext->id;

            $unitKerja->save();

            return $unitKerja;
        });
    }

    public function delete($id)
    {
        return DB::transaction(function () use ($id) {
            $userContext = user_context();
            $unitKerja = $this->findActiveById($id);

            $usage = $this->findUsage($id);
            if (!$usage['can_delete']) {
                throw new BusinessException(
                    "Unit kerja tidak dapat dihapus karena masih memiliki " . $this->describeUsage($usage, true),
                    "UKJ-00003",
                    null,
                    422
                );
            }

            $unitKerja['updated_by'] = $userContext->id;
            $unitKerja['delete_flag'] = true;
            $unitKerja->save();

            return $unitKerja;
        });
    }

    private function findActiveById($id)
    {
        $unitKerja = $this->findById($id);
        if ($unitKerja->delete_flag) {
            throw new BusinessException("Unit kerja sudah dihapus", "UKJ-00001", null, 404);
        }
        return $unitKerja;
    }

    private function describeUsage(array $usage, bool $includePendingTask): string
    {
        $parts = [];
        if ($usage['jf'] > 0) $parts[] = $usage['jf'] . " JF";
        if ($usage['user_unit_kerja'] > 0) $parts[] = $usage['user_unit_kerja'] . " user unit kerja";
        if ($usage['formasi'] > 0) $parts[] = $usage['formasi'] . " data formasi";
        if ($includePendingTask) {
            foreach ($usage['pending_task_list'] as $task) {
                $parts[] = $task['total'] . " task " . $task['label'] . " yang masih pending";
            }
        }
        return implode(", ", $parts);
    }
}