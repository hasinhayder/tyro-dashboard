<?php

namespace HasinHayder\TyroDashboard\Http\Controllers;

use Illuminate\Support\Facades\Storage;
use HasinHayder\TyroDashboard\Support\MediaAccess;
use HasinHayder\Tyro\Support\TyroAudit;
use HasinHayder\TyroDashboard\Support\DashboardRoute;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;

class ProfileController extends BaseController {
    /**
     * Display the profile page.
     */
    public function index(Request $request) {
        $data = [];

        if ($this->passkeysAvailable()) {
            $user = $request->user();

            $data['passkeysAvailable'] = true;
            $data['passkeys'] = \Laravel\Passkeys\Passkey::query()
                ->where('user_id', $user->getAuthIdentifier())
                ->latest()
                ->get();
            $data['passkeyCdnUrl'] = config('tyro-login.passkeys.cdn_url', 'https://esm.sh/@laravel/passkeys');
        }

        return view('tyro-dashboard::profile.index', $this->getViewData($data));
    }

    /**
     * Update profile information.
     */
    public function update(Request $request) {
        $user = $request->user();
        $oldEmail = $user->email;

        // Users with media access pick a photo from the library; everyone else
        // uploads one here and cannot point the profile at a library path.
        $usesPicker = MediaAccess::allows($user);
        $acceptsUpload = ! $usesPicker
            && config('tyro-dashboard.features.profile_photo_upload')
            && method_exists($user, 'hasProfilePhotoColumn') && $user->hasProfilePhotoColumn();

        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email,'.$user->id],
            'use_gravatar' => ['boolean'],
        ];

        if ($usesPicker) {
            $rules['profile_photo_url'] = ['nullable', 'string', 'max:2048'];
        }

        if ($acceptsUpload) {
            $rules['profile_photo'] = [
                'nullable', 'file', 'image',
                'mimes:jpg,jpeg,png,gif,webp',
                'extensions:jpg,jpeg,png,gif,webp',
                'max:'.(int) config('tyro-dashboard.profile_photo.max_size', 10240),
            ];
        }

        $validated = $request->validate($rules);
        $photo = $validated['profile_photo'] ?? null;
        $previousPhoto = $user->profile_photo_path;

        if ($acceptsUpload && $request->boolean('remove_photo')) {
            $user->profile_photo_path = null;
        }

        if (method_exists($user, 'hasProfilePhotoColumn') && $user->hasProfilePhotoColumn()) {
            if (array_key_exists('profile_photo_url', $validated)) {
                $photoUrl = $validated['profile_photo_url'];
                if ($photoUrl) {
                    $appUrl = url('/');
                    if (str_starts_with($photoUrl, $appUrl)) {
                        $photoUrl = substr($photoUrl, strlen($appUrl));
                    }
                    $storageUrl = config('filesystems.disks.public.url', '/storage');
                    $storagePath = rtrim(parse_url($storageUrl, PHP_URL_PATH) ?: '/storage', '/');
                    if (str_starts_with($photoUrl, $storagePath)) {
                        $photoUrl = substr($photoUrl, strlen($storagePath));
                    }
                }
                $user->profile_photo_path = $photoUrl ?: null;
            }
        }

        if (method_exists($user, 'hasGravatarColumn') && $user->hasGravatarColumn()) {
            if (array_key_exists('use_gravatar', $validated)) {
                $user->use_gravatar = $validated['use_gravatar'];
            } else {
                $user->use_gravatar = false;
            }
        }

        $user->fill(collect($validated)->except(['profile_photo_url', 'profile_photo', 'use_gravatar'])->toArray());

        if ($user->isDirty('email')) {
            $user->email_verified_at = null;
        }

        $user->save();

        if ($photo) {
            $user->updateProfilePhoto($photo);

            // Gravatar would otherwise hide the photo that was just uploaded.
            if (method_exists($user, 'hasGravatarColumn') && $user->hasGravatarColumn() && $user->use_gravatar) {
                $user->forceFill(['use_gravatar' => false])->save();
            }
        }

        if ($acceptsUpload && $previousPhoto !== $user->profile_photo_path) {
            $this->deleteUploadedPhoto($previousPhoto);
        }

        if ($oldEmail !== $user->email) {
            $this->auditSafely('user.email_changed', $user, ['email' => $oldEmail], ['email' => $user->email]);
        }

