<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AdminAccess;
use App\Services\AdminAudit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class AdminEmployeeController extends Controller
{
    public function __construct(private AdminAudit $audit) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'search' => ['nullable', 'string', 'max:100'], 'admin_role' => ['nullable', Rule::in(AdminAccess::ROLES)],
            'status' => ['nullable', Rule::in(['active', 'inactive', 'all'])], 'per_page' => ['nullable', 'integer', 'between:1,100'],
        ]);
        $query = User::where('role', 'admin');
        if ($request->input('status') !== 'all') {
            $query->where('is_active', $request->input('status') !== 'inactive');
        }
        if ($request->filled('admin_role')) {
            $role = $request->input('admin_role');
            $query->where(function (Builder $query) use ($role): void {
                $query->where('admin_role', $role);
                if ($role === 'super_admin') {
                    $query->orWhereNull('admin_role');
                }
            });
        }
        if ($request->filled('search')) {
            $search = '%'.$request->string('search')->toString().'%';
            $query->where(fn (Builder $query) => $query->where('name', 'like', $search)->orWhere('email', 'like', $search));
        }
        $employees = $query->latest('id')->paginate($request->integer('per_page', 20));
        $employees->getCollection()->transform(fn (User $user): array => $this->present($user));

        return response()->json(['status' => 'success', 'data' => $employees, 'roles' => $this->roles()]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->normalizeRole($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'], 'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            'password' => ['required', 'string', Password::min(8)->mixedCase()->numbers()],
            'admin_role' => ['required', Rule::in(AdminAccess::ROLES)], 'is_active' => ['sometimes', 'boolean'],
        ]);
        $employee = DB::transaction(function () use ($request, $data): User {
            $employee = new User(['name' => $data['name'], 'email' => $data['email'], 'password' => $data['password']]);
            $employee->forceFill(['role' => 'admin', 'admin_role' => $data['admin_role'], 'is_active' => $data['is_active'] ?? true,
                'is_verified' => true, 'email_verified_at' => now()])->save();
            $this->audit->record($request->user(), 'employee.created', 'تمت إضافة مسؤول '.$employee->name, ['employee_id' => $employee->id, 'admin_role' => $employee->admin_role]);

            return $employee;
        });

        return response()->json(['status' => 'success', 'data' => $this->present($employee)], 201);
    }

    public function update(Request $request, User $employee): JsonResponse
    {
        abort_unless($employee->role === 'admin', 404);
        $this->normalizeRole($request);
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'email' => ['sometimes', 'required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($employee->id)],
            'password' => ['sometimes', 'required', 'string', Password::min(8)->mixedCase()->numbers()],
            'admin_role' => ['sometimes', 'required', Rule::in(AdminAccess::ROLES)], 'is_active' => ['sometimes', 'boolean'],
        ]);
        DB::transaction(function () use ($request, $employee, $data): void {
            $administrators = User::where('role', 'admin')->orderBy('id')->lockForUpdate()->get();
            $employee = $administrators->firstWhere('id', $employee->id);
            abort_unless($employee, 404);
            $demoting = isset($data['admin_role']) && $data['admin_role'] !== ($employee->admin_role ?? 'super_admin');
            $disabling = array_key_exists('is_active', $data) && ! $data['is_active'];
            abort_if($request->user()->id === $employee->id && ($demoting || $disabling), 409, 'You cannot disable or change your own administrative role.');
            if (($demoting || $disabling) && $employee->is_active && ($employee->admin_role ?? 'super_admin') === 'super_admin') {
                abort_unless($administrators->contains(fn (User $user): bool => $user->id !== $employee->id && $user->is_active && $user->is_verified && ($user->admin_role ?? 'super_admin') === 'super_admin'), 409, 'At least one active Super Admin is required.');
            }
            $employee->forceFill($data);
            if ($employee->isDirty(['password', 'email', 'admin_role', 'is_active'])) {
                $employee->revokeCredentials();
            }
            $employee->save();
            $this->audit->record($request->user(), 'employee.updated', 'تم تحديث مسؤول '.$employee->name, ['employee_id' => $employee->id]);
        });

        return response()->json(['status' => 'success', 'data' => $this->present($employee->fresh())]);
    }

    public function destroy(Request $request, User $employee): JsonResponse
    {
        $request->replace(['is_active' => false]);

        return $this->update($request, $employee);
    }

    private function normalizeRole(Request $request): void
    {
        if ($request->has('role') && ! $request->has('admin_role')) {
            $request->merge(['admin_role' => $request->input('role')]);
        }
    }

    /** @return array<string, mixed> */
    private function present(User $user): array
    {
        return array_merge($user->only(['id', 'name', 'email', 'is_active', 'last_login_at', 'created_at']), [
            'role' => 'admin', 'admin_role' => $user->admin_role ?? 'super_admin', 'permissions' => $user->adminPermissions(),
        ]);
    }

    /** @return list<array{value: string, label: string, permissions: list<string>}> */
    private function roles(): array
    {
        return [
            ['value' => 'super_admin', 'label' => 'Super Admin', 'permissions' => AdminAccess::permissions('super_admin')],
            ['value' => 'support', 'label' => 'Support Team', 'permissions' => AdminAccess::permissions('support')],
            ['value' => 'reviewer', 'label' => 'Reviewer', 'permissions' => AdminAccess::permissions('reviewer')],
        ];
    }
}
