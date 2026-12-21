<?php

declare(strict_types=1);

namespace WorkBC\Admin\Controllers;

use WorkBC\Admin\Auth\CurrentUser;
use WorkBC\Admin\Http\Request;
use WorkBC\Admin\Http\Response;
use WorkBC\Admin\Services\SystemSettingService;

final class SystemSettingController
{
    public function __construct(private readonly SystemSettingService $settings)
    {
    }

    public function index(Request $r, CurrentUser $user): Response
    {
        return Response::json($this->settings->list());
    }

    public function show(Request $r, CurrentUser $user): Response
    {
        return Response::json($this->settings->get($r->param('name')));
    }

    public function update(Request $r, CurrentUser $user): Response
    {
        $value = $r->json()['value'] ?? null;

        return Response::json($this->settings->update($r->param('name'), is_scalar($value) ? (string) $value : null, $user->id));
    }
}
