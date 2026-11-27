<?php

namespace App\Services;

use App\Models\User;

class ContentAccess
{
    public static function allows(?User $user, string $permission, string $ability): bool
    {
        return $user && ! $user->suspended_at && $user->can($permission) && (! request()->is('api/*') || $user->tokenCan($ability));
    }

    public static function crossOwner(User $user): bool
    {
        return $user->is_admin || $user->hasRole('editor');
    }

    public static function scope($query, $type, ?User $user)
    {
        if ($type->has_ownership && $user && ! self::crossOwner($user)) {
            $query->where('user_id', $user->id);
        }

        return $query;
    }

    public static function owns($type, $item, ?User $user): bool
    {
        return $user && (! $type->has_ownership || self::crossOwner($user) || $item->user_id === $user->id);
    }

    public static function abilities(User $user): array
    {
        $abilities = [];
        foreach (['content:read' => ['view-content'], 'content:preview' => ['edit-content'], 'content:write' => ['create-content', 'edit-content'], 'content:delete' => ['delete-content'], 'content:publish' => ['publish-content']] as $ability => $permissions) {
            foreach ($permissions as $permission) {
                if ($user->can($permission)) {
                    $abilities[] = $ability;
                    break;
                }
            }
        }

        return $abilities;
    }
}
