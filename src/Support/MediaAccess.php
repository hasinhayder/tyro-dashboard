<?php

namespace HasinHayder\TyroDashboard\Support;

/**
 * Who may use the media library. Every signed-in user by default; listing role
 * slugs in `tyro-dashboard.media.roles` restricts it to those roles and admins.
 */
class MediaAccess {
    public static function allows($user): bool {
        if (! $user) {
            return false;
        }

        $allowed = array_merge(
            config('tyro-dashboard.admin_roles', ['admin', 'super-admin']),
            config('tyro-dashboard.media.roles', ['*'])
        );

        if (in_array('*', $allowed, true)) {
            return true;
        }

        return method_exists($user, 'tyroRoleSlugs') && array_intersect($allowed, $user->tyroRoleSlugs()) !== [];
    }
}
