<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\MessageBag;

/** The kit's 422 body, written once for the Kanthuvatti requests. */
abstract class KitFormRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public static function errorResponse(MessageBag $errors): JsonResponse
    {
        $fields = collect($errors->getMessages())->map(fn ($messages, $field) => ['field' => $field, 'messages' => $messages])->values();

        return response()->json([
            'message' => $fields->count() > 1
                ? 'There are multiple validation errors. Please review the form and correct the issues.'
                : 'There is an issue with the input for '.$fields->first()['field'].'.',
            'errors' => $fields,
        ], 422);
    }

    protected function failedValidation(Validator $validator)
    {
        throw new HttpResponseException(self::errorResponse($validator->errors()));
    }
}
