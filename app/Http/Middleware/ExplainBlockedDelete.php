<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Kit controllers answer 500 when a delete is refused by a foreign key, and some delete two rows
 * without a transaction. This runs a DELETE inside one transaction, undoes it on a server error,
 * and answers 422 when a reference was the reason. Kit files stay untouched.
 */
class ExplainBlockedDelete
{
    public function handle(Request $request, Closure $next)
    {
        $parameters = $request->route()->parameters();
        $table = Str::plural((string) array_key_last($parameters));
        $id = end($parameters);
        if (! $request->isMethod('DELETE') || ! Schema::hasTable($table)) {
            return $next($request);
        }
        $deletes = [[$table, $id]];
        // The kit deletes the employee record together with its user.
        if ($table === 'users' && ($employee = DB::table('users')->where('id', $id)->value('employee_id'))) {
            $deletes[] = ['employees', $employee];
        }

        DB::beginTransaction();
        $response = $next($request);
        if ($response->getStatusCode() < 500) {
            DB::commit();

            return $response;
        }
        DB::rollBack();

        return ($usedBy = $this->blocker($deletes))
            ? response()->json(['status' => 'error', 'message' => "This record is used by {$usedBy} and cannot be deleted."], 422)
            : $response;
    }

    /** Tries the delete and throws it away: the database names the table that holds the reference. */
    private function blocker(array $deletes): ?string
    {
        DB::beginTransaction();
        try {
            foreach ($deletes as [$table, $id]) {
                DB::table($table)->where('id', $id)->delete();
            }

            return null;
        } catch (QueryException $e) {
            return preg_match('/1451 .*?fails \(`[^`]+`\.`([^`]+)`/s', $e->getMessage(), $m) ? str_replace('_', ' ', $m[1]) : null;
        } finally {
            DB::rollBack();
        }
    }
}
