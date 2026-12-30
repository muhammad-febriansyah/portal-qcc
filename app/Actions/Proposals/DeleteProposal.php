<?php

namespace App\Actions\Proposals;

use App\Enums\ProposalStatus;
use App\Models\Project;
use App\Services\AuditService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Take a draft proposal out of the portal. The row is soft deleted, so a proposal deleted by
 * mistake can still be recovered from the database. Any other status is reset to draft first,
 * which refuses projects whose execution has started.
 */
class DeleteProposal
{
    public function __construct(private readonly AuditService $audit) {}

    public function handle(Project $project): void
    {
        DB::transaction(function () use ($project): void {
            $project = Project::query()->lockForUpdate()->findOrFail($project->id);

            if ($project->proposal_status !== ProposalStatus::Draft) {
                throw ValidationException::withMessages(['proposal' => 'Hanya proposal berstatus draft yang bisa dihapus. Reset ke draft dulu.']);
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
