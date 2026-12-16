<?php

namespace App\Http\Requests\User;

use App\Enum\EnumUserRoles;
use Illuminate\Validation\Rules\Enum;

/**
 * Оновлення користувача адміністратором (POST /api/user/{id}/update, route role:admin).
 * Ті самі поля профілю, що й у UpdateUserRequest, плюс ролі — їх змінює лише адмін.
 */
class UpdateUserByAdminRequest extends UpdateUserRequest
{
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'roles' => 'nullable|array',
            'roles.*' => [new Enum(EnumUserRoles::class)],
        ]);
    }
}
