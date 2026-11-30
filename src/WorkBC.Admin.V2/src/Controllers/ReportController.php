<?php

declare(strict_types=1);

namespace WorkBC\AdminV2\Controllers;

use WorkBC\AdminV2\Auth\CurrentUser;
use WorkBC\AdminV2\Auth\Roles;
use WorkBC\AdminV2\Http\HttpException;
use WorkBC\AdminV2\Http\Request;
use WorkBC\AdminV2\Http\Response;
use WorkBC\AdminV2\Services\DashboardService;
use WorkBC\AdminV2\Services\LookupService;
use WorkBC\AdminV2\Services\ReportService;
use WorkBC\AdminV2\Support\XlsxWriter;

final class ReportController
{
    private const XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
    private const MAX_EXPORT_ROWS = 200000;

    public function __construct(
        private readonly ReportService $reports,
        private readonly DashboardService $dashboard,
        private readonly LookupService $lookups,
    ) {
    }

    public function dashboard(Request $r, CurrentUser $user): Response
    {
        // The recent-changes feed names job seekers, so it is only sent to roles that can open them.
        return Response::json($this->dashboard->summary(Roles::satisfies($user->role, Roles::ADMIN), $r->str('refresh') === '1'));
    }

    public function lookups(Request $r, CurrentUser $user): Response
    {
        return Response::json($this->lookups->all() + ['reports' => ReportService::REPORTS]);
    }

    public function provinces(Request $r, CurrentUser $user): Response
    {
        return Response::json($this->lookups->provinces($r->int('countryId')));
    }

    public function cities(Request $r, CurrentUser $user): Response
    {
        return Response::json($this->lookups->cities());
    }

    public function regionsForLocation(Request $r, CurrentUser $user): Response
    {
        return Response::json($this->lookups->regionsForLocation((int) $r->param('id')));
    }

    public function run(Request $r, CurrentUser $user): Response
    {
        return Response::json($this->reports->run($r->param('slug'), $r->query));
    }

    public function jobSeekerDetailExcel(Request $r, CurrentUser $user): Response
    {
        $file = $this->reports->jobSeekerDetailExcel($r->query);

        return Response::download($file['path'], $file['filename'], self::XLSX);
    }

    /** Turns the table currently on screen (sent back by the SPA) into an .xlsx download. */
    public function exportXlsx(Request $r, CurrentUser $user): Response
    {
        $body = $r->json();
        $rows = $body['rows'] ?? null;
        if (!is_array($rows) || $rows === [] || count($rows) > self::MAX_EXPORT_ROWS) {
            throw new HttpException(400, 'Nothing to export, or too many rows.');
        }
        $bold = array_flip(array_filter(is_array($body['boldRows'] ?? null) ? $body['boldRows'] : [], 'is_int'));
        $widths = array_values(array_filter(is_array($body['widths'] ?? null) ? $body['widths'] : [], 'is_numeric'));

        $xlsx = new XlsxWriter(is_string($body['sheetName'] ?? null) ? $body['sheetName'] : 'Sheet1', $widths);
        foreach (array_values($rows) as $index => $row) {
            $cells = [];
            foreach (is_array($row) ? $row : [] as $cell) {
                $cells[] = is_int($cell) || is_float($cell) || $cell === null ? $cell : (is_scalar($cell) ? (string) $cell : '');
            }
            $xlsx->addRow($cells, isset($bold[$index]));
        }
        $filename = is_string($body['filename'] ?? null) && $body['filename'] !== '' ? $body['filename'] : 'export';

        return Response::download($xlsx->save(), $filename . '.xlsx', self::XLSX);
    }
}
