<?php

namespace App\Support;

/**
 * Domain permissions, written module.action (Requirements §13.3).
 * PermissionsSeeder reads this list; add new actions here only.
 */
final class Permissions
{
    public const DOMAIN = [
        'Members' => [
            'members.view', 'members.create', 'members.edit', 'members.delete', 'members.export',
            'members.aadhaar.view_full', 'members.bank.view_full',
        ],
        'Groups' => ['groups.view', 'groups.create', 'groups.edit', 'groups.delete', 'groups.members.manage', 'groups.leadership.manage', 'groups.export'],
        'Centres' => ['centres.view', 'centres.create', 'centres.edit', 'centres.delete', 'centres.export'],
        'Loans' => [
            'loans.view', 'loans.create', 'loans.edit', 'loans.submit', 'loans.approve.level1', 'loans.approve.level2', 'loans.approve.level3', 'loans.reject',
            'loans.send_back', 'loans.disburse', 'loans.cancel', 'loans.reschedule', 'loans.write_off',
            'loans.fees.collect', 'loans.export',
        ],
        'Schemes' => ['schemes.view', 'schemes.manage'],
        'Collections' => [
            'collections.view', 'collections.create', 'collections.handover', 'collections.verify',
            'collections.reverse', 'collections.backdate', 'collections.direct_payment', 'collections.export',
        ],
        'Documents' => [
            'documents.view', 'documents.print', 'documents.reprint', 'documents.download',
            'documents.signers.mark', 'documents.templates.manage',
        ],
        'Signed Copies' => [
            'signed_copies.upload', 'signed_copies.download', 'signed_copies.verify', 'signed_copies.reject',
        ],
        'Employees' => ['employees.id_number.view_full'],
        'Settings' => ['settings.manage'],
        'Data' => ['data.import'],
        'Users' => ['users.sessions.revoke'],
        'Approvals' => ['approvals.configure'],
        'Notification Rules' => ['notifications.configure'],
        'Repayment Records' => ['members.repayment_record.remark'],
        'Records' => ['records.restore', 'records.delete_permanent'],
    ];
}
