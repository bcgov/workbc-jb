<?php

declare(strict_types=1);

namespace WorkBC\AdminV2\Controllers;

use WorkBC\AdminV2\Auth\CurrentUser;
use WorkBC\AdminV2\Http\Request;
use WorkBC\AdminV2\Http\Response;
use WorkBC\AdminV2\Services\JobService;

final class JobController
{
    public function __construct(private readonly JobService $jobs)
    {
    }

    public function index(Request $r, CurrentUser $user): Response
    {
        return Response::json($this->jobs->search(
            $r->str('search'),
            $r->str('filter'),
            $r->str('sort', 'datePosted'),
            $r->str('dir', 'desc'),
            max(1, $r->int('page', 1)),
            min(100, max(10, $r->int('pageSize', 25))),
        ));
    }

    public function delete(Request $r, CurrentUser $user): Response
    {
        $this->jobs->delete($r->param('id'), $user->id);

        return Response::json(['ok' => true]);
    }

    public function history(Request $r, CurrentUser $user): Response
    {
        return Response::json($this->jobs->history($r->param('id')));
    }
}
