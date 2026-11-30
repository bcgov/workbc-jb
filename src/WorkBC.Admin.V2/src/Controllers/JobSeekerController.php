<?php

declare(strict_types=1);

namespace WorkBC\AdminV2\Controllers;

use WorkBC\AdminV2\Auth\CurrentUser;
use WorkBC\AdminV2\Http\Request;
use WorkBC\AdminV2\Http\Response;
use WorkBC\AdminV2\Services\JobSeekerService;

final class JobSeekerController
{
    public function __construct(private readonly JobSeekerService $jobSeekers)
    {
    }

    public function index(Request $r, CurrentUser $user): Response
    {
        return Response::json($this->jobSeekers->search(
            $r->str('search'),
            $r->str('status'),
            $r->str('sort', 'lastName'),
            $r->str('dir', 'asc'),
            max(1, $r->int('page', 1)),
            min(100, max(10, $r->int('pageSize', 25))),
            $user->id,
        ));
    }

    public function show(Request $r, CurrentUser $user): Response
    {
        return Response::json($this->jobSeekers->open($r->param('id'), $user->id, $r->str('mode') === 'view'));
    }

    public function create(Request $r, CurrentUser $user): Response
    {
        return Response::json(['id' => $this->jobSeekers->create($r->json(), $user->id)], 201);
    }

    public function update(Request $r, CurrentUser $user): Response
    {
        $this->jobSeekers->update($r->param('id'), $r->json(), $user->id);

        return Response::json(['ok' => true]);
    }

    public function delete(Request $r, CurrentUser $user): Response
    {
        $this->jobSeekers->delete($r->param('id'), $user->id);

        return Response::json(['ok' => true]);
    }

    public function activate(Request $r, CurrentUser $user): Response
    {
        $this->jobSeekers->activate($r->param('id'), $user->id);

        return Response::json(['ok' => true]);
    }

    public function deactivate(Request $r, CurrentUser $user): Response
    {
        $this->jobSeekers->deactivate($r->param('id'), $user->id);

        return Response::json(['ok' => true]);
    }

    public function unlock(Request $r, CurrentUser $user): Response
    {
        $this->jobSeekers->unlock($r->param('id'));

        return Response::json(['ok' => true]);
    }

    /** Called when an admin leaves the edit screen without saving: drops only their own lock. */
    public function release(Request $r, CurrentUser $user): Response
    {
        $this->jobSeekers->release($r->param('id'), $user->id);

        return Response::json(['ok' => true]);
    }

    public function impersonate(Request $r, CurrentUser $user): Response
    {
        $returnUrl = $r->baseUrl() . '/job-seekers/edit?userid=';

        return Response::json(['url' => $this->jobSeekers->impersonate($r->param('id'), $user->id, $returnUrl)]);
    }

    public function history(Request $r, CurrentUser $user): Response
    {
        return Response::json($this->jobSeekers->history($r->param('id')));
    }

    public function comments(Request $r, CurrentUser $user): Response
    {
        return Response::json($this->jobSeekers->comments($r->param('id')));
    }

    public function addComment(Request $r, CurrentUser $user): Response
    {
        $this->jobSeekers->addComment($r->param('id'), $r->bodyStr('comment'), $user->id);

        return Response::json($this->jobSeekers->comments($r->param('id')), 201);
    }

    public function togglePin(Request $r, CurrentUser $user): Response
    {
        $this->jobSeekers->togglePin((int) $r->param('commentId'));

        return Response::json(['ok' => true]);
    }
}
