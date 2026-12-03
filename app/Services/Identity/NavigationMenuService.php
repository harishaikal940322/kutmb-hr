<?php

namespace App\Services\Identity;

use App\Http\Controllers\AnnualLeaveWorkflowController;
use App\Models\User;
use App\Services\Leave\PromotionCaseService;
use Illuminate\Support\Facades\DB;

class NavigationMenuService
{
    /** @return list<string> */
    public function visibleKeys(User $user): array
    {
        /** @var array<string, array{label: string, href: string, icon: string, permission: string, editable: bool}> $menus */
        $menus = config('iam.menus', []);
        $permissionMap = $this->permissionMap();
        $visible = [];

        foreach ($menus as $key => $menu) {
            if (in_array($key, ['organization.references.index', 'organization.offices.index', 'employees.index', 'employees.promotions.index', 'employees.self', 'leave.calendar.drafts.index', 'leave.policy.drafts.index', 'leave.annual.index', 'leave.annual.entitlements', 'leave.annual.year-end', 'leave.annual.promotions'], true) && ! app()->environment(['local', 'testing'])) {
                continue;
            }

            if ($key === 'users.index') {
                $permission = $menu['editable'] ? ($permissionMap[$key] ?? $menu['permission']) : $menu['permission'];
                $access = app(UserAdministrationAccess::class);
                if ($access->canManage($user) || ($access->canView($user) && $user->can($permission))) {
                    $visible[] = $key;
                }
                continue;
            }

            $permission = $menu['editable'] ? ($permissionMap[$key] ?? $menu['permission']) : $menu['permission'];

            if ($key === 'leave.annual.index') {
                if (AnnualLeaveWorkflowController::capabilities($user)['module']) {
                    $visible[] = $key;
                }
                continue;
            }

            if ($key === 'employees.promotions.index') {
                if ($user->can('hr.employees.view') && $user->can('hr.assignments.manage')) {
                    $visible[] = $key;
                }
                continue;
            }

            if ($key === 'leave.annual.promotions') {
                if (PromotionCaseService::canView($user)) {
                    $visible[] = $key;
                }
                continue;
            }

            if ($user->can($permission)) {
                $visible[] = $key;
            }
        }

        return $visible;
    }

    /** @return list<array{key: string, label: string, href: string, permission: string, editable: bool}> */
    public function rows(): array
    {
        /** @var array<string, array{label: string, href: string, icon: string, permission: string, editable: bool}> $menus */
        $menus = config('iam.menus', []);
        $permissionMap = $this->permissionMap();
        $rows = [];

        foreach ($menus as $key => $menu) {
            $rows[] = [
                'key' => $key,
                'label' => $menu['label'],
                'href' => $menu['href'],
                'permission' => $menu['editable'] ? ($permissionMap[$key] ?? $menu['permission']) : $menu['permission'],
                'editable' => $menu['editable'],
            ];
        }

        return $rows;
    }

    /** @return array<string, string> */
    private function permissionMap(): array
    {
        $rows = DB::table('menu_permission_assignments')
            ->join('permissions', 'permissions.id', '=', 'menu_permission_assignments.permission_id')
            ->get(['menu_permission_assignments.menu_key', 'permissions.code']);
        $map = [];

        foreach ($rows as $row) {
            $map[(string) $row->menu_key] = (string) $row->code;
        }

        return $map;
    }
}
