<?php

namespace App\Exceptions;

use App\Http\Requests\KitFormRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\MessageBag;
use RuntimeException;

/** A business rule said no. 422 on a field or the whole record; 403 for separation of duties. */
class RuleException extends RuntimeException
{
    /** @param array<string, scalar> $replace values for `:name` places in the message, put in after it is translated */
    public function __construct(string $message, public readonly ?string $field = null, public readonly int $status = 422, public readonly array $replace = [])
    {
        parent::__construct($message);
    }

    /** The message in the language of the request. A message with a list in it is translated whole, then filled. */
    public function text(): string
    {
        return __($this->getMessage(), $this->replace);
    }

    public function respond(): JsonResponse
    {
        return $this->field !== null && $this->status === 422
            ? KitFormRequest::errorResponse(new MessageBag([$this->field => [$this->text()]]))
            : response()->json(['status' => 'error', 'message' => $this->text()], $this->status);
    }
}
