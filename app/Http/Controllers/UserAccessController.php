<?php

namespace App\Http\Controllers;

use App\Models\Role;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\PermissionService;
use App\Support\Permissions\Catalog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Owner-only: which roles a staff member has, plus their personal allow/deny. */
class UserAccessController extends Controller
{
    public function __construct(private PermissionService $permissions, private ActivityLogger $logger) {}

    /** Roles only the Owner gives or takes: Owner and Manager. */
    private const OWNER_ONLY_ROLES = [Role::OWNER, 'manager'];

    /**
     * Someone who is not the Owner (a manager with staff.roles) gives and takes the other roles only, never their own,
     * and never an Owner's or a manager's. Making or changing roles and custom access stay with the Owner.
     */
    private function limitedTo(Request $request, User $user, ?Role $role = null): void
    {
        $actor = $request->user();
        if ($actor->isOwner()) {
            return;
        }
        abort_if($user->is($actor), 403, __('Your own roles are changed by the Super Admin.'));
        abort_if($user->isOwner() || $user->roles()->whereIn('system_key', self::OWNER_ONLY_ROLES)->exists(), 403, __('Only the Super Admin changes a Super Admin\'s or a manager\'s roles.'));
        if ($role && in_array($role->system_key, self::OWNER_ONLY_ROLES, true)) {
            abort(403, __('Only the Super Admin gives or takes the :r role.', ['r' => $role->name]));
        }
    }

    public function edit(Request $request, User $user): View
    {
        $this->limitedTo($request, $user);
        $full = $request->user()->isOwner();
        $assignments = DB::table('user_roles as ur')
            ->join('roles as r', 'r.id', '=', 'ur.role_id')
            ->leftJoin('users as by', 'by.id', '=', 'ur.assigned_by')
            ->where('ur.user_id', $user->id)
            ->whereNull('r.deleted_at')
            ->orderBy('r.name')
            ->get(['ur.id', 'r.name', 'r.system_key', 'ur.starts_at', 'ur.expires_at', 'ur.reason', 'by.name as by_name']);

        $overrides = DB::table('user_permissions as up')
            ->join('permissions as p', 'p.id', '=', 'up.permission_id')
            ->leftJoin('users as by', 'by.id', '=', 'up.granted_by')
            ->where('up.user_id', $user->id)
            ->orderBy('p.sort_order')
            ->get(['up.id', 'p.key', 'up.effect', 'up.data_scope', 'up.starts_at', 'up.expires_at', 'up.reason', 'by.name as by_name']);

        $map = $this->permissions->for($user);

        return view('users.access', [
            'user' => $user,
            'assignments' => $assignments,
            'overrides' => $overrides,
            'roleOptions' => Role::orderBy('name')->when(! $full, fn ($q) => $q->where(fn ($w) => $w->whereNull('system_key')->orWhereNotIn('system_key', self::OWNER_ONLY_ROLES)))->pluck('name', 'id')->all(),
            'full' => $full,
            'permissionOptions' => Catalog::options(),
            'modules' => Catalog::modules(),
            'map' => $map,
            'maskFields' => Catalog::maskFields(),
        ]);
    }

    public function storeRole(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate([
            'role_id' => ['required', Rule::exists('roles', 'id')->whereNull('deleted_at')],
            'starts_at' => ['nullable', 'date'],
            'expires_at' => ['nullable', 'date', 'after:now', 'after:starts_at'],
            'reason' => [Rule::requiredIf(fn () => $request->filled('expires_at')), 'nullable', 'string', 'max:255'],
        ], ['reason.required' => __('Give a reason for temporary access.')]);

        $this->limitedTo($request, $user, Role::find($data['role_id']));
        // The same role twice is one role shown twice: refused while the first one has not ended.
        $has = DB::table('user_roles')->where('user_id', $user->id)->where('role_id', $data['role_id'])
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->exists();
        if ($has) {
            return back()->withInput()->withErrors(['role_id' => __(':name already has this role.', ['name' => $user->name])]);
        }
        $row = [
            'user_id' => $user->id,
            'role_id' => (int) $data['role_id'],
            'starts_at' => $data['starts_at'] ?? null,
            'expires_at' => $data['expires_at'] ?? null,
            'reason' => $data['reason'] ?? null,
            'assigned_by' => $request->user()->id,
        ];
        DB::table('user_roles')->insert($row + ['created_at' => now(), 'updated_at' => now()]);
        $this->permissions->bump();
        $this->logger->log('user.role_given', $user, null, $row + ['role' => Role::find($row['role_id'])?->name]);

        return back()->with('success', __('Role given to :name.', ['name' => $user->name]));
    }

