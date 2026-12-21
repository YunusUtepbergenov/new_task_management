<?php

namespace App\Policies;

use App\Models\User;

class KpiPeriodPolicy
{
    /**
     * The director and deputies review the month's KPI: they open an employee's tasks, penalize
     * tasks that should not have scored, change scores and close the month.
     */
    public function review(User $user): bool
    {
        return $user->isDirector() || $user->isDeputy();
    }

    /**
     * Who opens the month's KPI list: those who review it, HR and the accountants, who pay the
     * bonus, and the research staff, whose KPI it is. Only reviewers change anything.
     */
    public function view(User $user): bool
    {
        return $this->exportAll($user) || $this->isResearchStaff($user);
    }

    /**
     * Who downloads the KPI table and every sector's tasks: the director, deputies, HR and the
     * accountants. The research staff download their own sector's tasks only.
     */
    public function exportAll(User $user): bool
    {
        return $this->review($user) || $user->isHR() || $user->isAccountant();
    }

    private function isResearchStaff(User $user): bool
    {
        return $user->sector_id !== null && in_array((int) $user->role_id, config('kpi.staff_role_ids'), true);
    }
}
