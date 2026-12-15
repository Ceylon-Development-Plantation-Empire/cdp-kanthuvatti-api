<?php

namespace Database\Seeders;

use App\Models\DocumentTemplate;
use App\Services\Documents\LayoutSchema;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * The standard forms, published. A code that does not exist is created as version 1. A form that is still
 * on the old stacked layout gets a new published version on the placed layout (version 2 of the layout
 * schema); the old version stays as an archived one, so what was printed from it is untouched. A form
 * already on the placed layout is left as staff have it.
 */
class DocumentTemplateSeeder extends Seeder
{
    public function run(): void
    {
        foreach (require database_path('layouts/defaults.php') as $code => [$name, $signed, $layout]) {
            LayoutSchema::validate($layout);
            $kind = LayoutSchema::owner($layout);
            $versions = DocumentTemplate::where('code', $code)->get();

            if ($versions->isEmpty()) {
                $this->publish(new DocumentTemplate([
                    'code' => $code, 'name' => $name, 'kind' => $kind, 'version' => 1, 'layout' => $layout,
                    'requires_signed_copy' => $signed, 'change_note' => 'First version',
                ]));

                continue;
            }
            $current = $versions->firstWhere('status', 'published');
            if (! $current || ($current->layout['version'] ?? 1) >= ($layout['version'] ?? 1)) {
                continue;
            }
            DB::transaction(function () use ($versions, $current, $layout, $kind) {
                // A draft that is only a copy of the old version has nothing in it worth keeping.
                foreach ($versions->where('status', 'draft') as $draft) {
                    if ($draft->layout == $current->layout) {
                        $draft->delete();
                    }
                }
                $current->forceFill(['status' => 'archived'])->save();
                $this->publish(new DocumentTemplate([
                    'code' => $current->code, 'name' => $current->name, 'kind' => $kind, 'version' => DocumentTemplate::where('code', $current->code)->max('version') + 1,
                    'layout' => $layout, 'requires_signed_copy' => $current->requires_signed_copy, 'based_on_id' => $current->id,
                    'change_note' => 'The new designer: every element is placed on the page',
                ]));
            });
        }
    }

    private function publish(DocumentTemplate $template): void
    {
        $template->status = 'published';
        $template->published_at = now();
        $template->save();
    }
}
