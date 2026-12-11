<?php

namespace App\Services;

use App\Models\ConfigVersion;
use App\Models\LoanConfigGroup;
use App\Models\RepaymentPlan;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ConfigService
{
    public function __construct(private LoanCalculator $calculator) {}

    public function savePlan(array $data, int $userId, ?RepaymentPlan $plan = null): RepaymentPlan
    {
        $stages = collect($data['stages'])->map(fn (array $s) => (object) $s)->sortBy('from_period')->values();
        if ($problem = $this->calculator->stageProblem($stages, (int) $data['duration'])) {
            throw ValidationException::withMessages(['stages' => $problem]);
        }

        return DB::transaction(function () use ($data, $stages, $userId, $plan) {
            $plan ??= new RepaymentPlan;
            $plan->fill(collect($data)->only(['name', 'description', 'frequency', 'duration', 'is_active'])->all())->save();

            // Stages keep their id, so the amounts entered against them in each group survive an edit.
            $kept = [];
            foreach ($stages as $stage) {
                $row = ! empty($stage->id) ? $plan->stages()->find($stage->id) : null;
                $row ??= $plan->stages()->make();
                $row->fill(['name' => $stage->name, 'from_period' => $stage->from_period, 'to_period' => $stage->to_period])->save();
                $kept[] = $row->id;
            }
            $plan->stages()->whereNotIn('id', $kept)->delete();

            LoanConfigGroup::whereHas('plans', fn ($q) => $q->whereKey($plan->id))->get()->each(fn ($group) => $this->record($group, $userId));

            return $plan->load('stages');
        });
    }

    public function saveGroup(array $data, int $userId, ?LoanConfigGroup $group = null): LoanConfigGroup
    {
        $plans = RepaymentPlan::with('stages')->findMany($data['plan_ids']);
        // The validator rebuilds lists field by field, so optional fields can leave them out of order.
        ksort($data['ranges']);
        if (isset($data['fees'])) {
            ksort($data['fees']);
        }
        $this->checkRanges($data['ranges'], $plans);
        $this->checkFees($data['fees'] ?? [], count($data['ranges']));

        return DB::transaction(function () use ($data, $userId, $group, $plans) {
            $group ??= new LoanConfigGroup;
            $group->fill(collect($data)->only(['name', 'description', 'loan_type', 'is_active', 'effective_from', 'effective_to'])->all())->save();
            $group->plans()->sync($plans->modelKeys());

            // Rewritten as a whole: loans carry their own copy of the configuration they were made with.
            $group->fees()->delete();
            $group->ranges()->delete();
            $ranges = [];
            foreach ($data['ranges'] as $range) {
                $row = $group->ranges()->create(['min_amount' => $range['min_amount'], 'max_amount' => $range['max_amount'], 'is_active' => $range['is_active'] ?? true]);
                foreach (collect($range['rules'])->whereIn('stage_id', $plans->pluck('stages')->flatten()->pluck('id')) as $rule) {
                    $row->rules()->create([
                        'repayment_plan_stage_id' => $rule['stage_id'], 'method' => $rule['method'], 'value' => $rule['value'],
                        'basis' => $rule['method'] === 'percentage' ? $rule['basis'] : null, 'applies' => $rule['applies'],
                    ]);
                }
                $ranges[] = $row->id;
            }
            foreach ($data['fees'] ?? [] as $fee) {
                $group->fees()->create([
                    'loan_amount_range_id' => isset($fee['range_index']) ? $ranges[$fee['range_index']] : null,
                    'method' => $fee['method'], 'value' => $fee['value'],
                    'basis' => $fee['method'] === 'percentage' ? $fee['basis'] : null,
                    'collect' => $fee['collect'], 'is_enabled' => $fee['is_enabled'] ?? true,
                    'effective_from' => $fee['effective_from'] ?? null, 'effective_to' => $fee['effective_to'] ?? null,
                ]);
            }
            $this->record($group, $userId);

            return $group;
        });
    }

    /** The configuration in the shape the editor sends it back. */
    public function export(LoanConfigGroup $group): array
    {
        $group->load(['plans.stages', 'ranges.rules', 'fees']);
        $index = $group->ranges->pluck('id')->flip();

        return [
            ...$group->only(['id', 'name', 'description', 'loan_type', 'is_active', 'version']),
            'effective_from' => $group->effective_from?->toDateString(),
            'effective_to' => $group->effective_to?->toDateString(),
            'plan_ids' => $group->plans->modelKeys(),
            'plans' => $group->plans->toArray(),
            'ranges' => $group->ranges->map(fn ($r) => [
                'min_amount' => $r->min_amount, 'max_amount' => $r->max_amount, 'is_active' => $r->is_active,
                'rules' => $r->rules->map(fn ($x) => [
                    'stage_id' => $x->repayment_plan_stage_id, 'method' => $x->method, 'value' => $x->value, 'basis' => $x->basis, 'applies' => $x->applies,
                ])->all(),
            ])->all(),
            'fees' => $group->fees->map(fn ($f) => [
                ...$f->only(['method', 'value', 'basis', 'collect', 'is_enabled']),
                'range_index' => $f->loan_amount_range_id ? $index[$f->loan_amount_range_id] : null,
                'effective_from' => $f->effective_from?->toDateString(),
                'effective_to' => $f->effective_to?->toDateString(),
            ])->all(),
        ];
    }

    private function record(LoanConfigGroup $group, int $userId): void
    {
        $group->increment('version');
        ConfigVersion::create([
            'loan_config_group_id' => $group->id, 'version' => $group->version,
            'snapshot' => $this->export($group->fresh()), 'changed_by' => $userId,
        ]);
    }

    private function checkRanges(array $ranges, $plans): void
    {
        $errors = [];
        foreach ($ranges as $i => $range) {
            $n = $i + 1;
            if ((float) $range['max_amount'] < (float) $range['min_amount']) {
                $errors["ranges.{$i}"] = __('Amount range :number: the maximum is below the minimum.', ['number' => $n]);
            }
            foreach (array_slice($ranges, 0, $i, true) as $j => $other) {
                $bothActive = ($range['is_active'] ?? true) && ($other['is_active'] ?? true);
                if ($bothActive && (float) $range['min_amount'] <= (float) $other['max_amount'] && (float) $range['max_amount'] >= (float) $other['min_amount']) {
                    $errors["ranges.{$i}"] = __('Amount range :number overlaps range :other.', ['number' => $n, 'other' => $j + 1]);
                }
            }
            $rules = collect($range['rules'])->keyBy('stage_id');
            foreach ($plans as $plan) {
                $whole = 0;
                foreach ($plan->stages as $stage) {
                    $rule = $rules->get($stage->id);
                    $where = ['number' => $n, 'stage' => $stage->name, 'plan' => $plan->name];
                    if (! $rule) {
                        $errors["ranges.{$i}.{$stage->id}"] = __('Amount range :number: stage ":stage" of plan ":plan" is not set.', $where);

                        continue;
                    }
                    $allowed = $rule['method'] === 'fixed' ? ['installment', 'interest'] : ['installment', 'stage', 'tenure'];
                    if (! in_array($rule['applies'], $allowed, true) || ($rule['method'] === 'percentage' && (float) $rule['value'] > 100)) {
                        $errors["ranges.{$i}.{$stage->id}"] = __('Amount range :number: stage ":stage" of plan ":plan" is not valid.', $where);
                    }
                    $whole += $rule['method'] === 'fixed' && $rule['applies'] === 'installment' ? 1 : 0;
                }
                if ($whole > 0 && $whole < $plan->stages->count()) {
                    $errors["ranges.{$i}.plan{$plan->id}"] = __('Fixed instalment amounts must be used for every stage of a plan, or for none.');
                }
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function checkFees(array $fees, int $ranges): void
    {
        foreach ($fees as $i => $fee) {
            if (isset($fee['range_index']) && $fee['range_index'] >= $ranges) {
                throw ValidationException::withMessages(["fees.{$i}" => __('The fee points to a missing amount range.')]);
            }
            if ($fee['method'] === 'percentage' && (float) $fee['value'] > 100) {
                throw ValidationException::withMessages(["fees.{$i}" => __('A percentage cannot be above 100.')]);
            }
            foreach (array_slice($fees, 0, $i, true) as $other) {
                $overlap = ($fee['is_enabled'] ?? true) && ($other['is_enabled'] ?? true)
                    && ($fee['range_index'] ?? null) === ($other['range_index'] ?? null)
                    && ($fee['effective_from'] ?? '0000') <= ($other['effective_to'] ?? '9999')
                    && ($other['effective_from'] ?? '0000') <= ($fee['effective_to'] ?? '9999');
                if ($overlap) {
                    throw ValidationException::withMessages(["fees.{$i}" => __('Only one documentation fee can be in force for the same amount range.')]);
                }
            }
        }
    }
}
