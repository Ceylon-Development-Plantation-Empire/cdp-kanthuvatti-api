<?php

namespace App\Http\Requests;

use App\Models\NotificationRule;
use Illuminate\Validation\Rule;

class SaveNotificationRuleRequest extends KitFormRequest
{
    public function rules(): array
    {
        $need = $this->isMethod('post') ? 'required' : 'sometimes';

        // A bare address can only be mailed.
        $type = $this->input('recipient_type') ?? NotificationRule::find($this->route('notification_rule'))?->recipient_type;

        return [
            'event_key' => [$need, Rule::in(NotificationRule::EVENTS)],
            'name' => [$need, 'string', 'max:150'],
            'recipient_type' => [$need, Rule::in(NotificationRule::RECIPIENTS)],
            'recipient_permission_id' => ['nullable', 'integer', 'exists:permissions,id'],
            'recipient_email' => ['nullable', 'required_if:recipient_type,email', 'email', 'max:150'],
            'channels' => [$need, 'array', 'min:1'],
            'channels.*' => ['distinct', Rule::in($type === 'email' ? ['mail'] : NotificationRule::CHANNELS)],
            'offset_working_days' => ['sometimes', 'integer', 'between:0,365'],
            'repeat_working_days' => ['nullable', 'integer', 'between:1,365'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
