<?php

namespace App\Http\Controllers;

use App\Support\StatDetails;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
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

        $rows = $detail->rows instanceof Builder
            ? $detail->rows->paginate(100)->withQueryString()
            : $detail->rows;

        return view('details.show', ['detail' => $detail, 'rows' => $rows]);
    }
}
