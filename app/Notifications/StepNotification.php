<?php

namespace App\Notifications;

use App\Models\Loan;
use App\Models\LoanExtension;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Notification;

/** In-app notice that a member or loan moved in the approval cycle. */
class StepNotification extends Notification
{
    public function __construct(private readonly Model $record, private readonly string $title, private readonly string $actor) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        // An extension notice opens its loan.
        $record = $this->record instanceof LoanExtension ? $this->record->loan : $this->record;
        $loan = $record instanceof Loan;
        $what = $loan ? $record->loan_no : "{$record->member_no} {$record->name_ta}";

        return [
            'type' => $loan ? 'LOAN_STEP' : 'MEMBER_STEP',
            'title' => $this->title,
            'message' => "{$this->title}: {$what} (by {$this->actor}).",
            $loan ? 'loan_id' : 'member_id' => $record->getKey(),
            'status' => $this->record->status,
        ];
    }
}
