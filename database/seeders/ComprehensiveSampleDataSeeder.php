<?php

namespace Database\Seeders;

use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\Centre;
use App\Models\CollectionSheet;
use App\Models\GroupLoan;
use App\Models\Loan;
use App\Models\LoanEvent;
use App\Models\LoanInstallment;
use App\Models\LoanPayment;
use App\Models\Member;
use App\Models\MemberEvent;
use App\Models\MemberGroup;
use App\Models\RepaymentPlan;
use App\Models\Territory;
use App\Models\User;
use App\Services\CollectionSheetService;
use App\Services\GroupLoanService;
use App\Services\LoanCalculator;
use App\Services\LoanService;
use App\Services\NumberGenerator;
use App\Services\PaymentService;
use App\Support\Status;
use App\Support\Verhoeff;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * Populates rich, idempotent sample test data across every CREDIN module and workflow state:
 * - Roles & staff users
 * - Branches, centres, and member groups
 * - Repayment plans (weekly/monthly, amount/percentage, deduct/upfront)
 * - Members across all 8 statuses and all 4 marital statuses (with valid Verhoeff Aadhaar)
 * - Individual & group loans across all lifecycle states (forming, review, in_approval,
 *   approved, on_hold, disbursed on-track, disbursed overdue, closed, rejected, cancelled, written_off)
 * - Direct repayments, group-cover payments, payment reversals, and draft/submitted/verified collection sheets
 * - Activity logs (all 4 severity levels) and notifications (read & unread)
 */
class ComprehensiveSampleDataSeeder extends Seeder
{
    private User $admin;

    /** @var array<string, User> */
    private array $staff = [];

    /** @var array<string, Branch> */
    private array $branches = [];

    /** @var array<string, Centre> */
    private array $centres = [];

    /** @var array<string, MemberGroup> */
    private array $groups = [];

    /** @var array<string, RepaymentPlan> */
    private array $plans = [];

    /** @var array<string, Member> */
    private array $members = [];

    private int $aadhaarCounter = 24010000001;

    private int $nomineeAadhaarCounter = 35010000001;

    public function run(): void
    {
        $this->admin = User::where('email', 'dev@localhost.com')->first()
            ?? User::firstOrFail();

        Auth::login($this->admin);
        Auth::guard('api')->setUser($this->admin);

        $this->seedRolesAndStaff();
        $this->seedBranchesAndCentres();
        $this->seedRepaymentPlans();
        $this->seedMemberGroups();
        $this->seedMembers();
        $this->seedIndividualLoans();
        $this->seedGroupLoans();
        $this->seedCollectionSheets();
        $this->seedActivityLogs();
        $this->seedNotifications();

        $this->command?->info('Comprehensive sample test data seeded successfully.');
    }

    private function aadhaarFor(string $mobile, bool $nominee = false): string
    {
        $suffix = substr($mobile, -7);
        $prefix = ($nominee ? '3601' : '2601').$suffix;

        return Verhoeff::generate($prefix);
    }

    private function seedRolesAndStaff(): void
    {
        $allPerms = Permission::where('guard_name', 'api')->get()->keyBy('name');

        // Super Admin always holds every permission in the system and is protected
        $superAdmin = Role::firstOrCreate(
            ['name' => 'Super Admin', 'guard_name' => 'api'],
            ['is_protected' => true],
        );
        $superAdmin->is_protected = true;
        $superAdmin->save();
        $superAdmin->syncPermissions($allPerms->values());

        $explicitRolePermissions = [
            'Branch Manager' => [
                'is_protected' => true,
                'permissions' => [
                    // Dashboard, Notifications & Audit
                    'Dashboard Index', 'Notification Index', 'Notification Mark Read', 'Activity Log Index',
                    // Customers: Centres, MG Directory, Members & Member Documents
                    'Centre Index', 'Centre Create', 'Centre Update', 'Centre Toggle Status', 'Centre Change Leader',
                    'Member Group Index', 'Member Group Create', 'Member Group Update', 'Member Group Toggle Status', 'Member Group Change Leader',
                    'Member Index', 'Member Create', 'Member Update', 'Member Toggle Status', 'Member Exit Group',
                    'Member View Identity', 'Member View Bank Account',
                    'Member Submit', 'Member Review', 'Member Approve Level 1', 'Member Put On Hold', 'Member Reject', 'Member Reopen Request', 'Member Reopen Approve',
                    'Member Document Index', 'Member Document Create', 'Member Document Update', 'Member Document Delete', 'Member Document Preview', 'Member Document Download', 'Member Document Verify',
                    // Lending: Loans, Group Loans, Documents & Printable Material
                    'Loan Index', 'Loan Create', 'Loan Update', 'Loan Submit', 'Loan Review', 'Loan Approve Level 1',
                    'Loan Put On Hold', 'Loan Reject', 'Loan Cancel', 'Loan Reopen Request', 'Loan Reopen Approve',
                    'Loan Collect Fee', 'Loan Disburse', 'Loan Close',
                    'Group Loan Index', 'Group Loan Create',
                    'Loan Document Index', 'Loan Document Create', 'Loan Document Update', 'Loan Document Delete', 'Loan Document Preview', 'Loan Document Download', 'Loan Document Verify',
                    'Document Index', 'Document Print', 'Document Download', 'Document Reprint', 'Signed Copy Upload', 'Signed Copy Verify',
                    // Collections
                    'Collection Index', 'Collection Create', 'Collection Submit', 'Collection Verify', 'Collection Send Back', 'Collection Direct Payment',
                    // Reports (all 7 view + export)
                    'Disbursement Report Index', 'Disbursement Report Export',
                    'Collection Report Index', 'Collection Report Export',
                    'Arrears Report Index', 'Arrears Report Export',
                    'Portfolio Report Index', 'Portfolio Report Export',
                    'Fee Report Index', 'Fee Report Export',
                    'Write Off Report Index', 'Write Off Report Export',
                    'Rejection Report Index', 'Rejection Report Export',
                    // Loan Setup, Material Config & Organisation (read-only lookup/reference)
                    'Repayment Plan Index', 'Document Type Index', 'Document Template Index', 'Document Template Preview',
                    'Country Index', 'Province Index', 'Zonal Index', 'Region Index', 'Branch Index',
                    'Department Index', 'Designation Index', 'Territory Index', 'User Index',
                ],
            ],
            'Loan Officer' => [
                'is_protected' => false,
                'permissions' => [
                    // Dashboard & Notifications
                    'Dashboard Index', 'Notification Index', 'Notification Mark Read',
                    // Customers: Centres, MG Directory, Members & Member Documents
                    'Centre Index', 'Centre Create', 'Centre Update',
                    'Member Group Index', 'Member Group Create', 'Member Group Update',
                    'Member Index', 'Member Create', 'Member Update', 'Member Submit', 'Member Reopen Request',
                    'Member View Identity', 'Member View Bank Account',
                    'Member Document Index', 'Member Document Create', 'Member Document Update', 'Member Document Preview', 'Member Document Download',
                    // Lending: Origination, Submission & Printable Forms
                    'Loan Index', 'Loan Create', 'Loan Update', 'Loan Submit', 'Loan Cancel', 'Loan Reopen Request', 'Loan Collect Fee',
                    'Group Loan Index', 'Group Loan Create',
                    'Loan Document Index', 'Loan Document Create', 'Loan Document Update', 'Loan Document Preview', 'Loan Document Download',
                    'Document Index', 'Document Print', 'Document Download', 'Signed Copy Upload',
                    // Collections (read-only visibility)
                    'Collection Index',
                    // Reference Lookups for Forms
                    'Repayment Plan Index', 'Document Type Index', 'Branch Index', 'Territory Index', 'Country Index', 'Province Index',
                    // Basic Reports
                    'Disbursement Report Index', 'Portfolio Report Index', 'Rejection Report Index',
                ],
            ],
            'Field Collector' => [
                'is_protected' => false,
                'permissions' => [
                    // Dashboard & Notifications
                    'Dashboard Index', 'Notification Index', 'Notification Mark Read',
                    // Collections (core field workflow)
                    'Collection Index', 'Collection Create', 'Collection Submit', 'Collection Direct Payment',
                    // Read-only context for centres, groups, members & active loans
                    'Centre Index', 'Member Group Index', 'Member Index', 'Loan Index', 'Group Loan Index', 'Branch Index',
                    // Collection & Arrears Reports
                    'Collection Report Index', 'Arrears Report Index',
                ],
            ],
            'Credit Reviewer' => [
                'is_protected' => false,
                'permissions' => [
                    // Dashboard & Notifications
                    'Dashboard Index', 'Notification Index', 'Notification Mark Read',
                    // Member Review & Level-1 Approval
                    'Centre Index', 'Member Group Index', 'Member Index', 'Member View Identity', 'Member View Bank Account',
                    'Member Review', 'Member Approve Level 1', 'Member Put On Hold', 'Member Reject', 'Member Reopen Approve',
                    'Member Document Index', 'Member Document Preview', 'Member Document Download', 'Member Document Verify',
                    // Loan Review & Level-1 / Level-2 Approval
                    'Loan Index', 'Group Loan Index', 'Loan Review', 'Loan Approve Level 1', 'Loan Approve Level 2',
                    'Loan Put On Hold', 'Loan Reject', 'Loan Reopen Approve',
                    'Loan Document Index', 'Loan Document Preview', 'Loan Document Download', 'Loan Document Verify',
                    'Document Index', 'Document Download', 'Signed Copy Verify',
                    // Reference & Risk Reports
                    'Repayment Plan Index', 'Document Type Index', 'Branch Index',
                    'Portfolio Report Index', 'Arrears Report Index', 'Rejection Report Index', 'Write Off Report Index',
                ],
            ],
            'Internal Auditor' => [
                'is_protected' => false,
                'permissions' => [
                    // Dashboard, Notifications & Full Audit Log
                    'Dashboard Index', 'Notification Index', 'Notification Mark Read', 'Activity Log Index',
                    // Read-only inspection across every operational module
                    'Centre Index', 'Member Group Index', 'Member Index', 'Member View Identity', 'Member View Bank Account',
                    'Member Document Index', 'Member Document Preview', 'Member Document Download',
                    'Loan Index', 'Group Loan Index',
                    'Loan Document Index', 'Loan Document Preview', 'Loan Document Download',
                    'Document Index', 'Document Download',
                    'Collection Index',
                    // All 7 Reports (View + Export)
                    'Disbursement Report Index', 'Disbursement Report Export',
                    'Collection Report Index', 'Collection Report Export',
                    'Arrears Report Index', 'Arrears Report Export',
                    'Portfolio Report Index', 'Portfolio Report Export',
                    'Fee Report Index', 'Fee Report Export',
                    'Write Off Report Index', 'Write Off Report Export',
                    'Rejection Report Index', 'Rejection Report Export',
                    // Read-only Setup, Organisation & Access Governance
                    'Repayment Plan Index', 'Document Type Index', 'Document Template Index', 'Document Template Preview',
                    'Country Index', 'Province Index', 'Zonal Index', 'Region Index', 'Branch Index',
                    'Department Index', 'Designation Index', 'Territory Index',
                    'Role Index', 'Permission Index', 'User Index', 'Approval Level Index', 'Setting Index',
                ],
            ],
        ];

        foreach ($explicitRolePermissions as $roleName => $spec) {
            $role = Role::firstOrCreate(
                ['name' => $roleName, 'guard_name' => 'api'],
                ['is_protected' => $spec['is_protected']],
            );
            $role->is_protected = $spec['is_protected'];
            $role->save();

            $matched = collect($spec['permissions'])
                ->map(fn (string $name) => $allPerms->get($name))
                ->filter()
                ->values();
            $role->syncPermissions($matched);
        }

        $staffSpecs = [
            'manager_chn' => ['name' => 'Karthik Subramanian', 'username' => 'karthik.bm', 'email' => 'manager.chennai@credin.local', 'role' => 'Branch Manager'],
            'officer_chn' => ['name' => 'Priya Natarajan', 'username' => 'priya.lo', 'email' => 'officer.chennai@credin.local', 'role' => 'Loan Officer'],
            'collector_chn' => ['name' => 'Senthil Murugan', 'username' => 'senthil.fc', 'email' => 'collector.chennai@credin.local', 'role' => 'Field Collector'],
            'reviewer' => ['name' => 'Lakshmi Venkataraman', 'username' => 'lakshmi.cr', 'email' => 'reviewer@credin.local', 'role' => 'Credit Reviewer'],
            'manager_mad' => ['name' => 'Meenakshi Sundaram', 'username' => 'meenakshi.bm', 'email' => 'manager.madurai@credin.local', 'role' => 'Branch Manager'],
            'auditor' => ['name' => 'Arvind Rajagopal', 'username' => 'arvind.audit', 'email' => 'auditor@credin.local', 'role' => 'Internal Auditor'],
        ];

        foreach ($staffSpecs as $key => $u) {
            $user = User::firstOrCreate(
                ['email' => $u['email']],
                [
                    'name' => $u['name'],
                    'username' => $u['username'],
                    'password' => Hash::make('Password@123'),
                    'user_type' => 'staff',
                    'is_active' => true,
                    'can_login' => true,
                    'must_change_password' => false,
                ],
            );
            $user->syncRoles([$u['role']]);
            $this->staff[$key] = $user;
        }
    }

