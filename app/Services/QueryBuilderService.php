<?php

namespace App\Services;

use Illuminate\Database\Eloquent\Builder;

class QueryBuilderService
{
    protected array $operators = [
        '$eq' => '=',
        '$ne' => '!=',
        '$lt' => '<',
        '$lte' => '<=',
        '$gt' => '>',
        '$gte' => '>=',
        '$contains' => 'LIKE',
        '$notContains' => 'NOT LIKE',
        '$in' => 'IN',
        '$notIn' => 'NOT IN',
        '$null' => 'IS NULL',
        '$notNull' => 'IS NOT NULL',
    ];

    public function apply(Builder $query, array $params): Builder
    {
        if (isset($params['filters'])) {
            $this->applyFilters($query, $params['filters']);
        }

        if (isset($params['sort'])) {
            $this->applySort($query, $params['sort']);
        }

        if (isset($params['fields'])) {
            $this->applyFields($query, $params['fields']);
        }

        if (isset($params['populate'])) {
            $this->applyPopulate($query, $params['populate']);
        }

        return $query;
    }

    protected function applyFilters(Builder $query, array $filters)
    {
        foreach ($filters as $field => $conditions) {
            if (is_array($conditions)) {
                foreach ($conditions as $operator => $value) {
                    $this->applyCondition($query, $field, $operator, $value);
                }
            } else {
                $this->applyCondition($query, $field, '$eq', $conditions);
            }
        }
    }

    protected function applyCondition(Builder $query, string $field, string $operator, $value)
    {
        if (! isset($this->operators[$operator])) {
            return;
        }

        $sqlOperator = $this->operators[$operator];

        switch ($operator) {
            case '$contains':
            case '$notContains':
                $value = '%'.$value.'%';
                $query->where($field, $sqlOperator, $value);
                break;
            case '$in':
            case '$notIn':
                $query->whereIn($field, (array) $value, 'and', $operator === '$notIn');
                break;
            case '$null':
            case '$notNull':
                if (filter_var($value, FILTER_VALIDATE_BOOLEAN)) {
                    if ($operator === '$null') {
                        $query->whereNull($field);
                    } else {
                        $query->whereNotNull($field);
                    }
                } else {
                    if ($operator === '$null') {
                        $query->whereNotNull($field);
                    } else {
                        $query->whereNull($field);
                    }
                }
                break;
            default:
                $query->where($field, $sqlOperator, $value);
        }
    }

    protected function applySort(Builder $query, $sort)
    {
        $sortParams = is_array($sort) ? $sort : explode(',', $sort);

        foreach ($sortParams as $param) {
            if (str_contains($param, ':')) {
                [$field, $direction] = explode(':', $param);
            } else {
                $field = $param;
                $direction = 'asc';
            }
            $query->orderBy($field, $direction);
        }
    }

    protected function applyFields(Builder $query, array $fields)
    {
        if (! in_array('id', $fields)) {
            array_unshift($fields, 'id');
        }
        $query->select($fields);
    }

    protected function applyPopulate(Builder $query, $populate)
    {
        $type = \App\Models\ContentType::where('slug', request()->route('slug'))->with('fields')->firstOrFail();
        $allowed = $type->fields->whereIn('type', ['relation', 'media'])->pluck('name')->all();
        $relations = $populate === '*' ? $allowed : (is_string($populate) ? explode(',', $populate) : $populate);
        if (! is_array($relations) || ! array_is_list($relations) || count($relations) > 50) {
            throw \Illuminate\Validation\ValidationException::withMessages(['populate' => 'Use a comma-separated list or a list of direct relation names.']);
        }
        foreach ($relations as $relation) {
            if (! is_string($relation) || ! in_array($relation, $allowed, true)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['populate' => 'Unknown or nested relation. Only direct schema relations are supported.']);
            }
        }
        if ($query->getQuery()->columns !== null) {
            foreach ($type->fields->whereIn('name', $relations) as $field) {
                if ($field->type === 'media' || ! ($field->settings['multiple'] ?? false)) {
                    $query->addSelect($field->name.'_id');
                }
            }
        }
        $query->with($relations);
    }
}
