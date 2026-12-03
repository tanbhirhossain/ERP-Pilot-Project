<?php

namespace Modules\HRM\Support\Approval;

/**
 * Whose desk sees which rows: the SQL twin of ApprovalEngine::stageInfo().
 *
 * A pending row is visible to a viewer exactly when the viewer may decide
 * it — each desk sees its own stage only. Wildcard (`*`) holders see
 * everything; everyone else is scoped by live chain positions:
 *
 *   - supervisor positions: only the viewer's own team, sitting at one;
 *   - role positions: only rows at a position whose role the viewer holds;
 *   - fallback: stages resolving to nobody (unmapped applicant, a role
 *     nobody holds, a removed position) stay visible to the desk holders,
 *     so a misconfigured chain degrades to a desk queue, never a black hole.
 *
 * With no active chain the legacy rule returns: the desk decides everything.
 */
final class DeskScope
{
    /**
     * @param  list<int>  $supPositions  live positions resolving from the applicant's supervisor
     * @param  list<int>  $rolePositions  live positions whose role the viewer holds
     * @param  list<int>  $emptyRolePositions  role positions nobody holds (fall back to the desk)
     * @param  list<string>  $team  supervised employee codes (active mappings)
     */
    public function __construct(
        public readonly bool $full,
        public readonly bool $fallbackMember,
        public readonly bool $noChain,
        public readonly int $chainCount,
        public readonly array $supPositions,
        public readonly array $rolePositions,
        public readonly array $emptyRolePositions,
        public readonly array $team,
    ) {}
}