    private function seedBranchesAndCentres(): void
    {
        $provinceId = DB::table('provinces')->value('id') ?? 1;
        $zoneId = DB::table('zonals')->value('id') ?? 1;
        $regionId = DB::table('regions')->value('id') ?? 1;

        $this->branches['CHN'] = Branch::where('code', 'CHN')->first()
            ?? Branch::create([
                'province_id' => $provinceId,
                'zone_id' => $zoneId,
                'region_id' => $regionId,
                'name' => 'Chennai',
                'code' => 'CHN',
                'address_line1' => '100 Anna Salai',
                'city' => 'Chennai',
                'phone_primary' => '04428151234',
                'opening_date' => now()->subYear(),
                'branch_type' => 'main',
                'is_active' => true,
            ]);

        $this->branches['MAD'] = Branch::where('code', 'MAD')->first()
            ?? Branch::create([
                'province_id' => $provinceId,
                'zone_id' => $zoneId,
                'region_id' => $regionId,
                'name' => 'Madurai',
                'code' => 'MAD',
                'address_line1' => '45 KK Nagar Main Road',
                'city' => 'Madurai',
                'phone_primary' => '04522581234',
                'opening_date' => now()->subYear(),
                'branch_type' => 'main',
                'is_active' => true,
            ]);

        $this->branches['CBE'] = Branch::firstOrCreate(
            ['code' => 'CBE'],
            [
                'province_id' => $provinceId,
                'zone_id' => $zoneId,
                'region_id' => $regionId,
                'name' => 'Coimbatore',
                'address_line1' => '210 Cross Cut Road, Gandhipuram',
                'city' => 'Coimbatore',
                'postal_code' => '641012',
                'phone_primary' => '04222491234',
                'email' => 'coimbatore@credin.local',
                'opening_date' => now()->subMonths(10),
                'branch_type' => 'main',
                'is_active' => true,
            ],
        );

        $districtId = Territory::where('level', 'district')->value('id') ?? Territory::value('id');

        $centreSpecs = [
            'valasaravakkam' => ['code' => '0021', 'name' => 'Valasaravakkam', 'branch' => 'CHN', 'day' => 2, 'place' => 'Valasaravakkam Community Hall', 'officer' => 'collector_chn'],
            'adyar' => ['code' => '0022', 'name' => 'Adyar Women Hub', 'branch' => 'CHN', 'day' => 3, 'place' => 'Adyar Indira Nagar Annex', 'officer' => 'collector_chn'],
            'tambaram' => ['code' => '0023', 'name' => 'Tambaram East', 'branch' => 'CHN', 'day' => 4, 'place' => 'Tambaram Municipal Centre', 'officer' => 'officer_chn'],
            'madurai_anna' => ['code' => '0031', 'name' => 'Anna Nagar Madurai', 'branch' => 'MAD', 'day' => 2, 'place' => 'Anna Nagar East Mandapam', 'officer' => 'manager_mad'],
            'thiruparankundram' => ['code' => '0032', 'name' => 'Thiruparankundram', 'branch' => 'MAD', 'day' => 5, 'place' => 'Temple Street SHG Hall', 'officer' => 'manager_mad'],
            'gandhipuram' => ['code' => '0041', 'name' => 'Gandhipuram Central', 'branch' => 'CBE', 'day' => 1, 'place' => 'Cross Cut Road Centre', 'officer' => 'officer_chn'],
        ];

        foreach ($centreSpecs as $key => $c) {
            $branchId = $this->branches[$c['branch']]->id;
            $this->centres[$key] = Centre::firstOrCreate(
                ['branch_id' => $branchId, 'code' => $c['code']],
                [
                    'territory_id' => $districtId,
                    'name' => $c['name'],
                    'meeting_day' => $c['day'],
                    'meeting_place' => $c['place'],
                    'field_officer_id' => null,
                    'formed_on' => now()->subMonths(8)->toDateString(),
                    'is_active' => true,
                ],
            );
        }
    }

