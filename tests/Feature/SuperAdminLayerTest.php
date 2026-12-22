<?php

use App\Exceptions\RuleException;
use App\Models\Centre;
use App\Models\CustomField;
use App\Models\DocumentType;
use App\Models\Setting;
use App\Services\Backdate;
use Database\Seeders\ApprovalLevelSeeder;

// Spec 5F, Layer 2: the route permission is needed, and for dangerous actions so is the Super Admin role.

beforeEach(function () {
    $this->place = makePlace();
});

/** [label, method, url, body, permission, "Only Super Admin can ..." message] */
function layerTwoActions(): array
{
    $reason = ['reason' => 'Test reason'];

    return [
        ['delete centres', 'DELETE', '/api/v1/centres/999999', [], 'Centre Delete', 'Only Super Admin can delete centres'],
        ['delete member groups', 'DELETE', '/api/v1/member-groups/999999', [], 'Member Group Delete', 'Only Super Admin can delete member groups'],
        ['delete repayment plans', 'DELETE', '/api/v1/repayment-plans/999999', [], 'Repayment Plan Delete', 'Only Super Admin can delete repayment plans'],
        ['delete document types', 'DELETE', '/api/v1/document-types/999999', [], 'Document Type Delete', 'Only Super Admin can delete document types'],
        ['delete approval levels', 'DELETE', '/api/v1/approval-levels/999999', [], 'Approval Level Delete', 'Only Super Admin can delete approval levels'],
        ['delete territories', 'DELETE', '/api/v1/territories/999999', [], 'Territory Delete', 'Only Super Admin can delete territories'],
        ['delete custom fields', 'DELETE', '/api/v1/custom-fields/999999', [], 'Custom Field Delete', 'Only Super Admin can delete custom fields'],
        ['delete notification rules', 'DELETE', '/api/v1/notification-rules/999999', [], 'Notification Rule Delete', 'Only Super Admin can delete notification rules'],
        ['delete members', 'DELETE', '/api/v1/members/999999', [], 'Member Delete', 'Only Super Admin can delete members'],
        ['delete loans', 'DELETE', '/api/v1/loans/999999', [], 'Loan Delete', 'Only Super Admin can delete loans'],
        ['delete group loans', 'DELETE', '/api/v1/group-loans/999999', [], 'Group Loan Delete', 'Only Super Admin can delete group loans'],
        ['write off a loan', 'POST', '/api/v1/loans/999999/write-off', $reason, 'Loan Write Off', 'Only Super Admin can write off a loan'],
        ['reverse a payment', 'POST', '/api/v1/loan-payments/999999/reverse', $reason, 'Collection Reverse', 'Only Super Admin can reverse a payment'],
        ['publish document templates', 'POST', '/api/v1/document-templates/999999/publish', ['change_note' => 'Test'], 'Document Template Publish', 'Only Super Admin can publish document templates'],
        ['change system settings', 'PUT', '/api/v1/settings/group.max_members', ['value' => 12], 'Setting Update', 'Only Super Admin can change system settings'],
    ];
}

it('refuses every Layer-2 action without the permission, and with the permission but not the Super Admin role', function () {
    // The kit's document type delete looks the record up before its Super Admin check, so it needs a real one.
    $type = DocumentType::create(['document_name' => 'Kept paper']);
    foreach (layerTwoActions() as [$label, $method, $url, $body, $permission, $message]) {
        $url = str_replace('document-types/999999', "document-types/{$type->id}", $url);
        // No permission at all: stopped at the route.
        actingAsWithPermissions([], 'Nobody');
        test()->json($method, $url, $body)->assertForbidden();

        // The permission alone is not enough.
        actingAsWithPermissions([$permission], 'Clerk');
        $response = test()->json($method, $url, $body);
        expect($response->status())->toBe(403, "{$label}: got {$response->status()}");
        expect($response->json('message'))->toBe($message, "{$label}: wrong message");
    }
});

it('lets a Super Admin with the permission through every Layer-2 action', function () {
    foreach (layerTwoActions() as [$label, $method, $url, $body, $permission]) {
        actingAsWithPermissions([$permission], 'Super Admin');
        // The ids do not exist: a 404 or 422 proves the check passed and the action was reached.
        expect(test()->json($method, $url, $body)->status())->not->toBe(403, "{$label}: a Super Admin was refused");
    }
});

it('deletes and changes real records as a Super Admin, and not as a plain user with the permission', function () {
    $centre = Centre::create(['branch_id' => $this->place['branch']->id, 'territory_id' => $this->place['territory']->id, 'code' => 'B1C02', 'name' => 'Empty', 'meeting_day' => 2, 'formed_on' => '2026-01-01']);
    $type = DocumentType::create(['document_name' => 'Spare paper']);
    $field = CustomField::create(['applies_to' => 'loan', 'code' => 'spare', 'label_ta' => 'x', 'label_en' => 'Spare', 'field_type' => 'text', 'is_required' => false, 'is_searchable' => false, 'created_by' => App\Models\User::factory()->create()->id]);

    actingAsWithPermissions(['Centre Delete', 'Document Type Delete', 'Custom Field Delete', 'Setting Update', 'Setting Index'], 'Clerk');
    $this->deleteJson("/api/v1/centres/{$centre->id}")->assertForbidden();
    $this->deleteJson("/api/v1/document-types/{$type->id}")->assertForbidden();
    $this->deleteJson("/api/v1/custom-fields/{$field->id}")->assertForbidden();
    $this->putJson('/api/v1/settings/group.max_members', ['value' => 12])->assertForbidden();
    expect(Centre::find($centre->id))->not->toBeNull()->and(DocumentType::find($type->id))->not->toBeNull();

    actingAsWithPermissions(['Centre Delete', 'Document Type Delete', 'Custom Field Delete', 'Setting Update', 'Setting Index'], 'Super Admin');
    $this->deleteJson("/api/v1/centres/{$centre->id}")->assertOk();
    $this->deleteJson("/api/v1/document-types/{$type->id}")->assertOk();
    $this->deleteJson("/api/v1/custom-fields/{$field->id}")->assertOk();
    $this->putJson('/api/v1/settings/group.max_members', ['value' => 12])->assertOk();
    expect(Centre::find($centre->id))->toBeNull();
});

it('needs the Super Admin role for any earlier date, even with the Backdate permission', function () {
    $this->travelTo('2026-12-14 06:00:00');
    Setting::put('loan.backdate_max_days', 5);

    $clerk = actingAsWithPermissions(['Loan Backdate'], 'Clerk');
    expect(fn () => Backdate::resolve('2026-12-12', 'Paid at the meeting', $clerk, $this->place['branch']->id, null, 'collected_on'))
        ->toThrow(RuleException::class, 'Only Super Admin can enter an earlier date.');

    $admin = actingAsWithPermissions(['Loan Backdate'], 'Super Admin');
    expect(Backdate::resolve('2026-12-12', 'Paid at the meeting', $admin, $this->place['branch']->id, null, 'collected_on'))->toBe('2026-12-12');

    $nobody = actingAsWithPermissions([], 'Nobody');
    expect(fn () => Backdate::resolve('2026-12-12', 'x', $nobody, $this->place['branch']->id, null, 'collected_on'))->toThrow(RuleException::class, 'You may not enter an earlier date.');
});
