<?php

namespace App\Services;

use App\Exceptions\RuleException;
use App\Models\LoanProduct;
use App\Models\LoanType;
use App\Models\RepaymentPlan;
use App\Models\Setting;
use App\Models\User;

/**
 * Which product a loan is made under, and whether the chosen plan is allowed for it.
 * Nothing here prices a loan: the repayment plan and LoanCalculator do that.
 */
class ProductRules
{
    public const OVERRIDE = 'Loan Product Default Override';

    /**
     * The product columns of a loan. When saving, the product and its type are locked and marked as used,
     * and a plan other than the default needs a reason. Call inside a transaction when saving.
     *
     * @return array{loan_type_id: ?int, loan_product_id: ?int, product_snapshot: ?array<string, mixed>}
     */
    public function resolve(array $data, string $mode, RepaymentPlan $plan, ?User $user, bool $saving): array
    {
        if (empty($data['loan_product_id'])) {
            if (Setting::get('loan.product_required')) {
                throw new RuleException('Choose a loan product.', 'loan_product_id');
            }

            return ['loan_type_id' => null, 'loan_product_id' => null, 'product_snapshot' => null];
        }

        $product = LoanProduct::query()->when($saving, fn ($q) => $q->lockForUpdate())->findOrFail($data['loan_product_id']);
        $type = LoanType::query()->when($saving, fn ($q) => $q->lockForUpdate())->findOrFail($product->loan_type_id);
        if (! $product->is_active || ! $type->is_active) {
            throw new RuleException('This loan product is not active.', 'loan_product_id');
        }
        if (! $product->offers($mode)) {
            throw $mode === 'group'
                ? new RuleException('This product is not for group loans.', 'loan_product_id')
                : new RuleException('This product is not for individual loans.', 'loan_product_id');
        }

        $overridden = $product->default_plan_code !== null && $plan->code !== $product->default_plan_code;
        $reason = trim((string) ($data['override_reason'] ?? ''));
        if ($overridden) {
            if (! $user?->can(self::OVERRIDE)) {
                throw new RuleException('You do not have permission to use a plan other than the product default.', 'repayment_plan_id', 403);
            }
            if ($saving && $reason === '') {
                throw new RuleException('Give a reason for not using the default plan.', 'override_reason');
            }
        }

        if ($saving) {
            foreach ([$product, $type] as $model) {
                if ($model->first_used_at === null) {
                    $model->forceFill(['first_used_at' => now()])->save();
                }
            }
        }

        $default = $product->default_plan_code === null ? null : RepaymentPlan::where('code', $product->default_plan_code)
            ->activeOn($data['loan_date'])->orderByDesc('version')->first(['id', 'version']);

        return [
            'loan_type_id' => $type->id,
            'loan_product_id' => $product->id,
            'product_snapshot' => [
                'type' => $type->only('id', 'code', 'name'),
                'product' => $product->only('id', 'code', 'name', 'lending_mode'),
                'default_plan' => $product->default_plan_code === null ? null
                    : ['code' => $product->default_plan_code, 'id' => $default?->id, 'version' => $default?->version],
                'selected_plan' => $plan->only('id', 'code', 'version', 'name'),
                'overridden' => $overridden,
                'override_reason' => $overridden && $reason !== '' ? $reason : null,
                'override_by' => $overridden ? ['id' => $user->id, 'name' => $user->name] : null,
                'recorded_at' => now()->toIso8601String(),
            ],
        ];
    }
}