    public function destroyRole(Request $request, User $user, int $assignment): RedirectResponse
    {
        $row = DB::table('user_roles as ur')->join('roles as r', 'r.id', '=', 'ur.role_id')
            ->where('ur.id', $assignment)->where('ur.user_id', $user->id)
            ->first(['ur.id', 'r.system_key', 'r.name', 'ur.role_id', 'ur.starts_at', 'ur.expires_at', 'ur.reason']);
        abort_unless($row, 404);
        $this->limitedTo($request, $user, Role::find($row->role_id));

        // Never leave the system without an Owner.
        if ($row->system_key === Role::OWNER && $this->activeOwnerCount() <= 1) {
            return back()->with('error', __('This is the last Super Admin. Give someone else the Super Admin role first.'));
        }

        DB::table('user_roles')->where('id', $row->id)->delete();
        $this->permissions->bump();
        $this->logger->log('user.role_removed', $user, (array) $row);

        return back()->with('success', __('Role removed.'));
    }

    public function storeOverride(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate([
            'permission' => ['required', Rule::in(Catalog::keys())],
            'effect' => ['required', Rule::in(['allow', 'deny'])],
            'data_scope' => ['nullable', Rule::in(['own', 'all'])],
            'starts_at' => ['nullable', 'date'],
            'expires_at' => ['nullable', 'date', 'after:now', 'after:starts_at'],
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $row = [
            'user_id' => $user->id,
            'permission_id' => DB::table('permissions')->where('key', $data['permission'])->value('id'),
            'effect' => $data['effect'],
            'data_scope' => $data['effect'] === 'allow' ? ($data['data_scope'] ?? 'all') : null,
            'starts_at' => $data['starts_at'] ?? null,
            'expires_at' => $data['expires_at'] ?? null,
            'reason' => $data['reason'],
            'granted_by' => $request->user()->id,
        ];
        DB::table('user_permissions')->insert($row + ['created_at' => now(), 'updated_at' => now()]);
        $this->permissions->bump();
        $this->logger->log('user.access_'.$data['effect'], $user, null, $row + ['permission' => $data['permission']]);

        return back()->with('success', $data['effect'] === 'allow' ? __('Access allowed.') : __('Access denied.'));
    }

    public function destroyOverride(User $user, int $override): RedirectResponse
    {
        $row = DB::table('user_permissions as up')->join('permissions as p', 'p.id', '=', 'up.permission_id')
            ->where('up.id', $override)->where('up.user_id', $user->id)
            ->first(['up.id', 'p.key as permission', 'up.effect', 'up.data_scope', 'up.expires_at', 'up.reason']);
        abort_unless($row, 404);

        DB::table('user_permissions')->where('id', $row->id)->delete();
        $this->permissions->bump();
        $this->logger->log('user.access_removed', $user, (array) $row);

        return back()->with('success', __('Custom access removed.'));
    }

    private function activeOwnerCount(): int
    {
        return DB::table('user_roles as ur')
            ->join('roles as r', 'r.id', '=', 'ur.role_id')
            ->join('users as u', 'u.id', '=', 'ur.user_id')
            ->where('r.system_key', Role::OWNER)
            ->where('u.is_active', true)
            ->where(fn ($q) => $q->whereNull('ur.expires_at')->orWhere('ur.expires_at', '>', now()))
            ->distinct()->count('ur.user_id');
    }
}
