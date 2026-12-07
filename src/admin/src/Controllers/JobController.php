<?php

declare(strict_types=1);

namespace WorkBC\Admin\Controllers;

use WorkBC\Admin\Auth\CurrentUser;
use WorkBC\Admin\Http\Request;
use WorkBC\Admin\Http\Response;
use WorkBC\Admin\Services\JobService;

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
            min(125, max(10, $r->int('pageSize', 50))),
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