    private function seedRepaymentPlans(): void
    {
        // 1. Existing CDP 40-week amount-based plan
        $this->plans['cdp40'] = RepaymentPlan::where('code', 'CDP-40W')->first();
        if (! $this->plans['cdp40']) {
            $this->call(CdpRepaymentPlanSeeder::class);
            $this->plans['cdp40'] = RepaymentPlan::where('code', 'CDP-40W')->firstOrFail();
        }

        // 2. Weekly Percentage-based plan with upfront document fee
        $pctWeekly = RepaymentPlan::firstOrCreate(
            ['code' => 'MICRO-24W-PCT'],
            [
                'name' => 'Micro 24-Week Percentage Plan',
                'description' => 'Short-term 24-week weekly repayment plan using percentage stages and upfront document fee.',
                'loan_type' => 'both',
                'frequency' => 'weekly',
                'min_amount' => 5000,
                'max_amount' => 150000,
                'entry_mode' => 'percentage',
                'reference_amount' => null,
                'interest_rate_min' => 18,
                'interest_rate_default' => 22,
                'interest_rate_max' => 26,
                'fee_rate_min' => 1,
                'fee_rate_default' => 2.5,
                'fee_rate_max' => 4,
                'fee_collect' => 'upfront',
                'fee_round_to' => 1,
                'is_active' => true,
            ],
        );
        if ($pctWeekly->stages()->count() === 0) {
            $pctWeekly->stages()->createMany([
                ['stage_no' => 1, 'name' => 'Stage 1', 'from_period' => 1, 'to_period' => 12, 'interest_value' => '0.92', 'principal_value' => '4.50'],
                ['stage_no' => 2, 'name' => 'Stage 2', 'from_period' => 13, 'to_period' => 24, 'interest_value' => '0.91', 'principal_value' => '3.8333'],
            ]);
        }
        $this->plans['pct24w'] = $pctWeekly;

        // 3. Monthly Percentage-based Individual Business Loan plan
        $pctMonthly = RepaymentPlan::firstOrCreate(
            ['code' => 'IND-12M-PCT'],
            [
                'name' => 'Individual 12-Month Business Plan',
                'description' => 'Monthly percentage-based repayment schedule for individual micro-enterprise loans.',
                'loan_type' => 'individual',
                'frequency' => 'monthly',
                'min_amount' => 10000,
                'max_amount' => 500000,
                'entry_mode' => 'percentage',
                'reference_amount' => null,
                'interest_rate_min' => 16,
                'interest_rate_default' => 20,
                'interest_rate_max' => 24,
                'fee_rate_min' => 1,
                'fee_rate_default' => 2,
                'fee_rate_max' => 3.5,
                'fee_collect' => 'deduct',
                'fee_round_to' => 1,
                'is_active' => true,
            ],
        );
        if ($pctMonthly->stages()->count() === 0) {
            $pctMonthly->stages()->createMany([
                ['stage_no' => 1, 'name' => 'Stage 1', 'from_period' => 1, 'to_period' => 6, 'interest_value' => '1.70', 'principal_value' => '8.50'],
                ['stage_no' => 2, 'name' => 'Stage 2', 'from_period' => 7, 'to_period' => 12, 'interest_value' => '1.6333', 'principal_value' => '8.1667'],
            ]);
        }
        $this->plans['ind12m'] = $pctMonthly;

        // 4. Weekly Group Loan Amount-based plan
        $grpWeekly = RepaymentPlan::firstOrCreate(
            ['code' => 'GRP-30W-AMT'],
            [
                'name' => 'Group 30-Week SHG Plan',
                'description' => 'Standard 30-week amount-based repayment plan tailored for Self Help Groups.',
                'loan_type' => 'group',
                'frequency' => 'weekly',
                'min_amount' => 5000,
                'max_amount' => 100000,
                'entry_mode' => 'amount',
                'reference_amount' => 30000,
                'interest_rate_min' => 20,
                'interest_rate_default' => 24,
                'interest_rate_max' => 28,
                'fee_rate_min' => 1,
                'fee_rate_default' => 3,
                'fee_rate_max' => 4,
                'fee_collect' => 'deduct',
                'fee_round_to' => 1,
                'is_active' => true,
            ],
        );
        if ($grpWeekly->stages()->count() === 0) {
            $grpWeekly->stages()->createMany([
                ['stage_no' => 1, 'name' => 'Stage 1', 'from_period' => 1, 'to_period' => 20, 'interest_value' => '240', 'principal_value' => '1050'],
                ['stage_no' => 2, 'name' => 'Stage 2', 'from_period' => 21, 'to_period' => 30, 'interest_value' => '240', 'principal_value' => '900'],
            ]);
        }
        $this->plans['grp30w'] = $grpWeekly;
    }

    private function seedMemberGroups(): void
    {
        $groupSpecs = [
            'shakti' => ['centre' => 'valasaravakkam', 'code' => 'MG-01', 'name' => 'Shakti Mahila Sangam', 'policy' => 'female_only', 'active' => true],
            'kaveri' => ['centre' => 'adyar', 'code' => 'MG-02', 'name' => 'Kaveri Self Help Group', 'policy' => 'female_only', 'active' => true],
            'vaigai' => ['centre' => 'madurai_anna', 'code' => 'MG-03', 'name' => 'Vaigai Pragati Group', 'policy' => 'mixed', 'active' => true],
            'meenakshi' => ['centre' => 'thiruparankundram', 'code' => 'MG-04', 'name' => 'Meenakshi Micro Group', 'policy' => 'female_only', 'active' => true],
            'siruvani' => ['centre' => 'gandhipuram', 'code' => 'MG-05', 'name' => 'Siruvani Women Collective', 'policy' => 'female_only', 'active' => true],
            'narmada' => ['centre' => 'tambaram', 'code' => 'MG-06', 'name' => 'Narmada Legacy Group', 'policy' => 'mixed', 'active' => false],
        ];

        foreach ($groupSpecs as $key => $g) {
            $centreId = $this->centres[$g['centre']]->id;
            $this->groups[$key] = MemberGroup::firstOrCreate(
                ['centre_id' => $centreId, 'code' => $g['code']],
                [
                    'name' => $g['name'],
                    'gender_policy' => $g['policy'],
                    'formed_on' => now()->subMonths(7)->toDateString(),
                    'dissolved_on' => $g['active'] ? null : now()->subMonth()->toDateString(),
                    'is_active' => $g['active'],
                ],
            );
        }
    }

