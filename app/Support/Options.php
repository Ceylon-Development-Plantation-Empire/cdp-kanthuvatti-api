<?php

namespace App\Support;

use App\Models\MemberGroup;
use App\Models\RepaymentPlan;
use App\Models\Setting;

/**
 * Every list a screen offers in a dropdown, from one place. Lists a company may change are settings;
 * the rest follow the database and the kit's own validation (`OptionsTest` keeps them in step).
 */
class Options
{
    /** Branch types the kit's branch requests accept. */
    public const BRANCH_TYPES = ['main', 'city', 'satellite', 'mobile'];

    /** Designation levels the kit's designation requests accept, lowest first. */
    public const DESIGNATION_LEVELS = ['entry', 'mid', 'senior', 'lead', 'executive', 'Manager', 'Director'];

    /** What a user account can be: the kit's rule. */
    public const USER_TYPES = ['admin', 'staff'];

    /** @return array<string, list<mixed>> */
    public static function all(): array
    {
        return [
            'genders' => array_values((array) Setting::get('lookup.genders')),
            'marital_statuses' => array_values((array) Setting::get('lookup.marital_statuses')),
            'relationships' => array_values((array) Setting::get('lookup.relationships')),
            'meeting_days' => array_values((array) Setting::get('lookup.meeting_days')),
            'payout_modes' => array_values((array) Setting::get('loan.payout_modes')),
            'gender_policies' => MemberGroup::GENDER_POLICIES,
            'branch_types' => self::BRANCH_TYPES,
            'designation_levels' => self::DESIGNATION_LEVELS,
            'user_types' => self::USER_TYPES,
            'member_statuses' => Status::MEMBER,
            'loan_statuses' => Status::LOAN,
            'plan_loan_types' => RepaymentPlan::LOAN_TYPES,
            'plan_frequencies' => RepaymentPlan::FREQUENCIES,
            'plan_statuses' => RepaymentPlan::STATUSES,
            'rounding_units' => RepaymentPlan::ROUNDING_UNITS,
            'fee_types' => RepaymentPlan::FEE_TYPES,
            'gst_treatments' => RepaymentPlan::GST_TREATMENTS,
        ];
    }
}
