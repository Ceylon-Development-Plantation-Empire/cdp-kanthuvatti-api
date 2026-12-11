<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Models\Centre;
use App\Services\Access\BranchScope;
use App\Services\Document\DocumentService;
use App\Traits\ActivityLogTrait;
use App\Traits\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class CentreController extends Controller implements HasMiddleware
{
    use ActivityLogTrait, ApiResponse;

    public function __construct(private BranchScope $scope) {}

    public static function middleware(): array
    {
        return [
            new Middleware('permission:centres.view', only: ['index', 'show']),
            new Middleware('permission:centres.create', only: ['store']),
            new Middleware('permission:centres.edit', only: ['update']),
            new Middleware('permission:centres.delete', only: ['destroy']),
            new Middleware('permission:documents.print', only: ['collectionSheet']),
        ];
    }

    public function index(Request $request)
    {
        $search = $request->string('search')->trim()->value();

        return $this->success(Centre::with('branch:id,name')->withCount('groups')
            ->whereIn('branch_id', $this->scope->ids())
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', "%{$search}%")->orWhere('code', 'like', "%{$search}%")))
            ->orderBy('code')
            ->paginate(min($request->integer('per_page', 15), 100)), 'Centres retrieved');
    }

    public function show(string $id)
    {
        return $this->success($this->find($id), 'Centre retrieved');
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $this->scope->ensure((int) $data['branch_id']);
        $centre = Centre::create($data);
        $this->recordOfficer($centre, $request->user()->id);
        $this->logActivity('CREATE', 'Centre', "Created centre: {$centre->code}");

        return $this->created($centre, 'Centre created');
    }

    public function update(Request $request, string $id)
    {
        $centre = $this->find($id);
        $data = $this->validated($request, $centre);
        $this->scope->ensure((int) $data['branch_id']);
        abort_if((int) $data['branch_id'] !== (int) $centre->branch_id && $centre->groups()->exists(), 409, 'A centre with groups cannot move to another branch.');
        $centre->update($data);
        if ($centre->wasChanged('field_officer_user_id')) {
            $this->recordOfficer($centre, $request->user()->id);
        }
        $this->logActivity('UPDATE', 'Centre', "Updated centre: {$centre->code}");

        return $this->success($centre, 'Centre updated');
    }

    public function destroy(string $id)
    {
        $centre = $this->find($id);
        abort_if($centre->groups()->exists(), 409, 'This centre still has groups.');
        $centre->delete();
        $this->logActivity('DELETE', 'Centre', "Deleted centre: {$centre->code}");

        return $this->success(message: 'Centre deleted');
    }

    /** Prints the weekly sheet the officer takes to the centre. */
    public function collectionSheet(Request $request, string $id, DocumentService $documents)
    {
        $centre = $this->find($id);
        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d'], 'locale' => ['nullable', 'in:en,ta']]);
        $document = $documents->collectionSheet($centre, Carbon::parse($data['date']), $data['locale'] ?? app()->getLocale(), $request->user()->id);
        $this->logActivity('GENERATE', 'Document', "Printed collection sheet {$document->document_no} for centre {$centre->code}");

        return $this->created($document->only(['id', 'document_no', 'pages']), 'Collection sheet ready');
    }

    private function recordOfficer(Centre $centre, int $by): void
    {
        DB::table('centre_officer_assignments')->where('centre_id', $centre->id)->whereNull('assigned_to')
            ->update(['assigned_to' => today()->toDateString(), 'updated_at' => now()]);
        if ($centre->field_officer_user_id) {
            DB::table('centre_officer_assignments')->insert([
                'centre_id' => $centre->id, 'user_id' => $centre->field_officer_user_id, 'assigned_from' => today()->toDateString(),
                'assigned_by' => $by, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function validated(Request $request, ?Centre $centre = null): array
    {
        return $request->validate(self::rules($centre));
    }

    /** Shared with the importer, so a row is held to the same rules as the screen. */
    public static function rules(?Centre $centre = null): array
    {
        return [
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'code' => ['required', 'string', 'max:30', Rule::unique('centres', 'code')->ignore($centre?->id)],
            'name' => ['required', 'string', 'max:120'],
            'village' => ['nullable', 'string', 'max:120'],
            'formed_on' => ['required', 'date', 'before_or_equal:today'],
            'field_officer_user_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('is_active', true)],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    private function find(string $id): Centre
    {
        $centre = Centre::findOrFail($id);
        $this->scope->ensure((int) $centre->branch_id);

        return $centre;
    }
}
