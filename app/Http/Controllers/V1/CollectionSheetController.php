<?php

namespace App\Http\Controllers\V1;

use App\Exceptions\RuleException;
use App\Http\Controllers\Controller;
use App\Http\Requests\OpenCollectionSheetRequest;
use App\Http\Requests\ReasonRequest;
use App\Http\Requests\SubmitCollectionSheetRequest;
use App\Http\Requests\UpdateCollectionSheetRequest;
use App\Models\Centre;
use App\Models\CollectionSheet;
use App\Services\CollectionSheetService;
use App\Traits\ActivityLogTrait;
use App\Support\Status;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

class CollectionSheetController extends Controller implements HasMiddleware
{
    use ActivityLogTrait;

    public static function middleware(): array
    {
        return [
            new Middleware('permission:Collection Index', only: ['index', 'show']),
            new Middleware('permission:Collection Create', only: ['store', 'open', 'update']),
            new Middleware('permission:Collection Submit', only: ['submit']),
            new Middleware('permission:Collection Verify', only: ['verify']),
            new Middleware('permission:Collection Send Back', only: ['sendBack']),
        ];
    }

    public function index(Request $request)
    {
        try {
            $query = CollectionSheet::query()->with(['centre:id,branch_id,code,name', 'collector:id,name']);
            foreach (['centre_id', 'status', 'collected_by', 'collection_date'] as $column) {
                if ($request->filled($column)) {
                    $query->where($column, $request->input($column));
                }
            }
            if ($request->filled('branch_id')) {
                $query->whereHas('centre', fn ($q) => $q->where('branch_id', $request->branch_id));
            }
            $sheets = $query->orderByDesc('collection_date')->orderByDesc('id')->paginate(min($request->integer('per_page', 15), 100));

            return response()->json(['status' => 'success', 'message' => 'Collection sheets retrieved successfully', 'data' => $sheets], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve collection sheets',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function open(OpenCollectionSheetRequest $request, string $id, CollectionSheetService $sheets)
    {
        try {
            $centre = Centre::find($id);
            if (! $centre) {
                return response()->json(['status' => 'error', 'message' => 'Centre not found'], 404);
            }
            $sheet = $sheets->open($centre, $request->validated('collection_date'), $request->user());
            $this->logActivity('CREATE', 'CollectionSheet', "Opened collection sheet: {$sheet->sheet_no}", $request->validated());

            return response()->json(['status' => 'success', 'message' => 'Collection sheet opened successfully', 'data' => $sheets->present($sheet)], 201);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to open the collection sheet',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function store(OpenCollectionSheetRequest $request, CollectionSheetService $sheets)
    {
        try {
            $centre = Centre::find($request->validated('centre_id'));
            if (! $centre) {
                return response()->json(['status' => 'error', 'message' => 'Centre not found'], 404);
            }
            $sheet = $sheets->open($centre, $request->validated('collection_date'), $request->user());
            $this->logActivity('CREATE', 'CollectionSheet', "Opened collection sheet: {$sheet->sheet_no}", $request->validated());

            return response()->json(['status' => 'success', 'message' => 'Collection sheet opened successfully', 'data' => $sheets->present($sheet)], 201);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to open the collection sheet',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function show(string $id, CollectionSheetService $sheets)
    {
        try {
            $sheet = CollectionSheet::find($id);
            if (! $sheet) {
                return response()->json(['status' => 'error', 'message' => 'Collection sheet not found'], 404);
            }

            return response()->json(['status' => 'success', 'message' => 'Collection sheet retrieved successfully', 'data' => $sheets->present($sheet)], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve the collection sheet',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function update(UpdateCollectionSheetRequest $request, string $id, CollectionSheetService $sheets)
    {
        try {
            $sheet = CollectionSheet::find($id);
            if (! $sheet) {
                return response()->json(['status' => 'error', 'message' => 'Collection sheet not found'], 404);
            }
            if ($sheet->status !== Status::DRAFT) {
                throw new RuleException('Only a draft sheet can be changed.');
            }
            $sheet->update($request->validated());
            $this->logActivity('UPDATE', 'CollectionSheet', "Updated collection sheet: {$sheet->sheet_no}", $request->validated());

            return response()->json(['status' => 'success', 'message' => 'Collection sheet updated successfully', 'data' => $sheets->present($sheet)], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to update the collection sheet',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function submit(SubmitCollectionSheetRequest $request, string $id, CollectionSheetService $sheets)
    {
        try {
            $sheet = CollectionSheet::find($id);
            if (! $sheet) {
                return response()->json(['status' => 'error', 'message' => 'Collection sheet not found'], 404);
            }
            $sheet = $sheets->submit($sheet, $request->validated(), $request->user());
            $this->logActivity('SUBMITTED', 'CollectionSheet', "Collection sheet submitted: {$sheet->sheet_no}", $request->all());

            return response()->json(['status' => 'success', 'message' => 'Collection sheet submitted successfully', 'data' => $sheets->present($sheet)], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to submit the collection sheet',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function verify(Request $request, string $id, CollectionSheetService $sheets)
    {
        try {
            $sheet = CollectionSheet::find($id);
            if (! $sheet) {
                return response()->json(['status' => 'error', 'message' => 'Collection sheet not found'], 404);
            }
            $sheet = $sheets->verify($sheet, $request->user());
            $this->logActivity('VERIFIED', 'CollectionSheet', "Collection sheet verified: {$sheet->sheet_no}", $request->all());

            return response()->json(['status' => 'success', 'message' => 'Collection sheet verified successfully', 'data' => $sheets->present($sheet)], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to verify the collection sheet',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function sendBack(ReasonRequest $request, string $id, CollectionSheetService $sheets)
    {
        try {
            $sheet = CollectionSheet::find($id);
            if (! $sheet) {
                return response()->json(['status' => 'error', 'message' => 'Collection sheet not found'], 404);
            }
            $sheet = $sheets->sendBack($sheet, $request->validated('reason'), $request->user());
            $this->logActivity('SENT_BACK', 'CollectionSheet', "Collection sheet sent back: {$sheet->sheet_no}", $request->all());

            return response()->json(['status' => 'success', 'message' => 'Collection sheet sent back successfully', 'data' => $sheets->present($sheet)], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to send back the collection sheet',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }
}
