<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class UserRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $actor = $this->user();
        if (! $actor?->isPrivilegedAdmin()) {
            $target = $this->route('user');
            if ($target && ($target->is_admin || $target->can_access_admin || $target->hasRole(['super-admin', 'editor', 'author']))) {
                return false;
            }
            if ($this->exists('is_admin') || $this->exists('can_access_admin') || ($this->filled('role') && $this->input('role') !== 'viewer')) {
                return false;
            }
        }

        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $rules = [
            'name' => 'required|string|max:255',
            'role' => ['nullable', Rule::exists('roles', 'name')->where('guard_name', 'web')],
            'can_access_admin' => 'sometimes|boolean',
            'is_admin' => 'prohibited',
        ];

        if ($this->isMethod('post')) {
            $rules['email'] = 'required|string|email|max:255|unique:users';
            $rules['password'] = ['required', 'confirmed', Password::defaults()];
            $rules['role'] = ['required', Rule::exists('roles', 'name')->where('guard_name', 'web')];
        } else {
            // Update
            $user = $this->route('user');
            $rules['email'] = ['required', 'string', 'email', 'max:255', Rule::unique('users')->ignore($user->id)];
            $rules['password'] = ['nullable', 'confirmed', Password::defaults()];
        }

        return $rules;
    }
}
