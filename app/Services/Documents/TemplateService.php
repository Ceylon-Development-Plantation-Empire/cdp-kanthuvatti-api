<?php

namespace App\Services\Documents;

use App\Exceptions\RuleException;
use App\Models\DocumentTemplate;
use App\Models\GeneratedDocument;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Numbered versions of each template. Only a draft ever changes, so old forms are never lost. */
class TemplateService
{
    /**
     * A new form: from the layout given, from a copy of another form's current version, or blank.
     * The new form starts as a draft of version 1.
     *
     * @param  array{code: string, name: string, kind?: string, layout?: array, copy_from?: int|string|null, page_size?: string, orientation?: string, requires_signed_copy?: bool, change_note?: string|null}  $data
     */
    public function create(array $data, User $user): DocumentTemplate
    {
        if (DocumentTemplate::where('code', $data['code'])->exists()) {
            throw new RuleException('This code is taken: make a new draft from one of its versions.', 'code');
        }
        $source = ! empty($data['copy_from']) ? DocumentTemplate::find($data['copy_from']) : null;
        if (! empty($data['copy_from']) && ! $source) {
            throw new RuleException('The form to copy was not found.', 'copy_from');
        }
        $layout = $data['layout'] ?? $source?->layout ?? $this->blank($data['page_size'] ?? 'A4', $data['orientation'] ?? 'P', $data['name']);
        $kind = $data['kind'] ?? $source?->kind ?? LayoutSchema::owner($layout);
        $this->requireFit($kind, $layout);
        LayoutSchema::validate($layout);

        return DocumentTemplate::create([
            'code' => $data['code'], 'name' => $data['name'], 'kind' => $kind, 'layout' => $layout,
            'requires_signed_copy' => $data['requires_signed_copy'] ?? $source?->requires_signed_copy ?? false,
            'change_note' => $data['change_note'] ?? null, 'version' => 1, 'created_by' => $user->id,
        ]);
    }

    /** A page with a title to start from. */
    public function blank(string $size, string $orientation, string $title): array
    {
        $landscape = $orientation === 'L';
        $width = ['A4' => 210, 'A5' => 148, 'A6' => 105, 'Legal' => 216, 'Letter' => 216][$size];
        $height = ['A4' => 297, 'A5' => 210, 'A6' => 148, 'Legal' => 356, 'Letter' => 279][$size];
        $across = $landscape ? $height : $width;

        return [
            'version' => 2, 'locale' => 'ta',
            'page' => ['size' => $size, 'orientation' => $orientation, 'margins' => ['top' => 10, 'right' => 10, 'bottom' => 10, 'left' => 10]],
            'style' => ['base_size' => 10, 'line_height' => 1.3, 'border_width' => 0.2, 'border_color' => 'black'],
            'elements' => [[
                'id' => 'title', 'type' => 'text', 'x' => 10, 'y' => 10, 'w' => $across - 20, 'h' => 10, 'size' => 16, 'bold' => true, 'align' => 'center',
                'text' => ['ta' => $title, 'en' => $title],
            ]],
        ];
    }

    /** A form is printed for a member, a loan or a collection sheet, and may only read what that record has. */
    public function requireFit(string $kind, array $layout): void
    {
        $needs = LayoutSchema::owner($layout);
        $fits = match ($kind) {
            'member' => $needs === 'member',
            'loan' => in_array($needs, ['member', 'loan'], true),
            default => $needs === 'sheet',
        };
        if (! $fits) {
            $what = ['member' => 'a member', 'loan' => 'a loan', 'sheet' => 'a collection sheet'];
            throw new RuleException("This form is printed for {$what[$kind]}, but it shows details of {$what[$needs]}.", 'layout');
        }
    }

    public function update(DocumentTemplate $template, array $data): DocumentTemplate
    {
        $this->requireDraft($template, 'changed');
        if (isset($data['layout'])) {
            LayoutSchema::validate($data['layout']);
            $this->requireFit($template->kind, $data['layout']);
        }
        if (isset($data['name'])) {
            // The name belongs to the form, not to one version.
            DocumentTemplate::where('code', $template->code)->update(['name' => $data['name']]);
        }
        $template->update($data);

        return $template;
    }

    public function delete(DocumentTemplate $template): void
    {
        $this->requireDraft($template, 'deleted');
        $template->delete();
    }

