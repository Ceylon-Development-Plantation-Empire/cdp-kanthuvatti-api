<?php

namespace App\Support;

/**
 * Every status a member, a loan or a collection sheet can have, in one place. The database holds the
 * same words in its enum columns; code and tests use these names so no status is typed twice.
 */
final class Status
{
    // The approval cycle (members and loans).
    public const FORMING = 'forming';

    public const REVIEW = 'review';

    public const IN_APPROVAL = 'in_approval';

    public const APPROVED = 'approved';

    public const ON_HOLD = 'on_hold';

    public const REJECTED = 'rejected';

    // A member after approval.
    public const ACTIVE = 'active';

    public const INACTIVE = 'inactive';

    public const EXITED = 'exited';

    // A loan after approval.
    public const DISBURSED = 'disbursed';

    public const CLOSED = 'closed';

    public const CANCELLED = 'cancelled';

    public const WRITTEN_OFF = 'written_off';

    // A collection sheet or a document template that is still being written.
    public const DRAFT = 'draft';

    /** The statuses of a member, in the order of the database enum. */
    public const MEMBER = [self::FORMING, self::REVIEW, self::IN_APPROVAL, self::ACTIVE, self::INACTIVE, self::ON_HOLD, self::REJECTED, self::EXITED];

    /** The statuses of a loan, in the order of the database enum. */
    public const LOAN = [self::FORMING, self::REVIEW, self::IN_APPROVAL, self::APPROVED, self::ON_HOLD, self::DISBURSED, self::CLOSED, self::REJECTED, self::CANCELLED, self::WRITTEN_OFF];

    /** Where a record can be put on hold or rejected from. */
    public const HOLDABLE = [self::FORMING, self::REVIEW, self::IN_APPROVAL, self::APPROVED];

    /** A loan that is still on its way to payout. */
    public const LOAN_OPEN = [self::FORMING, self::REVIEW, self::IN_APPROVAL, self::APPROVED, self::ON_HOLD];

    /** A member still on the way to being active. */
    public const MEMBER_OPEN = [self::FORMING, self::REVIEW, self::IN_APPROVAL, self::ON_HOLD];

    /** A loan that is over: its papers and money no longer change. */
    public const LOAN_FROZEN = [self::CLOSED, self::REJECTED, self::CANCELLED, self::WRITTEN_OFF];

    /** A loan turned down or stopped before payout: any fee taken is owed back. */
    public const LOAN_NOT_PAID_OUT = [self::REJECTED, self::CANCELLED];

    /** A member who is in the group's books. */
    public const MEMBER_IN_GROUP = [self::ACTIVE, self::INACTIVE];
}