    private function seedMembers(): void
    {
        $indiaId = DB::table('countries')->where('name', 'LIKE', '%India%')->value('id') ?? DB::table('countries')->value('id');
        $territoryId = Territory::where('level', 'district')->value('id') ?? Territory::value('id');
        $numbers = app(NumberGenerator::class);

        $memberSpecs = [
            // --- Shakti Mahila Sangam (Chennai - Valasaravakkam) ---
            'lakshmi' => ['group' => 'shakti', 'name' => 'Lakshmi Narayanan', 'gender' => 'female', 'marital' => 'married', 'spouse' => 'Narayanan K', 'nominee' => 'Narayanan K', 'rel' => 'Spouse', 'mobile' => '9840112201', 'occ' => 'Tailoring Shop', 'income' => 24000, 'status' => Status::ACTIVE],
            'kavitha' => ['group' => 'shakti', 'name' => 'Kavitha Selvam', 'gender' => 'female', 'marital' => 'married', 'spouse' => 'Selvam R', 'nominee' => 'Selvam R', 'rel' => 'Spouse', 'mobile' => '9840112202', 'occ' => 'Flower Vendor', 'income' => 18500, 'status' => Status::ACTIVE],
            'deepa' => ['group' => 'shakti', 'name' => 'Deepa Krishnan', 'gender' => 'female', 'marital' => 'unmarried', 'spouse' => null, 'nominee' => 'Saroja Krishnan', 'rel' => 'Mother', 'mobile' => '9840112203', 'occ' => 'Home Bakery', 'income' => 28000, 'status' => Status::ACTIVE],
            'revathi' => ['group' => 'shakti', 'name' => 'Revathi Balasubramanian', 'gender' => 'female', 'marital' => 'widowed', 'spouse' => null, 'nominee' => 'Anitha B', 'rel' => 'Daughter', 'mobile' => '9840112204', 'occ' => 'Grocery Store', 'income' => 22000, 'status' => Status::ACTIVE, 'risk_flag' => 'Prior late repayment in external MFI'],
            'sumathi' => ['group' => 'shakti', 'name' => 'Sumathi Venkat', 'gender' => 'female', 'marital' => 'divorced', 'spouse' => null, 'nominee' => 'Ramesh Venkat', 'rel' => 'Brother', 'mobile' => '9840112205', 'occ' => 'Beauty Parlour', 'income' => 26000, 'status' => Status::ACTIVE],

            // --- Kaveri Self Help Group (Chennai - Adyar) -> Used for Disbursed Group Loan ---
            'ananya' => ['group' => 'kaveri', 'name' => 'Ananya Sundar', 'gender' => 'female', 'marital' => 'married', 'spouse' => 'Sundar P', 'nominee' => 'Sundar P', 'rel' => 'Spouse', 'mobile' => '9840112206', 'occ' => 'Garment Stitching', 'income' => 21000, 'status' => Status::ACTIVE],
            'bhavani' => ['group' => 'kaveri', 'name' => 'Bhavani Kumar', 'gender' => 'female', 'marital' => 'married', 'spouse' => 'Kumar S', 'nominee' => 'Kumar S', 'rel' => 'Spouse', 'mobile' => '9840112207', 'occ' => 'Tiffin Centre', 'income' => 25000, 'status' => Status::ACTIVE],
            'chitra' => ['group' => 'kaveri', 'name' => 'Chitra Mohan', 'gender' => 'female', 'marital' => 'unmarried', 'spouse' => null, 'nominee' => 'Mohan V', 'rel' => 'Father', 'mobile' => '9840112208', 'occ' => 'Handloom Weaving', 'income' => 19500, 'status' => Status::ACTIVE],
            'divya' => ['group' => 'kaveri', 'name' => 'Divya Prakash', 'gender' => 'female', 'marital' => 'married', 'spouse' => 'Prakash M', 'nominee' => 'Prakash M', 'rel' => 'Spouse', 'mobile' => '9840112209', 'occ' => 'Stationery Shop', 'income' => 23000, 'status' => Status::ACTIVE],
            'eswari' => ['group' => 'kaveri', 'name' => 'Eswari Murugan', 'gender' => 'female', 'marital' => 'widowed', 'spouse' => null, 'nominee' => 'Vignesh M', 'rel' => 'Son', 'mobile' => '9840112210', 'occ' => 'Vegetable Stall', 'income' => 17000, 'status' => Status::ACTIVE],
            'fathima' => ['group' => 'kaveri', 'name' => 'Fathima Begum', 'gender' => 'female', 'marital' => 'married', 'spouse' => 'Rahim A', 'nominee' => 'Rahim A', 'rel' => 'Spouse', 'mobile' => '9840112230', 'occ' => 'Biryani Catering', 'income' => 26500, 'status' => Status::ACTIVE],

            // --- Vaigai Pragati Group (Madurai - Anna Nagar) -> Pending Approval Group Loan (5 members) ---
            'gayathri' => ['group' => 'vaigai', 'name' => 'Gayathri Pandian', 'gender' => 'female', 'marital' => 'married', 'spouse' => 'Pandian T', 'nominee' => 'Pandian T', 'rel' => 'Spouse', 'mobile' => '9842112211', 'occ' => 'Jasmine Trade', 'income' => 20000, 'status' => Status::ACTIVE],
            'hema' => ['group' => 'vaigai', 'name' => 'Hema Velmurugan', 'gender' => 'female', 'marital' => 'married', 'spouse' => 'Velmurugan K', 'nominee' => 'Velmurugan K', 'rel' => 'Spouse', 'mobile' => '9842112212', 'occ' => 'Textile Retail', 'income' => 31000, 'status' => Status::ACTIVE],
            'indira' => ['group' => 'vaigai', 'name' => 'Indira Nataraj', 'gender' => 'female', 'marital' => 'married', 'spouse' => 'Nataraj A', 'nominee' => 'Nataraj A', 'rel' => 'Spouse', 'mobile' => '9842112213', 'occ' => 'Spice Packaging', 'income' => 22500, 'status' => Status::ACTIVE],
            'jayanthi' => ['group' => 'vaigai', 'name' => 'Jayanthi Kannan', 'gender' => 'female', 'marital' => 'married', 'spouse' => 'Kannan S', 'nominee' => 'Kannan S', 'rel' => 'Spouse', 'mobile' => '9842112231', 'occ' => 'Cotton Saree Weaving', 'income' => 24000, 'status' => Status::ACTIVE],
            'kokila' => ['group' => 'vaigai', 'name' => 'Kokila Durai', 'gender' => 'female', 'marital' => 'married', 'spouse' => 'Durai V', 'nominee' => 'Durai V', 'rel' => 'Spouse', 'mobile' => '9842112232', 'occ' => 'Provision Store', 'income' => 25500, 'status' => Status::ACTIVE],
            'karthikeyan' => ['group' => 'vaigai', 'name' => 'Karthikeyan Mani', 'gender' => 'male', 'marital' => 'married', 'spouse' => 'Valli K', 'nominee' => 'Valli K', 'rel' => 'Spouse', 'mobile' => '9842112214', 'occ' => 'Two-Wheeler Repair', 'income' => 29000, 'status' => Status::ACTIVE],
            'malathi' => ['group' => 'vaigai', 'name' => 'Malathi Sankar', 'gender' => 'female', 'marital' => 'unmarried', 'spouse' => null, 'nominee' => 'Sankar R', 'rel' => 'Father', 'mobile' => '9842112215', 'occ' => 'Computer Center', 'income' => 27000, 'status' => Status::ACTIVE],

            // --- Meenakshi Micro Group (Madurai - Thiruparankundram) -> Forming Group Loan (5 members) + Individual Scenarios ---
            'nandhini' => ['group' => 'meenakshi', 'name' => 'Nandhini Ramesh', 'gender' => 'female', 'marital' => 'married', 'spouse' => 'Ramesh B', 'nominee' => 'Ramesh B', 'rel' => 'Spouse', 'mobile' => '9842112216', 'occ' => 'Brassware Polishing', 'income' => 19000, 'status' => Status::ACTIVE],
            'padma' => ['group' => 'meenakshi', 'name' => 'Padma Sekar', 'gender' => 'female', 'marital' => 'married', 'spouse' => 'Sekar N', 'nominee' => 'Sekar N', 'rel' => 'Spouse', 'mobile' => '9842112217', 'occ' => 'Dairy Farming', 'income' => 23500, 'status' => Status::ACTIVE],
            'pavitra' => ['group' => 'meenakshi', 'name' => 'Pavitra Mohan', 'gender' => 'female', 'marital' => 'married', 'spouse' => 'Mohan D', 'nominee' => 'Mohan D', 'rel' => 'Spouse', 'mobile' => '9842112233', 'occ' => 'Silk Thread Bangles', 'income' => 20500, 'status' => Status::ACTIVE],
            'ranjani' => ['group' => 'meenakshi', 'name' => 'Ranjani Vel', 'gender' => 'female', 'marital' => 'married', 'spouse' => 'Vel K', 'nominee' => 'Vel K', 'rel' => 'Spouse', 'mobile' => '9842112234', 'occ' => 'Herbal Oil Unit', 'income' => 22000, 'status' => Status::ACTIVE],
            'sangeetha' => ['group' => 'meenakshi', 'name' => 'Sangeetha Prabhu', 'gender' => 'female', 'marital' => 'married', 'spouse' => 'Prabhu R', 'nominee' => 'Prabhu R', 'rel' => 'Spouse', 'mobile' => '9842112235', 'occ' => 'Millet Snacks Unit', 'income' => 24000, 'status' => Status::ACTIVE],
            'radha' => ['group' => 'meenakshi', 'name' => 'Radha Ganesan', 'gender' => 'female', 'marital' => 'married', 'spouse' => 'Ganesan P', 'nominee' => 'Ganesan P', 'rel' => 'Spouse', 'mobile' => '9842112218', 'occ' => 'Bangle Store', 'income' => 21000, 'status' => Status::ACTIVE],
            'saranya' => ['group' => 'meenakshi', 'name' => 'Saranya Vijay', 'gender' => 'female', 'marital' => 'married', 'spouse' => 'Vijay K', 'nominee' => 'Vijay K', 'rel' => 'Spouse', 'mobile' => '9842112219', 'occ' => 'Catering Services', 'income' => 26000, 'status' => Status::ACTIVE],
            'thenmozhi' => ['group' => 'meenakshi', 'name' => 'Thenmozhi Arun', 'gender' => 'female', 'marital' => 'married', 'spouse' => 'Arun M', 'nominee' => 'Arun M', 'rel' => 'Spouse', 'mobile' => '9842112220', 'occ' => 'Pottery & Crafts', 'income' => 18000, 'status' => Status::ACTIVE],

            // --- Siruvani Women Collective (Coimbatore - Gandhipuram) -> Various Member Approval & Lifecycle Statuses ---
            'uma_active' => ['group' => 'siruvani', 'name' => 'Uma Maheswari', 'gender' => 'female', 'marital' => 'married', 'spouse' => 'Mahesh S', 'nominee' => 'Mahesh S', 'rel' => 'Spouse', 'mobile' => '9843112221', 'occ' => 'Cotton Spinning', 'income' => 24500, 'status' => Status::ACTIVE],
            'vasanthi_active' => ['group' => 'siruvani', 'name' => 'Vasanthi Loganathan', 'gender' => 'female', 'marital' => 'married', 'spouse' => 'Loganathan D', 'nominee' => 'Loganathan D', 'rel' => 'Spouse', 'mobile' => '9843112222', 'occ' => 'Wet Grinder Assembly', 'income' => 30000, 'status' => Status::ACTIVE],
            'yamuna_forming' => ['group' => 'siruvani', 'name' => 'Yamuna Devi', 'gender' => 'female', 'marital' => 'unmarried', 'spouse' => null, 'nominee' => 'Kala Devi', 'rel' => 'Mother', 'mobile' => '9843112223', 'occ' => 'Embroidery Unit', 'income' => 16500, 'status' => Status::FORMING],
            'kalai_review' => ['group' => 'siruvani', 'name' => 'Kalaivani Subash', 'gender' => 'female', 'marital' => 'married', 'spouse' => 'Subash R', 'nominee' => 'Subash R', 'rel' => 'Spouse', 'mobile' => '9843112224', 'occ' => 'Saree Boutique', 'income' => 27500, 'status' => Status::REVIEW],
            'meera_approval' => ['group' => 'siruvani', 'name' => 'Meera Rajendran', 'gender' => 'female', 'marital' => 'married', 'spouse' => 'Rajendran V', 'nominee' => 'Rajendran V', 'rel' => 'Spouse', 'mobile' => '9843112225', 'occ' => 'Organic Honey Sales', 'income' => 22000, 'status' => Status::IN_APPROVAL],
            'nithya_hold' => ['group' => 'siruvani', 'name' => 'Nithya Senthil', 'gender' => 'female', 'marital' => 'divorced', 'spouse' => null, 'nominee' => 'Prabhu S', 'rel' => 'Brother', 'mobile' => '9843112226', 'occ' => 'Paper Cup Manufacturing', 'income' => 21000, 'status' => Status::ON_HOLD, 'note' => 'Awaiting updated address proof verification'],
            'pooja_rejected' => ['group' => 'siruvani', 'name' => 'Pooja Kannan', 'gender' => 'female', 'marital' => 'unmarried', 'spouse' => null, 'nominee' => 'Kannan M', 'rel' => 'Father', 'mobile' => '9843112227', 'occ' => 'Mobile Accessories', 'income' => 15000, 'status' => Status::REJECTED, 'note' => 'Resides outside serviceable centre radius'],
            'rekha_inactive' => ['group' => 'siruvani', 'name' => 'Rekha Balaji', 'gender' => 'female', 'marital' => 'married', 'spouse' => 'Balaji N', 'nominee' => 'Balaji N', 'rel' => 'Spouse', 'mobile' => '9843112228', 'occ' => 'Book Binding', 'income' => 18500, 'status' => Status::INACTIVE],
            'shanthi_exited' => ['group' => 'siruvani', 'name' => 'Shanthi Durai', 'gender' => 'female', 'marital' => 'widowed', 'spouse' => null, 'nominee' => 'Deepak D', 'rel' => 'Son', 'mobile' => '9843112229', 'occ' => 'Tea Stall', 'income' => 17500, 'status' => Status::EXITED, 'note' => 'Relocated to another district'],
        ];

        $banks = [
            ['Indian Bank', 'IDIB000V014'],
            ['State Bank of India', 'SBIN0001824'],
            ['Canara Bank', 'CNRB0002415'],
            ['Indian Overseas Bank', 'IOBA0000842'],
        ];

        $idx = 0;
        foreach ($memberSpecs as $key => $m) {
            $idx++;
            $existing = Member::withTrashed()->where('mobile1', $m['mobile'])->first();
            if ($existing) {
                if ($existing->status === Status::FORMING && $m['status'] !== Status::FORMING) {
                    if (! empty($m['risk_flag'])) {
                        $existing->risk_flag = $m['risk_flag'];
                    }
                    $existing->events()->delete();
                    $this->transitionMemberToStatus($existing, $m['status'], $m['note'] ?? null);
                }
                $this->members[$key] = $existing->fresh();
                continue;
            }

            $group = $this->groups[$m['group']];
            $branchId = $group->centre->branch_id;
            [$bankName, $ifsc] = $banks[$idx % count($banks)];

            $member = DB::transaction(fn () => Member::create([
                'member_no' => $numbers->next('member', $branchId),
                'member_group_id' => $group->id,
                'territory_id' => $territoryId,
                'name_en' => $m['name'],
                'name_ta' => $m['name'],
                'marital_status' => $m['marital'],
                'husband_name_en' => $m['spouse'],
                'husband_name_ta' => $m['spouse'],
                'gender' => $m['gender'],
                'date_of_birth' => Carbon::now()->subYears(26 + ($idx % 18))->subDays($idx * 17)->toDateString(),
                'address' => ($idx * 12).', Gandhi Main Road, '.$group->centre->name,
                'pincode' => $branchId === $this->branches['CHN']->id ? '600087' : ($branchId === $this->branches['MAD']->id ? '625020' : '641012'),
                'mobile1' => $m['mobile'],
                'occupation' => $m['occ'],
                'monthly_income' => $m['income'],
                'nationality_country_id' => $indiaId,
                'aadhaar' => $this->aadhaarFor($m['mobile'], false),
                'bank_name' => $bankName,
                'bank_account' => '340100'.str_pad((string) $idx, 6, '0', STR_PAD_LEFT),
                'bank_ifsc' => $ifsc,
                'nominee_name_en' => $m['nominee'],
                'nominee_name_ta' => $m['nominee'],
                'nominee_relationship' => $m['rel'],
                'nominee_mobile' => '979011'.str_pad((string) (3000 + $idx), 4, '0', STR_PAD_LEFT),
                'nominee_address' => ($idx * 12).', Gandhi Main Road, '.$group->centre->name,
                'nominee_aadhaar' => $this->aadhaarFor($m['mobile'], true),
                'joined_group_on' => now()->subMonths(5)->addDays($idx)->toDateString(),
            ]));

            if (! empty($m['risk_flag'])) {
                $member->risk_flag = $m['risk_flag'];
            }

            // Transition member to target status with realistic MemberEvent audit trail
            $this->transitionMemberToStatus($member, $m['status'], $m['note'] ?? null);
            $this->members[$key] = $member->fresh();
        }
    }