    /** "Edit" on a published or archived version. */
    public function draft(DocumentTemplate $from, User $user): DocumentTemplate
    {
        return DB::transaction(function () use ($from, $user) {
            $versions = DocumentTemplate::where('code', $from->code)->lockForUpdate()->get();
            if ($open = $versions->firstWhere('status', 'draft')) {
                throw new RuleException("Version {$open->version} is already a draft: edit that one.");
            }

            return DocumentTemplate::create([
                'code' => $from->code, 'name' => $from->name, 'kind' => $from->kind, 'layout' => $from->layout, 'requires_signed_copy' => $from->requires_signed_copy,
                'version' => $versions->max('version') + 1, 'based_on_id' => $from->id, 'created_by' => $user->id,
            ]);
        });
    }

    public function publish(DocumentTemplate $template, string $note, User $user): DocumentTemplate
    {
        return DB::transaction(function () use ($template, $note, $user) {
            $template = DocumentTemplate::lockForUpdate()->findOrFail($template->id);
            $this->requireDraft($template, 'published');
            LayoutSchema::validate($template->layout); // a custom field may have gone since it was saved
            $this->requireFit($template->kind, $template->layout);
            DocumentTemplate::where('code', $template->code)->where('status', 'published')->update(['status' => 'archived']);
            $template->forceFill([
                'status' => 'published', 'change_note' => $note, 'published_by' => $user->id, 'published_at' => now(),
            ])->save();

            return $template;
        });
    }

    /** Renames the form: every version, as the name is the form's. */
    public function rename(DocumentTemplate $template, string $name): void
    {
        DocumentTemplate::where('code', $template->code)->update(['name' => $name]);
    }

    /** Takes the form out of use. Its versions stay, so what was printed can still be seen and reprinted. */
    public function archive(DocumentTemplate $template): void
    {
        $published = DocumentTemplate::where('code', $template->code)->where('status', 'published')->first();
        if (! $published) {
            throw new RuleException('This form has no published version to archive.');
        }
        $published->forceFill(['status' => 'archived'])->save();
    }

    /** A form that was never printed may be removed with all its versions. */
    public function deleteForm(string $code): void
    {
        $ids = DocumentTemplate::where('code', $code)->pluck('id');
        if ($ids->isEmpty()) {
            throw new RuleException('Form not found.', null, 404);
        }
        if (GeneratedDocument::whereIn('document_template_id', $ids)->exists()) {
            throw new RuleException('A form that has been printed cannot be deleted: archive it instead.');
        }
        DB::transaction(function () use ($code) {
            DocumentTemplate::where('code', $code)->update(['based_on_id' => null]);
            DocumentTemplate::where('code', $code)->delete();
        });
    }

    /** One row for each form: the state of its versions and whether it was ever printed. @return list<array<string, mixed>> */
    public function forms(): array
    {
        $printed = GeneratedDocument::query()->join('document_templates as t', 't.id', '=', 'generated_documents.document_template_id')
            ->groupBy('t.code')->selectRaw('t.code, count(*) as total')->pluck('total', 'code');

        return DocumentTemplate::query()->orderBy('code')->orderByDesc('version')->get(['id', 'code', 'name', 'kind', 'version', 'status', 'layout', 'published_at', 'updated_at'])
            ->groupBy('code')->map(function ($versions, $code) use ($printed) {
                $latest = $versions->first();
                $published = $versions->firstWhere('status', 'published');
                $draft = $versions->firstWhere('status', 'draft');

                return [
                    'code' => $code, 'name' => $latest->name, 'kind' => $latest->kind,
                    'status' => $published ? 'published' : ($draft ? 'draft' : 'archived'),
                    'id' => ($draft ?? $published ?? $latest)->id, 'published_id' => $published?->id, 'draft_id' => $draft?->id,
                    'version' => $latest->version, 'versions' => $versions->count(),
                    'page' => ($latest->layout['page']['size'] ?? 'A4').' '.(($latest->layout['page']['orientation'] ?? 'P') === 'L' ? 'landscape' : 'portrait'),
                    'printed' => (int) ($printed[$code] ?? 0), 'updated_at' => $versions->max('updated_at'),
                ];
            })->values()->all();
    }

    private function requireDraft(DocumentTemplate $template, string $verb): void
    {
        if ($template->status !== 'draft') {
            throw new RuleException("A {$template->status} version cannot be {$verb}: make a new draft from it.");
        }
    }
}
