<?php

namespace App\Http\Controllers;

use App\Support\StatDetails;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * The records behind a stat card, read-only.
 */
class StatDetailController extends Controller
{
    public function __invoke(Request $request, string $stat): View
    {
        $detail = (new StatDetails($request))->find($stat);
        abort_if($detail === null, 404);
        Gate::authorize($detail->ability);

        $search = trim((string) $request->query('q'));
        if ($search === '') {
            $rows = $detail->rows instanceof Builder ? $detail->rows->paginate(100)->withQueryString() : $detail->rows;
        } else {
            // Searched: every record is looked through, and the matching ones listed a hundred to a page.
            $matching = ($detail->rows instanceof Builder ? $detail->rows->get() : $detail->rows)
                ->filter(fn (mixed $row) => $detail->matches($row, $search))->values();
            $page = max(1, $request->integer('page', 1));
            $rows = (new LengthAwarePaginator($matching->forPage($page, 100)->values(), $matching->count(), 100, $page, ['path' => $request->url()]))
                ->withQueryString();
        }

        return view('details.show', ['detail' => $detail, 'rows' => $rows, 'search' => $search]);
    }
}
