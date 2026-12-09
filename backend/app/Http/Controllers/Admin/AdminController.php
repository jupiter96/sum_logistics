<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Organizations\OrganizationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Validator;

/**
 * What the admin controllers share. Their actions take a sum_logistics AdminRequest, which turns
 * away everyone but system admins.
 */
abstract class AdminController extends Controller
{
    /**
     * Runs an action. What organization management refuses is the answer, not an exception for
     * the handler, which would log it as an error.
     */
    public function callAction($method, $parameters)
    {
        try {
            return parent::callAction($method, $parameters);
        } catch (OrganizationException $e) {
            return response()->error($e->getMessage(), $e->getCode());
        }
    }

    /**
     * The input that passed the rules; otherwise the request is answered with the first problem
     * in the console's error shape.
     */
    protected function validated(Request $request, array $rules, array $messages = [], array $names = []): array
    {
        $validator = Validator::make($request->all(), $rules, $messages, $names);

        if ($validator->fails()) {
            throw new HttpResponseException(response()->error($validator->errors()->first(), 422));
        }

        return $validator->validated();
    }

    /**
     * A page of rows with the `meta` the console's tables read.
     */
    protected function meta(LengthAwarePaginator $page): array
    {
        return [
            'current_page' => $page->currentPage(),
            'from'         => $page->firstItem(),
            'last_page'    => $page->lastPage(),
            'per_page'     => $page->perPage(),
            'to'           => $page->lastItem(),
            'total'        => $page->total(),
        ];
    }

    protected function pageNumber(Request $request): int
    {
        return max(1, (int) $request->query('page', 1));
    }

    protected function pageSize(Request $request, int $default = 20, int $max = 100): int
    {
        return min($max, max(1, (int) $request->query('limit', $default)));
    }

    /**
     * The text of a search box, or null when it is empty.
     */
    protected function search(Request $request): ?string
    {
        $query = $request->query('query');

        return is_string($query) && trim($query) !== '' ? trim($query) : null;
    }
}
