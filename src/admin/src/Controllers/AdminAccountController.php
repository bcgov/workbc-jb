<?php

declare(strict_types=1);

namespace WorkBC\Admin\Controllers;

use WorkBC\Admin\Auth\AuthService;
use WorkBC\Admin\Auth\CurrentUser;
use WorkBC\Admin\Http\HttpException;
use WorkBC\Admin\Http\Request;
use WorkBC\Admin\Http\Response;
use WorkBC\Admin\Services\AdminUserService;

final class AdminAccountController
{
    public function __construct(private readonly AdminUserService $admins, private readonly AuthService $auth)
    {
    }

    public function index(Request $r, CurrentUser $user): Response
    {
        return Response::json($this->admins->list($user->id));
    }

    public function show(Request $r, CurrentUser $user): Response
    {
        return Response::json($this->admins->open((int) $r->param('id'), $user->id));
    }

    public function lookupIdir(Request $r, CurrentUser $user): Response
    {
        return Response::json($this->admins->lookupIdir($r->bodyStr('username'), $this->auth->isDevBypass($r)));
    }

    public function create(Request $r, CurrentUser $user): Response
    {
        $id = $this->admins->create([
            'samAccountName' => $r->bodyStr('samAccountName'),
            'displayName' => $r->bodyStr('displayName'),
            'guid' => $r->bodyStr('guid'),
            'adminLevel' => $r->bodyInt('adminLevel'),
        ], $user->id);

        return Response::json(['id' => $id], 201);
    }

    public function update(Request $r, CurrentUser $user): Response
    {
        $level = $r->bodyInt('adminLevel');
        if ($level === null) {
            throw HttpException::validation(['adminLevel' => 'Select an account type.']);
        }
        $this->admins->update((int) $r->param('id'), $level, $user->id);

        return Response::json(['ok' => true]);
    }

    public function delete(Request $r, CurrentUser $user): Response
    {
        $this->admins->delete((int) $r->param('id'), $user->id);

        return Response::json(['ok' => true]);
    }

    public function unlock(Request $r, CurrentUser $user): Response
    {
        $this->admins->unlock((int) $r->param('id'), $user->id);

        return Response::json(['ok' => true]);
    }

    public function release(Request $r, CurrentUser $user): Response
    {
        $this->admins->release((int) $r->param('id'), $user->id);

        return Response::json(['ok' => true]);
    }
}
