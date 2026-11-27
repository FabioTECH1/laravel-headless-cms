<?php

namespace App\Services;

use App\Models\User;

class ContentAccess
{
    public static function allows(?User $user, string $permission, string $ability): bool
    {
        return $user && ! $user->suspended_at && $user->can($permission) && $user->tokenCan($ability);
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
