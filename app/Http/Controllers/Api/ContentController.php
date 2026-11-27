<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ContentIndexRequest;
use App\Http\Requests\ContentRequest;
use App\Http\Resources\DynamicContentResource;
use App\Models\ContentType;
use App\Models\DynamicEntity;
use App\Services\QueryBuilderService;
use Illuminate\Http\Request;

class ContentController extends Controller
{
    public function __construct(private QueryBuilderService $queryBuilder) {}

    public function index(ContentIndexRequest $request, string $slug)
    {
        $validated = $request->validated();
        $contentType = ContentType::where('slug', $slug)->firstOrFail();

        $this->authorizeRead($contentType, $request);

        $entity = (new DynamicEntity)->bind($slug);

        $query = $entity->newQuery();

        if ($contentType->is_localized) {
            $locale = $request->query('locale', 'en');
            $query->where('locale', $locale);
        }

        $query = $this->queryBuilder->apply($query, $validated);

        if ($contentType->is_single) {
            $item = $query->first();

            if (! $item) {
                return response()->json(['data' => null]);
            }

            return new DynamicContentResource($item);
        }

        $perPage = $validated['per_page'] ?? 10;
        $query = $query->paginate($perPage);

        return response()->json([
            'data' => DynamicContentResource::collection($query->items())->resolve(),
            'pagination' => [
                'current_page' => $query->currentPage(),
                'total_pages' => $query->lastPage(),
                'total_items' => $query->total(),
                'per_page' => $query->perPage(),
            ],
        ]);
    }

    public function store(ContentRequest $request, string $slug)
    {
        $contentType = ContentType::where('slug', $slug)->with('fields')->firstOrFail();

        $attributes = $request->validated();
        $relations = [];

        foreach ($contentType->fields as $field) {
            if ($field->type === 'relation' && ($field->settings['multiple'] ?? false)) {
                if (array_key_exists($field->name, $attributes)) {
                    $relations[$field->name] = $attributes[$field->name];
                    unset($attributes[$field->name]);
                }
            }
        }

        if (isset($attributes['status'])) {
            if ($attributes['status'] === 'published' && empty($attributes['published_at'])) {
                $attributes['published_at'] = now();
            } elseif ($attributes['status'] === 'draft') {
                $attributes['published_at'] = null;
            }
            unset($attributes['status']);
        }

        if ($contentType->has_ownership) {
            $attributes['user_id'] = $request->user()->id;
        }

        if ($contentType->is_localized) {
            $attributes['locale'] = $attributes['locale'] ?? 'en';
        }

        $entity = (new DynamicEntity)->bind($slug);

        $item = \App\Services\ContentWriter::create($contentType, $entity, $attributes, $relations);

        return (new DynamicContentResource($item))
            ->response($request)
            ->setStatusCode(201);
    }

    public function show(ContentIndexRequest $request, string $slug, string $id)
    {
        $contentType = ContentType::where('slug', $slug)->firstOrFail();

        $this->authorizeRead($contentType, $request);

        $entity = (new DynamicEntity)->bind($slug);

        $query = $entity->newQuery();

        if ($contentType->is_localized) {
            if ($request->has('locale')) {
                $query->where('locale', $request->query('locale'));
            }
        }

        $this->queryBuilder->apply($query, $request->validated());

        $item = $query->findOrFail($id);

        return new DynamicContentResource($item);
    }

    public function update(ContentRequest $request, string $slug, string $id)
    {
        $contentType = ContentType::where('slug', $slug)->with('fields')->firstOrFail();
        $entity = (new DynamicEntity)->bind($slug);

        $item = $entity->findOrFail($id);

        // Enforce ownership if enabled
        if ($contentType->has_ownership) {
            $user = $request->user();
            abort_unless($user, 401, 'Authentication required.');

            $isOwner = $item->user_id === $user->id;
            $isAdmin = $user->is_admin;

            abort_unless($isOwner || $isAdmin, 403, 'You do not have permission to update this content.');
        }

        $attributes = $request->validated();
        $relations = [];

        foreach ($contentType->fields as $field) {
            if ($field->type === 'relation' && ($field->settings['multiple'] ?? false)) {
                if (array_key_exists($field->name, $attributes)) {
                    $relations[$field->name] = $attributes[$field->name];
                    unset($attributes[$field->name]);
                }
            }
        }

        // Handle status -> published_at mapping
        if (isset($attributes['status'])) {
            if ($attributes['status'] === 'published') {
                if (empty($attributes['published_at']) && is_null($item->published_at)) {
                    $attributes['published_at'] = now();
                }
            } elseif ($attributes['status'] === 'draft') {
                $attributes['published_at'] = null;
            }
            unset($attributes['status']);
        }

        // Prevent changing user_id
        unset($attributes['user_id']);

        \App\Services\ContentWriter::update($item, $attributes, $relations);

        return new DynamicContentResource($item);
    }

    public function destroy(Request $request, string $slug, string $id)
    {
        abort_unless(\App\Services\ContentAccess::allows($request->user(), 'delete-content', 'content:delete'), 403);
        $contentType = ContentType::where('slug', $slug)->firstOrFail();
        $entity = (new DynamicEntity)->bind($slug);

        $item = $entity->findOrFail($id);

        // Enforce ownership if enabled
        if ($contentType->has_ownership) {
            $user = $request->user();
            abort_unless($user, 401, 'Authentication required.');

            $isOwner = $item->user_id === $user->id;
            $isAdmin = $user->is_admin;

            abort_unless($isOwner || $isAdmin, 403, 'You do not have permission to delete this content.');
        }

        $item->delete();

        return response()->noContent();
    }

    private function authorizeRead(ContentType $type, Request $request): void
    {
        $user = auth('sanctum')->user();
        abort_if($type->is_component, 404);
        if (! $type->is_public) {
            abort_unless($user, 401, 'Unauthenticated.');
            abort_unless(\App\Services\ContentAccess::allows($user, 'view-content', 'content:read'), 403);
        }
        if ($request->query('status') === 'draft') {
            abort_unless(\App\Services\ContentAccess::allows($user, 'edit-content', 'content:preview'), 403);
        }
    }
}
