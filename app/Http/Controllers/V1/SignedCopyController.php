<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Models\SignedCopyUpload;
use App\Services\SignedCopy\SignedCopyService;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Storage;

class SignedCopyController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            new Middleware('permission:signed_copies.upload', only: ['store']),
            new Middleware('permission:signed_copies.download', only: ['download']),
            new Middleware('permission:signed_copies.verify', only: ['verify']),
            new Middleware('permission:signed_copies.reject', only: ['reject']),
        ];
    }

    protected SignedCopyService $signedCopyService;

    public function __construct(SignedCopyService $signedCopyService)
    {
        $this->signedCopyService = $signedCopyService;
    }

    public function store(Request $request)
    {
        try {
            $data = $request->validate([
                'generated_document_id' => 'required|exists:generated_documents,id',
                'file' => 'required|file|mimes:pdf,jpg,jpeg,png|max:10240',
                'pages' => 'nullable|integer|min:1',
            ]);

            $this->ensureBranch((int) $data['generated_document_id']);
            $result = $this->signedCopyService->upload($request, $data);

            return response()->json([
                'status' => 'success',
                'message' => 'Signed copy uploaded successfully',
                'data' => $result,
            ], 201);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            throw $e;
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to upload signed copy',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function download(string $id)
    {
        try {
            $upload = SignedCopyUpload::find($id);

            if (! $upload) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Signed copy upload not found',
                ], 404);
            }

            $this->ensureBranch((int) $upload->generated_document_id);

            if (! $upload->file_path || ! Storage::disk('private')->exists($upload->file_path)) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Signed copy file not found',
                ], 404);
            }

            return Storage::disk('private')->download($upload->file_path);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            throw $e;
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve signed copy download',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function verify(string $id)
    {
        try {
            $this->ensureBranch((int) \App\Models\SignedCopyUpload::findOrFail($id)->generated_document_id);
            $result = $this->signedCopyService->verify((int) $id, auth('api')->id());

            return response()->json([
                'status' => 'success',
                'message' => 'Signed copy verified successfully',
                'data' => $result,
            ], 200);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            throw $e;
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => $th->getMessage(),
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function reject(string $id)
    {
        try {
            $this->ensureBranch((int) \App\Models\SignedCopyUpload::findOrFail($id)->generated_document_id);
            $result = $this->signedCopyService->reject((int) $id, auth('api')->id(), request()->string('remarks')->limit(500)->value() ?: null);

            return response()->json([
                'status' => 'success',
                'message' => 'Signed copy rejected successfully',
                'data' => $result,
            ], 200);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            throw $e;
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => $th->getMessage(),
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    private function ensureBranch(int $documentId): void
    {
        app(\App\Services\Access\BranchScope::class)->ensure(\App\Models\GeneratedDocument::findOrFail($documentId)->branchId());
    }
}
