<?php

namespace Modules\HRM\Support\Approval;

use Illuminate\Validation\Rule;
use Modules\HRM\Interfaces\Approval\ApprovalChainRepositoryInterface;

/**
 * One steps contract for both chain editors (the API and the web
 * flow-builder): the validation cannot drift between them.
 */
final class ChainStepValidator
{
    public static function rules(ApprovalChainRepositoryInterface $chains): array
    {
        return [
            'steps' => ['required', 'array', 'min:1', 'max:10'],
            'steps.*.stage_key' => ['required', Rule::in($chains->stageKeys())],
            'steps.*.stage_label' => ['required', 'string', 'max:100'],
            'steps.*.resolver' => ['required', Rule::in($chains->resolvers())],
            'steps.*.role_name' => ['nullable', 'string', 'max:100', 'exists:roles,name'],
        ];
    }

    /**
     * The cross-field check the rule-set cannot express: a role step needs
     * a role, a supervisor step takes none. Returns the refusal, or null.
     */
    public static function checkSteps(array $steps): ?string
    {
        foreach (array_values($steps) as $i => $step) {
            if (($step['resolver'] ?? null) === 'role' && empty($step['role_name'])) {
                return 'Step '.($i + 1).': a role resolver needs role_name.';
            }

            if (($step['resolver'] ?? null) === 'supervisor' && ! empty($step['role_name'])) {
                return 'Step '.($i + 1).': a supervisor resolver takes no role_name.';
            }
        }

        return null;
    }
}
