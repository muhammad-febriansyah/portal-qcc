<?php

namespace App\Actions\Proposals;

use App\Models\Project;
use App\Services\AuditService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Take a proposal out of the portal, whatever its status. The row is soft deleted, so a proposal
 * deleted by mistake can still be recovered from the database with its team and steps. A project
 * whose execution has started is refused.
 */
class DeleteProposal
{
    public function __construct(private readonly AuditService $audit) {}

    public function handle(Project $project): void
    {
        DB::transaction(function () use ($project): void {
            $project = Project::query()->lockForUpdate()->findOrFail($project->id);

            if ($project->executionHasStarted()) {
                throw ValidationException::withMessages(['proposal' => 'Proposal tidak bisa dihapus karena pengerjaan proyeknya sudah berjalan (step, evidence, laporan, risiko, tindakan, atau scoring sudah terisi).']);
            }

            $project->delete();

            $this->audit->record(
                'proposal.deleted',
                $project,
                before: ['status' => $project->proposal_status->value, 'title' => $project->title],
                subjectLabel: 'Proposal PRP-'.sprintf('%04d', $project->id),
            );
        });
    }
}
