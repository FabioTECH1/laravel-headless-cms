<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

class DynamicEntity extends Model
{
    use HasUlids;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::addGlobalScope('api_visibility', function ($query) {
            if (! request()->is('api/*') || ! in_array(request()->method(), ['GET', 'HEAD'], true)) {
                return;
            }
            $type = $query->getModel()->contentType;
            $user = auth('sanctum')->user();
            if (! $type || $type->is_component || (! $type->is_public && ! \App\Services\ContentAccess::allows($user, 'view-content', 'content:read'))) {
                $query->whereRaw('1 = 0');
            }
            if ((! $type->is_public || request()->query('status') === 'draft') && $user) {
                \App\Services\ContentAccess::scope($query, $type, $user);
            }
            if (request()->query('status') !== 'draft' || ! \App\Services\ContentAccess::allows($user, 'edit-content', 'content:preview')) {
                $query->whereNotNull($query->getModel()->qualifyColumn('published_at'))
                    ->where($query->getModel()->qualifyColumn('published_at'), '<=', now());
            }
        });
    }

    public function scopePublished($query)
    {
        return $query->whereNotNull('published_at')->where('published_at', '<=', now());
    }

    protected $contentType;

    public function bind(string $slug): self
    {
        $this->contentType = ContentType::where('slug', $slug)->with('fields')->first();

        if (! $this->contentType) {
            throw new ModelNotFoundException("Content Type with slug [{$slug}] not found.");
        }

        $tableName = Str::plural(Str::snake($this->contentType->name));
        abort_if($this->contentType->is_component || \App\Services\SchemaManager::isReservedTable($tableName), 404);
        abort_unless(\Illuminate\Support\Facades\DB::table('content_schema_tables')->where('table_name', $tableName)->where('content_type_id', $this->contentType->id)->where('kind', 'content')->exists(), 404, 'Table ownership is unverified.');
        $this->setTable($tableName);

        foreach ($this->contentType->fields as $field) {
            $type = match ($field->type) {
                'boolean' => 'boolean',
                'integer' => 'integer',
                'datetime' => 'datetime',
                'json' => 'array',
                'component' => 'array',
                'dynamic_zone' => 'array',
                default => null,
            };

            if ($type) {
                $this->casts[$field->name] = $type;
            }
        }

        return $this;
    }

    public function resolveRelations()
    {
        return $this;
    }

    /**
     * Map dynamic relationships.
     */
    public function __call($method, $parameters)
    {
        if ($this->contentType) {
            $field = $this->contentType->fields->where('name', $method)->first();

            if ($field && $field->type === 'media') {
                return $this->belongsTo(MediaFile::class, $method.'_id');
            }

            if ($field && $field->type === 'relation') {
                $relatedTypeId = $field->settings['related_content_type_id'] ?? null;
                $relatedType = ContentType::find($relatedTypeId);

                if ($relatedType) {
                    $relatedModel = new DynamicEntity;
                    $relatedModel->bind($relatedType->slug);

                    if ($field->settings['multiple'] ?? false) {
                        $slugs = [Str::singular($this->contentType->slug), Str::singular($relatedType->slug)];
                        sort($slugs);
                        $pivotTableName = implode('_', $slugs);

                        return $this->newBelongsToMany($relatedModel->newQuery(), $this, $pivotTableName, Str::singular($this->contentType->slug).'_id', Str::singular($relatedType->slug).'_id', 'id', 'id', $method);
                    }

                    return $this->newBelongsTo($relatedModel->newQuery(), $this, $method.'_id', 'id', $method);
                }
            }
        }

        return parent::__call($method, $parameters);
    }

    /**
     * Create a new instance of the given model.
     *
     * @param  array  $attributes
     * @param  bool  $exists
     * @return static
     */
    public function newInstance($attributes = [], $exists = false)
    {
        $model = parent::newInstance($attributes, $exists);

        $model->setTable($this->getTable());

        if (isset($this->contentType)) {
            $model->contentType = $this->contentType;
            $model->mergeCasts($this->casts);
        }

        return $model;
    }
}
