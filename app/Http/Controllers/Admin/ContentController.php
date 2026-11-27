<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\ContentRequest;
use App\Models\ContentType;
use App\Models\DynamicEntity;
use App\Services\ContentAccess;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class ContentController extends Controller
{
    public function index(string $slug)
    {
        $contentType = ContentType::where('slug', $slug)->with('fields')->firstOrFail();

        if ($contentType->is_component) {
            abort(404);
        }

        $entity = (new DynamicEntity)->bind($slug);

        $locale = request()->validate(['locale' => ['sometimes', 'required', 'string', 'max:20', 'regex:/^[a-zA-Z]{2,3}(?:[-_][a-zA-Z0-9]{2,8})*$/D']])['locale'] ?? 'en';
        if ($contentType->is_single) {
            $existing = $entity->first();
            if ($existing && ContentAccess::owns($contentType, $existing, auth()->user()) && auth()->user()->can('edit-content')) {
                return redirect()->route('admin.content.edit', ['slug' => $slug, 'id' => $existing->id, ...($contentType->is_localized ? ['locale' => $locale] : [])]);
            }
            if (! $existing && auth()->user()->can('create-content')) {
                return redirect()->route('admin.content.create', ['slug' => $slug, ...($contentType->is_localized ? ['locale' => $locale] : [])]);
            }
        }

        $with = [];
        foreach ($contentType->fields as $field) {
            if ($field->type === 'media') {
                $with[] = $field->name;
            }
        }

        // MVP: Simple pagination, latest first
        // Explicitly set 'from' to ensure pagination count query uses the correct table
        $query = $entity->from($entity->getTable())->with($with)->latest();

        if ($contentType->is_localized) {
            $locale = request('locale', 'en');
            $query->where('locale', $locale);
        }

        ContentAccess::scope($query, $contentType, auth()->user());
        $items = $query->paginate(10)->withQueryString();
        $this->summarizeRelations($contentType, $items->getCollection());
        $items->getCollection()->each(function ($item) use ($contentType) {
            $item->setAttribute('capabilities', [
                'edit' => auth()->user()->can('edit-content') && ContentAccess::owns($contentType, $item, auth()->user()),
                'delete' => auth()->user()->can('delete-content') && ContentAccess::owns($contentType, $item, auth()->user()),
            ]);
        });

        return Inertia::render('Content/Index', [
            'contentType' => $contentType,
            'items' => $items,
            'currentLocale' => $locale,
            'canCreate' => auth()->user()->can('create-content') && (! $contentType->is_single || ! (new DynamicEntity)->bind($slug)->exists()),
        ]);
    }

    public function create(string $slug)
    {
        request()->validate(['locale' => ['sometimes', 'required', 'string', 'max:20', 'regex:/^[a-zA-Z]{2,3}(?:[-_][a-zA-Z0-9]{2,8})*$/D']]);
        $contentType = ContentType::where('slug', $slug)->with('fields')->firstOrFail();

        if ($contentType->is_component) {
            abort(404);
        }

        if ($contentType->is_single) {
            $entity = (new DynamicEntity)->bind($slug);
            $existing = $entity->first();
            if ($existing) {
                abort_unless(auth()->user()->can('edit-content') && ContentAccess::owns($contentType, $existing, auth()->user()), 403);

                return redirect()->route('admin.content.edit', ['slug' => $slug, 'id' => $existing->id]);
            }
        }

        $options = $this->getRelationOptions($contentType);

        return Inertia::render('Content/Form', [
            'contentType' => $contentType,
            'options' => $options,
            'components' => $this->getComponents($contentType),
            'currentLocale' => request('locale', 'en'),
        ]);
    }

    public function store(ContentRequest $request, string $slug)
    {
        $contentType = ContentType::where('slug', $slug)->with('fields')->firstOrFail();

        if ($contentType->is_component) {
            abort(404);
        }

        $entity = (new DynamicEntity)->bind($slug);

        if ($contentType->is_single && $entity->count() > 0) {
            abort(400, 'Single type already exists.');
        }

        $attributes = $request->validated();
        if (isset($attributes['status'])) {
            $attributes['published_at'] = $attributes['status'] === 'published'
                ? ($attributes['published_at'] ?? now()) : null;
        }
        unset($attributes['status'], $attributes['user_id']);
        $relations = [];

        foreach ($contentType->fields as $field) {
            if ($field->type === 'relation' && ($field->settings['multiple'] ?? false)) {
                if (array_key_exists($field->name, $attributes)) {
                    $relations[$field->name] = $attributes[$field->name];
                    unset($attributes[$field->name]);
                }
            }
        }

        if ($contentType->is_localized) {
            $attributes['locale'] = $attributes['locale'] ?? 'en';
        }

        // Auto-assign owner
        if ($contentType->has_ownership) {
            $attributes['user_id'] = Auth::id();
        }

        $item = \App\Services\ContentWriter::create($contentType, $entity, $attributes, $relations);

        return redirect()->route('admin.content.index', ['slug' => $slug, ...($contentType->is_localized ? ['locale' => $item->locale] : [])])->with('success', 'Content created successfully.');
    }

    public function edit(string $slug, string $id)
    {
        $contentType = ContentType::where('slug', $slug)->with('fields')->firstOrFail();

        if ($contentType->is_component) {
            abort(404);
        }

        $entity = (new DynamicEntity)->bind($slug);

        $with = [];
        foreach ($contentType->fields as $field) {
            if ($field->type === 'media') {
                $with[] = $field->name;
            }
            if ($field->type === 'relation' && ($field->settings['multiple'] ?? false)) {
                $with[] = $field->name;
            }
        }

        if (! empty($with)) {
            $entity = $entity->from($entity->getTable())->with($with);
        }

        $item = $entity->findOrFail($id);

        $this->authorizeOwnership($contentType, $item);

        $options = $this->getRelationOptions($contentType);
        foreach ($contentType->fields->where('type', 'relation') as $field) {
            if ($field->settings['multiple'] ?? false) {
                $item->setRelation($field->name, $item->getRelation($field->name)->whereIn('id', collect($options[$field->name] ?? [])->pluck('id'))->values());
            }
        }

        return Inertia::render('Content/Form', [
            'contentType' => $contentType,
            'item' => $item,
            'options' => $options,
            'components' => $this->getComponents($contentType),
            'currentLocale' => request('locale', 'en'),
        ]);
    }

    public function update(ContentRequest $request, string $slug, string $id)
    {
        $contentType = ContentType::where('slug', $slug)->firstOrFail();

        if ($contentType->is_component) {
            abort(404);
        }

        $entity = (new DynamicEntity)->bind($slug);

        $item = $entity->findOrFail($id);

        $this->authorizeOwnership($contentType, $item);

        $attributes = $request->validated();
        if (isset($attributes['status'])) {
            $attributes['published_at'] = $attributes['status'] === 'published'
                ? ($attributes['published_at'] ?? now()) : null;
        }
        unset($attributes['status'], $attributes['user_id']);
        $relations = [];

        foreach ($contentType->fields as $field) {
            if ($field->type === 'relation' && ($field->settings['multiple'] ?? false)) {
                if (array_key_exists($field->name, $attributes)) {
                    $relations[$field->name] = $attributes[$field->name];
                    unset($attributes[$field->name]);
                }
            }
        }

        \App\Services\ContentWriter::update($item, $attributes, $relations);

        if ($contentType->is_single) {
            return redirect()->back()->with('success', 'Content updated successfully.');
        }

        return redirect()->route('admin.content.index', ['slug' => $slug, ...($contentType->is_localized ? ['locale' => $item->locale] : [])])->with('success', 'Content updated successfully.');
    }

    public function destroy(string $slug, string $id)
    {
        $contentType = ContentType::where('slug', $slug)->firstOrFail();

        if ($contentType->is_component) {
            abort(404);
        }

        $entity = (new DynamicEntity)->bind($slug);

        $item = $entity->findOrFail($id);

        $this->authorizeOwnership($contentType, $item);

        $item->delete();

        return redirect()->route('admin.content.index', ['slug' => $slug, ...($contentType->is_localized ? ['locale' => $item->locale] : [])])->with('success', 'Content deleted successfully.');
    }

    protected function getRelationOptions(ContentType $contentType): array
    {
        $options = [];

        foreach ($contentType->fields as $field) {
            if ($field->type === 'relation' && ! empty($field->settings['related_content_type_id'])) {
                $relatedType = ContentType::with('fields')->find($field->settings['related_content_type_id']);

                if ($relatedType && ! $relatedType->is_component && auth()->user()->can('view-content')) {
                    $relatedEntity = (new DynamicEntity)->bind($relatedType->slug);

                    // Find a suitable label field (first text field or ID)
                    $labelField = $relatedType->fields->firstWhere('type', 'text')?->name ?? 'id';

                    ContentAccess::scope($relatedEntity = $relatedEntity->newQuery(), $relatedType, auth()->user());
                    $options[$field->name] = $relatedEntity->select('id', "$labelField as label")->get();
                }
            }
        }

        return $options;
    }

    protected function getComponents(ContentType $type)
    {
        $found = collect();
        $pending = [$type];
        while ($current = array_shift($pending)) {
            foreach ($current->fields as $field) {
                $ids = $field->type === 'component' ? [$field->settings['related_content_type_id'] ?? null] : ($field->type === 'dynamic_zone' ? ($field->settings['allowed_component_ids'] ?? []) : []);
                foreach ($ids as $id) {
                    if ($id && ! $found->has($id)) {
                        $component = ContentType::where('is_component', true)->with('fields')->find($id);
                        if ($component) {
                            $found->put($id, $component);
                            $pending[] = $component;
                        }
                    }
                }
            }
        }

        return $found->values();
    }

    protected function authorizeOwnership(ContentType $contentType, $item)
    {
        abort_unless(ContentAccess::owns($contentType, $item, auth()->user()), 403);
    }

    protected function summarizeRelations(ContentType $type, $items): void
    {
        foreach ($type->fields->where('type', 'relation') as $field) {
            $target = ContentType::with('fields')->find($field->settings['related_content_type_id'] ?? null);
            if (! $target || $target->is_component) {
                continue;
            }
            $query = (new DynamicEntity)->bind($target->slug)->newQuery();
            ContentAccess::scope($query, $target, auth()->user());
            $label = $target->fields->firstWhere('type', 'text')?->name ?? 'id';
            if ($field->settings['multiple'] ?? false) {
                // One grouped count query per field; no collection hydration.
                foreach ($items as $item) {
                    $item->setAttribute($field->name.'_summary', 0);
                }
                if ($items->isEmpty()) {
                    continue;
                }
                $relation = $items->first()->{$field->name}();
                $pivot = $relation->getTable();
                $foreign = $relation->getForeignPivotKeyName();
                $related = $relation->getRelatedPivotKeyName();
                $counts = \Illuminate\Support\Facades\DB::table($pivot)->whereIn($foreign, $items->pluck('id'))
                    ->whereIn($related, $query->select($query->getModel()->qualifyColumn('id')))
                    ->selectRaw($foreign.' as owner, count(*) as total')->groupBy($foreign)->pluck('total', 'owner');
                foreach ($items as $item) {
                    $item->setAttribute($field->name.'_summary', $counts[$item->id] ?? 0);
                }
            } else {
                $labels = $query->whereIn('id', $items->pluck($field->name.'_id')->filter())->pluck($label, 'id');
                foreach ($items as $item) {
                    $item->setAttribute($field->name.'_summary', $labels[$item->{$field->name.'_id'}] ?? null);
                }
            }
        }
    }
}
