<?php

namespace App\Http\Controllers\V1;

use App\Http\Requests\CreateUserRequest;
use App\Http\Requests\KitFormRequest;
use App\Http\Requests\UpdateUserRequest;
use App\Mail\StaffWelcomeMail;
use App\Models\Employee;
use App\Models\User;
use App\Rules\Aadhaar;
use App\Support\SensitiveValue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\MessageBag;
use Illuminate\Support\Str;

/**
 * The kit's /users endpoints with staff ID numbers protected. index, show, destroy, toggleStatus and
 * admin users are the kit's own code. For staff: the ID number is stored only encrypted and hashed,
 * the username is the employee code, the password is random and must be changed at first login, and
 * neither number nor password reaches the activity log.
 */
class StaffUserController extends UserController
{
    private const RELATIONS = ['employee.branch', 'employee.zonal', 'employee.region', 'employee.province',
        'employee.reportingManager.user', 'employee.designation', 'roles', 'permissions'];

    private const ID_TYPES = 'aadhaar,pan,voter_id,passport,driving_license,nic,other';

    public function store(CreateUserRequest $request)
    {
        $data = $request->validated();
        if ($data['user_type'] !== 'staff') {
            return $this->refuseIdNumber($data) ?? parent::store($request);
        }

        try {
            $idType = $request->input('id_type', 'aadhaar');
            $number = $this->normalise($data['id_number']);
            $errors = $this->staffErrors($data + ['id_type' => $idType], $number, $idType, null, [
                'email' => ['required', 'unique:employees,email'],
                'designation_id' => ['required'],
                'employee_code' => ['unique:users,username'],
            ]);
            if ($errors->isNotEmpty()) {
                return KitFormRequest::errorResponse($errors);
            }

            $password = Str::password(16, symbols: false);
            $names = explode(' ', $data['name']);

            $user = DB::transaction(function () use ($request, $data, $names, $idType, $number, $password) {
                $employee = new Employee;
                $employee->forceFill($this->protect($number) + [
                    'f_name' => $request->input('f_name', $names[0]),
                    'l_name' => $request->input('l_name', end($names)),
                    'full_name' => $request->input('full_name', $data['name']),
                    'name_with_initials' => $request->input('name_with_initials', $data['name']),
                    'employee_code' => $data['employee_code'],
                    'employee_type' => $request->input('employee_type', 'permanent'),
                    'id_type' => $idType,
                    'date_of_birth' => $request->input('date_of_birth'),
                    'email' => $data['email'],
                    'phone' => $data['phone'] ?? null,
                    'phone_primary' => $data['phone'] ?? null,
                    'branch_id' => $data['branch_id'] ?? null,
                    'zonal_id' => $data['zonal_id'] ?? null,
                    'region_id' => $data['region_id'] ?? null,
                    'province_id' => $data['province_id'] ?? null,
                    'designation_id' => $data['designation_id'],
                    'reporting_manager_id' => $data['reporting_manager_id'] ?? null,
                ])->save();

                $user = new User;
                $user->fill(array_intersect_key($data, array_flip(['name', 'email', 'user_type', 'is_active', 'can_login'])));
                $user->forceFill([
                    'employee_id' => $employee->id,
                    'username' => $data['employee_code'],
                    'password' => Hash::make($password),
                    'must_change_password' => true,
                ])->save();
                $user->assignRole($data['role']);

                return $user;
            });

            $user->load(self::RELATIONS);
            $this->sendWelcome($user, $password, $data['role']);
            $this->logActivity('CREATE', 'User', "Created user: {$user->username}", [
                'user_id' => $user->id, 'employee_id' => $user->employee_id, 'role' => $data['role'],
            ]);

            return response()->json(['status' => 'success', 'message' => 'User created successfully', 'data' => $this->userData($user)], 201);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to create user',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function update(UpdateUserRequest $request, string $id)
    {
        $data = $request->validated();
        $user = User::find($id);
        $type = $data['user_type'] ?? $user?->user_type;

        // Your own password changes by request only; this route would be a way round that.
        if (isset($data['password']) && $user?->id === auth('api')->id()) {
            return response()->json(['status' => 'error', 'message' => 'Ask for a password change instead'], 403);
        }

        if (! $user || $type !== 'staff') {
            $response = $this->refuseIdNumber($data) ?? parent::update($request, $id);
            if ($user && isset($data['password']) && $response->getStatusCode() === 200) {
                User::whereKey($user->id)->increment('token_version');
            }

            return $response;
        }

        try {
            // The kit's own rule: only Super Admin manages admin users.
            if ($user->user_type === 'admin' && ! auth('api')->user()->hasRole('Super Admin')) {
                return response()->json(['status' => 'error', 'message' => 'Only Super Admin can manage admin users'], 403);
            }

            $employee = $user->employee;
            $idType = $request->input('id_type', $employee->id_type ?? 'aadhaar');
            $number = isset($data['id_number']) ? $this->normalise($data['id_number']) : null;
            $code = $data['employee_code'] ?? $employee?->employee_code;

            $required = $employee ? [] : [
                'email' => ['required', 'unique:employees,email'],
                'designation_id' => ['required'],
                'id_number' => ['required'],
                'employee_code' => ['required'],
            ];
            $errors = $this->staffErrors($data + ['id_type' => $idType, 'employee_code' => $code], $number, $idType, $employee?->id, $required);
            if ($code !== null && User::where('username', $code)->whereKeyNot($user->id)->exists()) {
                $errors->add('employee_code', 'The employee code is already used as a username.');
            }
            if ($errors->isNotEmpty()) {
                return KitFormRequest::errorResponse($errors);
            }

            DB::transaction(function () use ($request, $data, $user, $employee, $idType, $number, $code) {
                $fields = array_intersect_key($data, array_flip(['employee_code', 'phone', 'branch_id', 'zonal_id',
                    'region_id', 'province_id', 'designation_id', 'reporting_manager_id']));
                if (isset($data['name'])) {
                    $names = explode(' ', $data['name']);
                    $fields['f_name'] = $request->input('f_name', $names[0]);
                    $fields['l_name'] = $request->input('l_name', end($names));
                    $fields['full_name'] = $request->input('full_name', $data['name']);
                    $fields['name_with_initials'] = $request->input('name_with_initials', $data['name']);
                }
                if (isset($data['phone'])) {
                    $fields['phone_primary'] = $data['phone'];
                }
                if ($number !== null) {
                    $fields += $this->protect($number) + ['id_type' => $idType];
                }
                if (! $employee) {
                    $fields += ['employee_type' => $request->input('employee_type', 'permanent'), 'email' => $data['email']];
                    $employee = new Employee;
                }
                $employee->forceFill($fields)->save();

                $user->fill(array_intersect_key($data, array_flip(['name', 'email', 'user_type', 'is_active', 'can_login'])));
                $user->forceFill(['employee_id' => $employee->id, 'username' => $code]);
                if (isset($data['password'])) {
                    // Set by an administrator, so it is temporary and old sessions end.
                    $user->forceFill([
                        'password' => Hash::make($data['password']),
                        'must_change_password' => true,
                        'token_version' => (int) $user->token_version + 1,
                    ]);
                }
                $user->save();
                if (isset($data['role'])) {
                    $user->syncRoles([$data['role']]);
                }
            });

            $user->refresh()->load(self::RELATIONS);
            $this->logActivity('UPDATE', 'User', "Updated user: {$user->username}", [
                'user_id' => $user->id, 'fields' => array_keys($data),
            ]);

            return response()->json(['status' => 'success', 'message' => 'User updated successfully', 'data' => $this->userData($user)], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to update user',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    /** The kit would write an admin's id_number into the activity log. */
    private function refuseIdNumber(array $data)
    {
        return empty($data['id_number']) ? null
            : KitFormRequest::errorResponse(new MessageBag(['id_number' => ['Only staff users have an ID number.']]));
    }

    private function normalise(string $number): string
    {
        return strtoupper(preg_replace('/[\s-]+/', '', $number));
    }

    private function staffErrors(array $input, ?string $number, string $idType, ?int $employeeId, array $rules): MessageBag
    {
        $input['id_number'] = $number;
        $rules['id_type'] = ['in:'.self::ID_TYPES];
        if ($number !== null && $idType === 'aadhaar') {
            $rules['id_number'] = array_merge($rules['id_number'] ?? [], [new Aadhaar]);
        }
        $errors = Validator::make($input, $rules)->errors();

        if ($number !== null && Employee::where('id_number_hash', SensitiveValue::hash($number))->whereKeyNot($employeeId ?? 0)->exists()) {
            $errors->add('id_number', 'The id number has already been taken.');
        }

        return $errors;
    }

    private function protect(string $number): array
    {
        return [
            'id_number' => null,
            'id_number_enc' => SensitiveValue::encrypt($number),
            'id_number_hash' => SensitiveValue::hash($number),
            'id_number_last4' => SensitiveValue::last4($number),
        ];
    }

    private function sendWelcome(User $user, string $password, string $role): void
    {
        try {
            Mail::to($user->email)->send(new StaffWelcomeMail([
                'user' => $user->only('id', 'name', 'username', 'email', 'user_type'),
                'password' => $password,
                'role' => $role,
                'created_by' => auth('api')->user()->name,
                'login_url' => trim(config('app.frontend_url') ?? config('app.url')),
            ]));
            $this->logActivity('EMAIL_SENT', 'User', "User login credentials email sent successfully to: {$user->email}", ['user_id' => $user->id]);
        } catch (\Throwable $th) {
            // The exception text is left out: it may quote the message, and the message holds the password.
            $this->logActivity('EMAIL_FAILED', 'User', "Failed to send user creation email to: {$user->email}", ['user_id' => $user->id], 'error');
        }
    }

    private function userData(User $user): array
    {
        $data = $user->toArray();
        foreach ($data['roles'] ?? [] as $i => $role) {
            unset($data['roles'][$i]['pivot']);
        }

        return $data;
    }
}
