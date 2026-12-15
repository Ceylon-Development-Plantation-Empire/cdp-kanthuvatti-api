<?php

namespace Database\Seeders;

use App\Models\ApprovalLevel;
use Illuminate\Database\Seeder;

class ApprovalLevelSeeder extends Seeder
{
    public function run(): void
    {
        foreach ([['loan', 1, 'Approver 1'], ['loan', 2, 'Approver 2'], ['member', 1, 'Member approver']] as [$appliesTo, $levelNo, $name]) {
            ApprovalLevel::firstOrCreate(
                ['applies_to' => $appliesTo, 'level_no' => $levelNo],
                ['name' => $name, 'target_days' => 2, 'permission_id' => ApprovalLevel::permissionFor($appliesTo, $levelNo)->id],
            );
        }
    }
}
