<?php

namespace Database\Seeders;

use App\Models\DocumentType;
use Illuminate\Database\Seeder;

/** Member and loan papers (spec 5B). Seed data only: staff change names and what is required in the app. */
class MemberDocumentTypeSeeder extends Seeder
{
    public function run(): void
    {
        $types = [
            'member_photo' => ['Member photo', true], 'nominee_photo' => ['Nominee photo', true],
            'aadhaar_front' => ['Aadhaar front', false], 'aadhaar_back' => ['Aadhaar back', false],
            'pan_card' => ['PAN card', false], 'bank_passbook' => ['Bank passbook', false],
            'passport' => ['Passport', false], 'ration_card' => ['Ration card', false], 'other' => ['Other', false],
        ];
        // Personal papers that stay valid: a verified one is reused on later loans instead of uploaded again.
        $reusable = ['member_photo', 'nominee_photo', 'aadhaar_front', 'aadhaar_back', 'pan_card', 'bank_passbook', 'ration_card'];
        foreach ($types as $slug => [$name, $required]) {
            DocumentType::firstOrCreate(['slug' => $slug], ['document_name' => $name, 'is_required' => $required, 'applies_to' => 'member', 'is_reusable' => in_array($slug, $reusable, true)]);
        }
        // Papers collected on a loan. Which plan needs which is set on the repayment plan.
        foreach (['income_proof' => 'Income proof', 'witness_id_proof' => 'Witness ID proof'] as $slug => $name) {
            DocumentType::firstOrCreate(['slug' => $slug], ['document_name' => $name, 'is_required' => false, 'applies_to' => 'loan', 'is_reusable' => false]);
        }
    }
}