        return redirect()
            ->route(DashboardRoute::name('profile'))
            ->with('success', 'Profile updated successfully.');
    }

    /**
     * Delete a replaced photo, but only a file directly inside the profile
     * photo directory. Media library files are never touched.
     */
    private function deleteUploadedPhoto(?string $path): void {
        $directory = trim((string) config('tyro-dashboard.profile_photo.directory', 'profile-photos'), '/');

        if ($path && $directory !== '' && preg_match('~^'.preg_quote($directory, '~').'/[A-Za-z0-9_-]+\.[A-Za-z0-9]+$~', $path)) {
            Storage::disk(config('tyro-dashboard.profile_photo.disk', 'public'))->delete($path);
        }
    }

    /**
     * Update password.
     */
    public function updatePassword(Request $request) {
        $validated = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        $request->user()->update([
            'password' => Hash::make($validated['password']),
        ]);

        return redirect()
            ->route(DashboardRoute::name('profile'))
            ->with('success', 'Password updated successfully.');
    }

    /**
     * Reset 2FA.
     */
    public function reset2FA(Request $request) {
        $user = $request->user();

        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ])->save();

        return redirect()
            ->route(DashboardRoute::name('profile'))
            ->with('success', 'Two-factor authentication has been reset.');
    }

    /**
     * Initiate 2FA setup from the profile page.
     */
    public function setup2FA(Request $request) {
        $user = Auth::user();

        if ($user->two_factor_secret || $user->two_factor_confirmed_at) {
            $user->forceFill([
                'two_factor_secret' => null,
                'two_factor_recovery_codes' => null,
                'two_factor_confirmed_at' => null,
            ])->save();
        }

        $cookieName = 'tyro_2fa_ignore_' . $user->id;

        $request->session()->put('url.intended', route(DashboardRoute::name('profile')));

        return redirect()->to(route('tyro-login.two-factor.setup'))
            ->withCookie(Cookie::forget($cookieName));
    }

    /**
     * Delete profile photo.
     */
    public function deletePhoto(Request $request) {
        $user = $request->user();
        $user->deleteProfilePhoto();

        return back()->with('success', 'Profile photo removed.');
    }

    /**
     * Delete another user's profile photo (Admin).
     */
    public function deleteUserPhoto(Request $request, $id) {
        $userModel = config('tyro-dashboard.user_model', 'App\Models\User');
        $user = $userModel::findOrFail($id);

        if (method_exists($user, 'deleteProfilePhoto')) {
            $user->deleteProfilePhoto();
        } else {
            if ($user->profile_photo_path) {
                $user->profile_photo_path = null;
                $user->save();
            }
        }

        return back()->with('success', "{$user->name}'s profile photo removed.");
    }

    /**
     * Delete one of the authenticated user's passkeys.
     *
     * The passkey is always scoped to the authenticated user, so a user can
     * only remove their own passkeys. Delegation goes through the package's
     * DeletePasskey action (which fires the PasskeyDeleted event) when present,
     * falling back to a plain model delete.
     */
    public function destroyPasskey(Request $request, string $id) {
        if (! $this->passkeysAvailable()) {
            abort(404);
        }

        $user = $request->user();

        $passkey = \Laravel\Passkeys\Passkey::query()
            ->where('user_id', $user->getAuthIdentifier())
            ->findOrFail($id);

        if (class_exists(\Laravel\Passkeys\Actions\DeletePasskey::class)) {
            app(\Laravel\Passkeys\Actions\DeletePasskey::class)($user, $passkey);
        } else {
            $passkey->delete();
        }

        return redirect()
            ->route(DashboardRoute::name('profile'))
            ->with('success', 'Passkey removed.');
    }

    /**
     * Rename one of the authenticated user's passkeys.
     *
     * The passkey is always scoped to the authenticated user, so a user can
     * only rename their own passkeys.
     */
    public function renamePasskey(Request $request, string $id) {
        if (! $this->passkeysAvailable()) {
            abort(404);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
        ]);

        $user = $request->user();

        $passkey = \Laravel\Passkeys\Passkey::query()
            ->where('user_id', $user->getAuthIdentifier())
            ->findOrFail($id);

        $oldName = $passkey->name;
        $passkey->name = $validated['name'];
        $passkey->save();

        $this->auditSafely('user.passkey_renamed', $passkey, ['name' => $oldName], ['name' => $passkey->name]);

        return redirect()
            ->route(DashboardRoute::name('profile'))
            ->with('success', 'Passkey renamed.');
    }

    /**
     * Determine whether the passkeys feature is enabled and its package present.
     */
    protected function passkeysAvailable(): bool {
        return config('tyro-login.passkeys.enabled', false)
            && class_exists(\Laravel\Passkeys\Passkeys::class);
    }

    /**
     * Write an audit entry without breaking profile actions.
     */
    protected function auditSafely(string $event, $auditable = null, ?array $oldValues = null, ?array $newValues = null): void {
        try {
            TyroAudit::log($event, $auditable, $oldValues, $newValues);
        } catch (\Throwable $e) {
            // Intentionally ignore audit failures for dashboard stability.
        }
    }
}
