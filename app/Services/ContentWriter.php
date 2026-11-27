<?php

namespace App\Services;

use App\Models\ContentType;
use App\Models\DynamicEntity;
use Illuminate\Support\Facades\DB;

class ContentWriter
{
    public static function create(ContentType $type, DynamicEntity $entity, array $attributes, array $relations): DynamicEntity
    {
        return DB::transaction(function () use ($type, $entity, $attributes, $relations) {
            if ($type->is_single) {
                // SQLite acquires a write lock before checking the global row count.
                // Other drivers serialize writers on the type row.
                if (DB::connection()->getDriverName() === 'sqlite') {
                    DB::table('content_types')->where('id', $type->id)->update(['is_single' => true]);
                } else {
                    DB::table('content_types')->where('id', $type->id)->lockForUpdate()->first();
                }
                abort_if(DB::table($entity->getTable())->exists(), 400, 'Single type already exists.');
            }
            $item = $entity->create($attributes);
            foreach ($relations as $name => $ids) {
                $item->$name()->sync($ids ?? []);
            }

            return $item;
        });
    }

    public static function update(DynamicEntity $item, array $attributes, array $relations): void
    {
        DB::transaction(function () use ($item, $attributes, $relations) {
            $item->update($attributes);
            foreach ($relations as $name => $ids) {
                $item->$name()->sync($ids ?? []);
            }
        });
    }
}
