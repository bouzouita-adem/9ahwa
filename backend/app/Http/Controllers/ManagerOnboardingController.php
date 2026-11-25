<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\FinancialAudit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

final class ManagerOnboardingController extends Controller
{
    public function invitations(Request $request)
    {
        [$restaurant] = $this->owner($request);
        $rows = DB::table('manager_invitations as i')
            ->join('users as u', 'u.id', '=', 'i.user_id')
            ->where('i.restaurant_id', $restaurant)
            ->orderByDesc('i.id')
            ->get(['i.id', 'i.user_id', 'u.name', 'u.email', 'i.expires_at', 'i.accepted_at', 'i.revoked_at', 'i.created_at']);

        return $rows->map(function ($invite) {
            $invite->status = $invite->revoked_at ? 'revoked'
                : ($invite->accepted_at ? 'accepted'
                    : (now()->greaterThanOrEqualTo($invite->expires_at) ? 'expired' : 'pending'));
            return $invite;
        });
    }

    public function createInvitation(Request $request)
    {
        [$restaurant] = $this->owner($request);
        $data = $request->validate([
            'name' => 'required|string|max:100',
            'email' => 'required|email|max:255',
            'current_password' => 'required|string|max:255',
        ]);
        $token = Str::random(64);
        $expires = now()->addHours(48);

        $result = DB::transaction(function () use ($restaurant, $request, $data, $token, $expires) {
            $tenant = DB::table('restaurants')->where('id', $restaurant)->lockForUpdate()->first();
            abort_unless($tenant && $tenant->active, 403);
            $owner = User::query()->where('restaurant_id', $restaurant)->lockForUpdate()->find($request->user()->id);
            abort_unless($owner && $owner->is_active && $owner->role === 'owner'
                && Hash::check($data['current_password'], $owner->password), 403,
                'Réauthentification propriétaire invalide.');

            $existingManager = User::query()->where('email', $data['email'])->lockForUpdate()->first();
            if ($existingManager) {
                $reusable = (int) $existingManager->restaurant_id === $restaurant
                    && $existingManager->role === 'manager' && !$existingManager->is_active
                    && !DB::table('manager_invitations')->where('user_id', $existingManager->id)
                        ->whereNotNull('accepted_at')->exists();
                abort_unless($reusable, 422, 'Cette adresse appartient déjà à un compte actif ou à un autre rôle.');
                DB::table('manager_invitations')->where('restaurant_id', $restaurant)
                    ->where('user_id', $existingManager->id)->whereNull('accepted_at')->whereNull('revoked_at')
                    ->update(['revoked_at' => now(), 'updated_at' => now()]);
                $existingManager->name = $data['name'];
                $existingManager->save();
                $userId = (int) $existingManager->id;
            } else {
                $userId = DB::table('users')->insertGetId([
                    'restaurant_id' => $restaurant, 'name' => $data['name'], 'email' => $data['email'],
                    'password' => Hash::make(Str::random(80)), 'role' => 'manager', 'is_active' => false,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            $invitationId = DB::table('manager_invitations')->insertGetId([
                'restaurant_id' => $restaurant, 'invited_by' => $owner->id, 'user_id' => $userId,
                'token_hash' => hash('sha256', $token), 'expires_at' => $expires,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            FinancialAudit::record($restaurant, $owner, 'manager_invitation_created', 'manager_invitation',
                $invitationId, details: ['invitation_id' => $invitationId, 'manager_user_id' => $userId,
                    'expires_at' => $expires->toIso8601String()]);

            return ['id' => $invitationId, 'user_id' => $userId];
        });

        // This is the only response containing the raw token. The UI uses it in a URL fragment.
        return response()->json($result + ['invitation_token' => $token,
            'expires_at' => $expires->toIso8601String()], 201);
    }

    public function acceptInvitation(Request $request)
    {
        $data = $request->validate([
            'token' => 'required|string|size:64',
            'password' => ['required', 'string', 'min:12', 'max:128', function ($attribute, $value, $fail) {
                if (str_contains($value, "\0") || (Hash::getDefaultDriver() === 'bcrypt' && strlen($value) > 72)) {
                    $fail('Le mot de passe ne peut pas être utilisé avec la configuration actuelle.');
                }
            }],
            'approval_pin' => 'required|digits:6',
        ]);
        $tokenHash = hash('sha256', $data['token']);
        $invite = DB::table('manager_invitations')->where('token_hash', $tokenHash)->first();
        abort_unless($invite, 404, 'Invitation invalide ou expirée.');

        DB::transaction(function () use ($invite, $tokenHash, $data) {
            $tenant = DB::table('restaurants')->where('id', $invite->restaurant_id)->lockForUpdate()->first();
            abort_unless($tenant && $tenant->active, 404, 'Invitation invalide ou expirée.');
            $lockedInvite = DB::table('manager_invitations')->where('id', $invite->id)
                ->where('restaurant_id', $invite->restaurant_id)->lockForUpdate()->first();
            abort_unless($lockedInvite && hash_equals($lockedInvite->token_hash, $tokenHash)
                && !$lockedInvite->accepted_at && !$lockedInvite->revoked_at
                && now()->lt($lockedInvite->expires_at), 404, 'Invitation invalide ou expirée.');
            $manager = User::query()->where('restaurant_id', $invite->restaurant_id)
                ->where('role', 'manager')->lockForUpdate()->find($invite->user_id);
            abort_unless($manager && !$manager->is_active && !$manager->approval_pin_hash, 404,
                'Invitation invalide ou expirée.');

            $manager->password = Hash::make($data['password']);
            $manager->approval_pin_hash = Hash::make($data['approval_pin']);
            $manager->is_active = true;
            $manager->save();
            DB::table('manager_invitations')->where('id', $lockedInvite->id)->update([
                'accepted_at' => now(), 'updated_at' => now(),
            ]);
            FinancialAudit::record((int) $invite->restaurant_id, $manager,
                'manager_invitation_accepted', 'user', (int) $manager->id,
                details: ['manager_user_id' => (int) $manager->id]);
            FinancialAudit::record((int) $invite->restaurant_id, $manager,
                'manager_activated', 'user', (int) $manager->id,
                details: ['manager_user_id' => (int) $manager->id]);
            FinancialAudit::record((int) $invite->restaurant_id, $manager, 'approval_pin_set',
                'user', (int) $manager->id, details: ['user_id' => (int) $manager->id]);
        });

        return response()->json(['accepted' => true]);
    }

    public function readiness(Request $request)
    {
        [$restaurant] = $this->owner($request);
        $eligible = DB::table('manager_invitations as i')->join('users as u', function ($join) {
            $join->on('u.id', '=', 'i.user_id')->on('u.restaurant_id', '=', 'i.restaurant_id');
        })->where('i.restaurant_id', $restaurant)->whereNotNull('i.accepted_at')
            ->whereNull('i.revoked_at')->where('u.role', 'manager')->where('u.is_active', true)
            ->whereNotNull('u.approval_pin_hash')->distinct('u.id')->count('u.id');
        return ['active' => (bool) DB::table('restaurants')->where('id', $restaurant)->value('pack05_financial_active'),
            'eligible_manager_count' => $eligible];
    }

    public function activate(Request $request)
    {
        [$restaurant] = $this->owner($request);
        $data = $request->validate(['current_password' => 'required|string|max:255']);

        $activated = DB::transaction(function () use ($restaurant, $request, $data) {
            $tenant = DB::table('restaurants')->where('id', $restaurant)->lockForUpdate()->first();
            abort_unless($tenant && $tenant->active, 403);
            $owner = User::query()->where('restaurant_id', $restaurant)->lockForUpdate()->find($request->user()->id);
            abort_unless($owner && $owner->is_active && $owner->role === 'owner'
                && Hash::check($data['current_password'], $owner->password), 403,
                'Réauthentification propriétaire invalide.');
            if ($tenant->pack05_financial_active) return false;

            $eligible = DB::table('manager_invitations as i')->join('users as u', function ($join) {
                $join->on('u.id', '=', 'i.user_id')->on('u.restaurant_id', '=', 'i.restaurant_id');
            })->where('i.restaurant_id', $restaurant)->whereNotNull('i.accepted_at')
                ->whereNull('i.revoked_at')->where('u.role', 'manager')->where('u.is_active', true)
                ->whereNotNull('u.approval_pin_hash')->lockForUpdate()->exists();
            abort_unless($eligible, 422, 'Invitez un manager et faites-lui activer son compte avec un PIN avant Pack 05.');
            DB::table('restaurants')->where('id', $restaurant)->update([
                'pack05_financial_active' => true, 'updated_at' => now(),
            ]);
            FinancialAudit::record($restaurant, $owner, 'pack05_financial_activated', 'restaurant',
                $restaurant, details: ['restaurant_id' => $restaurant]);
            return true;
        });

        return ['active' => true, 'already_active' => !$activated];
    }

    private function owner(Request $request): array
    {
        $user = $request->user();
        abort_unless($user && $user->restaurant_id && $user->is_active && $user->tokenCan('business')
            && $user->role === 'owner', 403);
        $restaurant = (int) $user->restaurant_id;
        abort_unless(DB::table('restaurants')->where('id', $restaurant)->where('active', true)->exists(), 403);
        return [$restaurant, $user];
    }
}
