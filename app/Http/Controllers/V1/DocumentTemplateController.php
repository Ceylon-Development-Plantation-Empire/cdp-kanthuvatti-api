<?php

namespace App\Http\Controllers\V1;

use App\Exceptions\RuleException;
use App\Http\Controllers\Controller;
use App\Http\Requests\CreateDocumentTemplateRequest;
use App\Http\Requests\PreviewDocumentTemplateRequest;
use App\Http\Requests\PublishDocumentTemplateRequest;
use App\Http\Requests\RenameDocumentTemplateRequest;
use App\Http\Requests\UpdateDocumentTemplateRequest;
use App\Http\Requests\UploadTemplateAssetRequest;
use App\Models\CollectionSheet;
use App\Models\DocumentTemplate;
use App\Models\Loan;
use App\Models\Member;
use App\Services\Documents\Catalog;
use App\Services\Documents\DocumentPrinter;
use App\Services\Documents\LayoutSchema;
use App\Services\Documents\TemplateService;
use App\Traits\ActivityLogTrait;
use App\Traits\FileUploadTrait;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Storage;

class DocumentTemplateController extends Controller implements HasMiddleware
{
    use ActivityLogTrait, FileUploadTrait;

    public static function middleware(): array
    {
        return [
            new Middleware('permission:Document Template Index', only: ['index', 'show', 'catalog', 'versions', 'asset', 'forms']),
            new Middleware('permission:Document Print', only: ['printable']),
            new Middleware('permission:Document Template Create', only: ['store', 'draft']),
            new Middleware('permission:Document Template Update', only: ['update', 'uploadAsset', 'rename']),
            new Middleware('permission:Document Template Delete', only: ['destroy', 'destroyForm']),
            new Middleware('permission:Document Template Publish', only: ['publish', 'archive']),
            new Middleware('permission:Document Template Preview', only: ['preview']),
        ];
    }

