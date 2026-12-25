<?php

namespace App\Http\Requests\CarQuiz;

use Illuminate\Foundation\Http\FormRequest;

class AnswerCarQuizRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, string>
     */
    public function rules(): array
    {
        return [
            'user_id' => 'required|integer',
        ];
    }
}
