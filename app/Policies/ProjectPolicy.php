<?php

namespace App\Policies;

use App\Enums\ProposalStatus;
use App\Enums\ReportStatus;
use App\Models\MentoringReport;
use App\Models\Project;
use App\Models\User;

class ProjectPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('projects.viewAny');
    }

    public function view(User $user, Project $project): bool
    {
        return $user->can('projects.view')
            && Project::query()->visibleTo($user)->whereKey($project->getKey())->exists();
    }

    public function create(User $user): bool
    {
        return $user->can('projects.create');
    }

    public function update(User $user, Project $project): bool
    {
        if (! $user->can('projects.update')) {
            return false;
        }

        if ($project->proposer_id === $user->id && in_array($project->proposal_status, [ProposalStatus::Draft, ProposalStatus::RevisionRequired], true)) {
            return true;
        }

        if ($user->can('projects.viewAny')) {
            return true;
        }

        return in_array($project->proposal_status, [ProposalStatus::Draft, ProposalStatus::RevisionRequired], true)
            && $this->isActiveLeader($user, $project);
    }

    /**
     * Search team candidates: reviewers, or the Team Leader who proposed the project.
     */
    public function findCandidates(User $user, Project $project): bool
    {
        return $user->can('projects.view')
            && ($user->can('projects.viewAny')
                || ($user->hasRole('Team Leader') && $project->proposer_id === $user->id));
    }

    public function submit(User $user, Project $project): bool
    {
        return $user->can('projects.submit')
            && $project->proposer_id === $user->id;
    }

    /**
     * Put a proposal back to draft for its proposer.
     */
    public function reset(User $user, Project $project): bool
    {
        return $user->hasAnyRole(['Super Admin', 'Owner QCC'])
            && $user->can('projects.view')
            && $user->can('projects.viewAny');
    }

    /**
     * Delete a draft proposal; only the people who may reset one.
     */
    public function delete(User $user, Project $project): bool
    {
        return $this->reset($user, $project);
    }

    public function updateStep(User $user, Project $project): bool
    {
        return $user->can('projects.update') && $this->isActiveMember($user, $project);
    }

    public function submitStep(User $user, Project $project): bool
    {
        return $user->can('projects.submit') && $this->isActiveLeader($user, $project);
    }

    public function manageRisks(User $user, Project $project): bool
    {
        return $user->can('projects.update') && $this->isActiveMember($user, $project);
    }

    public function manageReports(User $user, Project $project): bool
    {
        return $user->can('projects.update') && $this->isActiveLeader($user, $project);
    }

    public function respondToMentoring(User $user, Project $project, MentoringReport $report): bool
    {
        if ($report->project_id !== $project->id || $report->status !== ReportStatus::Submitted) {
            return false;
        }

        $mentorAuthored = $report->assignment?->mentor_id === $report->created_by;

        return $mentorAuthored
            ? $this->manageReports($user, $project)
            : ($user->hasRole('Mentor') && $user->can('projects.view') && $this->isAssignedMentor($user, $project)
                && $report->project_mentor_id === $project->mentorAssignments()->where('mentor_id', $user->id)->where('status', 'ACTIVE')->value('id'));
    }

    public function writeMentoring(User $user, Project $project): bool
    {
        return ($user->hasRole('Mentor') && $user->can('projects.view') && $this->isAssignedMentor($user, $project))
            || ($user->can('projects.update') && $this->isActiveLeader($user, $project));
    }

    public function isAssignedMentor(User $user, Project $project): bool
    {
        return $project->mentorAssignments()->where('mentor_id', $user->id)->where('status', 'ACTIVE')->exists();
    }

    public function review(User $user, Project $project): bool
    {
        return $user->can('projects.review')
            && ($user->can('projects.viewAny') || $this->hasReviewAssignment($user, $project, ['proposal', 'steps', 'biweekly']));
    }

    /**
     * Mentors only decide proposals they were assigned as Div/LOB head.
     */
    public function reviewProposal(User $user, Project $project): bool
    {
        return $user->can('projects.review')
            && ($user->can('projects.viewAny') || $this->hasReviewAssignment($user, $project, ['proposal']));
    }

    public function approveProposal(User $user, Project $project): bool
    {
        return $user->can('projects.approve')
            && ($user->can('projects.viewAny') || $this->hasReviewAssignment($user, $project, ['proposal']));
    }

    public function reviewStep(User $user, Project $project): bool
    {
        if ($user->hasRole('Mentor') && $this->isAssignedMentor($user, $project)
            && $user->can('projects.view') && $user->can('projects.review')) {
            return true;
        }

        if ($user->actsOnlyAsMentor()) {
            return false;
        }

        return $user->can('projects.review')
            && ($user->can('projects.viewAny') || $this->hasReviewAssignment($user, $project, ['steps']));
    }

    public function approveStep(User $user, Project $project): bool
    {
        if ($user->hasRole('Mentor') && $this->isAssignedMentor($user, $project)
            && $user->can('projects.view') && $user->can('projects.review') && $user->can('projects.approve')) {
            return true;
        }

        if ($user->actsOnlyAsMentor()) {
            return false;
        }

        return $user->can('projects.approve')
            && ($user->can('projects.viewAny') || $this->hasReviewAssignment($user, $project, ['steps']));
    }

    public function reviewBiweekly(User $user, Project $project): bool
    {
        return ($user->can('projects.review')
                && ($user->can('projects.viewAny') || $this->hasReviewAssignment($user, $project, ['biweekly'])))
            || ($user->hasRole('Mentor')
                && $user->can('projects.view')
                && $this->isAssignedMentor($user, $project));
    }

    public function approve(User $user, Project $project): bool
    {
        return ! $user->actsOnlyAsMentor()
            && $user->can('projects.approve')
            && ($user->can('projects.viewAny') || $this->hasReviewAssignment($user, $project, ['proposal', 'steps']));
    }

    public function viewEvidence(User $user, Project $project): bool
    {
        return $user->can('evidence.view') && $this->view($user, $project);
    }

    public function uploadEvidence(User $user, Project $project): bool
    {
        return $user->can('evidence.upload')
            && ($user->can('projects.viewAny') || $this->isActiveMember($user, $project));
    }

    public function deleteEvidence(User $user, Project $project): bool
    {
        return $user->can('evidence.delete') && $this->view($user, $project);
    }

    public function runScoring(User $user, Project $project): bool
    {
        return $user->can('scoring.run') && $this->view($user, $project);
    }

    private function isActiveMember(User $user, Project $project): bool
    {
        return $project->members()
            ->where('users.id', $user->id)
            ->where('project_members.status', 'ACTIVE')
            ->whereNull('project_members.left_at')
            ->whereIn('project_members.role_in_project', ['LEADER', 'MEMBER'])
            ->exists();
    }

    private function isActiveLeader(User $user, Project $project): bool
    {
        return $project->members()->where('users.id', $user->id)->where('project_members.status', 'ACTIVE')
            ->whereNull('project_members.left_at')->where('project_members.role_in_project', 'LEADER')->exists();
    }

    /** @param list<string> $scopes */
    private function hasReviewAssignment(User $user, Project $project, array $scopes): bool
    {
        return $project->reviewAssignments()->active()
            ->where('reviewer_id', $user->id)
            ->whereIn('scope', $scopes)
            ->exists();
    }
}
