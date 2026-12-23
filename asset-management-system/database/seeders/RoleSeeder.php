<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Models\User;
use App\Support\RbacCatalog;
use Illuminate\Database\Seeder;

class RoleSeeder extends Seeder
{
    /**
     * Seed the application's built-in roles and default RBAC permission matrix.
     */
    public function run(): void
    {
        $defaults = RbacCatalog::defaultRoleSettings();

        foreach ([
            User::ROLE_ADMIN => 'Administrator',
            User::ROLE_MANAGER => 'Manager',
            User::ROLE_EMPLOYEE => 'Employee',
            User::ROLE_ASSET_CONTROLLER => 'Asset Controller',
            User::ROLE_HR_ADMIN_STAFF => 'HR / Admin Staff',
            User::ROLE_IT_TECHNICIAN => 'Maintenance Technician',
            User::ROLE_MANAGEMENT_VIEWER => 'Management / Viewer',
            User::ROLE_FINANCE_OFFICER => 'Finance Officer',
        ] as $slug => $name) {
            $config = $defaults[$slug] ?? [];

            Role::query()->updateOrCreate(
                ['slug' => $slug],
                [
                    'name' => $name,
                    'data_scope' => $config['data_scope'] ?? Role::SCOPE_ALL,
                    'is_system' => $config['is_system'] ?? true,
                    'home_route' => $config['home_route'] ?? null,
                ],
            );
        }

        RbacCatalog::syncDefaults();
    }
}
