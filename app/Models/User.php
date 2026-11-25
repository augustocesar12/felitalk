<?php

namespace App\Models;

use App\Notifications\VerifyEmailViaBrevo;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail as MustVerifyEmailContract;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable implements MustVerifyEmailContract
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    public const ROLE_ADMIN = 'admin';

    public const ROLE_MANAGER = 'manager';

    public const ROLE_ATTENDANT = 'attendant';

    public const ROLE_RESPONSIBLE = 'responsible';

    public const ROLE_VIEWER = 'viewer';

    protected $fillable = [
        'organization_id',
        'name',
        'email',
        'phone',
        'password',
        'role',
        'is_active',
        'show_attendant_name_on_messages',
        'tutorials_enabled',
        'new_message_sound',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'is_platform_admin' => 'boolean',
            'show_attendant_name_on_messages' => 'boolean',
            'tutorials_enabled' => 'boolean',
            'new_message_sound' => 'boolean',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function sendEmailVerificationNotification(): void
    {
        $this->notify(new VerifyEmailViaBrevo);
    }

    public function departments(): BelongsToMany
    {
        return $this->belongsToMany(Department::class)
            ->withPivot(['organization_id', 'role', 'job_title', 'hierarchy_level', 'can_view_descendant_histories', 'can_manual_sell_event_tables', 'is_active'])
            ->withTimestamps();
    }

    public function activeDepartments(): BelongsToMany
    {
        return $this->departments()->wherePivot('is_active', true);
    }

    public function businessHours(): HasMany
    {
        return $this->hasMany(UserBusinessHour::class)
            ->orderBy('day_of_week')
            ->orderBy('interval_order');
    }

    public function assignedConversations(): HasMany
    {
        return $this->hasMany(Conversation::class, 'assigned_user_id');
    }

    public function responsibleCustomerCompanies(): HasMany
    {
        return $this->hasMany(CustomerCompany::class, 'responsible_user_id');
    }

    public function canManageCustomerCompanies(): bool
    {
        return $this->hasGlobalManagementAccess() || $this->managesAnyDepartment();
    }

    public function canCreateCustomerCompanies(): bool
    {
        return $this->is_active
            && ! $this->isViewer()
            && ($this->canManageCustomerCompanies() || $this->activeDepartments()->exists());
    }

    public function closedConversations(): HasMany
    {
        return $this->hasMany(Conversation::class, 'closed_by');
    }

    public function sentConversationMessages(): HasMany
    {
        return $this->hasMany(ConversationMessage::class, 'sender_user_id');
    }

    public function conversationEvents(): HasMany
    {
        return $this->hasMany(ConversationEvent::class);
    }

    public function tutorialProgress(): HasMany
    {
        return $this->hasMany(UserTutorialProgress::class);
    }

    public function isAdmin(): bool
    {
        return $this->role === self::ROLE_ADMIN;
    }

    public function isSuperAdmin(): bool
    {
        return $this->is_platform_admin === true && $this->is_active;
    }

    public function isManager(): bool
    {
        return $this->role === self::ROLE_MANAGER;
    }

    public function isAttendant(): bool
    {
        return $this->role === self::ROLE_ATTENDANT;
    }

    public function isResponsible(): bool
    {
        return $this->role === self::ROLE_RESPONSIBLE;
    }

    public function isViewer(): bool
    {
        return $this->role === self::ROLE_VIEWER;
    }

    public function hasFeature(string $feature): bool
    {
        return $this->organization?->hasFeature($feature) ?? false;
    }

    /**
     * @return array<string, string>
     */
    public static function roleOptions(): array
    {
        return [
            self::ROLE_ADMIN => 'Administrador',
            self::ROLE_MANAGER => 'Gestor',
            self::ROLE_RESPONSIBLE => 'Responsavel',
            self::ROLE_ATTENDANT => 'Atendente',
            self::ROLE_VIEWER => 'Visualizador',
        ];
    }

    public static function roleLabel(?string $role): string
    {
        return self::roleOptions()[$role ?? ''] ?? ucfirst((string) $role);
    }

    public function systemRoleLabel(): string
    {
        return self::roleLabel($this->role);
    }

    public function canManageCompanySettings(): bool
    {
        return $this->hasGlobalManagementAccess();
    }

    public function canManageWhatsappInstances(): bool
    {
        return $this->hasGlobalManagementAccess();
    }

    public function canManageMessageTemplates(): bool
    {
        return $this->hasGlobalManagementAccess() || $this->managesAnyDepartmentAsManager();
    }

    public function canManageDepartmentVariables(): bool
    {
        return $this->hasGlobalManagementAccess() || $this->managesAnyDepartment();
    }

    public function canManageStudents(): bool
    {
        return $this->hasGlobalManagementAccess() || $this->managesAnyDepartmentAsManager();
    }

    public function canManageContacts(): bool
    {
        return $this->hasGlobalManagementAccess() || $this->managesAnyDepartmentAsManager();
    }

    public function canManageAttendants(): bool
    {
        return $this->hasGlobalManagementAccess();
    }

    public function canManageStaffMembers(): bool
    {
        return $this->hasGlobalManagementAccess() || $this->managesHumanResourcesDepartment(asManagerOnly: true);
    }

    public function canAccessReports(): bool
    {
        return $this->hasGlobalManagementAccess() || $this->managesAnyDepartment();
    }

    public function hasGlobalManagementAccess(): bool
    {
        return $this->isAdmin() || ($this->isManager() && ! $this->hasRestrictedDepartmentManagerScope());
    }

    public function hasRestrictedDepartmentManagerScope(): bool
    {
        return ! $this->isAdmin() && $this->managesAnyDepartmentAsManager();
    }

    public function managesAnyDepartment(): bool
    {
        return $this->departments()
            ->wherePivot('is_active', true)
            ->wherePivotIn('role', ['responsible', 'manager'])
            ->exists();
    }

    public function managesAnyDepartmentAsManager(): bool
    {
        return $this->departments()
            ->wherePivot('is_active', true)
            ->wherePivot('role', 'manager')
            ->exists();
    }

    /**
     * @return array<int, int>
     */
    public function managedDepartmentIds(?int $organizationId = null): array
    {
        return $this->departments()
            ->wherePivot('is_active', true)
            ->wherePivotIn('role', ['responsible', 'manager'])
            ->when($organizationId, fn ($query) => $query->where('departments.organization_id', $organizationId))
            ->pluck('departments.id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * @return array<int, int>
     */
    public function managedDepartmentIdsAsManager(?int $organizationId = null): array
    {
        return $this->departments()
            ->wherePivot('is_active', true)
            ->wherePivot('role', 'manager')
            ->when($organizationId, fn ($query) => $query->where('departments.organization_id', $organizationId))
            ->pluck('departments.id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    public function managesHumanResourcesDepartment(?int $organizationId = null, bool $asManagerOnly = false): bool
    {
        $query = $this->departments()->wherePivot('is_active', true);

        if ($asManagerOnly) {
            $query->wherePivot('role', 'manager');
        } else {
            $query->wherePivotIn('role', ['responsible', 'manager']);
        }

        return $query
            ->when($organizationId, fn ($departmentQuery) => $departmentQuery->where('departments.organization_id', $organizationId))
            ->get(['departments.name', 'departments.slug', 'departments.hierarchy_name'])
            ->contains(function (Department $department) {
                $haystack = Str::of(
                    implode(' ', array_filter([
                        $department->name,
                        $department->slug,
                        $department->hierarchy_name,
                    ]))
                )->ascii()->lower()->toString();

                return str_contains($haystack, 'rh')
                    || str_contains($haystack, 'recursos humanos')
                    || str_contains($haystack, 'human resources');
            });
    }

    public function canAccessAttachmentPortal(): bool
    {
        if ($this->hasGlobalManagementAccess()) {
            return true;
        }

        return $this->departments()
            ->wherePivot('is_active', true)
            ->exists();
    }

    public function canAccessTicketModule(): bool
    {
        if ($this->hasGlobalManagementAccess()) {
            return true;
        }

        return $this->departments()
            ->wherePivot('is_active', true)
            ->where('departments.is_ticket_department', true)
            ->exists();
    }

    public function canManageEventSales(?int $departmentId = null): bool
    {
        if ($this->hasGlobalManagementAccess()) {
            return true;
        }

        $query = $this->departments()
            ->wherePivot('is_active', true)
            ->wherePivotIn('role', ['responsible', 'manager'])
            ->where('departments.event_table_sales_enabled', true);

        if ($departmentId !== null) {
            $query->where('departments.id', $departmentId);
        }

        return $query->exists();
    }

    public function canSellEventTables(int $departmentId): bool
    {
        return ! $this->isViewer() && ($this->hasGlobalManagementAccess() || $this->belongsToDepartment($departmentId));
    }

    public function canAccessManualEventSales(?int $departmentId = null): bool
    {
        if ($this->isViewer()) {
            return false;
        }
        if ($this->hasGlobalManagementAccess()) {
            return true;
        }

        return $this->departments()
            ->wherePivot('is_active', true)
            ->wherePivot('can_manual_sell_event_tables', true)
            ->wherePivot('role', '!=', 'viewer')
            ->where('departments.event_table_sales_enabled', true)
            ->when($departmentId !== null, fn ($query) => $query->where('departments.id', $departmentId))
            ->exists();
    }

    public function belongsToDepartment(int $departmentId): bool
    {
        return $this->departments()
            ->where('departments.id', $departmentId)
            ->wherePivot('is_active', true)
            ->exists();
    }

    public function isResponsibleForDepartment(int $departmentId): bool
    {
        return $this->departments()
            ->where('departments.id', $departmentId)
            ->wherePivot('is_active', true)
            ->wherePivotIn('role', ['responsible', 'manager'])
            ->exists();
    }
}
