<?php

namespace App\Http\Requests\Mention;

use App\Services\Mention\MentionRatingService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class MentionRatingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'period' => ['nullable', Rule::in([MentionRatingService::PERIOD_MONTH, MentionRatingService::PERIOD_ALL])],
            'page' => ['nullable', 'integer', 'min:1', 'max:1000000'],
        ];
    }

    public function period(): string
    {
        return $this->validated('period') ?? MentionRatingService::PERIOD_MONTH;
    }
}
