<?php

namespace Pterodactyl\Http\Requests\Api\Application\Servers;

use Illuminate\Validation\Validator;

class ConfigureServerPortsRequest extends ServerWriteRequest
{
    /**
     * Rules to validate the port layout requested for a server.
     *
     * `count` is the total number of allocations the server needs, including its primary.
     * `ports` labels the secondary allocations in order, so there can be at most `count - 1`.
     */
    public function rules(): array
    {
        return [
            'count' => 'required|integer|min:1|max:100',
            'consecutive' => 'sometimes|boolean',
            'primary_notes' => 'sometimes|nullable|string|max:255',
            'ports' => 'sometimes|array',
            'ports.*' => 'array',
            'ports.*.notes' => 'sometimes|nullable|string|max:255',
            'ports.*.env_variable' => 'sometimes|nullable|string|max:191|distinct',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $count = (int) $this->input('count');

            if ($this->boolean('consecutive') && $count < 2) {
                $validator->errors()->add('consecutive', 'Consecutive ports require a count of at least 2.');
            }

            if (count($this->input('ports', [])) > $count - 1) {
                $validator->errors()->add('ports', 'There cannot be more secondary ports than count - 1.');
            }
        });
    }
}
