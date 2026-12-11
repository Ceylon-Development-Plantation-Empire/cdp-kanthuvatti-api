<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\Group;
use App\Models\Loan;
use App\Models\Member;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class MemberService
{
    public const PHOTOS = ['member_photo', 'nominee_photo'];

    /** @param array<string, mixed> $data validated input */
    public function save(Member $member, array $data, int $userId): Member
    {
        return DB::transaction(function () use ($member, $data, $userId) {
            $previousGroup = $member->group_id;
            $member->fill($data);

            if (isset($data['group_id'])) {
                $member->branch_id = Group::findOrFail($data['group_id'])->branch_id;
            }
            if (! empty($data['aadhaar'])) {
                $member->setAadhaar($data['aadhaar']);
            }
            if (! empty($data['bank_account'])) {
                $member->setBankAccount($data['bank_account']);
            }
            $member->save();

            if ($member->member_no === null) {
                // An imported member may already hold the number this id would give.
                $next = $member->id;
                while (Member::withoutGlobalScope('branch_scope')->withTrashed()->where('member_no', sprintf('M%06d', $next))->exists()) {
                    $next++;
                }
                $member->forceFill(['member_no' => sprintf('M%06d', $next)])->save();
            }
            if ((int) $previousGroup !== (int) $member->group_id) {
                $this->recordGroup($member);
            }

            $this->saveNominee($member, $data);

            foreach (self::PHOTOS as $type) {
                if (($data[$type] ?? null) instanceof UploadedFile) {
                    $this->savePhoto($member, $type, $data[$type], $userId);
                }
            }

            return $member->refresh();
        });
    }

    /** A member with money or paperwork in progress stays; others are only ever soft-deleted. */
    public function delete(Member $member): void
    {
        $open = ['draft', 'submitted', 'awaiting_signed_copies', 'in_approval', 'approved', 'disbursed'];
        $loans = fn () => Loan::withoutGlobalScope('branch_scope');

        if ($loans()->where('member_id', $member->id)->whereIn('status', $open)->exists()) {
            throw new BusinessException('This member has an open loan and cannot be deleted.');
        }
        $groupLoans = $loans()->where('member_id', $member->id)->whereNotNull('group_loan_id')->pluck('group_loan_id');
        if ($loans()->whereIn('group_loan_id', $groupLoans)->whereIn('status', $open)->exists()) {
            throw new BusinessException('This member is part of a group loan that is still open and cannot be deleted.');
        }
        $member->delete();
    }

    public function join(Member $member, Group $group, string $on, int $userId): void
    {
        if ((int) $member->group_id === (int) $group->id && $member->status === 'ACTIVE') {
            throw new BusinessException('This member is already in the group.');
        }
        $this->assertNoOpenLoan($member);

        DB::transaction(function () use ($member, $group, $on) {
            app(LeadershipService::class)->endAll($member->id, Carbon::parse($on));
            $member->forceFill(['group_id' => $group->id, 'branch_id' => $group->branch_id, 'joined_group_on' => $on, 'status' => 'ACTIVE'])->save();
            $this->recordGroup($member);
        });
    }

    /** Membership history is kept; only the open row is closed. */
    public function exit(Member $member, string $on, string $reason): void
    {
        if ($member->status === 'EXITED') {
            throw new BusinessException('This member has already left.');
        }
        $this->assertNoOpenLoan($member);

        DB::transaction(function () use ($member, $on, $reason) {
            app(LeadershipService::class)->endAll($member->id, Carbon::parse($on));
            DB::table('group_memberships')->where('member_id', $member->id)->whereNull('left_on')
                ->update(['left_on' => $on, 'exit_reason' => $reason, 'updated_at' => now()]);
            $member->forceFill(['status' => 'EXITED'])->save();
        });
    }

    private function assertNoOpenLoan(Member $member): void
    {
        if (Loan::withoutGlobalScope('branch_scope')->where('member_id', $member->id)->whereNotNull('active_key')->exists()) {
            throw new BusinessException('This member has an open loan.');
        }
    }

    public function photoPath(Member $member, string $type): ?string
    {
        return DB::table('attachments')
            ->where(['attachable_type' => Member::class, 'attachable_id' => $member->id, 'type' => $type])
            ->latest('id')
            ->value('path');
    }

    private function recordGroup(Member $member): void
    {
        DB::table('group_memberships')->where('member_id', $member->id)->whereNull('left_on')
            ->update(['left_on' => now()->toDateString(), 'exit_reason' => 'Moved to another group', 'updated_at' => now()]);

        DB::table('group_memberships')->insert([
            'member_id' => $member->id,
            'group_id' => $member->group_id,
            'branch_id' => $member->branch_id,
            'joined_on' => $member->joined_group_on->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function saveNominee(Member $member, array $data): void
    {
        $map = ['nominee_name_ta' => 'name_ta', 'nominee_name_en' => 'name_en', 'relationship_id' => 'relationship_id', 'nominee_mobile' => 'mobile'];
        $values = [];
        foreach ($map as $input => $column) {
            if (array_key_exists($input, $data)) {
                $values[$column] = $data[$input];
            }
        }
        if ($values !== []) {
            $member->nominee()->updateOrCreate([], $values);
        }
    }

    private function savePhoto(Member $member, string $type, UploadedFile $file, int $userId): void
    {
        DB::table('attachments')->insert([
            'attachable_type' => Member::class,
            'attachable_id' => $member->id,
            'type' => $type,
            'disk' => 'private',
            'path' => Storage::disk('private')->putFile("members/{$member->id}", $file),
            'mime' => $file->getMimeType(),
            'size_bytes' => $file->getSize(),
            'sha256' => hash_file('sha256', $file->getRealPath()),
            'uploaded_by' => $userId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
