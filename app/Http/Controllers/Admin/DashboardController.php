<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ContentType;
use App\Models\MediaFile;
use App\Models\User;
use Inertia\Inertia;

class DashboardController extends Controller
{
    public function index()
    {
        $user = auth()->user();
        $stats = [];
        if ($user->can('view-content')) {
            $stats['content_breakdown'] = ContentType::where('is_component', false)->get()->map(function ($type) use ($user) {
                $query = (new \App\Models\DynamicEntity)->bind($type->slug)->newQuery();
                \App\Services\ContentAccess::scope($query, $type, $user);

                return ['name' => $type->name, 'slug' => $type->slug, 'count' => $query->count(), 'url' => route('admin.content.index', $type->slug)];
            });
        }
        if ($user->can('view-users')) {
            $stats['users'] = User::count();
        }
        if ($user->can('view-schema')) {
            $stats['schemas'] = ContentType::where('is_component', false)->count();
        }
        if ($user->can('view-media')) {
            $stats['media_count'] = MediaFile::count();
            $stats['media_size'] = $this->formatSize(MediaFile::sum('size'));
        }
        if ($user->isPrivilegedAdmin()) {
            $stats['php_version'] = phpversion();
            $stats['laravel_version'] = app()->version();
        }

        return Inertia::render('Admin/Dashboard', ['stats' => $stats]);
    }

    private function formatSize($bytes)
    {
        if ($bytes >= 1073741824) {
            return number_format($bytes / 1073741824, 2).' GB';
        } elseif ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 2).' MB';
        } elseif ($bytes >= 1024) {
            return number_format($bytes / 1024, 2).' KB';
        } elseif ($bytes > 1) {
            return $bytes.' bytes';
        } elseif ($bytes == 1) {
            return $bytes.' byte';
        } else {
            return '0 bytes';
        }
    }
}
