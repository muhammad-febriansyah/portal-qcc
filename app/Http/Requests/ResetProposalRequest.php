<?php

namespace App\Http\Requests;

use App\Models\Project;
use Illuminate\Foundation\Http\FormRequest;

class ResetProposalRequest extends FormRequest
{
    public function authorize(): bool
    {
        $project = $this->route('project');

        return $project instanceof Project && $this->user()?->can('reset', $project) === true;
    }

    /** @return array<string, array<mixed>|string> */
    public function rules(): array
    {
        return ['reason' => ['nullable', 'string', 'max:5000']];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['reason.max' => 'Catatan maksimal 5.000 karakter.'];
    }
}
