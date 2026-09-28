<?php

namespace App\Services\Customers;

use App\Models\CustomerCompany;
use App\Models\User;
use App\Services\WhatsApp\DepartmentHierarchyService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;

class CustomerCompanyAccess
{
    public function __construct(private readonly DepartmentHierarchyService $departments) {}

    public function applyVisibility(Builder|Relation $query, User $user): Builder|Relation
    {
        $query->where('customer_companies.organization_id', $user->organization_id);

        if ($user->hasGlobalManagementAccess()) {
            return $query;
        }

        $departmentIds = $this->departments->visibleDepartmentIdsForUser($user, (int) $user->organization_id);

        return $query->where(function (Builder $visible) use ($user, $departmentIds): void {
            $visible->whereNull('customer_companies.department_id')
                ->orWhere('customer_companies.responsible_user_id', $user->id)
                ->orWhereIn('customer_companies.department_id', $departmentIds !== [] ? $departmentIds : [-1]);
        });
    }

    public function canView(User $user, CustomerCompany $company): bool
    {
        if ((int) $user->organization_id !== (int) $company->organization_id) {
            return false;
        }

        if ($user->hasGlobalManagementAccess() || $company->department_id === null || (int) $company->responsible_user_id === (int) $user->id) {
            return true;
        }

        return in_array(
            (int) $company->department_id,
            $this->departments->visibleDepartmentIdsForUser($user, (int) $user->organization_id),
            true
        );
    }

    public function canManage(User $user, CustomerCompany $company): bool
    {
        if (! $user->canManageCustomerCompanies() || ! $this->canView($user, $company)) {
            return false;
        }

        if ($user->hasGlobalManagementAccess()) {
            return true;
        }

        if ($company->department_id === null) {
            return false;
        }

        return in_array((int) $company->department_id, $user->managedDepartmentIds((int) $user->organization_id), true);
    }

    public function canLinkContacts(User $user, CustomerCompany $company): bool
    {
        if ($this->canManage($user, $company)) {
            return true;
        }

        return $user->canCreateCustomerCompanies()
            && $company->department_id !== null
            && $this->canView($user, $company);
    }

    public function applyManageable(Builder $query, User $user): Builder
    {
        $query->where('customer_companies.organization_id', $user->organization_id);
        if (! $user->canManageCustomerCompanies()) {
            return $query->whereRaw('1 = 0');
        }
        if ($user->hasGlobalManagementAccess()) {
            return $query;
        }

        $departmentIds = $user->managedDepartmentIds((int) $user->organization_id);

        return $query->whereIn('customer_companies.department_id', $departmentIds !== [] ? $departmentIds : [-1]);
    }

    /** @return array<int, int> */
    public function visibleDepartmentIds(User $user): array
    {
        return $this->departments->visibleDepartmentIdsForUser($user, (int) $user->organization_id);
    }
}
