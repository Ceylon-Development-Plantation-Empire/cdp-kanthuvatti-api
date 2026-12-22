<?php

namespace Tests\Support;

/**
 * Read-only queries that show, before Phase 2 and Phase 3 change any rule, which rows the new rules would touch.
 * Every query is one SELECT. They are tested on fixtures in tests/Feature/DataChecksTest.php; nobody has run them
 * against live data. Named bindings, where a query has any, are listed beside it.
 */
final class Phase1DataChecks
{
    /** @return array<string, array{title: string, why: string, bindings: list<string>, sql: string}> */
    public static function all(): array
    {
        return [
            'members_with_several_non_closed_loans' => [
                'title' => 'Members with more than one loan that is not closed, rejected or cancelled',
                'why' => 'The database allows this only when one of the loans is written off. Phase 2 makes a written-off loan with an unpaid balance block a new loan.',
                'bindings' => [],
                'sql' => <<<'SQL'
SELECT l.member_id, m.member_no, COUNT(*) AS loans, GROUP_CONCAT(CONCAT(l.loan_no, ' (', l.status, ')') ORDER BY l.id SEPARATOR ', ') AS loan_list
FROM loans l
JOIN members m ON m.id = l.member_id
WHERE l.status NOT IN ('closed', 'rejected', 'cancelled')
GROUP BY l.member_id, m.member_no
HAVING COUNT(*) > 1
ORDER BY l.member_id
SQL,
            ],
            'written_off_loans_with_unpaid_instalments' => [
                'title' => 'Written-off loans that still have an unpaid amount',
                'why' => 'These are the loans that will start blocking their members in Phase 2, and the members who may today hold a second loan.',
                'bindings' => [],
                'sql' => <<<'SQL'
SELECT l.id AS loan_id, l.loan_no, l.member_id, m.member_no,
       SUM(i.principal_due + i.interest_due + i.fee_due - i.principal_paid - i.interest_paid - i.fee_paid) AS unpaid,
       EXISTS (SELECT 1 FROM loans o WHERE o.member_id = l.member_id AND o.id <> l.id AND o.status NOT IN ('closed', 'rejected', 'cancelled', 'written_off')) AS member_has_another_open_loan
FROM loans l
JOIN members m ON m.id = l.member_id
JOIN loan_installments i ON i.loan_id = l.id AND i.status IN ('due', 'partial')
WHERE l.status = 'written_off'
GROUP BY l.id, l.loan_no, l.member_id, m.member_no
HAVING unpaid > 0
ORDER BY l.id
SQL,
            ],
            'active_groups_without_a_leader' => [
                'title' => 'Active groups with no current leader',
                'why' => 'Phase 3 requires a Leader and a Vice Leader. These groups need one named before the rule is enforced.',
                'bindings' => [],
                'sql' => <<<'SQL'
SELECT g.id AS member_group_id, g.code, g.centre_id
FROM member_groups g
WHERE g.is_active = 1 AND g.dissolved_on IS NULL
  AND NOT EXISTS (SELECT 1 FROM memberships s WHERE s.member_group_id = g.id AND s.role = 'leader' AND s.to_date IS NULL)
ORDER BY g.id
SQL,
            ],
            'members_holding_several_leadership_roles' => [
                'title' => 'Members who hold more than one current leadership role',
                'why' => 'Phase 3 requires the Leader and the Vice Leader to be different members. A member in two roles of one group needs one of them handed over first.',
                'bindings' => [],
                'sql' => <<<'SQL'
SELECT s.member_id, m.member_no, COUNT(*) AS roles, GROUP_CONCAT(CONCAT(s.role, IF(s.member_group_id IS NULL, CONCAT(' of centre ', s.centre_id), CONCAT(' of group ', s.member_group_id))) ORDER BY s.id SEPARATOR ', ') AS role_list
FROM memberships s
JOIN members m ON m.id = s.member_id
WHERE s.role <> 'member' AND s.to_date IS NULL
GROUP BY s.member_id, m.member_no
HAVING COUNT(*) > 1
ORDER BY s.member_id
SQL,
            ],
            'active_groups_outside_the_size_limits' => [
                'title' => 'Active groups whose size is below the minimum or above the maximum',
                'why' => 'The global limits are the fallback of Phase 3 (5 and 15 today). Bind the values the settings hold. A group counts members who are not rejected or exited and not deleted.',
                'bindings' => ['min_members', 'max_members'],
                'sql' => <<<'SQL'
SELECT g.id AS member_group_id, g.code, COUNT(m.id) AS members,
       CASE WHEN COUNT(m.id) < :min_members THEN 'below minimum' ELSE 'above maximum' END AS problem
FROM member_groups g
LEFT JOIN members m ON m.member_group_id = g.id AND m.deleted_at IS NULL AND m.status NOT IN ('rejected', 'exited')
WHERE g.is_active = 1 AND g.dissolved_on IS NULL
GROUP BY g.id, g.code
HAVING COUNT(m.id) < :min_members_again OR COUNT(m.id) > :max_members
ORDER BY g.id
SQL,
            ],
            'members_with_an_unfinished_group_loan_share' => [
                'title' => 'Members whose share of a group loan is not closed, rejected or cancelled',
                'why' => 'Phase 3 blocks a group transfer while the member has an outstanding individual loan or group-loan share.',
                'bindings' => [],
                'sql' => <<<'SQL'
SELECT l.member_id, m.member_no, l.id AS loan_id, l.loan_no, l.group_loan_id, l.status
FROM loans l
JOIN members m ON m.id = l.member_id
WHERE l.group_loan_id IS NOT NULL AND l.status NOT IN ('closed', 'rejected', 'cancelled')
ORDER BY l.group_loan_id, l.id
SQL,
            ],
        ];
    }

    /** The named bindings of a query, with the values the Phase 3 fallback uses unless a caller gives others. */
    public static function bindings(string $name, int $min = 5, int $max = 15): array
    {
        return match ($name) {
            'active_groups_outside_the_size_limits' => ['min_members' => $min, 'min_members_again' => $min, 'max_members' => $max],
            default => [],
        };
    }
}
