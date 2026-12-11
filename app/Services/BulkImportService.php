<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Country;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\Province;
use App\Models\Region;
use App\Models\Territory\District;
use App\Models\User;
use App\Models\Zonal;
use App\Traits\ActivityLogTrait;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class BulkImportService
{
    use ActivityLogTrait;

    /**
     * Get configuration for all importable tables using Database IDs.
     */
    public function getImportableConfig(): array
    {
        return [
            'countries' => [
                'model' => Country::class,
                'unique_key' => 'code',
                'fillable' => ['name', 'code', 'description', 'is_active'],
            ],
            'provinces' => [
                'model' => Province::class,
                'unique_key' => 'code',
                'dependencies' => [
                    'country_id' => ['model' => Country::class, 'foreign_key' => 'country_id'],
                ],
                'fillable' => ['country_id', 'name', 'code', 'is_active'],
            ],
            'districts' => [
                'model' => District::class,
                'unique_key' => 'lgd_code',
                'dependencies' => [
                    'province_id' => ['model' => Province::class, 'foreign_key' => 'province_id'],
                ],
                'fillable' => ['province_id', 'name_en', 'name_ta', 'lgd_code', 'is_active'],
            ],
            'zonals' => [
                'model' => Zonal::class,
                'unique_key' => 'code',
                'dependencies' => [
                    'province_id' => ['model' => Province::class, 'foreign_key' => 'province_id'],
                ],
                'fillable' => ['province_id', 'name', 'code', 'is_active'],
            ],
            'regions' => [
                'model' => Region::class,
                'unique_key' => 'code',
                'dependencies' => [
                    'zonal_id' => ['model' => Zonal::class, 'foreign_key' => 'zonal_id'],
                ],
                'fillable' => ['zonal_id', 'name', 'code', 'is_active'],
            ],
            'branches' => [
                'model' => Branch::class,
                'unique_key' => 'code',
                'dependencies' => [
                    'province_id' => ['model' => Province::class, 'foreign_key' => 'province_id'],
                    'zone_id' => ['model' => Zonal::class, 'foreign_key' => 'zone_id'],
                    'region_id' => ['model' => Region::class, 'foreign_key' => 'region_id'],
                    'district_id' => ['model' => District::class, 'foreign_key' => 'district_id'],
                ],
                'fillable' => [
                    'name', 'code', 'address_line1', 'address_line2', 'city', 'postal_code',
                    'zone_id', 'region_id', 'province_id', 'district_id', 'phone_primary', 'phone_secondary',
                    'email', 'fax', 'opening_date', 'branch_type', 'latitude', 'longitude',
                    'is_active', 'is_head_office', 'transactions_enabled',
                ],
            ],
            'departments' => [
                'model' => Department::class,
                'unique_key' => 'code',
                'dependencies' => [
                    'head_id' => ['model' => Employee::class, 'foreign_key' => 'head_id'],
                ],
                'fillable' => ['name', 'code', 'description', 'head_id', 'is_active'],
            ],
            'designations' => [
                'model' => Designation::class,
                'unique_key' => 'code',
                'dependencies' => [
                    'department_id' => ['model' => Department::class, 'foreign_key' => 'department_id'],
                ],
                'fillable' => ['name', 'code', 'department_id', 'level', 'order_weight', 'description', 'is_active'],
            ],
            'employees' => [
                'model' => Employee::class,
                'unique_key' => 'employee_code',
                'dependencies' => [
                    'province_id' => ['model' => Province::class, 'foreign_key' => 'province_id'],
                    'zonal_id' => ['model' => Zonal::class, 'foreign_key' => 'zonal_id'],
                    'region_id' => ['model' => Region::class, 'foreign_key' => 'region_id'],
                    'branch_id' => ['model' => Branch::class, 'foreign_key' => 'branch_id'],
                    'department_id' => ['model' => Department::class, 'foreign_key' => 'department_id'],
                    'designation_id' => ['model' => Designation::class, 'foreign_key' => 'designation_id'],
                ],
                'fillable' => [
                    'f_name', 'l_name', 'full_name', 'name_with_initials', 'employee_code',
                    'province_id', 'region_id', 'zonal_id', 'branch_id',
                    'department_id', 'designation_id', 'employee_type', 'id_type', 'id_number',
                    'date_of_birth', 'email', 'phone', 'address_line_1', 'city', 'state', 'country',
                    'postal_code', 'phone_primary', 'phone_secondary', 'have_whatsapp', 'whatsapp_number',
                    'start_date', 'end_date', 'joined_at', 'is_active',
                ],
            ],
            'users' => [
                'model' => User::class,
                'unique_key' => 'username',
                'dependencies' => [
                    'employee_id' => ['model' => Employee::class, 'foreign_key' => 'employee_id'],
                ],
                'special_fields' => ['password', 'role'],
                'fillable' => ['name', 'username', 'email', 'user_type', 'employee_id', 'is_active', 'can_login'],
            ],
        ];
    }

    /**
     * Import data from CSV/Excel file for a specific table.
     */
    public function import(UploadedFile $file, string $table): array
    {
        $results = [
            'total' => 0,
            'imported' => 0,
            'failed' => 0,
            'errors' => [],
        ];

        $config = $this->getImportableConfig()[$table] ?? null;
        if (! $config) {
            return array_merge($results, ['errors' => ["Unsupported table: {$table}"]]);
        }

        $handle = fopen($file->getRealPath(), 'r');

        // Read headers
        $headers = fgetcsv($handle);
        if (! $headers) {
            fclose($handle);

            return array_merge($results, ['errors' => ['Empty or invalid CSV file.']]);
        }

        // Clean BOM and trim headers
        $headers = array_map(function ($header) {
            return trim($header, "\xEF\xBB\xBF");
        }, $headers);
        $headers = array_map('trim', $headers);

        $rowNumber = 1;
        while (($rowData = fgetcsv($handle)) !== false) {
            $rowNumber++;
            $results['total']++;

            if (count($headers) !== count($rowData)) {
                $results['failed']++;
                $results['errors'][] = [
                    'row' => $rowNumber,
                    'error' => 'Column count mismatch. Expected '.count($headers).', got '.count($rowData),
                ];

                continue;
            }

            $data = array_combine($headers, $rowData);
            $data = $this->cleanData($data);
            $data = $this->preprocessRowData($data);

            DB::beginTransaction();
            try {
                $this->processGenericRow($config, $data);
                DB::commit();
                $results['imported']++;
            } catch (\Throwable $e) {
                DB::rollBack();
                $results['failed']++;
                // Only messages written for users go back; database and PHP errors stay in the log.
                $results['errors'][] = [
                    'row' => $rowNumber,
                    'error' => $e::class === \Exception::class || $e instanceof \App\Exceptions\BusinessException
                        ? $e->getMessage()
                        : 'This row could not be imported.',
                ];
                $this->logActivity(
                    'BULK_IMPORT_ROW_FAILED',
                    'BulkImport',
                    "Import failed for table {$table} at row {$rowNumber}: ".$e->getMessage(),
                    ['table' => $table, 'row' => $rowNumber, 'error' => $e->getMessage()],
                    'error'
                );
            }
        }

        fclose($handle);

        $this->logActivity(
            'BULK_IMPORT_SUCCESS',
            'BulkImport',
            "Bulk import completed for table {$table}. Total: {$results['total']}, Imported: {$results['imported']}, Failed: {$results['failed']}",
            ['table' => $table, 'results' => $results]
        );

        return $results;
    }

    /**
     * Clean and sanitize row input data.
     */
    protected function cleanData(array $data): array
    {
        $cleaned = [];
        foreach ($data as $key => $value) {
            if ($value === null || $value === '') {
                $cleaned[$key] = null;
            } else {
                $cleaned[$key] = trim($value);
            }
        }

        return $cleaned;
    }

    /**
     * Common Row Data Preprocessing.
     */
    protected function preprocessRowData(array $data): array
    {
        $dateFields = [
            'opening_date', 'date_of_birth', 'start_date', 'end_date', 'joined_at',
        ];
        foreach ($dateFields as $field) {
            if (! empty($data[$field])) {
                $data[$field] = $this->parseDate($data[$field]);
            }
        }

        $booleanFields = ['is_active', 'can_login', 'is_head_office', 'have_whatsapp', 'transactions_enabled'];
        foreach ($booleanFields as $field) {
            if (array_key_exists($field, $data)) {
                $data[$field] = $this->parseBoolean($data[$field]);
            }
        }

        $phoneFields = ['phone_primary', 'phone_secondary', 'phone', 'whatsapp_number', 'fax'];
        foreach ($phoneFields as $field) {
            if (! empty($data[$field])) {
                $data[$field] = $this->cleanPhoneNumber($data[$field]);
            }
        }

        return $data;
    }

    /**
     * Parse boolean values.
     */
    protected function parseBoolean($value): bool
    {
        if ($value === null) {
            return true;
        }
        $val = strtolower(trim((string) $value));

        return in_array($val, ['1', 'true', 'yes', 'y', 'on'], true);
    }

    /**
     * Parse dates to Y-m-d (or Y-m-d H:i:s) format.
     */
    protected function parseDate($date): ?string
    {
        if (empty($date)) {
            return null;
        }

        $date = trim($date);

        if (preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{4})(?:\s+(\d{1,2}):(\d{2})(?::(\d{2}))?)?$/', $date, $matches)) {
            $day = str_pad($matches[1], 2, '0', STR_PAD_LEFT);
            $month = str_pad($matches[2], 2, '0', STR_PAD_LEFT);
            $year = $matches[3];

            if (checkdate((int) $month, (int) $day, (int) $year)) {
                $result = "{$year}-{$month}-{$day}";
                if (! empty($matches[4])) {
                    $hour = str_pad($matches[4], 2, '0', STR_PAD_LEFT);
                    $minute = str_pad($matches[5], 2, '0', STR_PAD_LEFT);
                    $second = ! empty($matches[6]) ? str_pad($matches[6], 2, '0', STR_PAD_LEFT) : '00';
                    $result .= " {$hour}:{$minute}:{$second}";
                }

                return $result;
            }
        }

        try {
            $parsed = Carbon::parse($date);
            $hasTime = in_array($parsed->format('H:i:s'), ['00:00:00'], true) === false;

            return $parsed->format($hasTime ? 'Y-m-d H:i:s' : 'Y-m-d');
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * Clean phone numbers.
     */
    protected function cleanPhoneNumber($phone): ?string
    {
        if (empty($phone)) {
            return null;
        }

        return preg_replace('/[^0-9+]/', '', $phone);
    }

    /**
     * Process single row using configuration and database ID validation.
     */
    protected function processGenericRow(array $config, array $data): void
    {
        $modelClass = $config['model'];
        $uniqueKeyField = $config['unique_key'];

        // Ignore empty cells so partial updates do not wipe existing values
        $data = array_filter($data, fn ($value) => $value !== null);

        if (! isset($data[$uniqueKeyField]) || $data[$uniqueKeyField] === '') {
            if (isset($data['id']) && $data['id'] !== '') {
                $uniqueKeyField = 'id';
            } else {
                throw new \Exception("Missing unique identifier '{$uniqueKeyField}' (and no 'id' column) in row data.");
            }
        }

        // Validate Foreign Key Dependencies
        if (isset($config['dependencies'])) {
            foreach ($config['dependencies'] as $foreignKey => $dep) {
                if (empty($data[$foreignKey])) {
                    continue;
                }

                $idVal = (int) $data[$foreignKey];
                $exists = $dep['model']::where('id', $idVal)->exists();
                if (! $exists && isset($dep['lookup_key'])) {
                    $resolved = $dep['model']::where($dep['lookup_key'], trim((string) $data[$foreignKey]))->first();
                    if ($resolved) {
                        $data[$foreignKey] = $resolved->id;
                        $exists = true;
                    }
                }
                if (! $exists) {
                    throw new \Exception("Invalid foreign key reference: {$foreignKey} with ID '{$idVal}' does not exist in database.");
                }
            }
        }

        // Special handling for Users
        if ($modelClass === User::class) {
            // Same limits as the user screens: no role above your own, admins by Super Admin only.
            $actor = auth('api')->user();
            $guard = app(\App\Services\Access\RoleGuard::class);
            $roleName = $data['role'] ?? null;
            $guard->assertCanAssignRole($actor, $roleName);

            $user = User::firstOrNew([$uniqueKeyField => $data[$uniqueKeyField]]);

            if ($user->exists) {
                $guard->assertCanManage($actor, $user);
            }
            if (($data['user_type'] ?? $user->user_type ?? 'admin') === 'admin' && ! $actor?->hasRole('Super Admin')) {
                throw new \App\Exceptions\BusinessException('Only Super Admin can manage admin users', 403);
            }

            $user->fill(array_intersect_key($data, array_flip($config['fillable'])));

            // Existing passwords stay unless the file gives one. Blank on a new user means random.
            if (! empty($data['password'])) {
                $user->password = Hash::make($data['password']);
                $user->must_change_password = true;
            } elseif (! $user->exists) {
                $user->password = Hash::make(\Illuminate\Support\Str::password(16));
                $user->must_change_password = true;
            }
            $user->save();

            if ($roleName) {
                app(\App\Services\Access\RoleGuard::class)->assertCanAssignRole($actor, $roleName);
                $user->syncRoles([$roleName]);
            }

            return;
        }

        // Allowed fields
        $allowedFields = $config['fillable'];
        if (! in_array($uniqueKeyField, $allowedFields, true)) {
            $allowedFields[] = $uniqueKeyField;
        }

        $filteredData = array_intersect_key($data, array_flip($allowedFields));

        try {
            $modelClass::updateOrCreate(
                [$uniqueKeyField => $filteredData[$uniqueKeyField]],
                $filteredData
            );
        } catch (\Illuminate\Database\QueryException $e) {
            if ($e->getCode() === '23000') {
                throw new \Exception('Database foreign key integrity constraint violation. Please check that referenced parent IDs exist.');
            }
            throw $e;
        }
    }

    /**
     * Get list of importable tables for dynamic select box selection.
     */
    public function getImportableTables(): array
    {
        $configs = $this->getImportableConfig();
        $list = [];

        foreach ($configs as $table => $config) {
            $headers = array_merge(['id'], $config['fillable']);
            if (isset($config['special_fields'])) {
                $headers = array_merge($headers, $config['special_fields']);
            }

            $list[] = [
                'table' => $table,
                'name' => ucwords(str_replace('_', ' ', $table)),
                'headers' => array_values(array_unique($headers)),
                'unique_key' => $config['unique_key'],
            ];
        }

        return $list;
    }

    /**
     * Get template data (headers and actual sample row) for a specific table using IDs.
     */
    public function getTemplateData(string $table): ?array
    {
        $configs = $this->getImportableConfig();
        if (! isset($configs[$table])) {
            return null;
        }

        $config = $configs[$table];
        $headers = array_merge(['id'], $config['fillable']);
        if (isset($config['special_fields'])) {
            $headers = array_merge($headers, $config['special_fields']);
        }
        if (! in_array($config['unique_key'], $headers, true)) {
            $headers[] = $config['unique_key'];
        }

        $headers = array_values(array_unique($headers));

        $sampleData = [
            'id' => '',
            'name' => $table === 'countries' ? 'India' : ($table === 'provinces' ? 'Tamil Nadu' : 'Sample Name'),
            'code' => $table === 'countries' ? 'IN' : ($table === 'provinces' ? 'TN' : 'CODE001'),
            'name_en' => 'Chennai',
            'name_ta' => 'சென்னை',
            'lgd_code' => '603',
            'description' => 'Sample description.',
            'is_active' => '1',
            'country_id' => '1',
            'province_id' => '1',
            'zonal_id' => '1',
            'zone_id' => '1',
            'region_id' => '1',
            'district_id' => '1',
            'branch_id' => '1',
            'department_id' => '1',
            'designation_id' => '1',
            'head_id' => '1',
            'employee_id' => '1',
            'level' => 'senior',
            'order_weight' => '30',
            'address_line1' => '123 Anna Salai',
            'address_line2' => 'Floor 2',
            'address_line_1' => '123 Anna Salai',
            'city' => 'Chennai',
            'state' => 'Tamil Nadu',
            'country' => 'India',
            'postal_code' => '600002',
            'phone_primary' => '+919876543210',
            'phone_secondary' => '+919876543211',
            'phone' => '+914428151234',
            'whatsapp_number' => '+919876543210',
            'have_whatsapp' => '1',
            'email' => 'sample.user@cdp.in',
            'fax' => '+914428151235',
            'opening_date' => '2026-01-15',
            'branch_type' => 'main',
            'latitude' => '13.0827',
            'longitude' => '80.2707',
            'is_head_office' => '0',
            'transactions_enabled' => '1',
            'f_name' => 'Karthik',
            'l_name' => 'Sundaram',
            'full_name' => 'Karthik Sundaram',
            'name_with_initials' => 'K. Sundaram',
            'employee_code' => 'EMP001',
            'employee_type' => 'permanent',
            'id_type' => 'aadhaar',
            'id_number' => '234567890123',
            'date_of_birth' => '1990-05-20',
            'start_date' => '2026-01-01',
            'end_date' => '',
            'joined_at' => '2026-01-01 09:00:00',
            'username' => 'ksundaram',
            'password' => 'Password@123',
            'user_type' => 'staff',
            'can_login' => '1',
            'role' => 'Super Admin',
        ];

        $sampleRow = [];
        foreach ($headers as $header) {
            $sampleRow[] = $sampleData[$header] ?? '1';
        }

        return [
            'filename' => "{$table}_import_template.csv",
            'headers' => $headers,
            'sample' => $sampleRow,
        ];
    }
}