    private function transitionMemberToStatus(Member $member, string $targetStatus, ?string $note = null): void
    {
        $officer = $this->staff['officer_chn'] ?? $this->admin;
        $manager = $this->staff['manager_chn'] ?? $this->admin;
        $base = now()->subDays(45);

        $recordEvent = function (string $event, ?string $from, string $to, User $actor, Carbon $at, ?string $comment = null, ?int $levelNo = null) use ($member) {
            MemberEvent::create([
                'member_id' => $member->id,
                'event' => $event,
                'from_status' => $from,
                'to_status' => $to,
                'level_no' => $levelNo,
                'user_id' => $actor->id,
                'reason' => $comment,
                'occurred_at' => $at,
            ]);
        };

        $recordEvent('created', null, Status::FORMING, $officer, $base);

        if ($targetStatus === Status::FORMING) {
            $member->status = Status::FORMING;
            $member->saveQuietly();
            return;
        }

        $recordEvent('submitted', Status::FORMING, Status::REVIEW, $officer, $base->copy()->addDay());
        if ($targetStatus === Status::REVIEW) {
            $member->status = Status::REVIEW;
            $member->saveQuietly();
            return;
        }

        if ($targetStatus === Status::ON_HOLD) {
            $recordEvent('put_on_hold', Status::REVIEW, Status::ON_HOLD, $manager, $base->copy()->addDays(2), $note);
            $member->status = Status::ON_HOLD;
            $member->saveQuietly();
            return;
        }

        if ($targetStatus === Status::REJECTED) {
            $recordEvent('rejected', Status::REVIEW, Status::REJECTED, $manager, $base->copy()->addDays(2), $note);
            $member->status = Status::REJECTED;
            $member->saveQuietly();
            return;
        }

        $recordEvent('reviewed', Status::REVIEW, Status::IN_APPROVAL, $manager, $base->copy()->addDays(2));
        if ($targetStatus === Status::IN_APPROVAL) {
            $member->status = Status::IN_APPROVAL;
            $member->saveQuietly();
            return;
        }

        $recordEvent('approved', Status::IN_APPROVAL, Status::ACTIVE, $this->admin, $base->copy()->addDays(3), 'KYC verified and approved', 1);
        $member->status = Status::ACTIVE;

        if ($targetStatus === Status::INACTIVE) {
            $recordEvent('updated', Status::ACTIVE, Status::INACTIVE, $manager, $base->copy()->addDays(20), 'Temporarily inactive');
            $member->status = Status::INACTIVE;
        } elseif ($targetStatus === Status::EXITED) {
            $recordEvent('closed', Status::ACTIVE, Status::EXITED, $manager, $base->copy()->addDays(25), $note);
            $member->status = Status::EXITED;
        }

        $member->saveQuietly();
    }