    public function index(Request $request)
    {
        try {
            $query = DocumentTemplate::query()->with(['creator:id,name', 'publisher:id,name']);
            foreach (['code', 'status', 'kind'] as $column) {
                if ($request->filled($column)) {
                    $query->where($column, $request->input($column));
                }
            }
            $templates = $query->orderBy('code')->orderByDesc('version')->paginate(min($request->integer('per_page', 15), 100));
            $templates->getCollection()->each->makeHidden('layout');

            return response()->json(['status' => 'success', 'message' => 'Templates retrieved successfully', 'data' => $templates], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve templates',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function catalog()
    {
        try {
            return response()->json(['status' => 'success', 'message' => 'Catalog retrieved successfully', 'data' => Catalog::all()], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve the catalog',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function store(CreateDocumentTemplateRequest $request, TemplateService $templates)
    {
        try {
            // The layout is taken whole: validated() would drop the keys it has no rule for, before they can be refused.
            $template = $templates->create(['layout' => $request->input('layout')] + $request->validated(), $request->user());
            $this->logActivity('CREATE', 'Document template', "Created template: {$template->code} v{$template->version}");

            return response()->json(['status' => 'success', 'message' => 'Template created successfully', 'data' => $template->refresh()], 201);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to create the template',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function show(string $id)
    {
        try {
            $template = DocumentTemplate::find($id);
            if (! $template) {
                return response()->json(['status' => 'error', 'message' => 'Template not found'], 404);
            }

            return response()->json(['status' => 'success', 'message' => 'Template retrieved successfully', 'data' => $template->load(['creator:id,name', 'publisher:id,name'])], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve the template',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function update(UpdateDocumentTemplateRequest $request, string $id, TemplateService $templates)
    {
        try {
            $template = DocumentTemplate::find($id);
            if (! $template) {
                return response()->json(['status' => 'error', 'message' => 'Template not found'], 404);
            }
            $data = $request->validated();
            if ($request->has('layout')) {
                $data['layout'] = $request->input('layout');
            }
            $template = $templates->update($template, $data);
            $this->logActivity('UPDATE', 'Document template', "Updated template: {$template->code} v{$template->version}");

            return response()->json(['status' => 'success', 'message' => 'Template updated successfully', 'data' => $template], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to update the template',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function destroy(string $id, TemplateService $templates)
    {
        try {
            $template = DocumentTemplate::find($id);
            if (! $template) {
                return response()->json(['status' => 'error', 'message' => 'Template not found'], 404);
            }
            $templates->delete($template);
            $this->logActivity('DELETE', 'Document template', "Deleted draft: {$template->code} v{$template->version}");

            return response()->json(['status' => 'success', 'message' => 'Draft deleted successfully'], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to delete the template',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function versions(string $id)
    {
        try {
            $template = DocumentTemplate::find($id);
            if (! $template) {
                return response()->json(['status' => 'error', 'message' => 'Template not found'], 404);
            }

            return response()->json(['status' => 'success', 'message' => 'Versions retrieved successfully', 'data' => DocumentTemplate::where('code', $template->code)->with(['creator:id,name', 'publisher:id,name'])->orderByDesc('version')->get()->makeHidden('layout')], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve the versions',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function draft(Request $request, string $id, TemplateService $templates)
    {
        try {
            $template = DocumentTemplate::find($id);
            if (! $template) {
                return response()->json(['status' => 'error', 'message' => 'Template not found'], 404);
            }
            $template = $templates->draft($template, $request->user());
            $this->logActivity('CREATE', 'Document template', "New draft: {$template->code} v{$template->version}");

            return response()->json(['status' => 'success', 'message' => 'Draft created successfully', 'data' => $template->refresh()], 201);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to create the draft',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function publish(PublishDocumentTemplateRequest $request, string $id, TemplateService $templates)
    {
        try {
            // Layer 2 (spec 5F): the route permission is not enough for this action.
            if (! auth('api')->user()->hasRole('Super Admin')) {
                return response()->json(['status' => 'error', 'message' => 'Only Super Admin can publish document templates'], 403);
            }

            $template = DocumentTemplate::find($id);
            if (! $template) {
                return response()->json(['status' => 'error', 'message' => 'Template not found'], 404);
            }
            $template = $templates->publish($template, $request->validated('change_note'), $request->user());
            $this->logActivity('PUBLISHED', 'Document template', "Published template: {$template->code} v{$template->version}");

            return response()->json(['status' => 'success', 'message' => 'Template published successfully', 'data' => $template->refresh()], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to publish the template',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function preview(PreviewDocumentTemplateRequest $request, string $id, DocumentPrinter $printer)
    {
        try {
            $template = DocumentTemplate::find($id);
            if (! $template) {
                return response()->json(['status' => 'error', 'message' => 'Template not found'], 404);
            }
            $owner = match (true) {
                $request->filled('loan_id') => Loan::find($request->validated('loan_id')),
                $request->filled('member_id') => Member::find($request->validated('member_id')),
                $request->filled('collection_sheet_id') => CollectionSheet::find($request->validated('collection_sheet_id')),
                default => null,
            };
            // A preview of a real record shows its details, so it needs the right to print them.
            if ($owner && ! $request->user()->can('Document Print')) {
                throw new RuleException('Previewing a real record needs the Document Print permission.', null, 403);
            }
            $pdf = $printer->preview($template, $owner, $request->validated('locale') ?? 'ta');

            return response($pdf->bytes, 200, [
                'Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="preview.pdf"', 'X-Pages' => $pdf->pages,
            ]);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to preview the template',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    /** One row for each form, for the Material Configuration list. */
    public function forms(TemplateService $templates)
    {
        try {
            return response()->json(['status' => 'success', 'message' => 'Forms retrieved successfully', 'data' => $templates->forms()], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve the forms',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    /** The published forms a user may print for a kind of record: what the Print menus offer. */
    public function printable(Request $request)
    {
        try {
            $kind = $request->validate(['kind' => ['required', 'in:'.implode(',', Catalog::KINDS)]])['kind'];
            $forms = DocumentTemplate::where('status', 'published')->where('kind', $kind)->orderBy('name')->get(['code', 'name', 'requires_signed_copy']);

            return response()->json(['status' => 'success', 'message' => 'Forms retrieved successfully', 'data' => $forms], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve the forms',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function rename(RenameDocumentTemplateRequest $request, string $id, TemplateService $templates)
    {
        try {
            $template = DocumentTemplate::find($id);
            if (! $template) {
                return response()->json(['status' => 'error', 'message' => 'Template not found'], 404);
            }
            $templates->rename($template, $request->validated('name'));
            $this->logActivity('UPDATE', 'Document template', "Renamed form {$template->code} to {$request->validated('name')}");

            return response()->json(['status' => 'success', 'message' => 'Form renamed successfully', 'data' => $template->refresh()], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to rename the form',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function archive(string $id, TemplateService $templates)
    {
        try {
            // Layer 2 (spec 5F): like publishing, taking a form out of use is for Super Admin.
            if (! auth('api')->user()->hasRole('Super Admin')) {
                return response()->json(['status' => 'error', 'message' => 'Only Super Admin can archive document templates'], 403);
            }
            $template = DocumentTemplate::find($id);
            if (! $template) {
                return response()->json(['status' => 'error', 'message' => 'Template not found'], 404);
            }
            $templates->archive($template);
            $this->logActivity('ARCHIVED', 'Document template', "Archived form {$template->code}");

            return response()->json(['status' => 'success', 'message' => 'Form archived successfully', 'data' => $template->refresh()], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to archive the form',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    /** Deletes a form, all its versions, when nothing was ever printed from it. */
    public function destroyForm(string $code, TemplateService $templates)
    {
        try {
            // Layer 2 (spec 5F): deleting a whole form is for Super Admin.
            if (! auth('api')->user()->hasRole('Super Admin')) {
                return response()->json(['status' => 'error', 'message' => 'Only Super Admin can delete document templates'], 403);
            }
            $templates->deleteForm($code);
            $this->logActivity('DELETE', 'Document template', "Deleted form {$code}");

            return response()->json(['status' => 'success', 'message' => 'Form deleted successfully'], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to delete the form',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function uploadAsset(UploadTemplateAssetRequest $request)
    {
        try {
            $path = $this->handleFileUpload($request, 'file', null, 'template-assets');
            $this->logActivity('UPLOAD', 'Document template', 'Uploaded a template image', ['path' => $path]);

            return response()->json(['status' => 'success', 'message' => 'Image uploaded successfully', 'data' => ['asset' => basename($path)]], 201);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to upload the image',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function asset(string $id)
    {
        try {
            $path = "uploads/template-assets/{$id}";
            if (! preg_match(LayoutSchema::ASSET, $id) || ! Storage::disk('private')->exists($path)) {
                return response()->json(['status' => 'error', 'message' => 'Image not found'], 404);
            }
            $this->logActivity('DOWNLOAD', 'Document template', "Downloaded the template image {$id}");

            return Storage::disk('private')->response($path);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to read the image',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }
}
