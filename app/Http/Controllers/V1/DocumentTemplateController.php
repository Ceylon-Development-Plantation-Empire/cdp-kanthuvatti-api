<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Models\DocumentTemplate;
use App\Services\Documents\LayoutRenderer;
use App\Services\Documents\MpdfRenderer;
use App\Services\Documents\PdfResult;
use App\Traits\ActivityLogTrait;
use App\Traits\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** Templates are edited as a draft, previewed, then published. A published version never changes. */
class DocumentTemplateController extends Controller implements HasMiddleware
{
    use ActivityLogTrait, ApiResponse;

    public static function middleware(): array
    {
        return [
            new Middleware('permission:documents.view', only: ['index']),
            new Middleware('permission:documents.templates.manage', except: ['index']),
        ];
    }

    public function index()
    {
        return $this->success(DocumentTemplate::orderBy('code')->orderByDesc('version')->get()->makeHidden('layout'), 'Templates retrieved');
    }

    /** What a designer screen needs to build a layout. */
    public function schema()
    {
        return $this->success([
            'schema' => 1, 'blocks' => LayoutRenderer::BLOCKS, 'sources' => LayoutRenderer::SOURCES, 'table_columns' => LayoutRenderer::ROWS,
            'latin_fonts' => LayoutRenderer::FONTS, 'tamil_font' => 'notosanstamil', 'rules' => self::layoutRules(),
        ], 'Layout schema');
    }

    public function show(string $id)
    {
        return $this->success(DocumentTemplate::findOrFail($id), 'Template retrieved');
    }

    /** Text and paper settings. Changing what a page shows publishes a new version. */
    public function update(Request $request, string $id)
    {
        $template = DocumentTemplate::where('status', 'published')->findOrFail($id);
        $data = $request->validate([
            'title_en' => ['nullable', 'string', 'max:150'],
            'title_ta' => ['nullable', 'string', 'max:150'],
            'note_en' => ['nullable', 'string', 'max:2000'],
            'note_ta' => ['nullable', 'string', 'max:2000'],
            'paper' => ['required', 'in:A4,A5'],
            'orientation' => ['required', 'in:P,L'],
            'requires_signed_copy' => ['required', 'boolean'],
            'is_active' => ['required', 'boolean'],
        ]);
        $template = DB::transaction(function () use ($template, $data) {
            $changed = collect(['title_en', 'title_ta', 'note_en', 'note_ta', 'paper', 'orientation'])
                ->contains(fn (string $key) => array_key_exists($key, $data) && (string) $data[$key] !== (string) $template->{$key});
            if (! $changed) {
                $template->forceFill($data)->save();

                return $template;
            }
            $next = $this->copy($template);
            $next->forceFill($data);
            $layout = $next->layout;
            $layout['page'] = ['size' => $data['paper'], 'orientation' => $data['orientation']] + $layout['page'];
            $next->layout = $layout;

            return $this->makeLive($next);
        });
        $this->logActivity('UPDATE', 'DocumentTemplate', "Updated print template: {$template->code} v{$template->version}");

        return $this->success($template, 'Template updated');
    }

    public function draft(string $code)
    {
        $draft = DB::transaction(function () use ($code) {
            $published = DocumentTemplate::where(['code' => $code, 'status' => 'published'])->orderByDesc('version')->lockForUpdate()->firstOrFail();

            return DocumentTemplate::where(['code' => $code, 'status' => 'draft'])->first() ?? tap($this->copy($published))->save();
        });
        $this->logActivity('DRAFT', 'DocumentTemplate', "Opened draft of {$code} v{$draft->version}");

        return $this->success($draft, 'Draft ready');
    }

    public function saveDraft(Request $request, string $id)
    {
        $draft = $this->findDraft($id);
        $layout = $this->layout($request);
        $draft->forceFill(['layout' => $layout, 'paper' => $layout['page']['size'], 'orientation' => $layout['page']['orientation']])->save();
        $this->logActivity('UPDATE', 'DocumentTemplate', "Saved draft of {$draft->code} v{$draft->version}");

        return $this->success($draft, 'Draft saved');
    }

    public function logo(Request $request, string $id)
    {
        $draft = $this->findDraft($id);
        $request->validate(['logo' => ['required', 'image', 'mimes:png,jpg,jpeg', 'max:1024']]);
        $layout = $draft->layout;
        $layout['logo']['path'] = $request->file('logo')->store('template-logos', 'private');
        $draft->forceFill(['layout' => $layout])->save();
        $this->logActivity('UPDATE', 'DocumentTemplate', "Uploaded a logo for {$draft->code} v{$draft->version}");

        return $this->success($draft, 'Logo saved');
    }

    /** The real PDF of a layout that need not be saved yet. */
    public function preview(Request $request, LayoutRenderer $renderer)
    {
        $locale = $request->validate(['locale' => ['nullable', 'in:en,ta']])['locale'] ?? 'en';

        return $this->pdf($renderer->pdf($this->layout($request), LayoutRenderer::sample($locale), $locale, 'PREVIEW', now('Asia/Kolkata')->format('d-m-Y H:i')));
    }

    public function publish(string $id)
    {
        $draft = DB::transaction(fn () => $this->makeLive($this->findDraft($id)));
        $this->logActivity('PUBLISH', 'DocumentTemplate', "Published {$draft->code} v{$draft->version}");

        return $this->success($draft, 'Template published');
    }

    /** Page edges, margins and a ruler, to line up a printer. */
    public function testPrint(string $id, MpdfRenderer $renderer)
    {
        $template = DocumentTemplate::findOrFail($id);

        return $this->pdf($renderer->alignmentPage($template->layout['page']));
    }