    private function seedIndividualLoans(): void
    {
        $loanService = app(LoanService::class);
        $paymentService = app(PaymentService::class);

        $scenarios = [
            // 1. Disbursed & On-track (4 instalments paid)
            [
                'member' => 'lakshmi',
                'plan' => 'cdp40',
                'principal' => 30000,
                'purpose' => 'Sewing machines & tailoring inventory expansion',
                'loan_date' => now()->subWeeks(6)->toDateString(),
                'status' => Status::DISBURSED,
                'disburse_days_ago' => 42,
                'pay_installments' => 4,
                'mode' => 'bank_transfer',
                'ref' => 'NEFT-CHN-882104',
            ],
            // 2. Disbursed & OVERDUE (disbursed 7 weeks ago, only 1 instalment paid -> 5 overdue!)
            [
                'member' => 'kavitha',
                'plan' => 'cdp40',
                'principal' => 25000,
                'purpose' => 'Wholesale flower supply working capital',
                'loan_date' => now()->subWeeks(7)->toDateString(),
                'status' => Status::DISBURSED,
                'disburse_days_ago' => 49,
                'pay_installments' => 1,
                'mode' => 'cash',
                'ref' => 'CASH-VOUCHER-109',
            ],
            // 3. Disbursed with Group Cover + Reversal scenario
            [
                'member' => 'deepa',
                'plan' => 'ind12m',
                'principal' => 40000,
                'purpose' => 'Commercial baking oven purchase',
                'loan_date' => now()->subMonths(3)->toDateString(),
                'status' => Status::DISBURSED,
                'disburse_days_ago' => 85,
                'pay_installments' => 2,
                'group_cover_member' => 'lakshmi',
                'reverse_last_payment' => true,
                'mode' => 'upi',
                'ref' => 'UPI-6351290041',
            ],
            // 4. Fully Closed (all instalments repaid!)
            [
                'member' => 'sumathi',
                'plan' => 'pct24w',
                'principal' => 15000,
                'purpose' => 'Salon equipment upgrade',
                'loan_date' => now()->subWeeks(10)->toDateString(),
                'status' => Status::CLOSED,
                'disburse_days_ago' => 65,
                'mode' => 'bank_transfer',
                'ref' => 'IMPS-90124511',
            ],
            // 5. Pending Level-1 Approval (in_approval) - Member with Risk Flag!
            [
                'member' => 'revathi',
                'plan' => 'cdp40',
                'principal' => 35000,
                'purpose' => 'Grocery shop restocking',
                'loan_date' => now()->subDays(4)->toDateString(),
                'status' => Status::IN_APPROVAL,
                'approval_level' => 1,
            ],
            // 6. Pending Level-2 Approval (in_approval at level 2)
            [
                'member' => 'uma_active',
                'plan' => 'ind12m',
                'principal' => 60000,
                'purpose' => 'Cotton spinning motor replacement',
                'loan_date' => now()->subDays(5)->toDateString(),
                'status' => Status::IN_APPROVAL,
                'approval_level' => 2,
            ],
            // 7. Approved — ready for disbursement
            [
                'member' => 'vasanthi_active',
                'plan' => 'cdp40',
                'principal' => 45000,
                'purpose' => 'Wet grinder motor stock procurement',
                'loan_date' => now()->subDays(3)->toDateString(),
                'status' => Status::APPROVED,
            ],
            // 8. In Review
            [
                'member' => 'karthikeyan',
                'plan' => 'ind12m',
                'principal' => 50000,
                'purpose' => 'Diagnostic tools for two-wheeler workshop',
                'loan_date' => now()->subDays(2)->toDateString(),
                'status' => Status::REVIEW,
            ],
            // 9. Forming (Draft)
            [
                'member' => 'malathi',
                'plan' => 'pct24w',
                'principal' => 20000,
                'purpose' => 'Printer & lamination machine for DTP centre',
                'loan_date' => now()->toDateString(),
                'status' => Status::FORMING,
            ],
            // 10. On Hold
            [
                'member' => 'thenmozhi',
                'plan' => 'cdp40',
                'principal' => 18000,
                'purpose' => 'Kiln repair & clay stock',
                'loan_date' => now()->subDays(6)->toDateString(),
                'status' => Status::ON_HOLD,
                'note' => 'Pending witness phone verification',
            ],
            // 11. Rejected
            [
                'member' => 'saranya',
                'plan' => 'cdp40',
                'principal' => 75000,
                'purpose' => 'Catering utensils bulk order',
                'loan_date' => now()->subDays(9)->toDateString(),
                'status' => Status::REJECTED,
                'note' => 'Requested principal exceeds branch household debt-to-income cap',
            ],
            // 12. Cancelled
            [
                'member' => 'radha',
                'plan' => 'pct24w',
                'principal' => 12000,
                'purpose' => 'Seasonal bangle inventory',
                'loan_date' => now()->subDays(8)->toDateString(),
                'status' => Status::CANCELLED,
                'note' => 'Member withdrew application before submission',
            ],
            // 13. Written Off
            [
                'member' => 'eswari',
                'plan' => 'cdp40',
                'principal' => 20000,
                'purpose' => 'Vegetable stall working capital',
                'loan_date' => now()->subMonths(5)->toDateString(),
                'status' => Status::WRITTEN_OFF,
                'disburse_days_ago' => 145,
                'mode' => 'cash',
                'ref' => 'CASH-VOUCHER-044',
                'note' => 'Written off after 120+ days delinquency per committee resolution',
            ],
        ];

        foreach ($scenarios as $sc) {
            $member = $this->members[$sc['member']] ?? null;
            if (! $member || Loan::where('member_id', $member->id)->where('purpose', $sc['purpose'])->exists()) {
                continue;
            }

            $plan = $this->plans[$sc['plan']];
            $loan = $loanService->create([
                'member_id' => $member->id,
                'repayment_plan_id' => $plan->id,
                'principal' => $sc['principal'],
                'loan_date' => $sc['loan_date'],
                'purpose' => $sc['purpose'],
                'witnesses' => [
                    ['name' => 'Raghavan S', 'phone' => '9840551101', 'address' => '14, Anna Street, '.$member->memberGroup->centre->name],
                    ['name' => 'Vimala K', 'phone' => '9840551102', 'address' => '29, Bharathi Road, '.$member->memberGroup->centre->name],
                ],
            ], $this->staff['officer_chn'] ?? $this->admin);

            $this->advanceLoan($loan, $sc, $paymentService);
        }
    }

    /** @param array<string, mixed> $sc */
    private function advanceLoan(Loan $loan, array $sc, PaymentService $paymentService): void
    {
        $officer = $this->staff['officer_chn'] ?? $this->admin;
        $manager = $this->staff['manager_chn'] ?? $this->admin;
        $target = $sc['status'];

        $addEvent = function (string $event, ?string $from, string $to, User $actor, Carbon $at, ?string $comment = null, ?int $levelNo = null, ?string $effectiveOn = null) use ($loan) {
            LoanEvent::create([
                'loan_id' => $loan->id,
                'event' => $event,
                'from_status' => $from,
                'to_status' => $to,
                'level_no' => $levelNo,
                'user_id' => $actor->id,
                'reason' => $comment,
                'effective_on' => $effectiveOn,
                'occurred_at' => $at,
            ]);
        };

        $base = Carbon::parse($sc['loan_date']);

        if ($target === Status::FORMING) {
            return;
        }

        if ($target === Status::CANCELLED) {
            $addEvent('cancelled', Status::FORMING, Status::CANCELLED, $officer, $base->copy()->addDay(), $sc['note'] ?? null);
            $loan->status = Status::CANCELLED;
            $loan->saveQuietly();
            return;
        }

        $addEvent('submitted', Status::FORMING, Status::REVIEW, $officer, $base->copy()->addHours(4));
        if ($target === Status::REVIEW) {
            $loan->status = Status::REVIEW;
            $loan->saveQuietly();
            return;
        }

        if ($target === Status::ON_HOLD) {
            $addEvent('put_on_hold', Status::REVIEW, Status::ON_HOLD, $manager, $base->copy()->addDay(), $sc['note'] ?? null);
            $loan->status = Status::ON_HOLD;
            $loan->saveQuietly();
            return;
        }

        if ($target === Status::REJECTED) {
            $addEvent('rejected', Status::REVIEW, Status::REJECTED, $manager, $base->copy()->addDay(), $sc['note'] ?? null);
            $loan->status = Status::REJECTED;
            $loan->saveQuietly();
            return;
        }

        $addEvent('reviewed', Status::REVIEW, Status::IN_APPROVAL, $manager, $base->copy()->addDay());
        if ($target === Status::IN_APPROVAL) {
            $level = $sc['approval_level'] ?? 1;
            if ($level === 2) {
                $addEvent('approved', Status::IN_APPROVAL, Status::IN_APPROVAL, $manager, $base->copy()->addDays(2), 'Level 1 approved', 1);
            }
            $loan->status = Status::IN_APPROVAL;
            $loan->saveQuietly();
            return;
        }

        $addEvent('approved', Status::IN_APPROVAL, Status::IN_APPROVAL, $manager, $base->copy()->addDays(1), 'Level 1 approved', 1);
        $addEvent('approved', Status::IN_APPROVAL, Status::APPROVED, $this->admin, $base->copy()->addDays(2), 'Final approval granted', 2);
        $loan->status = Status::APPROVED;
        $loan->saveQuietly();

        if ($target === Status::APPROVED) {
            return;
        }

        // Disburse with realistic instalments & fee payment
        $disbursedDate = now()->subDays($sc['disburse_days_ago'] ?? 30)->toDateString();
        $this->disburseLoanDirect($loan, $disbursedDate, $sc['mode'] ?? 'bank_transfer', $sc['ref'] ?? ('TXN-'.$loan->id));

        if ($target === Status::CLOSED) {
            DB::transaction(function () use ($loan, $paymentService) {
                $totalOwed = PaymentService::total($loan->installments()->open()->get());
                if ($totalOwed->isGreaterThan(0)) {
                    $paymentService->record($loan->fresh(), $totalOwed, [
                        'payment_type' => 'settlement',
                        'payer_member_id' => $loan->member_id,
                        'collected_on' => now()->subDays(3)->toDateString(),
                        'collected_by' => ($this->staff['collector_chn'] ?? $this->admin)->id,
                        'entered_by' => $this->admin->id,
                        'reason' => 'Full early loan settlement',
                    ], settlement: true);
                    $paymentService->closeIfPaid($loan->fresh(), $this->admin, now()->subDays(3)->toDateString());
                }
            });
            return;
        }

        if ($target === Status::WRITTEN_OFF) {
            $addEvent('written_off', Status::DISBURSED, Status::WRITTEN_OFF, $this->admin, now()->subDays(5), $sc['note'] ?? 'Written off');
            $loan->status = Status::WRITTEN_OFF;
            $loan->saveQuietly();
            return;
        }

        // Record payments for disbursed loans
        $payCount = (int) ($sc['pay_installments'] ?? 0);
        if ($payCount > 0) {
            $installments = $loan->installments()->orderBy('installment_no')->take($payCount)->get();
            $lastPayment = null;
            foreach ($installments as $i => $inst) {
                $amt = PaymentService::outstanding($inst);
                if ($amt->isLessThanOrEqualTo(0)) {
                    continue;
                }
                $isCover = ! empty($sc['group_cover_member']) && $i === $payCount - 1;
                $payerId = $isCover ? $this->members[$sc['group_cover_member']]->id : $loan->member_id;
                $collectedOn = min(now()->toDateString(), Carbon::parse($inst->due_date)->toDateString());
                if ($collectedOn < $disbursedDate) {
                    $collectedOn = $disbursedDate;
                }
                $lastPayment = DB::transaction(fn () => $paymentService->record($loan->fresh(), $amt, [
                    'payment_type' => $isCover ? 'group_cover' : 'repayment',
                    'payer_member_id' => $payerId,
                    'collected_on' => $collectedOn,
                    'collected_by' => ($this->staff['collector_chn'] ?? $this->admin)->id,
                    'entered_by' => $this->admin->id,
                    'reason' => $isCover ? 'Group member covered instalment' : null,
                ], only: $inst));
            }

            if (! empty($sc['reverse_last_payment']) && $lastPayment) {
                $paymentService->reverse($lastPayment, 'Duplicate receipt entry corrected', $this->admin);
            }
        }
    }

