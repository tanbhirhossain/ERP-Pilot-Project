<?php

namespace Modules\PAYROLL\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * E2E BUG-008: loan approval was deadlocked out-of-box — the Manager stage
 * role could not even open the loan screens (every loan route demanded
 * payroll.loans.manage, held only by Super Admin/Administrator, who in turn
 * fail the Manager stage-role check). Approvers need read access to decide:
 * loan *read* screens admit payroll.loans.manage OR payroll.loans.approve,
 * while every write stays behind its own permission.
 */
final class EnsureLoanReviewer
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        abort_unless($user !== null && ($user->can('payroll.loans.manage') || $user->can('payroll.loans.approve')), 403);

        return $next($request);
    }
}
