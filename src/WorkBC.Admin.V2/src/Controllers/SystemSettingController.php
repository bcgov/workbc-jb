<?php

declare(strict_types=1);

namespace WorkBC\AdminV2\Controllers;

use WorkBC\AdminV2\Auth\CurrentUser;
use WorkBC\AdminV2\Http\Request;
use WorkBC\AdminV2\Http\Response;
use WorkBC\AdminV2\Services\SystemSettingService;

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
