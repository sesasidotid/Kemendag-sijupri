<?php

namespace Database\Seeders;

use Carbon\Carbon;
use Eyegil\SijupriUkom\Models\ParticipantUkom;
use Eyegil\WorkflowBase\Models\PendingTask;
use Eyegil\WorkflowBase\Models\ProcessInstance;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class RollbackUkomVerification extends Seeder
{
    public static function run(): void
    {
        DB::transaction(function () {
            $participantList = ParticipantUkom::whereBetween("date_created", [
                Carbon::parse("2026-07-22 09:24:00"),
                Carbon::parse("2026-07-22 09:26:00"),
            ])->get();

            if ($participantList->count() !== 182) {
                throw new \RuntimeException(
                    "Expected 182 participants, found {$participantList->count()}."
                );
            }

            foreach ($participantList as $participant) {
                $pendingTask = PendingTask::where("workflow_template", "approvalUkom")
                    ->where("object_id", $participant->id)
                    ->latest("date_created")
                    ->first();

                if (!$pendingTask) {
                    throw new \RuntimeException(
                        "pending task for participant with nip {$participant->nip} not found || (objectId = {$participant->id})"
                    );
                }

                if ($pendingTask->task_status !== "COMPLETED") {
                    throw new \RuntimeException(
                        "Unexpected workflow status for PendingTask {$pendingTask->id}"
                    );
                }

                $updated = ProcessInstance::where("id", $pendingTask->instance_id)->update([
                    "is_completed" => false,
                    "current_flow_name" => $pendingTask->flow_name,
                    "current_element_id" => $pendingTask->flow_id,
                ]);

                if ($updated !== 1) {
                    throw new \RuntimeException(
                        "ProcessInstance {$pendingTask->instance_id} not found."
                    );
                }

                Log::info('Reverting participant', [
                    'participant_id' => $participant->id,
                    'nip' => $participant->nip,
                    'pending_task_id' => $pendingTask->id,
                    'instance_id' => $pendingTask->instance_id,
                ]);

                $pendingTask->task_status = "PENDING";
                $pendingTask->save();

                if (!$participant->delete()) {
                    throw new \RuntimeException(
                        "Failed to delete participant {$participant->id}"
                    );
                }
            }
        });
    }
}
