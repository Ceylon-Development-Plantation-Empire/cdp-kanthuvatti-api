<?php

namespace App\Traits;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Pagination\LengthAwarePaginator;

trait ApiResponse
{
    protected function success(mixed $data = null, string $message = 'OK', int $status = 200, ?array $meta = null): JsonResponse
    {
        $body = ['status' => 'success', 'message' => $message];

        if ($data !== null) {
            $body['data'] = $data instanceof JsonResource ? $data->resolve() : $data;
        }
        if ($meta !== null) {
            $body['meta'] = $meta;
        }

        return response()->json($body, $status);
    }

    protected function created(mixed $data, string $message): JsonResponse
    {
        return $this->success($data, $message, 201);
    }

    /** @param class-string<JsonResource> $resource */
    protected function paginated(LengthAwarePaginator $page, string $resource, string $message): JsonResponse
    {
        return $this->success(
            $resource::collection($page->getCollection())->resolve(),
            $message,
            200,
            [
                'page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
        );
    }

    protected function error(string $message, int $status, ?array $errors = null): JsonResponse
    {
        $body = ['status' => 'error', 'message' => $message];
        if ($errors !== null) {
            $body['errors'] = $errors;
        }

        return response()->json($body, $status);
    }
}