    private function pdf(PdfResult $pdf)
    {
        return response($pdf->bytes, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="preview.pdf"']);
    }

    private function findDraft(string $id): DocumentTemplate
    {
        $template = DocumentTemplate::findOrFail($id);
        abort_unless($template->status === 'draft', 409, 'A published version cannot be changed. Make a draft.');

        return $template;
    }

    private function copy(DocumentTemplate $from): DocumentTemplate
    {
        $copy = $from->replicate();
        $copy->forceFill([
            'version' => (int) DocumentTemplate::where('code', $from->code)->max('version') + 1,
            'status' => 'draft', 'effective_from' => today()->toDateString(),
        ]);

        return $copy;
    }

    private function makeLive(DocumentTemplate $template): DocumentTemplate
    {
        DocumentTemplate::where('code', $template->code)->where('status', 'published')->update(['is_active' => false]);
        $template->forceFill(['status' => 'published', 'is_active' => true, 'effective_from' => today()->toDateString()])->save();

        return $template;
    }

    /** Only the keys named here survive validation, so nothing else is ever stored or rendered. */
    private function layout(Request $request): array
    {
        return Validator::validate($request->only('layout'), self::layoutRules())['layout'];
    }

    private static function layoutRules(): array
    {
        $text = fn (string $key, int $max = 200) => [
            $key => ['nullable', 'array'], "{$key}.en" => ['nullable', 'string', "max:{$max}"], "{$key}.ta" => ['nullable', 'string', "max:{$max}"],
        ];
        $number = fn (float $min, float $max) => ['required', 'numeric', "between:{$min},{$max}"];
        $source = ['nullable', Rule::in(LayoutRenderer::SOURCES)];
        $block = 'layout.blocks.*';

        return [
            'layout.schema' => ['required', 'in:1'],
            'layout.page.size' => ['required', 'in:A4,A5'],
            'layout.page.orientation' => ['required', 'in:P,L'],
            'layout.page.margins.top' => $number(15, 60), 'layout.page.margins.right' => $number(5, 40),
            'layout.page.margins.bottom' => $number(12, 60), 'layout.page.margins.left' => $number(5, 40),
            'layout.style.base_font_size' => $number(6, 16), 'layout.style.heading_font_size' => $number(8, 24),
            'layout.style.table_font_size' => $number(5, 14), 'layout.style.line_height' => $number(1, 2),
            'layout.style.latin_font' => ['required', Rule::in(LayoutRenderer::FONTS)],
            'layout.style.section_padding' => $number(0, 6), 'layout.style.border_width' => $number(0, 1),
            'layout.style.border_style' => ['required', 'in:solid,dashed,dotted,none'],
            'layout.style.label_width' => $number(10, 60), 'layout.style.photo_width' => $number(15, 60), 'layout.style.photo_height' => $number(15, 70),
            'layout.logo.path' => ['nullable', 'regex:'.LayoutRenderer::LOGO_PATH],
            'layout.logo.width' => $number(10, 120), 'layout.logo.align' => ['required', 'in:left,center,right'],
            'layout.logo.reserved_height' => $number(0, 60),
            'layout.blocks' => ['required', 'array', 'min:1', 'max:40'],
            "{$block}.type" => ['required', Rule::in(LayoutRenderer::BLOCKS)],
            "{$block}.logo" => ['sometimes', 'boolean'],
            "{$block}.stacked" => ['sometimes', 'boolean'],
            "{$block}.columns" => ['sometimes', 'integer', 'between:1,4'],
            "{$block}.photos" => ['sometimes', 'array', 'max:2'], "{$block}.photos.*" => ['in:member,nominee'],
            "{$block}.boxes" => ['sometimes', 'array', 'max:2'], "{$block}.boxes.*" => ['in:member,nominee'],
            "{$block}.fields" => ['sometimes', 'array', 'max:60'],
            "{$block}.fields.*.source" => $source,
            "{$block}.fields.*.width" => ['sometimes', 'integer', 'between:1,4'],
            "{$block}.fields.*.visible" => ['sometimes', 'boolean'],
            "{$block}.fields.*.hide_if_empty" => ['sometimes', 'boolean'],
            "{$block}.source" => ['sometimes', Rule::in(array_keys(LayoutRenderer::ROWS))],
            "{$block}.split" => ['sometimes', 'integer', 'between:1,3'],
            "{$block}.rows_per_column" => ['sometimes', 'integer', 'between:5,80'],
            "{$block}.max_rows_per_column" => ['sometimes', 'integer', 'between:5,80'],
            "{$block}.fit_one_page" => ['sometimes', 'boolean'],
            "{$block}.headers" => ['sometimes', 'array', 'max:10'],
            "{$block}.headers.*.key" => ['required', Rule::in(array_merge(...array_values(LayoutRenderer::ROWS)))],
            "{$block}.headers.*.width" => ['sometimes', 'numeric', 'between:5,120'],
            "{$block}.headers.*.align" => ['sometimes', 'in:left,center,right'],
            "{$block}.height" => ['sometimes', 'numeric', 'between:5,80'],
            "{$block}.signers" => ['sometimes', 'array', 'max:6'],
            "{$block}.signers.*.source" => $source,
            "{$block}.signers.*.inline" => ['sometimes', 'boolean'],
            "{$block}.lead" => ['sometimes', 'array', 'max:4'],
            "{$block}.lead.*.source" => $source,
            ...$text("{$block}.title"), ...$text("{$block}.subtitle"), ...$text("{$block}.text", 5000),
            ...$text("{$block}.fields.*.label"), ...$text("{$block}.headers.*.label"),
            ...$text("{$block}.signers.*.label"), ...$text("{$block}.lead.*.label"),
        ];
    }
}
