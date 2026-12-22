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
 * already on the placed layout is left as staff have it, except for an element listed in REPAIRS that is
 * still exactly where it was first seeded: that one is put right, again as a new version.
 */
class DocumentTemplateSeeder extends Seeder
{
    /** code => element id => the place it was first seeded at [x, y, w, h], which did not hold its text. */
    private const REPAIRS = [
        'loan_application' => ['company' => [67.3, 22.1, 87.5, 8.5], 'company_line' => [67.3, 32.2, 87.5, 13], 'promise' => [20.3, 173.0, 179, 25]],
    ];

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
            if (! $current) {
                continue;
            }
            if (($current->layout['version'] ?? 1) >= ($layout['version'] ?? 1)) {
                $this->repair($current, $layout);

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

    /** Only the published version is put right; a draft staff are working on is theirs. */
    private function repair(DocumentTemplate $current, array $seed): void
    {
        $repairs = self::REPAIRS[$current->code] ?? [];
        if ($repairs === []) {
            return;
        }
        $right = array_column($seed['elements'], null, 'id');
        $changed = false;
        $elements = array_map(function (array $element) use ($repairs, $right, &$changed) {
            $was = $repairs[$element['id']] ?? null;
            if ($was === null || [$element['x'], $element['y'], $element['w'], $element['h']] != $was) {
                return $element;
            }
            $changed = true;

            return $right[$element['id']];
        }, $current->layout['elements']);
        if (! $changed) {
            return;
        }
        DB::transaction(function () use ($current, $elements) {
            $layout = ['elements' => $elements] + $current->layout;
            LayoutSchema::validate($layout);
            $current->forceFill(['status' => 'archived'])->save();
            $this->publish(new DocumentTemplate([
                'code' => $current->code, 'name' => $current->name, 'kind' => $current->kind,
                'version' => DocumentTemplate::where('code', $current->code)->max('version') + 1,
                'layout' => $layout, 'requires_signed_copy' => $current->requires_signed_copy, 'based_on_id' => $current->id,
                'change_note' => 'The company name, its line and the promise are shown in full',
            ]));
        });
    }

    private function publish(DocumentTemplate $template): void
    {
        $template->status = 'published';
        $template->published_at = now();
        $template->save();
    }
}