    private function disburseLoanDirect(Loan $loan, string $disbursedDate, string $mode, string $reference): void
    {
        DB::transaction(function () use ($loan, $disbursedDate, $mode, $reference) {
            $calculator = app(LoanCalculator::class);
            $numbers = app(NumberGenerator::class);
            $terms = $loan->terms_snapshot;

            if ((float) ($terms['fee'] ?? 0) > 0) {
                LoanPayment::create([
                    'loan_id' => $loan->id,
                    'receipt_no' => $numbers->next('receipt', $loan->branch_id),
                    'payment_type' => 'fee',
                    'payer_member_id' => $loan->member_id,
                    'amount' => (string) $terms['fee'],
                    'collected_on' => $disbursedDate,
                    'collected_by' => $this->admin->id,
                    'entered_by' => $this->admin->id,
                ]);
            }

            $dates = $calculator->dueDates(
                $terms['plan']['frequency'],
                Carbon::parse($disbursedDate),
                $loan->memberGroup->centre->meeting_day,
                count($terms['rows']),
                7,
            );

            foreach ($terms['rows'] as $i => $row) {
                LoanInstallment::create([
                    'loan_id' => $loan->id,
                    'installment_no' => $row['installment_no'],
                    'stage_no' => $row['stage_no'],
                    'due_date' => $dates[$i],
                    'principal_due' => $row['principal'],
                    'interest_due' => $row['interest'],
                    'fee_due' => $row['fee'],
                ]);
            }

            $loan->payout_mode = $mode;
            $loan->payout_reference = $reference;
            $loan->status = Status::DISBURSED;
            $loan->saveQuietly();

            LoanEvent::create([
                'loan_id' => $loan->id,
                'event' => 'disbursed',
                'from_status' => Status::APPROVED,
                'to_status' => Status::DISBURSED,
                'user_id' => $this->admin->id,
                'effective_on' => $disbursedDate,
                'occurred_at' => Carbon::parse($disbursedDate),
            ]);
        });
    }

    private function seedGroupLoans(): void
    {
        $groupLoanService = app(GroupLoanService::class);
        $paymentService = app(PaymentService::class);

        // 1. Disbursed Group Loan (Kaveri SHG — 5 active members, 2 instalments already paid)
        if (! GroupLoan::where('purpose', 'SHG Collective Tailoring & Catering Cycle 1')->exists()) {
            $gl1 = $groupLoanService->create([
                'member_group_id' => $this->groups['kaveri']->id,
                'member_ids' => [
                    $this->members['ananya']->id,
                    $this->members['bhavani']->id,
                    $this->members['chitra']->id,
                    $this->members['divya']->id,
                    $this->members['fathima']->id,
                ],
                'repayment_plan_id' => $this->plans['grp30w']->id,
                'amount_per_member' => 25000,
                'loan_date' => now()->subWeeks(5)->toDateString(),
                'purpose' => 'SHG Collective Tailoring & Catering Cycle 1',
                'witnesses' => [
                    ['name' => 'Sundaram V', 'phone' => '9840771101', 'address' => 'Adyar Main Road, Chennai'],
                    ['name' => 'Geetha R', 'phone' => '9840771102', 'address' => 'Indira Nagar, Chennai'],
                ],
            ], $this->staff['officer_chn'] ?? $this->admin);

            foreach ($gl1->loans()->get() as $memberLoan) {
                $this->advanceLoan($memberLoan, [
                    'loan_date' => now()->subWeeks(5)->toDateString(),
                    'status' => Status::DISBURSED,
                    'disburse_days_ago' => 35,
                    'pay_installments' => 2,
                    'mode' => 'bank_transfer',
                    'ref' => 'NEFT-GRP-'.$memberLoan->id,
                ], $paymentService);
            }
        }

        // 2. Pending Approval Group Loan (Vaigai Pragati Group — 5 active members, in_approval)
        if (! GroupLoan::where('purpose', 'Madurai Textile & Spice Trade Group Cycle')->exists()) {
            $gl2 = $groupLoanService->create([
                'member_group_id' => $this->groups['vaigai']->id,
                'member_ids' => [
                    $this->members['gayathri']->id,
                    $this->members['hema']->id,
                    $this->members['indira']->id,
                    $this->members['jayanthi']->id,
                    $this->members['kokila']->id,
                ],
                'repayment_plan_id' => $this->plans['grp30w']->id,
                'amount_per_member' => 30000,
                'loan_date' => now()->subDays(3)->toDateString(),
                'purpose' => 'Madurai Textile & Spice Trade Group Cycle',
                'witnesses' => [
                    ['name' => 'Muthu P', 'phone' => '9842771101', 'address' => 'Anna Nagar, Madurai'],
                    ['name' => 'Latha K', 'phone' => '9842771102', 'address' => 'KK Nagar, Madurai'],
                ],
            ], $this->staff['manager_mad'] ?? $this->admin);

            foreach ($gl2->loans()->get() as $memberLoan) {
                $this->advanceLoan($memberLoan, [
                    'loan_date' => now()->subDays(3)->toDateString(),
                    'status' => Status::IN_APPROVAL,
                    'approval_level' => 1,
                ], $paymentService);
            }
        }

        // 3. Forming Group Loan (Meenakshi Micro Group — 5 active members, forming/draft)
        if (! GroupLoan::where('purpose', 'Thiruparankundram Dairy & Craft Group Cycle')->exists()) {
            $groupLoanService->create([
                'member_group_id' => $this->groups['meenakshi']->id,
                'member_ids' => [
                    $this->members['nandhini']->id,
                    $this->members['padma']->id,
                    $this->members['pavitra']->id,
                    $this->members['ranjani']->id,
                    $this->members['sangeetha']->id,
                ],
                'repayment_plan_id' => $this->plans['grp30w']->id,
                'amount_per_member' => 20000,
                'loan_date' => now()->toDateString(),
                'purpose' => 'Thiruparankundram Dairy & Craft Group Cycle',
                'witnesses' => [
                    ['name' => 'Arumugam S', 'phone' => '9842881101', 'address' => 'Temple Street, Madurai'],
                    ['name' => 'Selvi M', 'phone' => '9842881102', 'address' => 'South Car Street, Madurai'],
                ],
            ], $this->staff['manager_mad'] ?? $this->admin);
        }
    }

    private function seedCollectionSheets(): void
    {
        $sheetService = app(CollectionSheetService::class);
        $collector = $this->staff['collector_chn'] ?? $this->admin;

        // 1. Draft Collection Sheet for Adyar Women Hub (today)
        $adyar = $this->centres['adyar'];
        $today = now()->toDateString();
        if (! CollectionSheet::where('centre_id', $adyar->id)->whereDate('collection_date', $today)->exists()) {
            $sheetService->open($adyar, $today, $collector);
        }

        // 2. Submitted Collection Sheet for Adyar (yesterday)
        $yesterday = now()->subDay()->toDateString();
        if (! CollectionSheet::where('centre_id', $adyar->id)->whereDate('collection_date', $yesterday)->exists()) {
            $sheet = $sheetService->open($adyar, $yesterday, $collector);
            $lines = $sheet->lines()->get();
            if ($lines->isNotEmpty()) {
                $firstLine = $lines->first();
                $payload = $lines->map(fn ($l, $i) => [
                    'line_id' => $l->id,
                    'received' => $i === 0 ? (string) $l->expected_amount : null,
                ])->all();
                try {
                    $sheetService->submit($sheet, [
                        'lines' => $payload,
                        'collected_by' => $collector->id,
                        'remarks' => 'Field collection submitted; awaiting branch manager verification.',
                        'backdate_reason' => 'Previous day field sync',
                    ], $this->admin);
                } catch (\Throwable) {
                    // Leave as draft if no unpaid lines remain
                }
            }
        }

        // 3. Verified Collection Sheet for Valasaravakkam (2 days ago)
        $twoDaysAgo = now()->subDays(2)->toDateString();
        $valasaravakkam = $this->centres['valasaravakkam'];
        if (! CollectionSheet::where('centre_id', $valasaravakkam->id)->whereDate('collection_date', $twoDaysAgo)->exists()) {
            $sheet = $sheetService->open($valasaravakkam, $twoDaysAgo, $collector);
            $lines = $sheet->lines()->get();
            if ($lines->isNotEmpty()) {
                $payload = $lines->map(fn ($l, $i) => [
                    'line_id' => $l->id,
                    'received' => $i === 0 ? (string) $l->expected_amount : null,
                ])->all();
                try {
                    $submitted = $sheetService->submit($sheet, [
                        'lines' => $payload,
                        'collected_by' => $collector->id,
                        'remarks' => 'Verified morning centre collection.',
                        'backdate_reason' => 'Reconciled with bank deposit slip',
                    ], $this->admin);
                    $sheetService->verify($submitted, $this->admin);
                } catch (\Throwable) {
                    // Ignore if already settled
                }
            }
        }
    }

