<?php

namespace App\Actions\Proposals;

use App\Enums\ProposalStatus;
use App\Enums\StepStatus;
use App\Models\Project;
use App\Models\ReviewDecision;
use App\Models\ScoringRun;
use App\Models\TeamMatchingRun;
use App\Models\User;
use App\Notifications\ProposalWorkflowNotification;
use App\Services\AuditService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Put a proposal back to draft so its proposer can edit and submit it again. The content,
 * attachments, mentors and review history stay. An approved proposal also loses its team and
 * its untouched QCC steps, which are created again on the next approval. A project whose
 * execution has started is refused, so no work is ever lost.
 */
class ResetProposal
{
    public function __construct(private readonly AuditService $audit) {}

    public function handle(Project $project, User $actor, ?string $reason): void
    {
        DB::transaction(function () use ($project, $actor, $reason): void {
            $project = Project::query()->lockForUpdate()->findOrFail($project->id);

            if (! $project->proposal_status->canBeReset()) {
                throw ValidationException::withMessages(['proposal' => 'Proposal ini masih bisa diedit pengajunya, jadi tidak perlu direset.']);
            }

            if ($this->executionHasStarted($project)) {
                throw ValidationException::withMessages(['proposal' => 'Proposal tidak bisa direset karena pengerjaan proyeknya sudah berjalan (step, evidence, laporan, risiko, tindakan, atau scoring sudah terisi).']);
            }

            $previousStatus = $project->proposal_status;
            $reason = filled($reason) ? trim($reason) : null;
            $removedMemberIds = $project->members()->wherePivot('status', 'ACTIVE')->wherePivotNull('left_at')->pluck('users.id')->all();

            $project->steps()->delete();
            DB::table('project_members')
                ->where('project_id', $project->id)
                ->where('status', 'ACTIVE')
                ->whereNull('left_at')
                ->update(['status' => 'REMOVED', 'left_at' => now(), 'updated_at' => now()]);
            TeamMatchingRun::query()
                ->where('project_id', $project->id)
                ->update(['confirmed_by' => null, 'confirmed_at' => null]);

            $project->forceFill([
                'proposal_status' => ProposalStatus::Draft,
                'submitted_at' => null,
                'approved_at' => null,
                'lock_version' => $project->lock_version + 1,
            ])->save();

            ReviewDecision::query()->create([
                'project_id' => $project->id,
                'actor_id' => $actor->id,
                'decision' => 'RESET',
                'previous_status' => $previousStatus->value,
                'new_status' => ProposalStatus::Draft->value,
                'reason' => $reason,
                'decided_at' => now(),
            ]);

            $this->audit->record(
                'proposal.reset',
                $project,
                before: ['status' => $previousStatus->value, 'team' => $removedMemberIds],
                after: ['status' => ProposalStatus::Draft->value, 'team' => []],
                reason: $reason,
                subjectLabel: 'Proposal PRP-'.sprintf('%04d', $project->id),
            );

            if (ProposalWorkflowNotification::enabled()) {
                DB::afterCommit(fn () => $project->proposer?->notify(new ProposalWorkflowNotification(
                    $project->id,
                    'Proposal dikembalikan ke draft',
                    "Proposal {$project->title} dikembalikan ke draft. Edit proposal lalu ajukan kembali.".($reason === null ? '' : " Catatan: {$reason}"),
                    route('proposals.show', $project, false),
                    'RESET',
                )));
            }
        });
    }

    private function executionHasStarted(Project $project): bool
    {
        return $project->steps()
            ->where(fn (Builder $step): Builder => $step
                ->where('status', '!=', StepStatus::NotStarted->value)
                ->orWhere('lock_version', '>', 0)
                ->orWhereHas('histories'))
            ->exists()
            || $project->evidence()->exists()
            || $project->biweeklyReports()->exists()
            || $project->mentoringReports()->exists()
            || $project->risks()->exists()
            || $project->actionItems()->exists()
            || ScoringRun::query()->where('project_id', $project->id)->exists();
    }
}
