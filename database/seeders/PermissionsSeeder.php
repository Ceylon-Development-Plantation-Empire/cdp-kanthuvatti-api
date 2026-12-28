<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class PermissionsSeeder extends Seeder
{
    /** Permissions no role receives just because it exists. */
    private const NOT_AUTOMATIC = ['Loan Written Off Override', 'Loan Product Default Override'];

    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $permissions = [
            /* Access Management */
            ['name' => 'Permission Index', 'group_name' => 'Access Management Permissions'],
            ['name' => 'Permission Create', 'group_name' => 'Access Management Permissions'],
            ['name' => 'Permission Update', 'group_name' => 'Access Management Permissions'],
            ['name' => 'Permission Delete', 'group_name' => 'Access Management Permissions'],

            ['name' => 'Role Index', 'group_name' => 'Access Management Permissions'],
            ['name' => 'Role Create', 'group_name' => 'Access Management Permissions'],
            ['name' => 'Role Update', 'group_name' => 'Access Management Permissions'],
            ['name' => 'Role Delete', 'group_name' => 'Access Management Permissions'],

            /* User Management */
            ['name' => 'User Index', 'group_name' => 'User Management Permissions'],
            ['name' => 'User Create', 'group_name' => 'User Management Permissions'],
            ['name' => 'User Update', 'group_name' => 'User Management Permissions'],
            ['name' => 'User Delete', 'group_name' => 'User Management Permissions'],
            ['name' => 'User Toggle Status', 'group_name' => 'User Management Permissions'],

            /* Country Management */
            ['name' => 'Country Index', 'group_name' => 'Country Management Permissions'],
            ['name' => 'Country Create', 'group_name' => 'Country Management Permissions'],
            ['name' => 'Country Update', 'group_name' => 'Country Management Permissions'],
            ['name' => 'Country Delete', 'group_name' => 'Country Management Permissions'],
            ['name' => 'Country Toggle Status', 'group_name' => 'Country Management Permissions'],

            /* Province Management */
            ['name' => 'Province Index', 'group_name' => 'Province Management Permissions'],
            ['name' => 'Province Create', 'group_name' => 'Province Management Permissions'],
            ['name' => 'Province Update', 'group_name' => 'Province Management Permissions'],
            ['name' => 'Province Delete', 'group_name' => 'Province Management Permissions'],
            ['name' => 'Province Toggle Status', 'group_name' => 'Province Management Permissions'],

            /* Zonal Management */
            ['name' => 'Zonal Index', 'group_name' => 'Zonal Management Permissions'],
            ['name' => 'Zonal Create', 'group_name' => 'Zonal Management Permissions'],
            ['name' => 'Zonal Update', 'group_name' => 'Zonal Management Permissions'],
            ['name' => 'Zonal Delete', 'group_name' => 'Zonal Management Permissions'],
            ['name' => 'Zonal Toggle Status', 'group_name' => 'Zonal Management Permissions'],

            /* Region Management */
            ['name' => 'Region Index', 'group_name' => 'Region Management Permissions'],
            ['name' => 'Region Create', 'group_name' => 'Region Management Permissions'],
            ['name' => 'Region Update', 'group_name' => 'Region Management Permissions'],
            ['name' => 'Region Delete', 'group_name' => 'Region Management Permissions'],
            ['name' => 'Region Toggle Status', 'group_name' => 'Region Management Permissions'],

            /* Branch Management */
            ['name' => 'Branch Index', 'group_name' => 'Branch Management Permissions'],
            ['name' => 'Branch Create', 'group_name' => 'Branch Management Permissions'],
            ['name' => 'Branch Update', 'group_name' => 'Branch Management Permissions'],
            ['name' => 'Branch Delete', 'group_name' => 'Branch Management Permissions'],
            ['name' => 'Branch Toggle Status', 'group_name' => 'Branch Management Permissions'],

            /* Department Management */
            ['name' => 'Department Index', 'group_name' => 'Department Management Permissions'],
            ['name' => 'Department Create', 'group_name' => 'Department Management Permissions'],
            ['name' => 'Department Update', 'group_name' => 'Department Management Permissions'],
            ['name' => 'Department Delete', 'group_name' => 'Department Management Permissions'],
            ['name' => 'Department Toggle Status', 'group_name' => 'Department Management Permissions'],

            /* Designation Management */
            ['name' => 'Designation Index', 'group_name' => 'Designation Management Permissions'],
            ['name' => 'Designation Create', 'group_name' => 'Designation Management Permissions'],
            ['name' => 'Designation Update', 'group_name' => 'Designation Management Permissions'],
            ['name' => 'Designation Delete', 'group_name' => 'Designation Management Permissions'],
            ['name' => 'Designation Toggle Status', 'group_name' => 'Designation Management Permissions'],

            /* Group Management */
            ['name' => 'Group Index', 'group_name' => 'Group Management Permissions'],
            ['name' => 'Group Create', 'group_name' => 'Group Management Permissions'],
            ['name' => 'Group Update', 'group_name' => 'Group Management Permissions'],
            ['name' => 'Group Delete', 'group_name' => 'Group Management Permissions'],
            ['name' => 'Group Toggle Status', 'group_name' => 'Group Management Permissions'],

            /* Document Type Management */
            ['name' => 'Document Type Index', 'group_name' => 'Document Type Management Permissions'],
            ['name' => 'Document Type Create', 'group_name' => 'Document Type Management Permissions'],
            ['name' => 'Document Type Update', 'group_name' => 'Document Type Management Permissions'],
            ['name' => 'Document Type Delete', 'group_name' => 'Document Type Management Permissions'],
            ['name' => 'Document Type Toggle Status', 'group_name' => 'Document Type Management Permissions'],

            /* Setting Management */
            ['name' => 'Setting Index', 'group_name' => 'Setting Management Permissions'],
            ['name' => 'Setting Update', 'group_name' => 'Setting Management Permissions'],

            /* Territory Management */
            ['name' => 'Territory Index', 'group_name' => 'Territory Management Permissions'],
            ['name' => 'Territory Create', 'group_name' => 'Territory Management Permissions'],
            ['name' => 'Territory Update', 'group_name' => 'Territory Management Permissions'],
            ['name' => 'Territory Delete', 'group_name' => 'Territory Management Permissions'],
            ['name' => 'Territory Toggle Status', 'group_name' => 'Territory Management Permissions'],

            /* Approval Level Management */
            ['name' => 'Approval Level Index', 'group_name' => 'Approval Level Management Permissions'],
            ['name' => 'Approval Level Create', 'group_name' => 'Approval Level Management Permissions'],
            ['name' => 'Approval Level Update', 'group_name' => 'Approval Level Management Permissions'],
            ['name' => 'Approval Level Delete', 'group_name' => 'Approval Level Management Permissions'],
            ['name' => 'Approval Level Toggle Status', 'group_name' => 'Approval Level Management Permissions'],

            /* Loan approval levels */
            ['name' => 'Loan Approve Level 1', 'group_name' => 'Loan Management Permissions'],
            ['name' => 'Loan Approve Level 2', 'group_name' => 'Loan Management Permissions'],

            /* Member approval levels */
            ['name' => 'Member Approve Level 1', 'group_name' => 'Member Management Permissions'],

            /* Account */
            ['name' => 'User Logout Everywhere', 'group_name' => 'User Management Permissions'],
            ['name' => 'User View ID Number', 'group_name' => 'User Management Permissions'],

            /* Repayment Plan Management */
            ['name' => 'Repayment Plan Index', 'group_name' => 'Repayment Plan Management Permissions'],
            ['name' => 'Repayment Plan Create', 'group_name' => 'Repayment Plan Management Permissions'],
            ['name' => 'Repayment Plan Update', 'group_name' => 'Repayment Plan Management Permissions'],
            ['name' => 'Repayment Plan Delete', 'group_name' => 'Repayment Plan Management Permissions'],
            ['name' => 'Repayment Plan Toggle Status', 'group_name' => 'Repayment Plan Management Permissions'],
            ['name' => 'Repayment Plan Approve', 'group_name' => 'Repayment Plan Management Permissions'],
            ['name' => 'Repayment Plan Activate', 'group_name' => 'Repayment Plan Management Permissions'],

            /* Loans (the rest arrive with the loan module) */
            ['name' => 'Loan Create', 'group_name' => 'Loan Management Permissions'],
            ['name' => 'Loan Index', 'group_name' => 'Loan Management Permissions'],
            ['name' => 'Loan Update', 'group_name' => 'Loan Management Permissions'],
            ['name' => 'Loan Delete', 'group_name' => 'Loan Management Permissions'],
            ['name' => 'Loan Submit', 'group_name' => 'Loan Management Permissions'],
            ['name' => 'Loan Review', 'group_name' => 'Loan Management Permissions'],
            ['name' => 'Loan Put On Hold', 'group_name' => 'Loan Management Permissions'],
            ['name' => 'Loan Reopen Request', 'group_name' => 'Loan Management Permissions'],
            ['name' => 'Loan Reopen Approve', 'group_name' => 'Loan Management Permissions'],
            ['name' => 'Loan Reject', 'group_name' => 'Loan Management Permissions'],
            ['name' => 'Loan Cancel', 'group_name' => 'Loan Management Permissions'],
            ['name' => 'Loan Collect Fee', 'group_name' => 'Loan Management Permissions'],
            ['name' => 'Loan Disburse', 'group_name' => 'Loan Management Permissions'],
            ['name' => 'Group Loan Index', 'group_name' => 'Group Loan Management Permissions'],
            ['name' => 'Group Loan Create', 'group_name' => 'Group Loan Management Permissions'],
            ['name' => 'Group Loan Delete', 'group_name' => 'Group Loan Management Permissions'],
            ['name' => 'Loan Rate Above Max', 'group_name' => 'Loan Management Permissions'],
            ['name' => 'Loan Written Off Override', 'group_name' => 'Loan Management Permissions'],
            ['name' => 'Document Template Index', 'group_name' => 'Document Template Management Permissions'],
            ['name' => 'Document Template Create', 'group_name' => 'Document Template Management Permissions'],
            ['name' => 'Document Template Update', 'group_name' => 'Document Template Management Permissions'],
            ['name' => 'Document Template Delete', 'group_name' => 'Document Template Management Permissions'],
            ['name' => 'Document Template Preview', 'group_name' => 'Document Template Management Permissions'],
            ['name' => 'Document Template Publish', 'group_name' => 'Document Template Management Permissions'],
            ['name' => 'Document Index', 'group_name' => 'Document Management Permissions'],
            ['name' => 'Document Print', 'group_name' => 'Document Management Permissions'],
            ['name' => 'Document Reprint', 'group_name' => 'Document Management Permissions'],
            ['name' => 'Document Download', 'group_name' => 'Document Management Permissions'],
            ['name' => 'Signed Copy Upload', 'group_name' => 'Document Management Permissions'],
            ['name' => 'Signed Copy Verify', 'group_name' => 'Document Management Permissions'],
            ['name' => 'Loan Backdate', 'group_name' => 'Loan Management Permissions'],
            ['name' => 'Loan Reschedule', 'group_name' => 'Loan Management Permissions'],
            ['name' => 'Loan Write Off', 'group_name' => 'Loan Management Permissions'],
            ['name' => 'Loan Close', 'group_name' => 'Loan Management Permissions'],
            ['name' => 'Collection Index', 'group_name' => 'Collection Management Permissions'],
            ['name' => 'Collection Create', 'group_name' => 'Collection Management Permissions'],
            ['name' => 'Collection Submit', 'group_name' => 'Collection Management Permissions'],
            ['name' => 'Collection Verify', 'group_name' => 'Collection Management Permissions'],
            ['name' => 'Collection Send Back', 'group_name' => 'Collection Management Permissions'],
            ['name' => 'Collection Direct Payment', 'group_name' => 'Collection Management Permissions'],
            ['name' => 'Collection Reverse', 'group_name' => 'Collection Management Permissions'],
            ['name' => 'Collection Backdate', 'group_name' => 'Collection Management Permissions'],

            /* Centre Management */
            ['name' => 'Centre Index', 'group_name' => 'Centre Management Permissions'],
            ['name' => 'Centre Create', 'group_name' => 'Centre Management Permissions'],
            ['name' => 'Centre Update', 'group_name' => 'Centre Management Permissions'],
            ['name' => 'Centre Delete', 'group_name' => 'Centre Management Permissions'],
            ['name' => 'Centre Toggle Status', 'group_name' => 'Centre Management Permissions'],
            ['name' => 'Centre Change Leader', 'group_name' => 'Centre Management Permissions'],

            /* Member Group Category Management */
            ['name' => 'Member Group Category Index', 'group_name' => 'Member Group Category Management Permissions'],
            ['name' => 'Member Group Category Create', 'group_name' => 'Member Group Category Management Permissions'],
            ['name' => 'Member Group Category Update', 'group_name' => 'Member Group Category Management Permissions'],
            ['name' => 'Member Group Category Delete', 'group_name' => 'Member Group Category Management Permissions'],
            ['name' => 'Member Group Category Toggle Status', 'group_name' => 'Member Group Category Management Permissions'],
            ['name' => 'Member Transfer', 'group_name' => 'Member Management Permissions'],

            /* Member Group Report */
            ['name' => 'Member Group Report Index', 'group_name' => 'Member Group Report Management Permissions'],
            ['name' => 'Member Group Report Export', 'group_name' => 'Member Group Report Management Permissions'],

            /* Member Group Management */
            ['name' => 'Member Group Index', 'group_name' => 'Member Group Management Permissions'],
            ['name' => 'Member Group Create', 'group_name' => 'Member Group Management Permissions'],
            ['name' => 'Member Group Update', 'group_name' => 'Member Group Management Permissions'],
            ['name' => 'Member Group Delete', 'group_name' => 'Member Group Management Permissions'],
            ['name' => 'Member Group Toggle Status', 'group_name' => 'Member Group Management Permissions'],
            ['name' => 'Member Group Change Leader', 'group_name' => 'Member Group Management Permissions'],

            /* Member Management */
            ['name' => 'Member Index', 'group_name' => 'Member Management Permissions'],
            ['name' => 'Member Create', 'group_name' => 'Member Management Permissions'],
            ['name' => 'Member Update', 'group_name' => 'Member Management Permissions'],
            ['name' => 'Member Delete', 'group_name' => 'Member Management Permissions'],
            ['name' => 'Member Toggle Status', 'group_name' => 'Member Management Permissions'],
            ['name' => 'Member View Identity', 'group_name' => 'Member Management Permissions'],
            ['name' => 'Member Restore', 'group_name' => 'Member Management Permissions'],
            ['name' => 'Member View Bank Account', 'group_name' => 'Member Management Permissions'],
            ['name' => 'Member Exit Group', 'group_name' => 'Member Management Permissions'],
            ['name' => 'Member Submit', 'group_name' => 'Member Management Permissions'],
            ['name' => 'Member Review', 'group_name' => 'Member Management Permissions'],
            ['name' => 'Member Put On Hold', 'group_name' => 'Member Management Permissions'],
            ['name' => 'Member Reopen Request', 'group_name' => 'Member Management Permissions'],
            ['name' => 'Member Reopen Approve', 'group_name' => 'Member Management Permissions'],
            ['name' => 'Member Reject', 'group_name' => 'Member Management Permissions'],

            /* Member Document Management */
            ['name' => 'Member Document Index', 'group_name' => 'Member Document Management Permissions'],
            ['name' => 'Member Document Create', 'group_name' => 'Member Document Management Permissions'],
            ['name' => 'Member Document Update', 'group_name' => 'Member Document Management Permissions'],
            ['name' => 'Member Document Delete', 'group_name' => 'Member Document Management Permissions'],
            ['name' => 'Member Document Download', 'group_name' => 'Member Document Management Permissions'],
            ['name' => 'Member Document Preview', 'group_name' => 'Member Document Management Permissions'],
            ['name' => 'Member Document Verify', 'group_name' => 'Member Document Management Permissions'],

            /* Loan Document Management */
            ['name' => 'Loan Document Index', 'group_name' => 'Loan Document Management Permissions'],
            ['name' => 'Loan Document Create', 'group_name' => 'Loan Document Management Permissions'],
            ['name' => 'Loan Document Update', 'group_name' => 'Loan Document Management Permissions'],
            ['name' => 'Loan Document Delete', 'group_name' => 'Loan Document Management Permissions'],
            ['name' => 'Loan Document Download', 'group_name' => 'Loan Document Management Permissions'],
            ['name' => 'Loan Document Preview', 'group_name' => 'Loan Document Management Permissions'],
            ['name' => 'Loan Document Verify', 'group_name' => 'Loan Document Management Permissions'],

            /* Custom Field Management */
            ['name' => 'Custom Field Index', 'group_name' => 'Custom Field Management Permissions'],
            ['name' => 'Custom Field Create', 'group_name' => 'Custom Field Management Permissions'],
            ['name' => 'Custom Field Update', 'group_name' => 'Custom Field Management Permissions'],
            ['name' => 'Custom Field Delete', 'group_name' => 'Custom Field Management Permissions'],
            ['name' => 'Custom Field Toggle Status', 'group_name' => 'Custom Field Management Permissions'],

            /* Activity Log Management */
            ['name' => 'Activity Log Index', 'group_name' => 'Activity Log Management Permissions'],

            /* Employee Hierarchy Management */
            ['name' => 'Employee Hierarchy View', 'group_name' => 'Employee Hierarchy Management Permissions'],
            ['name' => 'Employee Hierarchy Reassign', 'group_name' => 'Employee Hierarchy Management Permissions'],

            /* System Notifications Management */
            ['name' => 'Notification Index', 'group_name' => 'System Notifications Management Permissions'],
            ['name' => 'Notification Mark Read', 'group_name' => 'System Notifications Management Permissions'],

            /* Database Management */
            ['name' => 'Database Export', 'group_name' => 'Database Management Permissions'],

            /* Import Management */
            ['name' => 'Import Index', 'group_name' => 'Import Management Permissions'],
            ['name' => 'Bulk Import', 'group_name' => 'Import Management Permissions'],

            /* Notification Rule Management */
            ['name' => 'Notification Rule Index', 'group_name' => 'Notification Rule Management Permissions'],
            ['name' => 'Notification Rule Create', 'group_name' => 'Notification Rule Management Permissions'],
            ['name' => 'Notification Rule Update', 'group_name' => 'Notification Rule Management Permissions'],
            ['name' => 'Notification Rule Delete', 'group_name' => 'Notification Rule Management Permissions'],
            ['name' => 'Notification Rule Toggle Status', 'group_name' => 'Notification Rule Management Permissions'],

            /* Dashboard */
            ['name' => 'Dashboard Index', 'group_name' => 'Dashboard Management Permissions'],

            /* Disbursement Report */
            ['name' => 'Disbursement Report Index', 'group_name' => 'Disbursement Report Management Permissions'],
            ['name' => 'Disbursement Report Export', 'group_name' => 'Disbursement Report Management Permissions'],

            /* Collection Report */
            ['name' => 'Collection Report Index', 'group_name' => 'Collection Report Management Permissions'],
            ['name' => 'Collection Report Export', 'group_name' => 'Collection Report Management Permissions'],

            /* Arrears Report */
            ['name' => 'Arrears Report Index', 'group_name' => 'Arrears Report Management Permissions'],
            ['name' => 'Arrears Report Export', 'group_name' => 'Arrears Report Management Permissions'],

            /* Portfolio Report */
            ['name' => 'Portfolio Report Index', 'group_name' => 'Portfolio Report Management Permissions'],
            ['name' => 'Portfolio Report Export', 'group_name' => 'Portfolio Report Management Permissions'],

            /* Fee Report */
            ['name' => 'Fee Report Index', 'group_name' => 'Fee Report Management Permissions'],
            ['name' => 'Fee Report Export', 'group_name' => 'Fee Report Management Permissions'],

            /* Write Off Report */
            ['name' => 'Write Off Report Index', 'group_name' => 'Write Off Report Management Permissions'],
            ['name' => 'Write Off Report Export', 'group_name' => 'Write Off Report Management Permissions'],

            /* Rejection Report */
            ['name' => 'Rejection Report Index', 'group_name' => 'Rejection Report Management Permissions'],
            ['name' => 'Rejection Report Export', 'group_name' => 'Rejection Report Management Permissions'],

            /* Loan Types and Loan Products */
            ['name' => 'Loan Type Index', 'group_name' => 'Loan Type Management Permissions'],
            ['name' => 'Loan Type Create', 'group_name' => 'Loan Type Management Permissions'],
            ['name' => 'Loan Type Update', 'group_name' => 'Loan Type Management Permissions'],
            ['name' => 'Loan Type Toggle Status', 'group_name' => 'Loan Type Management Permissions'],
            ['name' => 'Loan Type Delete', 'group_name' => 'Loan Type Management Permissions'],

            ['name' => 'Loan Product Index', 'group_name' => 'Loan Product Management Permissions'],
            ['name' => 'Loan Product Create', 'group_name' => 'Loan Product Management Permissions'],
            ['name' => 'Loan Product Update', 'group_name' => 'Loan Product Management Permissions'],
            ['name' => 'Loan Product Toggle Status', 'group_name' => 'Loan Product Management Permissions'],
            ['name' => 'Loan Product Delete', 'group_name' => 'Loan Product Management Permissions'],
            ['name' => 'Loan Product Default Override', 'group_name' => 'Loan Management Permissions'],
            ['name' => 'Loan Extension Request', 'group_name' => 'Loan Management Permissions'],
            ['name' => 'Loan Extension Approve', 'group_name' => 'Loan Management Permissions'],
            ['name' => 'Set Automatic Loan Schedule', 'group_name' => 'Loan Management Permissions'],
            ['name' => 'Set Manual Loan Schedule', 'group_name' => 'Loan Management Permissions'],
            ['name' => 'Update Loan Due Dates', 'group_name' => 'Loan Management Permissions'],

            ['name' => 'Member Group View Leader', 'group_name' => 'Member Group Management Permissions'],
            ['name' => 'Member Group Leader History', 'group_name' => 'Member Group Management Permissions'],
            ['name' => 'Member Group Assign Leader', 'group_name' => 'Member Group Management Permissions'],
            ['name' => 'Member Group Assign Vice Leader', 'group_name' => 'Member Group Management Permissions'],
            ['name' => 'Member Group Change Vice Leader', 'group_name' => 'Member Group Management Permissions'],

            ['name' => 'Extension Plan Index', 'group_name' => 'Extension Plan Management Permissions'],
            ['name' => 'Extension Plan Create', 'group_name' => 'Extension Plan Management Permissions'],
            ['name' => 'Extension Plan Update', 'group_name' => 'Extension Plan Management Permissions'],
            ['name' => 'Extension Plan Toggle Status', 'group_name' => 'Extension Plan Management Permissions'],
            ['name' => 'Extension Plan Delete', 'group_name' => 'Extension Plan Management Permissions'],

            ['name' => 'Password Change Request Create', 'group_name' => 'Password Change Request Permissions'],
            ['name' => 'Password Change Request Index', 'group_name' => 'Password Change Request Permissions'],
            ['name' => 'Password Change Request Approve', 'group_name' => 'Password Change Request Permissions'],
            ['name' => 'Password Change Request Reject', 'group_name' => 'Password Change Request Permissions'],
        ];

        foreach ($permissions as $permission) {
            Permission::firstOrCreate([
                'name' => $permission['name'],
                'group_name' => $permission['group_name'],
                'guard_name' => 'api',
            ]);
        }

        $role = Role::firstOrCreate(['guard_name' => 'api', 'name' => 'Super Admin']);

        $allPermissions = Permission::all();
        // Not every permission: the written-off override goes only to the roles an administrator gives it to.
        // Where Super Admin already holds it, it keeps it.
        $held = $role->permissions->pluck('name');
        $allPermissions = $allPermissions->filter(fn ($p) => ! in_array($p->name, self::NOT_AUTOMATIC, true) || $held->contains($p->name));
        $role->syncPermissions($allPermissions);

        // Kanthuvatti seeders. DatabaseSeeder is a kit file, so they are started here.
        $this->call([SettingsSeeder::class, ApprovalLevelSeeder::class, CdpRepaymentPlanSeeder::class, MemberDocumentTypeSeeder::class, DocumentTemplateSeeder::class, NotificationRuleSeeder::class, DevAdminSeeder::class]);
        // 21,000 places: tests that need them call the seeder themselves.
        if (! app()->runningUnitTests()) {
            $this->call(TamilNaduTerritorySeeder::class);
        }
    }
}
