<?php

namespace Database\Seeders;

use App\Models\Country;
use App\Models\Province;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Tamil Nadu from the LGD extract in data/tamil_nadu. Safe to run again; rows are never deleted. */
class TamilNaduTerritorySeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function () {
            $india = Country::firstOrCreate(['code' => 'IN'], ['name' => 'India', 'is_active' => true]);
            $state = Province::firstOrCreate(['code' => 'TN'], ['name' => 'Tamil Nadu', 'country_id' => $india->id, 'is_active' => true]);
            DB::table('provinces')->where('id', $state->id)->update(['lgd_code' => '33']);

            $this->load('districts', 'district', fn () => ['province_id' => $state->id]);
            $district = $this->ids('district');
            $underDistrict = fn (array $r) => ['parent_id' => $this->parent($district, $r['district_lgd_code'])];
            $this->load('sub_districts', 'sub_district', $underDistrict);
            $this->load('blocks', 'block', $underDistrict);

            $taluk = $this->ids('sub_district');
            $block = $this->ids('block');
            $this->load('villages', 'village', fn (array $r) => ['parent_id' => $r['block_lgd_code'] === null
                ? $this->parent($taluk, $r['sub_district_lgd_code'])
                : $this->parent($block, $r['block_lgd_code'])]);

            $this->load('urban_local_bodies', 'urban_local_body', fn () => ['province_id' => $state->id]);
        });
    }

    /** @return iterable<array<string, string|null>> keyed by header, empty cells as null */
    private function csv(string $name): iterable
    {
        $file = fopen(database_path("seeders/data/tamil_nadu/{$name}.csv"), 'r')
            ?: throw new RuntimeException("Seed file {$name}.csv cannot be read.");
        $header = array_map(fn ($h) => trim($h, "\xEF\xBB\xBF \r"), fgetcsv($file, escape: ''));

        while (($line = fgetcsv($file, escape: '')) !== false) {
            if ($line !== [null]) {
                yield array_combine($header, array_map(fn ($v) => ($v = trim($v)) === '' ? null : $v, $line));
            }
        }
        fclose($file);
    }

    private function load(string $file, string $level, callable $place): void
    {
        $rows = [];
        foreach ($this->csv($file) as $r) {
            $rows[] = $place($r) + [
                'parent_id' => null, 'province_id' => null, 'level' => $level, 'code' => $r['lgd_code'],
                'census_code' => $r['census_code'] ?? null, 'name_en' => $r['name_en'], 'name_ta' => $r['name_ta'] ?? null,
                'created_at' => now(), 'updated_at' => now(),
            ];
        }

        foreach (array_chunk($rows, 1000) as $chunk) {
            // A Tamil name typed in by staff is never replaced.
            DB::table('territories')->upsert($chunk, ['level', 'code'], [
                'parent_id', 'province_id', 'census_code', 'name_en',
                'name_ta' => DB::raw("COALESCE(NULLIF(territories.name_ta, ''), VALUES(name_ta))"),
            ]);
        }

        $this->command?->info("{$level}: ".count($rows));
    }

    private function ids(string $level): array
    {
        return DB::table('territories')->where('level', $level)->pluck('id', 'code')->all();
    }

    private function parent(array $ids, ?string $code): int
    {
        return $ids[$code] ?? throw new RuntimeException("No parent with LGD code '{$code}'. Nothing was saved.");
    }
}