    private function seedActivityLogs(): void
    {
        if (ActivityLog::where('description', 'LIKE', '%[Sample]%')->exists()) {
            return;
        }

        $manager = $this->staff['manager_chn'] ?? $this->admin;
        $officer = $this->staff['officer_chn'] ?? $this->admin;
        $collector = $this->staff['collector_chn'] ?? $this->admin;

        $entries = [
            ['user' => $this->admin, 'action' => 'LOGIN', 'module' => 'Auth', 'level' => 'info', 'desc' => '[Sample] Super Admin signed in from Chennai HQ', 'ip' => '103.21.58.14', 'method' => 'POST', 'url' => '/api/v1/login', 'payload' => ['email' => 'dev@localhost.com', 'mfa' => false], 'mins' => 15],
            ['user' => $officer, 'action' => 'CREATE', 'module' => 'Member', 'level' => 'info', 'desc' => '[Sample] Registered new member Meera Rajendran in Siruvani Women Collective', 'ip' => '103.21.58.29', 'method' => 'POST', 'url' => '/api/v1/members', 'payload' => ['group' => 'Siruvani Women Collective', 'branch' => 'Coimbatore'], 'mins' => 42],
            ['user' => $manager, 'action' => 'APPROVE', 'module' => 'Loan', 'level' => 'info', 'desc' => '[Sample] Approved Level 1 review for individual loan (₹60,000)', 'ip' => '103.21.58.18', 'method' => 'POST', 'url' => '/api/v1/loans/approve', 'payload' => ['level' => 1, 'principal' => 60000], 'mins' => 85],
            ['user' => $collector, 'action' => 'CREATE', 'module' => 'Collection', 'level' => 'info', 'desc' => '[Sample] Submitted daily collection sheet for Adyar Women Hub', 'ip' => '49.207.194.12', 'method' => 'POST', 'url' => '/api/v1/collection-sheets/submit', 'payload' => ['centre' => 'Adyar Women Hub', 'lines_collected' => 4], 'mins' => 130],
            ['user' => $manager, 'action' => 'UPDATE', 'module' => 'Member', 'level' => 'warning', 'desc' => '[Sample] Placed member Nithya Senthil on hold pending address proof verification', 'ip' => '103.21.58.18', 'method' => 'POST', 'url' => '/api/v1/members/hold', 'payload' => ['reason' => 'Awaiting updated address proof verification'], 'mins' => 210],
            ['user' => $this->admin, 'action' => 'REVERSE', 'module' => 'Collection', 'level' => 'warning', 'desc' => '[Sample] Reversed duplicate repayment receipt for Deepa Krishnan', 'ip' => '103.21.58.14', 'method' => 'POST', 'url' => '/api/v1/loan-payments/reverse', 'payload' => ['reason' => 'Duplicate receipt entry corrected'], 'mins' => 320],
            ['user' => null, 'action' => 'LOGIN_FAILED', 'module' => 'Auth', 'level' => 'error', 'desc' => '[Sample] Repeated invalid login attempts blocked for unknown account', 'ip' => '185.220.101.44', 'method' => 'POST', 'url' => '/api/v1/login', 'payload' => ['attempts' => 5, 'locked_minutes' => 15], 'mins' => 410],
            ['user' => $officer, 'action' => 'REJECT', 'module' => 'Loan', 'level' => 'warning', 'desc' => '[Sample] Rejected loan application for Saranya Vijay (exceeded DTI cap)', 'ip' => '103.21.58.29', 'method' => 'POST', 'url' => '/api/v1/loans/reject', 'payload' => ['principal' => 75000, 'reason' => 'Exceeded household DTI cap'], 'mins' => 540],
            ['user' => $this->admin, 'action' => 'UPDATE', 'module' => 'Role', 'level' => 'info', 'desc' => '[Sample] Synchronized permissions for Field Collector role', 'ip' => '103.21.58.14', 'method' => 'PUT', 'url' => '/api/v1/roles/4', 'payload' => ['role' => 'Field Collector', 'permissions_updated' => true], 'mins' => 720],
            ['user' => $this->admin, 'action' => 'WRITE_OFF', 'module' => 'Loan', 'level' => 'critical', 'desc' => '[Sample] Loan written off after 120+ days delinquency per committee resolution', 'ip' => '103.21.58.14', 'method' => 'POST', 'url' => '/api/v1/loans/write-off', 'payload' => ['member' => 'Eswari Murugan', 'principal' => 20000], 'mins' => 1440],
            ['user' => $this->admin, 'action' => 'CREATE', 'module' => 'RepaymentPlan', 'level' => 'info', 'desc' => '[Sample] Created percentage-based Micro 24-Week Percentage Plan', 'ip' => '103.21.58.14', 'method' => 'POST', 'url' => '/api/v1/repayment-plans', 'payload' => ['code' => 'MICRO-24W-PCT', 'entry_mode' => 'percent'], 'mins' => 1800],
            ['user' => $this->admin, 'action' => 'CREATE', 'module' => 'Branch', 'level' => 'info', 'desc' => '[Sample] Added Coimbatore branch (CBE) to Southern Region', 'ip' => '103.21.58.14', 'method' => 'POST', 'url' => '/api/v1/branches', 'payload' => ['code' => 'CBE', 'name' => 'Coimbatore'], 'mins' => 2400],
        ];

        foreach ($entries as $e) {
            $ts = now()->subMinutes($e['mins']);
            ActivityLog::create([
                'user_id' => $e['user']?->id,
                'action' => $e['action'],
                'module' => $e['module'],
                'description' => $e['desc'],
                'payload' => $e['payload'],
                'level' => $e['level'],
                'ip_address' => $e['ip'],
                'user_agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) CREDIN-Web/1.0',
                'url' => $e['url'],
                'method' => $e['method'],
                'created_at' => $ts,
                'updated_at' => $ts,
            ]);
        }
    }

    private function seedNotifications(): void
    {
        if (DB::table('notifications')->where('notifiable_id', $this->admin->id)->count() >= 5) {
            return;
        }

        $items = [
            ['title' => 'Loan awaiting Level 1 approval', 'body' => 'Revathi Balasubramanian (₹35,000) is waiting in your approval queue (flagged member risk).', 'href' => '/loans?type=approvals', 'read' => false, 'mins' => 18],
            ['title' => 'Loan awaiting Level 2 approval', 'body' => 'Uma Maheswari (₹60,000 · Coimbatore) passed Level 1 and needs final approval.', 'href' => '/loans?type=approvals', 'read' => false, 'mins' => 55],
            ['title' => 'Group loan submitted for approval', 'body' => 'Vaigai Pragati Group (3 members · ₹30,000 each) is ready for review.', 'href' => '/loans?type=approvals', 'read' => false, 'mins' => 110],
            ['title' => 'Collection sheet pending verification', 'body' => 'Adyar Women Hub collection sheet was submitted by Senthil Murugan.', 'href' => '/collections', 'read' => false, 'mins' => 160],
            ['title' => 'Member registration awaiting approval', 'body' => 'Meera Rajendran (Siruvani Women Collective) passed KYC review.', 'href' => '/members?view=approvals', 'read' => false, 'mins' => 240],
            ['title' => 'Overdue instalments alert', 'body' => 'Kavitha Selvam has overdue weekly instalments on Valasaravakkam centre.', 'href' => '/collections', 'read' => true, 'mins' => 600],
            ['title' => 'Loan fully closed', 'body' => 'Sumathi Venkat completed full settlement of her Micro 24-Week loan.', 'href' => '/loans', 'read' => true, 'mins' => 1200],
        ];

        foreach ($items as $n) {
            $ts = now()->subMinutes($n['mins']);
            DB::table('notifications')->insert([
                'id' => (string) Str::uuid(),
                'type' => 'App\\Notifications\\SystemAlert',
                'notifiable_type' => User::class,
                'notifiable_id' => $this->admin->id,
                'data' => json_encode([
                    'title' => $n['title'],
                    'message' => $n['body'],
                    'url' => $n['href'],
                ]),
                'read_at' => $n['read'] ? $ts->copy()->addMinutes(30) : null,
                'created_at' => $ts,
                'updated_at' => $ts,
            ]);
        }
    }
}
